<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

use Carbon\CarbonImmutable;
use craft\console\Request as ConsoleRequest;
use craft\db\Query;
use craft\elements\User;
use craft\events\ExceptionEvent;
use craft\helpers\App;
use craft\helpers\Db;
use craft\helpers\Json;
use craft\helpers\StringHelper;
use craft\web\Request;
use johnhenry\hiccup\capture\Craft5Capture;
use johnhenry\hiccup\console\controllers\RedactController;
use johnhenry\hiccup\Hiccup;
use johnhenry\hiccup\records\ErrorRecord;
use johnhenry\hiccup\records\ErrorTagRecord;
use johnhenry\hiccup\records\ErrorUserRecord;
use johnhenry\hiccup\records\OccurrenceRecord;
use johnhenry\hiccup\services\CredentialRedaction;
use johnhenry\hiccupcore\Status;
use yii\console\ExitCode;

// Synthetic credentials only. Each is unique so a leak names the place it came from.
const CREDENTIAL_MASKING_TEST_MAGIC = 'Mg7xT2pLr9Vk4Nw8Zs3B';
const CREDENTIAL_MASKING_TEST_RESET = '9f86d081884c7d659a2feaa0c55ad015a3bf4f1b';
const CREDENTIAL_MASKING_TEST_INVITE = 'Iv4Qm2Rx9Lp7Wz3Kt8Na';
const CREDENTIAL_MASKING_TEST_STATE = 'St8Lm3Xv9Rt2Qp5';
const CREDENTIAL_MASKING_TEST_CODE = 'Cd4AY0eG7QxWz9Lp';
const CREDENTIAL_MASKING_TEST_HEADER = 'hdrP0ison4567890';
const CREDENTIAL_MASKING_TEST_SESSION = 'sesP0ison4567890';
const CREDENTIAL_MASKING_TEST_BEARER = 'brrP0ison4567890';
const CREDENTIAL_MASKING_TEST_BODY = 'bdyP0ison4567890';
const CREDENTIAL_MASKING_TEST_UID = '5f0c1a2b-1c2d-4e3f-8a9b-0c1d2e3f4a5b';
const CREDENTIAL_MASKING_TEST_EMAIL = 'aoife.masking@example.test';
const CREDENTIAL_MASKING_TEST_LEAKS = [
    CREDENTIAL_MASKING_TEST_MAGIC,
    CREDENTIAL_MASKING_TEST_RESET,
    CREDENTIAL_MASKING_TEST_INVITE,
    CREDENTIAL_MASKING_TEST_STATE,
    CREDENTIAL_MASKING_TEST_CODE,
    CREDENTIAL_MASKING_TEST_HEADER,
    CREDENTIAL_MASKING_TEST_SESSION,
    CREDENTIAL_MASKING_TEST_BEARER,
    CREDENTIAL_MASKING_TEST_BODY,
];

beforeEach(function() {
    $this->storeRequestDetails = Hiccup::getInstance()->getSettings()->storeRequestDetails;
    Hiccup::getInstance()->getSettings()->storeRequestDetails = true;
});

afterEach(function() {
    Hiccup::getInstance()->getSettings()->storeRequestDetails = $this->storeRequestDetails;
});

/**
 * Asserts that text holds none of the synthetic credentials, as written or percent-encoded.
 *
 * @param string $text The text.
 * @return void
 */
function credentialMaskingTestClean(string $text): void
{
    foreach (CREDENTIAL_MASKING_TEST_LEAKS as $leak) {
        expect($text)->not->toContain($leak)
            ->and(rawurldecode($text))->not->toContain($leak);
    }
}

/**
 * Returns every stored column of an error, its occurrences, affected users and tags as one text.
 *
 * @param int $errorId The error ID.
 * @return string
 */
function credentialMaskingTestStored(int $errorId): string
{
    return Json::encode([
        (new Query())->from(ErrorRecord::tableName())->where(['id' => $errorId])->all(),
        (new Query())->from(OccurrenceRecord::tableName())->where(['errorId' => $errorId])->all(),
        (new Query())->from(ErrorUserRecord::tableName())->where(['errorId' => $errorId])->all(),
        (new Query())->from(ErrorTagRecord::tableName())->where(['errorId' => $errorId])->all(),
    ]);
}

/**
 * Captures one web error, signed in, whose request carries a synthetic credential in every place a URL, header or body can.
 *
 * @param User $user The signed-in user.
 * @return int The error ID.
 */
