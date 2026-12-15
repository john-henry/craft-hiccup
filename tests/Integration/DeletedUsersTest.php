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
use johnhenry\hiccup\controllers\ErrorsController;
use johnhenry\hiccup\Hiccup;
use johnhenry\hiccup\jobs\PurgeErrors;
use johnhenry\hiccup\records\ErrorRecord;
use johnhenry\hiccup\records\ErrorUserRecord;
use johnhenry\hiccup\records\OccurrenceRecord;
use johnhenry\hiccup\services\ErasureLog;
use johnhenry\hiccup\services\Retention;
use johnhenry\hiccup\utilities\ErasePersonalData;
use johnhenry\hiccupcore\Status;
use markhuot\craftpest\factories\User as UserFactory;
use yii\log\Logger;
use yii\web\ForbiddenHttpException;
use yii\web\MethodNotAllowedHttpException;

// Helper names carry a `deletedUsersTest` prefix: Pest loads every test file into
// one process, so a bare helper name would collide with another file's.

// Ids no user has, for rows written with foreign key checks off.
const DELETED_USERS_TEST_ORPHAN = 990000000;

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

    // The pending table has no foreign key to the errors, so start each test from an empty one.
    Db::delete(Retention::PENDING_TABLE);
});

afterEach(function() {
    Craft::$app->set('userPermissions', $this->originalPermissions);
    Craft::$app->edition = $this->originalEdition;
});

/**
 * Inserts an error row and returns its id.
 *
 * @param int $userCount The stored count of signed-in users.
 * @return int
 */
function deletedUsersTestError(int $userCount = 0): int
{
    $now = CarbonImmutable::now('UTC');

    Db::insert(ErrorRecord::tableName(), [
        'fingerprint' => sha1(StringHelper::randomString(20)),
        'class' => 'App\\Account\\ProfileException',
        'message' => 'The profile could not be saved',
        'file' => 'modules/Account.php',
        'line' => 30,
        'source' => 'web',
        'environment' => 'production',
        'status' => Status::UNRESOLVED,
        'count' => 12,
        'userCount' => $userCount,
        'anonymousCount' => 2,
        'firstSeen' => Db::prepareDateForDb($now->subDay()),
        'lastSeen' => Db::prepareDateForDb($now),
        'dateCreated' => Db::prepareDateForDb($now),
        'dateUpdated' => Db::prepareDateForDb($now),
        'uid' => StringHelper::UUID(),
    ]);

    return (int)Craft::$app->getDb()->getLastInsertID(ErrorRecord::tableName());
}

/**
 * Saves a user and returns its id.
 *
 * @return int
 */
function deletedUsersTestUser(): int
{
    $user = new User();
    $user->username = 'deleted-users-' . StringHelper::randomString(10);
    $user->email = $user->username . '@example.test';
    expect(Craft::$app->getElements()->saveElement($user))->toBeTrue();

    return (int)$user->id;
}

/**
 * Gives a user a row on an error.
 *
 * @param int $errorId The error id.
 * @param int $userId The user id.
 * @return void
 */
function deletedUsersTestRow(int $errorId, int $userId): void
{
    $now = Db::prepareDateForDb(CarbonImmutable::now('UTC'));

    Db::insert(ErrorUserRecord::tableName(), [
        'errorId' => $errorId,
        'userId' => $userId,
        'count' => 1,
        'firstSeen' => $now,
        'lastSeen' => $now,
        'lastMethod' => 'GET',
    ]);
}

/**
 * Stores an occurrence of an error and returns its id.
 *
 * @param int $errorId The error id.
 * @param int|null $userId The user it was recorded for.
 * @return int
 */
function deletedUsersTestOccurrence(int $errorId, ?int $userId): int
{
    Db::insert(OccurrenceRecord::tableName(), [
        'errorId' => $errorId,
        'occurredAt' => Db::prepareDateForDb(CarbonImmutable::now('UTC')),
        'source' => 'web',
        'message' => 'The profile could not be saved',
        'userId' => $userId,
        'frames' => '[]',
    ]);

    return (int)Craft::$app->getDb()->getLastInsertID(OccurrenceRecord::tableName());
}

/**
 * Runs a callback with foreign key checks off, for rows naming a user no longer in the users table.
 *
 * @param callable(): void $callback Writes the rows.
 * @return void
 */
function deletedUsersTestWithoutForeignKeys(callable $callback): void
{
    $db = Craft::$app->getDb();
    [$off, $on] = $db->getIsPgsql()
        ? ["SET session_replication_role = 'replica'", "SET session_replication_role = 'origin'"]
        : ['SET FOREIGN_KEY_CHECKS = 0', 'SET FOREIGN_KEY_CHECKS = 1'];
    $db->createCommand($off)->execute();

    try {
        $callback();
    } finally {
        $db->createCommand($on)->execute();
    }
}

/**
 * Moves a user to the trash without running Craft's delete, as when it happened while Hiccup was disabled.
 *
 * @param int $userId The user id.
 * @return void
 */
function deletedUsersTestTrash(int $userId): void
{
    Db::update(Table::ELEMENTS, ['dateDeleted' => Db::prepareDateForDb(CarbonImmutable::now('UTC'))], ['id' => $userId]);
}

/**
 * Removes a user straight from the database after remembering their ids, as when the erase on delete failed.
 *
 * The foreign keys then remove the user's rows and clear the user on their occurrences.
 *
 * @param int $userId The user id.
 * @return void
 */
function deletedUsersTestFailedErase(int $userId): void
{
    Hiccup::getInstance()->getRetention()->rememberUserErrors($userId);
    Db::delete(Table::ELEMENTS, ['id' => $userId]);
}

/**
 * Returns the listed users keyed by id.
 *
 * @param int $limit How many to list.
 * @return array<int, array{id: int, trashed: bool, rows: int, occurrences: int, pending: bool}>
 */
function deletedUsersTestListed(int $limit = Retention::LEFTOVER_LIST_LIMIT): array
{
    $listed = Hiccup::getInstance()->getRetention()->getLeftoverUsers($limit);

    return array_column($listed['users'], null, 'id');
}

/**
 * Returns an error's stored count of signed-in users.
 *
 * @param int $errorId The error id.
 * @return int
 */
function deletedUsersTestUserCount(int $errorId): int
{
    return (int)(new Query())->select(['userCount'])->from(ErrorRecord::tableName())->where(['id' => $errorId])->scalar();
}

/**
 * Counts the SELECT statements a callback runs.
 *
 * @param callable(): mixed $callback The code to measure.
 * @return int
 */
