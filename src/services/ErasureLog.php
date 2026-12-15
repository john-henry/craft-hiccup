<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

namespace johnhenry\hiccup\services;

use Carbon\CarbonImmutable;
use Craft;
use craft\base\Component;
use craft\console\Application as ConsoleApplication;
use craft\db\Query;
use craft\elements\User;
use craft\helpers\Db;
use johnhenry\hiccup\Hiccup;
use johnhenry\hiccup\models\SettingsModel;
use Throwable;
use yii\db\Exception as DbException;
use yii\db\Expression;
use yii\db\IntegrityException;

/**
 * Keeps the log of personal data erasures: what was done, when, by whom, how much went and how it ended.
 *
 * Every erasure path records through [[record()]]. An entry never holds the
 * erased person: no user id, name, email address, error id or any text from
 * the data erased, only the operation, who started it, aggregate counts and
 * an outcome with a reason from a fixed list. The acting admin is kept as a
 * user id and named when the log is read; an admin erasing their own data is
 * recorded as self-initiated, with no id. Entries started by the system, such
 * as the erase that runs when a user is deleted, are added up into one entry
 * per UTC day for each operation and outcome, with the day and no time, so
 * an entry can't be matched to one deletion by its time. The log has no link
 * to the errors table, so deleting or pruning errors leaves it alone; it is
 * pruned on its own after `erasureLogDays`.
 *
 * @author John Henry Donovan
 * @since 1.0.0
 */
class ErasureLog extends Component
{
    // =========================================================================
    // Const Properties
    // =========================================================================

    /**
     * @var string The erasure log table.
     */
    public const TABLE = '{{%hiccup_erasures}}';

    /**
     * @var string One user's Hiccup data erased on request, the account kept or already gone.
     */
    public const OPERATION_USER = 'user';

    /**
     * @var string An email address erased from what Hiccup stored.
     */
    public const OPERATION_EMAIL = 'email';

    /**
     * @var string The residual data of deleted users erased.
     */
    public const OPERATION_RESIDUAL = 'residual';

    /**
     * @var string A user's Hiccup data erased because the user was deleted in Craft.
     */
    public const OPERATION_DELETED_USER = 'deleted-user';

    /**
     * @var string[] Every operation.
     */
    public const OPERATIONS = [self::OPERATION_USER, self::OPERATION_EMAIL, self::OPERATION_RESIDUAL, self::OPERATION_DELETED_USER];

    /**
     * @var string Started by an admin in the control panel, kept by user id.
     */
    public const INITIATED_ADMIN = 'admin';

    /**
     * @var string Started by an admin erasing their own data, kept with no user id.
     */
    public const INITIATED_SELF = 'self';

    /**
     * @var string Started from the command line.
     */
    public const INITIATED_CONSOLE = 'console';

    /**
     * @var string Started by Hiccup itself: on user deletion or during garbage collection.
     */
    public const INITIATED_SYSTEM = 'system';

    /**
     * @var string Everything the operation set out to erase was erased.
     */
    public const OUTCOME_COMPLETED = 'completed';

    /**
     * @var string Some was erased and some was not.
     */
    public const OUTCOME_PARTIAL = 'partial';

    /**
     * @var string Nothing was erased.
     */
    public const OUTCOME_FAILED = 'failed';

    /**
     * @var string A read or write failed and the erase was rolled back.
     */
    public const REASON_ERROR = 'error';

    /**
     * @var string Another erase of the same data was running.
     */
    public const REASON_LOCKED = 'locked';

    /**
     * @var string Some users could not be erased.
     */
    public const REASON_SOME_FAILED = 'some-failed';

    /**
     * @var string The run stopped at its time limit with users left.
     */
    public const REASON_TIME_LIMIT = 'time-limit';

    /**
     * @var string[] Every reason an entry can give. Nothing else is stored.
     */
    public const REASONS = [self::REASON_ERROR, self::REASON_LOCKED, self::REASON_SOME_FAILED, self::REASON_TIME_LIMIT];

