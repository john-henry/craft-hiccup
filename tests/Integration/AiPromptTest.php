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
use johnhenry\hiccup\Hiccup;
use johnhenry\hiccup\records\ErrorRecord;
use johnhenry\hiccup\records\ErrorTagRecord;
use johnhenry\hiccup\records\ErrorUserRecord;
use johnhenry\hiccup\records\OccurrenceRecord;
use johnhenry\hiccupcore\Status;
use yii\web\BadRequestHttpException;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;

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
    Craft::$app->set('userPermissions', $this->originalPermissions);
    Craft::$app->edition = $this->originalEdition;
});

/**
 * Inserts an error whose frames point at lines of this file, plus an affected user.
 *
 * @param int $line The line the error was thrown on.
 * @return array{id: int, user: User}
 */
function aiPromptTestError(int $line): array
{
    $self = 'plugins/craft-hiccup/tests/Integration/AiPromptTest.php';
    $now = Db::prepareDateForDb(CarbonImmutable::now('UTC'));

    Db::insert(ErrorRecord::tableName(), [
        'fingerprint' => sha1(StringHelper::randomString(20)),
        'class' => 'App\\Members\\MemberNotFoundException',
        'message' => 'User jane@example.com not found at https://shop.example.org/reset?token=abc123',
        'file' => $self,
        'line' => $line,
        'source' => 'queue',
        'url' => 'https://shop.example.org/account/orders?id=5',
        'environment' => 'production',
        'status' => Status::UNRESOLVED,
        'count' => 7,
        'userCount' => 1,
        'firstSeen' => $now,
        'lastSeen' => $now,
        'plugin' => 'hiccup',
        'lastFrames' => Json::encode([
            ['file' => 'vendor/acme/lib/src/Thing.php', 'line' => 99, 'class' => 'Acme\\Thing', 'function' => 'run'],
        ]),
        'dateCreated' => $now,
        'dateUpdated' => $now,
        'uid' => StringHelper::UUID(),
    ]);
    $id = (int)Craft::$app->getDb()->getLastInsertID(ErrorRecord::tableName());

    $user = new User();
    $user->username = 'ai-member-' . StringHelper::randomString(8);
    $user->email = $user->username . '@example.test';
    expect(Craft::$app->getElements()->saveElement($user))->toBeTrue();

    Db::insert(ErrorUserRecord::tableName(), [
        'errorId' => $id,
        'userId' => $user->id,
        'count' => 1,
        'firstSeen' => $now,
        'lastSeen' => $now,
        'lastMethod' => 'GET',
        'lastUrl' => 'https://shop.example.org/account/orders',
    ]);

    return ['id' => $id, 'user' => $user];
}

it('builds an AI prompt with code but no user details', function() {
    $line = __LINE__; $codeMarker = 'aipromptcodemarker';
    ['id' => $id, 'user' => $user] = aiPromptTestError($line);

    $text = Hiccup::getInstance()->getAiPrompt()->forError($id);
    $viewer = aiPromptTestRequestViewer();
    $this->grants[$viewer->id] = [...$this->grants[$viewer->id], ErrorsController::PERMISSION_VIEW_USERS];

    // A prompt for nobody masks personal information before addresses are blanked; one for a viewer who may see it is blanked only.
    expect(Hiccup::getInstance()->getAiPrompt()->build($id, null, $viewer)['text'])->toContain('User [email] not found at https://shop.example.org/reset?token=%5Bmasked%5D');

    expect($text)->toContain('App\\Members\\MemberNotFoundException')
        ->and($text)->toContain('AiPromptTest.php:' . $line)
        ->and($text)->toContain('aipromptcodemarker')
        ->and($text)->toContain('User [email masked] not found at https://shop.example.org/reset?token=%5Bmasked%5D')
        ->and($text)->not->toContain('token=abc123')
        ->and($text)->toContain(Craft::$app->getVersion())
        ->and($text)->toContain(PHP_VERSION)
        ->and($text)->toContain('Occurrences: 7')
        ->and($text)->toMatch('/- Occurrences: 7 \(\d+ today, \d+ in the last 7 days, \d+ in the last 30 days, UTC days\)/')
        ->and($text)->toContain('Queue job')
        ->and($text)->toContain('hiccup ' . Hiccup::getInstance()->getVersion())
        ->and($text)->toContain("\n- Raised in: `" . Hiccup::getInstance()->name)
        ->and($text)->not->toContain('- From: ')
        ->and($text)->not->toContain('jane@example.com')
        ->and($text)->not->toContain($user->email)
        ->and($text)->not->toContain($user->username)
        ->and(substr_count($text, 'shop.example.org'))->toBe(2)
        ->and($text)->not->toContain('/account/orders')
        ->and($text)->not->toContain('vendor/acme/lib')
        ->and($text)->not->toContain('licenseKey');
});

