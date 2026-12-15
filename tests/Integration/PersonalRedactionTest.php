<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

use craft\elements\User;
use craft\enums\CmsEdition;
use craft\helpers\Db;
use craft\helpers\Json;
use craft\mcp\McpActor;
use craft\services\UserPermissions;
use johnhenry\hiccup\controllers\ErrorsController;
use johnhenry\hiccup\controllers\IssuesController;
use johnhenry\hiccup\Hiccup;
use johnhenry\hiccup\mcp\HiccupCapability;
use johnhenry\hiccup\records\ErrorTagRecord;
use johnhenry\hiccup\records\OccurrenceRecord;
use johnhenry\hiccup\widgets\HiccupWidget;
use johnhenry\hiccupcore\Redactor;
use yii\caching\ArrayCache;
use yii\web\ForbiddenHttpException;

// Every surface is read twice: by a viewer who may see request details but not
// affected users, who gets personal information masked, and by one who may see
// both, who gets it as stored. Credential masks read the same for both. The
// error and occurrence helpers are in tests/helpers/occurrences.php.

const PERSONAL_REDACTION_TEST_EMAIL = 'aoife.restricted@example.test';
const PERSONAL_REDACTION_TEST_IP = '203.0.113.42';
const PERSONAL_REDACTION_TEST_PHONE = '+353 87 765 4321';
const PERSONAL_REDACTION_TEST_MESSAGE = 'Could not send the order confirmation to aoife.restricted@example.test from 203.0.113.42: SMTP connect() failed.';
const PERSONAL_REDACTION_TEST_PATH = '/account/aoife.restricted@example.test/orders';
const PERSONAL_REDACTION_TEST_RESTRICTED = [ErrorsController::PERMISSION_VIEW_REQUEST];
const PERSONAL_REDACTION_TEST_FULL = [ErrorsController::PERMISSION_VIEW_REQUEST, ErrorsController::PERMISSION_VIEW_USERS];

beforeEach(function() {
    $cache = Craft::$app->getCache();
    expect($cache)->toBeInstanceOf(ArrayCache::class);
    $cache->flush();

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
    Craft::$app->set('userPermissions', $this->originalPermissions);
    Craft::$app->edition = $this->originalEdition;
});

/**
 * Stores an error whose message, chain, request, tags and user carry personal information, with two kept occurrences.
 *
 * @return array{error: int, occurrence: int, cart: int, user: User}
 */
function personalRedactionTestFixture(): array
{
    $user = occurrencesTestUser();
    $chain = Json::encode([[
        'class' => 'RuntimeException',
        'message' => 'The mail server refused ' . PERSONAL_REDACTION_TEST_EMAIL,
        'file' => 'modules/Mailer.php',
        'line' => 12,
    ]]);
    $error = occurrencesTestError([
        'message' => PERSONAL_REDACTION_TEST_MESSAGE,
        'lastChain' => $chain,
        'count' => 3,
        'userCount' => 1,
        'anonymousCount' => 2,
    ]);
    $tags = fn(string $path) => Json::encode(['source' => ['web'], 'path' => [$path]]);

    $cart = occurrencesTestOccurrence($error, 30, [
        'url' => 'https://shop.example.test/cart',
        'tags' => $tags('/cart'),
    ]);
    $occurrence = occurrencesTestOccurrence($error, 10, [
        'message' => PERSONAL_REDACTION_TEST_MESSAGE,
        'url' => 'https://shop.example.test' . PERSONAL_REDACTION_TEST_PATH . '?email=aoife.restricted%40example.test&step=2&token=' . rawurlencode(Redactor::MASK),
        'userId' => $user->id,
        'chain' => $chain,
        'tags' => $tags(PERSONAL_REDACTION_TEST_PATH),
        'request' => Json::encode([
            'method' => 'POST',
            'url' => 'https://shop.example.test' . PERSONAL_REDACTION_TEST_PATH . '?email=aoife.restricted%40example.test&step=2',
            'headers' => [
                'Accept' => 'text/html',
                'Authorization' => Redactor::MASK,
                'X-Forwarded-For' => PERSONAL_REDACTION_TEST_IP . ', 10.0.0.2',
                'From' => PERSONAL_REDACTION_TEST_EMAIL,
            ],
            'body' => [
                'firstName' => 'Aoifeen',
                'lastName' => 'Restrictedson',
                'phone' => '087 765 4321',
                'password' => Redactor::MASK,
                'quantity' => 'twelve-boxes',
                'notes' => 'Ring ' . PERSONAL_REDACTION_TEST_PHONE,
            ],
        ]),
    ]);

    foreach ([PERSONAL_REDACTION_TEST_PATH => 2, '/cart' => 1] as $path => $count) {
        Db::insert(ErrorTagRecord::tableName(), ['errorId' => $error, 'tagKey' => 'path', 'tagValue' => $path, 'count' => $count]);
    }

    return ['error' => $error, 'occurrence' => $occurrence, 'cart' => $cart, 'user' => $user];
}

