<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

use Carbon\CarbonImmutable;
use craft\elements\User;
use craft\enums\CmsEdition;
use craft\helpers\Db;
use craft\helpers\Json;
use craft\helpers\StringHelper;
use craft\services\UserPermissions;
use johnhenry\hiccup\controllers\ErrorsController;
use johnhenry\hiccup\controllers\IssuesController;
use johnhenry\hiccup\Hiccup;
use johnhenry\hiccup\events\DefineErrorPanelsEvent;
use johnhenry\hiccup\helpers\ErrorHeading;
use johnhenry\hiccup\helpers\TimeLabel;
use johnhenry\hiccup\records\ActivityRecord;
use johnhenry\hiccup\records\ErrorDayRecord;
use johnhenry\hiccup\records\ErrorRecord;
use johnhenry\hiccup\records\ErrorTagRecord;
use johnhenry\hiccup\records\ErrorUserRecord;
use johnhenry\hiccupcore\Status;
use johnhenry\hiccupcore\Visitor;
use yii\base\Event;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;

beforeEach(function() {
    $this->originalEdition = Craft::$app->edition;
    Craft::$app->edition = CmsEdition::Pro;

    // Granting through Craft's own service drops any handle missing from its
    // registered tree, so the grants come from a stand-in instead.
    $this->originalPermissions = Craft::$app->getUserPermissions();
    $this->grants = new ArrayObject();
    $grants = $this->grants;

    Craft::$app->set('userPermissions', new class($grants) extends UserPermissions {
        /**
         * @param ArrayObject<int, string[]> $grants Permission names by user id.
         */
        public function __construct(private ArrayObject $grants)
        {
            parent::__construct();
        }

        /**
         * @inheritdoc
         */
        public function getPermissionsByUserId(int $userId): array
        {
            return array_map('strtolower', $this->grants[$userId] ?? []);
        }

        /**
         * @inheritdoc
         */
        public function doesUserHavePermission(int $userId, string $checkPermission): bool
        {
            return in_array(strtolower($checkPermission), $this->getPermissionsByUserId($userId), true);
        }
    });
});

afterEach(function() {
    Craft::$app->set('userPermissions', $this->originalPermissions);
    Craft::$app->edition = $this->originalEdition;
});

/**
 * Saves a non-admin user holding the given permissions.
 *
 * @param ArrayObject<int, string[]> $grants The stand-in permission store.
 * @param string[] $permissions The permission names.
 * @return User The saved user.
 */
function errorsControllerTestUser(ArrayObject $grants, array $permissions): User
{
    $user = new User();
    $user->username = 'errors-test-' . StringHelper::randomString(10);
    $user->email = $user->username . '@example.test';
    $user->firstName = 'Ciara';

    expect(Craft::$app->getElements()->saveElement($user))->toBeTrue();

    $grants[$user->id] = array_merge(['accessCp', 'accessPlugin-hiccup'], $permissions);

    return $user;
}

/**
 * Inserts an error row and returns its id.
 *
 * @param array<string, mixed> $attributes Column overrides.
 * @return int The new error id.
 */
function errorsControllerTestError(array $attributes = []): int
{
    $now = Db::prepareDateForDb(CarbonImmutable::now('UTC'));

    Db::insert(ErrorRecord::tableName(), array_merge([
        'fingerprint' => sha1(StringHelper::randomString(20)),
        'class' => 'RuntimeException',
        'message' => 'Controller test boom',
        'file' => 'modules/members/Foo.php',
        'line' => 12,
        'source' => 'web',
        'environment' => 'test',
        'status' => Status::UNRESOLVED,
        'count' => 1,
        'firstSeen' => $now,
        'lastSeen' => $now,
        'lastFrames' => '[]',
        'dateCreated' => $now,
        'dateUpdated' => $now,
        'uid' => StringHelper::UUID(),
    ], $attributes));

    return (int)Craft::$app->getDb()->getLastInsertID(ErrorRecord::tableName());
}

it('declares kebab-case permission handles', function() {
    expect(ErrorsController::PERMISSION_VIEW)->toBe('hiccup:view')
        ->and(ErrorsController::PERMISSION_VIEW_USERS)->toBe('hiccup:view-users')
        ->and(ErrorsController::PERMISSION_MANAGE)->toBe('hiccup:manage');
});

it('registers view as the parent of view-users, view-request, manage and create-issues', function() {
    $groups = $this->originalPermissions->getAllPermissions();
    $group = null;

    foreach ($groups as $candidate) {
        if (isset($candidate['permissions'][ErrorsController::PERMISSION_VIEW])) {
            $group = $candidate;
        }
    }

    expect($group)->not->toBeNull()
        ->and($group['heading'])->toBe('Hiccup')
        ->and(array_keys($group['permissions'][ErrorsController::PERMISSION_VIEW]['nested']))
        ->toEqualCanonicalizing([
            ErrorsController::PERMISSION_VIEW_USERS,
            ErrorsController::PERMISSION_VIEW_REQUEST,
            ErrorsController::PERMISSION_MANAGE,
            IssuesController::PERMISSION_CREATE_ISSUES,
        ]);
});

it('refuses manage actions to a user who can only view', function(string $action, array $body) {
    $id = errorsControllerTestError();
    $this->actingAs(fn() => errorsControllerTestUser($this->grants, [ErrorsController::PERMISSION_VIEW]));

    expect(fn() => $this->post('actions/hiccup/errors/' . $action, ['id' => $id, ...$body]))
        ->toThrow(ForbiddenHttpException::class);

    expect(Hiccup::getInstance()->getInbox()->getError($id)['status'])->toBe(Status::UNRESOLVED);
})->with([
    ['resolve', []],
    ['unresolve', []],
    ['snooze', ['hours' => 24]],
    ['delete', []],
    ['bulk', ['bulkAction' => 'resolve', 'ids' => []]],
]);

it('refuses the inbox to a user without view', function() {
    $this->actingAs(fn() => errorsControllerTestUser($this->grants, []));

    expect(fn() => $this->get('admin/hiccup'))->toThrow(ForbiddenHttpException::class);
});

it('lets a manager resolve an error', function() {
    $id = errorsControllerTestError();
    $this->actingAs(fn() => errorsControllerTestUser($this->grants, [ErrorsController::PERMISSION_VIEW, ErrorsController::PERMISSION_MANAGE]));

    $this->postJson('actions/hiccup/errors/resolve', ['id' => $id, 'note' => 'Done'])
        ->assertOk()
        ->assertJson(['success' => true]);

    expect(Hiccup::getInstance()->getInbox()->getError($id)['status'])->toBe(Status::RESOLVED);
});

it('resolves with the note the note form posts, and shows it in the activity and the reopen notice', function() {
    $id = errorsControllerTestError();
    $this->actingAs(fn() => errorsControllerTestUser($this->grants, [ErrorsController::PERMISSION_VIEW, ErrorsController::PERMISSION_MANAGE]));

    $this->post('actions/hiccup/errors/resolve', [
        'id' => $id,
        'note' => '  Raised the pool size  ',
        'redirect' => Craft::$app->getSecurity()->hashData('hiccup/errors/' . $id),
    ])->assertRedirect();

    $activity = Hiccup::getInstance()->getInbox()->getActivity($id);

    expect(Hiccup::getInstance()->getInbox()->getError($id)['status'])->toBe(Status::RESOLVED)
        ->and($activity[0]['action'])->toBe('resolved')
        ->and($activity[0]['note'])->toBe('Raised the pool size');

    // The error comes back an hour later.
    Db::update(ErrorRecord::tableName(), ['status' => Status::UNRESOLVED], ['id' => $id]);
    Db::insert(ActivityRecord::tableName(), ['errorId' => $id, 'action' => 'reopened', 'dateCreated' => Db::prepareDateForDb($activity[0]['date']->addHour())]);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;

    expect(errorsControllerTestXpath($html, '//*[@data-hc-story-text]'))->toBe(['Came back 1 hour after Ciara resolved it: “Raised the pool size”'])
        ->and(errorsControllerTestXpath($html, '//ol[contains(@class, "hc-activity")]/li[@data-hc-activity="resolved"]//blockquote'))->toBe(['Raised the pool size']);
});

it('refuses a note longer than the limit and leaves the error unresolved', function() {
    $id = errorsControllerTestError();
    $this->actingAs(fn() => errorsControllerTestUser($this->grants, [ErrorsController::PERMISSION_VIEW, ErrorsController::PERMISSION_MANAGE]));

    $this->postJson('actions/hiccup/errors/resolve', ['id' => $id, 'note' => str_repeat('a', 1001)])
        ->assertStatus(400)
        ->assertJson(['success' => false]);

    expect(Hiccup::getInstance()->getInbox()->getError($id)['status'])->toBe(Status::UNRESOLVED);
});

// Browsers post a textarea's line breaks as CRLF but count each as one
// character, so a note at the limit by the browser's count is two bytes per
// break longer as posted.
it('counts each posted line break as one character, and stores the note with plain line breaks', function() {
    $id = errorsControllerTestError();
    $this->actingAs(fn() => errorsControllerTestUser($this->grants, [ErrorsController::PERMISSION_VIEW, ErrorsController::PERMISSION_MANAGE]));
    $lines = [...array_fill(0, 9, str_repeat('a', 99)), str_repeat('b', 100)];
    $posted = implode("\r\n", $lines);

    expect(mb_strlen($posted))->toBe(1009);

    $this->postJson('actions/hiccup/errors/resolve', ['id' => $id, 'note' => $posted])
        ->assertOk()
        ->assertJson(['success' => true]);

    $note = Hiccup::getInstance()->getInbox()->getActivity($id)[0]['note'];

    expect($note)->toBe(implode("\n", $lines))
        ->and(mb_strlen($note))->toBe(1000);
});

