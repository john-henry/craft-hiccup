<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

// The Error history screen on the user edit page, who may reach it and what it
// opens, the inbox filtered to one user, and the removal of the sidebar panel
// and its setting that the screen replaced.

use Carbon\CarbonImmutable;
use craft\controllers\UsersController as CraftUsersController;
use craft\elements\User;
use craft\enums\CmsEdition;
use craft\events\AuthorizationCheckEvent;
use craft\events\DefineEditUserScreensEvent;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use craft\services\Elements;
use craft\services\UserPermissions;
use craft\web\Request;
use craft\web\Response;
use johnhenry\hiccup\controllers\ErrorsController;
use johnhenry\hiccup\controllers\UserErrorsController;
use johnhenry\hiccup\Hiccup;
use johnhenry\hiccup\models\SettingsModel;
use johnhenry\hiccup\records\ErrorRecord;
use johnhenry\hiccup\records\ErrorTagRecord;
use johnhenry\hiccup\records\ErrorUserRecord;
use johnhenry\hiccup\records\OccurrenceRecord;
use johnhenry\hiccup\services\Inbox;
use johnhenry\hiccupcore\Status;
use markhuot\craftpest\http\RequestBuilder;
use yii\base\Event;
use yii\log\Logger;
use yii\web\ForbiddenHttpException;
use yii\web\HttpException;

const USER_SCREEN_TEST_BOTH = [ErrorsController::PERMISSION_VIEW, ErrorsController::PERMISSION_VIEW_USERS];

// Craft's own gate on a plugin's control panel section, which the inbox and error pages sit behind.
const USER_SCREEN_TEST_SECTION = 'accessPlugin-hiccup';

beforeEach(function() {
    $this->originalEdition = Craft::$app->edition;
    Craft::$app->edition = CmsEdition::Pro;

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
    if (isset($this->authorizeView)) {
        Event::off(Elements::class, Elements::EVENT_AUTHORIZE_VIEW, $this->authorizeView);
    }

    Craft::$app->set('userPermissions', $this->originalPermissions);
    Craft::$app->edition = $this->originalEdition;
});

/**
 * Saves a user holding the given permissions, on top of control panel access.
 *
 * @param ArrayObject<int, string[]> $grants The stand-in permission store.
 * @param string[] $permissions The permission names.
 * @param bool $admin Whether the user is an admin.
 * @return User The saved user.
 */
function userScreenTestUser(ArrayObject $grants, array $permissions, bool $admin = false): User
{
    $user = new User();
    $user->username = 'user-screen-test-' . StringHelper::randomString(10);
    $user->email = $user->username . '@example.test';
    $user->fullName = 'Niamh Walsh';
    $user->admin = $admin;

    expect(Craft::$app->getElements()->saveElement($user))->toBeTrue();

    $grants[$user->id] = array_merge(['accessCp'], $permissions);

    return $user;
}

/**
 * Records an error against a user.
 *
 * @param User $user The affected user.
 * @param array<string, mixed> $attributes Error column overrides.
 * @param array<string, mixed> $row Affected-user row overrides.
 * @return int The error id.
 */
function userScreenTestError(User $user, array $attributes = [], array $row = []): int
{
    $now = Db::prepareDateForDb(CarbonImmutable::now('UTC'));

    Db::insert(ErrorRecord::tableName(), array_merge([
        'fingerprint' => sha1(StringHelper::randomString(20)),
        'class' => 'App\\ScreenProbeException',
        'message' => 'Screen test boom',
        'file' => 'modules/members/Foo.php',
        'line' => 12,
        'source' => 'web',
        'environment' => 'test',
        'status' => Status::UNRESOLVED,
        'count' => 3,
        'firstSeen' => $now,
        'lastSeen' => $now,
        'lastFrames' => '[]',
        'dateCreated' => $now,
        'dateUpdated' => $now,
        'uid' => StringHelper::UUID(),
    ], $attributes));

    $id = (int)Craft::$app->getDb()->getLastInsertID(ErrorRecord::tableName());

    Db::insert(ErrorUserRecord::tableName(), array_merge([
        'errorId' => $id,
        'userId' => $user->id,
        'count' => 3,
        'firstSeen' => $now,
        'lastSeen' => $now,
        'lastMethod' => 'GET',
    ], $row));

    return $id;
}

/**
 * Stores an occurrence of an error, by a user or by nobody signed in.
 *
 * @param int $errorId The error id.
 * @param User|null $user The user, or null for nobody signed in.
 * @param string $at When it happened, as the database stores it.
 * @return int The occurrence id.
 */
function userScreenTestOccurrence(int $errorId, ?User $user, string $at): int
{
    Db::insert(OccurrenceRecord::tableName(), [
        'errorId' => $errorId,
        'occurredAt' => $at,
        'source' => 'web',
        'message' => 'Screen test boom',
        'url' => 'https://example.test/library',
        'userId' => $user?->id,
        'frames' => '[]',
    ]);

    return (int)Craft::$app->getDb()->getLastInsertID(OccurrenceRecord::tableName());
}

/**
 * Returns the text of the first node a query finds, with its white space collapsed.
 *
 * @param DOMXPath $xpath The page.
 * @param string $query The query.
 * @return string|null
 */
function userScreenTestText(DOMXPath $xpath, string $query): ?string
{
    $node = $xpath->query($query)->item(0);

    return $node === null ? null : trim((string)preg_replace('/\s+/u', ' ', $node->textContent));
}

/**
 * Returns the status a control panel page answers with, catching the HTTP exceptions craft-pest lets through.
 *
 * @param string $url The URL.
 * @return int
 */
function userScreenTestCode(string $url): int
{
    Craft::$app->set('response', Craft::createObject(Response::class));

    try {
        return test()->get($url)->getStatusCode();
    } catch (HttpException $e) {
        return $e->statusCode;
    }
}

/**
 * Returns a date some hours ago, as the database stores it.
 *
 * @param float $hours How many hours ago.
 * @return string
 */
function userScreenTestAgo(float $hours): string
{
    return Db::prepareDateForDb(CarbonImmutable::now('UTC')->subMinutes((int)round($hours * 60)));
}

/**
 * Requests a control panel page and returns its HTML.
 *
 * The test harness copies the last response's behaviors onto the next one,
 * and a control panel screen's leftover behaviors leave the next screen with
 * no content, so each request starts from a fresh response. The harness
 * also takes the path as given rather than reading a page segment such as
 * `/p2` off it as Craft does, so a later page is set on the request the way
 * Craft sets it. Craft builds page links from the server's raw query string,
 * which the harness leaves unset, so it is set for the request.
 *
 * @param string $url The URL.
 * @param int $page The page number.
 * @return string
 */
function userScreenTestGet(string $url, int $page = 1): string
{
    Craft::$app->set('response', Craft::createObject(Response::class));
    $builder = test()->http('get', $url);

    if ($page > 1) {
        $request = Closure::bind(fn() => $this->request, $builder, RequestBuilder::class)();
        Closure::bind(fn() => $this->_pageNum = $page, $request, Request::class)();
    }

    $queryString = $_SERVER['QUERY_STRING'] ?? null;
    $_SERVER['QUERY_STRING'] = (string)parse_url($url, PHP_URL_QUERY);

    try {
        return (string)$builder->send()->assertOk()->content;
    } finally {
        if ($queryString === null) {
            unset($_SERVER['QUERY_STRING']);
        } else {
            $_SERVER['QUERY_STRING'] = $queryString;
        }
    }
}

/**
 * Returns the status a control panel page answers with, 403 when access is refused.
 *
 * @param string $url The URL.
 * @return int
 */
function userScreenTestStatus(string $url): int
{
    Craft::$app->set('response', Craft::createObject(Response::class));

    try {
        return test()->get($url)->getStatusCode();
    } catch (ForbiddenHttpException) {
        return 403;
    }
}

/**
 * Parses a page for XPath queries.
 *
 * @param string $html The page.
 * @return DOMXPath
 */
function userScreenTestXpath(string $html): DOMXPath
{
    $dom = new DOMDocument();
    @$dom->loadHTML($html);

    return new DOMXPath($dom);
}

/**
 * Returns the error ids of the screen's rows, in order.
 *
 * @param string $html The page.
 * @return int[]
 */
function userScreenTestRows(string $html): array
{
    $ids = [];

    foreach (userScreenTestXpath($html)->query('//tr[@data-hc-user-error]') as $row) {
        $ids[] = (int)$row->getAttribute('data-hc-user-error');
    }

    return $ids;
}

/**
 * Fires Craft's define-edit-screens event as the user edit page does.
 *
 * @param User $currentUser The viewer.
 * @param User $editedUser The user being edited.
 * @return array<string, array<string, mixed>> The screens.
 */
function userScreenTestScreens(User $currentUser, User $editedUser): array
{
    $event = new DefineEditUserScreensEvent([
        'currentUser' => $currentUser,
        'editedUser' => $editedUser,
        'screens' => ['profile' => ['label' => 'Profile']],
    ]);
    Event::trigger(CraftUsersController::class, CraftUsersController::EVENT_DEFINE_EDIT_SCREENS, $event);

    return $event->screens;
}