/**
 * Asserts text carries none of the fixture's personal information.
 *
 * @param string $text The text.
 * @param User|null $user The fixture's signed-in user, whose name and email must not appear either.
 * @return void
 */
function personalRedactionTestMasked(string $text, ?User $user = null): void
{
    expect($text)->not->toContain(PERSONAL_REDACTION_TEST_EMAIL)
        ->and($text)->not->toContain('aoife.restricted%40example.test')
        ->and($text)->not->toContain(PERSONAL_REDACTION_TEST_IP)
        ->and($text)->not->toContain(PERSONAL_REDACTION_TEST_PHONE)
        ->and($text)->not->toContain('Aoifeen')
        ->and($text)->not->toContain('Restrictedson')
        ->and($text)->not->toContain('087 765 4321');

    if ($user !== null) {
        expect($text)->not->toContain((string)$user->username);
    }
}

it('masks the inbox row for a viewer without the users permission and shows it whole to one with it', function() {
    $ids = personalRedactionTestFixture();

    $this->actingAs(occurrencesTestViewer(PERSONAL_REDACTION_TEST_RESTRICTED));
    $restricted = $this->get('admin/hiccup/all')->assertOk()->content;

    $this->actingAs(occurrencesTestViewer(PERSONAL_REDACTION_TEST_FULL));
    $full = $this->get('admin/hiccup/all')->assertOk()->content;

    personalRedactionTestMasked($restricted);
    expect($restricted)->toContain('hiccup/errors/' . $ids['error'])
        ->and($restricted)->toContain('[email masked]')
        ->and($full)->toContain(PERSONAL_REDACTION_TEST_EMAIL);
});

it('never matches a search on masked text for a viewer without the users permission', function() {
    $ids = personalRedactionTestFixture();
    $link = 'hiccup/errors/' . $ids['error'];

    $this->actingAs(occurrencesTestViewer(PERSONAL_REDACTION_TEST_RESTRICTED));

    foreach (['aoife.restricted', PERSONAL_REDACTION_TEST_IP, 'example.test from'] as $search) {
        $html = $this->get('admin/hiccup/all?search=' . rawurlencode($search))->assertOk()->content;
        expect($html)->not->toContain($link);
    }

    expect($this->get('admin/hiccup/all?search=' . rawurlencode('order confirmation'))->assertOk()->content)->toContain($link);

    $this->actingAs(occurrencesTestViewer(PERSONAL_REDACTION_TEST_FULL));

    expect($this->get('admin/hiccup/all?search=aoife.restricted')->assertOk()->content)->toContain($link);
});

it('changes no error through a select-all bulk action whose search only masked text matches', function() {
    $ids = personalRedactionTestFixture();
    $post = ['bulkAction' => 'resolve', 'all' => 1, 'tab' => 'all', 'search' => 'aoife.restricted'];

    $this->actingAs(occurrencesTestViewer([ErrorsController::PERMISSION_MANAGE]));
    $this->postJson('actions/hiccup/errors/bulk', $post)->assertOk()->assertJson(['success' => true, 'changed' => 0]);

    $this->actingAs(occurrencesTestViewer([ErrorsController::PERMISSION_MANAGE, ErrorsController::PERMISSION_VIEW_USERS]));
    $this->postJson('actions/hiccup/errors/bulk', $post)->assertOk()->assertJson(['success' => true, 'changed' => 1]);

    expect(Hiccup::getInstance()->getInbox()->getError($ids['error'])['status'])->toBe('resolved');
});

