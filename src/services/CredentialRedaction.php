<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

namespace johnhenry\hiccup\services;

use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\helpers\Db;
use craft\helpers\Json;
use johnhenry\hiccup\capture\Craft5Capture;
use johnhenry\hiccup\records\ErrorRecord;
use johnhenry\hiccup\records\ErrorTagRecord;
use johnhenry\hiccup\records\ErrorUserRecord;
use johnhenry\hiccup\records\OccurrenceRecord;
use johnhenry\hiccupcore\Occurrence;
use johnhenry\hiccupcore\OccurrenceFactory;
use johnhenry\hiccupcore\Redactor;
use johnhenry\hiccupcore\RequestSnapshot;
use Throwable;
use yii\db\Exception as DbException;
use yii\db\Expression;

/**
 * Masks the credentials in what Hiccup stored before its current masking rules, by those rules.
 *
 * Every stored error, occurrence, affected-user row and path tag is read in
 * id order, a batch at a time, and masked as it would be if it were recorded
 * now. Nothing is deleted and fingerprints are kept as stored; only the
 * columns that change are written. A dry run counts what would change and
 * writes nothing.
 *
 * @author John Henry Donovan
 * @since 1.0.0
 */
class CredentialRedaction extends Component
{
    // =========================================================================
    // Const Properties
    // =========================================================================

    /**
     * @var int The most rows read and written at once.
     */
    public const BATCH_SIZE = 200;

    /**
     * @var string[] The tag keys whose values are page paths, masked as paths.
     */
    public const PATH_TAG_KEYS = ['path', 'form-page'];

    /**
     * @var string The report key for the errors table.
     */
    public const ERRORS = 'errors';

    /**
     * @var string The report key for the stored occurrences table.
     */
    public const OCCURRENCES = 'occurrences';

    /**
     * @var string The report key for the affected-users table.
     */
    public const USERS = 'users';

    /**
     * @var string The report key for the tag counts table.
     */
    public const TAGS = 'tags';

    // =========================================================================
    // Public Methods
    // =========================================================================