describe('The menu item', function() {
    it('is offered only to a viewer who may view errors and see affected users', function(array $permissions, bool $shown) {
        $member = userScreenTestUser($this->grants, []);
        $viewer = userScreenTestUser($this->grants, $permissions);
        $screens = userScreenTestScreens($viewer, $member);

        expect(array_key_exists(UserErrorsController::SCREEN, $screens))->toBe($shown)
            ->and(array_key_exists('profile', $screens))->toBeTrue();

        if ($shown) {
            expect($screens[UserErrorsController::SCREEN])->toBe(['label' => 'Error history']);
        }
    })->with([
        'both permissions' => [USER_SCREEN_TEST_BOTH, true],
        'view only' => [[ErrorsController::PERMISSION_VIEW], false],
        'view-users only' => [[ErrorsController::PERMISSION_VIEW_USERS], false],
        'neither' => [[], false],
        'Craft user permissions only' => [['viewUsers', 'editUsers', 'administrateUsers'], false],
        'view, manage and request details, without view-users' => [[ErrorsController::PERMISSION_VIEW, ErrorsController::PERMISSION_MANAGE, ErrorsController::PERMISSION_VIEW_REQUEST], false],
    ]);

    it('is offered to an admin', function() {
        $member = userScreenTestUser($this->grants, []);
        $admin = userScreenTestUser($this->grants, [], true);

        expect(userScreenTestScreens($admin, $member))->toHaveKey(UserErrorsController::SCREEN);
    });

    it('is not offered on a user that has not been saved yet', function() {
        $viewer = userScreenTestUser($this->grants, USER_SCREEN_TEST_BOTH);
        $draft = new User();
        $draft->draftId = 1;

        expect($draft->getIsUnpublishedDraft())->toBeTrue()
            ->and(userScreenTestScreens($viewer, $draft))->not->toHaveKey(UserErrorsController::SCREEN);
    });

    it('shows in the account menu of another user and of the viewer own account', function() {
        $member = userScreenTestUser($this->grants, []);
        $viewer = userScreenTestUser($this->grants, [...USER_SCREEN_TEST_BOTH, 'viewUsers']);
        $this->actingAs(fn() => $viewer);

        $other = userScreenTestXpath(userScreenTestGet('admin/users/' . $member->id . '/addresses'));
        $own = userScreenTestXpath(userScreenTestGet('admin/myaccount/addresses'));

        expect(trim((string)$other->query('//a[contains(@href, "/users/' . $member->id . '/hiccup")]')->item(0)?->textContent))->toBe('Error history')
            ->and(trim((string)$own->query('//a[contains(@href, "/myaccount/hiccup")]')->item(0)?->textContent))->toBe('Error history');
    });

    it('is left out of the account menu without the view-users permission', function() {
        $member = userScreenTestUser($this->grants, []);
        $viewer = userScreenTestUser($this->grants, [ErrorsController::PERMISSION_VIEW, 'viewUsers']);
        $this->actingAs(fn() => $viewer);

        $html = userScreenTestGet('admin/users/' . $member->id . '/addresses');

        expect(userScreenTestXpath($html)->query('//a[contains(@href, "/hiccup")]')->length)->toBe(0);
    });
});

describe('The action', function() {
    it('refuses a viewer without both Hiccup permissions, on both routes', function(array $permissions) {
        $member = userScreenTestUser($this->grants, []);
        userScreenTestError($member);
        $viewer = userScreenTestUser($this->grants, [...$permissions, 'viewUsers']);
        $this->actingAs(fn() => $viewer);

        expect(userScreenTestStatus('admin/users/' . $member->id . '/hiccup'))->toBe(403)
            ->and(userScreenTestStatus('admin/myaccount/hiccup'))->toBe(403);
    })->with([
        'view only' => [[ErrorsController::PERMISSION_VIEW]],
        'view-users only' => [[ErrorsController::PERMISSION_VIEW_USERS]],
        'neither' => [[]],
        'Craft user permissions only' => [['editUsers', 'administrateUsers']],
        'view, manage and request details, without view-users' => [[ErrorsController::PERMISSION_VIEW, ErrorsController::PERMISSION_MANAGE, ErrorsController::PERMISSION_VIEW_REQUEST]],
    ]);

    it('follows Craft rules for viewing another user, an admin included, as the Addresses screen does', function(array $craftPermissions, int $status) {
        $admin = userScreenTestUser($this->grants, [], true);
        userScreenTestError($admin);
        $viewer = userScreenTestUser($this->grants, [...USER_SCREEN_TEST_BOTH, ...$craftPermissions]);
        $this->actingAs(fn() => $viewer);

        expect(userScreenTestStatus('admin/users/' . $admin->id . '/addresses'))->toBe($status)
            ->and(userScreenTestStatus('admin/users/' . $admin->id . '/hiccup'))->toBe($status)
            ->and(userScreenTestStatus('admin/myaccount/hiccup'))->toBe(200);
    })->with([
        'without viewUsers' => [[], 403],
        'with viewUsers' => [['viewUsers'], 200],
    ]);

    it('refuses a user an authorization listener hides from the viewer', function() {
        $member = userScreenTestUser($this->grants, []);
        $viewer = userScreenTestUser($this->grants, [...USER_SCREEN_TEST_BOTH, 'viewUsers']);
        $this->actingAs(fn() => $viewer);

        $this->authorizeView = function(AuthorizationCheckEvent $event) use ($member) {
            if ($event->element->id === $member->id) {
                $event->authorized = false;
            }
        };
        Event::on(Elements::class, Elements::EVENT_AUTHORIZE_VIEW, $this->authorizeView);

        expect(userScreenTestStatus('admin/users/' . $member->id . '/hiccup'))->toBe(403);
    });

    it('renders on both routes', function() {
        $member = userScreenTestUser($this->grants, []);
        $memberError = userScreenTestError($member);
        $viewer = userScreenTestUser($this->grants, [...USER_SCREEN_TEST_BOTH, 'viewUsers']);
        $viewerError = userScreenTestError($viewer, ['class' => 'App\\OwnProbeException']);
        $this->actingAs(fn() => $viewer);

        $other = userScreenTestGet('admin/users/' . $member->id . '/hiccup');
        $own = userScreenTestGet('admin/myaccount/hiccup');

        expect(userScreenTestRows($other))->toBe([$memberError])
            ->and(userScreenTestRows($own))->toBe([$viewerError])
            ->and(userScreenTestXpath($own)->query('//title')->item(0)?->textContent)->toContain('Error history')
            ->and(userScreenTestXpath($other)->query('//title')->item(0)?->textContent)->toContain('Niamh Walsh - Error history');
    });
});