it('stores plain line breaks and measures the note after them when the service resolves', function() {
    $id = errorsControllerTestError();
    $inbox = Hiccup::getInstance()->getInbox();

    expect($inbox->resolve($id, "  First\r\nSecond\rThird  "))->toBeTrue()
        ->and($inbox->getActivity($id)[0]['note'])->toBe("First\nSecond\nThird");

    $other = errorsControllerTestError();

    // 1,499 characters as posted, 1,000 once each CRLF is one break.
    expect($inbox->resolve($other, str_repeat("a\r\n", 499) . 'aa'))->toBeTrue();
});

it('reports a snooze length it does not offer', function() {
    $id = errorsControllerTestError();
    $this->actingAs(fn() => errorsControllerTestUser($this->grants, [ErrorsController::PERMISSION_VIEW, ErrorsController::PERMISSION_MANAGE]));

    $this->postJson('actions/hiccup/errors/snooze', ['id' => $id, 'hours' => 5])
        ->assertStatus(400)
        ->assertJson(['success' => false]);

    expect(Hiccup::getInstance()->getInbox()->getError($id)['status'])->toBe(Status::UNRESOLVED);
});

it('renders the inbox for a viewer', function() {
    $marker = 'ctrltest' . StringHelper::randomString(6);
    errorsControllerTestError(['class' => 'App\\' . $marker . 'Exception']);
    $this->actingAs(fn() => errorsControllerTestUser($this->grants, [ErrorsController::PERMISSION_VIEW]));

    $this->get('admin/hiccup/all?search=' . $marker)
        ->assertOk()
        ->assertSee($marker . 'Exception');
});

it('tags a snoozed error that was reopened as Snoozed in the inbox, and leaves it out of Reopened', function() {
    $now = CarbonImmutable::now('UTC');
    $marker = 'ctrltest' . StringHelper::randomString(6);
    $id = errorsControllerTestError(['class' => 'App\\' . $marker . 'Exception', 'status' => Status::SNOOZED, 'snoozedUntil' => Db::prepareDateForDb($now->addDay())]);
    Db::insert(ActivityRecord::tableName(), ['errorId' => $id, 'action' => 'resolved', 'dateCreated' => Db::prepareDateForDb($now->subDays(3))]);
    Db::insert(ActivityRecord::tableName(), ['errorId' => $id, 'action' => 'reopened', 'dateCreated' => Db::prepareDateForDb($now->subDays(2))]);
    $this->actingAs(fn() => errorsControllerTestUser($this->grants, [ErrorsController::PERMISSION_VIEW]));
    $chips = '//tr[@data-hc-row="' . $id . '"]//*[contains(concat(" ", normalize-space(@class), " "), " hc-chip ")]';

    $all = $this->get('admin/hiccup/all?search=' . $marker)->assertOk()->content;
    $snoozed = $this->get('admin/hiccup/snoozed?search=' . $marker)->assertOk()->content;
    $reopened = $this->get('admin/hiccup/all?reopened=1&search=' . $marker)->assertOk()->content;

    expect(errorsControllerTestXpath($all, $chips))->toBe(['Snoozed'])
        ->and(errorsControllerTestXpath($snoozed, $chips))->toBe([])
        ->and(errorsControllerTestXpath($snoozed, '//tr[@data-hc-row="' . $id . '"]'))->toHaveCount(1)
        ->and(errorsControllerTestXpath($reopened, '//tr[@data-hc-row="' . $id . '"]'))->toBe([]);
});

it('lists a stored anonymous class name from before capture cut it, without the NUL byte or the path', function() {
    $marker = 'ctrltest' . StringHelper::randomString(6);
    $id = errorsControllerTestError(['class' => "class@anonymous\0/path/to/file.php:12\$0", 'message' => $marker]);
    $this->actingAs(fn() => errorsControllerTestUser($this->grants, [ErrorsController::PERMISSION_VIEW]));

    $html = $this->get('admin/hiccup/all?search=' . $marker)->assertOk()->content;
    $row = errorsControllerTestXpath($html, '//tr[@data-hc-row="' . $id . '"]');

    expect($row)->toHaveCount(1)
        ->and($row[0])->toContain('class@anonymous')
        ->and($html)->not->toContain('/path/to/file.php')
        ->and($html)->not->toContain("\0");
});

it('shows affected users only to those who may see them', function() {
    $id = errorsControllerTestError();
    $member = new User();
    $member->username = 'member-' . StringHelper::randomString(8);
    $member->email = $member->username . '@example.test';
    expect(Craft::$app->getElements()->saveElement($member))->toBeTrue();

    $now = Db::prepareDateForDb(CarbonImmutable::now('UTC'));
    Db::insert(ErrorUserRecord::tableName(), [
        'errorId' => $id,
        'userId' => $member->id,
        'count' => 1,
        'firstSeen' => $now,
        'lastSeen' => $now,
        'lastMethod' => 'GET',
    ]);

    $this->actingAs(fn() => errorsControllerTestUser($this->grants, [ErrorsController::PERMISSION_VIEW]));
    $this->get('admin/hiccup/errors/' . $id)
        ->assertOk()
        ->assertDontSee($member->email);

    $this->actingAs(fn() => errorsControllerTestUser($this->grants, [ErrorsController::PERMISSION_VIEW, ErrorsController::PERMISSION_VIEW_USERS]));
    $this->get('admin/hiccup/errors/' . $id)
        ->assertOk()
        ->assertSee($member->email);
});

it('renders the error page when a panel listener throws', function() {
    $id = errorsControllerTestError();

    $good = function(DefineErrorPanelsEvent $event) {
        $event->panels[] = ['title' => 'Cache <state>', 'html' => '<p class="from-listener">Fine</p>'];
    };
    $bad = function() {
        throw new RuntimeException('panel listener failed');
    };

    Event::on(ErrorsController::class, ErrorsController::EVENT_DEFINE_ERROR_PANELS, $good);
    Event::on(ErrorsController::class, ErrorsController::EVENT_DEFINE_ERROR_PANELS, $bad);

    try {
        $this->actingAs(fn() => errorsControllerTestUser($this->grants, [ErrorsController::PERMISSION_VIEW]));

        $this->get('admin/hiccup/errors/' . $id)
            ->assertOk()
            ->assertSee('Cache &lt;state&gt;')
            ->assertSee('<p class="from-listener">Fine</p>');
    } finally {
        Event::off(ErrorsController::class, ErrorsController::EVENT_DEFINE_ERROR_PANELS, $good);
        Event::off(ErrorsController::class, ErrorsController::EVENT_DEFINE_ERROR_PANELS, $bad);
    }
});

it('returns 404 for a missing error', function() {
    $this->actingAs(fn() => errorsControllerTestUser($this->grants, [ErrorsController::PERMISSION_VIEW]));

    expect(fn() => $this->get('admin/hiccup/errors/999999999'))->toThrow(NotFoundHttpException::class);
});

it('renders every section of the error page for a manager who can see users', function() {
    $now = CarbonImmutable::now('UTC');
    $self = 'plugins/craft-hiccup/tests/Integration/ErrorsControllerTest.php';
    $id = errorsControllerTestError([
        'file' => $self,
        'line' => 30,
        'statusCode' => 500,
        'plugin' => 'module:members',
        'status' => Status::SNOOZED,
        'snoozedUntil' => Db::prepareDateForDb($now->addDay()),
        'userCount' => 1,
        'anonymousCount' => 2,
        'lastFrames' => json_encode([
            ['file' => $self, 'line' => 40, 'class' => 'App\Thing', 'function' => 'run'],
            ['file' => 'vendor/craftcms/cms/src/Craft.php', 'line' => 1, 'class' => 'Craft', 'function' => 'boot'],
            ['file' => 'vendor/yiisoft/yii2/base/Application.php', 'line' => 2, 'class' => null, 'function' => 'run'],
        ]),
    ]);

    Db::insert(ErrorDayRecord::tableName(), ['errorId' => $id, 'day' => $now->format('Y-m-d'), 'count' => 4]);
    Db::insert(ErrorTagRecord::tableName(), ['errorId' => $id, 'tagKey' => 'path', 'tagValue' => '/library', 'count' => 3]);
    Db::insert(ErrorTagRecord::tableName(), ['errorId' => $id, 'tagKey' => 'plan', 'tagValue' => 'Gold <b>', 'count' => 2]);

    $member = new User();
    $member->username = 'member-' . StringHelper::randomString(8);
    $member->email = $member->username . '@example.test';
    $member->firstName = 'Aoife';
    expect(Craft::$app->getElements()->saveElement($member))->toBeTrue();

    Db::insert(ErrorUserRecord::tableName(), [
        'errorId' => $id,
        'userId' => $member->id,
        'count' => 3,
        'firstSeen' => Db::prepareDateForDb($now),
        'lastSeen' => Db::prepareDateForDb($now),
        'lastUrl' => 'https://example.test/library/reports?token=%5Bmasked%5D',
        'lastMethod' => 'GET',
        'plan' => 'Gold',
        'groupHandles' => '["members"]',
    ]);

    $manager = errorsControllerTestUser($this->grants, [
        ErrorsController::PERMISSION_VIEW,
        ErrorsController::PERMISSION_VIEW_USERS,
        ErrorsController::PERMISSION_MANAGE,
    ]);
    $this->actingAs(fn() => $manager);
    Hiccup::getInstance()->getInbox()->snooze($id, 24);
    Db::insert(ActivityRecord::tableName(), ['errorId' => $id, 'action' => 'resolved', 'note' => 'Tried <script>', 'dateCreated' => Db::prepareDateForDb($now->subHour())]);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;

    expect($html)->toContain('Snoozed for 24 hours')
        ->and($html)->toContain('by Ciara')
        ->and($html)->toContain('Tried &lt;script&gt;')
        ->and($html)->toContain('Gold &lt;b&gt;')
        ->and(strip_tags($html))->toContain('GET /library/reports')
        ->and($html)->toContain('Module: members')
        ->and($html)->toContain('2 vendor frames')
        ->and($html)->toContain('hc-code-line--current')
        ->and($html)->toContain('hiccup/errors/resolve')
        ->and($html)->toContain('hiccup/errors/delete');
});