it('lists only enabled plugins in the AI prompt', function() {
    ['id' => $id] = aiPromptTestError(1);

    $text = Hiccup::getInstance()->getAiPrompt()->forError($id);
    $disabled = array_filter(
        Craft::$app->getPlugins()->getAllPluginInfo(),
        fn(array $info) => !$info['isEnabled'],
    );

    foreach (array_keys($disabled) as $handle) {
        expect($text)->not->toContain('- ' . $handle . ' ');
    }

    expect($text)->toContain('- hiccup ');
});

it('returns the AI prompt as JSON to a viewer only', function() {
    ['id' => $id] = aiPromptTestError(1);

    $viewer = new User();
    $viewer->username = 'ai-viewer-' . StringHelper::randomString(8);
    $viewer->email = $viewer->username . '@example.test';
    expect(Craft::$app->getElements()->saveElement($viewer))->toBeTrue();
    $this->grants[$viewer->id] = ['accessCp', 'accessPlugin-hiccup', ErrorsController::PERMISSION_VIEW];

    $this->actingAs($viewer);
    $this->http('get', 'actions/hiccup/issues/ai-prompt?id=' . $id)
        ->addHeader('Accept', 'application/json')
        ->send()
        ->assertOk()
        ->assertJson(['success' => true])
        ->assertSee('MemberNotFoundException');

    $outsider = new User();
    $outsider->username = 'ai-outsider-' . StringHelper::randomString(8);
    $outsider->email = $outsider->username . '@example.test';
    expect(Craft::$app->getElements()->saveElement($outsider))->toBeTrue();
    $this->grants[$outsider->id] = ['accessCp'];

    $this->actingAs($outsider);
    expect(fn() => $this->http('get', 'actions/hiccup/issues/ai-prompt?id=' . $id)->addHeader('Accept', 'application/json')->send())
        ->toThrow(ForbiddenHttpException::class);
});

it('includes the recorded environment but never the browser or OS', function() {
    ['id' => $id] = aiPromptTestError(1);

    Db::update(ErrorRecord::tableName(), ['lastContext' => Json::encode([
        'craftVersion' => '5.6.7',
        'craftEdition' => 'Team',
        'phpVersion' => '8.3.9',
        'requestType' => 'cp',
        'isLivePreview' => true,
        'plugins' => ['seomatic' => '5.1.2'],
        'browser' => 'Firefox 140',
        'os' => 'macOS',
    ])], ['id' => $id]);

    $text = Hiccup::getInstance()->getAiPrompt()->forError($id);

    expect($text)->toContain('Craft CMS 5.6.7 (Team)')
        ->and($text)->toContain('PHP 8.3.9')
        ->and($text)->toContain('Request type: Control panel request')
        ->and($text)->toContain('Live preview: yes')
        ->and($text)->toContain('- seomatic 5.1.2')
        ->and($text)->not->toContain('Firefox')
        ->and($text)->not->toContain('macOS');
});

/**
 * Holds hard-coded credentials for a quoted-code frame to point at.
 *
 * @return array<string, string>
 */
function aiPromptTestHardCodedSecrets(): array
{
    $apiKey = 'sk_live_aimarker1';

    return [
        'password' => 'aimarker2',
        'title' => 'Shown as written',
    ];
}