it('masks the error page, its occurrence, request, chain and breakdown, keeping credential masks, and shows them whole with the users permission', function() {
    $ids = personalRedactionTestFixture();
    $url = 'admin/hiccup/errors/' . $ids['error'] . '?occurrence=' . $ids['occurrence'];

    $this->actingAs(occurrencesTestViewer(PERSONAL_REDACTION_TEST_RESTRICTED));
    $restricted = $this->get($url)->assertOk()->content;

    $this->actingAs(occurrencesTestViewer(PERSONAL_REDACTION_TEST_FULL));
    $full = $this->get($url)->assertOk()->content;

    personalRedactionTestMasked($restricted, $ids['user']);
    expect($restricted)->toContain('[email masked]')
        ->and($restricted)->toContain('[IP masked]')
        ->and($restricted)->toContain('[phone masked]')
        ->and($restricted)->toContain('[personal data masked]')
        ->and($restricted)->toContain('/account/[email masked]/orders')
        ->and($restricted)->toContain('twelve-boxes')
        ->and(occurrencesTestXpath($restricted, '//*[@data-hc-occurrence-user]'))->toBe(['Signed-in user']);

    expect($full)->toContain(PERSONAL_REDACTION_TEST_EMAIL)
        ->and($full)->toContain(PERSONAL_REDACTION_TEST_IP)
        ->and($full)->toContain('Aoifeen')
        ->and($full)->toContain(PERSONAL_REDACTION_TEST_PHONE)
        ->and($full)->toContain((string)$ids['user']->username);

    foreach ([$restricted, $full] as $html) {
        expect(occurrencesTestXpath($html, '//*[@data-hc-request-summary]'))->not->toBe([])
            ->and($html)->toContain('Authorization: ' . Redactor::MASK);
    }
});

it('masks a raw request body field by field, or as text, and lays it out again', function(string $body, string $masked, string $kept) {
    $ids = personalRedactionTestFixture();
    Db::update(OccurrenceRecord::tableName(), ['request' => Json::encode([
        'method' => 'POST',
        'url' => 'https://shop.example.test/contact',
        'headers' => ['User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/129.0.0.0 Safari/537.36'],
        'body' => $body,
    ])], ['id' => $ids['occurrence']]);

    $this->actingAs(occurrencesTestViewer(PERSONAL_REDACTION_TEST_RESTRICTED));
    $html = $this->get('admin/hiccup/errors/' . $ids['error'] . '?occurrence=' . $ids['occurrence'])->assertOk()->content;

    personalRedactionTestMasked($html);
    expect($html)->toContain($masked)
        ->and($html)->toContain($kept)
        ->and($html)->toContain('Chrome/129.0.0.0');
})->with([
    'form-encoded' => ['fromEmail=aoife.restricted%40example.test&message=Hi+there', '<span class="hc-code-key">"fromEmail"</span>: <span class="hc-code-muted">[personal data masked]</span>', '"Hi there"'],
    'JSON' => ['{"customer":{"phone":"087 765 4321","note":"Gift wrap"}}', '<span class="hc-code-key">"phone"</span>: <span class="hc-code-muted">[personal data masked]</span>', '"Gift wrap"'],
    'plain text' => ['Reply to aoife.restricted@example.test please', 'Reply to [email masked] please', 'please'],
]);

it('leaves masked values out of the tooltips, data attributes and Copy as cURL', function() {
    $ids = personalRedactionTestFixture();
    $url = 'admin/hiccup/errors/' . $ids['error'] . '?occurrence=' . $ids['occurrence'];

    $this->actingAs(occurrencesTestViewer(PERSONAL_REDACTION_TEST_RESTRICTED));
    $html = $this->get($url)->assertOk()->content;
    $attributes = [
        ...occurrencesTestAttr($html, '//*[@title]', 'title'),
        ...occurrencesTestAttr($html, '//*[@data-hc-copy-text]', 'data-hc-copy-text'),
        ...occurrencesTestAttr($html, '//*[@data-hc-filter-value]', 'data-hc-filter-value'),
        ...occurrencesTestAttr($html, '//*[@aria-label]', 'aria-label'),
    ];
    $curl = occurrencesTestAttr($html, '//*[contains(@class, "hc-request-curl")]', 'data-hc-copy-text')[0] ?? '';

    personalRedactionTestMasked(implode("\n", $attributes), $ids['user']);
    expect($curl)->toStartWith('curl -X POST')
        ->and($curl)->not->toContain('X-Forwarded-For')
        ->and($curl)->not->toContain('From:')
        ->and($curl)->toContain('Accept: text/html');
});