it('renders the inbox with bulk actions and paging for a manager', function() {
    $marker = 'ctrlpage' . StringHelper::randomString(6);

    for ($i = 0; $i < 26; $i++) {
        errorsControllerTestError(['message' => $marker . ' ' . $i, 'plugin' => $i % 2 ? 'module:members' : null]);
    }

    $this->actingAs(fn() => errorsControllerTestUser($this->grants, [ErrorsController::PERMISSION_VIEW, ErrorsController::PERMISSION_MANAGE]));

    $html = $this->get('admin/hiccup?search=' . $marker)->assertOk()->content;

    expect($html)->toContain('hiccup/errors/bulk')
        ->and($html)->toContain('Select all 26 that match')
        ->and($html)->toContain('1 to 25 of 26 unresolved')
        ->and($html)->toContain('Module: members (')
        ->and($html)->toContain('page=2');
});

/**
 * Returns the items of a snooze menu on a page: each item's label and data attributes.
 *
 * @param string $html The page.
 * @param string $menuId The menu's id.
 * @return array<int, array{label: string, params: array<string, mixed>, action: string|null, form: string|null}>
 */
function errorsControllerTestSnoozeMenu(string $html, string $menuId): array
{
    $document = new DOMDocument();
    libxml_use_internal_errors(true);
    $document->loadHTML($html);
    libxml_clear_errors();
    $xpath = new DOMXPath($document);
    $items = [];

    /** @var DOMElement $item */
    foreach ($xpath->query('//*[@id="' . $menuId . '"]//button[contains(@class, "menu-item")]') as $item) {
        $items[] = [
            'label' => trim(preg_replace('/\s+/', ' ', $item->textContent)),
            'params' => json_decode($item->getAttribute('data-params'), true) ?? [],
            'action' => $item->hasAttribute('data-action') ? $item->getAttribute('data-action') : null,
            'form' => $item->hasAttribute('data-form') ? $item->getAttribute('data-form') : null,
        ];
    }

    return $items;
}

it('offers snoozing as one menu button on the error page, with no separate length select', function() {
    $id = errorsControllerTestError();
    $this->actingAs(fn() => errorsControllerTestUser($this->grants, [ErrorsController::PERMISSION_VIEW, ErrorsController::PERMISSION_MANAGE]));

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;

    expect($html)->not->toContain('hc-snooze-hours')
        ->and($html)->toMatch('/<button(?=[^>]*class="btn menubtn")(?=[^>]*aria-controls="hc-snooze-menu")(?=[^>]*data-disclosure-trigger)[^>]*>\s*<div class="label"><span class="inline-flex gap-xs"><span class="cp-icon"><svg[^>]*aria-hidden="true"[^>]*>.*?<\/svg><\/span><span>Snooze<\/span><\/span><\/div>\s*<\/button>/s')
        ->and(errorsControllerTestSnoozeMenu($html, 'hc-snooze-menu'))->toBe([
            ['label' => 'Snooze for 24 hours', 'params' => ['id' => $id, 'hours' => 24], 'action' => 'hiccup/errors/snooze', 'form' => 'false'],
            ['label' => 'Snooze for 7 days', 'params' => ['id' => $id, 'hours' => 168], 'action' => 'hiccup/errors/snooze', 'form' => 'false'],
        ]);
});

it('offers snoozing as one menu button in the inbox bulk bar, submitting the bulk form', function() {
    errorsControllerTestError();
    $this->actingAs(fn() => errorsControllerTestUser($this->grants, [ErrorsController::PERMISSION_VIEW, ErrorsController::PERMISSION_MANAGE]));

    $html = $this->get('admin/hiccup')->assertOk()->content;

    expect($html)->not->toContain('hc-bulk-hours')
        ->and($html)->not->toContain('value="snooze"')
        ->and($html)->toMatch('/<button[^>]*class="btn menubtn"[^>]*aria-controls="hc-bulk-snooze-menu"[^>]*data-disclosure-trigger[^>]*>\s*Snooze\s*<\/button>/')
        ->and(errorsControllerTestSnoozeMenu($html, 'hc-bulk-snooze-menu'))->toBe([
            ['label' => 'Snooze for 24 hours', 'params' => ['bulkAction' => 'snooze', 'hours' => 24], 'action' => null, 'form' => null],
            ['label' => 'Snooze for 7 days', 'params' => ['bulkAction' => 'snooze', 'hours' => 168], 'action' => null, 'form' => null],
        ]);
});

/**
 * Runs an XPath query over a page and returns each match's text, with whitespace collapsed.
 *
 * @param string $html The page.
 * @param string $query The XPath query.
 * @return string[]
 */
function errorsControllerTestXpath(string $html, string $query): array
{
    $document = new DOMDocument();
    libxml_use_internal_errors(true);
    $document->loadHTML($html);
    libxml_clear_errors();
    $values = [];

    foreach ((new DOMXPath($document))->query($query) as $node) {
        $values[] = trim(preg_replace('/\s+/', ' ', $node->textContent));
    }

    return $values;
}

/**
 * Returns the query parameters of a URL found in a page, decoded.
 *
 * @param string $url The URL, as it appears in an href.
 * @return array<string, string>
 */
function errorsControllerTestQuery(string $url): array
{
    parse_str((string)parse_url(html_entity_decode($url), PHP_URL_QUERY), $params);
    unset($params['site']);

    return $params;
}