    /**
     * Masks the stored rows again, or counts what would change.
     *
     * Each row is written only where it still holds what was read, so a row
     * that changed while this ran, as an error does when it happens again, is
     * skipped and counted, for a later run. A path tag whose masked value is
     * already a tag of the same error is merged into it: its count is added
     * to that row and the row it came from goes, so the error's tag totals
     * stay the same. Each batch is written in a transaction of its own.
     *
     * @param bool $apply Whether to write the changes; false only counts them.
     * @return array{tables: array<string, array{checked: int, rows: int, fields: array<string, int>}>, merged: int, skipped: int} For each table, the rows read, the rows that change and how many of each column change; the tag rows merged into another; and the rows skipped because they changed while this ran.
     * @throws DbException If a query or write fails.
     * @throws Throwable If a batch's transaction fails.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public function run(bool $apply): array
    {
        $report = ['tables' => [], 'merged' => 0, 'skipped' => 0];

        $this->_scan(ErrorRecord::tableName(), self::ERRORS, ['message', 'url', 'lastChain', 'lastContext'], function(array $row): array {
            [$message, $chain] = self::_messages((string)$row['message'], $row['lastChain']);

            return [
                'message' => $message,
                'url' => self::_url($row['url']),
                'lastChain' => $chain,
                'lastContext' => self::_context($row['lastContext']),
            ];
        }, $apply, $report);

        $this->_scan(OccurrenceRecord::tableName(), self::OCCURRENCES, ['message', 'url', 'chain', 'context', 'request', 'tags'], function(array $row): array {
            [$message, $chain] = self::_messages((string)$row['message'], $row['chain']);

            return [
                'message' => $message,
                'url' => self::_url($row['url']),
                'chain' => $chain,
                'context' => self::_context($row['context']),
                'request' => self::_request($row['request']),
                'tags' => self::_tags($row['tags']),
            ];
        }, $apply, $report);

        $this->_scan(ErrorUserRecord::tableName(), self::USERS, ['lastUrl', 'lastReferrer'], fn(array $row): array => [
            'lastUrl' => self::_url($row['lastUrl']),
            'lastReferrer' => self::_url($row['lastReferrer']),
        ], $apply, $report);

        $this->_scanTags($apply, $report);

        return $report;
    }

    // =========================================================================
    // Private Methods
    // =========================================================================

    /**
     * Reads every row of a table in id order, a batch at a time, and writes the columns its callback masks differently.
     *
     * @param string $table The table.
     * @param string $key The table's key in the report.
     * @param string[] $columns The columns to read and mask.
     * @param callable(array<string, mixed>): array<string, mixed> $remask Returns each column's masked value.
     * @param bool $apply Whether to write the changes.
     * @param array{tables: array<string, array{checked: int, rows: int, fields: array<string, int>}>, merged: int, skipped: int} $report The report, added to.
     * @return void
     * @throws DbException If a query or write fails.
     * @throws Throwable If a batch's transaction fails.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _scan(string $table, string $key, array $columns, callable $remask, bool $apply, array &$report): void
    {
        $checked = 0;
        $changedRows = 0;
        $fields = array_fill_keys($columns, 0);
        $lastId = 0;

        do {
            $rows = (new Query())
                ->select(['id', ...$columns])
                ->from($table)
                ->andWhere(['>', 'id', $lastId])
                ->orderBy(['id' => SORT_ASC])
                ->limit(self::BATCH_SIZE)
                ->all();
            $updates = [];

            foreach ($rows as $row) {
                $lastId = (int)$row['id'];
                $checked++;
                $changed = array_filter($remask($row), fn(mixed $value, string $column): bool => $value !== $row[$column], ARRAY_FILTER_USE_BOTH);

                if ($changed === []) {
                    continue;
                }

                $changedRows++;

                foreach (array_keys($changed) as $column) {
                    $fields[$column]++;
                }

                $updates[] = [$row, $changed];
            }

            if ($apply && $updates !== []) {
                $report['skipped'] += $this->_write($table, $updates);
            }
        } while (count($rows) === self::BATCH_SIZE);

        $report['tables'][$key] = ['checked' => $checked, 'rows' => $changedRows, 'fields' => $fields];
    }

    /**
     * Writes a batch of masked columns in one transaction, each row only where it still holds what was read.
     *
     * @param string $table The table.
     * @param list<array{0: array<string, mixed>, 1: array<string, mixed>}> $updates Each row as read, and its masked columns.
     * @return int How many rows were skipped because they had changed.
     * @throws Throwable If the transaction fails.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _write(string $table, array $updates): int
    {
        return (int)Craft::$app->getDb()->transaction(function() use ($table, $updates): int {
            $skipped = 0;

            foreach ($updates as [$row, $changed]) {
                $condition = ['id' => $row['id']];

                foreach (array_keys($changed) as $column) {
                    $condition[$column] = $row[$column];
                }

                if (Db::update($table, $changed, $condition, [], false) === 0) {
                    $skipped++;
                }
            }

            return $skipped;
        });
    }

    /**
     * Masks the path tag values, merging a value into one the error already has.
     *
     * @param bool $apply Whether to write the changes.
     * @param array{tables: array<string, array{checked: int, rows: int, fields: array<string, int>}>, merged: int, skipped: int} $report The report, added to.
     * @return void
     * @throws DbException If a query or write fails.
     * @throws Throwable If a batch's transaction fails.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _scanTags(bool $apply, array &$report): void
    {
        $table = ErrorTagRecord::tableName();
        $checked = 0;
        $changedRows = 0;
        $taken = [];
        $lastId = 0;

        do {
            $rows = (new Query())
                ->select(['id', 'errorId', 'tagKey', 'tagValue', 'count'])
                ->from($table)
                ->andWhere(['tagKey' => self::PATH_TAG_KEYS])
                ->andWhere(['>', 'id', $lastId])
                ->orderBy(['id' => SORT_ASC])
                ->limit(self::BATCH_SIZE)
                ->all();
            $updates = [];

            foreach ($rows as $row) {
                $lastId = (int)$row['id'];
                $checked++;
                $value = self::_path((string)$row['tagValue']);

                if ($value === $row['tagValue']) {
                    continue;
                }

                $changedRows++;
                $updates[] = [$row, $value];
            }

            if ($updates === []) {
                continue;
            }

            if ($apply) {
                [$merged, $skipped] = $this->_writeTags($updates);
                $report['merged'] += $merged;
                $report['skipped'] += $skipped;
                continue;
            }

            $report['merged'] += $this->_countMerges($updates, $taken);
        } while (count($rows) === self::BATCH_SIZE);

        $report['tables'][self::TAGS] = ['checked' => $checked, 'rows' => $changedRows, 'fields' => ['tagValue' => $changedRows]];
    }

    /**
     * Writes a batch of masked path tag values in one transaction, merging each into a row the error already has for that value.
     *
     * @param list<array{0: array<string, mixed>, 1: string}> $updates Each tag row as read, and its masked value.
     * @return array{0: int, 1: int} How many rows were merged into another, and how many were skipped because they had changed.
     * @throws Throwable If the transaction fails.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _writeTags(array $updates): array
    {
        /** @var array{0: int, 1: int} $result */
        $result = Craft::$app->getDb()->transaction(function() use ($updates): array {
            $table = ErrorTagRecord::tableName();
            $merged = 0;
            $skipped = 0;

            foreach ($updates as [$row, $value]) {
                $current = ['id' => $row['id'], 'tagValue' => $row['tagValue'], 'count' => $row['count']];
                $target = $this->_tagId((int)$row['errorId'], (string)$row['tagKey'], $value);

                if ($target === null) {
                    $skipped += Db::update($table, ['tagValue' => $value], $current, [], false) === 0 ? 1 : 0;
                    continue;
                }

                if (Db::delete($table, $current) === 0) {
                    $skipped++;
                    continue;
                }

                Db::update($table, ['count' => new Expression('[[count]] + :count', [':count' => (int)$row['count']])], ['id' => $target], [], false);
                $merged++;
            }

            return [$merged, $skipped];
        });

