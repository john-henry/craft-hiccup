<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

use craft\db\Connection;
use craft\db\Query;
use craft\elements\User;
use craft\errors\DbConnectException;
use craft\errors\MigrationException;
use craft\helpers\App;
use craft\helpers\Db;
use craft\helpers\Json;
use johnhenry\hiccup\Hiccup;
use johnhenry\hiccup\events\BeforeRecordEvent;
use johnhenry\hiccup\events\RecordEvent;
use johnhenry\hiccup\helpers\ExceptionLogText;
use johnhenry\hiccup\records\ActivityRecord;
use johnhenry\hiccup\records\ErrorDayRecord;
use johnhenry\hiccup\records\ErrorRecord;
use johnhenry\hiccup\records\ErrorTagRecord;
use johnhenry\hiccup\records\ErrorUserRecord;
use johnhenry\hiccup\records\OccurrenceRecord;
use johnhenry\hiccup\services\Recorder;
use johnhenry\hiccupcore\Source;
use johnhenry\hiccupcore\Status;
use johnhenry\hiccupcore\UserContext;
use johnhenry\linkaudit\migrations\m261203_000001_digests;
use yii\base\Event;
use yii\caching\ArrayCache;
use yii\di\ServiceLocator;
use yii\log\Logger;

// Each exception below is constructed on its own line, because the fingerprint
// is the class, file and line: two tests sharing a line would share an error.

beforeEach(function() {
    // The rate limiter's counters live in the cache, which the test transaction
    // does not roll back. The suite's cache is in-process (config/app.php), so
    // clearing it only resets this run's counters.
    $cache = Craft::$app->getCache();
    expect($cache)->toBeInstanceOf(ArrayCache::class);
    $cache->flush();

    Hiccup::getInstance()->getRecorder()->getStore()->db = Craft::$app->getDb();
});

afterEach(function() {
    Hiccup::getInstance()->getRecorder()->getStore()->db = null;
});

/**
 * Returns the error row for an id.
 *
 * @param int $id The error id.
 * @return array<string, mixed> The row.
 */
function recorderTestError(int $id): array
{
    $row = (new Query())->from(ErrorRecord::tableName())->where(['id' => $id])->one();
    expect($row)->toBeArray();

    return $row;
}

/**
 * Deletes an error that was committed outside the test transaction, along with its cascaded rows.
 *
 * @param int|null $id The error id, or null when nothing was written.
 * @return void
 */
function recorderTestDeleteCommitted(?int $id): void
{
    $db = Craft::createObject(App::dbConfig());

    try {
        if ($id !== null) {
            Db::delete(ErrorRecord::tableName(), ['id' => $id], [], $db);
        }
    } finally {
        $db->close();
    }
}

/**
 * Returns the warnings logged under the plugin's category since the logger was last flushed.
 *
 * @return string[] The warning texts.
 */
function recorderTestWarnings(): array
{
    $warnings = [];

    foreach (Craft::getLogger()->messages as $message) {
        if ($message[1] === Logger::LEVEL_WARNING && $message[2] === 'hiccup') {
            $warnings[] = (string)$message[0];
        }
    }

    return $warnings;
}

/**
 * Saves a throwaway user and returns it.
 *
 * @return User The saved user.
 */
function recorderTestCreateUser(): User
{
    $user = new User();
    $user->username = 'recorder-test-' . uniqid();
    $user->email = $user->username . '@example.test';

    expect(Craft::$app->getElements()->saveElement($user))->toBeTrue();

    return $user;
}

/**
 * Turns both alert channels on, so a new or reopened error is marked pending on each.
 *
 * @return void
 */
function recorderTestAlertsOn(): void
{
    $settings = Hiccup::getInstance()->getSettings();
    $settings->alertRecipients = 'ops@example.test';
    $settings->slackWebhookUrl = SLACK_TEST_WEBHOOK;
}

it('groups repeat occurrences into one row', function() {
    recorderTestAlertsOn();
    $recorder = Hiccup::getInstance()->getRecorder();
    $ids = [];

    for ($i = 0; $i < 3; $i++) {
        $ids[] = $recorder->capture(new RuntimeException("Boom $i"), Source::WEB, 'https://example.test/shop?id=' . $i, 500);
    }

    expect(array_unique($ids))->toHaveCount(1)
        ->and($ids[0])->toBeInt();

    $row = recorderTestError($ids[0]);
    expect((int)$row['count'])->toBe(3)
        ->and((int)$row['anonymousCount'])->toBe(3)
        ->and((int)$row['userCount'])->toBe(0)
        ->and($row['status'])->toBe(Status::UNRESOLVED)
        ->and((bool)$row['alertPending'])->toBeTrue()
        ->and((bool)$row['slackPending'])->toBeTrue()
        ->and($row['class'])->toBe(RuntimeException::class)
        ->and((int)$row['statusCode'])->toBe(500);

    $days = (new Query())->from(ErrorDayRecord::tableName())->where(['errorId' => $ids[0]])->all();
    expect($days)->toHaveCount(1)
        ->and((int)$days[0]['count'])->toBe(3)
        ->and($days[0]['day'])->toBe(gmdate('Y-m-d'));

    $tags = [];

    foreach ((new Query())->from(ErrorTagRecord::tableName())->where(['errorId' => $ids[0]])->all() as $tag) {
        $tags[$tag['tagKey'] . '=' . $tag['tagValue']] = $tag['count'];
    }

    $site = Craft::$app->getSites()->getCurrentSite()->handle;
    expect((int)$tags['source=web'])->toBe(3)
        ->and((int)$tags['path=/shop'])->toBe(3)
        ->and((int)$tags["site=$site"])->toBe(3);
});