    /**
     * @var string[] The count columns, each a whole number.
     */
    public const COUNTS = ['users', 'errors', 'occurrences', 'links', 'fields', 'tags', 'failed', 'notReached'];

    /**
     * @var string[] The counts that say something was erased.
     */
    public const ERASED_COUNTS = ['users', 'errors', 'occurrences', 'links', 'fields', 'tags'];

    /**
     * @var int How many entries one page of the Recent erasures table lists.
     */
    public const PER_PAGE = 10;

    // =========================================================================
    // Public Methods
    // =========================================================================

    /**
     * Records one erasure operation.
     *
     * The single way every erasure path writes to the log. The outcome
     * follows from the counts and `$reason`: a failure reason with nothing
     * erased is Failed, with some users erased Partial; failed users make it
     * Partial (or Failed when none were erased) with the reason
     * `some-failed`; users not reached make it Partial with `time-limit`;
     * otherwise Completed. A Completed operation that erased nothing leaves no
     * entry, so a repeat that finds nothing left adds nothing.
     *
     * `$subjectId` and `$subjectEmail` are only compared with the acting
     * admin, to record an admin erasing their own data as self-initiated; they
     * are never stored. An admin-initiated call with nobody signed in is
     * recorded as console or system, by the application running.
     *
     * The entry is written in a nested transaction, so when the caller runs
     * this inside the erase's own transaction the two commit or roll back
     * together, and an entry never claims an erase that was undone. A write
     * that fails rolls back to its savepoint, leaving the erase alone, and the
     * entry goes to Craft's log instead, with the counts and no exception
     * message.
     *
     * @param string $operation One of the `OPERATION_*` constants.
     * @param string $initiatedBy One of the `INITIATED_*` constants.
     * @param array<string, int> $counts Counts keyed by the names in `COUNTS`; missing ones are zero.
     * @param string|null $reason One of the `REASON_*` constants when the operation failed outright, otherwise null.
     * @param int|null $subjectId The id of the user being erased, if any, for the self-initiated check only.
     * @param string|null $subjectEmail The address being erased, if any, for the self-initiated check only.
     * @return void
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public function record(
        string $operation,
        string $initiatedBy,
        array $counts = [],
        ?string $reason = null,
        ?int $subjectId = null,
        ?string $subjectEmail = null,
    ): void {
        $counts = self::_counts($counts);
        [$outcome, $reason] = self::_outcome($counts, $reason);

        if ($outcome === self::OUTCOME_COMPLETED && array_sum(array_intersect_key($counts, array_flip(self::ERASED_COUNTS))) === 0) {
            return;
        }

        [$initiatedBy, $userId] = $this->_initiator($initiatedBy, $subjectId, $subjectEmail);
        $entry = [
            'operation' => in_array($operation, self::OPERATIONS, true) ? $operation : self::OPERATION_USER,
            'initiatedBy' => $initiatedBy,
            'userId' => $userId,
            'outcome' => $outcome,
            'reason' => $reason,
            ...$counts,
        ];

        try {
            Craft::$app->getDb()->transaction(function() use ($entry): void {
                $this->writeEntry($entry);
            });
        } catch (Throwable $e) {
            Craft::warning(sprintf(
                'Could not write to the erasure log (%s), so this line is its record: %s by %s, %s%s; %s.',
                $e::class,
                $entry['operation'],
                $entry['initiatedBy'],
                $entry['outcome'],
                $entry['reason'] === null ? '' : ' (' . $entry['reason'] . ')',
                implode(', ', array_map(static fn(string $key) => $key . ' ' . $counts[$key], self::COUNTS)),
            ), 'hiccup');
        }
    }

    /**
     * Returns the reason an erase that threw failed for.
     *
     * @param Throwable $e What the erase threw.
     * @return string `REASON_LOCKED` when another erase of the same user held the lock, otherwise `REASON_ERROR`.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public static function reasonFor(Throwable $e): string
    {
        return $e->getCode() === Retention::ERASE_USER_LOCKED_CODE ? self::REASON_LOCKED : self::REASON_ERROR;
    }

    /**
     * Returns one page of the log, newest first, with each acting admin's name looked up now.
     *
     * An admin who has since been deleted, in the trash or for good, is
     * named "Deleted user".
     *
     * @param int $page The page, from 1; one past the last gives the last.
     * @param int $perPage How many entries a page holds.
     * @return array{total: int, page: int, totalPages: int, entries: list<array<string, mixed>>} The number of entries in all, the page given, how many pages there are, and the page's entries: `date` in UTC (the start of the UTC day when `wholeDay`, a system entry added up per day) and `initiator`, the admin's name, null for anyone else or an admin since deleted.
     * @throws DbException If a query fails.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public function getPage(int $page = 1, int $perPage = self::PER_PAGE): array
    {
        $perPage = max(1, $perPage);
        $total = (int)(new Query())->from(self::TABLE)->count('*');
        $totalPages = max(1, (int)ceil($total / $perPage));
        $page = min(max(1, $page), $totalPages);

        $rows = (new Query())
            ->from(self::TABLE)
            ->orderBy(['dateCreated' => SORT_DESC, 'id' => SORT_DESC])
            ->offset(($page - 1) * $perPage)
            ->limit($perPage)
            ->all();

        $ids = array_values(array_unique(array_filter(array_map(static fn(array $row) => $row['userId'] === null ? null : (int)$row['userId'], $rows))));
        $names = [];

        if ($ids !== []) {
            foreach (User::find()->id($ids)->status(null)->all() as $user) {
                $names[(int)$user->id] = (string)$user->getName();
            }
        }

        $entries = [];

        foreach ($rows as $row) {
            $entry = [
                'id' => (int)$row['id'],
                'operation' => (string)$row['operation'],
                'initiatedBy' => (string)$row['initiatedBy'],
                'outcome' => (string)$row['outcome'],
                'reason' => $row['reason'] === null ? null : (string)$row['reason'],
                'date' => CarbonImmutable::parse((string)$row['dateCreated'], 'UTC'),
                'wholeDay' => $row['rollupKey'] !== null,
                'initiator' => null,
            ];

            foreach (self::COUNTS as $key) {
                $entry[$key] = (int)$row[$key];
            }

            if ($entry['initiatedBy'] === self::INITIATED_ADMIN) {
                $entry['initiator'] = $row['userId'] === null ? null : ($names[(int)$row['userId']] ?? null);
            }

            $entries[] = $entry;
        }

        return ['total' => $total, 'page' => $page, 'totalPages' => $totalPages, 'entries' => $entries];
    }

    /**
     * Deletes the entries older than `erasureLogDays`.
     *
     * Nothing is deleted while the setting is below one, which validation
     * refuses but a config file can still set.
     *
     * @return int How many entries were deleted.
     * @throws DbException If the delete fails.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public function prune(): int
    {
        /** @var SettingsModel $settings */
        $settings = Hiccup::getInstance()->getSettings();

