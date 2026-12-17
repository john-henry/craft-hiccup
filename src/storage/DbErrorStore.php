<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

namespace johnhenry\hiccup\storage;

use Craft;
use craft\db\Connection;
use craft\db\Query;
use craft\helpers\App;
use craft\helpers\Db;
use craft\helpers\Json;
use DateTimeZone;
use johnhenry\hiccup\helpers\EnvironmentContext;
use johnhenry\hiccup\records\ActivityRecord;
use johnhenry\hiccup\records\ErrorDayRecord;
use johnhenry\hiccup\records\ErrorRecord;
use johnhenry\hiccup\records\ErrorTagRecord;
use johnhenry\hiccup\records\ErrorUserRecord;
use johnhenry\hiccup\records\OccurrenceRecord;
use johnhenry\hiccup\services\Alerts;
use johnhenry\hiccupcore\ErrorStore;
use johnhenry\hiccupcore\Occurrence;
use johnhenry\hiccupcore\RecordResult;
use johnhenry\hiccupcore\Source;
use johnhenry\hiccupcore\Status;
use johnhenry\hiccupcore\Visitor;
use PDO;
use PDOException;
use Throwable;
use yii\base\ErrorException;
use yii\base\Event;
use yii\base\InvalidConfigException;
use yii\db\Exception as DbException;
use yii\db\Expression;
use yii\db\Transaction;

/**
 * Stores occurrences in the plugin's tables, grouped by fingerprint.
 *
 * Writes go through a connection of their own, so a row survives when the
 * request rolls back a transaction that was open as the exception was thrown.
 * It is built from the app's `db` component definition rather than cloned,
 * because a clone drops the definition's event handlers, such as the
 * `afterOpen` handler that sets the PostgreSQL `search_path`. After a failed
 * write it is closed and dropped. When the failure was the server ending the
 * session of a connection that was open already, the write is tried once more
 * on a fresh connection; a connection that fails to open is never retried.
 * A session that ends during the commit may have committed already, so that
 * occurrence can be counted twice.
 *
 * Every write for one occurrence runs in one transaction. The error row's
 * upsert takes its row lock first, so concurrent occurrences of the same error
 * queue behind it, and the reads that work out what happened see only this
 * occurrence's change.
 *
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */
class DbErrorStore implements ErrorStore
{
    // =========================================================================
    // Const Properties
    // =========================================================================

    /**
     * @var string The activity action for an error's first occurrence.
     */
    public const ACTION_FIRST_SEEN = 'first-seen';

    /**
     * @var string The activity action for an error that came back.
     */
    public const ACTION_REOPENED = 'reopened';

    /**
     * @var string The table of per-hour counts, one row per error and UTC hour.
     */
    public const HOURS_TABLE = '{{%hiccup_error_hours}}';

    /**
     * @var int The longest a stored tag key may be, matching its column.
     */
    private const MAX_TAG_KEY_LENGTH = 50;

    /**
     * @var int How long opening the store's own connection may take, in seconds.
     */
    private const CONNECT_TIMEOUT_SECONDS = 2;

    /**
     * @var int How long a write on the store's own connection waits for a row lock, in seconds.
     */
    private const LOCK_TIMEOUT_SECONDS = 5;

    /**
     * @var list<int> MySQL client error codes for a session the server has ended: 2006 (server has gone away) and 2013 (lost connection).
     */
    private const CONNECTION_LOST_CODES = [2006, 2013];

    /**
     * @var list<string> PostgreSQL SQLSTATE codes for a session the server has ended: connection failure, no connection, and admin, crash and startup shutdowns.
     */
    private const CONNECTION_LOST_STATES = ['08006', '08003', '57P01', '57P02', '57P03'];

    /**
     * @var list<string> Phrases in a mysqlnd warning raised by a PDO method that mean the session is gone.
     */
    private const LOST_SESSION_WARNINGS = [
        'server has gone away',
        'Lost connection',
        'Broken pipe',
        'Error while sending',
        'Premature end of data',
        'Error reading result set\'s header',
    ];