describe('The content', function() {
    beforeEach(function() {
        $this->member = userScreenTestUser($this->grants, []);
        $this->viewer = userScreenTestUser($this->grants, [...USER_SCREEN_TEST_BOTH, 'viewUsers']);
        $viewer = $this->viewer;
        $this->actingAs(fn() => $viewer);
        $this->screen = 'admin/users/' . $this->member->id . '/hiccup';
    });

    it('lists each error with its heading, the last page under it, its status, the user own count and last seen', function() {
        $id = userScreenTestError($this->member, [], ['count' => 6, 'lastUrl' => 'https://example.test/library?token=abc#top', 'lastSeen' => userScreenTestAgo(0.5)]);
        userScreenTestOccurrence($id, $this->member, userScreenTestAgo(0.5));
        $html = userScreenTestGet($this->screen);
        $xpath = userScreenTestXpath($html);
        $row = '//tr[@data-hc-user-error="' . $id . '"]';
        $cells = $xpath->query($row . '/td');

        expect(array_map(fn(DOMNode $th) => trim($th->firstChild?->textContent ?? ''), iterator_to_array($xpath->query('//table[@id="hc-user-errors-table"]/thead//th'))))->toBe(['Error', 'Issue status', 'Occurrences', 'Last seen'])
            ->and(userScreenTestText($xpath, '//th[@data-hc-user-errors-status-head]/span[@class="info"]'))->toBe('The state of the issue in Hiccup, not whether this user’s problem is resolved.')
            ->and($xpath->query('//th[@data-hc-user-errors-status-head][@scope="col"]')->length)->toBe(1)
            ->and($xpath->query($row . '/th[@scope="row"]//a[contains(@href, "hiccup/errors/' . $id . '")]')->item(0)?->textContent)->toBe('Screen test boom')
            ->and(userScreenTestText($xpath, $row . '//*[@data-hc-user-error-line]'))->toBe('Last page /library')
            ->and($xpath->query($row . '//*[@data-hc-user-error-line]//*[contains(@class, "hc-user-error-path")]')->length)->toBe(1)
            ->and($xpath->query($row . '/th')->item(0)?->textContent)->not->toContain('Unresolved')
            ->and(trim((string)$cells->item(0)?->textContent))->toBe('Unresolved')
            ->and($xpath->query($row . '/td[1]/span[@class="status red"]')->length)->toBe(1)
            ->and(trim((string)$cells->item(1)?->textContent))->toBe('6')
            ->and($cells->item(1)?->getAttribute('class'))->toBe('hc-num')
            ->and($cells->item(2)?->getAttribute('class'))->toBe('hc-num')
            ->and($xpath->query($row . '/td//time')->item(0)?->textContent)->toStartWith('30 min ago')
            ->and($xpath->query($row . '//*[@data-hc-user-error-expired]')->length)->toBe(0)
            ->and($html)->not->toContain('token=abc');
    });

    it('shows each status with Craft own status dot in its own column, and an expired snooze as unresolved', function() {
        $ids = [
            'unresolved' => userScreenTestError($this->member, [], ['lastSeen' => userScreenTestAgo(1)]),
            'resolved' => userScreenTestError($this->member, ['status' => Status::RESOLVED], ['lastSeen' => userScreenTestAgo(2)]),
            'snoozed' => userScreenTestError($this->member, ['status' => Status::SNOOZED, 'snoozedUntil' => Db::prepareDateForDb(CarbonImmutable::now('UTC')->addDay())], ['lastSeen' => userScreenTestAgo(3)]),
            'expired' => userScreenTestError($this->member, ['status' => Status::SNOOZED, 'snoozedUntil' => Db::prepareDateForDb(CarbonImmutable::now('UTC')->subHour())], ['lastSeen' => userScreenTestAgo(4)]),
        ];
        $xpath = userScreenTestXpath(userScreenTestGet($this->screen));
        $cell = fn(int $id) => '//tr[@data-hc-user-error="' . $id . '"]/td[@data-hc-user-error-status]';

        expect(userScreenTestText($xpath, $cell($ids['unresolved'])))->toBe('Unresolved')
            ->and(userScreenTestText($xpath, $cell($ids['resolved'])))->toBe('Resolved')
            ->and(userScreenTestText($xpath, $cell($ids['snoozed'])))->toBe('Snoozed')
            ->and(userScreenTestText($xpath, $cell($ids['expired'])))->toBe('Unresolved')
            ->and($xpath->query($cell($ids['resolved']) . '/span[@class="status green"]')->length)->toBe(1)
            ->and($xpath->query($cell($ids['snoozed']) . '/span[@class="status orange"]')->length)->toBe(1);
    });

    it('keeps the New chip on a new error, beside its heading', function() {
        $id = userScreenTestError($this->member, ['firstSeen' => userScreenTestAgo(2)], ['lastSeen' => userScreenTestAgo(1)]);
        $old = userScreenTestError($this->member, ['firstSeen' => userScreenTestAgo(24 * 5)], ['lastSeen' => userScreenTestAgo(1)]);
        $xpath = userScreenTestXpath(userScreenTestGet($this->screen));

        expect(userScreenTestText($xpath, '//tr[@data-hc-user-error="' . $id . '"]/th/span[contains(@class, "hc-chip--new")]'))->toBe('New')
            ->and($xpath->query('//tr[@data-hc-user-error="' . $old . '"]//*[contains(@class, "hc-chip")]')->length)->toBe(0);
    });

    it('says when no page was recorded', function() {
        $id = userScreenTestError($this->member, ['source' => 'console']);
        userScreenTestOccurrence($id, $this->member, userScreenTestAgo(0));
        $xpath = userScreenTestXpath(userScreenTestGet($this->screen));

        expect(userScreenTestText($xpath, '//tr[@data-hc-user-error="' . $id . '"]//*[@data-hc-user-error-line]'))->toBe('No page recorded');
    });

    it('says plainly, as a small note with an info icon on the row own line, when none of the user occurrences of an error is still stored', function() {
        $kept = userScreenTestError($this->member, [], ['lastUrl' => 'https://example.test/kept', 'lastSeen' => userScreenTestAgo(1)]);
        userScreenTestOccurrence($kept, $this->member, userScreenTestAgo(1));
        $gone = userScreenTestError($this->member, [], ['lastUrl' => 'https://example.test/gone', 'lastSeen' => userScreenTestAgo(2)]);
        // Another user's occurrence of the same error doesn't count as this user's.
        userScreenTestOccurrence($gone, null, userScreenTestAgo(2));
        $xpath = userScreenTestXpath(userScreenTestGet($this->screen));
        $note = '//tr[@data-hc-user-error="' . $gone . '"]/th/*[@data-hc-user-error-line]/span[@data-hc-user-error-expired]';

        expect(userScreenTestText($xpath, '//tr[@data-hc-user-error="' . $gone . '"]//*[@data-hc-user-error-line]'))->toBe('Last page /gone. Occurrence details no longer kept')
            ->and(userScreenTestText($xpath, $note))->toBe('Occurrence details no longer kept')
            ->and($xpath->query($note)->item(0)?->getAttribute('class'))->toBe('hc-user-error-expired')
            ->and($xpath->query($note . '/span[@aria-hidden="true"][@class="hc-user-error-expired-icon"]/svg')->length)->toBe(1)
            ->and($xpath->query($note . '[ancestor-or-self::*[@hidden or contains(@class, "visually-hidden")]]')->length)->toBe(0)
            ->and($xpath->query('//tr[@data-hc-user-error="' . $kept . '"]//*[@data-hc-user-error-expired]')->length)->toBe(0);
    });

    it('lists the most recently hit first', function() {
        $middle = userScreenTestError($this->member, [], ['lastSeen' => userScreenTestAgo(2)]);
        $newest = userScreenTestError($this->member, [], ['lastSeen' => userScreenTestAgo(1)]);
        $oldest = userScreenTestError($this->member, [], ['lastSeen' => userScreenTestAgo(3)]);

        expect(userScreenTestRows(userScreenTestGet($this->screen)))->toBe([$newest, $middle, $oldest]);
    });

    it('lists the most often hit first when sorted by frequency, the most recent first among equals', function() {
        $rare = userScreenTestError($this->member, [], ['count' => 1, 'lastSeen' => userScreenTestAgo(1)]);
        $oftenOlder = userScreenTestError($this->member, [], ['count' => 9, 'lastSeen' => userScreenTestAgo(5)]);
        $oftenNewer = userScreenTestError($this->member, [], ['count' => 9, 'lastSeen' => userScreenTestAgo(3)]);
        $middle = userScreenTestError($this->member, [], ['count' => 4, 'lastSeen' => userScreenTestAgo(2)]);

        $html = userScreenTestGet($this->screen . '?sort=frequent');
        $selected = userScreenTestXpath($html)->query('//select[@name="sort"]/option[@selected]')->item(0);

        expect(userScreenTestRows($html))->toBe([$oftenNewer, $oftenOlder, $middle, $rare])
            ->and($selected?->getAttribute('value'))->toBe('frequent')
            ->and(userScreenTestRows(userScreenTestGet($this->screen . '?sort=bogus')))->toBe([$rare, $middle, $oftenNewer, $oftenOlder]);
    });

    it('sums up the period above the table: issues, occurrences, unresolved and last encountered, whatever the status filter', function(string $query) {
        $latest = userScreenTestAgo(1);
        userScreenTestError($this->member, [], ['count' => 5, 'lastSeen' => $latest]);
        userScreenTestError($this->member, ['status' => Status::RESOLVED], ['count' => 2, 'lastSeen' => userScreenTestAgo(48)]);
        userScreenTestError($this->member, ['status' => Status::SNOOZED, 'snoozedUntil' => Db::prepareDateForDb(CarbonImmutable::now('UTC')->subHour())], ['count' => 3, 'lastSeen' => userScreenTestAgo(24 * 10)]);
        userScreenTestError($this->member, ['status' => Status::SNOOZED, 'snoozedUntil' => Db::prepareDateForDb(CarbonImmutable::now('UTC')->addDay())], ['count' => 1, 'lastSeen' => userScreenTestAgo(24 * 20)]);
        // Outside the 30-day period, and a stub with no details: counted in neither.
        userScreenTestError($this->member, [], ['count' => 7, 'lastSeen' => userScreenTestAgo(24 * 40)]);
        userScreenTestError($this->member, [], ['count' => 4, 'lastSeen' => null]);
        // Another user's rows on the same kind of error stay out.
        userScreenTestError($this->viewer, [], ['count' => 50, 'lastSeen' => userScreenTestAgo(1)]);

        $xpath = userScreenTestXpath(userScreenTestGet($this->screen . '?period=30' . $query));
        $figure = fn(string $key) => userScreenTestText($xpath, '//*[@data-hc-user-errors-figures]//*[@data-hc-user-figure="' . $key . '"]/dd');

        expect(userScreenTestText($xpath, '//*[@data-hc-user-errors-figures]/p'))->toBe('Last 30 days')
            ->and(array_map(fn(DOMNode $dt) => trim($dt->textContent), iterator_to_array($xpath->query('//*[@data-hc-user-errors-figures]//dt'))))->toBe(['Issues', 'Occurrences', 'Unresolved', 'Last encountered'])
            ->and($figure('issues'))->toBe('4')
            ->and($figure('occurrences'))->toBe('11')
            ->and($figure('unresolved'))->toBe('2')
            ->and($xpath->query('//*[@data-hc-user-figure="last"]/dd/time')->item(0)?->getAttribute('datetime'))->toBe(CarbonImmutable::createFromFormat('Y-m-d H:i:s', $latest, 'UTC')->format(DATE_ATOM))
            ->and($xpath->query('//*[@data-hc-user-errors-figures][@aria-labelledby="hc-user-errors-period"]')->length)->toBe(1)
            ->and($xpath->query('//*[@data-hc-user-errors-figures]//dl/div[@class="hc-widget-figure"][dt][dd]')->length)->toBe(4)
            ->and(substr_count((string)userScreenTestText($xpath, '//*[@data-hc-user-errors-figures]'), '30 days'))->toBe(1);
    })->with([
        'every status' => [''],
        'filtered to resolved' => ['&status=resolved'],
        'sorted by frequency' => ['&sort=frequent'],
    ]);

    it('adds up the occurrences the table rows show, over the same period, page after page', function() {
        for ($i = 0; $i < 55; $i++) {
            userScreenTestError($this->member, [], ['count' => $i + 1, 'lastSeen' => userScreenTestAgo($i + 1)]);
        }

        userScreenTestError($this->member, [], ['count' => 1000, 'lastSeen' => userScreenTestAgo(24 * 10)]);
        $counts = [];

        foreach ([1, 2] as $page) {
            $xpath = userScreenTestXpath(userScreenTestGet($this->screen . '?period=7', $page));

            foreach ($xpath->query('//td[@data-hc-user-error-count]') as $cell) {
                $counts[] = (int)str_replace(',', '', trim($cell->textContent));
            }

            $figure = userScreenTestText($xpath, '//*[@data-hc-user-figure="occurrences"]/dd');
        }

        expect($counts)->toHaveCount(55)
            ->and(array_sum($counts))->toBe(1540)
            ->and($figure)->toBe('1,540');
    });

    it('offers 7, 30 and 90 days, capped by the retention period, the longest by default', function(int $retention, array $periods, string $label) {
        Hiccup::getInstance()->getSettings()->retentionDays = $retention;
        userScreenTestError($this->member);
        $xpath = userScreenTestXpath(userScreenTestGet($this->screen));
        $options = array_map(fn(DOMNode $option) => (int)$option->getAttribute('value'), iterator_to_array($xpath->query('//select[@name="period"]/option')));

        expect(UserErrorsController::periods($retention))->toBe($periods)
            ->and($options)->toBe($periods)
            ->and($xpath->query('//select[@name="period"]/option[@selected]')->item(0)?->getAttribute('value'))->toBe((string)max($periods))
            ->and(userScreenTestText($xpath, '//*[@data-hc-user-errors-figures]/p'))->toBe($label);
    })->with([
        'retention 90' => [90, [7, 30, 90], 'Last 90 days'],
        'retention 365' => [365, [7, 30, 90], 'Last 90 days'],
        'retention switched off' => [0, [7, 30, 90], 'Last 90 days'],
        'retention 30' => [30, [7, 30], 'Last 30 days'],
        'retention 45' => [45, [7, 30, 45], 'Last 45 days'],
        'retention 5' => [5, [5], 'Last 5 days'],
        'retention 1' => [1, [1], 'Last day'],
    ]);

    it('lists and counts only the errors hit within the period, and falls back to the longest for an unknown one', function() {
        $recent = userScreenTestError($this->member, [], ['lastSeen' => userScreenTestAgo(1)]);
        $week = userScreenTestError($this->member, [], ['lastSeen' => userScreenTestAgo(24 * 10)]);
        $old = userScreenTestError($this->member, [], ['lastSeen' => userScreenTestAgo(24 * 60)]);
        userScreenTestError($this->member, [], ['lastSeen' => userScreenTestAgo(24 * 120)]);
        $settings = Hiccup::getInstance()->getSettings();

        $seven = userScreenTestGet($this->screen . '?period=7');
        $longest = userScreenTestGet($this->screen . '?period=12');
        $settings->retentionDays = 0;
        $unlimited = userScreenTestGet($this->screen . '?period=365');

        expect(userScreenTestRows($seven))->toBe([$recent])
            ->and(userScreenTestText(userScreenTestXpath($seven), '//*[@data-hc-user-figure="issues"]/dd'))->toBe('1')
            ->and(userScreenTestXpath($seven)->query('//select[@name="period"]/option[@selected]')->item(0)?->getAttribute('value'))->toBe('7')
            ->and(userScreenTestRows($longest))->toBe([$recent, $week, $old])
            ->and(userScreenTestRows($unlimited))->toBe([$recent, $week, $old]);
    });

    it('counts every figure, the list, its total and each status filter over the same rolling period, counted back from now', function() {
        $inUnresolved = userScreenTestError($this->member, [], ['count' => 2, 'lastSeen' => userScreenTestAgo(24 * 7 - 0.25)]);
        $inResolved = userScreenTestError($this->member, ['status' => Status::RESOLVED], ['count' => 3, 'lastSeen' => userScreenTestAgo(24 * 6)]);
        // Just past the period's start, on either status: counted nowhere.
        userScreenTestError($this->member, [], ['count' => 40, 'lastSeen' => userScreenTestAgo(24 * 7 + 0.25)]);
        userScreenTestError($this->member, ['status' => Status::RESOLVED], ['count' => 50, 'lastSeen' => userScreenTestAgo(24 * 7 + 0.25)]);

        $html = userScreenTestGet($this->screen . '?period=7');
        $xpath = userScreenTestXpath($html);
        $unresolved = userScreenTestGet($this->screen . '?period=7&status=unresolved');
        $resolved = userScreenTestGet($this->screen . '?period=7&status=resolved');
        $pageInfo = fn(string $page) => userScreenTestText(userScreenTestXpath($page), '//div[contains(@class, "page-info")]');
        $counts = array_map(fn(DOMNode $cell) => (int)trim($cell->textContent), iterator_to_array($xpath->query('//td[@data-hc-user-error-count]')));

        expect(userScreenTestRows($html))->toBe([$inResolved, $inUnresolved])
            ->and(userScreenTestText($xpath, '//*[@data-hc-user-figure="issues"]/dd'))->toBe('2')
            ->and(userScreenTestText($xpath, '//*[@data-hc-user-figure="occurrences"]/dd'))->toBe((string)array_sum($counts))
            ->and(userScreenTestText($xpath, '//*[@data-hc-user-figure="unresolved"]/dd'))->toBe('1')
            ->and($xpath->query('//*[@data-hc-user-figure="last"]/dd/time')->item(0)?->getAttribute('datetime'))->toBe($xpath->query('//tr[@data-hc-user-error]/td[@data-hc-user-error-seen]/time')->item(0)?->getAttribute('datetime'))
            ->and($pageInfo($html))->toBe("1\u{2013}2 of 2 errors")
            ->and(userScreenTestRows($unresolved))->toBe([$inUnresolved])
            ->and($pageInfo($unresolved))->toBe("1\u{2013}1 of 1 error")
            ->and(userScreenTestRows($resolved))->toBe([$inResolved])
            ->and($pageInfo($resolved))->toBe("1\u{2013}1 of 1 error");
    });

    it('says the user hit nothing in a period, keeping the filter, figures left out', function() {
        userScreenTestError($this->member, [], ['lastSeen' => userScreenTestAgo(24 * 20)]);
        $xpath = userScreenTestXpath(userScreenTestGet($this->screen . '?period=7'));

        expect(userScreenTestText($xpath, '//*[@data-hc-user-errors-none]'))->toBe('Niamh Walsh hasn’t hit any errors in the last 7 days.')
            ->and($xpath->query('//form[@data-hc-user-errors-filter]')->length)->toBe(1)
            ->and($xpath->query('//*[@data-hc-user-errors-figures]')->length)->toBe(0)
            ->and($xpath->query('//table[@id="hc-user-errors-table"]')->length)->toBe(0)
            ->and($xpath->query('//a[@data-hc-user-errors-inbox]')->length)->toBe(1);
    });

    it('carries Hiccup attribution beside the heading', function() {
        userScreenTestError($this->member);
        $xpath = userScreenTestXpath(userScreenTestGet($this->screen));

        expect(userScreenTestText($xpath, '//*[contains(@class, "hc-user-errors-head")]/h2'))->toBe('Error history')
            ->and(userScreenTestText($xpath, '//*[@data-hc-user-errors-source]'))->toBe('Hiccup');
    });

    it('links each row to the error page filtered to this user occurrences, and the heading to the inbox filtered to the user', function() {
        $id = userScreenTestError($this->member);
        $xpath = userScreenTestXpath(userScreenTestGet($this->screen));
        $href = (string)$xpath->query('//tr[@data-hc-user-error="' . $id . '"]/th//a')->item(0)?->getAttribute('href');
        $inbox = $xpath->query('//*[contains(@class, "hc-user-errors-head")]/a[@data-hc-user-errors-inbox]')->item(0);
        parse_str((string)parse_url($href, PHP_URL_QUERY), $query);
        parse_str((string)parse_url((string)$inbox?->getAttribute('href'), PHP_URL_QUERY), $inboxQuery);

        expect(parse_url($href, PHP_URL_PATH))->toEndWith('/hiccup/errors/' . $id)
            ->and($query[ErrorsController::OCCURRENCE_FILTER_PARAM] ?? null)->toBe('user:' . $this->member->id)
            ->and(parse_url((string)$inbox?->getAttribute('href'), PHP_URL_PATH))->toEndWith('/hiccup/all')
            ->and($inboxQuery[ErrorsController::USER_PARAM] ?? null)->toBe((string)$this->member->id)
            ->and(userScreenTestText($xpath, '//a[@data-hc-user-errors-inbox]'))->toBe('View in Hiccup: all of Niamh Walsh’s errors →')
            ->and(userScreenTestText($xpath, '//a[@data-hc-user-errors-inbox]/span[@class="visually-hidden"]'))->toBe(': all of Niamh Walsh’s errors')
            ->and($xpath->query('//a[@data-hc-user-errors-inbox]/span[@aria-hidden="true"]')->length)->toBe(1)
            ->and($xpath->query('//a[@data-hc-user-errors-inbox]')->length)->toBe(1);
    });

    it('repeats the inbox link under the table only when the page lists more rows than fit in the first screen', function(int $rows, bool $footer) {
        for ($i = 0; $i < $rows; $i++) {
            userScreenTestError($this->member, [], ['lastSeen' => userScreenTestAgo($i + 1)]);
        }

        $html = userScreenTestGet($this->screen);
        $xpath = userScreenTestXpath($html);
        $link = $xpath->query('//a[@data-hc-user-errors-inbox-footer]')->item(0);

        expect($xpath->query('//*[contains(@class, "hc-user-errors-head")]/a[@data-hc-user-errors-inbox]')->length)->toBe(1)
            ->and($link !== null)->toBe($footer);

        if ($footer) {
            expect($link->getAttribute('href'))->toBe($xpath->query('//a[@data-hc-user-errors-inbox]')->item(0)?->getAttribute('href'))
                ->and(trim($link->textContent))->toBe('View all errors for this user in Hiccup →')
                ->and(strpos($html, 'class="flex pagination"'))->toBeLessThan(strpos($html, 'data-hc-user-errors-inbox-footer'));
        }
    })->with([
        'three rows' => [3, false],
        'five rows' => [UserErrorsController::FOOTER_LINK_ROWS, false],
        'six rows' => [UserErrorsController::FOOTER_LINK_ROWS + 1, true],
    ]);

    it('says how many older errors keep only their counts, and lists none of them', function() {
        userScreenTestError($this->member);
        userScreenTestError($this->member, [], ['lastSeen' => null]);
        userScreenTestError($this->member, [], ['lastSeen' => null]);
        $xpath = userScreenTestXpath(userScreenTestGet($this->screen));
        $one = userScreenTestUser($this->grants, []);
        userScreenTestError($one, [], ['lastSeen' => null]);
        $onlyStub = userScreenTestXpath(userScreenTestGet('admin/users/' . $one->id . '/hiccup'));

        expect(userScreenTestText($xpath, '//*[@data-hc-user-errors-older]'))->toBe('2 older errors aren’t listed: their details have expired, and only their counts are kept.')
            ->and(userScreenTestRows(userScreenTestGet($this->screen)))->toHaveCount(1)
            ->and(userScreenTestText($onlyStub, '//*[@data-hc-user-errors-older]'))->toBe('1 older error isn’t listed: its details have expired, and only its count is kept.')
            ->and(userScreenTestText($onlyStub, '//*[@data-hc-user-errors-none]'))->toBe('Niamh Walsh hasn’t hit any errors in the last 90 days.')
            ->and($onlyStub->query('//*[@data-hc-user-errors-empty]')->length)->toBe(0);
    });

    it('reads the same number of Hiccup queries for 3 errors as for 50', function() {
        $count = function(): int {
            $db = Craft::$app->getDb();
            $logger = Craft::getLogger();
            $profiling = $db->enableProfiling;
            $interval = $logger->flushInterval;
            $logger->flush();
            $logger->flushInterval = PHP_INT_MAX;
            $db->enableProfiling = true;

            try {
                userScreenTestGet($this->screen);

                return count(array_filter(
                    $logger->messages,
                    static fn(array $message) => $message[1] === Logger::LEVEL_PROFILE_BEGIN
                        && $message[2] === 'yii\db\Command::query'
                        && str_contains((string)$message[0], 'hiccup_'),
                ));
            } finally {
                $db->enableProfiling = $profiling;
                $logger->flushInterval = $interval;
                $logger->flush();
            }
        };

        for ($i = 0; $i < 3; $i++) {
            $id = userScreenTestError($this->member, [], ['lastSeen' => userScreenTestAgo($i + 1)]);
            userScreenTestOccurrence($id, $this->member, userScreenTestAgo($i + 1));
        }

        // The first request fills caches the control panel keeps between requests, such as the nav badge.
        userScreenTestGet($this->screen);
        $few = $count();

        for ($i = 3; $i < 50; $i++) {
            $id = userScreenTestError($this->member, [], ['lastSeen' => userScreenTestAgo($i + 1)]);
            userScreenTestOccurrence($id, $this->member, userScreenTestAgo($i + 1));
        }

        $many = $count();

        expect($many)->toBe($few)
            ->and($few)->toBeLessThanOrEqual(12);
    });

    it('filters by status from the query string, with the filter showing it', function(string $status, array $expected) {
        $ids = [
            'unresolved' => userScreenTestError($this->member, [], ['lastSeen' => userScreenTestAgo(1)]),
            'resolved' => userScreenTestError($this->member, ['status' => Status::RESOLVED], ['lastSeen' => userScreenTestAgo(2)]),
            'snoozed' => userScreenTestError($this->member, [
                'status' => Status::SNOOZED,
                'snoozedUntil' => Db::prepareDateForDb(CarbonImmutable::now('UTC')->addDay()),
            ], ['lastSeen' => userScreenTestAgo(3)]),
            'expired' => userScreenTestError($this->member, [
                'status' => Status::SNOOZED,
                'snoozedUntil' => Db::prepareDateForDb(CarbonImmutable::now('UTC')->subHour()),
            ], ['lastSeen' => userScreenTestAgo(4)]),
        ];

        $html = userScreenTestGet($this->screen . '?status=' . $status);
        $xpath = userScreenTestXpath($html);
        $selected = $xpath->query('//form[@data-hc-user-errors-filter]//select[@name="status"]/option[@selected]')->item(0);

        expect(userScreenTestRows($html))->toBe(array_map(fn(string $key) => $ids[$key], $expected))
            ->and($selected?->getAttribute('value'))->toBe(in_array($status, UserErrorsController::STATUSES, true) ? $status : 'all');
    })->with([
        'all' => ['all', ['unresolved', 'resolved', 'snoozed', 'expired']],
        'unresolved, with a run-out snooze' => ['unresolved', ['unresolved', 'expired']],
        'resolved' => ['resolved', ['resolved']],
        'snoozed' => ['snoozed', ['snoozed']],
        'unknown falls back to all' => ['bogus', ['unresolved', 'resolved', 'snoozed', 'expired']],
    ]);

    it('offers period, status and order, each with a visible label, then the table, then the pagination', function() {
        userScreenTestError($this->member);
        $html = userScreenTestGet($this->screen);
        $xpath = userScreenTestXpath($html);
        $options = fn(string $id) => array_map(fn(DOMNode $option) => trim($option->textContent), iterator_to_array($xpath->query('//select[@id="' . $id . '"]/option')));
        $labels = array_map(fn(DOMNode $label) => trim($label->textContent) . ' > ' . $label->getAttribute('for'), iterator_to_array($xpath->query('//form[@data-hc-user-errors-filter]//label')));

        expect($options('hc-user-errors-period-select'))->toBe(['Last 7 days', 'Last 30 days', 'Last 90 days'])
            ->and($options('hc-user-errors-status'))->toBe(['All', 'Unresolved', 'Resolved', 'Snoozed'])
            ->and($options('hc-user-errors-sort'))->toBe(['Most recent', 'Most frequent'])
            ->and($labels)->toBe(['Period > hc-user-errors-period-select', 'Issue status > hc-user-errors-status', 'Sort by > hc-user-errors-sort'])
            ->and($xpath->query('//form[@data-hc-user-errors-filter][@method="get"]//button[@type="submit"]')->length)->toBe(1)
            ->and(strpos($html, 'data-hc-user-errors-inbox'))->toBeLessThan(strpos($html, 'data-hc-user-errors-figures'))
            ->and(strpos($html, 'data-hc-user-errors-figures'))->toBeLessThan(strpos($html, 'data-hc-user-errors-filter'))
            ->and(strpos($html, 'data-hc-user-errors-filter'))->toBeLessThan(strpos($html, 'id="hc-user-errors-table"'))
            ->and(strpos($html, 'id="hc-user-errors-table"'))->toBeLessThan(strpos($html, 'class="flex pagination"'));
    });

    it('says so when no error has the chosen status', function() {
        userScreenTestError($this->member);
        $xpath = userScreenTestXpath(userScreenTestGet($this->screen . '?status=resolved'));

        expect(trim((string)$xpath->query('//*[@data-hc-user-errors-none]')->item(0)?->textContent))->toBe('None of Niamh Walsh’s errors are resolved.')
            ->and($xpath->query('//form[@data-hc-user-errors-filter]')->length)->toBe(1)
            ->and($xpath->query('//table[@id="hc-user-errors-table"]')->length)->toBe(0);
    });

    it('pages at 50 rows, keeping the status filter in the page links', function() {
        $ids = [];

        for ($i = 0; $i < 51; $i++) {
            $ids[] = userScreenTestError($this->member, [], ['lastSeen' => userScreenTestAgo($i + 1)]);
        }

        $first = userScreenTestGet($this->screen . '?status=unresolved');
        $xpath = userScreenTestXpath($first);
        $next = (string)$xpath->query('//div[contains(@class, "pagination")]//a[contains(@class, "next-page")]')->item(0)?->getAttribute('href');
        $second = userScreenTestGet($this->screen . '?status=unresolved', 2);
        $secondXpath = userScreenTestXpath($second);

        expect(userScreenTestRows($first))->toBe(array_slice($ids, 0, 50))
            ->and(trim((string)$xpath->query('//div[contains(@class, "page-info")]')->item(0)?->textContent))->toBe("1\u{2013}50 of 51 errors")
            ->and($next)->toContain('/users/' . $this->member->id . '/hiccup/p2')
            ->and($next)->toContain('status=unresolved')
            ->and($xpath->query('//div[contains(@class, "pagination")]//button[contains(@class, "prev-page")][@disabled]')->length)->toBe(1)
            ->and(userScreenTestRows($second))->toBe([$ids[50]])
            ->and(trim((string)$secondXpath->query('//div[contains(@class, "page-info")]')->item(0)?->textContent))->toBe("51\u{2013}51 of 51 errors")
            ->and((string)$secondXpath->query('//a[contains(@class, "prev-page")]')->item(0)?->getAttribute('href'))->toContain('status=unresolved');
    });

    it('shows a page past the end as the last page', function() {
        $id = userScreenTestError($this->member);

        expect(userScreenTestRows(userScreenTestGet($this->screen, 9)))->toBe([$id]);
    });

    it('says the user has hit no errors, with no filter or table, on their page and on the viewer own account', function() {
        $other = userScreenTestXpath(userScreenTestGet($this->screen));
        $own = userScreenTestXpath(userScreenTestGet('admin/myaccount/hiccup'));

        expect(trim((string)$other->query('//*[@data-hc-user-errors-empty]')->item(0)?->textContent))->toBe('Niamh Walsh hasn’t hit any errors.')
            ->and($other->query('//form[@data-hc-user-errors-filter]')->length)->toBe(0)
            ->and($other->query('//table[@id="hc-user-errors-table"]')->length)->toBe(0)
            ->and($other->query('//img[ancestor::*[@id="content"]]')->length)->toBe(0)
            ->and($other->query('//*[@data-hc-user-errors-figures]')->length)->toBe(0)
            ->and($other->query('//a[@data-hc-user-errors-inbox]')->length)->toBe(0)
            ->and($other->query('//a[@data-hc-user-errors-inbox-footer]')->length)->toBe(0)
            ->and(trim((string)$own->query('//*[@data-hc-user-errors-empty]')->item(0)?->textContent))->toBe('Niamh Walsh hasn’t hit any errors.');
    });

    it('leaves out errors the user has only a stub row on', function() {
        $kept = userScreenTestError($this->member);
        userScreenTestError($this->member, [], ['lastSeen' => null]);

        expect(userScreenTestRows(userScreenTestGet($this->screen)))->toBe([$kept]);
    });
});