it('masks hard-coded credentials in quoted code and never quotes a config file', function() {
    $now = Db::prepareDateForDb(CarbonImmutable::now('UTC'));
    $self = 'plugins/craft-hiccup/tests/Integration/AiPromptTest.php';

    Db::insert(ErrorRecord::tableName(), [
        'fingerprint' => sha1(StringHelper::randomString(20)),
        'class' => 'RuntimeException',
        'message' => 'Boom',
        'file' => $self,
        'line' => (new ReflectionFunction('aiPromptTestHardCodedSecrets'))->getStartLine() + 4,
        'source' => 'web',
        'environment' => 'production',
        'status' => Status::UNRESOLVED,
        'count' => 1,
        'firstSeen' => $now,
        'lastSeen' => $now,
        'lastFrames' => Json::encode([
            ['file' => 'config/general.php', 'line' => 16, 'class' => null, 'function' => '{closure}'],
        ]),
        'dateCreated' => $now,
        'dateUpdated' => $now,
        'uid' => StringHelper::UUID(),
    ]);
    $id = (int)Craft::$app->getDb()->getLastInsertID(ErrorRecord::tableName());
    $configLine = trim(file(CRAFT_BASE_PATH . '/config/general.php', FILE_IGNORE_NEW_LINES)[15]);

    $text = Hiccup::getInstance()->getAiPrompt()->forError($id);

    expect($text)->toContain("\$apiKey = '[masked]';")
        ->and($text)->toContain("'password' => '[masked]',")
        ->and($text)->toContain("'title' => 'Shown as written',")
        ->and($text)->not->toContain('aimarker')
        ->and($text)->toContain('`config/general.php:16`')
        ->and($text)->not->toContain($configLine);
});

/**
 * Saves a user who may view the inbox and its stored requests.
 *
 * The permission grants live in `test()->grants`, which the file's beforeEach reads.
 *
 * @return User
 */
function aiPromptTestRequestViewer(): User
{
    $viewer = new User();
    $viewer->username = 'ai-request-' . StringHelper::randomString(8);
    $viewer->email = $viewer->username . '@example.test';
    expect(Craft::$app->getElements()->saveElement($viewer))->toBeTrue();
    test()->grants[$viewer->id] = ['accessCp', 'accessPlugin-hiccup', ErrorsController::PERMISSION_VIEW, ErrorsController::PERMISSION_VIEW_REQUEST];

    return $viewer;
}

/**
 * Inserts an occurrence of an error with a stored request, chain and environment.
 *
 * @param int $errorId The error ID.
 * @param array<string, mixed> $overrides Column overrides.
 * @return int The occurrence ID.
 */
function aiPromptTestOccurrence(int $errorId, array $overrides = []): int
{
    Db::insert(OccurrenceRecord::tableName(), array_merge([
        'errorId' => $errorId,
        'occurredAt' => Db::prepareDateForDb(CarbonImmutable::now('UTC')),
        'source' => 'web',
        'message' => 'Boom',
        'url' => 'https://shop.example.org/checkout/pay?step=2',
        'statusCode' => 500,
        'frames' => '[]',
        'chain' => Json::encode([
            ['class' => 'PDOException', 'message' => 'Connection to db.internal refused for ops@example.com', 'file' => 'vendor/yiisoft/yii2/db/Connection.php', 'line' => 642],
        ]),
        'context' => Json::encode([
            'craftVersion' => '5.6.1',
            'craftEdition' => 'Pro',
            'phpVersion' => '8.2.20',
            'requestType' => 'site',
            'plugins' => ['hiccup' => '1.2.3'],
            'browser' => 'Firefox 140',
        ]),
        'request' => Json::encode([
            'method' => 'POST',
            'url' => 'https://shop.example.org/checkout/pay?step=2',
            'headers' => ['accept' => 'text/html', 'x-api-key' => 'aiheadersecret', 'x-trace' => 'aiheadermarker'],
            'body' => ['quantity' => '2'],
        ]),
        'tags' => '{}',
    ], $overrides));

    return (int)Craft::$app->getDb()->getLastInsertID(OccurrenceRecord::tableName());
}

