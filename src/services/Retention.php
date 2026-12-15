<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

namespace johnhenry\hiccup\services;

use Carbon\CarbonImmutable;
use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\db\Table;
use craft\helpers\Db;
use craft\helpers\Json;
use johnhenry\hiccup\helpers\ExceptionLogText;
use johnhenry\hiccup\Hiccup;
use johnhenry\hiccup\models\SettingsModel;
use johnhenry\hiccup\records\ErrorDayRecord;
use johnhenry\hiccup\records\ErrorRecord;
use johnhenry\hiccup\records\ErrorTagRecord;
use johnhenry\hiccup\records\ErrorUserRecord;
use johnhenry\hiccup\records\OccurrenceRecord;
use johnhenry\hiccup\storage\DbErrorStore;
use johnhenry\hiccupcore\Redactor;
use johnhenry\hiccupcore\Status;
use PDOException;
use Throwable;
use yii\base\Exception;
use yii\base\InvalidArgumentException;
use yii\db\Exception as DbException;
use yii\db\Expression;
use yii\validators\EmailValidator;

/**
 * Deletes what is older than the retention period, erases deleted users, and cleans up personal data left behind.
 *
 * Three things go: resolved errors last seen before the cut-off, day counts
 * for days before it, and stored occurrences that happened before it. An
 * affected-user row whose user last hit the error before it loses its
 * details but stays as a stub of the error, the user, when they first hit
 * it and how many times, so a returning user is not counted twice; only
 * erasure and deleting the user remove it. Unresolved and snoozed errors are
 * kept, along with their totals, which hold no personal data. A deleted
 * error takes its day counts, users, tags, activity and occurrences with it,
 * since each of those tables has a cascading foreign key to the errors
 * table. Per-hour counts have a short life of their own, kept for
 * `HOURS_KEPT` hours whatever the retention period.
 *
 * Each erasure operation, whoever starts it, adds one entry to the erasure
 * log through `ErasureLog::record()`: a single erase inside its own
 * transaction, so the two commit or roll back together, and a run over many
 * users once the run ends, counting the erases that committed. A failure is
 * recorded after the rollback, with a reason and no message.
 *
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */
class Retention extends Component
{
    // =========================================================================
    // Const Properties
    // =========================================================================

    /**
     * @var int How many rows one delete statement removes.
     *
     * Kept small because a deleted error cascades to its own user, day, tag
     * and activity rows, so one batch can touch many times this number.
     */
    public const BATCH_SIZE = 100;

    /**
     * @var int How many candidate rows one pass of an email address search reads.
     */
    public const EMAIL_SCAN_BATCH_SIZE = 500;

    /**
     * @var string The table holding the ids remembered for deleted users until their erase succeeds.
     */
    public const PENDING_TABLE = '{{%hiccup_erase_pending}}';

    /**
     * @var int How many days a pending erase row is kept when retention is switched off.
     */
    public const PENDING_FALLBACK_DAYS = 30;

    /**
     * @var int How many deleted users with residual data the Hiccup Personal Data utility lists.
     */
    public const LEFTOVER_LIST_LIMIT = 50;

    /**
     * @var int How many ids one `IN` list holds when a query looks rows up by a list of ids.
     */
    public const ID_BATCH_SIZE = 1000;

    /**
     * @var string The mutex name prefix for erasing one user; the user id follows it.
     */
    public const ERASE_USER_LOCK = 'hiccup:erase-user:';

    /**
     * @var int How many seconds an erase waits for another erase of the same user to finish.
     */
    public const ERASE_USER_LOCK_TIMEOUT = 10;

    /**
     * @var int The code of the exception `eraseUser()` throws when another erase of the same user holds the lock.
     */
    public const ERASE_USER_LOCKED_CODE = 409;

    /**
     * @var string The mutex name for cleaning up deleted users.
     */
    public const CLEAN_UP_LOCK = 'hiccup:clean-up-leftover-users';

    /**
     * @var int How many seconds one clean-up of deleted users runs before it stops and says how many are left.
     */
    public const CLEAN_UP_SECONDS = 20;

    /**
     * @var int How many hours of per-hour counts are kept.
     */
    public const HOURS_KEPT = Inbox::HOURLY_MAX_AGE_HOURS + 1;

    /**
     * @var string What an error row's message or URL is replaced with when it holds an erased address.
     */
    public const ERASED = '[erased]';

    // =========================================================================
    // Private Properties
    // =========================================================================

    /**
     * @var array<int, int[]> Error ids remembered per user id in this process, used when the pending table could not be written.
     */
    private array $_pendingErrorIds = [];

    /**
     * @var array<int, int[]> Occurrence ids remembered per user id in this process, used when the pending table could not be written.
     */
    private array $_pendingOccurrenceIds = [];

    // =========================================================================
    // Public Methods
    // =========================================================================

    /**
     * Deletes everything past the retention period, one batch at a time.
     *
     * Occurrences beyond the `occurrencesPerError` cap go first, and count in
     * `occurrences`. Pending erase rows older than the cut-off, or older than
     * 30 days when retention is switched off, are erased as
     * [[purgePending()]] describes, and users in Craft's trash with data left
     * are erased by [[eraseTrashedLeftovers()]]; neither is counted. `users`
     * counts the affected-user rows stripped to stubs. The erasure log is
     * pruned by its own setting, `erasureLogDays`, not this one.
     *
     * @return array{errors: int, days: int, users: int, occurrences: int} How many rows of each kind were deleted or stripped.
     * @throws DbException If a write fails.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function purge(): array
    {
        $totals = ['errors' => 0, 'days' => 0, 'users' => 0, 'occurrences' => $this->trimToCap()];

        do {
            $batch = $this->purgeBatch();

            foreach ($batch as $kind => $count) {
                $totals[$kind] += $count;
            }
        } while (self::isFullBatch($batch));

        $this->purgePending();
        $this->eraseTrashedLeftovers();
        $this->pruneHours();
        Hiccup::getInstance()->getErasureLog()->prune();

        if (array_sum($totals) > 0) {
            Craft::info(sprintf(
                'Retention deleted %d error(s), %d day count(s) and %d occurrence(s), and let go of the details of %d user row(s).',
                $totals['errors'],
                $totals['days'],
                $totals['occurrences'],
                $totals['users'],
            ), 'hiccup');
        }

        return $totals;
    }

    /**
     * Deletes one batch of each kind of expired row, and strips one batch of expired affected-user rows to stubs.
     *
     * Errors go first, so their cascaded rows are not deleted twice over.
     * When `retentionDays` is below one, which validation refuses but a
     * config file override can still set, nothing expires by age, since a
     * cut-off of now would empty the inbox. The `occurrencesPerError` cap is
     * not enforced here: [[trimToCap()]] does that once per run.
     *
     * @return array{errors: int, days: int, users: int, occurrences: int} How many rows of each kind were deleted or stripped.
     * @throws DbException If a write fails.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function purgeBatch(): array
    {
        $cutoff = $this->getCutoff();

        if ($cutoff === null) {
            return ['errors' => 0, 'days' => 0, 'users' => 0, 'occurrences' => 0];
        }

        return [
            'errors' => $this->_deleteResolvedErrors($cutoff),
            'days' => $this->_deleteDays($cutoff),
            'users' => $this->_stubUsers($cutoff),
            'occurrences' => $this->_deleteOccurrences($cutoff),
        ];
    }

    /**
     * Deletes the occurrences beyond the newest `occurrencesPerError` of every error that holds more.
     *
     * Recording trims an error as each new occurrence is stored, so this
     * catches errors that stopped happening after the setting was lowered.
     * It runs whether or not retention is switched on. Errors are read a
     * batch at a time, and a batch of fewer than `BATCH_SIZE` is the last.
     *
     * @return int How many occurrences were deleted.
     * @throws DbException If a read or delete fails.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public function trimToCap(): int
    {
        /** @var SettingsModel $settings */
        $settings = Hiccup::getInstance()->getSettings();
        $cap = max(1, min(500, $settings->occurrencesPerError));
        $deleted = 0;

        do {
            $errorIds = (new Query())
                ->select(['errorId'])
                ->from(OccurrenceRecord::tableName())
                ->groupBy(['errorId'])
                ->having(['>', 'COUNT(*)', $cap])
                ->orderBy(['errorId' => SORT_ASC])
                ->limit(self::BATCH_SIZE)
                ->column();

            foreach ($errorIds as $errorId) {
                $deleted += DbErrorStore::keepNewestOccurrences((int)$errorId, $cap);
            }
        } while (count($errorIds) === self::BATCH_SIZE);