    // =========================================================================
    // Public Properties
    // =========================================================================

    /**
     * @var string[] The alert channels that are on, as `Alerts::CHANNEL_*` constants. A new or reopened error is marked pending on these alone.
     */
    public array $alertChannels = [];

    /**
     * @var Connection|null The connection writes go through. When null, the first write opens one of its own.
     */
    public ?Connection $db = null;

    /**
     * @var int How many of an error's newest occurrence rows are kept. Older ones are deleted as each new one is stored.
     */
    public int $occurrencesPerError = 50;

    // =========================================================================
    // Private Properties
    // =========================================================================

    /**
     * @var Connection|null The connection this store opened itself, which it may close. A connection set on `db` is never closed here.
     */
    private ?Connection $_ownDb = null;

    // =========================================================================
    // Public Methods
    // =========================================================================

    /**
     * @inheritdoc
     *
     * @param Occurrence $o The occurrence to store.
     * @param array<string, mixed>|null $lastContext The environment it happened in, from `EnvironmentContext::capture()`. Null keeps the stored one.
     * @param array<string, mixed>|null $request The request snapshot, from `RequestSnapshot::build()`, for a web occurrence.
     * @param array{verdict: string, reasons: list<string>}|null $visitor The visitor verdict, from `VisitorClassifier::classify()`. Null stores none.
     * @param string|null $area Where a web occurrence happened, one of the `EnvironmentContext::AREA_*` constants. Null counts it as neither.
     * @return RecordResult What the store did with it.
     * @throws DbException If a write fails.
     * @throws InvalidConfigException If the app's `db` component does not build a Craft connection.
     * @throws Throwable If the transaction cannot be committed.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function record(Occurrence $o, ?array $lastContext = null, ?array $request = null, ?array $visitor = null, ?string $area = null): RecordResult
    {
        $ownConnection = $this->db === null || $this->db === $this->_ownDb;
        $wasOpen = $this->_ownDb?->getIsActive() === true;

        try {
            return $this->_attempt($o, $lastContext, $request, $visitor, $area);
        } catch (Throwable $e) {
            if (!$ownConnection || !$wasOpen || !$this->_isConnectionLost($e)) {
                throw $e;
            }
        }

        return $this->_attempt($o, $lastContext, $request, $visitor, $area);
    }

    /**
     * Returns the connection errors are written through, which is outside any transaction the request has open.
     *
     * @return Connection
     * @throws InvalidConfigException If the app's `db` component does not build a Craft connection.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public function getConnection(): Connection
    {
        return $this->_getDb();
    }

    /**
     * Deletes an error's stored occurrences beyond the newest few.
     *
     * The newest rows have the highest ids, so everything below the id of the
     * last row to keep goes, in one statement.
     *
     * @param int $errorId The error's ID.
     * @param int $keep How many of the newest to keep, at least one.
     * @param Connection|null $db The connection, or null for the app's.
     * @return int How many occurrences were deleted.
     * @throws DbException If the read or the delete fails.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public static function keepNewestOccurrences(int $errorId, int $keep, ?Connection $db = null): int
    {
        $oldestKept = (new Query())
            ->select(['id'])
            ->from(OccurrenceRecord::tableName())
            ->where(['errorId' => $errorId])
            ->orderBy(['id' => SORT_DESC])
            ->offset(max(1, $keep) - 1)
            ->limit(1)
            ->scalar($db);

        if (!is_numeric($oldestKept)) {
            return 0;
        }

        return Db::delete(OccurrenceRecord::tableName(), [
            'and',
            ['errorId' => $errorId],
            ['<', 'id', (int)$oldestKept],
        ], [], $db);
    }

    // =========================================================================
    // Private Methods
    // =========================================================================

    /**
     * Writes one occurrence in a transaction, abandoning the connection if it fails.
     *
     * @param Occurrence $o The occurrence to store.
     * @param array<string, mixed>|null $lastContext The environment it happened in, or null to keep the stored one.
     * @param array<string, mixed>|null $request The request snapshot, if any.
     * @param array{verdict: string, reasons: list<string>}|null $visitor The visitor verdict, if one was worked out.
     * @param string|null $area Where a web occurrence happened, or null for neither.
     * @return RecordResult
     * @throws DbException If a write fails.
     * @throws InvalidConfigException If the app's `db` component does not build a Craft connection.
     * @throws Throwable If the transaction cannot be committed.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _attempt(Occurrence $o, ?array $lastContext, ?array $request, ?array $visitor, ?string $area): RecordResult
    {
        $db = $this->_getDb();
        $transaction = null;

        try {
            $transaction = $db->beginTransaction();
            $result = $this->_write($db, $o, $lastContext, $request, $visitor, $area);
            $transaction->commit();

            return $result;
        } catch (Throwable $e) {
            $this->_abandon($db, $transaction);

            throw $e;
        }
    }

    /**
     * Returns whether a failure means the server ended the session, so the same write on a fresh connection can succeed.
     *
     * A long-running worker keeps its connection idle between errors, and the
     * server's idle timeout can end it in the meantime. Any other failure is
     * not retried, because it would fail the same way again. The driver's
     * error codes count, and so does the PHP warning mysqlnd raises when it
     * writes to a closed socket, which Yii turns into an `ErrorException`
     * with no code: its message starts with the PDO method that failed. A
     * failed write's own message is never read, since it carries the SQL and
     * bound values, which can be a stored message that reads like a lost
     * session.
     *
     * @param Throwable $e The failure.
     * @return bool
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _isConnectionLost(Throwable $e): bool
    {
        for ($current = $e; $current !== null; $current = $current->getPrevious()) {
            if ($current instanceof ErrorException && self::_isLostSessionWarning($current->getMessage())) {
                return true;
            }

            $errorInfo = match (true) {
                $current instanceof DbException, $current instanceof PDOException => $current->errorInfo ?? [],
                default => [],
            };

            if (in_array((int)($errorInfo[1] ?? 0), self::CONNECTION_LOST_CODES, true)) {
                return true;
            }

            if (in_array((string)($errorInfo[0] ?? ''), self::CONNECTION_LOST_STATES, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Returns whether a PHP warning's message is mysqlnd reporting a closed session.
     *
     * A session the server ended for idling makes mysqlnd read the server's
     * goodbye packet as the reply, which it reports as `Packets out of
     * order`, with no PDO prefix.
     *
     * @param string $message The warning's message, such as `PDOStatement::execute(): MySQL server has gone away`.
     * @return bool
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private static function _isLostSessionWarning(string $message): bool
    {
        if (str_starts_with($message, 'Packets out of order.')) {
            return true;
        }

        if (!str_starts_with($message, 'PDO')) {
            return false;
        }

        foreach (self::LOST_SESSION_WARNINGS as $phrase) {
            if (str_contains($message, $phrase)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Returns the write connection, opening one of its own on first use.
     *
     * @return Connection
     * @throws InvalidConfigException If the app's `db` component does not build a Craft connection.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _getDb(): Connection
    {
        if ($this->db === null) {
            $this->db = $this->_ownDb = $this->_createConnection();
        }

        return $this->db;
    }

    /**
     * Builds a new, unopened connection from the app's `db` component definition.
     *
     * Falls back to Craft's own database config when the app was handed a
     * ready-made connection object instead of a definition.
     *
     * @return Connection
     * @throws InvalidConfigException If the definition does not build a Craft connection.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _createConnection(): Connection
    {
        $definition = Craft::$app->getComponents()['db'] ?? null;

        if ($definition === null || (is_object($definition) && !is_callable($definition))) {
            $definition = App::dbConfig();
        }

        $db = Craft::createObject($definition);

        if (!$db instanceof Connection) {
            throw new InvalidConfigException('The `db` component must be a ' . Connection::class . '.');
        }

        // With the database down, opening the connection must fail fast: the
        // error page waits on this write.
        $db->attributes = array_replace((array)$db->attributes, [PDO::ATTR_TIMEOUT => self::CONNECT_TIMEOUT_SECONDS]);

        // The failing request may still hold row locks these writes wait on,
        // such as the user row its open transaction touched, so a write gives
        // up after a few seconds instead of holding up the error page.
        $db->on(Connection::EVENT_AFTER_OPEN, static function(Event $event): void {
            /** @var Connection $opened */
            $opened = $event->sender;