it('reopens a resolved error when it recurs', function() {
    recorderTestAlertsOn();
    $recorder = Hiccup::getInstance()->getRecorder();
    $id = null;

    for ($i = 0; $i < 2; $i++) {
        if ($id !== null) {
            Db::update(ErrorRecord::tableName(), ['status' => Status::RESOLVED, 'alertPending' => false, 'slackPending' => false], ['id' => $id]);
        }

        $id = $recorder->capture(new RuntimeException('Resolved then back'), Source::WEB);
    }

    $row = recorderTestError($id);
    expect($row['status'])->toBe(Status::UNRESOLVED)
        ->and((bool)$row['alertPending'])->toBeTrue()
        ->and((bool)$row['slackPending'])->toBeTrue()
        ->and((int)$row['count'])->toBe(2);
});

it('keeps a snoozed error snoozed until it runs out', function() {
    recorderTestAlertsOn();
    $recorder = Hiccup::getInstance()->getRecorder();
    $capture = fn() => $recorder->capture(new RuntimeException('Snoozed'), Source::WEB);

    $id = $capture();
    Db::update(ErrorRecord::tableName(), [
        'status' => Status::SNOOZED,
        'snoozedUntil' => Db::prepareDateForDb(new DateTime('+1 day')),
        'alertPending' => false,
        'slackPending' => false,
    ], ['id' => $id]);

    $capture();
    $row = recorderTestError($id);
    expect($row['status'])->toBe(Status::SNOOZED)
        ->and((bool)$row['alertPending'])->toBeFalse()
        ->and((bool)$row['slackPending'])->toBeFalse()
        ->and((int)$row['count'])->toBe(2);

    Db::update(ErrorRecord::tableName(), [
        'snoozedUntil' => Db::prepareDateForDb(new DateTime('-1 minute')),
    ], ['id' => $id]);

    $capture();
    $row = recorderTestError($id);
    expect($row['status'])->toBe(Status::UNRESOLVED)
        ->and((bool)$row['alertPending'])->toBeTrue()
        ->and((bool)$row['slackPending'])->toBeTrue()
        ->and((int)$row['count'])->toBe(3);
});

it('marks a new or reopened error pending only on the alert channels that are on', function(string $recipients, string $slack, bool $email, bool $slackPending) {
    $settings = Hiccup::getInstance()->getSettings();
    $settings->alertRecipients = $recipients;
    $settings->slackWebhookUrl = $slack;
    $recorder = Hiccup::getInstance()->getRecorder();
    $capture = static fn() => $recorder->capture(new RuntimeException('Channels'), Source::WEB);

    $id = $capture();
    $new = recorderTestError($id);
    Db::update(ErrorRecord::tableName(), ['status' => Status::RESOLVED, 'alertPending' => false, 'slackPending' => false], ['id' => $id]);
    $capture();
    $reopened = recorderTestError($id);

    foreach ([$new, $reopened] as $row) {
        expect((bool)$row['alertPending'])->toBe($email)
            ->and((bool)$row['slackPending'])->toBe($slackPending);
    }
})->with([
    'both off' => ['', '', false, false],
    'email only' => ['ops@example.test', '', true, false],
    'Slack only' => ['', SLACK_TEST_WEBHOOK, false, true],
    'Slack named by a variable that is not set here' => ['ops@example.test', '$RECORDER_TEST_UNSET_SLACK', true, false],
    'recipients in a variable that is not set here' => ['$RECORDER_TEST_UNSET_RECIPIENTS', SLACK_TEST_WEBHOOK, false, true],
]);

it('counts a user once per error', function() {
    $recorder = Hiccup::getInstance()->getRecorder();
    $alice = recorderTestCreateUser();
    $bob = recorderTestCreateUser();
    $contexts = [
        new UserContext($alice->id, ['editors'], 'Gold', method: 'POST', referrer: 'https://example.test/?token=abc'),
        new UserContext($alice->id, ['editors']),
        new UserContext($alice->id, ['editors']),
        new UserContext($bob->id),
        null,
    ];
    $id = null;

    foreach ($contexts as $context) {
        $id = $recorder->capture(new RuntimeException('Per user'), Source::WEB, 'https://example.test/account', 500, $context);
    }

    $row = recorderTestError($id);
    expect((int)$row['count'])->toBe(5)
        ->and((int)$row['userCount'])->toBe(2)
        ->and((int)$row['anonymousCount'])->toBe(1);

    $users = (new Query())
        ->from(ErrorUserRecord::tableName())
        ->where(['errorId' => $id])
        ->indexBy('userId')
        ->all();
    expect($users)->toHaveCount(2)
        ->and((int)$users[$alice->id]['count'])->toBe(3)
        ->and((int)$users[$bob->id]['count'])->toBe(1)
        ->and($users[$alice->id]['lastUrl'])->toBe('https://example.test/account')
        ->and(json_decode($users[$alice->id]['groupHandles'], true))->toBe(['editors']);
});

it('stops writing over the per-error limit', function() {
    $recorder = Hiccup::getInstance()->getRecorder();
    $ids = [];

    for ($i = 0; $i < 40; $i++) {
        $ids[] = $recorder->capture(new RuntimeException('Flood'), Source::WEB);
    }

    $id = $ids[0];
    expect(array_slice($ids, 30))->each->toBeNull()
        ->and((int)recorderTestError($id)['count'])->toBe(30);
});