describe('The inbox toolbar', function() {
    it('puts the search, a Filters button and a Sort menu on one row', function() {
        errorsControllerTestError();
        $this->actingAs(fn() => errorsControllerTestUser($this->grants, [ErrorsController::PERMISSION_VIEW]));

        $html = $this->get('admin/hiccup/all?sort=count&where=cp')->assertOk()->content;
        $row = '//form[@id="hc-filters"]/div[@class="hc-toolbar-row"]';
        $sortLinks = errorsControllerTestXpath($html, '//*[@id="hc-sort-menu"]//a[contains(@class, "menu-item")]/@href');

        expect(errorsControllerTestXpath($html, '//form[@id="hc-filters"]/div[@class="hc-toolbar-row"]'))->toHaveCount(1)
            ->and(errorsControllerTestXpath($html, $row . '//input[@id="hc-search"]/@placeholder'))->toBe(['Search class, message or file'])
            ->and(errorsControllerTestXpath($html, $row . '//label[@for="hc-search"]'))->toBe(['Search'])
            // Craft's own filter button inside the search field, as its element index has it.
            ->and(errorsControllerTestXpath($html, $row . '/div[contains(@class, "has-filter-btn")]/button[@id="hc-filters-button"]/@class'))->toBe(['filter-btn hidden active'])
            ->and(errorsControllerTestXpath($html, $row . '//button[@id="hc-filters-button"][@aria-expanded="false"]/@aria-controls'))->toBe(['hc-filter-panel'])
            ->and(errorsControllerTestXpath($html, $row . '/button[@id="hc-sort-button"][@data-disclosure-trigger][@data-hc-js-only]/@aria-controls'))->toBe(['hc-sort-menu'])
            ->and(errorsControllerTestXpath($html, $row . '/button[@id="hc-sort-button"]'))->toBe(['Sort: Occurrences'])
            // Disabled until the script runs, so that without it only the panel's sort select is submitted.
            ->and(errorsControllerTestXpath($html, $row . '/input[@type="hidden"][@name="sort"][@disabled][@data-hc-sort-input]/@value'))->toBe(['count'])
            // The menu offers the orders the old select did, marks the current one, and keeps the filters.
            ->and(errorsControllerTestXpath($html, '//*[@id="hc-sort-menu"]//a[contains(@class, "menu-item")]//*[contains(@class, "menu-item-label")]'))->toBe(['Last seen', 'First seen', 'Occurrences', 'Signed-in users'])
            ->and(errorsControllerTestXpath($html, '//*[@id="hc-sort-menu"]//a[contains(@class, "sel")]//*[contains(@class, "menu-item-label")]'))->toBe(['Occurrences'])
            ->and(array_map('errorsControllerTestQuery', $sortLinks))->toEqual([
                ['where' => 'cp'],
                ['sort' => 'firstSeen', 'where' => 'cp'],
                ['sort' => 'count', 'where' => 'cp'],
                ['sort' => 'userCount', 'where' => 'cp'],
            ]);
    });

    it('counts the active filters in the Filters button name and marks it active', function(string $query, string $name, string $class) {
        errorsControllerTestError();
        $this->actingAs(fn() => errorsControllerTestUser($this->grants, [ErrorsController::PERMISSION_VIEW]));

        $html = $this->get('admin/hiccup/all' . $query)->assertOk()->content;

        expect(errorsControllerTestXpath($html, '//button[@id="hc-filters-button"]/@aria-label'))->toBe([$name])
            ->and(errorsControllerTestXpath($html, '//button[@id="hc-filters-button"]/@title'))->toBe([$name])
            ->and(errorsControllerTestXpath($html, '//button[@id="hc-filters-button"]/@class'))->toBe([$class]);
    })->with([
        'none' => ['', 'Filter results', 'filter-btn hidden'],
        'search and sort are not filters' => ['?search=boom&sort=count', 'Filter results', 'filter-btn hidden'],
        'two' => ['?where=cp&hideBots=1', 'Filter results, 2 active', 'filter-btn hidden active'],
    ]);

    it('keeps the filter fields, a sort select for when the Sort menu cannot open, and an Apply button in a panel inside the form', function() {
        errorsControllerTestError();
        $this->actingAs(fn() => errorsControllerTestUser($this->grants, [ErrorsController::PERMISSION_VIEW]));

        $html = $this->get('admin/hiccup/all?sort=firstSeen')->assertOk()->content;
        $panel = '//form[@id="hc-filters"]/div[@id="hc-filter-panel"]';

        expect(errorsControllerTestXpath($html, $panel . '/div[@class="hc-filter-fields"]/label'))->toBe(['Raised in', 'Where'])
            ->and(errorsControllerTestXpath($html, $panel . '/div[@class="hc-filter-fields"]/div[@data-hc-sort-fallback]/label'))->toBe(['Sort by'])
            ->and(errorsControllerTestXpath($html, $panel . '//select/@form'))->toBe(['hc-filters', 'hc-filters', 'hc-filters'])
            ->and(errorsControllerTestXpath($html, $panel . '//input[@id="hc-hide-bots"]/@form'))->toBe(['hc-filters'])
            ->and(errorsControllerTestXpath($html, $panel . '//select[@id="hc-where"]/option'))->toBe(['Anywhere (1)', 'Front end (0)', 'Control panel (0)'])
            ->and(errorsControllerTestXpath($html, $panel . '/div[@class="hc-filter-apply"]/button[@type="submit"]'))->toBe(['Apply'])
            ->and(errorsControllerTestXpath($html, $panel . '/p[@id="hc-filter-hint"][@data-hc-filter-hint]'))->toBe(['Filters apply when you close this panel.'])
            ->and(errorsControllerTestXpath($html, '//form[@id="hc-filters"]/following-sibling::noscript[1]/style'))->not->toBe([])
            ->and(errorsControllerTestXpath($html, $panel . '//noscript'))->toBe([])
            ->and(errorsControllerTestXpath($html, $panel . '//select[@id="hc-sort"]/option[@selected]/@value'))->toBe(['firstSeen']);
    });

    // A title would repeat the visually hidden exact time to a screen reader, so list times carry none.
    it('gives the last seen time with the exact time as visually hidden text and no tooltip', function() {
        $lastSeen = CarbonImmutable::now('UTC')->subMinutes(5)->startOfMinute();
        $id = errorsControllerTestError(['lastSeen' => Db::prepareDateForDb($lastSeen), 'firstSeen' => Db::prepareDateForDb($lastSeen->subDays(2))]);
        $this->actingAs(fn() => errorsControllerTestUser($this->grants, [ErrorsController::PERMISSION_VIEW]));

        $html = $this->get('admin/hiccup/all')->assertOk()->content;
        $cell = '//td[@data-hc-last-seen]';

        expect(errorsControllerTestXpath($html, $cell . '/time/span[@class="visually-hidden"]'))->toContain('(' . TimeLabel::exact($lastSeen) . ')')
            ->and(errorsControllerTestXpath($html, '//tr[@data-hc-row="' . $id . '"]//time[@title]'))->toBe([])
            ->and(errorsControllerTestXpath($html, '//tr[@data-hc-row="' . $id . '"]/td[@data-hc-occurrences]//time'))->toHaveCount(1);
    });

    it('gives the last seen time in the shared list form, capitalised, with the exact time in the datetime', function(int $hoursAgo) {
        $lastSeen = CarbonImmutable::now('UTC')->subHours($hoursAgo)->subMinutes(5);
        $id = errorsControllerTestError(['lastSeen' => Db::prepareDateForDb($lastSeen)]);
        $this->actingAs(fn() => errorsControllerTestUser($this->grants, [ErrorsController::PERMISSION_VIEW]));

        $html = $this->get('admin/hiccup/all')->assertOk()->content;
        $time = '//tr[@data-hc-row="' . $id . '"]/td[@data-hc-last-seen]/time';

        expect(errorsControllerTestXpath($html, $time . '/text()'))->toBe([ucfirst(TimeLabel::relative($lastSeen))])
            ->and(errorsControllerTestXpath($html, $time . '/span[@class="visually-hidden"]'))->toBe(['(' . TimeLabel::exact($lastSeen) . ')'])
            ->and(strtotime(errorsControllerTestXpath($html, $time . '/@datetime')[0] ?? ''))->toBe($lastSeen->getTimestamp());
    })->with([
        'minutes' => [0],
        'hours' => [3],
        'days' => [72],
    ]);

    it('lists each active panel filter at the end of the quick filter row, as a link that removes it and keeps everything else', function() {
        errorsControllerTestError();
        $this->actingAs(fn() => errorsControllerTestUser($this->grants, [ErrorsController::PERMISSION_VIEW]));

        $html = $this->get('admin/hiccup/all?search=boom&sort=count&plugin=acme&where=cp&hideBots=1&rising=1')->assertOk()->content;
        $chips = '//div[@class="hc-quick"]/nav/following-sibling::div[@class="hc-filter-chips"]/ul[@role="list"][@aria-label="Active filters"]/li/a[@class="hc-filter-chip"]';

        // Hiding bot-only errors shows as its own quick filter, so it has no chip here.
        expect(errorsControllerTestXpath($html, $chips))->toBe([
            'Remove filter Raised in: acme',
            'Remove filter Where: Control panel',
        ])
            ->and(errorsControllerTestXpath($html, $chips . '/span[@aria-hidden="true"]/svg'))->toHaveCount(2)
            ->and(array_map('errorsControllerTestQuery', errorsControllerTestXpath($html, $chips . '/@href')))->toBe([
                ['search' => 'boom', 'sort' => 'count', 'where' => 'cp', 'hideBots' => '1', 'rising' => '1'],
                ['search' => 'boom', 'sort' => 'count', 'plugin' => 'acme', 'hideBots' => '1', 'rising' => '1'],
            ])
            ->and(errorsControllerTestXpath($html, $chips . '/@href')[0] ?? '')->toContain('/hiccup/all?')
            ->and(errorsControllerTestXpath($html, '//a[@data-hc-quick-chip="hideBots"][@aria-current="true"]'))->toBe(['Hide bot-only errors']);
    });

    it('follows the chips with Clear all, which drops the panel filters and keeps the search, sort and quick filters', function() {
        errorsControllerTestError();
        $this->actingAs(fn() => errorsControllerTestUser($this->grants, [ErrorsController::PERMISSION_VIEW]));

        $html = $this->get('admin/hiccup/resolved?search=boom&sort=count&where=site&githubIssue=none&users=1')->assertOk()->content;
        $clear = '//div[@class="hc-filter-chips"]/ul/following-sibling::a[@data-hc-filter-clear]';

        expect(errorsControllerTestXpath($html, $clear))->toBe(['Clear all'])
            ->and(array_map('errorsControllerTestQuery', errorsControllerTestXpath($html, $clear . '/@href')))->toBe([['search' => 'boom', 'sort' => 'count', 'users' => '1']])
            ->and(errorsControllerTestXpath($html, $clear . '/@href')[0] ?? '')->toContain('/hiccup/resolved?')
            ->and(errorsControllerTestXpath($this->get('admin/hiccup/all?search=boom')->assertOk()->content, '//div[@class="hc-filter-chips"]'))->toBe([]);
    });

    it('announces the selection from its own live region and offers Clear selection in the bulk bar', function() {
        errorsControllerTestError();
        $this->actingAs(fn() => errorsControllerTestUser($this->grants, [ErrorsController::PERMISSION_VIEW, ErrorsController::PERMISSION_MANAGE]));

        $html = $this->get('admin/hiccup')->assertOk()->content;

        expect(errorsControllerTestXpath($html, '//form[@id="hc-bulk-form"]/div[@id="hc-bulk-status"][@aria-live="polite"][@data-hc-bulk-status]'))->toBe([''])
            ->and(errorsControllerTestXpath($html, '//div[@id="hc-bulk-bar"]//*[@aria-live]'))->toBe([])
            ->and(errorsControllerTestXpath($html, '//div[@id="hc-bulk-bar"]/@data-hc-selected-label'))->toBe(['__COUNT__ selected'])
            ->and(errorsControllerTestXpath($html, '//div[@id="hc-bulk-bar"][@role="group"]/@aria-label'))->toBe(['Bulk actions'])
            ->and(errorsControllerTestXpath($html, '//div[@id="hc-bulk-bar"]/button[@value="delete"]/@class'))->toBe(['btn caution'])
            ->and(errorsControllerTestXpath($html, '//div[@id="hc-bulk-bar"]/button[@data-hc-bulk-clear]'))->toBe(['Clear selection'])
            ->and(errorsControllerTestXpath($html, '//thead//input[@id="hc-select-page"]/@aria-label'))->toBe(['Select all errors on this page']);
    });
});

