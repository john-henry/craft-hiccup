<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

use Carbon\CarbonImmutable;
use craft\db\Query;
use craft\db\Table;
use craft\elements\User;
use craft\enums\CmsEdition;
use craft\helpers\Db;
use craft\helpers\Json;
use craft\helpers\StringHelper;
use craft\services\UserPermissions;
use craft\web\Request;
use craft\web\Response;
use johnhenry\hiccup\console\controllers\UsersController;
use johnhenry\hiccup\controllers\ErrorsController;
use johnhenry\hiccup\Hiccup;
use johnhenry\hiccup\log\HiccupLogTarget;
use johnhenry\hiccup\records\ActivityRecord;
use johnhenry\hiccup\records\ErrorRecord;
use johnhenry\hiccup\records\ErrorTagRecord;
use johnhenry\hiccup\records\ErrorUserRecord;
use johnhenry\hiccup\records\OccurrenceRecord;
use johnhenry\hiccup\services\ErasureLog;
use johnhenry\hiccup\services\Retention;
use johnhenry\hiccup\utilities\ErasePersonalData;
use johnhenry\hiccupcore\Status;
use markhuot\craftpest\http\RequestBuilder;
use yii\base\Event;
use yii\console\ExitCode;
use yii\log\Logger;
use yii\web\ForbiddenHttpException;

// The erasure log: one shared record per erasure operation, with no trace of
// the person erased. The subject seeded in these tests has a distinctive
// name, address and id so a leak into any column is found. Helper names carry
// an `erasureLogTest` prefix: Pest loads every test file into one process.

const ERASURE_LOG_TEST_NAME = 'Saoirse Ní Fhlannagáin';
const ERASURE_LOG_TEST_EMAIL = 'saoirse.e4-subject@example.com';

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

    $this->plugin = Hiccup::getInstance();
    $this->originalRetention = $this->plugin->get('retention');
    $this->originalLog = $this->plugin->get('erasureLog');
    $this->settings = $this->plugin->getSettings();
    $this->savedSettings = [$this->settings->retentionDays, $this->settings->erasureLogDays, $this->settings->captureAllPluginLogs, $this->settings->captureLogCategories];
    Db::delete(Retention::PENDING_TABLE);
});

afterEach(function() {
    $this->plugin->set('retention', $this->originalRetention);
    $this->plugin->set('erasureLog', $this->originalLog);
    [$this->settings->retentionDays, $this->settings->erasureLogDays, $this->settings->captureAllPluginLogs, $this->settings->captureLogCategories] = $this->savedSettings;
    Craft::$app->set('userPermissions', $this->originalPermissions);
    Craft::$app->edition = $this->originalEdition;
    CarbonImmutable::setTestNow();
});

/**
 * Saves a user and returns it.
 *
 * @param string|null $email The address; a random one when null.
 * @param string|null $name The full name.
 * @param bool $admin Whether the user is an admin.
 * @return User
 */
function erasureLogTestUser(?string $email = null, ?string $name = null, bool $admin = false): User
{
    $user = new User();
    $user->username = 'erasure-log-' . StringHelper::randomString(10);
    $user->email = $email ?? $user->username . '@example.com';
    $user->fullName = $name;
    $user->admin = $admin;
    expect(Craft::$app->getElements()->saveElement($user))->toBeTrue();

    return $user;
}

/**
 * Signs a user in.
 *
 * `actingAs()` takes a user with a full name for a username, by its string
 * form, so the identity is set directly.
 *
 * @param User $user The user.
 * @return void
 */
function erasureLogTestSignIn(User $user): void
{
    Craft::$app->getUser()->setIdentity($user);
}

/**
 * Saves the subject: the person whose data the tests erase.
 *
 * @return User
 */
function erasureLogTestSubject(): User
{
    return erasureLogTestUser(ERASURE_LOG_TEST_EMAIL, ERASURE_LOG_TEST_NAME);
}

/**
 * Inserts an error row and returns its id.
 *
 * @param array<string, mixed> $attributes Column overrides.
 * @return int
 */
function erasureLogTestError(array $attributes = []): int
{
    $now = CarbonImmutable::now('UTC');

    Db::insert(ErrorRecord::tableName(), array_merge([
        'fingerprint' => sha1(StringHelper::randomString(20)),
        'class' => 'App\\Checkout\\PaymentException',
        'message' => 'The payment could not be taken',
        'file' => 'modules/Checkout.php',
        'line' => 42,
        'source' => 'web',
        'url' => 'https://site.test/checkout',
        'statusCode' => 500,
        'environment' => 'production',
        'status' => Status::UNRESOLVED,
        'count' => 9,
        'userCount' => 1,
        'firstSeen' => Db::prepareDateForDb($now->subDays(3)),
        'lastSeen' => Db::prepareDateForDb($now),
        'dateCreated' => Db::prepareDateForDb($now),
        'dateUpdated' => Db::prepareDateForDb($now),
        'uid' => StringHelper::UUID(),
    ], $attributes));

    return (int)Craft::$app->getDb()->getLastInsertID(ErrorRecord::tableName());
}

/**
 * Gives a user a row and an occurrence on an error, each holding their name and address.
 *
 * @param int $errorId The error id.
 * @param int $userId The user id.
 * @return void
 */
function erasureLogTestData(int $errorId, int $userId): void
{
    $now = Db::prepareDateForDb(CarbonImmutable::now('UTC'));

    Db::insert(ErrorUserRecord::tableName(), [
        'errorId' => $errorId,
        'userId' => $userId,
        'count' => 2,
        'firstSeen' => $now,
        'lastSeen' => $now,
        'lastUrl' => 'https://site.test/account?email=' . rawurlencode(ERASURE_LOG_TEST_EMAIL),
        'lastMethod' => 'POST',
    ]);
    Db::insert(OccurrenceRecord::tableName(), [
        'errorId' => $errorId,
        'occurredAt' => $now,
        'source' => 'web',
        'message' => 'Could not deliver to ' . ERASURE_LOG_TEST_EMAIL . ' for ' . ERASURE_LOG_TEST_NAME,
        'url' => 'https://site.test/checkout',
        'userId' => $userId,
        'frames' => '[]',
        'tags' => '{}',
    ]);
}

/**
 * Moves a user to the trash without running Craft's delete, as when it happened while Hiccup was disabled.
 *
 * @param int $userId The user id.
 * @return void
 */