it('survives a rolled-back transaction', function() {
    $recorder = Hiccup::getInstance()->getRecorder();
    $recorder->getStore()->db = null;
    $db = Craft::$app->getDb();
    $id = null;

    $fresh = clone $db;

    try {
        $transaction = $db->beginTransaction();
        $id = $recorder->capture(new RuntimeException('Outlives the rollback'), Source::WEB);
        $transaction->rollBack();

        expect($id)->toBeInt()
            ->and($recorder->getStore()->db)->not->toBe($db);

        $row = (new Query())->from(ErrorRecord::tableName())->where(['id' => $id])->one($fresh);
        expect($row)->toBeArray()
            ->and((int)$row['count'])->toBe(1);
    } finally {
        // The row was committed on its own connection, outside the test transaction.
        if ($id !== null) {
            Db::delete(ErrorRecord::tableName(), ['id' => $id], [], $fresh);
        }

        $fresh->close();
    }
});

it('builds its connection from the app db definition', function() {
    // Swaps only the definition: the app's live connection, and the test
    // transaction on it, stay as they are.
    $definitions = new ReflectionProperty(ServiceLocator::class, '_definitions');
    $original = $definitions->getValue(Craft::$app);
    $opened = 0;
    $definitions->setValue(Craft::$app, ['db' => function() use (&$opened) {
        $config = App::dbConfig();
        $config['on afterOpen'] = function() use (&$opened) {
            $opened++;
        };

        return Craft::createObject($config);
    }] + $original);

    $recorder = Hiccup::getInstance()->getRecorder();
    $recorder->getStore()->db = null;
    $id = null;

    try {
        $id = $recorder->capture(new RuntimeException('Built from config'), Source::WEB);

        expect($id)->toBeInt()
            ->and($opened)->toBe(1);
    } finally {
        $definitions->setValue(Craft::$app, $original);
        recorderTestDeleteCommitted($id);
    }
});

it('retries on a fresh connection when the server has ended the session', function() {
    $recorder = Hiccup::getInstance()->getRecorder();
    $store = $recorder->getStore();
    $store->db = null;
    $capture = fn() => $recorder->capture(new RuntimeException('Session dropped'), Source::WEB);
    $id = null;

    try {
        $id = $capture();
        expect($id)->toBeInt();

        // Ends the store's session from the server side, as wait_timeout or a restart would.
        foreach ([2, 3] as $expectedCount) {
            $dropped = $store->db;
            $sessionId = (int)$dropped->createCommand('SELECT CONNECTION_ID()')->queryScalar();
            Craft::$app->getDb()->createCommand('KILL ' . $sessionId)->execute();

            expect($capture())->toBe($id)
                ->and($store->db)->not->toBeNull()
                ->and($store->db)->not->toBe($dropped);

            $row = (new Query())->from(ErrorRecord::tableName())->where(['id' => $id])->one($store->db);
            expect((int)$row['count'])->toBe($expectedCount);
        }
    } finally {
        recorderTestDeleteCommitted($id);
    }
});

it('does not retry a write that fails for any other reason', function() {
    $recorder = Hiccup::getInstance()->getRecorder();
    $store = $recorder->getStore();
    $store->db = null;
    $attempts = 0;

    // Every connection the store opens fails as it opens, with an error that is not a lost session.
    $handler = function() use (&$attempts) {
        $attempts++;

        throw new yii\db\Exception('Data too long for column');
    };

    $definitions = new ReflectionProperty(ServiceLocator::class, '_definitions');
    $original = $definitions->getValue(Craft::$app);
    $definitions->setValue(Craft::$app, ['db' => function() use ($handler) {
        $config = App::dbConfig();
        $config['on afterOpen'] = $handler;

        return Craft::createObject($config);
    }] + $original);

    try {
        expect($recorder->capture(new RuntimeException('Not a lost session'), Source::WEB))->toBeNull()
            ->and($attempts)->toBe(1);
    } finally {
        $definitions->setValue(Craft::$app, $original);
    }
});

it('does not retry a failure whose text mentions a lost session but whose driver code does not', function() {
    $recorder = Hiccup::getInstance()->getRecorder();
    $store = $recorder->getStore();
    $store->db = null;
    $attempts = 0;

    // A failed write's message carries the SQL and its bound values, so an
    // occurrence whose own message reads "server has gone away" shows up in it.
    $handler = function() use (&$attempts) {
        $attempts++;

        throw new yii\db\Exception(
            "SQLSTATE[22001]: String data, right truncated: 1406 Data too long for column 'message'\nThe SQL being executed was: INSERT ... 'MySQL server has gone away'",
            ['22001', 1406, "Data too long for column 'message'"],
        );
    };

    $definitions = new ReflectionProperty(ServiceLocator::class, '_definitions');
    $original = $definitions->getValue(Craft::$app);
    $definitions->setValue(Craft::$app, ['db' => function() use ($handler) {
        $config = App::dbConfig();
        $config['on afterOpen'] = $handler;

        return Craft::createObject($config);
    }] + $original);

    try {
        expect($recorder->capture(new RuntimeException('MySQL server has gone away'), Source::WEB))->toBeNull()
            ->and($attempts)->toBe(1);
    } finally {
        $definitions->setValue(Craft::$app, $original);
    }
});