function credentialMaskingTestWeb(User $user): int
{
    $server = $_SERVER;
    $original = Craft::$app->getRequest();
    $users = Craft::$app->getUser();
    $identity = $users->getIdentity();

    /** @var Request $request */
    $request = Craft::createObject(App::webRequestConfig());
    $request->setHostInfo('https://site.test');
    $request->setUrl('/magic/' . CREDENTIAL_MASKING_TEST_MAGIC . '?code=' . CREDENTIAL_MASKING_TEST_CODE . '&id=' . CREDENTIAL_MASKING_TEST_UID);
    $request->setQueryParams(['code' => CREDENTIAL_MASKING_TEST_CODE, 'id' => CREDENTIAL_MASKING_TEST_UID]);
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $headers = $request->getHeaders();
    $headers->set('Referer', 'https://site.test/reset-password/' . CREDENTIAL_MASKING_TEST_RESET);
    $headers->set('X-Original-URL', '/invite/' . CREDENTIAL_MASKING_TEST_INVITE);
    $headers->set('X-Auth-Token', CREDENTIAL_MASKING_TEST_HEADER);
    $headers->set('X-Session-Id', CREDENTIAL_MASKING_TEST_SESSION);
    $headers->set('X-Upstream', 'Bearer ' . CREDENTIAL_MASKING_TEST_BEARER);
    $headers->set('X-Request-Id', CREDENTIAL_MASKING_TEST_UID);
    $headers->set('Content-Type', 'application/x-www-form-urlencoded');
    $request->setBodyParams([
        'email' => CREDENTIAL_MASKING_TEST_EMAIL,
        'payload' => Json::encode(['user' => ['name' => 'Aoife'], 'api_key' => CREDENTIAL_MASKING_TEST_BODY]),
        'data' => rtrim(strtr(base64_encode(Json::encode(['password' => CREDENTIAL_MASKING_TEST_BODY])), '+/', '-_'), '='),
        'note' => 'Came back with state=' . CREDENTIAL_MASKING_TEST_STATE,
    ]);
    Craft::$app->set('request', $request);
    $users->setIdentity($user);

    try {
        (new Craft5Capture())->handleWebException(new ExceptionEvent([
            'exception' => new RuntimeException('Magic link /magic/' . CREDENTIAL_MASKING_TEST_MAGIC . ' failed (state=' . CREDENTIAL_MASKING_TEST_STATE . ')'),
        ]));
    } finally {
        $users->setIdentity($identity);
        $_SERVER = $server;
        Craft::$app->set('request', $original);
    }

    return (int)(new Query())->select(['id'])->from(ErrorRecord::tableName())->where(['class' => RuntimeException::class])->orderBy(['id' => SORT_DESC])->scalar();
}

/**
 * Inserts an error, as an earlier version stored it, with an occurrence, an affected-user row and path tags, all holding credentials.
 *
 * @param int $userId The affected user's ID.
 * @return int The error ID.
 */