describe('Who reaches Error history and what it opens', function() {
    it('refuses another user screen through My Account without Craft viewUsers, and keeps the viewer own errors to themselves', function() {
        $member = userScreenTestUser($this->grants, []);
        $memberError = userScreenTestError($member);
        $viewer = userScreenTestUser($this->grants, USER_SCREEN_TEST_BOTH);
        $viewerError = userScreenTestError($viewer);
        $this->actingAs(fn() => $viewer);

        expect(userScreenTestStatus('admin/myaccount/hiccup?userId=' . $member->id))->toBe(403)
            ->and(userScreenTestStatus('admin/users/' . $member->id . '/hiccup'))->toBe(403)
            ->and(userScreenTestRows(userScreenTestGet('admin/myaccount/hiccup')))->toBe([$viewerError])
            ->and($memberError)->not->toBe($viewerError);
    });

    it('answers a direct URL for a user that does not exist, or is in the trash, with a bad request and no data', function() {
        $viewer = userScreenTestUser($this->grants, [...USER_SCREEN_TEST_BOTH, 'viewUsers']);
        $trashed = userScreenTestUser($this->grants, []);
        userScreenTestError($trashed);
        expect(Craft::$app->getElements()->deleteElement($trashed))->toBeTrue();
        $this->actingAs(fn() => $viewer);

        expect(userScreenTestCode('admin/users/999999999/hiccup'))->toBe(400)
            ->and(userScreenTestCode('admin/users/' . $trashed->id . '/hiccup'))->toBe(400);
    });

    it('needs the Hiccup permissions even for a viewer with every Craft user permission, on both routes', function() {
        $member = userScreenTestUser($this->grants, []);
        userScreenTestError($member);
        $viewer = userScreenTestUser($this->grants, ['viewUsers', 'editUsers', 'administrateUsers', 'moderateUsers', 'impersonateUsers', 'assignUserPermissions']);
        $this->actingAs(fn() => $viewer);

        expect(userScreenTestStatus('admin/users/' . $member->id . '/hiccup'))->toBe(403)
            ->and(userScreenTestStatus('admin/myaccount/hiccup'))->toBe(403)
            ->and(userScreenTestStatus('admin/hiccup/errors/' . userScreenTestError($member) . '?occurrences=user:' . $member->id))->toBe(403);
    });

    it('opens the error at this user own occurrence, not a newer one of someone else', function() {
        $member = userScreenTestUser($this->grants, []);
        $other = userScreenTestUser($this->grants, []);
        $viewer = userScreenTestUser($this->grants, [...USER_SCREEN_TEST_BOTH, USER_SCREEN_TEST_SECTION, 'viewUsers']);
        $id = userScreenTestError($member, ['count' => 3], ['lastSeen' => userScreenTestAgo(3)]);
        $own = userScreenTestOccurrence($id, $member, userScreenTestAgo(3));
        $newer = userScreenTestOccurrence($id, $other, userScreenTestAgo(1));
        $this->actingAs(fn() => $viewer);

        $screen = userScreenTestXpath(userScreenTestGet('admin/users/' . $member->id . '/hiccup'));
        $href = (string)$screen->query('//tr[@data-hc-user-error="' . $id . '"]/th//a')->item(0)?->getAttribute('href');
        $page = userScreenTestXpath(userScreenTestGet('admin/hiccup/errors/' . $id . '?' . parse_url($href, PHP_URL_QUERY)));
        $plain = userScreenTestXpath(userScreenTestGet('admin/hiccup/errors/' . $id));

        expect($page->query('//*[@data-hc-occurrence-pane]')->item(0)?->getAttribute('data-occurrence-id'))->toBe((string)$own)
            ->and($plain->query('//*[@data-hc-occurrence-pane]')->item(0)?->getAttribute('data-occurrence-id'))->toBe((string)$newer);
    });

    it('opens every row at this user newest kept occurrence whenever one is kept, and marks the row expired exactly when none is', function() {
        $member = userScreenTestUser($this->grants, []);
        $other = userScreenTestUser($this->grants, []);
        $viewer = userScreenTestUser($this->grants, [...USER_SCREEN_TEST_BOTH, USER_SCREEN_TEST_SECTION, 'viewUsers']);
        $expected = [];

        // Theirs is older than three of someone else's.
        $id = userScreenTestError($member, ['count' => 4], ['count' => 1, 'lastSeen' => userScreenTestAgo(5)]);
        $expected[$id] = userScreenTestOccurrence($id, $member, userScreenTestAgo(5));
        userScreenTestOccurrence($id, $other, userScreenTestAgo(3));
        userScreenTestOccurrence($id, $other, userScreenTestAgo(2));
        userScreenTestOccurrence($id, null, userScreenTestAgo(1));

        // Two of theirs among newer ones of someone else's: the newer of theirs.
        $id = userScreenTestError($member, ['count' => 4], ['count' => 2, 'lastSeen' => userScreenTestAgo(6)]);
        userScreenTestOccurrence($id, $member, userScreenTestAgo(30));
        $expected[$id] = userScreenTestOccurrence($id, $member, userScreenTestAgo(6));
        userScreenTestOccurrence($id, $other, userScreenTestAgo(4));

        // The only occurrence the error ever had.
        $id = userScreenTestError($member, ['count' => 1], ['count' => 1, 'lastSeen' => userScreenTestAgo(7)]);
        $expected[$id] = userScreenTestOccurrence($id, $member, userScreenTestAgo(7));

        // Theirs is gone and someone else's is kept.
        $id = userScreenTestError($member, ['count' => 3], ['count' => 2, 'lastSeen' => userScreenTestAgo(8)]);
        userScreenTestOccurrence($id, $other, userScreenTestAgo(1));
        $expected[$id] = null;

        // Nothing at all is kept.
        $id = userScreenTestError($member, ['count' => 2], ['count' => 2, 'lastSeen' => userScreenTestAgo(9)]);
        $expected[$id] = null;

        $this->actingAs(fn() => $viewer);
        $screen = userScreenTestXpath(userScreenTestGet('admin/users/' . $member->id . '/hiccup'));
        $opened = [];
        $marked = [];

        foreach ($screen->query('//tr[@data-hc-user-error]') as $row) {
            $errorId = (int)$row->getAttribute('data-hc-user-error');
            $href = (string)$screen->query('./th//a', $row)->item(0)?->getAttribute('href');
            $pane = userScreenTestXpath(userScreenTestGet('admin/hiccup/errors/' . $errorId . '?' . parse_url($href, PHP_URL_QUERY)))->query('//*[@data-hc-occurrence-pane]')->item(0);
            $opened[$errorId] = $pane?->hasAttribute('data-occurrence-id') ? (int)$pane->getAttribute('data-occurrence-id') : null;
            $marked[$errorId] = $screen->query('.//*[@data-hc-user-error-expired]', $row)->length === 1;
        }

        expect($opened)->toBe($expected)
            ->and($marked)->toBe(array_map(fn(?int $occurrence) => $occurrence === null, $expected));
    });

    it('opens an error whose details have expired on a page that says so, not on another user occurrence', function() {
        $member = userScreenTestUser($this->grants, []);
        $other = userScreenTestUser($this->grants, []);
        $viewer = userScreenTestUser($this->grants, [...USER_SCREEN_TEST_BOTH, USER_SCREEN_TEST_SECTION, 'viewUsers']);
        $id = userScreenTestError($member, ['count' => 5], ['count' => 2]);
        userScreenTestOccurrence($id, $other, userScreenTestAgo(1));
        $this->actingAs(fn() => $viewer);

        $html = userScreenTestGet('admin/hiccup/errors/' . $id . '?occurrences=user:' . $member->id);
        $pane = userScreenTestXpath($html)->query('//*[@data-hc-occurrence-pane]')->item(0);

        expect($pane?->hasAttribute('data-occurrence-id'))->toBeFalse()
            ->and(preg_replace('/\s+/u', ' ', (string)$pane?->textContent))->toContain('2 occurrences match. Their details are no longer kept.');
    });

    it('drops the user filter on the error page for a viewer who may not see affected users', function() {
        $member = userScreenTestUser($this->grants, []);
        $member->fullName = 'Saoirse Quinn';
        expect(Craft::$app->getElements()->saveElement($member))->toBeTrue();
        $other = userScreenTestUser($this->grants, []);
        $viewer = userScreenTestUser($this->grants, [ErrorsController::PERMISSION_VIEW, USER_SCREEN_TEST_SECTION, 'viewUsers']);
        $id = userScreenTestError($member, ['count' => 2]);
        userScreenTestOccurrence($id, $member, userScreenTestAgo(3));
        $newer = userScreenTestOccurrence($id, $other, userScreenTestAgo(1));
        $this->actingAs(fn() => $viewer);

        $html = userScreenTestGet('admin/hiccup/errors/' . $id . '?occurrences=user:' . $member->id);

        expect(userScreenTestXpath($html)->query('//*[@data-hc-occurrence-pane]')->item(0)?->getAttribute('data-occurrence-id'))->toBe((string)$newer)
            ->and($html)->not->toContain('Saoirse Quinn');
    });

    it('shows no request details on the opened occurrence without the view-request permission', function() {
        $member = userScreenTestUser($this->grants, []);
        $viewer = userScreenTestUser($this->grants, [...USER_SCREEN_TEST_BOTH, USER_SCREEN_TEST_SECTION, 'viewUsers']);
        $id = userScreenTestError($member);
        $occurrence = userScreenTestOccurrence($id, $member, userScreenTestAgo(1));
        Db::update(OccurrenceRecord::tableName(), ['request' => '{"url":"https://example.test/secret-path?q=1","method":"POST","headers":{"x-probe":"probe-header-value"}}'], ['id' => $occurrence]);
        $this->actingAs(fn() => $viewer);

        $html = userScreenTestGet('admin/hiccup/errors/' . $id . '?occurrences=user:' . $member->id);

        expect($html)->not->toContain('probe-header-value')
            ->and($html)->not->toContain('secret-path');
    });

    it('offers no way to erase from the screen, and the erase action refuses a viewer who may only see errors and users', function() {
        $member = userScreenTestUser($this->grants, []);
        userScreenTestError($member);
        $viewer = userScreenTestUser($this->grants, [...USER_SCREEN_TEST_BOTH, ErrorsController::PERMISSION_MANAGE, 'viewUsers', 'editUsers']);
        $this->actingAs(fn() => $viewer);
        $html = userScreenTestGet('admin/users/' . $member->id . '/hiccup');

        Craft::$app->set('response', Craft::createObject(Response::class));

        expect($html)->not->toContain('hiccup/erase')
            ->and(fn() => $this->postJson('actions/hiccup/erase/erase-user', ['email' => $member->email, 'userId' => $member->id, 'confirmed' => true]))->toThrow(ForbiddenHttpException::class)
            ->and(Hiccup::getInstance()->getInbox()->countErrorsForUser((int)$member->id))->toBe(1);
    });

    it('shows nothing left once an admin erases the user Hiccup data, and the erasure log, not the error, records that it happened', function() {
        $member = userScreenTestUser($this->grants, []);
        $id = userScreenTestError($member);
        userScreenTestOccurrence($id, $member, userScreenTestAgo(1));
        $admin = userScreenTestUser($this->grants, [], true);
        $this->actingAs(fn() => $admin);

        $this->postJson('actions/hiccup/erase/erase-user', ['email' => $member->email, 'userId' => $member->id, 'confirmed' => true])->assertOk();
        $xpath = userScreenTestXpath(userScreenTestGet('admin/users/' . $member->id . '/hiccup'));
        $activity = (new craft\db\Query())->from(johnhenry\hiccup\records\ActivityRecord::tableName())->where(['errorId' => $id])->all();
        $entries = (new craft\db\Query())->from(johnhenry\hiccup\services\ErasureLog::TABLE)->all();

        expect(userScreenTestText($xpath, '//*[@data-hc-user-errors-empty]'))->toBe('Niamh Walsh hasn’t hit any errors.')
            ->and(array_column($activity, 'action'))->not->toContain('erased')
            ->and($entries)->toHaveCount(1)
            ->and((int)$entries[0]['userId'])->toBe((int)$admin->id);
    });
});