it('does not retry a connection that failed to open, even with a lost-session code', function() {
    $recorder = Hiccup::getInstance()->getRecorder();
    $store = $recorder->getStore();
    $store->db = null;
    $attempts = 0;

    $handler = function() use (&$attempts) {
        $attempts++;

        throw new yii\db\Exception('Connection refused', ['HY000', 2006, 'MySQL server has gone away']);
    };

    $definitions = new ReflectionProperty(ServiceLocator::class, '_definitions');
    $original = $definitions->getValue(Craft::$app);
    $definitions->setValue(Craft::$app, ['db' => function() use ($handler) {
        $config = App::dbConfig();
        $config['on afterOpen'] = $handler;

        return Craft::createObject($config);
    }] + $original);

    try {
        expect($recorder->capture(new RuntimeException('Database down'), Source::WEB))->toBeNull()
            ->and($attempts)->toBe(1);
    } finally {
        $definitions->setValue(Craft::$app, $original);
    }
});

it('skips an error from a failed database connection, alone or wrapped, without opening one', function() {
    $recorder = Hiccup::getInstance()->getRecorder();
    $store = $recorder->getStore();
    $store->db = null;

    $alone = $recorder->capture(new DbConnectException('Cannot connect'), Source::WEB);
    $wrapped = $recorder->capture(new RuntimeException('Wrapped', 0, new DbConnectException('Cannot connect')), Source::WEB);

    expect($alone)->toBeNull()
        ->and($wrapped)->toBeNull()
        ->and($store->db)->toBeNull()
        ->and((int)(new Query())->from(ErrorRecord::tableName())->where(['message' => ['Cannot connect', 'Wrapped']])->count())->toBe(0);
});

it('gives its own connection a connect timeout and keeps the attributes the app sets', function() {
    $store = Hiccup::getInstance()->getRecorder()->getStore();
    $definitions = new ReflectionProperty(ServiceLocator::class, '_definitions');
    $original = $definitions->getValue(Craft::$app);
    $definitions->setValue(Craft::$app, ['db' => function() {
        $config = App::dbConfig();
        $config['attributes'] = [PDO::ATTR_TIMEOUT => 30, PDO::ATTR_CASE => PDO::CASE_NATURAL] + ($config['attributes'] ?? []);

        return Craft::createObject($config);
    }] + $original);

    try {
        $db = (new ReflectionMethod($store, '_createConnection'))->invoke($store);

        expect($db->attributes[PDO::ATTR_TIMEOUT])->toBe(2)
            ->and($db->attributes[PDO::ATTR_CASE])->toBe(PDO::CASE_NATURAL);
    } finally {
        $definitions->setValue(Craft::$app, $original);
    }
});

it('logs a failed write by its class, code and SQLSTATE, never its message', function() {
    $recorder = Hiccup::getInstance()->getRecorder();
    $recorder->getStore()->db = null;

    $handler = function() {
        throw new yii\db\Exception(
            "SQLSTATE[22001]: Data too long\nThe SQL being executed was: INSERT INTO hiccup_errors VALUES ('bound-secret-value')",
            ['22001', 1406, 'Data too long'],
        );
    };

    $definitions = new ReflectionProperty(ServiceLocator::class, '_definitions');
    $original = $definitions->getValue(Craft::$app);
    $definitions->setValue(Craft::$app, ['db' => function() use ($handler) {
        $config = App::dbConfig();
        $config['on afterOpen'] = $handler;

        return Craft::createObject($config);
    }] + $original);

    Craft::getLogger()->flush();

    try {
        $recorder->capture(new RuntimeException('bound-secret-value'), Source::WEB);
    } finally {
        $definitions->setValue(Craft::$app, $original);
    }

    $warnings = recorderTestWarnings();

    expect($warnings)->toHaveCount(1)
        ->and($warnings[0])->toContain('(code 1406, SQLSTATE 22001)')
        ->and($warnings[0])->not->toContain('bound-secret-value')
        ->and($warnings[0])->not->toContain('INSERT INTO');
});

it('describes an exception for the log by its class, adding the code and SQLSTATE of a database failure', function() {
    expect(ExceptionLogText::describe(new RuntimeException('has a message')))->toBe(RuntimeException::class)
        ->and(ExceptionLogText::describe(new yii\db\Exception('SQL with values', ['40001', 1213, 'Deadlock'])))->toBe('yii\db\Exception (code 1213, SQLSTATE 40001)')
        ->and(ExceptionLogText::describe(new RuntimeException('wrapper', 0, new yii\db\Exception('SQL with values', ['40001', 1213, 'Deadlock']))))->toBe('RuntimeException (code 1213, SQLSTATE 40001)')
        ->and(ExceptionLogText::describe(new yii\db\Exception('no driver info')))->toBe('yii\db\Exception')
        ->and(ExceptionLogText::describe(new yii\db\Exception('odd state', ['not a state', 5])))->toBe('yii\db\Exception (code 5)');
});

it('treats the PostgreSQL connection failure states as a lost session', function(string $sqlState) {
    $store = Hiccup::getInstance()->getRecorder()->getStore();
    $method = new ReflectionMethod($store, '_isConnectionLost');
    $e = new yii\db\Exception('SQLSTATE[' . $sqlState . ']: server closed the connection', [$sqlState, 7, 'server closed the connection unexpectedly']);

    expect($method->invoke($store, $e))->toBeTrue()
        ->and($method->invoke($store, new yii\db\Exception('terminating connection due to administrator command', ['42P01', 7, 'relation does not exist'])))->toBeFalse();
})->with(['08006', '08003', '57P01', '57P02', '57P03']);