function erasureLogTestTrash(int $userId): void
{
    Db::update(Table::ELEMENTS, ['dateDeleted' => Db::prepareDateForDb(CarbonImmutable::now('UTC'))], ['id' => $userId]);
}

/**
 * Returns every erasure log row.
 *
 * @return array<int, array<string, mixed>>
 */
function erasureLogTestEntries(): array
{
    return (new Query())->from(ErasureLog::TABLE)->orderBy(['id' => SORT_ASC])->all();
}

/**
 * Returns the counts of an entry as whole numbers.
 *
 * @param array<string, mixed> $entry The row.
 * @return array<string, int>
 */
function erasureLogTestCounts(array $entry): array
{
    return array_map('intval', array_intersect_key($entry, array_flip(ErasureLog::COUNTS)));
}

/**
 * Expects no column of any erasure log row to hold the subject's name, address or id.
 *
 * Every text column is searched, case-insensitively and decoded, for the
 * name and address, and every column but the row's own id is compared with
 * the subject's id.
 *
 * @param int $subjectId The subject's user id.
 * @return void
 */
function erasureLogTestExpectNoSubject(int $subjectId): void
{
    $rows = erasureLogTestEntries();
    expect($rows)->not->toBe([]);

    foreach ($rows as $row) {
        foreach ($row as $column => $value) {
            $text = mb_strtolower(rawurldecode((string)$value));

            expect($text)->not->toContain(mb_strtolower(ERASURE_LOG_TEST_EMAIL), $column)
                ->and($text)->not->toContain('saoirse', $column)
                ->and($text)->not->toContain(mb_strtolower(ERASURE_LOG_TEST_NAME), $column);

            if ($column !== 'id') {
                expect((string)$value)->not->toBe((string)$subjectId, $column);
            }
        }
    }
}

/**
 * Runs a console action of the users controller and returns its exit code and output.
 *
 * @param string $action `erase` or `erase-email`.
 * @param array<string, mixed> $options The options to set.
 * @return array{0: int, 1: string}
 */