function credentialMaskingTestOldError(int $userId): int
{
    $now = Db::prepareDateForDb(CarbonImmutable::now('UTC'));
    $url = 'https://site.test/magic/' . CREDENTIAL_MASKING_TEST_MAGIC . '?step=2';
    $chain = Json::encode([['class' => 'PDOException', 'message' => 'Callback code=' . CREDENTIAL_MASKING_TEST_CODE, 'file' => 'a.php', 'line' => 3]]);
    $context = Json::encode([
        'craftVersion' => '5.6.0',
        'job' => ['class' => 'app\\jobs\\Send', 'description' => 'Sending /invite/' . CREDENTIAL_MASKING_TEST_INVITE, 'attempt' => 1, 'id' => '7'],
        'command' => ['route' => 'sync/run', 'arguments' => ['--dsn=mysql:host=db;password=' . CREDENTIAL_MASKING_TEST_BODY, '--limit=5']],
    ]);

    Db::insert(ErrorRecord::tableName(), [
        'fingerprint' => sha1('credential-masking-old'),
        'class' => 'App\\OldError',
        'message' => 'Magic link /magic/' . CREDENTIAL_MASKING_TEST_MAGIC . ' failed (state=' . CREDENTIAL_MASKING_TEST_STATE . ')',
        'file' => 'modules/Auth.php',
        'line' => 10,
        'source' => 'web',
        'url' => $url,
        'environment' => 'production',
        'status' => Status::UNRESOLVED,
        'count' => 3,
        'firstSeen' => $now,
        'lastSeen' => $now,
        'lastChain' => $chain,
        'lastContext' => $context,
        'dateCreated' => $now,
        'dateUpdated' => $now,
        'uid' => StringHelper::UUID(),
    ]);
    $errorId = (int)Craft::$app->getDb()->getLastInsertID(ErrorRecord::tableName());

    Db::insert(OccurrenceRecord::tableName(), [
        'errorId' => $errorId,
        'occurredAt' => $now,
        'source' => 'web',
        'message' => 'Magic link /magic/' . CREDENTIAL_MASKING_TEST_MAGIC . ' failed',
        'url' => $url,
        'userId' => $userId,
        'frames' => '[]',
        'chain' => $chain,
        'context' => $context,
        'request' => Json::encode([
            'method' => 'GET',
            'url' => $url,
            'headers' => ['X-Auth-Token' => CREDENTIAL_MASKING_TEST_HEADER, 'Referer' => 'https://site.test/reset-password/' . CREDENTIAL_MASKING_TEST_RESET, 'Accept' => 'text/html'],
            'body' => ['email' => CREDENTIAL_MASKING_TEST_EMAIL, 'note' => 'Bearer ' . CREDENTIAL_MASKING_TEST_BEARER],
            'bodyTruncated' => false,
            'bodyWithheld' => false,
            'bodySize' => 10,
            'files' => [],
            'userAgent' => 'Mozilla/5.0',
        ]),
        'tags' => Json::encode(['path' => ['/magic/' . CREDENTIAL_MASKING_TEST_MAGIC], 'source' => ['web']]),
    ]);

    Db::insert(ErrorUserRecord::tableName(), [
        'errorId' => $errorId,
        'userId' => $userId,
        'count' => 1,
        'firstSeen' => $now,
        'lastSeen' => $now,
        'lastUrl' => $url,
        'lastMethod' => 'GET',
        'lastReferrer' => 'https://site.test/reset-password/' . CREDENTIAL_MASKING_TEST_RESET,
    ]);

    foreach (['/magic/' . CREDENTIAL_MASKING_TEST_MAGIC => 2, '/magic/[masked]' => 1, '/magic/' . CREDENTIAL_MASKING_TEST_INVITE => 4, '/shop' => 5] as $value => $count) {
        Db::insert(ErrorTagRecord::tableName(), ['errorId' => $errorId, 'tagKey' => 'path', 'tagValue' => $value, 'count' => $count]);
    }

    return $errorId;
}

/**
 * Inserts an error with no credentials anywhere, as an earlier version stored it.
 *
 * @return int The error ID.
 */
function credentialMaskingTestCleanError(): int
{
    $now = Db::prepareDateForDb(CarbonImmutable::now('UTC'));

    Db::insert(ErrorRecord::tableName(), [
        'fingerprint' => sha1('credential-masking-clean'),
        'class' => 'App\\CleanError',
        'message' => 'Order ' . CREDENTIAL_MASKING_TEST_UID . ' moved to state=processing for ' . CREDENTIAL_MASKING_TEST_EMAIL,
        'file' => 'modules/Shop.php',
        'line' => 4,
        'source' => 'web',
        'url' => 'https://site.test/orders/' . CREDENTIAL_MASKING_TEST_UID . '?page=2',
        'environment' => 'production',
        'status' => Status::UNRESOLVED,
        'count' => 1,
        'firstSeen' => $now,
        'lastSeen' => $now,
        'dateCreated' => $now,
        'dateUpdated' => $now,
        'uid' => StringHelper::UUID(),
    ]);

    return (int)Craft::$app->getDb()->getLastInsertID(ErrorRecord::tableName());
}

/**
 * Saves a user.
 *
 * @return User
 */
function credentialMaskingTestUser(): User
{
    $user = new User();
    $user->username = 'masking-' . StringHelper::randomString(8);
    $user->email = CREDENTIAL_MASKING_TEST_EMAIL;
    expect(Craft::$app->getElements()->saveElement($user))->toBeTrue();

    return $user;
}

/**
 * Runs the console action and returns its exit code and output.
 *
 * @param bool $apply The --apply option.
 * @return array{0: int, 1: string}
 */
function credentialMaskingTestConsole(bool $apply): array
{
    $controller = new class('redact', Craft::$app) extends RedactController {
        public string $captured = '';

        public function stdout($string): int
        {
            $this->captured .= $string;

            return strlen($string);
        }

        public function stderr($string): int
        {
            $this->captured .= $string;

            return strlen($string);
        }
    };
    $controller->interactive = false;
    $controller->apply = $apply;

    return [$controller->actionCredentials(), $controller->captured];
}