            try {
                $opened->createCommand($opened->getIsPgsql()
                    ? sprintf("SET lock_timeout = '%ds'", self::LOCK_TIMEOUT_SECONDS)
                    : sprintf('SET SESSION innodb_lock_wait_timeout = %d', self::LOCK_TIMEOUT_SECONDS))
                    ->execute();
            } catch (Throwable) {
            }
        });

        return $db;
    }

    /**
     * Rolls back after a failed write, and closes the store's own connection so the next write opens a fresh session.
     *
     * The rollback is best effort: on a session the server has ended it fails
     * too, and the original error is the one worth reporting.
     *
     * @param Connection $db The write connection.
     * @param Transaction|null $transaction The transaction, when it was begun.
     * @return void
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _abandon(Connection $db, ?Transaction $transaction): void
    {
        try {
            if ($transaction !== null && $transaction->getIsActive()) {
                $transaction->rollBack();
            }
        } catch (Throwable) {
        }

        if ($this->_ownDb === null || $db !== $this->_ownDb) {
            return;
        }

        $db->close();
        $this->_ownDb = null;

        if ($this->db === $db) {
            $this->db = null;
        }
    }

    /**
     * Writes every row for one occurrence.
     *
     * @param Connection $db The write connection.
     * @param Occurrence $o The occurrence.
     * @param array<string, mixed>|null $lastContext The occurrence's environment, or null to keep the stored one.
     * @param array<string, mixed>|null $request The request snapshot, if any.
     * @param array{verdict: string, reasons: list<string>}|null $visitor The visitor verdict, if one was worked out.
     * @param string|null $area Where a web occurrence happened, or null for neither.
     * @return RecordResult
     * @throws DbException If a write fails.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _write(Connection $db, Occurrence $o, ?array $lastContext, ?array $request, ?array $visitor, ?string $area): RecordResult
    {
        $now = (string)Db::prepareDateForDb($o->occurredAt);
        $tags = $this->_normaliseTagKeys($o->tags);

        // The verdict is the classifier's alone, so a `visitor` tag given with the occurrence is replaced or dropped.
        unset($tags['visitor']);

        if ($visitor !== null) {
            $tags['visitor'] = [$visitor['verdict']];
        }

        $split = $this->_split($visitor);
        $chain = $o->chain === [] ? null : Json::encode($o->chain);
        $errorId = $this->_upsertError($db, $o, $tags['plugin'][0] ?? null, $now, $lastContext, $area, $chain);

        $count = (int)(new Query())
            ->select(['count'])
            ->from(ErrorRecord::tableName())
            ->where(['id' => $errorId])
            ->scalar($db);

        // Counts only ever grow by one per occurrence, so a count of one means
        // the upsert inserted the row.
        $isNew = $count === 1;
        $reopened = !$isNew && $this->_reopen($db, $errorId, $now);

        $this->_upsertDay($db, $errorId, $o, $split);
        $this->_upsertHour($db, $errorId, $o, $split);

        if ($o->userContext !== null) {
            $this->_upsertUser($db, $errorId, $o, $now);
        }

        $this->_upsertTags($db, $errorId, $tags);
        $this->_insertOccurrence($db, $errorId, $o, $now, $tags, $lastContext, $request, $visitor, $chain);
        $this->_trimOccurrences($db, $errorId);

        if ($isNew) {
            $this->_logActivity($db, $errorId, self::ACTION_FIRST_SEEN, $now);
        }

        if ($reopened) {
            $this->_logActivity($db, $errorId, self::ACTION_REOPENED, $now);
        }

        return new RecordResult($errorId, $isNew, $reopened);
    }

    /**
     * Inserts the error row, or adds the occurrence to the existing one, and returns its ID.
     *
     * The row describes the latest occurrence: its message, URL, status code,
     * frames, environment and plugin are replaced each time, so the plugin is
     * cleared when the latest occurrence names none. The source stays the
     * first occurrence's.
     *
     * @param Connection $db The write connection.
     * @param Occurrence $o The occurrence.
     * @param string|null $plugin The attributed plugin handle, from the `plugin` tag.
     * @param string $now The occurrence time, formatted for the database.
     * @param array<string, mixed>|null $lastContext The occurrence's environment, or null to keep the stored one.
     * @param string|null $area Where a web occurrence happened, or null for neither.
     * @param string|null $chain The exception chain as JSON, or null when there is none.
     * @return int
     * @throws DbException If the write fails.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _upsertError(Connection $db, Occurrence $o, ?string $plugin, string $now, ?array $lastContext, ?string $area, ?string $chain): int
    {
        $signedIn = $o->userContext === null ? 0 : 1;
        $anonymous = $o->userContext === null && $o->source === Source::WEB ? 1 : 0;
        $site = $area === EnvironmentContext::AREA_SITE ? 1 : 0;
        $cp = $area === EnvironmentContext::AREA_CP ? 1 : 0;
        $frames = Json::encode($o->frames);
        $context = $lastContext === null ? null : Json::encode($lastContext);

        $update = [
            'count' => $this->_increment(ErrorRecord::tableName(), 'count'),
            'signedInCount' => $this->_increment(ErrorRecord::tableName(), 'signedInCount', $signedIn),
            'anonymousCount' => $this->_increment(ErrorRecord::tableName(), 'anonymousCount', $anonymous),
            'siteCount' => $this->_increment(ErrorRecord::tableName(), 'siteCount', $site),
            'cpCount' => $this->_increment(ErrorRecord::tableName(), 'cpCount', $cp),
            'message' => $o->message,
            'url' => $o->url,
            'statusCode' => $o->statusCode,
            'environment' => $o->environment,
            'lastSeen' => $now,
            'lastFrames' => $frames,
            'lastChain' => $chain,
            'plugin' => $plugin,
        ];

        if ($context !== null) {
            $update['lastContext'] = $context;
        }

        Db::upsert(ErrorRecord::tableName(), [
            'fingerprint' => $o->fingerprint,
            'class' => $o->class,
            'message' => $o->message,
            'file' => $o->file,
            'line' => $o->line,
            'source' => $o->source,
            'url' => $o->url,
            'statusCode' => $o->statusCode,
            'environment' => $o->environment,
            'status' => Status::UNRESOLVED,
            'count' => 1,
            'userCount' => 0,
            'signedInCount' => $signedIn,
            'anonymousCount' => $anonymous,
            'siteCount' => $site,
            'cpCount' => $cp,
            'firstSeen' => $now,
            'lastSeen' => $now,
            'lastFrames' => $frames,
            'lastChain' => $chain,
            'lastContext' => $context,
            'plugin' => $plugin,
            ...$this->_pendingFlags(),
        ], $update, [], true, $db);

        return (int)(new Query())
            ->select(['id'])
            ->from(ErrorRecord::tableName())
            ->where(['fingerprint' => $o->fingerprint])
            ->scalar($db);
    }

    /**
     * Returns the pending flags a new or reopened error sets: one for each alert channel that is on.
     *
     * A channel that is off sets nothing, so turning it on later doesn't send
     * an alert for every error recorded while it was off.
     *
     * @return array<string, true> The pending columns, by name.
     *
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _pendingFlags(): array
    {
        $flags = [];

        foreach ($this->alertChannels as $channel) {
            $column = Alerts::CHANNEL_COLUMNS[$channel]['pending'] ?? null;

            if ($column !== null) {
                $flags[$column] = true;
            }
        }

        return $flags;
    }

    /**
     * Returns an expression that adds to a column's current value, naming the column with its table.
     *
     * In an upsert's update part PostgreSQL has both the target row and
     * `EXCLUDED` in scope, so a bare column name is ambiguous there. MySQL
     * accepts the qualified name too.
     *
     * @param string $table The table, as `{{%name}}`.
     * @param string $column The column.
     * @param int $by How much to add.
     * @return Expression
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _increment(string $table, string $column, int $by = 1): Expression
    {
        return new Expression($table . '.[[' . $column . ']] + ' . $by);
    }

    /**
     * Moves a resolved error, or a snoozed one whose snooze has run out, back to unresolved.
     *
     * The status test sits in the update's condition, so the row changes only
     * when it actually reopens and the affected-row count is one on every driver.
     *
     * @param Connection $db The write connection.
     * @param int $errorId The error's ID.
     * @param string $now The occurrence time, formatted for the database.
     * @return bool Whether the error reopened.
     * @throws DbException If the write fails.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _reopen(Connection $db, int $errorId, string $now): bool
    {
        $affected = Db::update(ErrorRecord::tableName(), [
            'status' => Status::UNRESOLVED,
            'snoozedUntil' => null,
            ...$this->_pendingFlags(),
        ], [
            'and',
            ['id' => $errorId],
            [
                'or',
                ['status' => Status::RESOLVED],
                ['and', ['status' => Status::SNOOZED], ['<', 'snoozedUntil', $now]],
            ],
        ], [], true, $db);

        return $affected === 1;
    }

    /**
     * Returns whether the occurrence counts as one from people, from bots, or from a console command, queue job or log message.
     *
     * Bot and possible-bot verdicts count as bots, signed-in and likely-human
     * verdicts as people, and the `system` verdict as system. An occurrence
     * stored with no verdict counts as none of them, so it shows as not
     * classified.
     *
     * @param array{verdict: string, reasons: list<string>}|null $visitor The visitor verdict, if one was worked out.
     * @return array{people: int, bots: int, system: int} One or zero for each.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _split(?array $visitor): array
    {
        $verdict = $visitor['verdict'] ?? null;

        return [
            'people' => in_array($verdict, Visitor::PEOPLE, true) ? 1 : 0,
            'bots' => in_array($verdict, Visitor::BOTS, true) ? 1 : 0,
            'system' => $verdict === Visitor::SYSTEM ? 1 : 0,
        ];
    }

    /**
     * Counts the occurrence against its UTC day.
     *
     * @param Connection $db The write connection.
     * @param int $errorId The error's ID.
     * @param Occurrence $o The occurrence.
     * @param array{people: int, bots: int, system: int} $split Whether it counts as people, bots or system.
     * @return void
     * @throws DbException If the write fails.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _upsertDay(Connection $db, int $errorId, Occurrence $o, array $split): void
    {
        $this->_upsertBucket($db, ErrorDayRecord::tableName(), 'day', $errorId, $o->occurredAt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d'), $split);
    }

    /**
     * Adds the occurrence to one day or hour row, split by visitor kind.
     *
     * @param Connection $db The write connection.
     * @param string $table The day or hour table.
     * @param string $column The bucket column, `day` or `hour`.
     * @param int $errorId The error's ID.
     * @param string $bucket The bucket's value, formatted for the database.
     * @param array{people: int, bots: int, system: int} $split Whether it counts as people, bots or system.
     * @return void
     * @throws DbException If the write fails.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _upsertBucket(Connection $db, string $table, string $column, int $errorId, string $bucket, array $split): void
    {
        Db::upsert($table, [
            'errorId' => $errorId,
            $column => $bucket,
            'count' => 1,
            ...$split,
        ], [
            'count' => $this->_increment($table, 'count'),
            'people' => $this->_increment($table, 'people', $split['people']),
            'bots' => $this->_increment($table, 'bots', $split['bots']),
            'system' => $this->_increment($table, 'system', $split['system']),
        ], [], false, $db);
    }

    /**
     * Counts the occurrence against its UTC hour.
     *
     * @param Connection $db The write connection.
     * @param int $errorId The error's ID.
     * @param Occurrence $o The occurrence.
     * @param array{people: int, bots: int, system: int} $split Whether it counts as people, bots or system.
     * @return void
     * @throws DbException If the write fails.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _upsertHour(Connection $db, int $errorId, Occurrence $o, array $split): void
    {
        $this->_upsertBucket($db, self::HOURS_TABLE, 'hour', $errorId, $o->occurredAt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:00:00'), $split);
    }

    /**
     * Records the occurrence against its user, counting the user on the error the first time.
     *
     * A stub row left by retention keeps its count, so a user who comes back
     * after their details were let go fills the stub in again and is not
     * counted twice.
     *
     * @param Connection $db The write connection.
     * @param int $errorId The error's ID.
     * @param Occurrence $o The occurrence, which has a user context.
     * @param string $now The occurrence time, formatted for the database.
     * @return void
     * @throws DbException If a write fails.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _upsertUser(Connection $db, int $errorId, Occurrence $o, string $now): void
    {
        $context = $o->userContext;

        if ($context === null) {
            return;
        }

        $details = [
            'lastSeen' => $now,
            'lastUrl' => $o->url,
            'lastMethod' => mb_substr($context->method, 0, 10),
            'lastReferrer' => $context->referrer,
            'groupHandles' => Json::encode(array_values($context->groupHandles)),
            'plan' => $context->plan === null ? null : mb_substr($context->plan, 0, 255),
            'cartId' => $context->cartId,
            'orderId' => $context->orderId,
        ];

        Db::upsert(ErrorUserRecord::tableName(), [
            'errorId' => $errorId,
            'userId' => $context->userId,
            'count' => 1,
            'firstSeen' => $now,
            ...$details,
        ], [
            'count' => $this->_increment(ErrorUserRecord::tableName(), 'count'),
            ...$details,
        ], [], false, $db);

        $count = (int)(new Query())
            ->select(['count'])
            ->from(ErrorUserRecord::tableName())
            ->where(['errorId' => $errorId, 'userId' => $context->userId])
            ->scalar($db);

        if ($count !== 1) {
            return;
        }

        Db::update(ErrorRecord::tableName(), [
            'userCount' => $this->_increment(ErrorRecord::tableName(), 'userCount'),
        ], ['id' => $errorId], [], false, $db);
    }

    /**
     * Counts each tag value, folding new values into `(other)` once a key is full for this error.
     *
     * @param Connection $db The write connection.
     * @param int $errorId The error's ID.
     * @param array<string, list<string>> $tags The occurrence's tags, with normalised keys.
     * @return void
     * @throws DbException If a write fails.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _upsertTags(Connection $db, int $errorId, array $tags): void
    {
        foreach ($tags as $key => $values) {
            $stored = (new Query())
                ->select(['tagValue'])
                ->from(ErrorTagRecord::tableName())
                ->where(['errorId' => $errorId, 'tagKey' => $key])
                ->column($db);
            $distinct = count(array_diff($stored, [Occurrence::OTHER_TAG_VALUE]));
            $counted = [];

            foreach ($values as $value) {
                if ($value !== Occurrence::OTHER_TAG_VALUE && !in_array($value, $stored, true)) {
                    if ($distinct >= Occurrence::MAX_TAG_VALUES) {
                        $value = Occurrence::OTHER_TAG_VALUE;
                    } else {
                        $stored[] = $value;
                        $distinct++;
                    }
                }

                $counted[$value] = true;
            }

            foreach (array_keys($counted) as $value) {
                Db::upsert(ErrorTagRecord::tableName(), [
                    'errorId' => $errorId,
                    'tagKey' => $key,
                    'tagValue' => (string)$value,
                    'count' => 1,
                ], [
                    'count' => $this->_increment(ErrorTagRecord::tableName(), 'count'),
                ], [], false, $db);
            }
        }
    }

    /**
     * Lowercases and shortens tag keys, merging values whose keys then match.
     *
     * @param array<string, list<string>> $tags The occurrence's tags.
     * @return array<string, list<string>>
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _normaliseTagKeys(array $tags): array
    {
        $normalised = [];

        foreach ($tags as $key => $values) {
            $key = mb_substr(mb_strtolower((string)$key), 0, self::MAX_TAG_KEY_LENGTH);

            foreach ($values as $value) {
                $normalised[$key][] = (string)$value;
            }
        }

        return $normalised;
    }

    /**
     * Stores the occurrence's own row, with its trace, environment, tags and request.
     *
     * @param Connection $db The write connection.
     * @param int $errorId The error's ID.
     * @param Occurrence $o The occurrence.
     * @param string $now The occurrence time, formatted for the database.
     * @param array<string, list<string>> $tags The occurrence's tags, with normalised keys.
     * @param array<string, mixed>|null $context The occurrence's environment.
     * @param array<string, mixed>|null $request The request snapshot, if any.
     * @param array{verdict: string, reasons: list<string>}|null $visitor The visitor verdict, if one was worked out.
     * @param string|null $chain The exception chain as JSON, or null when there is none.
     * @return void
     * @throws DbException If the write fails.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _insertOccurrence(
        Connection $db,
        int $errorId,
        Occurrence $o,
        string $now,
        array $tags,
        ?array $context,
        ?array $request,
        ?array $visitor,
        ?string $chain,
    ): void {
        Db::insert(OccurrenceRecord::tableName(), [
            'errorId' => $errorId,
            'occurredAt' => $now,
            'source' => $o->source,
            'message' => $o->message,
            'url' => $o->url,
            'statusCode' => $o->statusCode,
            'userId' => $o->userContext?->userId,
            'frames' => Json::encode($o->frames),
            'chain' => $chain,
            'context' => $context === null ? null : Json::encode($context),
            'request' => $request === null ? null : Json::encode($request),
            'tags' => Json::encode($tags),
            'visitor' => $visitor['verdict'] ?? null,
            'visitorReasons' => ($visitor['reasons'] ?? []) === [] ? null : Json::encode($visitor['reasons']),
        ], $db);
    }

    /**
     * Deletes the error's occurrence rows beyond the newest `occurrencesPerError`.
     *
     * @param Connection $db The write connection.
     * @param int $errorId The error's ID.
     * @return void
     * @throws DbException If the delete fails.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _trimOccurrences(Connection $db, int $errorId): void
    {
        self::keepNewestOccurrences($errorId, $this->occurrencesPerError, $db);
    }

    /**
     * Adds an automatic entry to the error's activity log.
     *
     * @param Connection $db The write connection.
     * @param int $errorId The error's ID.
     * @param string $action The activity action.
     * @param string $now The occurrence time, formatted for the database.
     * @return void
     * @throws DbException If the write fails.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _logActivity(Connection $db, int $errorId, string $action, string $now): void
    {
        Db::insert(ActivityRecord::tableName(), [
            'errorId' => $errorId,
            'action' => $action,
            'dateCreated' => $now,
        ], $db);
    }
}