        return $result;
    }

    /**
     * Counts the tag rows in a batch whose masked value the error already has, or an earlier row of the run takes first.
     *
     * @param list<array{0: array<string, mixed>, 1: string}> $updates Each tag row as read, and its masked value.
     * @param array<string, true> $taken The masked values earlier rows of the run take, added to.
     * @return int
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _countMerges(array $updates, array &$taken): int
    {
        $merges = 0;

        foreach ($updates as [$row, $value]) {
            $key = $row['errorId'] . "\0" . $row['tagKey'] . "\0" . $value;

            if (isset($taken[$key]) || $this->_tagId((int)$row['errorId'], (string)$row['tagKey'], $value) !== null) {
                $merges++;
                continue;
            }

            $taken[$key] = true;
        }

        return $merges;
    }

    /**
     * Returns the id of an error's tag row for a key and value, if there is one.
     *
     * @param int $errorId The error id.
     * @param string $key The tag key.
     * @param string $value The tag value.
     * @return int|null
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _tagId(int $errorId, string $key, string $value): ?int
    {
        $id = (new Query())
            ->select(['id'])
            ->from(ErrorTagRecord::tableName())
            ->where(['errorId' => $errorId, 'tagKey' => $key, 'tagValue' => $value])
            ->scalar();

        return $id === false || $id === null ? null : (int)$id;
    }

    /**
     * Masks a stored message and its stored chain, returning the chain as JSON again only when it changed.
     *
     * @param string $message The stored message.
     * @param mixed $chainJson The stored chain JSON, or null.
     * @return array{0: string, 1: mixed} The message, and the chain JSON.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private static function _messages(string $message, mixed $chainJson): array
    {
        $chain = is_string($chainJson) ? json_decode($chainJson, true) : null;
        [$masked, $maskedChain] = OccurrenceFactory::remaskMessages($message, is_array($chain) ? $chain : []);

        return [$masked, is_array($chain) && $maskedChain !== $chain ? Json::encode($maskedChain) : $chainJson];
    }

    /**
     * Masks a stored address as a recorded one is masked.
     *
     * @param mixed $url The stored address, or null.
     * @return mixed
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private static function _url(mixed $url): mixed
    {
        return is_string($url) ? Redactor::text(Redactor::url($url)) : $url;
    }

    /**
     * Masks a stored path tag value as a recorded one is masked.
     *
     * @param string $path The stored path.
     * @return string
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private static function _path(string $path): string
    {
        return mb_substr(Redactor::maskPath($path), 0, Occurrence::MAX_TAG_VALUE_LENGTH);
    }

    /**
     * Masks a stored environment's queue job description and console arguments, returning it as JSON again only when it changed.
     *
     * @param mixed $json The stored environment JSON, or null.
     * @return mixed
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private static function _context(mixed $json): mixed
    {
        $context = is_string($json) ? json_decode($json, true) : null;

        if (!is_array($context)) {
            return $json;
        }

        $masked = $context;

        if (is_string($context['job']['description'] ?? null)) {
            $masked['job']['description'] = Craft5Capture::maskJobDescription($context['job']['description']);
        }

        if (is_array($context['command']['arguments'] ?? null)) {
            $masked['command']['arguments'] = array_map(
                fn(mixed $argument): mixed => is_string($argument) ? Craft5Capture::maskArgument($argument) : $argument,
                $context['command']['arguments'],
            );
        }

        return $masked === $context ? $json : Json::encode($masked);
    }

    /**
     * Masks a stored request snapshot, returning it as JSON again only when it changed.
     *
     * @param mixed $json The stored snapshot JSON, or null.
     * @return mixed
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private static function _request(mixed $json): mixed
    {
        $request = is_string($json) ? json_decode($json, true) : null;

        if (!is_array($request)) {
            return $json;
        }

        $masked = RequestSnapshot::remask($request);

        return $masked === $request ? $json : Json::encode($masked);
    }

    /**
     * Masks the path values among a stored occurrence's tags, returning them as JSON again only when they changed.
     *
     * @param mixed $json The stored tags JSON, or null.
     * @return mixed
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private static function _tags(mixed $json): mixed
    {
        $tags = is_string($json) ? json_decode($json, true) : null;

        if (!is_array($tags)) {
            return $json;
        }

        $masked = $tags;

        foreach (self::PATH_TAG_KEYS as $key) {
            if (is_array($tags[$key] ?? null)) {
                $masked[$key] = array_map(fn(mixed $value): mixed => is_string($value) ? self::_path($value) : $value, $tags[$key]);
            }
        }

        return $masked === $tags ? $json : Json::encode($masked);
    }
}