it('offers no filter on a masked breakdown value and refuses one named in the URL', function() {
    $ids = personalRedactionTestFixture();
    $filter = 'tag:path=' . PERSONAL_REDACTION_TEST_PATH;
    $url = 'admin/hiccup/errors/' . $ids['error'] . '?occurrences=' . rawurlencode($filter);

    $this->actingAs(occurrencesTestViewer(PERSONAL_REDACTION_TEST_RESTRICTED));
    $restricted = $this->get($url)->assertOk()->content;
    $masked = $this->get('admin/hiccup/errors/' . $ids['error'] . '?occurrences=' . rawurlencode('tag:path=/account/[email masked]/orders'))->assertOk()->content;

    expect(occurrencesTestAttr($restricted, '//*[@data-hc-breakdown="path"]//*[@data-hc-filter-value]', 'data-hc-filter-value'))->toBe(['tag:path=/cart'])
        ->and(occurrencesTestXpath($restricted, '//*[@data-hc-occurrence-chip]'))->toBe([])
        ->and(occurrencesTestXpath($restricted, '//*[@data-hc-occurrence-empty]'))->toBe([])
        ->and(occurrencesTestXpath($masked, '//*[@data-hc-occurrence-chip]'))->toBe([]);

    $this->actingAs(occurrencesTestViewer(PERSONAL_REDACTION_TEST_FULL));
    $full = $this->get($url)->assertOk()->content;

    expect(occurrencesTestAttr($full, '//*[@data-hc-breakdown="path"]//*[@data-hc-filter-value]', 'data-hc-filter-value'))->toContain($filter)
        ->and(occurrencesTestXpath($full, '//*[@data-hc-occurrence-chip]'))->toBe(['On ' . PERSONAL_REDACTION_TEST_PATH])
        ->and(occurrencesTestAttr($full, '//section[@id="hc-occurrence"]', 'data-occurrence-id'))->toBe([(string)$ids['occurrence']]);
});

it('masks the occurrence pane JSON for a viewer without the users permission', function() {
    $ids = personalRedactionTestFixture();
    $url = 'actions/hiccup/errors/occurrence?id=' . $ids['error'] . '&occurrence=' . $ids['occurrence'];
    $read = fn() => $this->http('get', $url)->addHeader('Accept', 'application/json')->send()->assertOk()->content;

    $this->actingAs(occurrencesTestViewer(PERSONAL_REDACTION_TEST_RESTRICTED));
    $restricted = $read();

    $this->actingAs(occurrencesTestViewer(PERSONAL_REDACTION_TEST_FULL));
    $full = $read();

    personalRedactionTestMasked(Json::decode($restricted)['html'], $ids['user']);
    personalRedactionTestMasked($restricted, $ids['user']);
    expect(Json::decode($full)['html'])->toContain(PERSONAL_REDACTION_TEST_IP)
        ->and(Json::decode($full)['html'])->toContain('Aoifeen');
});

it('masks the dashboard widget list for a viewer without the users permission', function() {
    personalRedactionTestFixture();

    $this->actingAs(occurrencesTestViewer());
    $restricted = (string)(new HiccupWidget())->getBodyHtml();

    $this->actingAs(occurrencesTestViewer([ErrorsController::PERMISSION_VIEW_USERS]));
    $full = (string)(new HiccupWidget())->getBodyHtml();

    personalRedactionTestMasked($restricted);
    expect($restricted)->toContain('[email masked]')
        ->and($full)->toContain(PERSONAL_REDACTION_TEST_EMAIL);
});