it('treats the PHP warning mysqlnd raises on a closed session as a lost session', function(string $message) {
    $store = Hiccup::getInstance()->getRecorder()->getStore();
    $method = new ReflectionMethod($store, '_isConnectionLost');
    $warning = new yii\base\ErrorException($message, 0, E_WARNING);

    expect($method->invoke($store, $warning))->toBeTrue()
        ->and($method->invoke($store, new yii\db\Exception('Insert failed', [], 0, $warning)))->toBeTrue();
})->with([
    'PDOStatement::execute(): MySQL server has gone away',
    'PDO::prepare(): MySQL server has gone away',
    'PDOStatement::execute(): Lost connection to MySQL server during query',
    'Packets out of order. Expected 1 received 0. Packet size=145',
    'PDOStatement::execute(): Send of 120 bytes failed with errno=32 Broken pipe',
    'PDO::beginTransaction(): Error while sending QUERY packet. PID=812',
    'PDOStatement::execute(): Premature end of data (mysqlnd_wireprotocol.c:1234)',
    "PDOStatement::execute(): Error reading result set's header",
]);

it('does not treat other warnings, or a lost-session message in another exception, as a lost session', function(Throwable $e) {
    $store = Hiccup::getInstance()->getRecorder()->getStore();
    $method = new ReflectionMethod($store, '_isConnectionLost');

    expect($method->invoke($store, $e))->toBeFalse();
})->with([
    'warning not from PDO' => fn() => new yii\base\ErrorException('fwrite(): MySQL server has gone away', 0, E_WARNING),
    'unrelated PDO warning' => fn() => new yii\base\ErrorException('PDOStatement::bindValue(): SQLSTATE[HY093]: Invalid parameter number', 0, E_WARNING),
    'runtime exception' => fn() => new RuntimeException('PDOStatement::execute(): MySQL server has gone away'),
    'db exception without a lost-session code' => fn() => new yii\db\Exception('PDOStatement::execute(): MySQL server has gone away', ['HY000', 1406, 'Data too long']),
]);

it('waits only a few seconds for a row lock on its own connection', function() {
    $recorder = Hiccup::getInstance()->getRecorder();
    $store = $recorder->getStore();
    $store->db = null;
    $id = null;

    try {
        $id = $recorder->capture(new RuntimeException('Short lock wait'), Source::WEB);

        expect($id)->toBeInt()
            ->and((int)$store->db->createCommand('SELECT @@SESSION.innodb_lock_wait_timeout')->queryScalar())->toBe(5)
            ->and((int)Craft::$app->getDb()->createCommand('SELECT @@SESSION.innodb_lock_wait_timeout')->queryScalar())->not->toBe(5);
    } finally {
        recorderTestDeleteCommitted($id);
    }
});

it('treats a rate limit below one from a config file as one', function() {
    $settings = Hiccup::getInstance()->getSettings();
    [$perError, $overall] = [$settings->maxPerErrorPerMinute, $settings->maxPerMinute];
    $settings->maxPerErrorPerMinute = 0;
    $settings->maxPerMinute = -5;

    try {
        $recorder = Hiccup::getInstance()->getRecorder();
        $first = $recorder->capture(new RuntimeException('Limit below one'), Source::WEB);
        $second = $recorder->capture(new LogicException('Over the clamped overall limit'), Source::WEB);

        expect($first)->toBeInt()
            ->and($second)->toBeNull();
    } finally {
        $settings->maxPerErrorPerMinute = $perError;
        $settings->maxPerMinute = $overall;
    }
});

it('leaves a connection it was given open after a failed write', function() {
    $broken = clone Craft::$app->getDb();
    $broken->tablePrefix = 'missing_';

    $store = Hiccup::getInstance()->getRecorder()->getStore();
    $store->db = $broken;

    try {
        expect(Hiccup::getInstance()->getRecorder()->capture(new RuntimeException('Given'), Source::WEB))->toBeNull()
            ->and($store->db)->toBe($broken);
    } finally {
        $broken->close();
    }
});

it('never throws when the table is missing', function() {
    $broken = clone Craft::$app->getDb();
    expect($broken)->toBeInstanceOf(Connection::class);
    $broken->tablePrefix = 'missing_';

    $recorder = Hiccup::getInstance()->getRecorder();
    $recorder->getStore()->db = $broken;
    Craft::getLogger()->flush();

    try {
        $id = $recorder->capture(new RuntimeException('No table'), Source::WEB);
    } finally {
        $broken->close();
    }

    $warnings = recorderTestWarnings();

    expect($id)->toBeNull()
        ->and($warnings)->toHaveCount(1)
        ->and($warnings[0])->toContain('Could not record a RuntimeException from web')
        ->and($warnings[0])->toContain('SQLSTATE 42S02')
        ->and($warnings[0])->not->toContain('missing_hiccup_errors');
});