describe('The inbox triage list', function() {
    it('heads each row as the error page does, with the short class, the owner and the file name under it', function() {
        $site = errorsControllerTestError(['class' => 'App\\Services\\PaymentFailedException', 'file' => 'modules/Pay.php', 'line' => 7]);
        $module = errorsControllerTestError(['plugin' => 'module:site-logic', 'file' => 'modules/site-logic/Foo.php']);
        $log = errorsControllerTestError(['class' => 'log:application', 'message' => 'Cache miss storm', 'source' => 'log']);
        $this->actingAs(fn() => errorsControllerTestUser($this->grants, [ErrorsController::PERMISSION_VIEW]));

        $html = $this->get('admin/hiccup/all')->assertOk()->content;
        $inbox = Hiccup::getInstance()->getInbox();
        $row = fn(int $id) => '//tr[@data-hc-row="' . $id . '"]';

        foreach ([$site, $module, $log] as $id) {
            expect(errorsControllerTestXpath($html, $row($id) . '//a[@data-hc-row-link]'))->toBe([ErrorHeading::errorHeading($inbox->getError($id))]);
        }

        // "Raised in" is visually hidden, so the line reads "PaymentFailedException · Site code · Pay.php:7".
        expect(errorsControllerTestXpath($html, $row($site) . '//*[@data-hc-row-line]'))->toBe(['PaymentFailedException · Raised in Site code · Pay.php:7'])
            ->and(errorsControllerTestXpath($html, $row($module) . '//*[@data-hc-row-line]'))->toBe(['RuntimeException · Raised in Module: site-logic · Foo.php:12'])
            ->and(errorsControllerTestXpath($html, $row($log) . '//*[@data-hc-row-line]'))->toBe(['Log category application · Raised in Site code'])
            ->and(errorsControllerTestXpath($html, $row($module) . '//*[@data-hc-row-line]/@title'))->toBe(['RuntimeException · Raised in Module: site-logic · modules/site-logic/Foo.php:12'])
            ->and(errorsControllerTestXpath($html, $row($site) . '//strong[@class="hc-row-line-owner"]'))->toBe(['Site code'])
            ->and(errorsControllerTestXpath($html, $row($module) . '//strong[@class="hc-row-line-owner"]'))->toBe(['Module: site-logic'])
            ->and(errorsControllerTestXpath($html, $row($site) . '//span[@class="hc-row-line-lead"]/span[@class="visually-hidden"]'))->toBe(['Raised in'])
            ->and(errorsControllerTestXpath($html, '//*[@data-hc-row-line][contains(@class, "hc-location")]'))->toBe([])
            ->and(errorsControllerTestXpath($html, '//span[contains(@class, "hc-chip--plugin")]'))->toBe([]);
    });

    it('gives the file Raised in names, not a vendor throw site, and the throw site only as thrown at', function() {
        $frames = fn(array ...$frames) => Json::encode(array_map(fn(array $frame) => ['file' => $frame[0], 'line' => $frame[1], 'class' => null, 'function' => 'run'], $frames));
        $site = errorsControllerTestError([
            'class' => 'HeadlessChromium\\Exception\\OperationTimedOut',
            'file' => 'vendor/chrome-php/chrome/src/Exception/OperationTimedOut.php',
            'line' => 20,
            'lastFrames' => $frames(['vendor/chrome-php/chrome/src/Page.php', 88], ['web/index.php', 12], ['modules/Scan.php', 41]),
        ]);
        $module = errorsControllerTestError([
            'plugin' => 'module:site-logic',
            'file' => 'vendor/yiisoft/yii2/db/Schema.php',
            'line' => 677,
            'lastFrames' => $frames(['modules/Pay.php', 3], ['modules/site-logic/Sync.php', 54]),
        ]);
        $nowhere = errorsControllerTestError([
            'file' => 'vendor/yiisoft/yii2/db/Schema.php',
            'line' => 677,
            'lastFrames' => $frames(['web/index.php', 12]),
        ]);
        // A Twig error that wraps another exception stores the throw site first, then the template.
        $template = errorsControllerTestError([
            'file' => 'templates:_broken',
            'line' => 4,
            'lastFrames' => Json::encode([
                ['file' => 'vendor/twig/twig/src/ExpressionParser.php', 'line' => 800, 'thrown' => true],
                ['file' => 'templates:_broken', 'line' => 4, 'class' => null, 'function' => ''],
                ['file' => 'web/index.php', 'line' => 12, 'class' => null, 'function' => 'run'],
            ]),
        ]);
        // Craft's own control panel template is no one's code, but it names the error better than the vendor file that threw.
        $coreTemplate = errorsControllerTestError([
            'file' => 'templates:_layouts/cp',
            'line' => 3,
            'lastFrames' => Json::encode([
                ['file' => 'vendor/craftcms/cms/src/elements/db/ElementQuery.php', 'line' => 1800, 'thrown' => true],
                ['file' => 'templates:_layouts/cp', 'line' => 3, 'class' => null, 'function' => ''],
                ['file' => 'vendor/twig/twig/src/Template.php', 'line' => 393, 'class' => 'Twig\\Template', 'function' => 'display'],
            ]),
        ]);
        $coreTemplateLocation = errorsControllerTestError([
            'file' => 'templates:_layouts/elementindex',
            'line' => 9,
            'lastFrames' => Json::encode([]),
        ]);
        // Blamed on a plugin none of whose frames are in the trace, so a template that is not the plugin's never names it.
        $pluginWithoutFrame = errorsControllerTestError([
            'plugin' => 'link-audit',
            'file' => 'templates:_layouts/cp',
            'line' => 3,
            'lastFrames' => Json::encode([
                ['file' => 'vendor/craftcms/cms/src/elements/db/ElementQuery.php', 'line' => 1800, 'thrown' => true],
                ['file' => 'templates:_layouts/cp', 'line' => 3, 'class' => null, 'function' => ''],
            ]),
        ]);
        $this->actingAs(fn() => errorsControllerTestUser($this->grants, [ErrorsController::PERMISSION_VIEW]));

        $html = $this->get('admin/hiccup/all')->assertOk()->content;
        $line = fn(int $id) => '//tr[@data-hc-row="' . $id . '"]//*[@data-hc-row-line]';

        // The vendor throw sites keep "thrown at", so a file outside the owner's code never reads as its own.
        expect(errorsControllerTestXpath($html, $line($site)))->toBe(['OperationTimedOut · Raised in Site code · Scan.php:41'])
            ->and(errorsControllerTestXpath($html, $line($site) . '/@title'))->toBe(['OperationTimedOut · Raised in Site code · modules/Scan.php:41'])
            ->and(errorsControllerTestXpath($html, $line($module)))->toBe(['RuntimeException · Raised in Module: site-logic · Sync.php:54'])
            ->and(errorsControllerTestXpath($html, $line($nowhere)))->toBe(['RuntimeException · Raised in Site code · thrown at Schema.php:677'])
            ->and(errorsControllerTestXpath($html, $line($nowhere) . '/@title'))->toBe(['RuntimeException · Raised in Site code · thrown at vendor/yiisoft/yii2/db/Schema.php:677'])
            ->and(errorsControllerTestXpath($html, $line($template)))->toBe(['RuntimeException · Raised in Site code · in template _broken:4'])
            ->and(errorsControllerTestXpath($html, $line($coreTemplate)))->toBe(['RuntimeException · Raised in Site code · in template _layouts/cp:3'])
            ->and(errorsControllerTestXpath($html, $line($coreTemplateLocation)))->toBe(['RuntimeException · Raised in Site code · in template _layouts/elementindex:9'])
            ->and(errorsControllerTestXpath($html, $line($pluginWithoutFrame)))->toBe(['RuntimeException · Raised in Link Audit · thrown at ElementQuery.php:1800'])
            ->and(errorsControllerTestXpath($html, $line($pluginWithoutFrame) . '/@title'))->toBe(['RuntimeException · Raised in Link Audit · thrown at vendor/craftcms/cms/src/elements/db/ElementQuery.php:1800'])
            ->and(errorsControllerTestXpath($html, $line($coreTemplate) . '//span[contains(@class, "hc-row-line-sep")]'))->toBe(['· in template'])
            ->and(errorsControllerTestXpath($html, $line($coreTemplate) . '//bdi'))->toBe(['_layouts/'])
            ->and(errorsControllerTestXpath($html, $line($coreTemplate) . '//span[contains(@class, "hc-row-line-base")]'))->toBe(['cp:3'])
            ->and(errorsControllerTestXpath($html, $line($site) . '//span[contains(@class, "hc-row-line-dir")]'))->toBe([])
            ->and(errorsControllerTestXpath($html, $line($site) . '//span[contains(@class, "hc-row-line-tail")]/span[contains(@class, "hc-row-line-base")]'))->toBe(['Scan.php:41'])
            ->and(errorsControllerTestXpath($html, $line($site) . '//span[contains(@class, "hc-row-line-tail")]/span[contains(@class, "hc-row-line-sep")]'))->toBe(['·'])
            ->and(errorsControllerTestXpath($html, $line($nowhere) . '//span[contains(@class, "hc-row-line-tail")]/span[contains(@class, "hc-row-line-sep")]'))->toBe(['· thrown at'])
            ->and(errorsControllerTestXpath($html, $line($nowhere) . '//bdi'))->toBe([])
            ->and(errorsControllerTestXpath($html, $line($nowhere) . '//span[contains(@class, "hc-row-line-base")]'))->toBe(['Schema.php:677']);
    });

    it('shows a PHP file by its name and a template by its whole name, keeping the path in the tooltip and reading backslashes as folder separators', function(string $file, int $line, array $dir, string $base, string $text, string $title) {
        $id = errorsControllerTestError(['file' => $file, 'line' => $line, 'lastFrames' => Json::encode([])]);
        $this->actingAs(fn() => errorsControllerTestUser($this->grants, [ErrorsController::PERMISSION_VIEW]));

        $html = $this->get('admin/hiccup/all')->assertOk()->content;
        $row = '//tr[@data-hc-row="' . $id . '"]//*[@data-hc-row-line]';

        expect(errorsControllerTestXpath($html, $row . '//bdi'))->toBe($dir)
            ->and(errorsControllerTestXpath($html, $row . '//span[contains(@class, "hc-row-line-base")]'))->toBe([$base])
            ->and(errorsControllerTestXpath($html, $row))->toBe([$text])
            ->and(errorsControllerTestXpath($html, $row . '/@title'))->toBe([$title]);
    })->with([
        'in a folder' => ['modules/site-logic/Sync.php', 54, [], 'Sync.php:54', 'RuntimeException · Raised in Site code · Sync.php:54', 'RuntimeException · Raised in Site code · modules/site-logic/Sync.php:54'],
        'at the root' => ['index.php', 3, [], 'index.php:3', 'RuntimeException · Raised in Site code · index.php:3', 'RuntimeException · Raised in Site code · index.php:3'],
        'Windows folder' => ['modules\\site-logic\\Sync.php', 54, [], 'Sync.php:54', 'RuntimeException · Raised in Site code · Sync.php:54', 'RuntimeException · Raised in Site code · modules/site-logic/Sync.php:54'],
        'Windows template name' => ['templates:_partials\\card', 3, ['_partials/'], 'card:3', 'RuntimeException · Raised in Site code · in template _partials/card:3', 'RuntimeException · Raised in Site code · in template _partials/card:3'],
    ]);

    // Only the file reference is in the code face; the class and owner are in the control panel's own.
    it('sets the row line in the control panel face with the owner in semibold and the file reference in the code face', function() {
        $css = (string)file_get_contents(dirname(__DIR__, 2) . '/src/assets/dist/css/cp.css');

        expect($css)->toMatch('/\n\.hc-row-line-owner \{\s*font-weight: 600;/')
            ->and($css)->toMatch('/\n\.hc-row-line-dir,\n\.hc-row-line-base \{\s*font-family: var\(--hc-code-font\);/')
            ->and($css)->toMatch('/table\.data\.hc-inbox-table tbody tr \+ tr > td \{\s*border-block-start-color: var\(--hairline-color\);/')
            ->and($css)->toMatch('/\.hc-inbox-table td\.hc-num \{\s*font-variant-numeric: tabular-nums;/')
            ->and($css)->toMatch('/\.hc-inbox-table td\[data-hc-occurrences\] > strong \{\s*font-size: 15px;\s*font-weight: 600;/');
    });

    // The base name and line never shrink; the directory before them gives way from its start, down to
    // its 3em floor. The line shows only its first line, so a tail that can't fit beside the lead goes
    // whole, separator and all. The outer grid track lets the line ask for its full width without forcing it.
    it('keeps the row line to one line, giving way in the directory first and dropping the tail whole', function() {
        $css = (string)file_get_contents(dirname(__DIR__, 2) . '/src/assets/dist/css/cp.css');

        expect($css)->toMatch('/\.hc-row-line \{[^}]*display: grid;[^}]*grid-template-columns: minmax\(0, max-content\);/')
            ->and($css)->toMatch('/\.hc-row-line-body \{[^}]*flex-wrap: wrap;[^}]*max-height: 1lh;[^}]*overflow: hidden;/')
            ->and($css)->toMatch('/\.hc-row-line-tail \{[^}]*display: grid;[^}]*flex: 1 1 0;[^}]*grid-template-columns: max-content minmax\(auto, max-content\) max-content;/')
            ->and($css)->toMatch('/\.hc-row-line-dir \{[^}]*min-width: 3em;[^}]*direction: rtl;[^}]*text-overflow: ellipsis;/')
            ->and($css)->toMatch('/\.hc-row-line-dir--short \{\s*min-width: max-content;/')
            ->and($css)->toMatch('/table\.data\.hc-inbox-table tbody td\.hc-error-cell \{\s*max-width: none;/')
            ->and($css)->not->toContain('contain: inline-size');
    });

    // The trend sits beside the count it breaks down, and the Impact text beside the error.
    it('has Error, Impact, Last 14 days, Occurrences and Last seen columns, with no Source column and no 30-day sparkline', function() {
        $id = errorsControllerTestError();
        $this->actingAs(fn() => errorsControllerTestUser($this->grants, [ErrorsController::PERMISSION_VIEW, ErrorsController::PERMISSION_MANAGE]));

        $html = $this->get('admin/hiccup')->assertOk()->content;
        $head = '//table[@id="hc-inbox-table"]/thead//th';
        $cells = '//tr[@data-hc-row="' . $id . '"]/td';

        // Each heading's own text, without the trend column's help.
        expect(errorsControllerTestXpath($html, $head . '/text()[normalize-space()][1]'))->toBe(['Error', 'Impact', 'Last 14 days', 'Occurrences', 'Last seen'])
            ->and(errorsControllerTestXpath($html, $cells . '[contains(@class, "hc-error-cell")]/following-sibling::td[1][@data-hc-impact]/following-sibling::td[1][@data-hc-trend]/following-sibling::td[1][@data-hc-occurrences]/following-sibling::td[1][@data-hc-last-seen]'))->toHaveCount(1)
            ->and(errorsControllerTestXpath($html, $head))->toHaveCount(6)
            ->and(errorsControllerTestXpath($html, $head . '[contains(@class, "hc-num")]'))->toBe(['Occurrences', 'Last seen'])
            ->and(errorsControllerTestXpath($html, '//tbody//td[contains(@class, "hc-num")]/@data-hc-occurrences'))->toHaveCount(1)
            ->and(errorsControllerTestXpath($html, '//svg[contains(@class, "hc-spark")]'))->toBe([])
            ->and($html)->not->toContain('Last 30 days');
    });

    it('says who an error affected in the Impact cell', function(array $attributes, array $verdicts, array $expected) {
        $id = errorsControllerTestError($attributes);

        foreach ($verdicts as $verdict => $count) {
            Db::insert(ErrorTagRecord::tableName(), ['errorId' => $id, 'tagKey' => 'visitor', 'tagValue' => $verdict, 'count' => $count]);
        }

        $this->actingAs(fn() => errorsControllerTestUser($this->grants, [ErrorsController::PERMISSION_VIEW]));
        $html = $this->get('admin/hiccup/all')->assertOk()->content;
        $cell = '//tr[@data-hc-row="' . $id . '"]/td[@data-hc-impact]';

        $mix = $cell . '/*[@data-hc-visitor-mix="' . $id . '"]';

        // `heard` is the text a screen reader gets; `seen` leaves out the visually hidden words.
        expect([
            'lead' => errorsControllerTestXpath($html, $cell . '/*[1]'),
            'bold' => errorsControllerTestXpath($html, $cell . '/strong'),
            'seen' => errorsControllerTestXpath(preg_replace('/<span class="visually-hidden">[^<]*<\/span>/', '', $html), $mix . '/span[@data-hc-visitor-part]'),
            'heard' => errorsControllerTestXpath(preg_replace('/<span aria-hidden="true">[^<]*<\/span>/', '', $html), $mix),
        ])->toBe($expected);
    })->with([
        'signed-in users and people' => [['userCount' => 3], [Visitor::USER => 4, Visitor::LIKELY_HUMAN => 2], ['lead' => ['3 signed-in users'], 'bold' => ['3 signed-in users'], 'seen' => ['6 human occurrences'], 'heard' => ['6 human occurrences, signed in or likely human']]],
        'a signed-in user and bots' => [['userCount' => 1], [Visitor::USER => 2, Visitor::BOT => 5], ['lead' => ['1 signed-in user'], 'bold' => ['1 signed-in user'], 'seen' => ['2 human', '5 bot occurrences'], 'heard' => ['2 human occurrences, signed in or likely human, 5 bot occurrences']]],
        'one occurrence from a person and one from a bot' => [['userCount' => 1], [Visitor::USER => 1, Visitor::BOT => 1], ['lead' => ['1 signed-in user'], 'bold' => ['1 signed-in user'], 'seen' => ['1 human', '1 bot occurrence'], 'heard' => ['1 human occurrence, signed in or likely human, 1 bot occurrence']]],
        'nobody signed in' => [[], [Visitor::LIKELY_HUMAN => 7], ['lead' => ['No signed-in users'], 'bold' => [], 'seen' => ['7 human occurrences'], 'heard' => ['7 human occurrences, signed in or likely human']]],
        'some not classified' => [['count' => 10], [Visitor::LIKELY_HUMAN => 4], ['lead' => ['No signed-in users'], 'bold' => [], 'seen' => ['4 human', '6 not classified occurrences'], 'heard' => ['4 human occurrences, signed in or likely human, 6 not classified occurrences, no visitor type recorded']]],
        'known and possible bots' => [[], [Visitor::BOT => 30, Visitor::POSSIBLE_BOT => 10], ['lead' => ['No signed-in users'], 'bold' => [], 'seen' => ['40 bot occurrences'], 'heard' => ['40 bot occurrences, 10 of them from possible bots']]],
        'possible bots only' => [['count' => 3], [Visitor::POSSIBLE_BOT => 3], ['lead' => ['No signed-in users'], 'bold' => [], 'seen' => ['3 possible bot occurrences'], 'heard' => ['3 possible bot occurrences']]],
        'no visitors classified' => [['count' => 5], [], ['lead' => ['No signed-in users'], 'bold' => [], 'seen' => ['5 not classified occurrences'], 'heard' => ['5 not classified occurrences, no visitor type recorded']]],
        'one occurrence' => [[], [Visitor::LIKELY_HUMAN => 1], ['lead' => ['No signed-in users'], 'bold' => [], 'seen' => ['1 human occurrence'], 'heard' => ['1 human occurrence, signed in or likely human']]],
        'console' => [['source' => 'console'], [Visitor::SYSTEM => 2], ['lead' => ['Console command'], 'bold' => [], 'seen' => [], 'heard' => []]],
        'queue' => [['source' => 'queue'], [], ['lead' => ['Queue job'], 'bold' => [], 'seen' => [], 'heard' => []]],
        'log' => [['source' => 'log', 'class' => 'log:application'], [], ['lead' => ['Log message'], 'bold' => [], 'seen' => [], 'heard' => []]],
    ]);

    it('keeps each half of the Impact mix on one line, with the dot between them drawn by CSS and given no text', function() {
        $css = (string)file_get_contents(dirname(__DIR__, 2) . '/src/assets/dist/css/cp.css');

        // An empty alternative text keeps the dot out of what a screen reader says; the hidden comma says it instead.
        expect($css)->toMatch('/\n\.hc-visitor-mix > \* \{[^}]*white-space: nowrap;/')
            ->and($css)->toMatch('/\n\.hc-visitor-mix > \* \+ \*::before \{\s*content: \'\\\\00B7\' \/ \'\';/');
    });

    it('gives the mix of sources in the Impact cell for an error first caught outside a web request and since caught elsewhere too', function() {
        $id = errorsControllerTestError(['source' => 'queue']);
        Db::insert(ErrorTagRecord::tableName(), ['errorId' => $id, 'tagKey' => 'source', 'tagValue' => 'queue', 'count' => 5]);
        Db::insert(ErrorTagRecord::tableName(), ['errorId' => $id, 'tagKey' => 'source', 'tagValue' => 'console', 'count' => 1]);
        $this->actingAs(fn() => errorsControllerTestUser($this->grants, [ErrorsController::PERMISSION_VIEW]));

        $html = $this->get('admin/hiccup/all')->assertOk()->content;

        expect(errorsControllerTestXpath($html, '//tr[@data-hc-row="' . $id . '"]/td[@data-hc-impact]/*[1]'))->toBe(['Queue 5 · Console 1']);
    });

    it('gives the lifetime count, then the last 30 days, or when an error under 30 days old was first seen', function() {
        $now = CarbonImmutable::now('UTC');
        $old = errorsControllerTestError(['count' => 1234, 'firstSeen' => Db::prepareDateForDb($now->subDays(90))]);
        $young = errorsControllerTestError(['count' => 3, 'firstSeen' => Db::prepareDateForDb($now->subDays(3)->subMinutes(5))]);
        Db::delete(ErrorDayRecord::tableName(), ['errorId' => [$old, $young]]);
        Db::insert(ErrorDayRecord::tableName(), ['errorId' => $old, 'day' => $now->subDays(2)->format('Y-m-d'), 'count' => 5]);
        Db::insert(ErrorDayRecord::tableName(), ['errorId' => $old, 'day' => $now->subDays(10)->format('Y-m-d'), 'count' => 1200]);
        $this->actingAs(fn() => errorsControllerTestUser($this->grants, [ErrorsController::PERMISSION_VIEW]));

        $html = $this->get('admin/hiccup')->assertOk()->content;
        $cell = fn(int $id) => '//tr[@data-hc-row="' . $id . '"]/td[@data-hc-occurrences]';

        expect(errorsControllerTestXpath($html, $cell($old) . '/strong'))->toBe(['1,234'])
            ->and(errorsControllerTestXpath($html, $cell($old) . '/div'))->toBe(['1,205 in 30 days'])
            ->and(errorsControllerTestXpath($html, $cell($young) . '/strong'))->toBe(['3'])
            ->and(errorsControllerTestXpath($html, $cell($young) . '/div')[0] ?? '')->toStartWith('First seen ' . TimeLabel::relative($now->subDays(3)->subMinutes(5)) . ' (')
            ->and(errorsControllerTestXpath($html, $cell($young) . '/div/time/@datetime'))->toHaveCount(1);
    });

    // The Last seen column already gives the time, so a second copy of it under the count says nothing.
    it('leaves the first seen time out of the Occurrences cell when it reads the same as the last seen time', function() {
        $now = CarbonImmutable::now('UTC')->startOfMinute();
        $once = errorsControllerTestError(['count' => 1, 'firstSeen' => Db::prepareDateForDb($now->subMinutes(20)), 'lastSeen' => Db::prepareDateForDb($now->subMinutes(20))]);
        $sameMinute = errorsControllerTestError(['count' => 2, 'firstSeen' => Db::prepareDateForDb($now->subHours(3)), 'lastSeen' => Db::prepareDateForDb($now->subHours(3)->addSeconds(20))]);
        $recurring = errorsControllerTestError(['count' => 6, 'firstSeen' => Db::prepareDateForDb($now->subDays(2)), 'lastSeen' => Db::prepareDateForDb($now->subMinutes(10))]);
        $this->actingAs(fn() => errorsControllerTestUser($this->grants, [ErrorsController::PERMISSION_VIEW]));

        $html = $this->get('admin/hiccup')->assertOk()->content;
        $cell = fn(int $id) => '//tr[@data-hc-row="' . $id . '"]/td[@data-hc-occurrences]';

        expect(errorsControllerTestXpath($html, $cell($once)))->toBe(['1'])
            ->and(errorsControllerTestXpath($html, $cell($sameMinute)))->toBe(['2'])
            ->and(errorsControllerTestXpath($html, $cell($recurring) . '/div')[0] ?? '')->toStartWith('First seen ' . TimeLabel::relative($now->subDays(2)) . ' (')
            ->and(errorsControllerTestXpath($html, '//tr[@data-hc-row="' . $once . '"]/td[@data-hc-last-seen]/time'))->toHaveCount(1);
    });

    it('offers the quick filters in order, each a link that turns it on or off and keeps the other filters', function() {
        errorsControllerTestError();
        $this->actingAs(fn() => errorsControllerTestUser($this->grants, [ErrorsController::PERMISSION_VIEW]));

        $html = $this->get('admin/hiccup?search=boom&where=cp&attention=1')->assertOk()->content;
        $chips = '//nav[@aria-label="Quick filters"]/ul[@role="list"]/li/a[@data-hc-quick-chip]';
        $kept = ['search' => 'boom', 'where' => 'cp'];

        expect(errorsControllerTestXpath($html, $chips))->toBe(['Needs attention', 'Affecting signed-in users', 'New today', 'Reopened', 'Rising', 'Hide bot-only errors'])
            ->and(errorsControllerTestXpath($html, $chips . '[@aria-current="true"]/@data-hc-quick-chip'))->toBe(['attention'])
            ->and(errorsControllerTestXpath($html, $chips . '[@aria-current="true"]/span[@aria-hidden="true"]/svg'))->toHaveCount(1)
            ->and(array_map('errorsControllerTestQuery', errorsControllerTestXpath($html, $chips . '/@href')))->toEqual([
                $kept,
                $kept + ['attention' => '1', 'users' => '1'],
                $kept + ['attention' => '1', 'new' => '1'],
                $kept + ['attention' => '1', 'reopened' => '1'],
                $kept + ['attention' => '1', 'rising' => '1'],
                $kept + ['attention' => '1', 'hideBots' => '1'],
            ])
            ->and(errorsControllerTestXpath($html, $chips . '/@href'))->each->toContain('/hiccup/unresolved?');
    });

    it('carries the quick filters through the tabs, the sort menu, the search form, paging and the bulk form', function() {
        for ($i = 0; $i < 26; $i++) {
            errorsControllerTestError(['userCount' => 1, 'siteCount' => 1]);
        }

        $this->actingAs(fn() => errorsControllerTestUser($this->grants, [ErrorsController::PERMISSION_VIEW, ErrorsController::PERMISSION_MANAGE]));

        $html = $this->get('admin/hiccup/all?users=1&noIssue=1&where=site')->assertOk()->content;

        expect(errorsControllerTestQuery(errorsControllerTestXpath($html, '//*[@id="hc-sort-menu"]//a[contains(@class, "menu-item")]/@href')[1] ?? ''))
            ->toEqual(['sort' => 'firstSeen', 'where' => 'site', 'users' => '1', 'noIssue' => '1'])
            ->and(errorsControllerTestQuery(errorsControllerTestXpath($html, '//nav[@aria-label="Pages"]/a/@href')[0] ?? ''))
            ->toEqual(['where' => 'site', 'users' => '1', 'noIssue' => '1', 'page' => '2'])
            ->and(errorsControllerTestXpath($html, '//form[@id="hc-filters"]/div[@class="hc-toolbar-row"]/input[@type="hidden"][not(@disabled)]/@name'))->toBe(['users', 'noIssue'])
            ->and(errorsControllerTestXpath($html, '//form[@id="hc-bulk-form"]/input[@name="users" or @name="noIssue"]/@value'))->toBe(['1', '1']);
    });

    it('turns Needs attention back to the Unresolved tab from Snoozed and Resolved', function() {
        errorsControllerTestError(['status' => Status::RESOLVED]);
        $this->actingAs(fn() => errorsControllerTestUser($this->grants, [ErrorsController::PERMISSION_VIEW]));

        $html = $this->get('admin/hiccup/resolved?users=1')->assertOk()->content;

        expect(errorsControllerTestXpath($html, '//a[@data-hc-quick-chip="attention"]/@href')[0] ?? '')->toContain('/hiccup/unresolved?')
            ->and(errorsControllerTestXpath($html, '//a[@data-hc-quick-chip="users"]/@href')[0] ?? '')->toContain('/hiccup/resolved');
    });

    it('offers No GitHub issue once GitHub issues are set up, or while it is on', function() {
        errorsControllerTestError();
        $this->actingAs(fn() => errorsControllerTestUser($this->grants, [ErrorsController::PERMISSION_VIEW]));
        $chip = '//a[@data-hc-quick-chip="noIssue"]';
        $settings = Hiccup::getInstance()->getSettings();
        $original = $settings->getAttributes();

        try {
            $off = $this->get('admin/hiccup')->assertOk()->content;
            $on = $this->get('admin/hiccup?noIssue=1')->assertOk()->content;
            $settings->githubEnabled = true;
            $settings->githubRepository = 'acme/site';
            $settings->githubToken = 'test-token';
            $configured = $this->get('admin/hiccup')->assertOk()->content;
        } finally {
            foreach ($original as $name => $value) {
                $settings->$name = $value;
            }
        }

        expect(errorsControllerTestXpath($off, $chip))->toBe([])
            ->and(errorsControllerTestXpath($on, $chip . '[@aria-current="true"]'))->toBe(['No GitHub issue'])
            ->and(errorsControllerTestXpath($configured, $chip))->toBe(['No GitHub issue'])
            ->and(errorsControllerTestXpath($configured, '//ul[@class="hc-quick-list"]/li[last()]/a/@data-hc-quick-chip'))->toBe(['noIssue']);
    });

    it('lists why each row needs attention in the Needs attention view only', function() {
        $id = errorsControllerTestError(['userCount' => 2, 'firstSeen' => Db::prepareDateForDb(CarbonImmutable::now('UTC')->subHours(2))]);
        $this->actingAs(fn() => errorsControllerTestUser($this->grants, [ErrorsController::PERMISSION_VIEW]));

        $attention = $this->get('admin/hiccup?attention=1')->assertOk()->content;
        $plain = $this->get('admin/hiccup')->assertOk()->content;
        $reasons = '//tr[@data-hc-row="' . $id . '"]//p[@data-hc-reasons]';

        // The user count belongs to the Impact cell alone, so the users reason carries no count, and
        // the New reason leaves out the first-seen time the Occurrences cell already gives.
        expect(errorsControllerTestXpath($attention, $reasons . '/span[@data-hc-reason]/@data-hc-reason'))->toBe(['users', 'new'])
            ->and(errorsControllerTestXpath($attention, $reasons . '/span[@data-hc-reason]'))->toBe(['Affects signed-in users', 'New'])
            ->and(errorsControllerTestXpath($attention, '//tr[@data-hc-row="' . $id . '"]/td[contains(@class, "hc-error-cell")]'))->each->not->toContain('2 signed-in')
            ->and(errorsControllerTestXpath($attention, '//tr[@data-hc-row="' . $id . '"]/td[@data-hc-impact]/strong'))->toBe(['2 signed-in users'])
            ->and(errorsControllerTestXpath($attention, $reasons . '/span[contains(@class, "visually-hidden")][1]'))->toBe(['Needs attention:'])
            ->and(errorsControllerTestXpath($attention, $reasons . '//*[contains(@class, "cp-icon")]'))->toBe([])
            ->and(errorsControllerTestXpath($plain, $reasons))->toBe([]);
    });

    it('gives a row that needs attention for its signed-in users alone a reason without a count', function() {
        $id = errorsControllerTestError(['userCount' => 3, 'firstSeen' => Db::prepareDateForDb(CarbonImmutable::now('UTC')->subDays(5))]);
        $this->actingAs(fn() => errorsControllerTestUser($this->grants, [ErrorsController::PERMISSION_VIEW]));

        $html = $this->get('admin/hiccup?attention=1')->assertOk()->content;
        $reasons = '//tr[@data-hc-row="' . $id . '"]//p[@data-hc-reasons]';

        expect(errorsControllerTestXpath($html, $reasons . '/span[@data-hc-reason]/@data-hc-reason'))->toBe(['users'])
            ->and(errorsControllerTestXpath($html, $reasons))->toBe(['Needs attention: Affects signed-in users'])
            ->and(errorsControllerTestXpath($html, $reasons))->each->not->toContain('3');
    });

    it('sets the reasons as a muted line', function() {
        $css = (string)file_get_contents(dirname(__DIR__, 2) . '/src/assets/dist/css/cp.css');

        expect($css)->toMatch('/\n\.hc-reasons \{[^}]*color: var\(--light-text-color\);/')
            ->and($css)->not->toContain('hc-reasons-icon');
    });

    it('says why the list is empty, naming Needs attention when that is the only filter', function(string $query, string $message) {
        $this->actingAs(fn() => errorsControllerTestUser($this->grants, [ErrorsController::PERMISSION_VIEW]));

        $html = $this->get('admin/hiccup' . $query)->assertOk()->content;

        expect(errorsControllerTestXpath($html, '//div[@class="zilch"]/p'))->toBe([$message])
            ->and(errorsControllerTestXpath($html, '//nav[@aria-label="Quick filters"]//a'))->toHaveCount(6);
    })->with([
        'nothing' => ['', 'No unresolved errors. Nothing needs looking at.'],
        'attention' => ['?attention=1', 'Nothing needs attention right now.'],
        'attention and a chip' => ['?attention=1&rising=1', 'No errors match these filters. Clear search and filters'],
    ]);

    it('offers to clear the search and filters when they match nothing, keeping the tab and the sort', function(string $query, bool $offered) {
        $this->actingAs(fn() => errorsControllerTestUser($this->grants, [ErrorsController::PERMISSION_VIEW]));

        $html = $this->get('admin/hiccup/resolved' . $query)->assertOk()->content;
        $href = errorsControllerTestXpath($html, '//div[@class="zilch"]//a[@data-hc-clear-all]/@href');

        expect($href)->toHaveCount($offered ? 1 : 0);

        if ($offered) {
            expect(errorsControllerTestQuery($href[0]))->toBe(['sort' => 'count'])
                ->and(parse_url($href[0], PHP_URL_PATH))->toEndWith('/hiccup/resolved')
                ->and(errorsControllerTestXpath($html, '//div[@class="zilch"]//a[@data-hc-clear-all]'))->toBe(['Clear search and filters']);
        }
    })->with([
        'a search and a chip' => ['?search=nomatchanywhere&rising=1&hideBots=1&sort=count', true],
        'nothing to clear' => ['?sort=count', false],
    ]);

    // Craft turns a `.info` element into its info button and popover; without script the noscript copy stands in.
    it('defines every quick filter in Craft’s info popover beside them, and again for a browser without script', function() {
        $this->actingAs(fn() => errorsControllerTestUser($this->grants, [ErrorsController::PERMISSION_VIEW]));

        $html = $this->get('admin/hiccup')->assertOk()->content;
        $issues = $this->get('admin/hiccup?noIssue=1')->assertOk()->content;
        $css = (string)file_get_contents(dirname(__DIR__, 2) . '/src/assets/dist/css/cp.css');
        $info = '//div[contains(@class, "hc-quick")]/nav[@aria-label="Quick filters"]/following-sibling::*[1][self::div][@class="info"]';
        $chips = ['Needs attention', 'Affecting signed-in users', 'New today', 'Reopened', 'Rising', 'Hide bot-only errors'];

        expect(errorsControllerTestXpath($html, $info . '/dl/dt'))->toBe($chips)
            ->and(errorsControllerTestXpath($html, $info . '/dl/dd'))->toHaveCount(6)
            ->and(errorsControllerTestXpath($html, $info . '/dl/dd[3]')[0] ?? '')->toStartWith('First seen in the last 24 hours')
            ->and(errorsControllerTestXpath($html, '//noscript[@data-hc-definitions]/dl/dt'))->toBe($chips)
            ->and(errorsControllerTestXpath($issues, $info . '/dl/dt[last()]'))->toBe(['No GitHub issue'])
            ->and(errorsControllerTestXpath($html, '//*[contains(@class, "fieldtoggle")] | //*[@id="hc-definitions"]'))->toBe([])
            ->and($html)->not->toContain('What do these mean?')
            ->and($html)->not->toContain('Users: people signed in')
            ->and($css)->not->toContain('hc-definitions');
    });

    it('offers Reopen in the bulk bar on the Resolved and Snoozed tabs only', function(string $tab, bool $reopen) {
        errorsControllerTestError(['status' => match ($tab) {
            'resolved' => Status::RESOLVED,
            'snoozed' => Status::SNOOZED,
            default => Status::UNRESOLVED,
        }, 'snoozedUntil' => $tab === 'snoozed' ? Db::prepareDateForDb(CarbonImmutable::now('UTC')->addDay()) : null]);
        $this->actingAs(fn() => errorsControllerTestUser($this->grants, [ErrorsController::PERMISSION_VIEW, ErrorsController::PERMISSION_MANAGE]));

        $html = $this->get('admin/hiccup/' . $tab)->assertOk()->content;

        expect(errorsControllerTestXpath($html, '//div[@id="hc-bulk-bar"]/button[@type="submit"]'))
            ->toBe($reopen ? ['Resolve', 'Reopen', 'Delete'] : ['Resolve', 'Delete']);
    })->with([
        'unresolved' => ['unresolved', false],
        'snoozed' => ['snoozed', true],
        'resolved' => ['resolved', true],
        'all' => ['all', false],
    ]);

    it('asks before selecting every matching error, naming how many and the filters', function() {
        for ($i = 0; $i < 26; $i++) {
            errorsControllerTestError(['message' => 'boom ' . $i, 'userCount' => 1, 'siteCount' => 1]);
        }

        $this->actingAs(fn() => errorsControllerTestUser($this->grants, [ErrorsController::PERMISSION_VIEW, ErrorsController::PERMISSION_MANAGE]));

        $html = $this->get('admin/hiccup?search=boom&users=1&where=site')->assertOk()->content;

        expect(errorsControllerTestXpath($html, '//button[@id="hc-select-matching"]/@data-hc-confirm'))->toBe([
            'Select all 26 errors that match Unresolved, Affecting signed-in users, Where: Front end, Search: “boom”? Bulk actions then change every one of them, not only this page.',
        ]);
    });
});
