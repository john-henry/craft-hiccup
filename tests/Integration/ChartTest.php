<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

use Carbon\CarbonImmutable;
use craft\helpers\Db;
use johnhenry\hiccup\Hiccup;
use johnhenry\hiccupcore\Source;

/*
 * The error page chart's range: by the hour up to 48 hours old, otherwise by the UTC day from the
 * first-seen day, never fewer than 7 days or more than 30. `sinceFirstSeen` holds only when the
 * first bucket is the first-seen day, so the caption never claims a padded or cut range starts
 * there. The helpers come from CountersTest.
 */

it('charts by the day from the first-seen day, with at least 7 and at most 30 days', function(int $daysAgo, int $buckets, bool $sinceFirstSeen, int $firstDaysAgo) {
    $now = CarbonImmutable::now('UTC');
    $id = countersTestError(['count' => 2, 'firstSeen' => Db::prepareDateForDb($now->subDays($daysAgo))]);
    countersTestDay($id, 0, 2, 2, 0);

    $t = Hiccup::getInstance()->getInbox()->getTimeline($id);

    expect($t['unit'])->toBe('day')
        ->and($t['buckets'])->toHaveCount($buckets)
        ->and($t['sinceFirstSeen'])->toBe($sinceFirstSeen)
        ->and($t['buckets'][0]['start']->format('Y-m-d'))->toBe($now->startOfDay()->subDays($firstDaysAgo)->format('Y-m-d'))
        ->and($t['buckets'][array_key_last($t['buckets'])]['start']->format('Y-m-d'))->toBe($now->format('Y-m-d'));
})->with([
    'first seen 3 days ago, padded to 7, so not from the first-seen day' => [3, 7, false, 6],
    'first seen 10 days ago' => [10, 11, true, 10],
    'first seen 30 days ago, the last 30' => [30, 30, false, 29],
    'first seen 90 days ago, the last 30' => [90, 30, false, 29],
]);

it('charts a 47-hour-old error by the hour and a 49-hour-old one by the day', function(int $hoursAgo, string $unit, int $buckets, bool $sinceFirstSeen) {
    $now = CarbonImmutable::now('UTC');
    $id = countersTestError(['count' => 1, 'firstSeen' => Db::prepareDateForDb($now->subHours($hoursAgo))]);
    countersTestHour($id, $hoursAgo, 1);
    countersTestDay($id, (int)$now->startOfDay()->diffInDays($now->subHours($hoursAgo)->startOfDay(), true), 1, 1, 0);

    $t = Hiccup::getInstance()->getInbox()->getTimeline($id);

    expect($t['unit'])->toBe($unit)
        ->and($t['sinceFirstSeen'])->toBe($sinceFirstSeen)
        ->and($t['buckets'])->toHaveCount($buckets)
        ->and(array_sum(array_column($t['buckets'], 'count')))->toBe(1);
})->with([
    '47 hours' => [47, 'hour', 48, true],
    '49 hours, padded to 7 days' => [49, 'day', 7, false],
]);

it('starts the chart at an earlier day row than the first-seen day, and scales it to the days it shows', function() {
    $now = CarbonImmutable::now('UTC');
    $id = countersTestError(['count' => 9, 'firstSeen' => Db::prepareDateForDb($now->subDays(9))]);
    countersTestDay($id, 12, 3, 3, 0);
    countersTestDay($id, 0, 6, 4, 2);

    $t = Hiccup::getInstance()->getInbox()->getTimeline($id);

    expect($t['buckets'])->toHaveCount(13)
        ->and($t['sinceFirstSeen'])->toBeFalse()
        ->and($t['buckets'][0])->toMatchArray(['count' => 3, 'people' => 3, 'bots' => 0])
        ->and($t['max'])->toBe(6)
        ->and(array_sum(array_column($t['buckets'], 'count')))->toBe(9);
});

it('leaves a day row older than the 30 days out of the bars and the scale', function() {
    $now = CarbonImmutable::now('UTC');
    $id = countersTestError(['count' => 52, 'firstSeen' => Db::prepareDateForDb($now->subDays(60))]);
    countersTestDay($id, 40, 50, 50, 0);
    countersTestDay($id, 1, 2, 1, 1);

    $t = Hiccup::getInstance()->getInbox()->getTimeline($id);

    expect($t['buckets'])->toHaveCount(30)
        ->and($t['sinceFirstSeen'])->toBeFalse()
        ->and($t['max'])->toBe(2)
        ->and(array_sum(array_column($t['buckets'], 'count')))->toBe(2);
});

it('keeps counts only for a console error charted by the day from its first-seen day', function() {
    $now = CarbonImmutable::now('UTC');
    $id = countersTestError(['source' => Source::CONSOLE, 'statusCode' => null, 'count' => 3, 'firstSeen' => Db::prepareDateForDb($now->subDays(5))]);
    countersTestDay($id, 5, 3, 0, 0);

    $t = Hiccup::getInstance()->getInbox()->getTimeline($id);

    expect($t['buckets'])->toHaveCount(7)
        ->and($t['buckets'][1]['start']->format('Y-m-d'))->toBe($now->subDays(5)->format('Y-m-d'))
        ->and($t['buckets'][1])->toMatchArray(['count' => 3, 'people' => null, 'bots' => null]);
});