it('lets a listener add tags and skip errors', function() {
    $recorder = Hiccup::getInstance()->getRecorder();
    $handler = function(BeforeRecordEvent $event) {
        if ($event->exception->getMessage() === 'Skip me') {
            $event->isValid = false;

            return;
        }

        $event->tags['Team'] = ['payments'];
        $event->tags['Plugin'] = ['blitz'];
    };
    $after = [];
    $afterHandler = function(RecordEvent $event) use (&$after) {
        $after[] = $event->result;
    };

    Event::on(Recorder::class, Recorder::EVENT_BEFORE_RECORD, $handler);
    Event::on(Recorder::class, Recorder::EVENT_AFTER_RECORD, $afterHandler);

    try {
        $id = $recorder->capture(new RuntimeException('Tag me'), Source::WEB);
        $skipped = $recorder->capture(new RuntimeException('Skip me'), Source::WEB);
    } finally {
        Event::off(Recorder::class, Recorder::EVENT_BEFORE_RECORD, $handler);
        Event::off(Recorder::class, Recorder::EVENT_AFTER_RECORD, $afterHandler);
    }

    expect($id)->toBeInt()
        ->and($skipped)->toBeNull()
        ->and($after)->toHaveCount(1)
        ->and($after[0]->errorId)->toBe($id)
        ->and($after[0]->isNew)->toBeTrue();

    $team = (new Query())
        ->from(ErrorTagRecord::tableName())
        ->where(['errorId' => $id, 'tagKey' => 'team', 'tagValue' => 'payments'])
        ->one();
    expect($team)->toBeArray()
        ->and(recorderTestError($id)['plugin'])->toBe('blitz');

    $skippedRows = (new Query())
        ->from(ErrorRecord::tableName())
        ->where(['message' => 'Skip me'])
        ->count();
    expect((int)$skippedRows)->toBe(0);
});

it('still records when a before-record listener throws', function() {
    $recorder = Hiccup::getInstance()->getRecorder();
    $before = function() {
        throw new LogicException('Broken before listener');
    };
    $after = function() {
        throw new LogicException('Broken after listener');
    };

    Event::on(Recorder::class, Recorder::EVENT_BEFORE_RECORD, $before);
    Event::on(Recorder::class, Recorder::EVENT_AFTER_RECORD, $after);
    Craft::getLogger()->flush();

    try {
        $id = $recorder->capture(new RuntimeException('Listener blew up'), Source::WEB);
    } finally {
        Event::off(Recorder::class, Recorder::EVENT_BEFORE_RECORD, $before);
        Event::off(Recorder::class, Recorder::EVENT_AFTER_RECORD, $after);
    }

    $warnings = recorderTestWarnings();

    expect($id)->toBeInt()
        ->and((int)recorderTestError($id)['count'])->toBe(1)
        ->and($warnings)->toHaveCount(2)
        ->and($warnings[0])->toContain('before-record listener failed')
        ->and($warnings[0])->toContain('LogicException in')
        ->and($warnings[0])->not->toContain('Broken before listener')
        ->and($warnings[1])->toContain("after-record listener failed for error $id");
});

it('does not capture errors raised while capturing', function() {
    $recorder = Hiccup::getInstance()->getRecorder();
    $nested = 'not called';
    $handler = function() use ($recorder, &$nested) {
        $nested = $recorder->capture(new RuntimeException('Nested'), Source::WEB);
    };

    Event::on(Recorder::class, Recorder::EVENT_BEFORE_RECORD, $handler);

    try {
        $outer = $recorder->capture(new RuntimeException('Outer'), Source::WEB);
    } finally {
        Event::off(Recorder::class, Recorder::EVENT_BEFORE_RECORD, $handler);
    }

    expect($outer)->toBeInt()
        ->and($nested)->toBeNull()
        ->and($recorder->capture(new RuntimeException('After the guard'), Source::WEB))->toBeInt();
});

it('folds tag values past 50 into (other)', function() {
    $settings = Hiccup::getInstance()->getSettings();
    $limit = $settings->maxPerErrorPerMinute;
    $settings->maxPerErrorPerMinute = 1000;
    $recorder = Hiccup::getInstance()->getRecorder();
    $capture = fn(string $customer) => $recorder->capture(new RuntimeException('Many tags'), Source::WEB, tags: ['Customer' => $customer]);
    $id = null;

    try {
        for ($i = 1; $i <= 53; $i++) {
            $id = $capture("c$i");
        }

        // A value already stored keeps its own row even once the key is full.
        expect($capture('c1'))->toBe($id);
    } finally {
        $settings->maxPerErrorPerMinute = $limit;
    }

    $rows = [];
    $query = (new Query())->from(ErrorTagRecord::tableName())->where(['errorId' => $id, 'tagKey' => 'customer']);

    foreach ($query->all() as $tag) {
        $rows[$tag['tagValue']] = $tag['count'];
    }

    expect($rows)->toHaveCount(51)
        ->and((int)$rows['(other)'])->toBe(3)
        ->and((int)$rows['c1'])->toBe(2)
        ->and((int)$rows['c50'])->toBe(1)
        ->and($rows)->not->toHaveKey('c51');
});

it('logs first-seen and reopened activity', function() {
    $recorder = Hiccup::getInstance()->getRecorder();
    $id = null;

    for ($i = 0; $i < 3; $i++) {
        if ($i === 2) {
            Db::update(ErrorRecord::tableName(), ['status' => Status::RESOLVED], ['id' => $id]);
        }

        $id = $recorder->capture(new RuntimeException('Activity'), Source::WEB);
    }

    $actions = (new Query())
        ->select(['action'])
        ->from(ActivityRecord::tableName())
        ->where(['errorId' => $id])
        ->orderBy(['id' => SORT_ASC])
        ->column();

    expect($actions)->toBe(['first-seen', 'reopened']);
});

it('captures log messages', function() {
    $recorder = Hiccup::getInstance()->getRecorder();

    $first = $recorder->captureLog('blitz', 'Could not warm 12 URLs');
    $second = $recorder->captureLog('blitz', 'Could not warm 40 URLs');

    expect($first)->toBeInt()
        ->and($second)->toBe($first);

    $row = recorderTestError($first);
    expect($row['source'])->toBe(Source::LOG)
        ->and($row['class'])->toBe('log:blitz')
        ->and((int)$row['count'])->toBe(2);
});