it('copies the selected occurrence and lists what it included', function() {
    ['id' => $id] = aiPromptTestError(1);
    $older = aiPromptTestOccurrence($id, ['url' => 'https://shop.example.org/older-page', 'context' => Json::encode(['phpVersion' => '8.1.1'])]);
    $occurrenceId = aiPromptTestOccurrence($id);

    $prompt = Hiccup::getInstance()->getAiPrompt()->build($id, $occurrenceId, null);

    expect($prompt['included'])->toBe(['message', 'cause chain', 'stack trace', 'request line', 'environment', 'impact'])
        ->and($prompt['text'])->toContain('/checkout/pay?step=2')
        ->and($prompt['text'])->toContain('PHP 8.2.20')
        ->and($prompt['text'])->not->toContain('/older-page')
        ->and($prompt['text'])->not->toContain('POST')
        ->and($prompt['text'])->not->toContain('shop.example.org')
        ->and($prompt['text'])->not->toContain('aiheadermarker')
        ->and($prompt['text'])->not->toContain('quantity')
        ->and($prompt['text'])->not->toContain('Firefox');

    $olderText = Hiccup::getInstance()->getAiPrompt()->build($id, $older, null)['text'];

    expect($olderText)->toContain('/older-page')
        ->and($olderText)->toContain('PHP 8.1.1')
        ->and($olderText)->not->toContain('/checkout/pay');
});

it('gives the selected occurrence’s own source, and the mix only for the error as a whole', function() {
    ['id' => $id] = aiPromptTestError(1);
    Db::insert(ErrorTagRecord::tableName(), ['errorId' => $id, 'tagKey' => 'source', 'tagValue' => 'queue', 'count' => 5]);
    Db::insert(ErrorTagRecord::tableName(), ['errorId' => $id, 'tagKey' => 'source', 'tagValue' => 'web', 'count' => 2]);
    $web = aiPromptTestOccurrence($id, ['source' => 'web']);
    $prompts = Hiccup::getInstance()->getAiPrompt();

    expect($prompts->build($id, $web, null)['text'])->toContain("\n- Source: Web request\n")
        ->and($prompts->build($id, null, null)['text'])->toContain("\n- Source: Queue 5 · Web 2\n");
});

it('adds masked headers only for viewers with view-request', function() {
    ['id' => $id] = aiPromptTestError(1);
    $occurrenceId = aiPromptTestOccurrence($id);

    $viewer = new User();
    $viewer->username = 'ai-request-' . StringHelper::randomString(8);
    $viewer->email = $viewer->username . '@example.test';
    expect(Craft::$app->getElements()->saveElement($viewer))->toBeTrue();
    $this->grants[$viewer->id] = ['accessCp', 'accessPlugin-hiccup', ErrorsController::PERMISSION_VIEW];

    $this->actingAs($viewer);
    $plain = Json::decode($this->http('get', 'actions/hiccup/issues/ai-prompt?id=' . $id . '&occurrence=' . $occurrenceId)
        ->addHeader('Accept', 'application/json')
        ->send()
        ->assertOk()
        ->content);

    expect($plain['included'])->toContain('request line')
        ->and($plain['included'])->not->toContain('request headers')
        ->and($plain['text'])->not->toContain('aiheadermarker');

    $this->grants[$viewer->id] = [...$this->grants[$viewer->id], ErrorsController::PERMISSION_VIEW_REQUEST];
    $full = Json::decode($this->http('get', 'actions/hiccup/issues/ai-prompt?id=' . $id . '&occurrence=' . $occurrenceId)
        ->addHeader('Accept', 'application/json')
        ->send()
        ->assertOk()
        ->content);

    expect($full['included'])->toContain('request headers')
        ->and($full['included'])->toContain('request body')
        ->and($full['text'])->toContain('POST')
        ->and($full['text'])->toContain('aiheadermarker')
        ->and($full['text'])->toContain('quantity')
        ->and($full['text'])->not->toContain('aiheadersecret');

    $otherId = aiPromptTestError(1)['id'];
    expect(fn() => $this->http('get', 'actions/hiccup/issues/ai-prompt?id=' . $otherId . '&occurrence=' . $occurrenceId)->addHeader('Accept', 'application/json')->send())
        ->toThrow(NotFoundHttpException::class);
});