it('masks the Copy for AI prompt, and masks credentials in it for everyone', function() {
    $ids = personalRedactionTestFixture();
    Db::update(OccurrenceRecord::tableName(), ['request' => Json::encode([
        'method' => 'POST',
        'url' => 'https://shop.example.test/checkout',
        'headers' => ['Authorization' => 'Bearer personal-redaction-secret', 'X-Real-Ip' => PERSONAL_REDACTION_TEST_IP],
        'body' => ['firstName' => 'Aoifeen', 'quantity' => 'twelve-boxes'],
    ])], ['id' => $ids['occurrence']]);
    $url = 'actions/hiccup/issues/ai-prompt?id=' . $ids['error'] . '&occurrence=' . $ids['occurrence'];
    $read = fn() => Json::decode($this->http('get', $url)->addHeader('Accept', 'application/json')->send()->assertOk()->content)['text'];

    $this->actingAs(occurrencesTestViewer(PERSONAL_REDACTION_TEST_RESTRICTED));
    $restricted = $read();

    $this->actingAs(occurrencesTestViewer(PERSONAL_REDACTION_TEST_FULL));
    $full = $read();

    personalRedactionTestMasked($restricted, $ids['user']);
    expect($restricted)->toContain('[IP masked]')
        ->and($restricted)->toContain('twelve-boxes')
        ->and($full)->toContain(PERSONAL_REDACTION_TEST_IP)
        ->and($full)->toContain('Aoifeen');

    foreach ([$restricted, $full] as $text) {
        expect($text)->not->toContain('personal-redaction-secret')
            ->and($text)->toContain('Authorization: ' . Redactor::MASK);
    }
});

it('masks the GitHub issue draft and the message it carries', function() {
    $ids = personalRedactionTestFixture();
    $settings = Hiccup::getInstance()->getSettings();
    $settings->githubEnabled = true;
    $settings->githubRepository = 'acme/site';
    $settings->githubToken = 'personal-redaction-token';
    $url = 'actions/hiccup/issues/draft?id=' . $ids['error'] . '&includeMessage=1';
    $read = fn() => Json::decode($this->http('get', $url)->addHeader('Accept', 'application/json')->send()->assertOk()->content);

    $this->actingAs(occurrencesTestViewer([IssuesController::PERMISSION_CREATE_ISSUES]));
    $restricted = $read();

    $this->actingAs(occurrencesTestViewer([IssuesController::PERMISSION_CREATE_ISSUES, ErrorsController::PERMISSION_VIEW_USERS]));
    $full = $read();

    personalRedactionTestMasked(Json::encode($restricted));
    expect($restricted['message'])->toBe('Could not send the order confirmation to [email masked] from [IP masked]: SMTP connect() failed.')
        ->and($restricted['body'])->toContain('[IP masked]')
        ->and($full['message'])->toBe(PERSONAL_REDACTION_TEST_MESSAGE)
        ->and($full['body'])->toContain(PERSONAL_REDACTION_TEST_IP);
});

it('masks every MCP read for a user without the users permission', function() {
    $ids = personalRedactionTestFixture();
    $read = function() use ($ids): string {
        $tools = new HiccupCapability(new McpActor());

        return Json::encode([
            $tools->summary(),
            $tools->errorsList(tab: 'all'),
            $tools->errorsGet($ids['error']),
            $tools->occurrencesGet($ids['occurrence']),
        ]);
    };

    $this->actingAs(occurrencesTestViewer());
    $restricted = $read();

    $this->actingAs(occurrencesTestViewer([ErrorsController::PERMISSION_VIEW_USERS]));
    $full = $read();

    personalRedactionTestMasked($restricted, $ids['user']);
    expect($restricted)->toContain('[IP masked]')
        ->and($full)->toContain(PERSONAL_REDACTION_TEST_IP);
});

it('keeps the user Error history screen to viewers with the users permission', function() {
    $ids = personalRedactionTestFixture();

    $this->actingAs(occurrencesTestViewer(PERSONAL_REDACTION_TEST_RESTRICTED));
    expect(fn() => $this->get('admin/users/' . $ids['user']->id . '/hiccup'))->toThrow(ForbiddenHttpException::class);
});

it('changes nothing stored when it masks', function() {
    $ids = personalRedactionTestFixture();
    $before = occurrencesTestRows($ids['error']);
    $error = Hiccup::getInstance()->getInbox()->getError($ids['error']);

    $this->actingAs(occurrencesTestViewer(PERSONAL_REDACTION_TEST_RESTRICTED));
    $this->get('admin/hiccup/errors/' . $ids['error'])->assertOk();

    expect(occurrencesTestRows($ids['error']))->toBe($before)
        ->and(Hiccup::getInstance()->getInbox()->getError($ids['error'])['message'])->toBe($error['message'])
        ->and(Hiccup::getInstance()->getInbox()->getError($ids['error'])['fingerprint'])->toBe($error['fingerprint']);
});