/**
 * Runs a callback with the current request carrying a user agent, restoring the header after.
 *
 * @param string $userAgent The user agent.
 * @param callable $callback The callback.
 * @return mixed What the callback returned.
 */
function recorderTestWithUserAgent(string $userAgent, callable $callback): mixed
{
    $headers = Craft::$app->getRequest()->getHeaders();
    $original = $headers->get('User-Agent');
    $headers->set('User-Agent', $userAgent);

    try {
        return $callback();
    } finally {
        $original === null ? $headers->remove('User-Agent') : $headers->set('User-Agent', $original);
    }
}

it('stores the environment and browser tags for a web error, with the raw user agent in the stored request only', function() {
    $recorder = Hiccup::getInstance()->getRecorder();
    $marker = 'uamarker' . uniqid();
    $ua = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 14.6; rv:140.0) Gecko/20100101 Firefox/140.0 ' . $marker;

    $id = recorderTestWithUserAgent($ua, fn() => $recorder->capture(
        new RuntimeException('Environment web'),
        Source::WEB,
        'https://example.test/library',
        500,
        new UserContext((int)recorderTestCreateUser()->id),
    ));

    expect($id)->toBeInt();

    $context = json_decode((string)recorderTestError($id)['lastContext'], true);
    expect($context['browser'])->toBe('Firefox 140')
        ->and($context['os'])->toBe('macOS')
        ->and($context['phpVersion'])->toBe(PHP_VERSION)
        ->and($context['plugins'])->toHaveKey('hiccup');

    $tags = (new Query())
        ->select(['tagValue'])
        ->from(ErrorTagRecord::tableName())
        ->where(['errorId' => $id])
        ->indexBy('tagKey')
        ->column();

    expect($tags['browser'] ?? null)->toBe('Firefox 140')
        ->and($tags['os'] ?? null)->toBe('macOS');

    // The raw user agent is kept in the occurrence's stored request and nowhere else.
    foreach ([ErrorRecord::class, ErrorDayRecord::class, ErrorUserRecord::class, ErrorTagRecord::class, ActivityRecord::class] as $record) {
        foreach ((new Query())->from($record::tableName())->all() as $row) {
            expect(json_encode($row))->not->toContain($marker)
                ->not->toContain('rv:140.0');
        }
    }

    $occurrences = (new Query())->from(OccurrenceRecord::tableName())->where(['errorId' => $id])->all();
    expect($occurrences)->toHaveCount(1)
        ->and(json_decode((string)$occurrences[0]['request'], true)['userAgent'])->toBe($ua);

    unset($occurrences[0]['request']);
    expect(json_encode($occurrences[0]))->not->toContain($marker)
        ->not->toContain('rv:140.0');
});

it('stores the request type without browser or OS for queue errors', function() {
    $recorder = Hiccup::getInstance()->getRecorder();

    $id = recorderTestWithUserAgent(
        'Mozilla/5.0 (Windows NT 10.0) Chrome/129.0.0.0 Safari/537.36',
        fn() => $recorder->capture(new RuntimeException('Environment queue'), Source::QUEUE),
    );

    $context = json_decode((string)recorderTestError($id)['lastContext'], true);
    expect($context['requestType'])->toBe('queue')
        ->and($context['browser'])->toBeNull()
        ->and($context['os'])->toBeNull()
        ->and($context['craftVersion'])->toBe(Craft::$app->getVersion());

    $keys = (new Query())
        ->select(['tagKey'])
        ->from(ErrorTagRecord::tableName())
        ->where(['errorId' => $id])
        ->column();

    expect($keys)->not->toContain('browser')
        ->not->toContain('os');
});

it('stores the environment for log messages', function() {
    $id = Hiccup::getInstance()->getRecorder()->captureLog('blitz', 'Environment log');

    expect(json_decode((string)recorderTestError($id)['lastContext'], true)['requestType'])->toBe('log');
});

// recorderTestStack() and recorderTestLinkAudit() are in tests/helpers/recorder.php.

/**
 * Returns the counts of one tag key on an error, by value.
 *
 * @param int $id The error id.
 * @param string $key The tag key.
 * @return array<string, int>
 */
function recorderTestTags(int $id, string $key): array
{
    $counts = [];

    foreach ((new Query())->from(ErrorTagRecord::tableName())->where(['errorId' => $id, 'tagKey' => $key])->all() as $row) {
        $counts[(string)$row['tagValue']] = (int)$row['count'];
    }

    ksort($counts);

    return $counts;
}

it('blames the plugin the latest occurrence points at, none included, and keeps every occurrence in the plugin tag counts', function() {
    $recorder = Hiccup::getInstance()->getRecorder();
    $schema = ['vendor/yiisoft/yii2/db/Schema.php', 677];

    // A site helper in config/app.php fails the same way whether Link Audit or a builder script calls it.
    $fromPlugin = fn() => recorderTestStack(new RuntimeException('Widget row insert failed'), $schema, [
        ['vendor/yiisoft/yii2/db/Command.php', 1325],
        ['config/app.php', 64],
        [recorderTestLinkAudit('services/ReportService.php'), 80],
        ['vendor/craftcms/cms/src/web/Application.php', 300],
        ['web/index.php', 12],
    ]);
    $fromScript = recorderTestStack(new RuntimeException('Widget row insert failed'), $schema, [
        ['vendor/yiisoft/yii2/db/Command.php', 1325],
        ['config/app.php', 64],
        ['storage/runtime/hc-w2-shot.php', 20],
    ]);

    $first = $recorder->capture($fromPlugin(), Source::WEB);
    $afterPlugin = recorderTestError($first)['plugin'];
    $second = $recorder->capture($fromScript, Source::CONSOLE);
    $afterScript = recorderTestError($second)['plugin'];
    $third = $recorder->capture($fromPlugin(), Source::WEB);

    expect($second)->toBe($first)
        ->and($third)->toBe($first)
        ->and($afterPlugin)->toBe('link-audit')
        ->and($afterScript)->toBeNull()
        ->and(recorderTestError($third)['plugin'])->toBe('link-audit')
        ->and(recorderTestTags($first, 'plugin'))->toBe(['link-audit' => 2])
        ->and(recorderTestTags($first, 'plugin-basis'))->toBe(['frame' => 2])
        ->and(recorderTestTags($first, 'source'))->toBe(['console' => 1, 'web' => 2]);
});