describe('Error history on a multi-site install', function() {
    beforeEach(function() {
        $sites = Craft::$app->getSites();
        $this->other = current(array_filter($sites->getAllSites(), fn($site) => $site->id !== $sites->getPrimarySite()->id)) ?: null;

        if ($this->other === null) {
            $this->markTestSkipped('db_test has one site; these tests need two.');
        }
    });

    it('lists the errors the user hit on every site, whichever site the control panel has selected', function() {
        $member = userScreenTestUser($this->grants, []);
        $viewer = userScreenTestUser($this->grants, [...USER_SCREEN_TEST_BOTH, 'viewUsers']);
        $primary = userScreenTestError($member, [], ['lastSeen' => userScreenTestAgo(1)]);
        $other = userScreenTestError($member, [], ['lastSeen' => userScreenTestAgo(2)]);
        Db::insert(ErrorTagRecord::tableName(), ['errorId' => $primary, 'tagKey' => 'site', 'tagValue' => Craft::$app->getSites()->getPrimarySite()->handle, 'count' => 1]);
        Db::insert(ErrorTagRecord::tableName(), ['errorId' => $other, 'tagKey' => 'site', 'tagValue' => $this->other->handle, 'count' => 1]);
        $this->actingAs(fn() => $viewer);

        $default = userScreenTestGet('admin/users/' . $member->id . '/hiccup');
        $selected = userScreenTestGet('admin/users/' . $member->id . '/hiccup?site=' . $this->other->handle);
        $inboxHref = (string)userScreenTestXpath($selected)->query('//a[@data-hc-user-errors-inbox]')->item(0)?->getAttribute('href');

        expect(userScreenTestRows($default))->toBe([$primary, $other])
            ->and(userScreenTestRows($selected))->toBe([$primary, $other])
            ->and(userScreenTestText(userScreenTestXpath($selected), '//*[@data-hc-user-figure="issues"]/dd'))->toBe('2')
            ->and($inboxHref)->not->toContain(ErrorsController::SITE_PARAM . '=');
    });
});