function deletedUsersTestQueries(callable $callback): int
{
    $db = Craft::$app->getDb();
    $logger = Craft::getLogger();
    $profiling = $db->enableProfiling;
    $interval = $logger->flushInterval;
    $logger->flush();
    $logger->flushInterval = PHP_INT_MAX;
    $db->enableProfiling = true;

    try {
        $callback();

        return count(array_filter(
            $logger->messages,
            static fn(array $message) => $message[1] === Logger::LEVEL_PROFILE_BEGIN && $message[2] === 'yii\db\Command::query',
        ));
    } finally {
        $db->enableProfiling = $profiling;
        $logger->flushInterval = $interval;
        $logger->flush();
    }
}

/**
 * Renders the utility as the current user.
 *
 * @return string
 */
function deletedUsersTestUtility(): string
{
    $view = Craft::$app->getView();
    $mode = $view->getTemplateMode();
    $view->setTemplateMode($view::TEMPLATE_MODE_CP);

    try {
        return ErasePersonalData::contentHtml();
    } finally {
        $view->setTemplateMode($mode);
    }
}

/**
 * Swaps in a mutex where some locks are held by another process, and returns the mutex it replaced.
 *
 * When `$whileWaiting` is given, the first attempt at a held lock runs it as
 * the other process finishing its work, then frees the lock and grants it,
 * as a wait that outlasts the other process would.
 *
 * @param string[] $held The names held elsewhere.
 * @param (callable(): void)|null $whileWaiting What the other process does before it lets go.
 * @return yii\mutex\Mutex
 */