        if ($settings->erasureLogDays < 1) {
            return 0;
        }

        $cutoff = CarbonImmutable::now('UTC')->subDays($settings->erasureLogDays);

        return Db::delete(self::TABLE, ['<', 'dateCreated', Db::prepareDateForDb($cutoff)]);
    }

    // =========================================================================
    // Protected Methods
    // =========================================================================

    /**
     * Writes an entry: a new row, or for a system entry, the counts added to the day's row for its operation and outcome.
     *
     * A day's row is keyed by `rollupKey` and dated at the start of the UTC
     * day. When two processes start the same day's row at once, the one that
     * loses the unique key adds its counts to the other's.
     *
     * @param array<string, mixed> $entry The entry's columns, without the date and key.
     * @return void
     * @throws DbException If a write fails.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    protected function writeEntry(array $entry): void
    {
        $now = CarbonImmutable::now('UTC');

        if ($entry['initiatedBy'] !== self::INITIATED_SYSTEM) {
            Db::insert(self::TABLE, [...$entry, 'rollupKey' => null, 'dateCreated' => Db::prepareDateForDb($now)]);

            return;
        }

        $key = implode('|', [$now->format('Y-m-d'), $entry['operation'], $entry['outcome'], $entry['reason'] ?? '']);

        if ($this->_addToRollup($key, $entry) > 0) {
            return;
        }

        try {
            Craft::$app->getDb()->transaction(function() use ($entry, $key, $now): void {
                Db::insert(self::TABLE, [...$entry, 'rollupKey' => $key, 'dateCreated' => Db::prepareDateForDb($now->startOfDay())]);
            });
        } catch (IntegrityException) {
            $this->_addToRollup($key, $entry);
        }
    }

    // =========================================================================
    // Private Methods
    // =========================================================================

    /**
     * Adds an entry's counts to the day's row with a key.
     *
     * @param string $key The row's `rollupKey`.
     * @param array<string, mixed> $entry The entry.
     * @return int How many rows were updated: 1, or 0 when the day has no row yet.
     * @throws DbException If the update fails.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _addToRollup(string $key, array $entry): int
    {
        $columns = [];

        foreach (self::COUNTS as $column) {
            $columns[$column] = new Expression("[[$column]] + :add_$column", [":add_$column" => (int)$entry[$column]]);
        }

        return Db::update(self::TABLE, $columns, ['rollupKey' => $key], [], false);
    }

    /**
     * Works out who an entry is recorded as started by, and the admin id kept with it.
     *
     * @param string $initiatedBy What the caller asked for.
     * @param int|null $subjectId The id of the user being erased, if any.
     * @param string|null $subjectEmail The address being erased, if any.
     * @return array{0: string, 1: int|null}
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _initiator(string $initiatedBy, ?int $subjectId, ?string $subjectEmail): array
    {
        if ($initiatedBy !== self::INITIATED_ADMIN) {
            return [in_array($initiatedBy, [self::INITIATED_CONSOLE, self::INITIATED_SYSTEM, self::INITIATED_SELF], true) ? $initiatedBy : self::INITIATED_SYSTEM, null];
        }

        $identity = null;

        if (!Craft::$app instanceof ConsoleApplication) {
            try {
                $identity = Craft::$app->getUser()->getIdentity();
            } catch (Throwable) {
                $identity = null;
            }
        }

        if (!$identity instanceof User || $identity->id === null) {
            return [Craft::$app instanceof ConsoleApplication ? self::INITIATED_CONSOLE : self::INITIATED_SYSTEM, null];
        }

        $isSubject = ($subjectId !== null && (int)$identity->id === $subjectId)
            || ($subjectEmail !== null && $identity->email !== null && mb_strtolower(trim($identity->email)) === mb_strtolower(trim($subjectEmail)));

        return $isSubject ? [self::INITIATED_SELF, null] : [self::INITIATED_ADMIN, (int)$identity->id];
    }

    /**
     * Returns every count, as a whole number of at least zero, in `COUNTS` order.
     *
     * @param array<string, int> $counts The counts given.
     * @return array<string, int>
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private static function _counts(array $counts): array
    {
        $result = [];

        foreach (self::COUNTS as $key) {
            $result[$key] = max(0, (int)($counts[$key] ?? 0));
        }

        return $result;
    }

    /**
     * Works out an entry's outcome and reason, as `record()` describes.
     *
     * @param array<string, int> $counts The counts.
     * @param string|null $reason The failure reason given, if any.
     * @return array{0: string, 1: string|null}
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private static function _outcome(array $counts, ?string $reason): array
    {
        if ($reason !== null) {
            $reason = in_array($reason, self::REASONS, true) ? $reason : self::REASON_ERROR;

            return [$counts['users'] > 0 ? self::OUTCOME_PARTIAL : self::OUTCOME_FAILED, $reason];
        }

        if ($counts['failed'] > 0) {
            return $counts['users'] > 0 ? [self::OUTCOME_PARTIAL, self::REASON_SOME_FAILED] : [self::OUTCOME_FAILED, self::REASON_ERROR];
        }

        if ($counts['notReached'] > 0) {
            return [self::OUTCOME_PARTIAL, self::REASON_TIME_LIMIT];
        }

        return [self::OUTCOME_COMPLETED, null];
    }
}
