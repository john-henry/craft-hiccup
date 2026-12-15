<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

// Error, day and hour row helpers shared by CountersTest, ChartTest and ErrorPageTest.

use Carbon\CarbonImmutable;
use craft\helpers\Db;
use craft\helpers\Json;
use craft\helpers\StringHelper;
use johnhenry\hiccup\records\ErrorDayRecord;
use johnhenry\hiccup\records\ErrorRecord;
use johnhenry\hiccup\storage\DbErrorStore;
use johnhenry\hiccupcore\Status;

/**
 * Inserts an error row.
 *
 * @param array<string, mixed> $attributes Column overrides.
 * @return int The error id.
 */
function countersTestError(array $attributes = []): int
{
    $now = CarbonImmutable::now('UTC');

    Db::insert(ErrorRecord::tableName(), array_merge([
        'fingerprint' => sha1(StringHelper::randomString(20)),
        'class' => 'App\\Library\\CounterException',
        'message' => 'The counter fell over',
        'file' => 'plugins/craft-hiccup/tests/Integration/CountersTest.php',
        'line' => 20,
        'source' => 'web',
        'statusCode' => 500,
        'environment' => 'production',
        'status' => Status::UNRESOLVED,
        'count' => 3,
        'userCount' => 0,
        'anonymousCount' => 3,
        'firstSeen' => Db::prepareDateForDb($now->subDays(3)),
        'lastSeen' => Db::prepareDateForDb($now),
        'lastFrames' => Json::encode([]),
        'dateCreated' => Db::prepareDateForDb($now),
        'dateUpdated' => Db::prepareDateForDb($now),
        'uid' => StringHelper::UUID(),
    ], $attributes));

    return (int)Craft::$app->getDb()->getLastInsertID(ErrorRecord::tableName());
}

/**
 * Inserts a day row.
 *
 * @param int $errorId The error id.
 * @param int $daysAgo How many UTC days before today.
 * @param int $count The occurrences.
 * @param int $people The occurrences from people.
 * @param int $bots The occurrences from bots.
 * @return void
 */
function countersTestDay(int $errorId, int $daysAgo, int $count, int $people, int $bots): void
{
    Db::insert(ErrorDayRecord::tableName(), [
        'errorId' => $errorId,
        'day' => CarbonImmutable::now('UTC')->startOfDay()->subDays($daysAgo)->format('Y-m-d'),
        'count' => $count,
        'people' => $people,
        'bots' => $bots,
    ]);
}

/**
 * Inserts an hour row.
 *
 * @param int $errorId The error id.
 * @param int $hoursAgo How many hours before now.
 * @param int $count The occurrences.
 * @return void
 */
function countersTestHour(int $errorId, int $hoursAgo, int $count = 1): void
{
    Db::insert(DbErrorStore::HOURS_TABLE, [
        'errorId' => $errorId,
        'hour' => Db::prepareDateForDb(CarbonImmutable::now('UTC')->subHours($hoursAgo)->startOfHour()),
        'count' => $count,
        'people' => $count,
        'bots' => 0,
    ]);
}