it('decides in one place whether a prompt may hold the stored request', function() {
    $prompts = Hiccup::getInstance()->getAiPrompt();
    $viewer = new User();
    $viewer->username = 'ai-rule-' . StringHelper::randomString(8);
    $viewer->email = $viewer->username . '@example.test';
    expect(Craft::$app->getElements()->saveElement($viewer))->toBeTrue();
    $this->grants[$viewer->id] = ['accessCp', 'accessPlugin-hiccup', ErrorsController::PERMISSION_VIEW];

    $without = $prompts->includesRequestFor($viewer);
    $this->grants[$viewer->id] = [...$this->grants[$viewer->id], ErrorsController::PERMISSION_VIEW_REQUEST];

    expect($without)->toBeFalse()
        ->and($prompts->includesRequestFor($viewer))->toBeTrue()
        ->and($prompts->includesRequestFor(null))->toBeFalse()
        ->and((string)file_get_contents(dirname(__DIR__, 2) . '/src/controllers/IssuesController.php'))->not->toContain('PERMISSION_VIEW_REQUEST');
});

it('gives the occurrences by visitor type in the Impact section, leaving out a type with none', function() {
    ['id' => $id] = aiPromptTestError(1);
    Db::update(ErrorRecord::tableName(), ['source' => 'web', 'count' => 6], ['id' => $id]);
    Db::insert(ErrorTagRecord::tableName(), ['errorId' => $id, 'tagKey' => 'source', 'tagValue' => 'web', 'count' => 4]);
    Db::insert(ErrorTagRecord::tableName(), ['errorId' => $id, 'tagKey' => 'source', 'tagValue' => 'console', 'count' => 2]);
    Db::insert(ErrorTagRecord::tableName(), ['errorId' => $id, 'tagKey' => 'visitor', 'tagValue' => 'system', 'count' => 2]);
    Db::insert(ErrorTagRecord::tableName(), ['errorId' => $id, 'tagKey' => 'visitor', 'tagValue' => 'bot', 'count' => 1]);

    $text = Hiccup::getInstance()->getAiPrompt()->forError($id);

    expect($text)->toContain("\n- Signed-in users: 1\n")
        ->and($text)->toContain("\n- Occurrences by visitor type: Known bot 1, Console, queue or log 2, Not classified 3\n")
        ->and($text)->not->toContain('From bots')
        ->and($text)->not->toContain('Likely human');
});

it('keeps the address a logged message is about, and blanks it for MCP', function() {
    ['id' => $id] = aiPromptTestError(1);
    Db::update(ErrorRecord::tableName(), [
        'class' => 'Log category cache-igniter',
        'message' => 'Stopped retrying URL `https://example.org/blog/a-long-post-title?page=2` after reaching the attempt limit.',
    ], ['id' => $id]);

    $service = Hiccup::getInstance()->getAiPrompt();
    $line = 'Stopped retrying URL `https://example.org/blog/a-long-post-title?page=2` after reaching the attempt limit.';

    expect(substr_count($service->build($id, null, null)['text'], $line))->toBe(2)
        ->and($service->forMcp($id, null, null)['text'])->toContain('Stopped retrying URL `[url]` after')
        ->and($service->forMcp($id, null, null)['text'])->not->toContain('a-long-post-title');
});