describe('Credential masking at capture', function() {
    it('masks every credential before it is stored, keeping the route, the user UID and the personal data', function() {
        $errorId = credentialMaskingTestWeb(credentialMaskingTestUser());
        $stored = credentialMaskingTestStored($errorId);
        $error = (new Query())->from(ErrorRecord::tableName())->where(['id' => $errorId])->one();
        $occurrence = (new Query())->from(OccurrenceRecord::tableName())->where(['errorId' => $errorId])->one();
        $request = Json::decode((string)$occurrence['request']);
        $user = (new Query())->from(ErrorUserRecord::tableName())->where(['errorId' => $errorId])->one();
        $paths = (new Query())->select(['tagValue'])->from(ErrorTagRecord::tableName())->where(['errorId' => $errorId, 'tagKey' => 'path'])->column();

        credentialMaskingTestClean($stored);

        expect($error['message'])->toBe('Magic link /magic/[masked] failed (state=[masked])')
            ->and($error['url'])->toBe('https://site.test/magic/[masked]?code=%5Bmasked%5D&id=' . CREDENTIAL_MASKING_TEST_UID)
            ->and($paths)->toBe(['/magic/[masked]'])
            ->and($user['lastReferrer'])->toBe('https://site.test/reset-password/[masked]')
            ->and($request['headers']['X-Original-URL'] ?? $request['headers']['x-original-url'] ?? null)->toBe('/invite/[masked]')
            ->and($request['headers']['X-Request-Id'] ?? $request['headers']['x-request-id'] ?? null)->toBe(CREDENTIAL_MASKING_TEST_UID)
            ->and($request['body']['email'])->toBe(CREDENTIAL_MASKING_TEST_EMAIL)
            ->and($request['body']['note'])->toBe('Came back with state=[masked]')
            ->and(Json::decode($request['body']['payload']))->toBe(['user' => ['name' => 'Aoife'], 'api_key' => '[masked]']);
    });

    it('masks a console argument holding a credential pair or a route token before it is stored', function() {
        $original = Craft::$app->getRequest();
        Craft::$app->set('request', new ConsoleRequest([
            'params' => ['sync/run', '--dsn=mysql:host=db;password=' . CREDENTIAL_MASKING_TEST_BODY, 'https://site.test/magic/' . CREDENTIAL_MASKING_TEST_MAGIC, 'plain'],
        ]));

        try {
            (new Craft5Capture())->handleConsoleException(new ExceptionEvent(['exception' => new LogicException('Sync failed')]));
        } finally {
            Craft::$app->set('request', $original);
        }

        $context = (new Query())->select(['lastContext'])->from(ErrorRecord::tableName())->where(['class' => LogicException::class])->scalar();

        credentialMaskingTestClean((string)$context);
        expect(Json::decode((string)$context)['command']['arguments'])->toBe([
            '--dsn=mysql:host=db;password=[masked]',
            'https://site.test/magic/[masked]',
            'plain',
        ]);
    });
});