function deletedUsersTestHeldMutex(array $held, ?callable $whileWaiting = null): yii\mutex\Mutex
{
    $original = Craft::$app->getMutex();

    Craft::$app->set('mutex', new class($held, $whileWaiting) extends yii\mutex\Mutex {
        /**
         * @var callable|null
         */
        private $whileWaiting;

        /**
         * @param string[] $held The names held elsewhere.
         * @param callable|null $whileWaiting What the other process does before it lets go.
         */
        public function __construct(private array $held, ?callable $whileWaiting)
        {
            $this->whileWaiting = $whileWaiting;
            parent::__construct(['autoRelease' => false]);
        }

        /**
         * @inheritdoc
         */
        protected function acquireLock($name, $timeout = 0): bool
        {
            if (!in_array($name, $this->held, true)) {
                return true;
            }

            if ($this->whileWaiting === null) {
                return false;
            }

            $this->held = array_values(array_diff($this->held, [$name]));
            $other = $this->whileWaiting;
            $this->whileWaiting = null;
            $other();

            return true;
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
 * Puts back the mutex `deletedUsersTestHeldMutex()` replaced.
 *
 * @param yii\mutex\Mutex $mutex The original mutex.
 * @return void
 */
function deletedUsersTestRestoreMutex(yii\mutex\Mutex $mutex): void
{
    Craft::$app->set('mutex', $mutex);
}

/**
 * Backdates a user's pending erase row past the cut-off used while retention is switched off.
 *
 * @param int $userId The user id.
 * @return void
 */
function deletedUsersTestExpirePending(int $userId): void
{
    Db::update(Retention::PENDING_TABLE, [
        'dateCreated' => Db::prepareDateForDb(CarbonImmutable::now('UTC')->subDays(Retention::PENDING_FALLBACK_DAYS + 1)),
    ], ['userId' => $userId]);
}

/**
 * Says whether a user has a pending erase row.
 *
 * @param int $userId The user id.
 * @return bool
 */
function deletedUsersTestPending(int $userId): bool
{
    return (new Query())->from(Retention::PENDING_TABLE)->where(['userId' => $userId])->exists();
}

describe('Two erases of one user', function() {
    beforeEach(function() {
        $this->error = deletedUsersTestError(2);
        $this->userId = deletedUsersTestUser();
        deletedUsersTestRow($this->error, $this->userId);
        $this->occurrence = deletedUsersTestOccurrence($this->error, $this->userId);
        // Deleted for good with the erase failing: the row is gone and only the pending row names the error.
        deletedUsersTestFailedErase($this->userId);
        $this->lock = Retention::ERASE_USER_LOCK . $this->userId;
    });

    it('changes nothing while another erase of the same user holds the lock', function() {
        $mutex = deletedUsersTestHeldMutex([$this->lock]);

        try {
            expect(fn() => (new Retention())->eraseUser($this->userId))->toThrow(yii\base\Exception::class, 'another erase of the same user is still running');
        } finally {
            deletedUsersTestRestoreMutex($mutex);
        }

        expect(deletedUsersTestUserCount($this->error))->toBe(2)
            ->and(deletedUsersTestPending($this->userId))->toBeTrue()
            ->and((new Query())->from(OccurrenceRecord::tableName())->where(['id' => $this->occurrence])->exists())->toBeTrue();

        expect((new Retention())->eraseUser($this->userId))->toBe(['users' => 0, 'occurrences' => 1, 'errors' => 1])
            ->and(deletedUsersTestUserCount($this->error))->toBe(1)
            ->and((new Retention())->eraseUser($this->userId))->toBe(['users' => 0, 'occurrences' => 0, 'errors' => 0])
            ->and(deletedUsersTestUserCount($this->error))->toBe(1);
    });

    it('lowers each count once when a second erase waits for the first, reading what is remembered only once it has the lock', function() {
        $first = null;
        $mutex = deletedUsersTestHeldMutex([$this->lock], function() use (&$first) {
            $first = (new Retention())->eraseUser($this->userId);
        });

        try {
            $second = (new Retention())->eraseUser($this->userId);
        } finally {
            deletedUsersTestRestoreMutex($mutex);
        }

        expect($first)->toBe(['users' => 0, 'occurrences' => 1, 'errors' => 1])
            ->and($second)->toBe(['users' => 0, 'occurrences' => 0, 'errors' => 0])
            ->and(deletedUsersTestUserCount($this->error))->toBe(1)
            ->and(deletedUsersTestPending($this->userId))->toBeFalse();
    });

    it('counts a user whose lock is held as failed in a clean-up, and lowers nothing', function() {
        $mutex = deletedUsersTestHeldMutex([$this->lock]);

        try {
            $cleaned = (new Retention())->cleanUpLeftoverUsers();
        } finally {
            deletedUsersTestRestoreMutex($mutex);
        }

        expect($cleaned)->toBe(['users' => 0, 'rows' => 0, 'occurrences' => 0, 'failed' => 1, 'left' => 0])
            ->and(deletedUsersTestUserCount($this->error))->toBe(2);
    });
});

describe('Expired pending erase rows', function() {
    beforeEach(function() {
        $this->settings = Hiccup::getInstance()->getSettings();
        $this->retentionDays = $this->settings->retentionDays;
        // Retention off: pending rows then expire after PENDING_FALLBACK_DAYS and nothing else does.
        $this->settings->retentionDays = 0;
    });

    afterEach(function() {
        $this->settings->retentionDays = $this->retentionDays;
    });

    it('erases an expired row whose user was deleted for good, lowering the counts, and lets the row go', function() {
        $error = deletedUsersTestError(2);
        $userId = deletedUsersTestUser();
        deletedUsersTestRow($error, $userId);
        $occurrence = deletedUsersTestOccurrence($error, $userId);
        deletedUsersTestFailedErase($userId);
        deletedUsersTestExpirePending($userId);

        (new Retention())->purgePending();

        expect(deletedUsersTestPending($userId))->toBeFalse()
            ->and(deletedUsersTestUserCount($error))->toBe(1)
            ->and((new Query())->from(OccurrenceRecord::tableName())->where(['id' => $occurrence])->exists())->toBeFalse();
    });

    it('erases an expired row whose user is in the trash', function() {
        $error = deletedUsersTestError(2);
        $userId = deletedUsersTestUser();
        deletedUsersTestRow($error, $userId);
        deletedUsersTestOccurrence($error, $userId);
        Hiccup::getInstance()->getRetention()->rememberUserErrors($userId);
        deletedUsersTestTrash($userId);
        deletedUsersTestExpirePending($userId);

        (new Retention())->purgePending();

        expect(deletedUsersTestPending($userId))->toBeFalse()
            ->and(deletedUsersTestUserCount($error))->toBe(1)
            ->and((new Query())->from(ErrorUserRecord::tableName())->where(['userId' => $userId])->exists())->toBeFalse()
            ->and((new Query())->from(OccurrenceRecord::tableName())->where(['userId' => $userId])->exists())->toBeFalse();
    });

    it('lets an expired row go without erasing when its user still exists, as after a cancelled delete', function() {
        $error = deletedUsersTestError(1);
        $userId = deletedUsersTestUser();
        deletedUsersTestRow($error, $userId);
        deletedUsersTestOccurrence($error, $userId);
        Hiccup::getInstance()->getRetention()->rememberUserErrors($userId);
        deletedUsersTestExpirePending($userId);

        (new Retention())->purgePending();

        expect(deletedUsersTestPending($userId))->toBeFalse()
            ->and(deletedUsersTestUserCount($error))->toBe(1)
            ->and((new Query())->from(ErrorUserRecord::tableName())->where(['userId' => $userId])->exists())->toBeTrue()
            ->and((new Query())->from(OccurrenceRecord::tableName())->where(['userId' => $userId])->exists())->toBeTrue();
    });

    it('keeps an expired row whose erase fails, so it stays on the list', function() {
        $error = deletedUsersTestError(1);
        $userId = deletedUsersTestUser();
        deletedUsersTestRow($error, $userId);
        deletedUsersTestFailedErase($userId);
        deletedUsersTestExpirePending($userId);

        $retention = new class() extends Retention {
            public function eraseUser(int $userId): array
            {
                throw new RuntimeException('Erase failed');
            }
        };
        $retention->purgePending();

        expect(deletedUsersTestPending($userId))->toBeTrue()
            ->and(deletedUsersTestUserCount($error))->toBe(1)
            ->and(deletedUsersTestListed())->toHaveKey($userId);
    });

    it('leaves a row newer than the cut-off alone', function() {
        $error = deletedUsersTestError(1);
        $userId = deletedUsersTestUser();
        deletedUsersTestRow($error, $userId);
        deletedUsersTestFailedErase($userId);

        (new Retention())->purgePending();

        expect(deletedUsersTestPending($userId))->toBeTrue()
            ->and(deletedUsersTestUserCount($error))->toBe(1);
    });
});

describe('Garbage collection and trashed users', function() {
    it('erases a user in the trash with data left, from the purge and the queue job', function(string $runner) {
        $error = deletedUsersTestError(2);
        $trashed = deletedUsersTestUser();
        deletedUsersTestRow($error, $trashed);
        deletedUsersTestOccurrence($error, $trashed);
        deletedUsersTestTrash($trashed);
        $live = deletedUsersTestUser();
        deletedUsersTestRow($error, $live);
        $orphan = DELETED_USERS_TEST_ORPHAN + 1;
        deletedUsersTestWithoutForeignKeys(fn() => deletedUsersTestRow($error, $orphan));

        match ($runner) {
            'purge' => (new Retention())->purge(),
            'job' => (new PurgeErrors())->execute(Craft::$app->getQueue()),
        };

        // A user missing from Craft is left for Clean up, since nothing says when it went.
        expect(array_keys(deletedUsersTestListed()))->toBe([$orphan])
            ->and(deletedUsersTestUserCount($error))->toBe(1)
            ->and(array_map('intval', (new Query())->select(['userId'])->from(ErrorUserRecord::tableName())->where(['errorId' => $error])->orderBy(['userId' => SORT_ASC])->column()))->toBe([$live, $orphan]);
    })->with(['purge', 'job']);

    it('returns how many it erased, and nothing for a trashed user with no data', function() {
        $error = deletedUsersTestError(1);
        $withData = deletedUsersTestUser();
        deletedUsersTestRow($error, $withData);
        deletedUsersTestTrash($withData);
        deletedUsersTestTrash(deletedUsersTestUser());

        expect((new Retention())->eraseTrashedLeftovers())->toBe(1)
            ->and((new Retention())->eraseTrashedLeftovers())->toBe(0)
            ->and(deletedUsersTestUserCount($error))->toBe(0);
    });
});

describe('Listing deleted users with data left', function() {
    it('lists only the user ids with no user in Craft, with their rows and occurrences', function() {
        $errorA = deletedUsersTestError(3);
        $errorB = deletedUsersTestError(2);

        $live = deletedUsersTestUser();
        deletedUsersTestRow($errorA, $live);
        deletedUsersTestOccurrence($errorA, $live);

        $trashed = deletedUsersTestUser();
        deletedUsersTestRow($errorA, $trashed);
        deletedUsersTestRow($errorB, $trashed);
        deletedUsersTestOccurrence($errorB, $trashed);
        deletedUsersTestTrash($trashed);

        $failed = deletedUsersTestUser();
        deletedUsersTestRow($errorA, $failed);
        deletedUsersTestOccurrence($errorA, $failed);
        deletedUsersTestOccurrence($errorA, $failed);
        deletedUsersTestFailedErase($failed);

        $orphan = DELETED_USERS_TEST_ORPHAN + 1;
        deletedUsersTestWithoutForeignKeys(function() use ($errorB, $orphan) {
            deletedUsersTestRow($errorB, $orphan);
            deletedUsersTestOccurrence($errorB, $orphan);
            deletedUsersTestOccurrence($errorB, $orphan);
            deletedUsersTestOccurrence($errorB, $orphan);
        });

        $listed = deletedUsersTestListed();

        expect(array_keys($listed))->toBe([$trashed, $failed, $orphan])
            ->and($listed[$trashed])->toBe(['id' => $trashed, 'trashed' => true, 'rows' => 2, 'errors' => 2, 'occurrences' => 1, 'pending' => false])
            // The foreign keys took the row and cleared the user on both occurrences; the pending row remembers them, and the error.
            ->and($listed[$failed])->toBe(['id' => $failed, 'trashed' => false, 'rows' => 0, 'errors' => 1, 'occurrences' => 2, 'pending' => true])
            ->and($listed[$orphan])->toBe(['id' => $orphan, 'trashed' => false, 'rows' => 1, 'errors' => 1, 'occurrences' => 3, 'pending' => false]);

        $all = Hiccup::getInstance()->getRetention()->getLeftoverUsers();

        // Errors A and B once each across the three users; 1 + 2 + 3 occurrences.
        expect($all['total'])->toBe(3)
            ->and($all['errors'])->toBe(2)
            ->and($all['occurrences'])->toBe(6);
    });

    it('leaves out a user trashed through Craft, whose data went with the erase on trash', function() {
        $error = deletedUsersTestError(1);
        $user = deletedUsersTestUser();
        deletedUsersTestRow($error, $user);
        deletedUsersTestOccurrence($error, $user);

        $element = User::find()->id($user)->status(null)->one();
        expect(Craft::$app->getElements()->deleteElement($element))->toBeTrue();

        expect(Hiccup::getInstance()->getRetention()->getLeftoverUsers())->toBe(['total' => 0, 'errors' => 0, 'occurrences' => 0, 'users' => []]);
    });

    it('counts a remembered occurrence only while its user is cleared', function() {
        $error = deletedUsersTestError(1);
        $other = deletedUsersTestUser();
        $user = deletedUsersTestUser();
        deletedUsersTestRow($error, $user);
        $remembered = deletedUsersTestOccurrence($error, $user);
        deletedUsersTestFailedErase($user);
        // The occurrence now belongs to someone else, so an erase would leave it.
        Db::update(OccurrenceRecord::tableName(), ['userId' => $other], ['id' => $remembered]);

        expect(deletedUsersTestListed()[$user]['occurrences'])->toBe(0);
    });

    it('lists the lowest ids first, up to the limit, and gives the total', function() {
        $error = deletedUsersTestError();
        deletedUsersTestWithoutForeignKeys(function() use ($error) {
            for ($i = 1; $i <= 5; $i++) {
                deletedUsersTestRow($error, DELETED_USERS_TEST_ORPHAN + $i);
            }
        });

        $listed = Hiccup::getInstance()->getRetention()->getLeftoverUsers(3);

        expect($listed['total'])->toBe(5)
            ->and(array_column($listed['users'], 'id'))->toBe([DELETED_USERS_TEST_ORPHAN + 1, DELETED_USERS_TEST_ORPHAN + 2, DELETED_USERS_TEST_ORPHAN + 3]);
    });

    it('runs the same number of queries for one deleted user as for many, with more than a hundred remembered occurrences', function() {
        $error = deletedUsersTestError();
        $add = function(int $from, int $to, int $remembered) use ($error): void {
            deletedUsersTestWithoutForeignKeys(function() use ($error, $from, $to, $remembered) {
                for ($i = $from; $i <= $to; $i++) {
                    $userId = DELETED_USERS_TEST_ORPHAN + $i;
                    deletedUsersTestRow($error, $userId);
                    deletedUsersTestOccurrence($error, $userId);
                    $cleared = [];

                    for ($j = 0; $j < $remembered; $j++) {
                        $cleared[] = deletedUsersTestOccurrence($error, null);
                    }

                    Db::insert(Retention::PENDING_TABLE, [
                        'userId' => $userId,
                        'errorIds' => Json::encode([$error]),
                        'occurrenceIds' => Json::encode($cleared),
                        'dateCreated' => Db::prepareDateForDb(CarbonImmutable::now('UTC')),
                    ]);
                }
            });
        };

        $add(1, 1, 1);
        // A first run loads any table schema the query builder needs, so both measured runs start equal.
        Hiccup::getInstance()->getRetention()->getLeftoverUsers();
        $one = deletedUsersTestQueries(fn() => Hiccup::getInstance()->getRetention()->getLeftoverUsers());
        $add(2, 25, 6);
        $many = deletedUsersTestQueries(fn() => Hiccup::getInstance()->getRetention()->getLeftoverUsers());

        // 1 + 24 * 6 = 145 remembered occurrences across the listed users.
        expect($one)->toBeGreaterThan(0)
            ->and($many)->toBe($one)
            ->and(deletedUsersTestListed()[DELETED_USERS_TEST_ORPHAN + 25])->toBe(['id' => DELETED_USERS_TEST_ORPHAN + 25, 'trashed' => false, 'rows' => 1, 'errors' => 1, 'occurrences' => 7, 'pending' => true]);
    });

    it('lists a trashed user and one missing from Craft in one query, the total included', function() {
        $error = deletedUsersTestError();
        $trashed = deletedUsersTestUser();
        deletedUsersTestRow($error, $trashed);
        deletedUsersTestTrash($trashed);
        deletedUsersTestWithoutForeignKeys(fn() => deletedUsersTestRow($error, DELETED_USERS_TEST_ORPHAN + 1));
        Hiccup::getInstance()->getRetention()->getLeftoverUsers();

        // The list itself, then one grouped query each for rows, occurrences and pending rows.
        expect(deletedUsersTestQueries(fn() => Hiccup::getInstance()->getRetention()->getLeftoverUsers()))->toBe(4)
            ->and(Hiccup::getInstance()->getRetention()->getLeftoverUsers(1))->toBe(['total' => 2, 'errors' => 1, 'occurrences' => 0, 'users' => [
                ['id' => $trashed, 'trashed' => true, 'rows' => 1, 'errors' => 1, 'occurrences' => 0, 'pending' => false],
            ]]);
    });
});

describe('Cleaning up deleted users', function() {
    it('erases every listed user, empties their pending rows and lowers the user counts, and leaves live users alone', function() {
        $errorA = deletedUsersTestError(3);
        $errorB = deletedUsersTestError(2);

        $live = deletedUsersTestUser();
        deletedUsersTestRow($errorA, $live);
        $liveOccurrence = deletedUsersTestOccurrence($errorA, $live);

        $trashed = deletedUsersTestUser();
        deletedUsersTestRow($errorA, $trashed);
        deletedUsersTestRow($errorB, $trashed);
        deletedUsersTestOccurrence($errorB, $trashed);
        deletedUsersTestTrash($trashed);

        $failed = deletedUsersTestUser();
        deletedUsersTestRow($errorA, $failed);
        deletedUsersTestOccurrence($errorA, $failed);
        deletedUsersTestFailedErase($failed);

        $anonymous = deletedUsersTestOccurrence($errorB, null);

        // A fresh service holds nothing in memory, so the failed erase's ids come from the stored pending row.
        expect((new Retention())->cleanUpLeftoverUsers())->toBe(['users' => 2, 'rows' => 2, 'occurrences' => 2, 'failed' => 0, 'left' => 0])
            ->and(Hiccup::getInstance()->getRetention()->getLeftoverUsers()['total'])->toBe(0)
            ->and((new Query())->from(Retention::PENDING_TABLE)->exists())->toBeFalse()
            // Each deleted user is counted off once per error they were on.
            ->and(deletedUsersTestUserCount($errorA))->toBe(1)
            ->and(deletedUsersTestUserCount($errorB))->toBe(1)
            ->and(array_map('intval', (new Query())->select(['userId'])->from(ErrorUserRecord::tableName())->column()))->toBe([$live])
            ->and(array_map('intval', (new Query())->select(['id'])->from(OccurrenceRecord::tableName())->orderBy(['id' => SORT_ASC])->column()))->toBe([$liveOccurrence, $anonymous]);
    });

    it('works through more than one batch', function() {
        $count = Retention::BATCH_SIZE + 5;
        $error = deletedUsersTestError($count);
        deletedUsersTestWithoutForeignKeys(function() use ($error, $count) {
            for ($i = 1; $i <= $count; $i++) {
                deletedUsersTestRow($error, DELETED_USERS_TEST_ORPHAN + $i);
            }
        });

        expect(Hiccup::getInstance()->getRetention()->cleanUpLeftoverUsers())->toBe(['users' => $count, 'rows' => $count, 'occurrences' => 0, 'failed' => 0, 'left' => 0])
            ->and(deletedUsersTestUserCount($error))->toBe(0)
            ->and(Hiccup::getInstance()->getRetention()->getLeftoverUsers()['total'])->toBe(0);
    });

    it('counts a user whose erase fails and carries on with the rest', function() {
        $error = deletedUsersTestError(3);
        deletedUsersTestWithoutForeignKeys(function() use ($error) {
            for ($i = 1; $i <= 3; $i++) {
                deletedUsersTestRow($error, DELETED_USERS_TEST_ORPHAN + $i);
            }
        });

        $retention = new class() extends Retention {
            public function eraseUser(int $userId): array
            {
                if ($userId === DELETED_USERS_TEST_ORPHAN + 2) {
                    throw new RuntimeException('Erase failed');
                }

                return parent::eraseUser($userId);
            }
        };

        expect($retention->cleanUpLeftoverUsers())->toBe(['users' => 2, 'rows' => 2, 'occurrences' => 0, 'failed' => 1, 'left' => 0])
            ->and(array_column($retention->getLeftoverUsers()['users'], 'id'))->toBe([DELETED_USERS_TEST_ORPHAN + 2]);
    });

    it('cleans up for an admin from the utility form, with a notice and a redirect back', function() {
        $this->actingAs(UserFactory::factory()->admin(true)->create());
        $error = deletedUsersTestError(1);
        $trashed = deletedUsersTestUser();
        deletedUsersTestRow($error, $trashed);
        deletedUsersTestTrash($trashed);

        $response = $this->post('actions/hiccup/erase/clean-up', [
            'redirect' => Craft::$app->getSecurity()->hashData('utilities/' . ErasePersonalData::id()),
        ])->assertRedirect();

        expect($response->headers->get('location'))->toContain('utilities/' . ErasePersonalData::id())
            ->and(Json::encode(Craft::$app->getSession()->getAllFlashes()))->toContain('Erased the remaining data of 1 deleted user: removed 1 user association and erased 0 retained occurrence records.')
            ->and(Hiccup::getInstance()->getRetention()->getLeftoverUsers()['total'])->toBe(0)
            ->and(deletedUsersTestUserCount($error))->toBe(0);
    });

    it('answers with JSON when asked', function() {
        $this->actingAs(UserFactory::factory()->admin(true)->create());
        $error = deletedUsersTestError(1);
        deletedUsersTestWithoutForeignKeys(fn() => deletedUsersTestRow($error, DELETED_USERS_TEST_ORPHAN + 1));

        $this->postJson('actions/hiccup/erase/clean-up')
            ->assertOk()
            ->assertJson(['success' => true, 'outcome' => 'completed', 'users' => 1, 'rows' => 1, 'occurrences' => 0, 'failed' => 0, 'left' => 0]);
    });

    it('stops when its time runs out, after at least one user, and says how many are left', function() {
        $error = deletedUsersTestError(3);
        deletedUsersTestWithoutForeignKeys(function() use ($error) {
            for ($i = 1; $i <= 3; $i++) {
                deletedUsersTestRow($error, DELETED_USERS_TEST_ORPHAN + $i);
            }
        });

        expect(Hiccup::getInstance()->getRetention()->cleanUpLeftoverUsers(0))->toBe(['users' => 1, 'rows' => 1, 'occurrences' => 0, 'failed' => 0, 'left' => 2])
            ->and(array_column(Hiccup::getInstance()->getRetention()->getLeftoverUsers()['users'], 'id'))->toBe([DELETED_USERS_TEST_ORPHAN + 2, DELETED_USERS_TEST_ORPHAN + 3])
            ->and(deletedUsersTestUserCount($error))->toBe(2);
    });

    it('tells the admin how many are left when the time runs out', function() {
        $this->actingAs(UserFactory::factory()->admin(true)->create());
        $error = deletedUsersTestError(2);
        deletedUsersTestWithoutForeignKeys(function() use ($error) {
            deletedUsersTestRow($error, DELETED_USERS_TEST_ORPHAN + 1);
            deletedUsersTestRow($error, DELETED_USERS_TEST_ORPHAN + 2);
        });
        $plugin = Hiccup::getInstance();
        $original = $plugin->get('retention');
        $plugin->set('retention', new class() extends Retention {
            public function cleanUpLeftoverUsers(float $seconds = self::CLEAN_UP_SECONDS): ?array
            {
                return parent::cleanUpLeftoverUsers(0);
            }
        });

        try {
            $this->postJson('actions/hiccup/erase/clean-up')
                ->assertOk()
                ->assertJson(['success' => true, 'outcome' => 'partial', 'users' => 1, 'left' => 1, 'message' => 'Partly erased. Erased the remaining data of 1 deleted user: removed 1 user association and erased 0 retained occurrence records. 1 deleted user was not reached in time. Press Erase remaining data again.']);
        } finally {
            $plugin->set('retention', $original);
        }
    });

    it('answers that a clean-up is already running while another holds the lock, and changes nothing', function() {
        $this->actingAs(UserFactory::factory()->admin(true)->create());
        $error = deletedUsersTestError(1);
        deletedUsersTestWithoutForeignKeys(fn() => deletedUsersTestRow($error, DELETED_USERS_TEST_ORPHAN + 1));
        $mutex = deletedUsersTestHeldMutex([Retention::CLEAN_UP_LOCK]);

        try {
            expect(Hiccup::getInstance()->getRetention()->cleanUpLeftoverUsers())->toBeNull();

            $this->postJson('actions/hiccup/erase/clean-up')
                ->assertStatus(400)
                ->assertJson(['success' => false, 'running' => true, 'outcome' => 'failed', 'message' => 'Remaining data is already being erased. Try again once that has finished.']);
        } finally {
            deletedUsersTestRestoreMutex($mutex);
        }

        expect(Hiccup::getInstance()->getRetention()->getLeftoverUsers()['total'])->toBe(1)
            ->and(deletedUsersTestUserCount($error))->toBe(1);
    });

    it('skips a user restored after the ids were read, and leaves their data', function() {
        $error = deletedUsersTestError(2);
        $first = deletedUsersTestUser();
        $second = deletedUsersTestUser();

        foreach ([$first, $second] as $userId) {
            deletedUsersTestRow($error, $userId);
            deletedUsersTestOccurrence($error, $userId);
            deletedUsersTestTrash($userId);
        }

        // Someone restores the second user while the first is being erased.
        $retention = new class($second) extends Retention {
            public function __construct(private int $restore)
            {
                parent::__construct();
            }

            public function eraseUser(int $userId): array
            {
                Db::update(Table::ELEMENTS, ['dateDeleted' => null], ['id' => $this->restore]);

                return parent::eraseUser($userId);
            }
        };

        expect($retention->cleanUpLeftoverUsers())->toBe(['users' => 1, 'rows' => 1, 'occurrences' => 1, 'failed' => 0, 'left' => 0])
            ->and(array_map('intval', (new Query())->select(['userId'])->from(ErrorUserRecord::tableName())->where(['errorId' => $error])->column()))->toBe([$second])
            ->and(deletedUsersTestUserCount($error))->toBe(1);
    });

    it('leaves alone a user restored from the trash after their erase failed', function() {
        $error = deletedUsersTestError(1);
        $userId = deletedUsersTestUser();
        deletedUsersTestRow($error, $userId);
        deletedUsersTestOccurrence($error, $userId);
        $plugin = Hiccup::getInstance();
        $original = $plugin->get('retention');
        $plugin->set('retention', new class() extends Retention {
            public function eraseUser(int $userId): array
            {
                throw new RuntimeException('Erase failed');
            }
        });

        try {
            $user = User::find()->id($userId)->one();
            expect(Craft::$app->getElements()->deleteElement($user))->toBeTrue();
        } finally {
            $plugin->set('retention', $original);
        }

        expect(deletedUsersTestListed())->toHaveKey($userId);

        $trashed = User::find()->id($userId)->trashed()->one();
        expect(Craft::$app->getElements()->restoreElement($trashed))->toBeTrue()
            ->and(deletedUsersTestListed())->not->toHaveKey($userId)
            ->and((new Retention())->cleanUpLeftoverUsers())->toBe(['users' => 0, 'rows' => 0, 'occurrences' => 0, 'failed' => 0, 'left' => 0])
            ->and((int)(new Query())->from(ErrorUserRecord::tableName())->where(['userId' => $userId])->count())->toBe(1)
            ->and((int)(new Query())->from(OccurrenceRecord::tableName())->where(['userId' => $userId])->count())->toBe(1)
            ->and(deletedUsersTestUserCount($error))->toBe(1);
    });

    it('refuses a non-admin who may manage errors, and changes nothing', function() {
        $user = User::find()->id(deletedUsersTestUser())->one();
        $this->grants[$user->id] = ['accessCp', 'accessPlugin-hiccup', 'utility:' . ErasePersonalData::id(), ErrorsController::PERMISSION_VIEW, ErrorsController::PERMISSION_MANAGE];
        $this->actingAs($user);
        $error = deletedUsersTestError(1);
        deletedUsersTestWithoutForeignKeys(fn() => deletedUsersTestRow($error, DELETED_USERS_TEST_ORPHAN + 1));

        expect(fn() => $this->post('actions/hiccup/erase/clean-up'))->toThrow(ForbiddenHttpException::class)
            ->and(Hiccup::getInstance()->getRetention()->getLeftoverUsers()['total'])->toBe(1);
    });

    it('refuses a GET request', function() {
        $this->actingAs(UserFactory::factory()->admin(true)->create());

        expect(fn() => $this->get('actions/hiccup/erase/clean-up'))->toThrow(MethodNotAllowedHttpException::class);
    });

    it('says the data was removed since the page loaded when nothing is left to erase', function() {
        $this->actingAs(UserFactory::factory()->admin(true)->create());

        $this->postJson('actions/hiccup/erase/clean-up')
            ->assertOk()
            ->assertJson(['success' => true, 'nothingLeft' => true, 'users' => 0, 'message' => 'No remaining data was left to erase. It was removed since the page was loaded.']);
    });

    it('reports a partial failure, naming how many could not be erased', function() {
        $this->actingAs(UserFactory::factory()->admin(true)->create());
        $error = deletedUsersTestError(2);
        deletedUsersTestWithoutForeignKeys(function() use ($error) {
            deletedUsersTestRow($error, DELETED_USERS_TEST_ORPHAN + 1);
            deletedUsersTestRow($error, DELETED_USERS_TEST_ORPHAN + 2);
        });
        $plugin = Hiccup::getInstance();
        $original = $plugin->get('retention');
        $plugin->set('retention', new class() extends Retention {
            public function eraseUser(int $userId): array
            {
                if ($userId === DELETED_USERS_TEST_ORPHAN + 2) {
                    throw new RuntimeException('Erase failed');
                }

                return parent::eraseUser($userId);
            }
        });

        try {
            $this->postJson('actions/hiccup/erase/clean-up')
                ->assertStatus(400)
                ->assertJson(['success' => false, 'outcome' => 'partial', 'users' => 1, 'failed' => 1, 'message' => 'Partly erased. Erased the remaining data of 1 deleted user: removed 1 user association and erased 0 retained occurrence records. Could not erase 1 deleted user; nothing was changed for them. Check the logs, then try again.']);
        } finally {
            $plugin->set('retention', $original);
        }

        expect(array_column(Hiccup::getInstance()->getRetention()->getLeftoverUsers()['users'], 'id'))->toBe([DELETED_USERS_TEST_ORPHAN + 2]);
    });

    it('gives a completed, a partial and a failed clean-up each a message of its own, matching its log entry', function() {
        $this->actingAs(UserFactory::factory()->admin(true)->create());
        $error = deletedUsersTestError(3);
        deletedUsersTestWithoutForeignKeys(function() use ($error) {
            for ($i = 1; $i <= 3; $i++) {
                deletedUsersTestRow($error, DELETED_USERS_TEST_ORPHAN + $i);
            }
        });
        $plugin = Hiccup::getInstance();
        $original = $plugin->get('retention');
        $failing = new class() extends Retention {
            public array $fail = [];

            public function eraseUser(int $userId): array
            {
                if (in_array($userId, $this->fail, true)) {
                    throw new RuntimeException('Erase failed');
                }

                return parent::eraseUser($userId);
            }
        };
        $plugin->set('retention', $failing);

        try {
            $failing->fail = [DELETED_USERS_TEST_ORPHAN + 1, DELETED_USERS_TEST_ORPHAN + 2, DELETED_USERS_TEST_ORPHAN + 3];
            $failed = $this->postJson('actions/hiccup/erase/clean-up')->assertStatus(400)->json();
            $failing->fail = [DELETED_USERS_TEST_ORPHAN + 3];
            $partial = $this->postJson('actions/hiccup/erase/clean-up')->assertStatus(400)->json();
            $failing->fail = [];
            $completed = $this->postJson('actions/hiccup/erase/clean-up')->assertOk()->json();
        } finally {
            $plugin->set('retention', $original);
        }

        $logged = (new Query())->select(['outcome'])->from(ErasureLog::TABLE)->orderBy(['id' => SORT_ASC])->column();

        expect([$failed['outcome'], $partial['outcome'], $completed['outcome']])->toBe(['failed', 'partial', 'completed'])
            ->and($logged)->toBe(['failed', 'partial', 'completed'])
            ->and($failed['message'])->toBe('Could not erase the remaining data of 3 deleted users. Nothing was changed. Check the logs, then try again.')
            ->and($partial['message'])->toStartWith('Partly erased. Erased the remaining data of 2 deleted users: removed 2 user associations')
            ->and($completed['message'])->toBe('Erased the remaining data of 1 deleted user: removed 1 user association and erased 0 retained occurrence records.')
            ->and(array_unique([$failed['message'], $partial['message'], $completed['message']]))->toHaveCount(3)
            ->and(deletedUsersTestUserCount($error))->toBe(0);
    });

    it('answers a form post that only ran out of time with a notice, not a success or an error', function() {
        $this->actingAs(UserFactory::factory()->admin(true)->create());
        $error = deletedUsersTestError(2);
        deletedUsersTestWithoutForeignKeys(function() use ($error) {
            deletedUsersTestRow($error, DELETED_USERS_TEST_ORPHAN + 1);
            deletedUsersTestRow($error, DELETED_USERS_TEST_ORPHAN + 2);
        });
        $plugin = Hiccup::getInstance();
        $original = $plugin->get('retention');
        $plugin->set('retention', new class() extends Retention {
            public function cleanUpLeftoverUsers(float $seconds = self::CLEAN_UP_SECONDS): ?array
            {
                return parent::cleanUpLeftoverUsers(0);
            }
        });

        // The test session outlives each request, so an earlier test's flash is cleared first.
        Craft::$app->getSession()->removeAllFlashes();

        try {
            $this->post('actions/hiccup/erase/clean-up', [
                'redirect' => Craft::$app->getSecurity()->hashData('utilities/' . ErasePersonalData::id()),
            ])->assertRedirect();
        } finally {
            $plugin->set('retention', $original);
        }

        $flashes = Craft::$app->getSession()->getAllFlashes();

        expect(Json::encode($flashes))->toContain('1 deleted user was not reached in time.')
            ->and(array_keys($flashes))->toBe(['notice']);
    });
});

describe('The deleted users section of the utility', function() {
    it('shows one short line when no deleted user has data left', function() {
        Craft::$app->getUser()->setIdentity(UserFactory::factory()->admin(true)->create());

        try {
            $html = deletedUsersTestUtility();
        } finally {
            Craft::$app->getUser()->setIdentity(null);
        }

        expect(occurrencesTestXpath($html, '//p[@data-hc-leftovers-none]'))->toBe(['No remaining data found.'])
            ->and(occurrencesTestXpath($html, '//h2[@id="hc-leftovers-heading"]'))->toBe(['Remaining data from deleted users'])
            ->and($html)->not->toContain('data-hc-leftovers>')
            ->and($html)->not->toContain('data-hc-leftovers-table')
            ->and($html)->not->toContain('hiccup/erase/clean-up');
    });

    it('lists the deleted users with their counts, and an Erase remaining data button whose confirmation says what goes', function() {
        Craft::$app->getUser()->setIdentity(UserFactory::factory()->admin(true)->create());
        $error = deletedUsersTestError(2);
        $trashed = deletedUsersTestUser();
        deletedUsersTestRow($error, $trashed);
        deletedUsersTestOccurrence($error, $trashed);
        deletedUsersTestTrash($trashed);
        $failed = deletedUsersTestUser();
        deletedUsersTestRow($error, $failed);
        deletedUsersTestOccurrence($error, $failed);
        deletedUsersTestFailedErase($failed);

        try {
            $html = deletedUsersTestUtility();
        } finally {
            Craft::$app->getUser()->setIdentity(null);
        }

        $rows = occurrencesTestXpath($html, '//tr[@data-hc-leftover]');
        $confirm = occurrencesTestXpath($html, '//template[@data-hc-confirm="cleanup"]')[0] ?? '';

        // The failed erase's error is remembered in its pending row, so it counts once with the trashed user's.
        expect(occurrencesTestXpath($html, '//p[@data-hc-leftovers-summary]'))->toBe(['2 deleted users have remaining Hiccup data. Between them they have 1 associated issue and 2 retained occurrence records. Remaining data can be left when an account was deleted while Hiccup was disabled, or when an earlier clean-up did not complete.'])
            ->and($html)->not->toContain('data-hc-leftovers-none')
            ->and($rows)->toBe([
                $trashed . ' In the trash 1 1',
                $failed . ' Deleted (earlier erase did not finish) 1 1',
            ])
            // Craft's own status dots, as its plugin index draws them.
            ->and(occurrencesTestAttr($html, '//tr[@data-hc-leftover="' . $trashed . '"]//span[contains(@class, "status")]', 'class'))->toBe(['status off'])
            ->and(occurrencesTestAttr($html, '//tr[@data-hc-leftover="' . $failed . '"]//span[contains(@class, "status")]', 'class'))->toBe(['status disabled'])
            ->and(occurrencesTestXpath($html, '//table[@data-hc-leftovers-table]//thead//th'))->toBe(['User ID', 'Account status', 'Associated issues', 'Retained occurrence details'])
            ->and(occurrencesTestAttr($html, '//table[@data-hc-leftovers-table]', 'aria-labelledby'))->toBe(['hc-leftovers-heading'])
            ->and(occurrencesTestAttr($html, '//table[@data-hc-leftovers-table]', 'class'))->toBe(['data fullwidth'])
            ->and(occurrencesTestXpath($html, '//p[@data-hc-leftovers-key]'))->toBe(['User associations are removed from issues. The issues themselves are retained. Retained occurrence details are stored records of single requests, and are erased in full.'])
            ->and(occurrencesTestXpath($html, '//button[@data-hc-cleanup]'))->toBe(['Erase remaining data'])
            ->and(occurrencesTestAttr($html, '//button[@data-hc-cleanup]', 'type'))->toBe(['submit'])
            ->and(occurrencesTestAttr($html, '//form[@data-hc-leftovers]//input[@name="action"]', 'value'))->toBe(['hiccup/erase/clean-up'])
            ->and(occurrencesTestXpath($html, '//form[@data-hc-leftovers]//input[@name="redirect"]'))->toHaveCount(1)
            // The confirmation names the users and states each consequence, with the counts the page shows.
            ->and($confirm)->toContain("This erases what Hiccup holds for 2 deleted users. User IDs: $trashed, $failed.")
            ->and(occurrencesTestXpath($html, '//template[@data-hc-confirm="cleanup"]//ul[@data-hc-confirm-points]/li'))->toHaveCount(4)
            ->and($html)->toContain('<li>Remove the users’ associations with 1 issue.</li>')
            ->and($html)->toContain('<li>Permanently erase 2 retained occurrence records.</li>')
            ->and($html)->toContain('<li data-hc-confirm-accounts>Preserve the underlying Craft user accounts: an account in the trash stays there.</li>')
            ->and($html)->toContain('<li>Preserve unrelated diagnostic records.</li>')
            ->and($confirm)->toContain('These records are removed outright, not anonymised')
            ->and($confirm)->toContain('The issues themselves stay, with their totals.')
            ->and($confirm)->toContain('This action cannot be undone.')
            ->and($html)->toContain('One account is in the trash and may still be restored. Erasing their Hiccup history is permanent: it won’t come back if the account is restored later.')
            ->and($html)->toContain('<p data-hc-confirm-trashed>One account is in the trash and may still be restored. Erasing their Hiccup history is permanent: it won’t come back if the account is restored later.</p>')
            ->and($html)->not->toContain('data-hc-leftovers-more');
    });

    it('leaves out the trash warning when every listed user is deleted for good', function() {
        Craft::$app->getUser()->setIdentity(UserFactory::factory()->admin(true)->create());
        $error = deletedUsersTestError(1);
        deletedUsersTestWithoutForeignKeys(fn() => deletedUsersTestRow($error, DELETED_USERS_TEST_ORPHAN + 1));

        try {
            $html = deletedUsersTestUtility();
        } finally {
            Craft::$app->getUser()->setIdentity(null);
        }

        expect(occurrencesTestXpath($html, '//p[@data-hc-leftovers-summary]'))->toBe(['1 deleted user has remaining Hiccup data. They have 1 associated issue and 0 retained occurrence records. Remaining data can be left when an account was deleted while Hiccup was disabled, or when an earlier clean-up did not complete.'])
            ->and(occurrencesTestXpath($html, '//tr[@data-hc-leftover]'))->toBe([(DELETED_USERS_TEST_ORPHAN + 1) . ' Deleted 1 0'])
            ->and($html)->not->toContain('data-hc-leftovers-trashed')
            ->and($html)->not->toContain('data-hc-confirm-trashed')
            ->and($html)->not->toContain('data-hc-confirm-accounts')
            ->and(occurrencesTestXpath($html, '//template[@data-hc-confirm="cleanup"]//ul[@data-hc-confirm-points]/li'))->toHaveCount(3)
            ->and($html)->toContain('<li>Remove the user’s association with 1 issue.</li>')
            ->and($html)->toContain('<li>Permanently erase 0 retained occurrence records.</li>')
            ->and($html)->toContain('<li>Preserve unrelated diagnostic records.</li>')
            ->and(occurrencesTestXpath($html, '//template[@data-hc-confirm="cleanup"]')[0] ?? '')->toContain('This erases what Hiccup holds for one deleted user.');
    });

    it('says how many more there are past the listed ones', function() {
        Craft::$app->getUser()->setIdentity(UserFactory::factory()->admin(true)->create());
        $error = deletedUsersTestError();
        deletedUsersTestWithoutForeignKeys(function() use ($error) {
            for ($i = 1; $i <= Retention::LEFTOVER_LIST_LIMIT + 2; $i++) {
                deletedUsersTestRow($error, DELETED_USERS_TEST_ORPHAN + $i);
            }
        });

        try {
            $html = deletedUsersTestUtility();
        } finally {
            Craft::$app->getUser()->setIdentity(null);
        }

        expect(occurrencesTestXpath($html, '//tr[@data-hc-leftover]'))->toHaveCount(Retention::LEFTOVER_LIST_LIMIT)
            ->and(occurrencesTestXpath($html, '//p[@data-hc-leftovers-summary]'))->toBe(['52 deleted users have remaining Hiccup data. The 50 listed below have 1 associated issue and 0 retained occurrence records. Remaining data can be left when an account was deleted while Hiccup was disabled, or when an earlier clean-up did not complete.'])
            ->and(occurrencesTestXpath($html, '//p[@data-hc-leftovers-more]'))->toBe(['And 2 more, erased along with these.'])
            ->and(occurrencesTestXpath($html, '//template[@data-hc-confirm="cleanup"]')[0] ?? '')->toContain('and 2 more.')
            // Past the listed users the counts say whose they are.
            ->and(occurrencesTestXpath($html, '//template[@data-hc-confirm="cleanup"]//ul[@data-hc-confirm-points]/li'))->toHaveCount(3)
            ->and($html)->toContain('<li>Remove the users’ associations with their issues. The 50 listed are associated with 1 issue.</li>')
            ->and($html)->toContain('<li>Permanently erase their retained occurrence records. The 50 listed have 0 records.</li>');
    });

    it('is not shown to a non-admin who may manage errors', function() {
        $user = User::find()->id(deletedUsersTestUser())->one();
        $this->grants[$user->id] = ['accessCp', ErrorsController::PERMISSION_VIEW, ErrorsController::PERMISSION_MANAGE];
        $error = deletedUsersTestError(1);
        deletedUsersTestWithoutForeignKeys(fn() => deletedUsersTestRow($error, DELETED_USERS_TEST_ORPHAN + 1));
        Craft::$app->getUser()->setIdentity($user);

        try {
            $html = deletedUsersTestUtility();
        } finally {
            Craft::$app->getUser()->setIdentity(null);
        }

        expect($html)->not->toContain('Remaining data from deleted users')
            ->and($html)->not->toContain('hiccup/erase/clean-up')
            ->and($html)->toContain('data-hc-erase-denied');
    });
});