it('records how the blamed plugin or module was found as a plugin-basis tag', function() {
    $recorder = Hiccup::getInstance()->getRecorder();

    $thrown = $recorder->capture(recorderTestStack(new RuntimeException('Bad host'), [recorderTestLinkAudit('services/HttpChecker.php'), 50], [
        ['vendor/craftcms/cms/src/queue/Queue.php', 120],
    ]), Source::QUEUE);
    $frame = $recorder->capture(recorderTestStack(new RuntimeException('cURL error 28'), ['vendor/guzzlehttp/guzzle/src/Handler/CurlFactory.php', 275], [
        ['vendor/guzzlehttp/guzzle/src/Handler/CurlHandler.php', 47],
        [recorderTestLinkAudit('services/HttpChecker.php'), 121],
    ]), Source::QUEUE);
    $reported = $recorder->capture(new RuntimeException('Warm failed'), Source::WEB, tags: ['plugin' => 'blitz']);
    $log = $recorder->captureLog('link-audit', 'Scan stopped after 3 failures');
    $template = $recorder->capture(recorderTestStack(new Twig\Error\SyntaxError('Unknown "shout" filter.', 3, new Twig\Source('', 'link-audit/index')), ['vendor/twig/twig/src/ExpressionParser.php', 800], [
        ['vendor/craftcms/cms/src/web/View.php', 476],
    ]), Source::WEB);
    $module = $recorder->capture(recorderTestStack(new RuntimeException('Review sync failed'), ['modules/services/Reviews.php', 30], [
        ['vendor/craftcms/cms/src/services/Elements.php', 1134],
    ]), Source::WEB);

    expect(recorderTestTags($thrown, 'plugin-basis'))->toBe(['thrown' => 1])
        ->and(recorderTestTags($frame, 'plugin-basis'))->toBe(['frame' => 1])
        ->and(recorderTestTags($reported, 'plugin-basis'))->toBe(['reported' => 1])
        ->and(recorderTestTags($log, 'plugin-basis'))->toBe(['log' => 1])
        ->and(recorderTestTags($template, 'plugin'))->toBe(['link-audit' => 1])
        ->and(recorderTestTags($template, 'plugin-basis'))->toBe(['template' => 1])
        ->and(recorderTestTags($module, 'plugin'))->toBe(['module:spoke' => 1])
        ->and(recorderTestTags($module, 'plugin-basis'))->toBe(['thrown' => 1]);
});

it('blames a core wrapper on the plugin whose migration threw the exception it wraps', function() {
    $migration = new m261203_000001_digests();
    $previous = recorderTestStack(new RuntimeException('Table "linkaudit_digests" already exists'), [recorderTestLinkAudit('migrations/m261203_000001_digests.php'), 40], [
        ['vendor/craftcms/cms/src/db/Migration.php', 52],
    ]);
    $wrapper = recorderTestStack(new MigrationException($migration, null, null, 0, $previous), ['vendor/craftcms/cms/src/db/MigrationManager.php', 266], [
        ['vendor/craftcms/cms/src/db/MigrationManager.php', 196],
        ['vendor/craftcms/cms/src/services/Updates.php', 230],
        ['vendor/craftcms/cms/src/console/controllers/MigrateController.php', 200],
        ['craft', 13],
    ]);

    $id = Hiccup::getInstance()->getRecorder()->capture($wrapper, Source::CONSOLE);
    $row = recorderTestError($id);

    expect($row['plugin'])->toBe('link-audit')
        ->and($row['file'])->toBe('vendor/craftcms/cms/src/db/MigrationManager.php')
        ->and(recorderTestTags($id, 'plugin-basis'))->toBe(['previous' => 1]);
});

it('tags a Guzzle error a plugin reports as reported by it, though no frame is the plugin’s', function() {
    $request = new GuzzleHttp\Psr7\Request('GET', 'https://api.example.test/v1/check');
    $e = recorderTestStack(new GuzzleHttp\Exception\ConnectException('cURL error 28: Operation timed out', $request), ['vendor/guzzlehttp/guzzle/src/Handler/CurlFactory.php', 275], [
        ['vendor/guzzlehttp/guzzle/src/Handler/CurlFactory.php', 218],
        ['vendor/guzzlehttp/guzzle/src/Handler/CurlHandler.php', 47],
        ['vendor/guzzlehttp/guzzle/src/Client.php', 189],
    ]);

    $id = Hiccup::getInstance()->report($e, plugin: 'link-audit');

    expect($id)->toBeInt()
        ->and(recorderTestError($id)['plugin'])->toBe('link-audit')
        ->and(recorderTestTags($id, 'plugin-basis'))->toBe(['reported' => 1]);
});