describe('The inbox filtered to one user', function() {
    beforeEach(function() {
        $this->member = userScreenTestUser($this->grants, []);
        $this->member->fullName = 'Saoirse Quinn';
        expect(Craft::$app->getElements()->saveElement($this->member))->toBeTrue();
        $this->other = userScreenTestUser($this->grants, []);
        $this->mine = userScreenTestError($this->member, [], ['lastSeen' => userScreenTestAgo(1)]);
        $this->stub = userScreenTestError($this->member, [], ['lastSeen' => null]);
        $this->theirs = userScreenTestError($this->other, [], ['lastSeen' => userScreenTestAgo(1)]);
    });

    it('lists only the errors the user hit, stubs included, with a chip that clears it', function() {
        $viewer = userScreenTestUser($this->grants, [...USER_SCREEN_TEST_BOTH, USER_SCREEN_TEST_SECTION, ErrorsController::PERMISSION_MANAGE]);
        $this->actingAs(fn() => $viewer);

        $html = userScreenTestGet('admin/hiccup/all?user=' . $this->member->id);
        $xpath = userScreenTestXpath($html);
        $rows = array_map(fn(DOMElement $row) => (int)$row->getAttribute('data-hc-row'), iterator_to_array($xpath->query('//tr[@data-hc-row]')));
        $chip = $xpath->query('//a[@data-hc-filter-chip="' . ErrorsController::USER_PARAM . '"]')->item(0);

        expect($rows)->toEqualCanonicalizing([$this->mine, $this->stub])
            ->and(userScreenTestText($xpath, '//a[@data-hc-filter-chip="' . ErrorsController::USER_PARAM . '"]'))->toBe('Remove filter User: Saoirse Quinn')
            ->and((string)$chip?->getAttribute('href'))->not->toContain('user=')
            ->and($xpath->query('//form[@id="hc-filters"]//input[@name="user"][@value="' . $this->member->id . '"]')->length)->toBe(1)
            ->and($xpath->query('//form[@id="hc-bulk-form"]//input[@name="user"][@value="' . $this->member->id . '"]')->length)->toBe(1)
            ->and((string)$xpath->query('//a[@data-hc-filter-clear]')->item(0)?->getAttribute('href'))->not->toContain('user=');
    });

    it('ignores the user filter for a viewer who may not see affected users', function() {
        $viewer = userScreenTestUser($this->grants, [ErrorsController::PERMISSION_VIEW, USER_SCREEN_TEST_SECTION]);
        $this->actingAs(fn() => $viewer);

        $html = userScreenTestGet('admin/hiccup/all?user=' . $this->member->id);
        $rows = array_map(fn(DOMElement $row) => (int)$row->getAttribute('data-hc-row'), iterator_to_array(userScreenTestXpath($html)->query('//tr[@data-hc-row]')));

        expect($rows)->toEqualCanonicalizing([$this->mine, $this->stub, $this->theirs])
            ->and($html)->not->toContain('Saoirse Quinn')
            ->and($html)->not->toContain('data-hc-filter-chip="user"');
    });

    it('applies a select-all bulk action only to the user errors', function() {
        $viewer = userScreenTestUser($this->grants, [...USER_SCREEN_TEST_BOTH, ErrorsController::PERMISSION_MANAGE]);
        $this->actingAs(fn() => $viewer);

        Craft::$app->set('response', Craft::createObject(Response::class));
        $this->postJson('actions/hiccup/errors/bulk', ['bulkAction' => 'resolve', 'all' => 1, 'tab' => 'unresolved', ErrorsController::USER_PARAM => (string)$this->member->id])
            ->assertOk()
            ->assertJson(['success' => true, 'changed' => 2]);

        $status = fn(int $id) => (new craft\db\Query())->select(['status'])->from(ErrorRecord::tableName())->where(['id' => $id])->scalar();

        expect($status($this->mine))->toBe(Status::RESOLVED)
            ->and($status($this->stub))->toBe(Status::RESOLVED)
            ->and($status($this->theirs))->toBe(Status::UNRESOLVED);
    });

    it('scopes the tab counts and filter counts to the user, as a site does', function() {
        userScreenTestError($this->member, ['status' => Status::RESOLVED, 'plugin' => 'acme', 'siteCount' => 1, 'issueNumber' => 7], ['lastSeen' => userScreenTestAgo(2)]);
        userScreenTestError($this->other, ['status' => Status::SNOOZED, 'snoozedUntil' => Db::prepareDateForDb(CarbonImmutable::now('UTC')->addDay()), 'plugin' => 'acme', 'siteCount' => 1, 'issueNumber' => 8]);
        $viewer = userScreenTestUser($this->grants, [...USER_SCREEN_TEST_BOTH, USER_SCREEN_TEST_SECTION]);
        $this->actingAs(fn() => $viewer);
        $inbox = new Inbox();
        $member = (int)$this->member->id;

        $xpath = userScreenTestXpath(userScreenTestGet('admin/hiccup/all?user=' . $member));
        $tabs = array_map(
            fn(DOMNode $node) => trim((string)preg_replace('/\s+/u', ' ', $node->textContent)),
            iterator_to_array($xpath->query('//a[@id="tab-unresolved" or @id="tab-snoozed" or @id="tab-resolved" or @id="tab-all"]//span[contains(@class, "tab-label")]')),
        );

        expect($tabs)->toBe(['Unresolved (2)', 'Snoozed (0)', 'Resolved (1)', 'All (3)'])
            ->and(userScreenTestText($xpath, '//select[@id="hc-plugin"]/option[1]'))->toBe('Everywhere (3)')
            ->and($inbox->getTabCounts(null, $member))->toBe(['unresolved' => 2, 'snoozed' => 0, 'resolved' => 1, 'all' => 3])
            ->and($inbox->getTabCounts())->toBe(['unresolved' => 3, 'snoozed' => 1, 'resolved' => 1, 'all' => 5])
            ->and($inbox->getSitePluginFacets('all', null, $member))->toEqualCanonicalizing([Inbox::SITE_CODE => 2, 'acme' => 1])
            ->and($inbox->getSitePluginFacets('all', null))->toEqualCanonicalizing([Inbox::SITE_CODE => 3, 'acme' => 2])
            ->and($inbox->getWhereFacets('all', null, $member))->toBe(['site' => 1, 'cp' => 0])
            ->and($inbox->getWhereFacets('all'))->toBe(['site' => 2, 'cp' => 0])
            ->and($inbox->getIssueFacets('all', null, $member))->toBe(['has' => 1, 'none' => 2])
            ->and($inbox->getIssueFacets('all'))->toBe(['has' => 2, 'none' => 3]);
    });

    it('matches nothing for a user who no longer exists, rather than every error', function() {
        $inbox = Hiccup::getInstance()->getInbox();

        expect($inbox->getMatchingCount('all', '', user: 999999999))->toBe(0)
            ->and($inbox->getPage('all', '', 1, user: 999999999)['total'])->toBe(0)
            ->and($inbox->getPage('all', '', 1, user: (int)$this->member->id)['total'])->toBe(2);
    });
});