function erasureLogTestConsole(string $action, array $options): array
{
    $controller = new class('users', Craft::$app) extends UsersController {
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

    foreach ($options as $name => $value) {
        $controller->$name = $value;
    }

    $code = $action === 'erase' ? $controller->actionErase() : $controller->actionEraseEmail();

    return [$code, $controller->captured];
}

/**
 * Requests a page of the Hiccup Personal Data utility and returns its HTML.
 *
 * The harness takes the path as given rather than reading a `/p2` segment
 * off it as Craft does, so a later page is set on the request the way Craft
 * sets it, and each request starts from a fresh response, as
 * `userScreenTestGet()` explains.
 *
 * @param int $page The page of the erasure log.
 * @return string
 */
function erasureLogTestUtility(int $page = 1): string
{
    Craft::$app->set('response', Craft::createObject(Response::class));
    $builder = test()->http('get', 'admin/utilities/' . ErasePersonalData::id());

    if ($page > 1) {
        $request = Closure::bind(fn() => $this->request, $builder, RequestBuilder::class)();
        Closure::bind(fn() => $this->_pageNum = $page, $request, Request::class)();
    }

    return (string)$builder->send()->assertOk()->content;
}

/**
 * Swaps in a mutex where some locks are held by another process, and returns the mutex it replaced.
 *
 * @param string[] $held The names held elsewhere.
 * @return yii\mutex\Mutex
 */
function erasureLogTestHeldMutex(array $held): yii\mutex\Mutex
{
    $original = Craft::$app->getMutex();

    Craft::$app->set('mutex', new class($held) extends yii\mutex\Mutex {
        /**
         * @param string[] $held The names held elsewhere.
         */
        public function __construct(private array $held)
        {
            parent::__construct(['autoRelease' => false]);
        }

        /**
         * @inheritdoc
         */
        protected function acquireLock($name, $timeout = 0): bool
        {
            return !in_array($name, $this->held, true);
        }

        /**
         * @inheritdoc
         */
        protected function releaseLock($name): bool
        {
            return true;
        }
    });

    return $original;
}

/**
 * Returns a Retention whose erase of one user id fails with a message holding the subject's name and address.
 *
 * @param int|null $failing The user id whose erase fails; null fails every one.
 * @return Retention
 */
function erasureLogTestFailingRetention(?int $failing = null): Retention
{
    return new class($failing) extends Retention {
        public function __construct(private ?int $failing)
        {
            parent::__construct();
        }

        public function eraseUser(int $userId): array
        {
            if ($this->failing === null || $userId === $this->failing) {
                throw new RuntimeException(sprintf('Duplicate entry %s for %s (user %d)', ERASURE_LOG_TEST_EMAIL, ERASURE_LOG_TEST_NAME, $userId));
            }

            return parent::eraseUser($userId);
        }
    };
}

/**
 * Returns the rows of a table's structure that two installs must share: columns, indexes and foreign keys, without generated names.
 *
 * @param craft\db\Connection $db The connection.
 * @param string $table The table.
 * @return array<string, mixed>
 */
function erasureLogTestStructure(craft\db\Connection $db, string $table): array
{
    $schema = $db->getSchema();
    $columns = [];

    foreach ($schema->getTableSchema($table, true)->columns as $name => $column) {
        $columns[$name] = [$column->dbType, $column->allowNull, $column->defaultValue, $column->isPrimaryKey];
    }

    $indexes = array_map(static fn($index) => [$index->columnNames, $index->isUnique], $schema->getTableIndexes($table, true));
    $foreignKeys = array_map(static fn($key) => [$key->columnNames, $schema->getRawTableName($key->foreignTableName), $key->foreignColumnNames, strtoupper((string)$key->onDelete)], $schema->getTableForeignKeys($table, true));
    sort($indexes);
    sort($foreignKeys);

    return ['columns' => $columns, 'indexes' => $indexes, 'foreignKeys' => $foreignKeys];
}

describe('Each erasure path', function() {
    beforeEach(function() {
        $this->admin = erasureLogTestUser(null, 'Aoife Admin', true);
        $this->subject = erasureLogTestSubject();
        $this->error = erasureLogTestError();
        erasureLogTestData($this->error, (int)$this->subject->id);
    });

    it('records a manual erase of a user who still exists from the utility as the admin\'s, once', function() {
        erasureLogTestSignIn($this->admin);

        $this->postJson('actions/hiccup/erase/erase-user', ['email' => ERASURE_LOG_TEST_EMAIL, 'userId' => $this->subject->id, 'confirmed' => true])->assertOk();

        $entries = erasureLogTestEntries();

        expect($entries)->toHaveCount(1)
            ->and($entries[0]['operation'])->toBe(ErasureLog::OPERATION_USER)
            ->and($entries[0]['initiatedBy'])->toBe(ErasureLog::INITIATED_ADMIN)
            ->and((int)$entries[0]['userId'])->toBe((int)$this->admin->id)
            ->and($entries[0]['outcome'])->toBe(ErasureLog::OUTCOME_COMPLETED)
            ->and($entries[0]['reason'])->toBeNull()
            ->and($entries[0]['rollupKey'])->toBeNull()
            ->and(erasureLogTestCounts($entries[0]))->toBe(['users' => 1, 'errors' => 1, 'occurrences' => 1, 'links' => 1, 'fields' => 0, 'tags' => 0, 'failed' => 0, 'notReached' => 0]);

        erasureLogTestExpectNoSubject((int)$this->subject->id);
    });

    it('records a clean-up of residual data from the utility as one entry for all the users', function() {
        erasureLogTestSignIn($this->admin);
        $others = [erasureLogTestUser(), erasureLogTestUser()];

        foreach ($others as $other) {
            erasureLogTestData($this->error, (int)$other->id);
            erasureLogTestTrash((int)$other->id);
        }

        erasureLogTestTrash((int)$this->subject->id);

        $this->postJson('actions/hiccup/erase/clean-up')->assertOk()->assertJson(['users' => 3]);

        $entries = erasureLogTestEntries();

        expect($entries)->toHaveCount(1)
            ->and($entries[0]['operation'])->toBe(ErasureLog::OPERATION_RESIDUAL)
            ->and($entries[0]['initiatedBy'])->toBe(ErasureLog::INITIATED_ADMIN)
            ->and($entries[0]['outcome'])->toBe(ErasureLog::OUTCOME_COMPLETED)
            ->and(erasureLogTestCounts($entries[0]))->toBe(['users' => 3, 'errors' => 3, 'occurrences' => 3, 'links' => 3, 'fields' => 0, 'tags' => 0, 'failed' => 0, 'notReached' => 0]);

        erasureLogTestExpectNoSubject((int)$this->subject->id);
    });

    it('records an erase by email address from the utility, with the fields redacted and tags deleted', function() {
        erasureLogTestSignIn($this->admin);
        $other = erasureLogTestError(['message' => 'Bounce from ' . ERASURE_LOG_TEST_EMAIL]);
        Db::insert(ErrorTagRecord::tableName(), ['errorId' => $other, 'tagKey' => 'customer', 'tagValue' => ERASURE_LOG_TEST_EMAIL, 'count' => 1]);
        Db::insert(OccurrenceRecord::tableName(), ['errorId' => $other, 'occurredAt' => Db::prepareDateForDb(CarbonImmutable::now('UTC')), 'source' => 'web', 'message' => 'Typed ' . ERASURE_LOG_TEST_EMAIL, 'frames' => '[]']);

        $this->postJson('actions/hiccup/erase/erase', ['email' => ERASURE_LOG_TEST_EMAIL])->assertOk();

        $entries = erasureLogTestEntries();

        expect($entries)->toHaveCount(1)
            ->and($entries[0]['operation'])->toBe(ErasureLog::OPERATION_EMAIL)
            ->and($entries[0]['initiatedBy'])->toBe(ErasureLog::INITIATED_ADMIN)
            ->and((int)$entries[0]['userId'])->toBe((int)$this->admin->id)
            ->and(erasureLogTestCounts($entries[0]))->toBe(['users' => 0, 'errors' => 1, 'occurrences' => 1, 'links' => 0, 'fields' => 1, 'tags' => 1, 'failed' => 0, 'notReached' => 0]);

        erasureLogTestExpectNoSubject((int)$this->subject->id);
    });

    it('records the console erase of a user who still exists, with --force, as the console\'s, with no admin', function() {
        [$code] = erasureLogTestConsole('erase', ['user' => (string)$this->subject->id, 'force' => true]);

        $entries = erasureLogTestEntries();

        expect($code)->toBe(ExitCode::OK)
            ->and($entries)->toHaveCount(1)
            ->and($entries[0]['operation'])->toBe(ErasureLog::OPERATION_USER)
            ->and($entries[0]['initiatedBy'])->toBe(ErasureLog::INITIATED_CONSOLE)
            ->and($entries[0]['userId'])->toBeNull()
            ->and(erasureLogTestCounts($entries[0]))->toBe(['users' => 1, 'errors' => 1, 'occurrences' => 1, 'links' => 1, 'fields' => 0, 'tags' => 0, 'failed' => 0, 'notReached' => 0]);

        erasureLogTestExpectNoSubject((int)$this->subject->id);
    });

    it('records the console erase of a user who is gone, and nothing for a second run that finds nothing', function() {
        erasureLogTestTrash((int)$this->subject->id);

        erasureLogTestConsole('erase', ['user' => (string)$this->subject->id]);
        erasureLogTestConsole('erase', ['user' => (string)$this->subject->id]);

        $entries = erasureLogTestEntries();

        expect($entries)->toHaveCount(1)
            ->and($entries[0]['initiatedBy'])->toBe(ErasureLog::INITIATED_CONSOLE)
            ->and($entries[0]['outcome'])->toBe(ErasureLog::OUTCOME_COMPLETED);
    });

    it('records the console erase-email as the console\'s, and nothing for a dry run', function() {
        Db::insert(OccurrenceRecord::tableName(), ['errorId' => $this->error, 'occurredAt' => Db::prepareDateForDb(CarbonImmutable::now('UTC')), 'source' => 'web', 'message' => 'Typed ' . ERASURE_LOG_TEST_EMAIL, 'frames' => '[]']);

        erasureLogTestConsole('erase-email', ['email' => ERASURE_LOG_TEST_EMAIL, 'dryRun' => true]);
        expect(erasureLogTestEntries())->toBe([]);

        [$code] = erasureLogTestConsole('erase-email', ['email' => ERASURE_LOG_TEST_EMAIL]);
        $entries = erasureLogTestEntries();

        expect($code)->toBe(ExitCode::OK)
            ->and($entries)->toHaveCount(1)
            ->and($entries[0]['operation'])->toBe(ErasureLog::OPERATION_EMAIL)
            ->and($entries[0]['initiatedBy'])->toBe(ErasureLog::INITIATED_CONSOLE)
            ->and($entries[0]['userId'])->toBeNull()
            ->and((int)$entries[0]['occurrences'])->toBe(1);

        erasureLogTestExpectNoSubject((int)$this->subject->id);
    });

    it('records the erase on user deletion as the system\'s, added up into one entry for the day with no time', function(bool $hard) {
        erasureLogTestSignIn($this->admin);
        $others = [erasureLogTestUser(), erasureLogTestUser()];

        foreach ($others as $other) {
            erasureLogTestData($this->error, (int)$other->id);
        }

        foreach ([$this->subject, ...$others] as $user) {
            expect(Craft::$app->getElements()->deleteElement($user, $hard))->toBeTrue();
        }

        $entries = erasureLogTestEntries();
        $today = CarbonImmutable::now('UTC')->startOfDay();

        expect($entries)->toHaveCount(1)
            ->and($entries[0]['operation'])->toBe(ErasureLog::OPERATION_DELETED_USER)
            ->and($entries[0]['initiatedBy'])->toBe(ErasureLog::INITIATED_SYSTEM)
            ->and($entries[0]['userId'])->toBeNull()
            ->and($entries[0]['outcome'])->toBe(ErasureLog::OUTCOME_COMPLETED)
            ->and($entries[0]['rollupKey'])->toBe($today->format('Y-m-d') . '|deleted-user|completed|')
            ->and($entries[0]['dateCreated'])->toBe(Db::prepareDateForDb($today))
            ->and(erasureLogTestCounts($entries[0]))->toBe(['users' => 3, 'errors' => 3, 'occurrences' => 3, 'links' => $hard ? 0 : 3, 'fields' => 0, 'tags' => 0, 'failed' => 0, 'notReached' => 0]);

        erasureLogTestExpectNoSubject((int)$this->subject->id);
    })->with([
        'to the trash' => [false],
        'for good' => [true],
    ]);

    it('records nothing for deleting a user Hiccup holds nothing for', function() {
        expect(Craft::$app->getElements()->deleteElement(erasureLogTestUser()))->toBeTrue()
            ->and(erasureLogTestEntries())->toBe([]);
    });

    it('records garbage collection\'s erase of trashed users as the system\'s, one entry for the day', function() {
        erasureLogTestTrash((int)$this->subject->id);

        $this->plugin->getRetention()->purge();
        $this->plugin->getRetention()->purge();

        $entries = erasureLogTestEntries();

        expect($entries)->toHaveCount(1)
            ->and($entries[0]['operation'])->toBe(ErasureLog::OPERATION_RESIDUAL)
            ->and($entries[0]['initiatedBy'])->toBe(ErasureLog::INITIATED_SYSTEM)
            ->and((int)$entries[0]['users'])->toBe(1);

        erasureLogTestExpectNoSubject((int)$this->subject->id);
    });

    it('records an admin erasing their own data as self-initiated, with no id', function(string $how) {
        $admin = erasureLogTestUser('aoife.self@example.com', 'Aoife Self', true);
        erasureLogTestData($this->error, (int)$admin->id);
        erasureLogTestSignIn($admin);

        match ($how) {
            'live user' => $this->postJson('actions/hiccup/erase/erase-user', ['email' => 'aoife.self@example.com', 'userId' => $admin->id, 'confirmed' => true])->assertOk(),
            'email' => (function() {
                Db::insert(OccurrenceRecord::tableName(), ['errorId' => $this->error, 'occurredAt' => Db::prepareDateForDb(CarbonImmutable::now('UTC')), 'source' => 'web', 'message' => 'Typed aoife.self@example.com', 'frames' => '[]']);
                $this->postJson('actions/hiccup/erase/erase', ['email' => 'Aoife.Self@example.com'])->assertOk();
            })(),
        };

        $entries = erasureLogTestEntries();

        expect($entries)->toHaveCount(1)
            ->and($entries[0]['initiatedBy'])->toBe(ErasureLog::INITIATED_SELF)
            ->and($entries[0]['userId'])->toBeNull()
            ->and(Json::encode($entries))->not->toContain('aoife');
    })->with(['live user', 'email']);
});

describe('Partial and failed operations', function() {
    beforeEach(function() {
        $this->admin = erasureLogTestUser(null, 'Aoife Admin', true);
        erasureLogTestSignIn($this->admin);
        $this->subject = erasureLogTestSubject();
        $this->error = erasureLogTestError(['userCount' => 3]);
        $this->others = [erasureLogTestUser(), erasureLogTestUser()];

        foreach ([$this->subject, ...$this->others] as $user) {
            erasureLogTestData($this->error, (int)$user->id);
            erasureLogTestTrash((int)$user->id);
        }
    });

    it('records a clean-up where some users fail as Partial, with how many', function() {
        $this->plugin->set('retention', erasureLogTestFailingRetention((int)$this->subject->id));

        $this->postJson('actions/hiccup/erase/clean-up')->assertStatus(400);

        $entries = erasureLogTestEntries();

        expect($entries)->toHaveCount(1)
            ->and($entries[0]['outcome'])->toBe(ErasureLog::OUTCOME_PARTIAL)
            ->and($entries[0]['reason'])->toBe(ErasureLog::REASON_SOME_FAILED)
            ->and((int)$entries[0]['users'])->toBe(2)
            ->and((int)$entries[0]['failed'])->toBe(1);

        erasureLogTestExpectNoSubject((int)$this->subject->id);
    });

    it('records a clean-up where every user fails as Failed', function() {
        $this->plugin->set('retention', erasureLogTestFailingRetention());

        $this->postJson('actions/hiccup/erase/clean-up')->assertStatus(400);

        $entries = erasureLogTestEntries();

        expect($entries)->toHaveCount(1)
            ->and($entries[0]['outcome'])->toBe(ErasureLog::OUTCOME_FAILED)
            ->and($entries[0]['reason'])->toBe(ErasureLog::REASON_ERROR)
            ->and(erasureLogTestCounts($entries[0]))->toBe(['users' => 0, 'errors' => 0, 'occurrences' => 0, 'links' => 0, 'fields' => 0, 'tags' => 0, 'failed' => 3, 'notReached' => 0]);

        erasureLogTestExpectNoSubject((int)$this->subject->id);
    });

    it('records a clean-up that runs out of time as Partial, with how many were not reached', function() {
        expect($this->plugin->getRetention()->cleanUpLeftoverUsers(0))->toMatchArray(['users' => 1, 'left' => 2]);

        $entries = erasureLogTestEntries();

        expect($entries)->toHaveCount(1)
            ->and($entries[0]['outcome'])->toBe(ErasureLog::OUTCOME_PARTIAL)
            ->and($entries[0]['reason'])->toBe(ErasureLog::REASON_TIME_LIMIT)
            ->and((int)$entries[0]['notReached'])->toBe(2);
    });

    it('records a clean-up refused because another is running as Failed, locked', function() {
        $mutex = erasureLogTestHeldMutex([Retention::CLEAN_UP_LOCK]);

        try {
            $this->postJson('actions/hiccup/erase/clean-up')->assertStatus(400);
        } finally {
            Craft::$app->set('mutex', $mutex);
        }

        expect(array_map(fn(array $row) => [$row['outcome'], $row['reason'], (int)$row['users']], erasureLogTestEntries()))->toBe([[ErasureLog::OUTCOME_FAILED, ErasureLog::REASON_LOCKED, 0]]);
    });

    it('records a failed erase by email as Failed, after the rollback, and the data stays', function() {
        $this->plugin->set('retention', erasureLogTestFailingRetention());

        $this->postJson('actions/hiccup/erase/erase', ['email' => ERASURE_LOG_TEST_EMAIL])->assertStatus(400);

        expect(array_map(fn(array $row) => [$row['operation'], $row['outcome'], $row['reason']], erasureLogTestEntries()))->toBe([[ErasureLog::OPERATION_EMAIL, ErasureLog::OUTCOME_FAILED, ErasureLog::REASON_ERROR]])
            ->and((new Query())->from(OccurrenceRecord::tableName())->where(['userId' => $this->subject->id])->exists())->toBeTrue();

        erasureLogTestExpectNoSubject((int)$this->subject->id);
    });

    it('records a failed erase on user deletion as the day\'s Failed entry, apart from the completed ones', function() {
        $live = erasureLogTestUser();
        $failing = erasureLogTestUser();
        erasureLogTestData($this->error, (int)$live->id);
        erasureLogTestData($this->error, (int)$failing->id);
        $this->plugin->set('retention', erasureLogTestFailingRetention((int)$failing->id));

        expect(Craft::$app->getElements()->deleteElement($live))->toBeTrue()
            ->and(Craft::$app->getElements()->deleteElement($failing))->toBeTrue();

        $entries = array_map(fn(array $row) => [$row['outcome'], $row['reason'], (int)$row['users'], (int)$row['failed']], erasureLogTestEntries());

        expect($entries)->toEqualCanonicalizing([
            [ErasureLog::OUTCOME_COMPLETED, null, 1, 0],
            [ErasureLog::OUTCOME_FAILED, ErasureLog::REASON_ERROR, 0, 1],
        ]);
    });
});

describe('The recorded outcome matches what happened', function() {
    beforeEach(function() {
        $this->admin = erasureLogTestUser(null, 'Aoife Admin', true);
        erasureLogTestSignIn($this->admin);
        $this->subject = erasureLogTestSubject();
        $this->error = erasureLogTestError();
        erasureLogTestData($this->error, (int)$this->subject->id);
    });

    it('still erases when the log write fails, and puts the entry in Craft\'s log with the counts and nothing about the person', function() {
        $this->plugin->set('erasureLog', new class() extends ErasureLog {
            protected function writeEntry(array $entry): void
            {
                throw new yii\db\Exception('Could not write ' . ERASURE_LOG_TEST_EMAIL);
            }
        });
        Craft::getLogger()->flush();

        $erased = $this->plugin->getRetention()->eraseLiveUser((int)$this->subject->id, ERASURE_LOG_TEST_EMAIL);

        $warnings = array_values(array_filter(
            Craft::getLogger()->messages,
            static fn(array $message) => $message[1] === Logger::LEVEL_WARNING && $message[2] === 'hiccup' && is_string($message[0]) && str_contains($message[0], 'erasure log'),
        ));

        expect($erased)->toBe(['users' => 1, 'occurrences' => 1, 'errors' => 1])
            ->and((new Query())->from(ErrorUserRecord::tableName())->where(['userId' => $this->subject->id])->exists())->toBeFalse()
            ->and(erasureLogTestEntries())->toBe([])
            ->and($warnings)->toHaveCount(1)
            ->and($warnings[0][0])->toBe('Could not write to the erasure log (yii\db\Exception), so this line is its record: user by admin, completed; users 1, errors 1, occurrences 1, links 1, fields 0, tags 0, failed 0, notReached 0.')
            ->and(mb_strtolower($warnings[0][0]))->not->toContain('saoirse')
            ->and($warnings[0][0])->not->toMatch('/\b' . $this->subject->id . '\b/');
    });

    it('leaves no entry when the transaction around an erase rolls back after the entry was written', function() {
        $transaction = Craft::$app->getDb()->beginTransaction();
        $this->plugin->getRetention()->eraseLiveUser((int)$this->subject->id, ERASURE_LOG_TEST_EMAIL);
        expect(erasureLogTestEntries())->toHaveCount(1);
        $transaction->rollBack();

        expect(erasureLogTestEntries())->toBe([])
            ->and((new Query())->from(ErrorUserRecord::tableName())->where(['userId' => $this->subject->id])->exists())->toBeTrue();
    });

    it('leaves no entry when Craft rolls back a user deletion after the erase was recorded', function() {
        $handler = static function(): void {
            throw new RuntimeException('Another plugin refused the deletion');
        };
        Event::on(User::class, User::EVENT_AFTER_DELETE, $handler);

        try {
            expect(fn() => Craft::$app->getElements()->deleteElement($this->subject))->toThrow(RuntimeException::class);
        } finally {
            Event::off(User::class, User::EVENT_AFTER_DELETE, $handler);
        }

        expect(erasureLogTestEntries())->toBe([])
            ->and(User::find()->id($this->subject->id)->exists())->toBeTrue()
            ->and((new Query())->from(ErrorUserRecord::tableName())->where(['userId' => $this->subject->id])->exists())->toBeTrue();
    });

    it('records a failure inside the erase\'s transaction as Failed only, never Completed', function() {
        $mutex = erasureLogTestHeldMutex([Retention::ERASE_USER_LOCK . $this->subject->id]);

        try {
            expect(fn() => $this->plugin->getRetention()->eraseLiveUser((int)$this->subject->id, ERASURE_LOG_TEST_EMAIL))->toThrow(yii\base\Exception::class);
        } finally {
            Craft::$app->set('mutex', $mutex);
        }

        expect(array_column(erasureLogTestEntries(), 'outcome'))->toBe([ErasureLog::OUTCOME_FAILED]);

        $this->plugin->getRetention()->eraseLiveUser((int)$this->subject->id, ERASURE_LOG_TEST_EMAIL);
        $this->plugin->getRetention()->eraseLiveUser((int)$this->subject->id, ERASURE_LOG_TEST_EMAIL);

        // The retry that succeeded is recorded once; the repeat that found nothing adds nothing.
        expect(array_column(erasureLogTestEntries(), 'outcome'))->toBe([ErasureLog::OUTCOME_FAILED, ErasureLog::OUTCOME_COMPLETED]);
    });

    it('adds nothing for an erase by email repeated after everything was erased', function() {
        Db::insert(OccurrenceRecord::tableName(), ['errorId' => $this->error, 'occurredAt' => Db::prepareDateForDb(CarbonImmutable::now('UTC')), 'source' => 'web', 'message' => 'Typed ' . ERASURE_LOG_TEST_EMAIL, 'frames' => '[]']);

        $this->postJson('actions/hiccup/erase/erase', ['email' => ERASURE_LOG_TEST_EMAIL])->assertOk();
        $this->postJson('actions/hiccup/erase/erase', ['email' => ERASURE_LOG_TEST_EMAIL])->assertOk()->assertJson(['nothingLeft' => true]);

        expect(erasureLogTestEntries())->toHaveCount(1);
    });
});

describe('Pruning', function() {
    it('keeps the log when errors are pruned or deleted', function() {
        $this->settings->retentionDays = 30;
        $subject = erasureLogTestSubject();
        $old = erasureLogTestError(['status' => Status::RESOLVED, 'lastSeen' => Db::prepareDateForDb(CarbonImmutable::now('UTC')->subDays(60))]);
        $deleted = erasureLogTestError();
        erasureLogTestData($old, (int)$subject->id);
        erasureLogTestData($deleted, (int)$subject->id);
        erasureLogTestConsole('erase', ['user' => (string)$subject->id, 'force' => true]);

        $this->plugin->getRetention()->purge();
        Db::delete(ErrorRecord::tableName(), ['id' => $deleted]);

        expect((new Query())->from(ErrorRecord::tableName())->where(['id' => [$old, $deleted]])->exists())->toBeFalse()
            ->and(erasureLogTestEntries())->toHaveCount(1);
    });

    it('deletes entries older than its own setting, whatever the error retention, and keeps the rest', function(int $retentionDays) {
        $this->settings->retentionDays = $retentionDays;
        $this->settings->erasureLogDays = 30;
        $now = CarbonImmutable::now('UTC');

        foreach ([31, 30, 29, 1] as $days) {
            Db::insert(ErasureLog::TABLE, ['operation' => 'user', 'initiatedBy' => 'console', 'outcome' => 'completed', 'users' => $days, 'dateCreated' => Db::prepareDateForDb($now->subDays($days)->subSecond())]);
        }

        $this->plugin->getRetention()->purge();

        expect(array_map('intval', (new Query())->select(['users'])->from(ErasureLog::TABLE)->orderBy(['users' => SORT_ASC])->column()))->toBe([1, 29]);
    })->with([
        'error retention longer' => [365],
        'error retention shorter' => [7],
        'error retention off' => [0],
    ]);

    // The cutoff is a strict comparison to the second: an entry exactly erasureLogDays old stays until the next run.
    it('deletes an entry a second past the setting and keeps one exactly at it or a second inside', function() {
        $this->settings->erasureLogDays = 45;
        $now = CarbonImmutable::parse('2026-12-15 12:00:00', 'UTC');
        CarbonImmutable::setTestNow($now);

        foreach (['past' => 1, 'at' => 0, 'inside' => -1] as $name => $seconds) {
            Db::insert(ErasureLog::TABLE, ['operation' => 'user', 'initiatedBy' => 'console', 'outcome' => 'completed', 'reason' => null, 'users' => 1, 'links' => $seconds + 2, 'dateCreated' => Db::prepareDateForDb($now->subDays(45)->addSeconds(-$seconds))]);
        }

        expect($this->plugin->getErasureLog()->prune())->toBe(1)
            ->and(array_map('intval', (new Query())->select(['links'])->from(ErasureLog::TABLE)->orderBy(['links' => SORT_ASC])->column()))->toBe([1, 2]);
    });

    it('is pruned by the garbage collection job too', function() {
        $this->settings->erasureLogDays = 10;
        Db::insert(ErasureLog::TABLE, ['operation' => 'user', 'initiatedBy' => 'console', 'outcome' => 'completed', 'users' => 1, 'dateCreated' => Db::prepareDateForDb(CarbonImmutable::now('UTC')->subDays(11))]);

        (new johnhenry\hiccup\jobs\PurgeErrors())->execute(Craft::$app->getQueue());

        expect(erasureLogTestEntries())->toBe([]);
    });
});

describe('Recent erasures in the utility', function() {
    it('lists the log newest first, a page at a time, with each column and the note', function() {
        erasureLogTestSignIn(erasureLogTestUser(null, 'Aoife Admin', true));
        $actor = erasureLogTestUser(null, 'Cathal Actor', true);
        $now = CarbonImmutable::now('UTC');

        for ($i = 1; $i <= 12; $i++) {
            Db::insert(ErasureLog::TABLE, ['operation' => 'email', 'initiatedBy' => 'admin', 'userId' => $actor->id, 'outcome' => 'completed', 'occurrences' => $i, 'links' => 1, 'fields' => 2, 'dateCreated' => Db::prepareDateForDb($now->subMinutes(100 - $i))]);
        }

        Db::insert(ErasureLog::TABLE, ['operation' => 'residual', 'initiatedBy' => 'admin', 'userId' => $actor->id, 'outcome' => 'partial', 'reason' => 'some-failed', 'users' => 2, 'failed' => 1, 'dateCreated' => Db::prepareDateForDb($now)]);

        $first = erasureLogTestUtility();
        $second = erasureLogTestUtility(2);

        expect(substr_count($first, 'data-hc-erasure="'))->toBe(ErasureLog::PER_PAGE)
            ->and($first)->toContain('Recent erasures')
            ->and($first)->toContain('1–10 of 13 erasures')
            ->and($first)->toMatch('#class="page-link next-page" href="[^"]*/p2[?"]#')
            ->and($first)->toContain('<span class="status orange"></span>Partial')
            ->and($first)->toContain('1 user could not be erased.')
            ->and($first)->toContain('Cathal Actor')
            ->and($first)->toContain('12 retained occurrence records, 1 user association, 2 fields redacted')
            ->and($first)->toContain('The identities of people whose data was erased are not recorded. Erasure activity is kept separately from diagnostic error data, for 90 days.')
            ->and(substr_count($second, 'data-hc-erasure="'))->toBe(3)
            ->and($second)->toContain('11–13 of 13 erasures')
            ->and($second)->toContain('1 retained occurrence record, 1 user association, 2 fields redacted')
            ->and($second)->not->toContain('12 retained occurrence records')
            ->and(array_column($this->plugin->getErasureLog()->getPage(2)['entries'], 'occurrences'))->toBe([3, 2, 1]);
    });

    it('pages through a long history ten at a time, to the last page and no further', function() {
        erasureLogTestSignIn(erasureLogTestUser(null, 'Aoife Admin', true));
        $now = CarbonImmutable::now('UTC');
        $rows = [];

        for ($i = 1; $i <= 205; $i++) {
            $rows[] = ['user', 'console', 'completed', 1, $i, Db::prepareDateForDb($now->subMinutes(300 - $i))];
        }

        Craft::$app->getDb()->createCommand()->batchInsert(ErasureLog::TABLE, ['operation', 'initiatedBy', 'outcome', 'users', 'links', 'dateCreated'], $rows)->execute();
        $log = $this->plugin->getErasureLog();
        $first = erasureLogTestUtility();
        $last = erasureLogTestUtility(21);

        expect($log->getPage(1))->toMatchArray(['total' => 205, 'page' => 1, 'totalPages' => 21])
            ->and(array_column($log->getPage(1)['entries'], 'links'))->toBe(range(205, 196))
            ->and(array_column($log->getPage(21)['entries'], 'links'))->toBe(range(5, 1))
            ->and($log->getPage(99)['page'])->toBe(21)
            ->and($log->getPage(0)['page'])->toBe(1)
            ->and(substr_count($first, 'data-hc-erasure="'))->toBe(10)
            ->and($first)->toContain('1–10 of 205 erasures')
            ->and($first)->toMatch('#class="page-link next-page" href="[^"]*/p2[?"]#')
            ->and(substr_count($last, 'data-hc-erasure="'))->toBe(5)
            ->and($last)->toContain('201–205 of 205 erasures')
            ->and($last)->toMatch('#class="page-link prev-page" href="[^"]*/p20[?"]#')
            ->and($last)->not->toMatch('#class="page-link next-page" href=#');
    });

    it('names an admin by looking them up now, and says Deleted user once they are deleted', function(bool $hard) {
        $viewer = erasureLogTestUser(null, 'Aoife Admin', true);
        $actor = erasureLogTestUser(null, 'Cathal Actor', true);
        erasureLogTestSignIn($viewer);
        Db::insert(ErasureLog::TABLE, ['operation' => 'user', 'initiatedBy' => 'admin', 'userId' => $actor->id, 'outcome' => 'completed', 'users' => 1, 'dateCreated' => Db::prepareDateForDb(CarbonImmutable::now('UTC'))]);

        expect(erasureLogTestUtility())->toContain('Cathal Actor');

        expect(Craft::$app->getElements()->deleteElement($actor, $hard))->toBeTrue();
        $html = erasureLogTestUtility();

        expect($html)->not->toContain('Cathal Actor')
            ->and($html)->toContain('Deleted user');
    })->with([
        'to the trash' => [false],
        'for good' => [true],
    ]);

    it('shows the day for a system entry, and Self-initiated, Console and System for entries with no admin', function() {
        erasureLogTestSignIn(erasureLogTestUser(null, 'Aoife Admin', true));
        $log = $this->plugin->getErasureLog();
        $log->record(ErasureLog::OPERATION_DELETED_USER, ErasureLog::INITIATED_SYSTEM, ['users' => 1, 'links' => 1]);
        $log->record(ErasureLog::OPERATION_USER, ErasureLog::INITIATED_CONSOLE, ['users' => 1, 'links' => 1]);
        $log->record(ErasureLog::OPERATION_USER, ErasureLog::INITIATED_SELF, ['users' => 1, 'links' => 1]);

        $html = erasureLogTestUtility();

        expect($html)->toContain('Added up over the day (UTC)')
            ->and($html)->toContain('Users deleted in Craft')
            ->and($html)->toContain('Self-initiated')
            ->and($html)->toContain('Console')
            ->and($html)->toContain('System');
    });

    it('says when nothing has been erased in one short line with Craft\'s clock icon, then the note', function() {
        erasureLogTestSignIn(erasureLogTestUser(null, 'Aoife Admin', true));
        $html = erasureLogTestUtility();

        expect(occurrencesTestXpath($html, '//p[@data-hc-erasures-none]'))->toBe(['No erasures recorded in the last 90 days.'])
            ->and(occurrencesTestAttr($html, '//p[@data-hc-erasures-none]/span', 'data-icon'))->toBe(['time'])
            ->and(occurrencesTestAttr($html, '//p[@data-hc-erasures-none]/span', 'aria-hidden'))->toBe(['true'])
            ->and(occurrencesTestXpath($html, '//p[@data-hc-erasures-none]/following-sibling::p[1][@data-hc-erasures-note]'))->toHaveCount(1)
            ->and($html)->not->toContain('zilch')
            ->and($html)->not->toContain('data-hc-erasures-table');
    });

    // Every day count in the section reads the setting, so a value other than the default shows in the empty line and the note alike.
    it('takes the days in the empty line and the note from the erasure log setting', function(int $days, string $none, string $note) {
        $this->settings->erasureLogDays = $days;
        erasureLogTestSignIn(erasureLogTestUser(null, 'Aoife Admin', true));
        $empty = erasureLogTestUtility();

        Db::insert(ErasureLog::TABLE, ['operation' => 'user', 'initiatedBy' => 'console', 'outcome' => 'completed', 'users' => 1, 'links' => 1, 'dateCreated' => Db::prepareDateForDb(CarbonImmutable::now('UTC'))]);
        $listed = erasureLogTestUtility();
        $section = occurrencesTestXpath($empty, '//section[@data-hc-erasures-section]')[0] . ' ' . occurrencesTestXpath($listed, '//section[@data-hc-erasures-section]')[0];

        expect(occurrencesTestXpath($empty, '//p[@data-hc-erasures-none]'))->toBe([$none])
            ->and(occurrencesTestXpath($empty, '//p[@data-hc-erasures-note]'))->toBe([$note])
            ->and(occurrencesTestXpath($listed, '//p[@data-hc-erasures-note]'))->toBe([$note])
            ->and($section)->not->toContain('90');
    })->with([
        'a week' => [7, 'No erasures recorded in the last 7 days.', 'The identities of people whose data was erased are not recorded. Erasure activity is kept separately from diagnostic error data, for 7 days.'],
        'one day' => [1, 'No erasures recorded in the last day.', 'The identities of people whose data was erased are not recorded. Erasure activity is kept separately from diagnostic error data, for 1 day.'],
        'a config file turning pruning off' => [0, 'No erasures recorded.', 'The identities of people whose data was erased are not recorded. Erasure activity is kept separately from diagnostic error data.'],
    ]);

    it('shows the log only to admins who may manage errors', function() {
        $manager = erasureLogTestUser();
        $this->grants[$manager->id] = ['accessCp', 'accessPlugin-hiccup', 'utility:' . ErasePersonalData::id(), ErrorsController::PERMISSION_VIEW, ErrorsController::PERMISSION_MANAGE];
        $outsider = erasureLogTestUser();
        $this->grants[$outsider->id] = ['accessCp', 'accessPlugin-hiccup', ErrorsController::PERMISSION_VIEW, ErrorsController::PERMISSION_MANAGE];
        Db::insert(ErasureLog::TABLE, ['operation' => 'user', 'initiatedBy' => 'console', 'outcome' => 'completed', 'users' => 1, 'dateCreated' => Db::prepareDateForDb(CarbonImmutable::now('UTC'))]);

        erasureLogTestSignIn($manager);
        $html = erasureLogTestUtility();

        expect($html)->toContain('data-hc-erase-denied')
            ->and($html)->not->toContain('data-hc-erasures-section')
            ->and($html)->not->toContain('data-hc-erasure=');

        erasureLogTestSignIn($outsider);
        expect(fn() => $this->get('admin/utilities/' . ErasePersonalData::id()))->toThrow(ForbiddenHttpException::class);

        erasureLogTestSignIn(erasureLogTestUser(null, 'Aoife Admin', true));
        expect(erasureLogTestUtility())->toContain('data-hc-erasure=');
    });
});

describe('Hiccup\'s own capture', function() {
    beforeEach(function() {
        Craft::$app->getCache()->flush();
        $this->plugin->getRecorder()->getStore()->db = Craft::$app->getDb();
        $this->settings->captureAllPluginLogs = true;
        $this->settings->captureLogCategories = ['*'];
        // Messages from earlier tests are still buffered, so drain them before this test's target exists.
        Craft::getLogger()->flush(true);
        Craft::$app->getLog()->targets['hiccup-e4'] = new HiccupLogTarget();
    });

    afterEach(function() {
        unset(Craft::$app->getLog()->targets['hiccup-e4']);
        $this->plugin->getRecorder()->getStore()->db = null;
    });

    it('never records a failed erase in the inbox, by its message or the request\'s address', function() {
        $admin = erasureLogTestUser(null, 'Aoife Admin', true);
        $subject = erasureLogTestSubject();
        $deleted = erasureLogTestUser();
        $error = erasureLogTestError();
        erasureLogTestData($error, (int)$subject->id);
        erasureLogTestData($error, (int)$deleted->id);
        $this->plugin->set('retention', erasureLogTestFailingRetention());
        erasureLogTestSignIn($admin);

        // Every path fails with a message holding the subject's name and address.
        $this->postJson('actions/hiccup/erase/erase-user', ['email' => ERASURE_LOG_TEST_EMAIL, 'userId' => $subject->id, 'confirmed' => true])->assertStatus(400);
        [$code] = erasureLogTestConsole('erase', ['user' => (string)$subject->id, 'force' => true]);
        expect($code)->toBe(ExitCode::UNSPECIFIED_ERROR);
        // In the trash, the subject is erased by the clean-up and by their address.
        erasureLogTestTrash((int)$subject->id);
        $this->postJson('actions/hiccup/erase/clean-up')->assertStatus(400);
        $this->postJson('actions/hiccup/erase/erase', ['email' => ERASURE_LOG_TEST_EMAIL])->assertStatus(400);
        expect(Craft::$app->getElements()->deleteElement($deleted))->toBeTrue();

        // A positive control: the capture is on and records other plugins' errors.
        Craft::error('E4 control message', 'blitz');
        Craft::getLogger()->flush(true);

        // The seeded rows on $error hold the subject's data by design; nothing else may.
        $stored = mb_strtolower(rawurldecode(Json::encode([
            (new Query())->from(ErrorRecord::tableName())->all(),
            (new Query())->from(OccurrenceRecord::tableName())->where(['not', ['errorId' => $error]])->all(),
            (new Query())->from(ErrorTagRecord::tableName())->all(),
            (new Query())->from(ActivityRecord::tableName())->all(),
        ])));

        expect((new Query())->from(ErrorRecord::tableName())->where(['like', 'message', 'E4 control message'])->exists())->toBeTrue()
            ->and(erasureLogTestEntries())->toHaveCount(5)
            ->and(array_column(erasureLogTestEntries(), 'outcome'))->each->toBe(ErasureLog::OUTCOME_FAILED)
            ->and($stored)->not->toContain('saoirse')
            ->and($stored)->not->toContain('fhlannag')
            ->and($stored)->not->toContain('duplicate entry');

        erasureLogTestExpectNoSubject((int)$subject->id);
    });
});