        return $deleted;
    }

    /**
     * Remembers which errors and occurrences a user is on, ahead of the user being deleted.
     *
     * A hard delete cascades the user's rows away, and clears the user on
     * their occurrences, before the delete event fires, so both can only be
     * read beforehand. The ids are written to the pending erase table, which
     * holds them until an erase of that user succeeds, so a failed erase can
     * be run again later, from another process and after a cache clear, with
     * `hiccup/users/erase`. They are also kept in memory, for when the
     * table cannot be written. A row left behind by a cancelled delete is
     * harmless: it names only errors the user still has a row on, which an
     * erase counts once whether it finds them by the row or the remembered
     * id, and the occurrence ids are only deleted while they still belong to
     * the user or to nobody.
     *
     * @param int $userId The user id.
     * @return void
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function rememberUserErrors(int $userId): void
    {
        $this->_pendingErrorIds[$userId] = array_map('intval', (new Query())
            ->select(['errorId'])
            ->from(ErrorUserRecord::tableName())
            ->where(['userId' => $userId])
            ->column());

        $this->_pendingOccurrenceIds[$userId] = array_map('intval', (new Query())
            ->select(['id'])
            ->from(OccurrenceRecord::tableName())
            ->where(['userId' => $userId])
            ->column());

        try {
            Db::delete(self::PENDING_TABLE, ['userId' => $userId]);
            Db::insert(self::PENDING_TABLE, [
                'userId' => $userId,
                'errorIds' => Json::encode($this->_pendingErrorIds[$userId]),
                'occurrenceIds' => Json::encode($this->_pendingOccurrenceIds[$userId]),
                'dateCreated' => Db::prepareDateForDb(CarbonImmutable::now('UTC')),
            ]);
        } catch (Throwable $e) {
            Craft::warning(sprintf('Could not keep the ids of user %d for erasure: %s', $userId, ExceptionLogText::describe($e)), 'hiccup');
        }
    }

    /**
     * Deletes a user's affected-user rows, stubs included, and stored occurrences, and lowers the user count of each error they were on by one.
     *
     * The errors lowered are those the user has a row on now plus any
     * remembered by `rememberUserErrors()`, each once and never below zero.
     * `userCount` counts every signed-in user ever recorded, so it is lowered
     * rather than recounted from the rows left. Totals and every other column
     * of the errors are left alone. The occurrences deleted are the user's
     * own plus any remembered ones whose user has since been cleared. The
     * remembered ids are let go only once the erase has succeeded. Erasing a
     * user that does not exist, or has no rows, deletes only what was
     * remembered for that id, if anything. The writes run in a nested
     * transaction, so a failure rolls back to a savepoint.
     *
     * Two erases of one user never overlap: each holds the
     * `hiccup:erase-user:{id}` mutex, which Craft keeps until the outermost
     * transaction ends, and reads the remembered ids only once it has the
     * lock. An erase that follows another finds nothing left and lowers no
     * count. One that cannot get the lock within `ERASE_USER_LOCK_TIMEOUT`
     * seconds changes nothing and throws, with the code
     * `ERASE_USER_LOCKED_CODE`.
     *
     * This records nothing in the erasure log: the operations that call it
     * do. `errors` counts the errors still stored that the user was linked
     * to, by a row, a remembered id or a deleted occurrence.
     *
     * @param int $userId The user id.
     * @return array{users: int, occurrences: int, errors: int} How many affected-user rows and occurrences were deleted, and how many errors were touched.
     * @throws Exception If another erase of the same user holds the lock; it is logged first.
     * @throws Throwable If a write fails; it is logged first, with the exception class only.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function eraseUser(int $userId): array
    {
        $mutex = Craft::$app->getMutex();
        $lock = self::ERASE_USER_LOCK . $userId;

        if (!$mutex->acquire($lock, self::ERASE_USER_LOCK_TIMEOUT)) {
            $message = sprintf('Could not erase user %d: another erase of the same user is still running.', $userId);
            Craft::error($message, 'hiccup');

            throw new Exception($message, self::ERASE_USER_LOCKED_CODE);
        }

        try {
            [$deleted, $occurrences, $errors] = Craft::$app->getDb()->transaction(function() use ($userId): array {
                $stored = $this->_storedPending($userId);
                $remembered = $this->_pendingErrorIds[$userId] ?? $stored['errors'];
                $rememberedOccurrences = $this->_pendingOccurrenceIds[$userId] ?? $stored['occurrences'];

                $errorIds = array_map('intval', (new Query())
                    ->select(['errorId'])
                    ->from(ErrorUserRecord::tableName())
                    ->where(['userId' => $userId])
                    ->column());
                $occurrenceErrorIds = array_map('intval', (new Query())
                    ->select(['errorId'])
                    ->distinct()
                    ->from(OccurrenceRecord::tableName())
                    ->where(['userId' => $userId])
                    ->column());

                $deleted = Db::delete(ErrorUserRecord::tableName(), ['userId' => $userId]);
                $occurrences = Db::delete(OccurrenceRecord::tableName(), ['userId' => $userId]);

                foreach (array_chunk($rememberedOccurrences, self::BATCH_SIZE) as $chunk) {
                    array_push($occurrenceErrorIds, ...array_map('intval', (new Query())
                        ->select(['errorId'])
                        ->distinct()
                        ->from(OccurrenceRecord::tableName())
                        ->where(['id' => $chunk, 'userId' => null])
                        ->column()));
                    $occurrences += Db::delete(OccurrenceRecord::tableName(), ['id' => $chunk, 'userId' => null]);
                }

                foreach (array_chunk(array_values(array_unique([...$errorIds, ...$remembered])), self::BATCH_SIZE) as $chunk) {
                    Db::update(ErrorRecord::tableName(), [
                        'userCount' => new Expression('GREATEST([[userCount]] - 1, 0)'),
                    ], ['id' => $chunk], [], false);
                }

                $errors = 0;

                foreach (array_chunk(array_values(array_unique([...$errorIds, ...$remembered, ...$occurrenceErrorIds])), self::ID_BATCH_SIZE) as $chunk) {
                    $errors += (int)(new Query())->from(ErrorRecord::tableName())->where(['id' => $chunk])->count('*');
                }

                Db::delete(self::PENDING_TABLE, ['userId' => $userId]);

                return [$deleted, $occurrences, $errors];
            });
        } catch (Throwable $e) {
            Craft::error(sprintf('Could not erase user %d: %s (code %s).', $userId, $e::class, (string)$e->getCode()), 'hiccup');

            throw $e;
        } finally {
            $mutex->release($lock);
        }

        unset($this->_pendingErrorIds[$userId], $this->_pendingOccurrenceIds[$userId]);

        if ($deleted > 0 || $occurrences > 0) {
            Craft::info(sprintf('Erased %d affected-user row(s) and %d occurrence(s) for one user.', $deleted, $occurrences), 'hiccup');
        }

        return ['users' => $deleted, 'occurrences' => $occurrences, 'errors' => $errors];
    }

    /**
     * Erases one user's data, as `eraseUser()` does, on request from the console or elsewhere, and records it in the erasure log.
     *
     * Works for a user who still exists, is in the trash or is gone. The log
     * entry is written in the erase's transaction; a failure is recorded
     * after the rollback and thrown again.
     *
     * @param int $userId The user id.
     * @param string $initiatedBy Who started it, one of the `ErasureLog::INITIATED_*` constants.
     * @return array{users: int, occurrences: int, errors: int} As `eraseUser()` returns.
     * @throws Exception If another erase of the same user holds the lock.
     * @throws Throwable If a write fails.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public function eraseUserOnRequest(int $userId, string $initiatedBy = ErasureLog::INITIATED_CONSOLE): array
    {
        return $this->_eraseOneUser($userId, ErasureLog::OPERATION_USER, $initiatedBy);
    }

    /**
     * Erases the data of a user who has just been deleted in Craft, as `eraseUser()` does, and records it in the erasure log.
     *
     * The entry is the system's, added to the day's entry for deleted users,
     * so a bulk delete gives one entry and no entry carries the time of one
     * deletion. It is written in the erase's transaction, which sits inside
     * Craft's own delete transaction: if Craft rolls the deletion back, the
     * erase and the entry go with it.
     *
     * @param int $userId The user id.
     * @return array{users: int, occurrences: int, errors: int} As `eraseUser()` returns.
     * @throws Exception If another erase of the same user holds the lock.
     * @throws Throwable If a write fails.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public function eraseDeletedUser(int $userId): array
    {
        return $this->_eraseOneUser($userId, ErasureLog::OPERATION_DELETED_USER, ErasureLog::INITIATED_SYSTEM);
    }

    /**
     * Lists the user ids Hiccup holds data for that have no user in Craft, with how much each has.
     *
     * An id counts when it has an affected-user row (stubs included), a
     * stored occurrence or a pending erase row, and no user exists with it
     * or the user is in the trash, matching the erase that runs when a user
     * is trashed. That covers an erase that failed on delete, a user deleted
     * while the plugin was disabled, and rows left behind by a user removed
     * from the database directly. The ids and their total come from one
     * query, lowest first, and the counts for the listed ids from one query
     * per table. `rows` counts a user's affected-user rows; `errors` counts
     * the errors the user is still linked to, by a row or by the ids a
     * pending row remembers, which are the errors an erase lowers the user
     * count of. `occurrences` includes the occurrences remembered in a
     * pending row whose user has since been cleared, which an erase deletes
     * too. The top-level `errors` and `occurrences` add up the listed users
     * only, each error once.
     *
     * @param int $limit How many ids to list.
     * @return array{total: int, errors: int, occurrences: int, users: list<array{id: int, trashed: bool, rows: int, errors: int, occurrences: int, pending: bool}>} How many ids there are in all, the errors and occurrences of the listed ones, and the first `$limit` of them.
     * @throws DbException If a query fails.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public function getLeftoverUsers(int $limit = self::LEFTOVER_LIST_LIMIT): array
    {
        $found = $this->_leftoverQuery()
            ->select([
                'userId' => 'l.userId',
                'trashed' => 'l.trashed',
                'total' => new Expression('COUNT(*) OVER ()'),
            ])
            ->orderBy(['l.userId' => SORT_ASC])
            ->limit(max(1, $limit))
            ->all();

        if ($found === []) {
            return ['total' => 0, 'errors' => 0, 'occurrences' => 0, 'users' => []];
        }

        $ids = array_map(static fn(array $row) => (int)$row['userId'], $found);
        $counts = $this->_leftoverCounts($ids);
        $users = [];

        foreach ($found as $row) {
            $id = (int)$row['userId'];
            $users[] = [
                'id' => $id,
                'trashed' => (int)$row['trashed'] === 1,
                'rows' => $counts['rows'][$id] ?? 0,
                'errors' => count($counts['errorIds'][$id] ?? []),
                'occurrences' => $counts['occurrences'][$id] ?? 0,
                'pending' => in_array($id, $counts['pending'], true),
            ];
        }

        return [
            'total' => (int)$found[0]['total'],
            'errors' => count(array_unique(array_merge([], ...array_values($counts['errorIds'])))),
            'occurrences' => array_sum(array_column($users, 'occurrences')),
            'users' => $users,
        ];
    }

    /**
     * Counts what Hiccup holds for some user ids: the errors each is linked to and their stored occurrences.
     *
     * Counted as `getLeftoverUsers()` counts them, whether or not the users
     * still exist. An id Hiccup holds nothing for gets zeros.
     *
     * @param int[] $ids The user ids.
     * @return array<int, array{errors: int, occurrences: int}> The counts by user id.
     * @throws DbException If a query fails.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public function getUserDataCounts(array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        $counts = $this->_leftoverCounts($ids);
        $result = [];

        foreach ($ids as $id) {
            $result[$id] = [
                'errors' => count($counts['errorIds'][$id] ?? []),
                'occurrences' => $counts['occurrences'][$id] ?? 0,
            ];
        }

        return $result;
    }

    /**
     * Erases what Hiccup holds for a user who still exists and has an email address, as `eraseUser()` does, and keeps the account.
     *
     * The user must still exist, not in the trash, with that address, as
     * the search by email address found them; otherwise nothing changes and
     * null comes back. A user deleted since the search was erased by the
     * deletion. The lookup runs with query logging off, as the search does.
     * A successful erase is logged with its counts and neither the user nor
     * the address; a failure names the user id, so the erase can be finished.
     *
     * The erase is recorded in the erasure log as started by the signed-in
     * admin, or as self-initiated when the admin erases their own data. The
     * entry is written in the erase's transaction; a failure is recorded
     * after the rollback. Nothing is recorded when no such user is found.
     *
     * @param int $userId The user id.
     * @param string $email The address the user was found by.
     * @return array{users: int, occurrences: int, errors: int}|null How many affected-user rows and occurrences were deleted and errors touched, or null when no user who still exists has that id and address.
     * @throws InvalidArgumentException If the address is not valid.
     * @throws DbException If the lookup fails; logged with its class and driver code only.
     * @throws Exception If another erase of the same user holds the lock; it is logged first.
     * @throws Throwable If a write fails; it is logged first.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public function eraseLiveUser(int $userId, string $email): ?array
    {
        $email = $this->_normaliseEmail($email);
        $matches = $this->_unlogged('Could not look up the user to erase by address', fn(): bool => (new Query())
            ->from(['u' => Table::USERS])
            ->innerJoin(['e' => Table::ELEMENTS], '[[e.id]] = [[u.id]]')
            ->where(['u.id' => $userId, 'e.dateDeleted' => null, 'lower([[u.email]])' => $email])
            ->exists());

        if (!$matches) {
            return null;
        }

        $erased = $this->_eraseOneUser($userId, ErasureLog::OPERATION_USER, ErasureLog::INITIATED_ADMIN);
        Craft::info('Erased the data of a user who still exists, on request; the account was kept.', 'hiccup');

        return $erased;
    }

    /**
     * Erases every user id `getLeftoverUsers()` lists, as `eraseUser()` does, until the time runs out.
     *
     * The ids are read a batch at a time, in id order, and each is erased in
     * its own transaction. Each id is checked again just before its erase,
     * and skipped if its user has been restored since. One that fails is
     * logged by `eraseUser()`, counted and skipped, and the rest carry on.
     * Once `$seconds` have passed it stops, after at least one id, and
     * `left` says how many ids it did not reach. Only one clean-up runs at a
     * time: while another holds the `hiccup:clean-up-leftover-users` mutex,
     * this returns null at once.
     *
     * The run gets one entry in the erasure log, as started by the signed-in
     * admin, written once it ends: Completed, Partial when some ids failed or
     * were not reached, or Failed when none could be erased, another
     * clean-up was running or reading the ids failed.
     *
     * @param float $seconds How long to keep going before stopping.
     * @return array{users: int, rows: int, occurrences: int, failed: int, left: int}|null How many ids were erased, the affected-user rows and occurrences deleted, how many ids failed and how many were not reached; null when another clean-up is running.
     * @throws DbException If reading the ids fails.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public function cleanUpLeftoverUsers(float $seconds = self::CLEAN_UP_SECONDS): ?array
    {
        $mutex = Craft::$app->getMutex();
        $log = Hiccup::getInstance()->getErasureLog();

        if (!$mutex->acquire(self::CLEAN_UP_LOCK)) {
            $log->record(ErasureLog::OPERATION_RESIDUAL, ErasureLog::INITIATED_ADMIN, [], ErasureLog::REASON_LOCKED);

            return null;
        }

        $totals = ['users' => 0, 'rows' => 0, 'occurrences' => 0, 'failed' => 0, 'left' => 0];
        $errors = 0;

        try {
            $this->_cleanUpLeftoverUsers(microtime(true) + $seconds, $totals, $errors);
        } catch (Throwable $e) {
            $log->record(ErasureLog::OPERATION_RESIDUAL, ErasureLog::INITIATED_ADMIN, self::_residualCounts($totals, $errors), ErasureLog::REASON_ERROR);

            throw $e;
        } finally {
            $mutex->release(self::CLEAN_UP_LOCK);
        }

        $log->record(ErasureLog::OPERATION_RESIDUAL, ErasureLog::INITIATED_ADMIN, self::_residualCounts($totals, $errors));

        if ($totals['users'] > 0 || $totals['failed'] > 0) {
            Craft::info(sprintf(
                'Cleaned up %d deleted user(s): deleted %d affected-user row(s) and %d occurrence(s); %d failed, %d left.',
                $totals['users'],
                $totals['rows'],
                $totals['occurrences'],
                $totals['failed'],
                $totals['left'],
            ), 'hiccup');
        }

        return $totals;
    }

    /**
     * Erases the pending erase rows older than the retention period, or older than `PENDING_FALLBACK_DAYS` when retention is switched off.
     *
     * A row whose user is gone or in the trash is erased as `eraseUser()`
     * does, which lowers the user count of the errors it names and deletes
     * the row. A row whose erase fails stays, for the next run or the
     * Hiccup Personal Data utility. A row whose user still exists is left from a
     * cancelled or restored delete, and is deleted without erasing anything.
     * With retention off nothing else expires, so pending rows get a cut-off
     * of their own. Rows are read a batch at a time in id order. A table
     * that cannot be read is logged and left for the next run. The run is
     * recorded in the erasure log as the system's, added to the day's entry.
     *
     * @return void
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function purgePending(): void
    {
        $cutoff = Db::prepareDateForDb($this->getCutoff() ?? CarbonImmutable::now('UTC')->subDays(self::PENDING_FALLBACK_DAYS));
        $afterId = 0;
        $counts = [];
        $reason = null;

        try {
            do {
                $rows = (new Query())
                    ->select(['userId', 'id'])
                    ->from(self::PENDING_TABLE)
                    ->where(['<', 'dateCreated', $cutoff])
                    ->andWhere(['>', 'id', $afterId])
                    ->orderBy(['id' => SORT_ASC])
                    ->limit(self::BATCH_SIZE)
                    ->all();

                if ($rows === []) {
                    break;
                }

                $afterId = (int)end($rows)['id'];
                $userIds = array_map(static fn(array $row) => (int)$row['userId'], $rows);
                $live = $this->_liveUserIds($userIds);

                if ($live !== []) {
                    Db::delete(self::PENDING_TABLE, ['userId' => $live]);
                }

                foreach (array_diff($userIds, $live) as $userId) {
                    try {
                        self::_addUserCounts($counts, $this->eraseUser($userId));
                    } catch (Throwable) {
                        // eraseUser() logs the failure; the row stays for the next run.
                        $counts['failed'] = ($counts['failed'] ?? 0) + 1;
                    }
                }
            } while (count($rows) === self::BATCH_SIZE);
        } catch (Throwable $e) {
            Craft::warning('Could not purge stale pending erase rows: ' . $e::class, 'hiccup');
            $reason = ErasureLog::REASON_ERROR;
        }

        Hiccup::getInstance()->getErasureLog()->record(ErasureLog::OPERATION_RESIDUAL, ErasureLog::INITIATED_SYSTEM, $counts, $reason);
    }

    /**
     * Erases every user in Craft's trash that Hiccup still holds data for, as `eraseUser()` does.
     *
     * A trashed user counts as deleted, and Craft empties its trash after
     * `softDeleteDuration` without telling plugins, which would leave the
     * user's occurrences behind with no user on them. Garbage collection
     * runs this, so a user trashed while the plugin was disabled, or whose
     * erase on trash failed, is erased before that happens. The ids are read
     * a batch at a time and each is checked again just before its erase. One
     * that fails is logged by `eraseUser()` and left for the next run, and a
     * failed read is logged and ends the run. The run is recorded in the
     * erasure log as the system's, added to the day's entry.
     *
     * @return int How many users were erased.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public function eraseTrashedLeftovers(): int
    {
        $erased = 0;
        $afterId = 0;
        $counts = [];
        $reason = null;

        try {
            do {
                $ids = array_map('intval', $this->_trashedLeftoverQuery()
                    ->select(['e.id'])
                    ->andWhere(['>', 'e.id', $afterId])
                    ->orderBy(['e.id' => SORT_ASC])
                    ->limit(self::BATCH_SIZE)
                    ->column());

                foreach ($ids as $userId) {
                    $afterId = $userId;

                    if ($this->_liveUserIds([$userId]) !== []) {
                        continue;
                    }

                    try {
                        self::_addUserCounts($counts, $this->eraseUser($userId));
                        $erased++;
                    } catch (Throwable) {
                        // eraseUser() logs the failure; the user is tried again on the next run.
                        $counts['failed'] = ($counts['failed'] ?? 0) + 1;
                    }
                }
            } while (count($ids) === self::BATCH_SIZE);
        } catch (Throwable $e) {
            Craft::warning('Could not erase the trashed users with data left: ' . $e::class, 'hiccup');
            $reason = ErasureLog::REASON_ERROR;
        }

        Hiccup::getInstance()->getErasureLog()->record(ErasureLog::OPERATION_RESIDUAL, ErasureLog::INITIATED_SYSTEM, $counts, $reason);

        if ($erased > 0) {
            Craft::info(sprintf('Erased %d trashed user(s) with data left.', $erased), 'hiccup');
        }

        return $erased;
    }

    /**
     * Deletes per-hour counts older than `HOURS_KEPT` hours.
     *
     * Hour rows only feed the chart of an error at most
     * `Inbox::HOURLY_MAX_AGE_HOURS` old, plus the hour its first occurrence
     * started in, so they go whether or not retention is switched on.
     *
     * @return int How many rows were deleted.
     * @throws DbException If the delete fails.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function pruneHours(): int
    {
        $cutoff = CarbonImmutable::now('UTC')->subHours(self::HOURS_KEPT);

        return Db::delete(DbErrorStore::HOURS_TABLE, ['<', 'hour', Db::prepareDateForDb($cutoff)]);
    }

    /**
     * Previews what erasing an email address would delete or change, without changing anything.
     *
     * The address is matched, case-insensitively and as a whole address, in
     * each stored occurrence's request (URL, headers and body), URL, message,
     * tags, cause chain and context (queue job and console command included),
     * in each error row's latest message, URL, cause chain and context, in
     * each affected-user row's last URL and referrer, and in each tag value.
     * Percent-encoded forms count. The rows and occurrences of a trashed user
     * whose account has the address count too. A user who still exists with
     * the address is returned in `liveUsers` instead, and their own
     * occurrences and affected-user rows are left out, address or not: those
     * go when the user is deleted in Craft. Either kind of account counts
     * only while Hiccup holds an affected-user row (stubs included), an
     * occurrence or a pending erase row for it. Each error is listed with how
     * many of its occurrences and tag values match, whether its own message
     * or URL holds the address, whether its latest cause chain or context
     * does (`details`), and whether a user row's last URL or referrer does;
     * nothing beyond the error's class and last-seen time is returned.
     *
     * @param string $email The address.
     * @return array{errors: list<array{id: int, class: string, lastSeen: string, occurrences: int, message: bool, url: bool, details: bool, userUrls: bool, tags: int}>, occurrences: int, users: int, liveUsers: int[]} The errors touched, newest first with `lastSeen` in UTC, the number of occurrences that would be deleted, the number of trashed users with the address and data left, and the ids of the users who still exist with it and have data.
     * @throws InvalidArgumentException If the address is not valid.
     * @throws DbException If the search fails.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function findByEmail(string $email): array
    {
        $scan = $this->_scanEmail($this->_normaliseEmail($email));
        $counts = array_count_values($scan['occurrences']);
        $tagCounts = array_count_values($scan['tags']);
        $userUrlErrorIds = array_column($scan['userColumns'], 'errorId');
        $errorIds = self::_touchedErrorIds($scan);
        $errors = [];

        foreach (array_chunk($errorIds, self::BATCH_SIZE) as $chunk) {
            $rows = (new Query())
                ->select(['id', 'class', 'lastSeen'])
                ->from(ErrorRecord::tableName())
                ->where(['id' => $chunk])
                ->all();

            foreach ($rows as $row) {
                $id = (int)$row['id'];
                $errors[] = [
                    'id' => $id,
                    'class' => Redactor::className((string)$row['class']),
                    'lastSeen' => (string)$row['lastSeen'],
                    'occurrences' => $counts[$id] ?? 0,
                    'message' => $scan['errorColumns'][$id]['message'] ?? false,
                    'url' => $scan['errorColumns'][$id]['url'] ?? false,
                    'details' => ($scan['errorColumns'][$id]['chain'] ?? false) || ($scan['errorColumns'][$id]['context'] ?? false),
                    'userUrls' => in_array($id, $userUrlErrorIds, true),
                    'tags' => $tagCounts[$id] ?? 0,
                ];
            }
        }

        usort($errors, static fn(array $a, array $b) => [$b['lastSeen'], $b['id']] <=> [$a['lastSeen'], $a['id']]);

        return [
            'errors' => $errors,
            'occurrences' => count($scan['occurrences']),
            'users' => count($scan['userIds']),
            'liveUsers' => $scan['liveUserIds'],
        ];
    }

    /**
     * Erases an email address: deletes the occurrences that hold it and blanks it out of the error rows.
     *
     * Matches as `findByEmail()` does. Matching occurrences are deleted; the
     * error rows' totals stay. An error row whose latest message or URL holds
     * the address has that column set to `[erased]`; one whose latest cause
     * chain or context holds it has that column cleared to null, since both
     * are read back as JSON. An affected-user row whose last URL or referrer
     * holds it gets `[erased]` there too, whoever the user is, unless that
     * user still exists with the address. Tag values holding it are deleted;
     * nothing else counts them, so there is nothing to recount. A trashed
     * user with the address is erased as `eraseUser()` does, which lowers the
     * user count of its errors; a user who still exists with it is left
     * alone, own rows and occurrences included. Other users' rows are left
     * alone, even when one of their occurrences held the address and was
     * deleted. Craft's log records the counts only, never the address. Runs
     * in one transaction.
     *
     * The erase gets one erasure log entry with its counts, written last in
     * the transaction, so the two commit or roll back together. A failed
     * search or write is recorded as Failed after the rollback. The address
     * goes to `ErasureLog::record()` only for its self-initiated check.
     *
     * @param string $email The address.
     * @param string $initiatedBy Who started it, one of the `ErasureLog::INITIATED_*` constants.
     * @return array{occurrences: int, errorsTouched: int} How many occurrences were deleted and how many errors were changed.
     * @throws InvalidArgumentException If the address is not valid.
     * @throws DbException If the search fails.
     * @throws Throwable If a write fails; it is logged first, with the exception class only.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function eraseByEmail(string $email, string $initiatedBy = ErasureLog::INITIATED_ADMIN): array
    {
        $email = $this->_normaliseEmail($email);
        $log = Hiccup::getInstance()->getErasureLog();
        $touched = [];

        try {
            $scan = $this->_scanEmail($email);
            $touched = self::_touchedErrorIds($scan);
            $occurrences = Craft::$app->getDb()->transaction(function() use ($scan, $touched, $email, $initiatedBy, $log): int {
                $deleted = 0;
                $counts = [
                    'errors' => count($touched),
                    'tags' => count($scan['tags']),
                    'fields' => array_sum(array_map(static fn(array $columns) => count(array_filter($columns)), $scan['errorColumns']))
                        + array_sum(array_map(static fn(array $columns) => (int)$columns['lastUrl'] + (int)$columns['lastReferrer'], $scan['userColumns'])),
                ];

                foreach (array_chunk(array_keys($scan['occurrences']), self::BATCH_SIZE) as $chunk) {
                    $deleted += Db::delete(OccurrenceRecord::tableName(), ['id' => $chunk]);
                }

                foreach ($scan['errorColumns'] as $errorId => $columns) {
                    $values = [];

                    if ($columns['message']) {
                        $values['message'] = self::ERASED;
                    }

                    if ($columns['url']) {
                        $values['url'] = self::ERASED;
                    }

                    if ($columns['chain']) {
                        $values['lastChain'] = null;
                    }

                    if ($columns['context']) {
                        $values['lastContext'] = null;
                    }

                    Db::update(ErrorRecord::tableName(), $values, ['id' => $errorId]);
                }

                foreach ($scan['userColumns'] as $rowId => $columns) {
                    $values = [];

                    if ($columns['lastUrl']) {
                        $values['lastUrl'] = self::ERASED;
                    }

                    if ($columns['lastReferrer']) {
                        $values['lastReferrer'] = self::ERASED;
                    }

                    Db::update(ErrorUserRecord::tableName(), $values, ['id' => $rowId]);
                }

                foreach (array_chunk(array_keys($scan['tags']), self::BATCH_SIZE) as $chunk) {
                    Db::delete(ErrorTagRecord::tableName(), ['id' => $chunk]);
                }

                foreach ($scan['userIds'] as $userId) {
                    $erased = $this->eraseUser($userId);
                    $deleted += $erased['occurrences'];
                    $counts['users'] = ($counts['users'] ?? 0) + self::_userCounts($erased)['users'];
                    $counts['links'] = ($counts['links'] ?? 0) + $erased['users'];
                }

                $log->record(ErasureLog::OPERATION_EMAIL, $initiatedBy, [...$counts, 'occurrences' => $deleted], null, null, $email);

                return $deleted;
            });
        } catch (Throwable $e) {
            Craft::error('Could not erase personal data on request: ' . $e::class, 'hiccup');
            $log->record(ErasureLog::OPERATION_EMAIL, $initiatedBy, [], ErasureLog::reasonFor($e), null, $email);

            throw $e;
        }

        if ($touched !== []) {
            Craft::info(sprintf('Erased personal data on request: deleted %d occurrence(s) and changed %d error(s).', $occurrences, count($touched)), 'hiccup');
        }

        return ['occurrences' => $occurrences, 'errorsTouched' => count($touched)];
    }

    /**
     * Returns the moment before which a row counts as expired.
     *
     * @return CarbonImmutable|null The cut-off in UTC, or null when retention is switched off by a value below one.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function getCutoff(): ?CarbonImmutable
    {
        /** @var SettingsModel $settings */
        $settings = Hiccup::getInstance()->getSettings();

        if ($settings->retentionDays < 1) {
            return null;
        }

        return CarbonImmutable::now('UTC')->subDays($settings->retentionDays);
    }

    /**
     * Whether any kind in a batch filled it, so more of that kind may be left.
     *
     * @param array<string, int> $batch A batch's counts, by kind.
     * @return bool
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public static function isFullBatch(array $batch): bool
    {
        return max($batch) >= self::BATCH_SIZE;
    }

    // =========================================================================
    // Private Methods
    // =========================================================================

    /**
     * Returns the error and occurrence ids held in the pending erase table for a user, or empty lists when there are none.
     *
     * A table that cannot be read counts as holding nothing, so on MySQL an
     * erase still deletes what it can find by the user id. On PostgreSQL the
     * failed read aborts the erase's transaction, so the erase fails and is
     * logged.
     *
     * @param int $userId The user id.
     * @return array{errors: int[], occurrences: int[]}
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _storedPending(int $userId): array
    {
        try {
            $row = (new Query())
                ->select(['errorIds', 'occurrenceIds'])
                ->from(self::PENDING_TABLE)
                ->where(['userId' => $userId])
                ->one();
        } catch (Throwable) {
            $row = null;
        }

        if (!is_array($row)) {
            return ['errors' => [], 'occurrences' => []];
        }

        return [
            'errors' => array_map('intval', (array)Json::decodeIfJson((string)$row['errorIds'])),
            'occurrences' => array_map('intval', (array)Json::decodeIfJson((string)$row['occurrenceIds'])),
        ];
    }

    /**
     * Erases the leftover user ids in id order until the deadline passes, as `cleanUpLeftoverUsers()` describes.
     *
     * The totals are kept up to date as each id is done, so a run that
     * fails part way still says what it erased.
     *
     * @param float $deadline The Unix time, with microseconds, after which no further id is started.
     * @param array{users: int, rows: int, occurrences: int, failed: int, left: int} $totals The totals so far, added to.
     * @param int $errors The errors touched so far, added to.
     * @return void
     * @throws DbException If reading the ids fails.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _cleanUpLeftoverUsers(float $deadline, array &$totals, int &$errors): void
    {
        $afterId = 0;

        do {
            $ids = array_map('intval', $this->_leftoverQuery()
                ->select(['l.userId'])
                ->andWhere(['>', 'l.userId', $afterId])
                ->orderBy(['l.userId' => SORT_ASC])
                ->limit(self::BATCH_SIZE)
                ->column());

            foreach ($ids as $userId) {
                if ($afterId > 0 && microtime(true) >= $deadline) {
                    $totals['left'] = (int)$this->_leftoverQuery()->andWhere(['>', 'l.userId', $afterId])->count('*');

                    return;
                }

                $afterId = $userId;

                // A user restored since the ids were read keeps their data.
                if ($this->_liveUserIds([$userId]) !== []) {
                    continue;
                }

                try {
                    $erased = $this->eraseUser($userId);
                } catch (Throwable) {
                    $totals['failed']++;

                    continue;
                }

                $totals['users']++;
                $totals['rows'] += $erased['users'];
                $totals['occurrences'] += $erased['occurrences'];
                $errors += $erased['errors'];
            }
        } while (count($ids) === self::BATCH_SIZE);
    }

    /**
     * Returns the erasure log counts of a clean-up of deleted users.
     *
     * @param array{users: int, rows: int, occurrences: int, failed: int, left: int} $totals The clean-up's totals.
     * @param int $errors The errors touched.
     * @return array<string, int>
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private static function _residualCounts(array $totals, int $errors): array
    {
        return [
            'users' => $totals['users'],
            'errors' => $errors,
            'occurrences' => $totals['occurrences'],
            'links' => $totals['rows'],
            'failed' => $totals['failed'],
            'notReached' => $totals['left'],
        ];
    }

    /**
     * Erases one user's data as `eraseUser()` does, and records it in the erasure log as one operation.
     *
     * The entry is written inside the erase's transaction, after the erase,
     * so the two commit or roll back together. A failure rolls both back,
     * and is then recorded as Failed with its reason and one failed attempt,
     * so a day's system entry counts its failed attempts, and thrown again. The
     * user id goes to `ErasureLog::record()` only for its self-initiated
     * check.
     *
     * @param int $userId The user id.
     * @param string $operation One of the `ErasureLog::OPERATION_*` constants.
     * @param string $initiatedBy One of the `ErasureLog::INITIATED_*` constants.
     * @return array{users: int, occurrences: int, errors: int} As `eraseUser()` returns.
     * @throws Exception If another erase of the same user holds the lock.
     * @throws Throwable If a write fails.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _eraseOneUser(int $userId, string $operation, string $initiatedBy): array
    {
        $log = Hiccup::getInstance()->getErasureLog();

        try {
            return Craft::$app->getDb()->transaction(function() use ($userId, $operation, $initiatedBy, $log): array {
                $erased = $this->eraseUser($userId);
                $log->record($operation, $initiatedBy, self::_userCounts($erased), null, $userId);

                return $erased;
            });
        } catch (Throwable $e) {
            $log->record($operation, $initiatedBy, ['failed' => 1], ErasureLog::reasonFor($e), $userId);

            throw $e;
        }
    }

    /**
     * Returns the erasure log counts of one user's erase.
     *
     * @param array{users: int, occurrences: int, errors: int} $erased What `eraseUser()` returned.
     * @return array<string, int>
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private static function _userCounts(array $erased): array
    {
        return [
            'users' => $erased['users'] > 0 || $erased['occurrences'] > 0 || $erased['errors'] > 0 ? 1 : 0,
            'errors' => $erased['errors'],
            'occurrences' => $erased['occurrences'],
            'links' => $erased['users'],
        ];
    }

    /**
     * Adds one user's erase to the counts of a run over many users.
     *
     * @param array<string, int> $counts The run's counts, added to.
     * @param array{users: int, occurrences: int, errors: int} $erased What `eraseUser()` returned.
     * @return void
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private static function _addUserCounts(array &$counts, array $erased): void
    {
        foreach (self::_userCounts($erased) as $key => $count) {
            $counts[$key] = ($counts[$key] ?? 0) + $count;
        }
    }

    /**
     * Returns a query for the user ids Hiccup holds data for that have no user in Craft, or whose user is in the trash.
     *
     * Two parts, joined with UNION ALL as the derived table `l` with the
     * columns `userId` and `trashed` (1 or 0): the trashed users from
     * `_trashedLeftoverQuery()`, and the users missing from Craft
     * altogether. Those can only be found from the other side: every user id
     * the affected-user rows, the occurrences and the pending erase rows
     * hold, less the ids in the users table. The two parts never share an id.
     *
     * @return Query
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _leftoverQuery(): Query
    {
        $candidates = (new Query())
            ->select(['userId'])
            ->from(ErrorUserRecord::tableName())
            ->union((new Query())
                ->select(['userId'])
                ->from(OccurrenceRecord::tableName())
                ->where(['not', ['userId' => null]]))
            ->union((new Query())
                ->select(['userId'])
                ->from(self::PENDING_TABLE));

        $missing = (new Query())
            ->select(['userId' => 'c.userId', 'trashed' => new Expression('0')])
            ->from(['c' => $candidates])
            ->leftJoin(['u' => Table::USERS], '[[u.id]] = [[c.userId]]')
            ->where(['u.id' => null]);

        return (new Query())->from(['l' => $this->_trashedLeftoverQuery()->union($missing, true)]);
    }

    /**
     * Returns a query for the users in Craft's trash that Hiccup still holds data for.
     *
     * Read from the trashed user elements, aliased `e`, each checked for an
     * affected-user row, an occurrence or a pending erase row with EXISTS on
     * that table's `userId` index, so its cost follows the size of the
     * trash. Selects `userId` and `trashed` (always 1).
     *
     * @return Query
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _trashedLeftoverQuery(): Query
    {
        $hasRows = static fn(string $table): array => [
            'exists',
            (new Query())
                ->select([new Expression('1')])
                ->from(['d' => $table])
                ->where('[[d.userId]] = [[e.id]]'),
        ];

        return (new Query())
            ->select(['userId' => 'e.id', 'trashed' => new Expression('1')])
            ->from(['e' => Table::ELEMENTS])
            ->innerJoin(['u' => Table::USERS], '[[u.id]] = [[e.id]]')
            ->where(['not', ['e.dateDeleted' => null]])
            ->andWhere([
                'or',
                $hasRows(ErrorUserRecord::tableName()),
                $hasRows(OccurrenceRecord::tableName()),
                $hasRows(self::PENDING_TABLE),
            ]);
    }

    /**
     * Returns which of some user ids belong to a user who still exists, not in the trash.
     *
     * The opposite of what `_leftoverQuery()` counts as deleted.
     *
     * @param int[] $ids The user ids.
     * @return int[]
     * @throws DbException If a query fails.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _liveUserIds(array $ids): array
    {
        $live = [];

        foreach (array_chunk(array_values(array_unique($ids)), self::ID_BATCH_SIZE) as $chunk) {
            array_push($live, ...array_map('intval', (new Query())
                ->select(['u.id'])
                ->from(['u' => Table::USERS])
                ->innerJoin(['e' => Table::ELEMENTS], '[[e.id]] = [[u.id]]')
                ->where(['u.id' => $chunk, 'e.dateDeleted' => null])
                ->column()));
        }

        return $live;
    }

    /**
     * Returns which of some user ids Hiccup holds anything for: an affected-user row (stubs included), a stored occurrence or a pending erase row.
     *
     * One query for up to `ID_BATCH_SIZE` ids.
     *
     * @param int[] $ids The user ids.
     * @return int[]
     * @throws DbException If a query fails.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _userIdsWithData(array $ids): array
    {
        $found = [];

        foreach (array_chunk(array_values(array_unique($ids)), self::ID_BATCH_SIZE) as $chunk) {
            array_push($found, ...array_map('intval', (new Query())
                ->select(['userId'])
                ->from(ErrorUserRecord::tableName())
                ->where(['userId' => $chunk])
                ->union((new Query())
                    ->select(['userId'])
                    ->from(OccurrenceRecord::tableName())
                    ->where(['userId' => $chunk]))
                ->union((new Query())
                    ->select(['userId'])
                    ->from(self::PENDING_TABLE)
                    ->where(['userId' => $chunk]))
                ->column()));
        }

        return $found;
    }

    /**
     * Counts the affected-user rows and occurrences held for some user ids, lists the errors each is linked to, and says which have a pending erase row.
     *
     * One query per table. A user is linked to an error by an affected-user
     * row or by the error ids their pending row remembers. The occurrences
     * remembered in pending rows count where their user has been cleared,
     * checked across every listed user at once, `ID_BATCH_SIZE` ids to a
     * query.
     *
     * @param int[] $ids The user ids.
     * @return array{rows: array<int, int>, errorIds: array<int, int[]>, occurrences: array<int, int>, pending: int[]} Row counts, linked error ids and occurrence counts by user id, and the ids with a pending row.
     * @throws DbException If a query fails.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _leftoverCounts(array $ids): array
    {
        if ($ids === []) {
            return ['rows' => [], 'errorIds' => [], 'occurrences' => [], 'pending' => []];
        }

        $rows = [];
        $linked = [];

        foreach ((new Query())->select(['userId', 'errorId'])->from(ErrorUserRecord::tableName())->where(['userId' => $ids])->all() as $row) {
            $userId = (int)$row['userId'];
            $rows[$userId] = ($rows[$userId] ?? 0) + 1;
            $linked[$userId][(int)$row['errorId']] = true;
        }

        $occurrences = array_map('intval', (new Query())
            ->select(['userId', 'COUNT(*)'])
            ->from(OccurrenceRecord::tableName())
            ->where(['userId' => $ids])
            ->groupBy(['userId'])
            ->pairs());

        $pending = (new Query())
            ->select(['userId', 'errorIds', 'occurrenceIds'])
            ->from(self::PENDING_TABLE)
            ->where(['userId' => $ids])
            ->all();

        $owners = [];

        foreach ($pending as $row) {
            $userId = (int)$row['userId'];

            foreach ((array)Json::decodeIfJson((string)$row['errorIds']) as $errorId) {
                $linked[$userId][(int)$errorId] = true;
            }

            foreach ((array)Json::decodeIfJson((string)$row['occurrenceIds']) as $occurrenceId) {
                $owners[(int)$occurrenceId] = $userId;
            }
        }

        foreach (array_chunk(array_keys($owners), self::ID_BATCH_SIZE) as $chunk) {
            $cleared = (new Query())
                ->select(['id'])
                ->from(OccurrenceRecord::tableName())
                ->where(['id' => $chunk, 'userId' => null])
                ->column();

            foreach ($cleared as $occurrenceId) {
                $owner = $owners[(int)$occurrenceId];
                $occurrences[$owner] = ($occurrences[$owner] ?? 0) + 1;
            }
        }

        return [
            'rows' => $rows,
            'errorIds' => array_map('array_keys', $linked),
            'occurrences' => $occurrences,
            'pending' => array_map(static fn(array $row) => (int)$row['userId'], $pending),
        ];
    }

    /**
     * Trims, lowercases and validates an email address.
     *
     * @param string $email The address as given.
     * @return string The address in lower case.
     * @throws InvalidArgumentException If it is not a valid email address.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _normaliseEmail(string $email): string
    {
        $email = mb_strtolower(trim($email));

        if ($email === '' || strlen($email) > 255 || !(new EmailValidator())->validate($email)) {
            throw new InvalidArgumentException('Not a valid email address.');
        }

        return $email;
    }

    /**
     * Finds everything stored that holds an email address, without changing anything.
     *
     * Candidate rows are read in id order, a batch at a time, with a LIKE on
     * the address and its percent-encoded forms, then checked exactly in PHP,
     * so `bob@example.com` does not match inside `jimbob@example.com`. The
     * occurrences of trashed users whose account has the address count too.
     * Users who still exist with the address are only listed: their own
     * occurrences and affected-user rows are skipped. Accounts Hiccup holds
     * nothing for are left out of both. Runs through `_unlogged()`.
     *
     * @param string $email The normalised address.
     * @return array{occurrences: array<int, int>, errorColumns: array<int, array{message: bool, url: bool, chain: bool, context: bool}>, userColumns: array<int, array{errorId: int, lastUrl: bool, lastReferrer: bool}>, tags: array<int, int>, userIds: int[], userErrorIds: int[], liveUserIds: int[]} Matching occurrence ids mapped to their error id, error rows with the columns that hold the address, affected-user rows (by row id) with their error id and the columns that hold it, matching tag row ids mapped to their error id, the trashed user ids with the address, the errors those users are on, and the ids of users who still exist with it.
     * @throws DbException If a query fails; logged with its class and driver code only.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _scanEmail(string $email): array
    {
        return $this->_unlogged('Could not search the stored data for an address to erase', fn(): array => $this->_scanEmailUnlogged($email));
    }

    /**
     * Runs queries that hold an email address with query logging and profiling off.
     *
     * In dev mode Yii writes each statement, address included, to the log.
     * A failure's message holds the statement too, so only its class and
     * driver code are logged, and a plain `DbException` is thrown in its
     * place.
     *
     * @template T
     * @param string $failure What to log, before the class and code, when the queries fail.
     * @param callable(): T $callback The queries.
     * @return T What the callback returns.
     * @throws DbException If the callback fails.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _unlogged(string $failure, callable $callback): mixed
    {
        $db = Craft::$app->getDb();
        $logging = $db->enableLogging;
        $profiling = $db->enableProfiling;
        $db->enableLogging = false;
        $db->enableProfiling = false;

        try {
            return $callback();
        } catch (Throwable $e) {
            $code = $e instanceof DbException || $e instanceof PDOException ? ($e->errorInfo[1] ?? $e->getCode()) : $e->getCode();
            Craft::error(sprintf('%s: %s (code %s).', $failure, $e::class, (string)$code), 'hiccup');

            throw new DbException($failure . '.');
        } finally {
            $db->enableLogging = $logging;
            $db->enableProfiling = $profiling;
        }
    }

    /**
     * Does the work of `_scanEmail()`.
     *
     * @param string $email The normalised address.
     * @return array{occurrences: array<int, int>, errorColumns: array<int, array{message: bool, url: bool, chain: bool, context: bool}>, userColumns: array<int, array{errorId: int, lastUrl: bool, lastReferrer: bool}>, tags: array<int, int>, userIds: int[], userErrorIds: int[], liveUserIds: int[]}
     * @throws DbException If a query fails.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _scanEmailUnlogged(string $email): array
    {
        $accounts = (new Query())
            ->select(['id' => 'u.id', 'dateDeleted' => 'e.dateDeleted'])
            ->from(['u' => Table::USERS])
            ->innerJoin(['e' => Table::ELEMENTS], '[[e.id]] = [[u.id]]')
            ->where(['lower([[u.email]])' => $email])
            ->all();
        $userIds = [];
        $liveUserIds = [];

        foreach ($accounts as $account) {
            if ($account['dateDeleted'] === null) {
                $liveUserIds[] = (int)$account['id'];

                continue;
            }

            $userIds[] = (int)$account['id'];
        }

        // Only accounts Hiccup still holds something for count, so a user already erased by deletion, or one never recorded, is not reported.
        $withData = $accounts === [] ? [] : $this->_userIdsWithData(array_map(static fn(array $account) => (int)$account['id'], $accounts));
        $userIds = array_values(array_intersect($userIds, $withData));
        $liveUserIds = array_values(array_intersect($liveUserIds, $withData));

        $userErrorIds = $userIds === [] ? [] : array_values(array_unique(array_map('intval', (new Query())
            ->select(['errorId'])
            ->from(ErrorUserRecord::tableName())
            ->where(['userId' => $userIds])
            ->column())));

        $occurrences = [];
        $occurrenceColumns = ['message', 'url', 'request', 'tags', 'chain', 'context'];
        $condition = $this->_emailLikeCondition($email, $occurrenceColumns);

        if ($userIds !== []) {
            $condition[] = ['userId' => $userIds];
        }

        $this->_scanRows(OccurrenceRecord::tableName(), ['errorId', 'userId', ...$occurrenceColumns], $condition, function(array $row) use ($email, $userIds, $liveUserIds, $occurrenceColumns, &$occurrences): void {
            // A live account's own occurrences go when that user is deleted in Craft.
            if ($row['userId'] !== null && in_array((int)$row['userId'], $liveUserIds, true)) {
                return;
            }

            $ownedByUser = $row['userId'] !== null && in_array((int)$row['userId'], $userIds, true);
            $text = implode("\n", array_map(static fn(string $column) => (string)$row[$column], $occurrenceColumns));

            if ($ownedByUser || self::_containsEmail($text, $email)) {
                $occurrences[(int)$row['id']] = (int)$row['errorId'];
            }
        });

        $userColumns = [];

        $this->_scanRows(ErrorUserRecord::tableName(), ['errorId', 'userId', 'lastUrl', 'lastReferrer'], $this->_emailLikeCondition($email, ['lastUrl', 'lastReferrer']), function(array $row) use ($email, $liveUserIds, &$userColumns): void {
            if (in_array((int)$row['userId'], $liveUserIds, true)) {
                return;
            }

            $columns = [
                'lastUrl' => self::_containsEmail((string)$row['lastUrl'], $email),
                'lastReferrer' => self::_containsEmail((string)$row['lastReferrer'], $email),
            ];

            if ($columns['lastUrl'] || $columns['lastReferrer']) {
                $userColumns[(int)$row['id']] = ['errorId' => (int)$row['errorId'], ...$columns];
            }
        });

        $tags = [];

        $this->_scanRows(ErrorTagRecord::tableName(), ['errorId', 'tagValue'], $this->_emailLikeCondition($email, ['tagValue']), function(array $row) use ($email, &$tags): void {
            if (self::_containsEmail((string)$row['tagValue'], $email)) {
                $tags[(int)$row['id']] = (int)$row['errorId'];
            }
        });

        $errorColumns = [];

        $errorRowColumns = ['message', 'url', 'lastChain', 'lastContext'];

        $this->_scanRows(ErrorRecord::tableName(), $errorRowColumns, $this->_emailLikeCondition($email, $errorRowColumns), function(array $row) use ($email, &$errorColumns): void {
            $columns = [
                'message' => self::_containsEmail((string)$row['message'], $email),
                'url' => self::_containsEmail((string)$row['url'], $email),
                'chain' => self::_containsEmail((string)$row['lastChain'], $email),
                'context' => self::_containsEmail((string)$row['lastContext'], $email),
            ];

            if (in_array(true, $columns, true)) {
                $errorColumns[(int)$row['id']] = $columns;
            }
        });

        return [
            'occurrences' => $occurrences,
            'errorColumns' => $errorColumns,
            'userColumns' => $userColumns,
            'tags' => $tags,
            'userIds' => $userIds,
            'userErrorIds' => $userErrorIds,
            'liveUserIds' => $liveUserIds,
        ];
    }

    /**
     * Returns the ids of every error a scan touches.
     *
     * @param array{occurrences: array<int, int>, errorColumns: array<int, array{message: bool, url: bool, chain: bool, context: bool}>, userColumns: array<int, array{errorId: int, lastUrl: bool, lastReferrer: bool}>, tags: array<int, int>, userIds: int[], userErrorIds: int[], liveUserIds: int[]} $scan The scan.
     * @return int[]
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private static function _touchedErrorIds(array $scan): array
    {
        return array_values(array_unique([
            ...array_values($scan['occurrences']),
            ...array_keys($scan['errorColumns']),
            ...array_column($scan['userColumns'], 'errorId'),
            ...array_values($scan['tags']),
            ...$scan['userErrorIds'],
        ]));
    }

    /**
     * Reads the rows of a table matching a condition in id order, a batch at a time, handing each to a callback.
     *
     * @param string $table The table.
     * @param string[] $columns The columns to read besides `id`.
     * @param array<int|string, mixed> $condition The condition.
     * @param callable(array<string, mixed>): void $callback Called with each row.
     * @return void
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _scanRows(string $table, array $columns, array $condition, callable $callback): void
    {
        $lastId = 0;

        do {
            $rows = (new Query())
                ->select(['id', ...$columns])
                ->from($table)
                ->where($condition)
                ->andWhere(['>', 'id', $lastId])
                ->orderBy(['id' => SORT_ASC])
                ->limit(self::EMAIL_SCAN_BATCH_SIZE)
                ->all();

            foreach ($rows as $row) {
                $lastId = (int)$row['id'];
                $callback($row);
            }
        } while (count($rows) === self::EMAIL_SCAN_BATCH_SIZE);
    }

    /**
     * Builds a condition matching any of the columns holding the address, as typed or percent-encoded.
     *
     * Case-insensitive on both MySQL and PostgreSQL. It only narrows the
     * rows down; `_containsEmail()` decides.
     *
     * @param string $email The normalised address.
     * @param string[] $columns The columns to search.
     * @return array<int|string, mixed>
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _emailLikeCondition(string $email, array $columns): array
    {
        $operator = Craft::$app->getDb()->getIsPgsql() ? 'ilike' : 'like';
        $forms = array_values(array_unique([$email, str_replace('@', '%40', $email), rawurlencode($email)]));
        $condition = ['or'];

        foreach ($columns as $column) {
            foreach ($forms as $form) {
                $condition[] = [$operator, $column, $form];
            }
        }

        return $condition;
    }

    /**
     * Returns whether a text holds an email address as a whole address, as typed or percent-encoded.
     *
     * Case-insensitive. The address must not run on into a longer one: no
     * address character before it, and no letter, digit, hyphen or further
     * domain label after it, so `bob@example.com` is not found in
     * `jimbob@example.com` or `bob@example.com.au`, but is in a sentence that
     * ends with it or between quotes.
     *
     * @param string $text The text.
     * @param string $email The normalised address.
     * @return bool
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private static function _containsEmail(string $text, string $email): bool
    {
        // Every local-part character but `/` counts as running on, so `o'bob@` is not `bob@`; `/` is left out so an address in a URL path still matches.
        // A `'` counts only after another address character, so a quoted address, as in a database error's `Duplicate entry 'bob@…'`, still matches.
        $pattern = '/(?<![a-z0-9._%+\-!#$*^{|}~`])(?<![a-z0-9._%+\-\'!#$*^{|}~`]\')' . preg_quote($email, '/') . '(?![a-z0-9\-]|\.[a-z0-9])/i';

        foreach (array_unique([$text, rawurldecode($text), urldecode($text)]) as $candidate) {
            if (preg_match($pattern, $candidate) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Deletes one batch of resolved errors last seen before the cut-off.
     *
     * @param CarbonImmutable $cutoff The cut-off.
     * @return int How many errors were deleted.
     * @throws DbException If the delete fails.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _deleteResolvedErrors(CarbonImmutable $cutoff): int
    {
        $ids = (new Query())
            ->select(['id'])
            ->from(ErrorRecord::tableName())
            ->where(['status' => Status::RESOLVED])
            ->andWhere(['<', 'lastSeen', Db::prepareDateForDb($cutoff)])
            ->orderBy(['id' => SORT_ASC])
            ->limit(self::BATCH_SIZE)
            ->column();

        if ($ids === []) {
            return 0;
        }

        $deleted = Db::delete(ErrorRecord::tableName(), ['id' => $ids]);

        if ($deleted > 0) {
            Craft::$app->getCache()->delete(Inbox::UNRESOLVED_COUNT_CACHE_KEY);
        }

        return $deleted;
    }

    /**
     * Deletes one batch of day counts for days before the cut-off.
     *
     * @param CarbonImmutable $cutoff The cut-off.
     * @return int How many day counts were deleted.
     * @throws DbException If the delete fails.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _deleteDays(CarbonImmutable $cutoff): int
    {
        $ids = (new Query())
            ->select(['id'])
            ->from(ErrorDayRecord::tableName())
            ->where(['<', 'day', $cutoff->format('Y-m-d')])
            ->orderBy(['id' => SORT_ASC])
            ->limit(self::BATCH_SIZE)
            ->column();

        if ($ids === []) {
            return 0;
        }

        return Db::delete(ErrorDayRecord::tableName(), ['id' => $ids]);
    }

    /**
     * Strips one batch of affected-user rows last seen before the cut-off down to stubs.
     *
     * A stub keeps the error, the user, when they first hit it and how many
     * times; `lastSeen` and every other detail go to null. The errors'
     * `userCount` stays: it counts every signed-in user ever recorded, and
     * the error page says when fewer user rows keep their details.
     *
     * @param CarbonImmutable $cutoff The cut-off.
     * @return int How many user rows were stripped.
     * @throws DbException If the update fails.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _stubUsers(CarbonImmutable $cutoff): int
    {
        $ids = (new Query())
            ->select(['id'])
            ->from(ErrorUserRecord::tableName())
            ->where(['<', 'lastSeen', Db::prepareDateForDb($cutoff)])
            ->orderBy(['id' => SORT_ASC])
            ->limit(self::BATCH_SIZE)
            ->column();

        if ($ids === []) {
            return 0;
        }

        return Db::update(ErrorUserRecord::tableName(), [
            'lastSeen' => null,
            'lastUrl' => null,
            'lastMethod' => null,
            'lastReferrer' => null,
            'groupHandles' => null,
            'plan' => null,
            'cartId' => null,
            'orderId' => null,
        ], ['id' => $ids], [], false);
    }

    /**
     * Deletes one batch of stored occurrences that happened before the cut-off.
     *
     * @param CarbonImmutable $cutoff The cut-off.
     * @return int How many occurrences were deleted.
     * @throws DbException If the delete fails.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _deleteOccurrences(CarbonImmutable $cutoff): int
    {
        $ids = (new Query())
            ->select(['id'])
            ->from(OccurrenceRecord::tableName())
            ->where(['<', 'occurredAt', Db::prepareDateForDb($cutoff)])
            ->orderBy(['id' => SORT_ASC])
            ->limit(self::BATCH_SIZE)
            ->column();

        if ($ids === []) {
            return 0;
        }

        return Db::delete(OccurrenceRecord::tableName(), ['id' => $ids]);
    }
}