it('includes the cause chain', function() {
    ['id' => $id] = aiPromptTestError(1);
    Db::update(ErrorRecord::tableName(), ['lastChain' => Json::encode([
        ['class' => 'GuzzleHttp\\Exception\\ConnectException', 'message' => 'cURL error 7 for https://api.example.org/x', 'file' => 'vendor/guzzle/Client.php', 'line' => 12],
        ['class' => "Bad`Class\nInjected", 'message' => '', 'file' => '', 'line' => 0],
    ])], ['id' => $id]);

    $prompt = Hiccup::getInstance()->getAiPrompt()->build($id, null, null);

    expect($prompt['included'])->toContain('cause chain')
        ->and($prompt['text'])->toContain('## Caused by')
        ->and($prompt['text'])->toContain('`GuzzleHttp\\Exception\\ConnectException`: cURL error 7 for https://api.example.org/x (`vendor/guzzle/Client.php:12`)')
        ->and($prompt['text'])->not->toContain("\nInjected");
});

it('labels a database error’s codes as the exception panel does', function(?string $driver, string $message, string $codes) {
    ['id' => $id] = aiPromptTestError(1);
    Db::update(ErrorRecord::tableName(), [
        'class' => 'yii\\db\\Exception',
        'message' => $message,
        'lastContext' => $driver !== null ? Json::encode(['dbDriver' => $driver]) : null,
    ], ['id' => $id]);

    expect(Hiccup::getInstance()->getAiPrompt()->forError($id))->toContain("\n- Code: `{$codes}`\n");
})->with([
    'MySQL' => ['MySQL', 'SQLSTATE[22003]: Numeric value out of range: 1264 Out of range value', 'SQLSTATE 22003 · MySQL error 1264'],
    'MariaDB' => ['MariaDB', 'SQLSTATE[22003]: Numeric value out of range: 1264 Out of range value', 'SQLSTATE 22003 · MariaDB error 1264'],
    'not recorded' => [null, 'SQLSTATE[HY000] [2002] Connection refused', 'SQLSTATE HY000 · Error 2002'],
    'PostgreSQL' => ['PostgreSQL', 'SQLSTATE[23505]: Unique violation: 7 ERROR:  duplicate key value', 'SQLSTATE 23505'],
    'PostgreSQL connection, not recorded' => [null, 'SQLSTATE[08006] [7] FATAL:  password authentication failed', 'SQLSTATE 08006'],
]);

it('keeps forError output for existing callers', function() {
    ['id' => $id] = aiPromptTestError(1);
    $service = Hiccup::getInstance()->getAiPrompt();

    expect($service->forError($id))->toBe($service->build($id, null, null)['text'])
        ->and($service->build($id, null, null)['included'])->not->toContain('request line');
});

it('caps the headers and the body for viewers with view-request', function() {
    ['id' => $id] = aiPromptTestError(1);
    $headers = [];

    for ($i = 1; $i <= 60; $i++) {
        $headers['x-h' . $i] = 'v' . $i;
    }

    $headers['x-h1'] = str_repeat('v', 600);
    $headers[str_repeat('n', 150)] = 'dropped-by-count';
    unset($headers['x-h2']);
    $headers = ['x-h2' => 'longname-' . str_repeat('k', 10)] + $headers;
    $longName = str_repeat('m', 150);
    $headers = [$longName => 'named'] + $headers;

    $occurrenceId = aiPromptTestOccurrence($id, ['request' => Json::encode([
        'method' => 'POST',
        'url' => 'https://shop.example.org/a',
        'headers' => $headers,
        'body' => str_repeat('b', 5000),
    ])]);

    $text = Hiccup::getInstance()->getAiPrompt()->build($id, $occurrenceId, aiPromptTestRequestViewer())['text'];

    expect($text)->toContain('(12 more headers)')
        ->and($text)->toContain(str_repeat('m', 100) . ': named')
        ->and($text)->not->toContain(str_repeat('m', 101))
        ->and($text)->toContain('x-h1: ' . str_repeat('v', 500) . "\n")
        ->and($text)->not->toContain(str_repeat('v', 501))
        ->and($text)->not->toContain('dropped-by-count')
        ->and($text)->toContain(str_repeat('b', 4000))
        ->and($text)->not->toContain(str_repeat('b', 4001));
});