describe('The removed sidebar panel', function() {
    it('adds nothing to the user sidebar or the user edit page, even for an admin', function() {
        $member = userScreenTestUser($this->grants, []);
        userScreenTestError($member);
        $admin = userScreenTestUser($this->grants, [], true);
        $this->actingAs(fn() => $admin);

        $sidebar = $member->getSidebarHtml(false);
        $page = userScreenTestGet('admin/users/' . $member->id);

        expect($sidebar)->not->toContain('Recent errors')
            ->and($sidebar)->not->toContain('ScreenProbeException')
            ->and($sidebar)->not->toContain('Screen test boom')
            ->and($page)->not->toContain('Recent errors')
            ->and($page)->not->toContain('Screen test boom');
    });

    it('has no showUserPanel setting left in the model, the settings screen or what a save stores', function() {
        $model = new SettingsModel();
        $model->setAttributes(['showUserPanel' => false]);
        $admin = userScreenTestUser($this->grants, [], true);
        $this->actingAs(fn() => $admin);

        $html = userScreenTestGet('admin/hiccup/settings');
        $this->post('actions/hiccup/settings/save', [
            'settings' => ['showUserPanel' => '1'],
            'redirect' => Craft::$app->getSecurity()->hashData('hiccup/settings'),
        ])->assertRedirect();
        $stored = Craft::$app->getProjectConfig()->get('plugins.hiccup.settings') ?? [];

        expect(property_exists($model, 'showUserPanel'))->toBeFalse()
            ->and($model->attributes())->not->toContain('showUserPanel')
            ->and($model->isAttributeSafe('showUserPanel'))->toBeFalse()
            ->and($model->isAttributeActive('showUserPanel'))->toBeFalse()
            ->and($html)->not->toContain('showUserPanel')
            ->and($html)->not->toContain('Recent errors on user pages')
            ->and($stored)->not->toHaveKey('showUserPanel');
    });
});