describe('Masking stored credentials again', function() {
    it('counts what would change on a dry run and writes nothing', function() {
        $errorId = credentialMaskingTestOldError(credentialMaskingTestUser()->id);
        $cleanId = credentialMaskingTestCleanError();
        $before = credentialMaskingTestStored($errorId);

        $report = Hiccup::getInstance()->getCredentialRedaction()->run(false);

        expect(credentialMaskingTestStored($errorId))->toBe($before)
            ->and($report['tables'][CredentialRedaction::ERRORS]['rows'])->toBe(1)
            ->and($report['tables'][CredentialRedaction::ERRORS]['fields'])->toBe(['message' => 1, 'url' => 1, 'lastChain' => 1, 'lastContext' => 1])
            ->and($report['tables'][CredentialRedaction::OCCURRENCES]['fields'])->toBe(['message' => 1, 'url' => 1, 'chain' => 1, 'context' => 1, 'request' => 1, 'tags' => 1])
            ->and($report['tables'][CredentialRedaction::USERS]['fields'])->toBe(['lastUrl' => 1, 'lastReferrer' => 1])
            ->and($report['tables'][CredentialRedaction::TAGS]['rows'])->toBe(2)
            ->and($report['merged'])->toBe(2)
            ->and($report['skipped'])->toBe(0)
            ->and($cleanId)->toBeGreaterThan(0);
    });

    it('masks every stored copy, keeps the fingerprint and the tag totals, deletes no error or occurrence, and changes nothing on a second run', function() {
        $errorId = credentialMaskingTestOldError(credentialMaskingTestUser()->id);
        $cleanId = credentialMaskingTestCleanError();
        $cleanBefore = credentialMaskingTestStored($cleanId);
        $fingerprint = (new Query())->select(['fingerprint'])->from(ErrorRecord::tableName())->where(['id' => $errorId])->scalar();
        $occurrences = (new Query())->from(OccurrenceRecord::tableName())->where(['errorId' => $errorId])->count();

        $report = Hiccup::getInstance()->getCredentialRedaction()->run(true);
        $error = (new Query())->from(ErrorRecord::tableName())->where(['id' => $errorId])->one();
        $occurrence = (new Query())->from(OccurrenceRecord::tableName())->where(['errorId' => $errorId])->one();
        $tags = (new Query())->select(['count'])->from(ErrorTagRecord::tableName())->where(['errorId' => $errorId, 'tagKey' => 'path'])->indexBy('tagValue')->column();

        credentialMaskingTestClean(credentialMaskingTestStored($errorId));

        expect($report['merged'])->toBe(2)
            ->and($report['skipped'])->toBe(0)
            ->and($error['fingerprint'])->toBe($fingerprint)
            ->and($error['message'])->toBe('Magic link /magic/[masked] failed (state=[masked])')
            ->and($error['url'])->toBe('https://site.test/magic/[masked]?step=2')
            ->and(Json::decode((string)$error['lastChain'])[0]['message'])->toBe('Callback code=[masked]')
            ->and(Json::decode((string)$error['lastContext'])['command']['arguments'])->toBe(['--dsn=mysql:host=db;password=[masked]', '--limit=5'])
            ->and(Json::decode((string)$error['lastContext'])['job']['description'])->toBe('Sending /invite/[masked]')
            ->and(Json::decode((string)$error['lastContext'])['craftVersion'])->toBe('5.6.0')
            ->and(Json::decode((string)$occurrence['request'])['headers'])->toBe(['X-Auth-Token' => '[masked]', 'Referer' => 'https://site.test/reset-password/[masked]', 'Accept' => 'text/html'])
            ->and(Json::decode((string)$occurrence['request'])['body'])->toBe(['email' => CREDENTIAL_MASKING_TEST_EMAIL, 'note' => 'Bearer [masked]'])
            ->and(Json::decode((string)$occurrence['tags']))->toBe(['path' => ['/magic/[masked]'], 'source' => ['web']])
            ->and((new Query())->from(OccurrenceRecord::tableName())->where(['errorId' => $errorId])->count())->toBe($occurrences)
            ->and(array_map('intval', $tags))->toBe(['/magic/[masked]' => 7, '/shop' => 5])
            ->and(credentialMaskingTestStored($cleanId))->toBe($cleanBefore);

        $again = Hiccup::getInstance()->getCredentialRedaction()->run(true);

        expect(array_sum(array_column($again['tables'], 'rows')))->toBe(0)
            ->and($again['merged'])->toBe(0);
    });
});

describe('hiccup/redact/credentials', function() {
    it('prints a dry run report by table and column, and changes nothing', function() {
        $errorId = credentialMaskingTestOldError(credentialMaskingTestUser()->id);
        $before = credentialMaskingTestStored($errorId);

        [$code, $output] = credentialMaskingTestConsole(false);

        expect($code)->toBe(ExitCode::OK)
            ->and($output)->toContain('Errors: ')
            ->and($output)->toContain('1 would change (message 1, url 1, lastChain 1, lastContext 1)')
            ->and($output)->toContain('Path tag values: ')
            ->and($output)->toContain('2 path tag values would be merged')
            ->and($output)->toContain('Dry run: nothing was changed.')
            ->and(credentialMaskingTestStored($errorId))->toBe($before);
        credentialMaskingTestClean($output);
    });

    it('masks with --apply and says nothing is left on the next dry run', function() {
        credentialMaskingTestOldError(credentialMaskingTestUser()->id);

        [$code, $output] = credentialMaskingTestConsole(true);
        [, $next] = credentialMaskingTestConsole(false);

        expect($code)->toBe(ExitCode::OK)
            ->and($output)->toContain('1 changed (message 1')
            ->and($output)->toContain('Done.')
            ->and($next)->toContain('Nothing to mask.');
    });

    it('prints and logs only the class of an exception, whose message could quote a credential', function() {
        $original = Hiccup::getInstance()->getCredentialRedaction();
        Hiccup::getInstance()->set('credentialRedaction', new class extends CredentialRedaction {
            public function run(bool $apply): array
            {
                throw new RuntimeException('SQL failed near password=' . CREDENTIAL_MASKING_TEST_BODY);
            }
        });

        try {
            [$code, $output] = credentialMaskingTestConsole(true);
        } finally {
            Hiccup::getInstance()->set('credentialRedaction', $original);
        }

        expect($code)->toBe(ExitCode::UNSPECIFIED_ERROR)
            ->and($output)->toContain('RuntimeException')
            ->and($output)->not->toContain(CREDENTIAL_MASKING_TEST_BODY);
    });
});