it('fences header values and bodies that hold backtick runs', function() {
    ['id' => $id] = aiPromptTestError(1);
    $occurrenceId = aiPromptTestOccurrence($id, ['request' => Json::encode([
        'method' => 'POST',
        'url' => 'https://shop.example.org/a',
        'headers' => ['x-note' => 'a ``` b'],
        'body' => "before\n````\n## not a heading",
    ])]);

    $lines = explode("\n", Hiccup::getInstance()->getAiPrompt()->build($id, $occurrenceId, aiPromptTestRequestViewer())['text']);
    $header = array_search('x-note: a ``` b', $lines, true);
    $bodyLine = array_search('## not a heading', $lines, true);

    expect($header)->toBeInt()
        ->and($lines[$header - 1])->toBe('````')
        ->and($bodyLine)->toBeInt()
        ->and($lines[$bodyLine - 3])->toBe('`````')
        ->and($lines[$bodyLine + 1])->toBe('`````');
});

it('refuses an occurrence ID that is not a positive number, and a user without view', function() {
    ['id' => $id] = aiPromptTestError(1);
    $occurrenceId = aiPromptTestOccurrence($id);

    $viewer = new User();
    $viewer->username = 'ai-bad-' . StringHelper::randomString(8);
    $viewer->email = $viewer->username . '@example.test';
    expect(Craft::$app->getElements()->saveElement($viewer))->toBeTrue();
    $this->grants[$viewer->id] = ['accessCp', 'accessPlugin-hiccup', ErrorsController::PERMISSION_VIEW];
    $this->actingAs($viewer);

    foreach (['abc', '0', '-3', '1.5', 'occurrence[]=1'] as $value) {
        $query = str_contains($value, '=') ? $value : 'occurrence=' . $value;

        expect(fn() => $this->http('get', 'actions/hiccup/issues/ai-prompt?id=' . $id . '&' . $query)->addHeader('Accept', 'application/json')->send())
            ->toThrow(BadRequestHttpException::class, 'Invalid occurrence ID.');
    }

    $this->grants[$viewer->id] = ['accessCp', 'accessPlugin-hiccup'];
    expect(fn() => $this->http('get', 'actions/hiccup/issues/ai-prompt?id=' . $id . '&occurrence=' . $occurrenceId)->addHeader('Accept', 'application/json')->send())
        ->toThrow(ForbiddenHttpException::class);
});

it('describes a console command with emails blanked, and a queue job', function() {
    ['id' => $id] = aiPromptTestError(1);
    $console = aiPromptTestOccurrence($id, ['source' => 'console', 'url' => null, 'request' => null, 'context' => Json::encode([
        'requestType' => 'console',
        'command' => ['route' => 'users/activation-email', 'arguments' => ['ops@example.com', '--force']],
    ])]);
    $queue = aiPromptTestOccurrence($id, ['source' => 'queue', 'url' => null, 'request' => null, 'context' => Json::encode([
        'requestType' => 'queue',
        'job' => ['class' => 'craft\\queue\\jobs\\ResaveElements', 'description' => 'Resaving for jane@example.com', 'attempt' => 2],
    ])]);
    $service = Hiccup::getInstance()->getAiPrompt();
    $viewer = aiPromptTestRequestViewer();
    // Someone who may see personal information, so what's tested is the blanking every prompt gets.
    $this->grants[$viewer->id] = [...$this->grants[$viewer->id], ErrorsController::PERMISSION_VIEW_USERS];

    $consoleText = $service->build($id, $console, $viewer)['text'];
    $queueText = $service->build($id, $queue, $viewer)['text'];

    expect($consoleText)->toContain('- Console command: `users/activation-email [email] --force`')
        ->and($consoleText)->not->toContain('ops@example.com')
        ->and($consoleText)->not->toContain('## Request')
        ->and($queueText)->toContain('- Queue job: `craft\\queue\\jobs\\ResaveElements` `Resaving for [email]`, attempt 2')
        ->and($queueText)->not->toContain('jane@example.com');
});