describe('The affected-user queries', function() {
    it('carries the user own count, last seen and last page path on each error', function() {
        $member = userScreenTestUser($this->grants, []);
        $id = userScreenTestError($member, [], ['count' => 6, 'lastUrl' => 'https://example.test/library?token=abc#top']);

        $errors = Hiccup::getInstance()->getInbox()->getErrorsForUser((int)$member->id);

        expect($errors)->toHaveCount(1)
            ->and($errors[0]['id'])->toBe($id)
            ->and($errors[0]['userTimes'])->toBe(6)
            ->and($errors[0]['userLastSeen'])->toBeInstanceOf(CarbonImmutable::class)
            ->and($errors[0]['userLastPath'])->toBe('/library');
    });

    it('counts the errors a user hit within the window, or every one with no window', function() {
        $member = userScreenTestUser($this->grants, []);
        userScreenTestError($member);
        userScreenTestError($member);
        userScreenTestError($member, [], ['lastSeen' => userScreenTestAgo(24 * 120)]);
        userScreenTestError($member, [], ['lastSeen' => null]);
        $inbox = Hiccup::getInstance()->getInbox();

        expect($inbox->countErrorsForUser((int)$member->id))->toBe(2)
            ->and($inbox->countErrorsForUser((int)$member->id, 365))->toBe(3)
            ->and($inbox->countErrorsForUser((int)$member->id, null))->toBe(3)
            ->and($inbox->countErrorsForUser(999999999))->toBe(0);
    });

    it('pages, filters by tab and windows the list the way the count does', function() {
        $member = userScreenTestUser($this->grants, []);
        $a = userScreenTestError($member, [], ['lastSeen' => userScreenTestAgo(1)]);
        $b = userScreenTestError($member, ['status' => Status::RESOLVED], ['lastSeen' => userScreenTestAgo(2)]);
        $c = userScreenTestError($member, [], ['lastSeen' => userScreenTestAgo(3)]);
        $old = userScreenTestError($member, [], ['lastSeen' => userScreenTestAgo(24 * 40)]);
        $inbox = Hiccup::getInstance()->getInbox();
        $ids = fn(array $errors) => array_column($errors, 'id');
        $userId = (int)$member->id;

        expect($ids($inbox->getErrorsForUser($userId, 2, 1)))->toBe([$b, $c])
            ->and($ids($inbox->getErrorsForUser($userId, 10, 0, 'unresolved')))->toBe([$a, $c, $old])
            ->and($ids($inbox->getErrorsForUser($userId, 10, 0, 'unresolved', 30)))->toBe([$a, $c])
            ->and($inbox->countErrorsForUser($userId, 30, 'unresolved'))->toBe(2)
            ->and($inbox->countErrorsForUser($userId, null, 'resolved'))->toBe(1)
            ->and(fn() => $inbox->countErrorsForUser($userId, null, 'bogus'))->toThrow(InvalidArgumentException::class);
    });

    it('orders by frequency and refuses an unknown order', function() {
        $member = userScreenTestUser($this->grants, []);
        $rare = userScreenTestError($member, [], ['count' => 1, 'lastSeen' => userScreenTestAgo(1)]);
        $often = userScreenTestError($member, [], ['count' => 8, 'lastSeen' => userScreenTestAgo(2)]);
        $inbox = Hiccup::getInstance()->getInbox();

        expect(array_column($inbox->getErrorsForUser((int)$member->id, 10, 0, 'all', null, 'frequent'), 'id'))->toBe([$often, $rare])
            ->and(fn() => $inbox->getErrorsForUser((int)$member->id, 10, 0, 'all', null, 'bogus'))->toThrow(InvalidArgumentException::class);
    });

    it('sums up a user with no errors as zeros, and counts stubs only as expired and held', function() {
        $member = userScreenTestUser($this->grants, []);
        $inbox = Hiccup::getInstance()->getInbox();
        $empty = $inbox->getUserErrorSummary((int)$member->id, 90);
        userScreenTestError($member, [], ['count' => 6, 'lastSeen' => null]);

        expect($empty)->toBe(['issues' => 0, 'occurrences' => 0, 'unresolved' => 0, 'lastSeen' => null, 'expired' => 0, 'held' => 0])
            ->and($inbox->getUserErrorSummary((int)$member->id, 90))->toBe(['issues' => 0, 'occurrences' => 0, 'unresolved' => 0, 'lastSeen' => null, 'expired' => 1, 'held' => 1])
            ->and($inbox->getUserErrorSummary((int)$member->id, null)['issues'])->toBe(0);
    });
});
