<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

use Carbon\CarbonImmutable;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use craft\helpers\UrlHelper;
use johnhenry\hiccup\Hiccup;
use johnhenry\hiccup\helpers\EnvironmentContext;
use johnhenry\hiccup\records\ActivityRecord;
use johnhenry\hiccup\records\ErrorDayRecord;
use johnhenry\hiccup\records\ErrorRecord;
use johnhenry\hiccup\records\ErrorTagRecord;
use johnhenry\hiccup\services\Inbox;
use johnhenry\hiccup\storage\DbErrorStore;
use johnhenry\hiccupcore\Source;
use johnhenry\hiccupcore\Status;
use johnhenry\hiccupcore\Visitor;
use yii\log\Logger;

beforeEach(function() {
    $this->timeZone = Craft::$app->getTimeZone();
    Craft::$app->getCache()->delete(Inbox::UNRESOLVED_COUNT_CACHE_KEY);
});

afterEach(function() {
    CarbonImmutable::setTestNow();
    Craft::$app->setTimeZone($this->timeZone);
    Craft::$app->getCache()->delete(Inbox::UNRESOLVED_COUNT_CACHE_KEY);
    Hiccup::getInstance()->set('inbox', new Inbox());
});

/**
 * Freezes the clock at 10:20 UTC today, so a test can place rows on either side of
 * UTC midnight inside the last 24 hours whatever time the suite runs.
 *
 * @return CarbonImmutable The frozen time.
 */
function widgetDataTestFreeze(): CarbonImmutable
{
    $now = CarbonImmutable::now('UTC')->setTime(10, 20);
    CarbonImmutable::setTestNow($now);

    return $now;
}

/**
 * Logs a status change against an error.
 *
 * @param int $errorId The error id.
 * @param string $action The activity action.
 * @param CarbonImmutable $at When it happened.
 * @return void
 */
function widgetDataTestActivity(int $errorId, string $action, CarbonImmutable $at): void
{
    Db::insert(ActivityRecord::tableName(), [
        'errorId' => $errorId,
        'action' => $action,
        'dateCreated' => Db::prepareDateForDb($at),
    ]);
}

/**
 * Inserts an unresolved web error, first seen 30 days ago and last seen a few minutes ago, and returns its id.
 *
 * @param array<string, mixed> $attributes Column overrides. Dates may be CarbonImmutable.
 * @return int The error id.
 */
function widgetDataTestError(array $attributes = []): int
{
    $now = CarbonImmutable::now('UTC');

    foreach ($attributes as $name => $value) {
        if ($value instanceof DateTimeInterface) {
            $attributes[$name] = Db::prepareDateForDb($value);
        }
    }

    Db::insert(ErrorRecord::tableName(), array_merge([
        'fingerprint' => sha1(StringHelper::randomString(20)),
        'class' => 'App\\Widget\\GaugeException',
        'message' => 'The gauge stuck',
        'file' => 'modules/widget/Gauge.php',
        'line' => 7,
        'source' => Source::WEB,
        'environment' => 'test',
        'status' => Status::UNRESOLVED,
        'count' => 1,
        'userCount' => 0,
        'anonymousCount' => 1,
        'firstSeen' => Db::prepareDateForDb($now->subDays(30)),
        'lastSeen' => Db::prepareDateForDb($now->subMinutes(5)),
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
 * @param int|null $people The occurrences from people; all but the bots when null. Zero for occurrences the store counts as neither, as on a console error.
 * @param int $bots The occurrences from bots.
 * @return void
 */
function widgetDataTestDay(int $errorId, int $daysAgo, int $count, ?int $people = null, int $bots = 0): void
{
    Db::insert(ErrorDayRecord::tableName(), [
        'errorId' => $errorId,
        'day' => CarbonImmutable::now('UTC')->startOfDay()->subDays($daysAgo)->format('Y-m-d'),
        'count' => $count,
        'people' => $people ?? $count - $bots,
        'bots' => $bots,
    ]);
}

/**
 * Inserts an hour row.
 *
 * @param int $errorId The error id.
 * @param int $hoursAgo How many hours before the current one.
 * @param int $count The occurrences.
 * @param int $people The occurrences from people.
 * @param int $bots The occurrences from bots.
 * @return void
 */
function widgetDataTestHour(int $errorId, int $hoursAgo, int $count, int $people = 0, int $bots = 0): void
{
    Db::insert(DbErrorStore::HOURS_TABLE, [
        'errorId' => $errorId,
        'hour' => Db::prepareDateForDb(CarbonImmutable::now('UTC')->startOfHour()->subHours($hoursAgo)),
        'count' => $count,
        'people' => $people,
        'bots' => $bots,
    ]);
}

/**
 * Logs a reopening against an error.
 *
 * @param int $errorId The error id.
 * @param CarbonImmutable $at When it was reopened.
 * @return void
 */
function widgetDataTestReopened(int $errorId, CarbonImmutable $at): void
{
    widgetDataTestActivity($errorId, DbErrorStore::ACTION_REOPENED, $at);
}

/**
 * Inserts a tag row.
 *
 * @param int $errorId The error id.
 * @param string $key The tag key.
 * @param string $value The tag value.
 * @return void
 */
function widgetDataTestTag(int $errorId, string $key, string $value): void
{
    Db::insert(ErrorTagRecord::tableName(), ['errorId' => $errorId, 'tagKey' => $key, 'tagValue' => $value, 'count' => 1]);
}

/**
 * Returns the ids of the listed errors, in order.
 *
 * @param array{errors: array<int, array<string, mixed>>} $data The widget data.
 * @return int[]
 */
function widgetDataTestIds(array $data): array
{
    return array_map(fn(array $error) => $error['id'], $data['errors']);
}

/**
 * Counts the database queries a callback runs, from the profiling log.
 *
 * @param callable $callback The code to measure.
 * @return int The queries.
 */
function widgetDataTestQueries(callable $callback): int
{
    $db = Craft::$app->getDb();
    $logger = Craft::getLogger();
    $profiling = $db->enableProfiling;
    $flushInterval = $logger->flushInterval;
    $db->enableProfiling = true;
    $logger->flushInterval = PHP_INT_MAX;
    $before = count($logger->messages);

    try {
        $callback();
    } finally {
        $db->enableProfiling = $profiling;
        $logger->flushInterval = $flushInterval;
    }

    $queries = array_filter(
        array_slice($logger->messages, $before),
        fn(array $message) => $message[1] === Logger::LEVEL_PROFILE_BEGIN && str_starts_with((string)$message[2], 'yii\db\Command::'),
    );

    return count($queries);
}

it('orders new and reopened errors first', function() {
    $now = CarbonImmutable::now('UTC');
    $old = widgetDataTestError(['count' => 500, 'firstSeen' => $now->subDays(60), 'lastSeen' => $now->subMinutes(10)]);
    widgetDataTestDay($old, 3, 50);
    $new = widgetDataTestError(['firstSeen' => $now->subDays(2), 'lastSeen' => $now->subHour()]);
    widgetDataTestDay($new, 2, 1);
    $reopened = widgetDataTestError(['firstSeen' => $now->subDays(40), 'lastSeen' => $now->subHours(20)]);
    widgetDataTestReopened($reopened, $now->subDay());
    widgetDataTestDay($reopened, 1, 2);

    $inbox = Hiccup::getInstance()->getInbox();
    $data = $inbox->getWidgetData('7d', 'new', 5);

    expect(widgetDataTestIds($data))->toBe([$new, $reopened, $old])
        ->and(array_column($data['errors'], 'state'))->toBe(['new', 'reopened', null])
        ->and(widgetDataTestIds($inbox->getWidgetData('7d', 'recent', 5)))->toBe([$old, $new, $reopened]);
});

it('marks an error reopened in the period as reopened, even when it is also new', function() {
    $now = CarbonImmutable::now('UTC');
    $id = widgetDataTestError(['firstSeen' => $now->subDays(3)]);
    widgetDataTestReopened($id, $now->subDay());
    $earlier = widgetDataTestError();
    widgetDataTestReopened($earlier, $now->subDays(20));

    $data = Hiccup::getInstance()->getInbox()->getWidgetData('7d', 'new', 5);

    expect(widgetDataTestIds($data))->toBe([$id, $earlier])
        ->and(array_column($data['errors'], 'state'))->toBe(['reopened', null]);
});

it('reads an error as reopened only when a reopen is its latest status change', function() {
    $now = CarbonImmutable::now('UTC');
    $handled = widgetDataTestError(['lastSeen' => $now->subMinutes(10)]);
    widgetDataTestReopened($handled, $now->subDays(3));
    widgetDataTestActivity($handled, Inbox::ACTION_RESOLVED, $now->subDays(2));
    widgetDataTestActivity($handled, Inbox::ACTION_UNRESOLVED, $now->subDay());
    $reopened = widgetDataTestError(['lastSeen' => $now->subHour()]);
    widgetDataTestActivity($reopened, Inbox::ACTION_RESOLVED, $now->subDays(3));
    widgetDataTestReopened($reopened, $now->subDays(2));
    // A note or an issue link after the reopen leaves it reopened.
    widgetDataTestActivity($reopened, 'note', $now->subDay());

    $data = Hiccup::getInstance()->getInbox()->getWidgetData('7d', 'new', 5);

    expect(widgetDataTestIds($data))->toBe([$reopened, $handled])
        ->and(array_column($data['errors'], 'state'))->toBe(['reopened', null]);
});

it('stops counting and tagging an error as new once its status has changed', function() {
    $now = CarbonImmutable::now('UTC');
    $touched = widgetDataTestError(['firstSeen' => $now->subDays(2), 'lastSeen' => $now->subMinutes(10)]);
    widgetDataTestActivity($touched, Inbox::ACTION_RESOLVED, $now->subDay());
    widgetDataTestActivity($touched, Inbox::ACTION_UNRESOLVED, $now->subHours(20));
    $untouched = widgetDataTestError(['firstSeen' => $now->subDays(2), 'lastSeen' => $now->subHour()]);
    // Activity that isn't a status change leaves an error new.
    widgetDataTestActivity($untouched, 'note', $now->subDay());

    $data = Hiccup::getInstance()->getInbox()->getWidgetData('7d', 'new', 5);

    expect(widgetDataTestIds($data))->toBe([$untouched, $touched])
        ->and(array_column($data['errors'], 'state'))->toBe(['new', null])
        ->and($data['newCount'])->toBe(1);
});

it('leaves out a reopened error while it is snoozed, and tags it reopened once the snooze runs out', function() {
    $now = CarbonImmutable::now('UTC');
    $snoozed = widgetDataTestError(['status' => Status::SNOOZED, 'snoozedUntil' => $now->addDay()]);
    widgetDataTestActivity($snoozed, Inbox::ACTION_RESOLVED, $now->subDays(3));
    widgetDataTestReopened($snoozed, $now->subDays(2));
    widgetDataTestActivity($snoozed, 'snoozed', $now->subDay());
    $woken = widgetDataTestError(['status' => Status::SNOOZED, 'snoozedUntil' => $now->subHour(), 'lastSeen' => $now->subHour()]);
    widgetDataTestActivity($woken, Inbox::ACTION_RESOLVED, $now->subDays(3));
    widgetDataTestReopened($woken, $now->subDays(2));

    $data = Hiccup::getInstance()->getInbox()->getWidgetData('7d', 'new', 5);

    expect(widgetDataTestIds($data))->toBe([$woken])
        ->and(array_column($data['errors'], 'state'))->toBe(['reopened']);
});

it('lists none at a limit of zero or less, and twenty at most', function(int $limit, int $listed) {
    for ($i = 0; $i < 22; $i++) {
        widgetDataTestError();
    }

    $data = Hiccup::getInstance()->getInbox()->getWidgetData('7d', 'recent', $limit);

    expect(Inbox::WIDGET_MAX_LIMIT)->toBe(20)
        ->and($data['errors'])->toHaveCount($listed)
        ->and($data['unresolvedCount'])->toBe(22);
})->with([
    'zero' => [0, 0],
    'negative' => [-1, 0],
    'one' => [1, 1],
    'too many' => [999, 20],
]);

it('matches a hostile plugin filter only as the exact text', function(string $plugin) {
    widgetDataTestError(['plugin' => 'commerce']);
    widgetDataTestError();
    $exact = widgetDataTestError(['plugin' => "x' OR 1=1 --"]);

    $data = Hiccup::getInstance()->getInbox()->getWidgetData('7d', 'recent', 20, plugin: $plugin);

    expect(widgetDataTestIds($data))->toBe($plugin === "x' OR 1=1 --" ? [$exact] : [])
        ->and($data['unresolvedCount'])->toBe($plugin === "x' OR 1=1 --" ? 1 : 0);
})->with([
    'quote injection' => ["x' OR 1=1 --"],
    'wildcard' => ['*'],
    'like pattern' => ['comm%'],
    'markup' => ['<script>alert(1)</script>'],
]);

it('charts a log error with a page in the web source, its unclassified occurrences in the count only', function() {
    $web = widgetDataTestError();
    widgetDataTestDay($web, 0, 2, 1, 1);
    $log = widgetDataTestError(['source' => Source::LOG]);
    widgetDataTestTag($log, 'path', '/checkout');
    widgetDataTestDay($log, 1, 4, 0);
    $console = widgetDataTestError(['source' => Source::CONSOLE]);
    widgetDataTestDay($console, 1, 7, 0);

    $chart = Hiccup::getInstance()->getInbox()->getWidgetData('7d', 'new', 5, 'web')['chart'];

    expect($chart['buckets'][6])->toMatchArray(['count' => 2, 'people' => 1, 'bots' => 1])
        ->and($chart['buckets'][5])->toMatchArray(['count' => 4, 'people' => 0, 'bots' => 0])
        ->and(array_sum(array_column($chart['buckets'], 'count')))->toBe(6);
});

it('orders by count in the period', function() {
    $now = CarbonImmutable::now('UTC');
    $noisyOnce = widgetDataTestError(['count' => 1000, 'lastSeen' => $now->subMinutes(1)]);
    widgetDataTestDay($noisyOnce, 10, 998);
    widgetDataTestDay($noisyOnce, 1, 2);
    $noisyNow = widgetDataTestError(['count' => 10, 'lastSeen' => $now->subHours(3)]);
    widgetDataTestDay($noisyNow, 1, 5);
    widgetDataTestDay($noisyNow, 0, 3);
    $quiet = widgetDataTestError(['lastSeen' => $now->subHours(2)]);

    $data = Hiccup::getInstance()->getInbox()->getWidgetData('7d', 'count', 5);

    expect(widgetDataTestIds($data))->toBe([$noisyNow, $noisyOnce, $quiet])
        ->and(array_column($data['errors'], 'periodCount'))->toBe([8, 2, 0]);
});

it('leaves out resolved and snoozed errors', function() {
    $now = CarbonImmutable::now('UTC');
    $open = widgetDataTestError();
    widgetDataTestDay($open, 0, 2);
    $resolved = widgetDataTestError(['status' => Status::RESOLVED]);
    widgetDataTestDay($resolved, 0, 9);
    $snoozed = widgetDataTestError(['status' => Status::SNOOZED, 'snoozedUntil' => $now->addDay()]);
    widgetDataTestDay($snoozed, 0, 9);
    $woken = widgetDataTestError(['status' => Status::SNOOZED, 'snoozedUntil' => $now->subHour(), 'lastSeen' => $now->subHour()]);

    $data = Hiccup::getInstance()->getInbox()->getWidgetData('7d', 'recent', 5);

    expect(widgetDataTestIds($data))->toBe([$open, $woken])
        ->and($data['unresolvedCount'])->toBe(2)
        ->and($data['chart']['buckets'][6]['count'])->toBe(2);
});

it('filters by source, area, plugin and bots', function(array $filters, array $expected) {
    $ids = [
        'web' => widgetDataTestError(['siteCount' => 1]),
        'console' => widgetDataTestError(['source' => Source::CONSOLE]),
        'queue' => widgetDataTestError(['source' => Source::QUEUE]),
        'logPage' => widgetDataTestError(['source' => Source::LOG]),
        'logUser' => widgetDataTestError(['source' => Source::LOG, 'userCount' => 1]),
        'logBare' => widgetDataTestError(['source' => Source::LOG]),
        'cp' => widgetDataTestError(['cpCount' => 1, 'plugin' => 'commerce']),
        'botsOnly' => widgetDataTestError(['siteCount' => 1]),
    ];
    widgetDataTestTag($ids['logPage'], 'path', '/checkout');
    widgetDataTestTag($ids['botsOnly'], 'visitor', Visitor::BOT);

    $data = Hiccup::getInstance()->getInbox()->getWidgetData('7d', 'recent', 20, ...$filters);
    $names = array_map(fn(int $id) => array_search($id, $ids, true), widgetDataTestIds($data));
    sort($names);
    sort($expected);

    expect($names)->toBe($expected)
        ->and($data['unresolvedCount'])->toBe(count($expected));
})->with([
    'any source' => [[], ['web', 'console', 'queue', 'logPage', 'logUser', 'logBare', 'cp', 'botsOnly']],
    'web, with log errors that have a page or a user' => [['source' => 'web'], ['web', 'logPage', 'logUser', 'cp', 'botsOnly']],
    'console' => [['source' => 'console'], ['console']],
    'queue' => [['source' => 'queue'], ['queue']],
    'front end' => [['where' => EnvironmentContext::AREA_SITE], ['web', 'botsOnly']],
    'control panel' => [['where' => EnvironmentContext::AREA_CP], ['cp']],
    'one plugin' => [['plugin' => 'commerce'], ['cp']],
    'site code' => [['plugin' => Inbox::SITE_CODE], ['web', 'console', 'queue', 'logPage', 'logUser', 'logBare', 'botsOnly']],
    'hiding bots' => [['hideBots' => true], ['web', 'console', 'queue', 'logPage', 'logUser', 'logBare', 'cp']],
]);

it('caps the list at the limit and counts new and unresolved errors', function() {
    $now = CarbonImmutable::now('UTC');
    widgetDataTestError(['firstSeen' => $now->subDays(2)]);
    widgetDataTestError(['firstSeen' => $now->subDays(2)]);
    widgetDataTestError(['firstSeen' => $now->subDays(10)]);
    widgetDataTestError();
    widgetDataTestError();
    widgetDataTestError();
    widgetDataTestError(['lastSeen' => $now->subDays(20)]);
    widgetDataTestError(['status' => Status::RESOLVED, 'firstSeen' => $now->subDay()]);

    $inbox = Hiccup::getInstance()->getInbox();
    $data = $inbox->getWidgetData('7d', 'recent', 3);

    expect($data['errors'])->toHaveCount(3)
        ->and($data['newCount'])->toBe(2)
        ->and($data['unresolvedCount'])->toBe(7)
        ->and($data['unresolvedCount'])->toBe($inbox->getUnresolvedCount())
        ->and($inbox->getWidgetData('7d', 'recent', 20)['errors'])->toHaveCount(6)
        ->and($inbox->getWidgetData('30d', 'recent', 20)['newCount'])->toBe(3);
});

it('counts only the errors its filters match', function() {
    $now = CarbonImmutable::now('UTC');
    widgetDataTestError(['plugin' => 'commerce', 'firstSeen' => $now->subDay()]);
    widgetDataTestError(['firstSeen' => $now->subDay()]);
    widgetDataTestError();

    $data = Hiccup::getInstance()->getInbox()->getWidgetData('7d', 'new', 5, plugin: 'commerce');

    expect($data['newCount'])->toBe(1)
        ->and($data['unresolvedCount'])->toBe(1);
});

it('describes each error for its row', function() {
    $lastSeen = CarbonImmutable::now('UTC')->subHour()->startOfSecond();
    $id = widgetDataTestError([
        'class' => 'App\\Shop\\CartException',
        'message' => '<b>x</b> went wrong',
        'file' => 'modules/shop/Cart.php',
        'line' => 42,
        'lastSeen' => $lastSeen,
    ]);
    widgetDataTestDay($id, 1, 3);
    $internal = widgetDataTestError(['class' => 'log:shop', 'message' => '', 'file' => 'craft', 'line' => 0, 'lastSeen' => $lastSeen->subHour()]);
    $noFile = widgetDataTestError(['class' => 'RuntimeException', 'file' => '', 'line' => 0, 'lastSeen' => $lastSeen->subHours(2)]);

    $errors = Hiccup::getInstance()->getInbox()->getWidgetData('7d', 'recent', 5)['errors'];

    expect(array_keys($errors[0]))->toBe(['id', 'message', 'class', 'heading', 'classLabel', 'location', 'periodCount', 'lastSeen', 'state', 'url'])
        ->and($errors[0]['id'])->toBe($id)
        ->and($errors[0]['message'])->toBe('<b>x</b> went wrong')
        ->and($errors[0]['class'])->toBe('App\\Shop\\CartException')
        ->and($errors[0]['heading'])->toBe('<b>x</b> went wrong')
        ->and($errors[0]['classLabel'])->toBe('CartException')
        ->and($errors[0]['location'])->toBe('Cart.php:42')
        ->and($errors[0]['periodCount'])->toBe(3)
        ->and($errors[0]['lastSeen'])->toBeInstanceOf(DateTimeInterface::class)
        ->and($errors[0]['lastSeen']->getTimestamp())->toBe($lastSeen->getTimestamp())
        ->and($errors[0]['state'])->toBeNull()
        ->and($errors[0]['url'])->toBe(UrlHelper::cpUrl('hiccup/errors/' . $id))
        ->and($errors[1]['id'])->toBe($internal)
        ->and($errors[1]['heading'])->toBe('Logged error: shop')
        ->and($errors[1]['class'])->toBe('log:shop')
        ->and($errors[1]['classLabel'])->toBe('Log category shop')
        ->and($errors[1]['location'])->toBe('craft')
        ->and($errors[2]['id'])->toBe($noFile)
        ->and($errors[2]['location'])->toBeNull();
});

it('adds up the occurrences in the period of the errors its filters match', function() {
    $now = CarbonImmutable::now('UTC');
    widgetDataTestDay(widgetDataTestError(), 0, 5);
    $twice = widgetDataTestError();
    widgetDataTestDay($twice, 1, 2);
    widgetDataTestDay($twice, 6, 3);
    widgetDataTestDay($twice, 8, 100);
    widgetDataTestDay(widgetDataTestError(['plugin' => 'commerce']), 0, 7);
    widgetDataTestDay(widgetDataTestError(['status' => Status::RESOLVED]), 0, 50);
    widgetDataTestError(['lastSeen' => $now->subDays(20)]);

    $inbox = Hiccup::getInstance()->getInbox();

    expect($inbox->getWidgetData('7d', 'recent', 5)['occurrenceCount'])->toBe(17)
        ->and($inbox->getWidgetData('30d', 'recent', 5)['occurrenceCount'])->toBe(117)
        ->and($inbox->getWidgetData('7d', 'recent', 0, plugin: 'commerce')['occurrenceCount'])->toBe(7)
        ->and($inbox->getWidgetData('7d', 'recent', 5, plugin: 'nothing-here')['occurrenceCount'])->toBe(0);
});

it('gives the same occurrence total in the figure and the chart, today included, and counts unresolved errors outside the period', function(string $period) {
    $now = CarbonImmutable::now('UTC');
    $busy = widgetDataTestError(['firstSeen' => $now->subHours(3)]);
    widgetDataTestDay($busy, 0, 6, 4, 2);
    widgetDataTestHour($busy, 0, 6, 4, 2);
    $older = widgetDataTestError();
    widgetDataTestDay($older, 4, 3);
    widgetDataTestHour($older, 30, 3, 3);
    widgetDataTestDay($older, 20, 11);
    $quiet = widgetDataTestError(['lastSeen' => $now->subDays(45)]);
    widgetDataTestDay(widgetDataTestError(['status' => Status::RESOLVED]), 0, 40);

    $data = Hiccup::getInstance()->getInbox()->getWidgetData($period, 'count', 20);
    $chartTotal = array_sum(array_column($data['chart']['buckets'], 'count'));
    $expected = ['24h' => 6, '7d' => 9, '30d' => 20][$period];

    expect($data['occurrenceCount'])->toBe($expected)
        ->and($chartTotal)->toBe($expected)
        ->and(array_column($data['errors'], 'periodCount'))->toBe(['24h' => [6, 0], '7d' => [6, 3], '30d' => [14, 6]][$period])
        ->and(array_sum(array_column($data['errors'], 'periodCount')))->toBe($expected)
        // Today's bucket is the last one, with what today has had so far.
        ->and(end($data['chart']['buckets'])['count'])->toBe(6)
        ->and($data['unresolvedCount'])->toBe(3)
        ->and(widgetDataTestIds($data))->not->toContain($quiet)
        ->and($data['newCount'])->toBe(1);
})->with(['24h', '7d', '30d']);

it('charts each day of the period with people and bots added up', function() {
    $today = CarbonImmutable::now('UTC')->startOfDay();
    $first = widgetDataTestError();
    $second = widgetDataTestError();
    widgetDataTestDay($first, 0, 2, 1, 1);
    widgetDataTestDay($second, 0, 3);
    widgetDataTestDay($second, 2, 4, 1, 3);
    widgetDataTestDay($first, 9, 7);

    $chart = Hiccup::getInstance()->getInbox()->getWidgetData('7d', 'new', 5)['chart'];

    expect($chart['unit'])->toBe('day')
        ->and($chart['buckets'])->toHaveCount(7)
        ->and($chart['buckets'][0]['start']->format('Y-m-d H:i:s'))->toBe($today->subDays(6)->format('Y-m-d H:i:s'))
        ->and($chart['buckets'][6])->toMatchArray(['count' => 5, 'people' => 4, 'bots' => 1])
        ->and($chart['buckets'][4])->toMatchArray(['count' => 4, 'people' => 1, 'bots' => 3])
        ->and($chart['buckets'][5])->toMatchArray(['count' => 0, 'people' => 0, 'bots' => 0])
        ->and(array_sum(array_column($chart['buckets'], 'count')))->toBe(9);
});

it('adds up console, queue and log occurrences in each bucket, so the chart can tell them from the ones not classified', function() {
    $web = widgetDataTestError();
    $console = widgetDataTestError(['source' => Source::CONSOLE]);
    widgetDataTestDay($web, 0, 4, 2, 1);
    Db::insert(ErrorDayRecord::tableName(), [
        'errorId' => $console,
        'day' => CarbonImmutable::now('UTC')->startOfDay()->format('Y-m-d'),
        'count' => 2,
        'people' => 0,
        'bots' => 0,
        'system' => 2,
    ]);

    $chart = Hiccup::getInstance()->getInbox()->getWidgetData('7d', 'new', 5)['chart'];
    $console = Hiccup::getInstance()->getInbox()->getWidgetData('7d', 'new', 5, 'console')['chart'];

    expect($chart['buckets'][6])->toMatchArray(['count' => 6, 'people' => 2, 'bots' => 1, 'system' => 2])
        ->and($chart['buckets'][5])->toMatchArray(['count' => 0, 'system' => 0])
        ->and($console['buckets'][6])->toMatchArray(['count' => 2, 'people' => null, 'system' => null]);
});

it('charts thirty days for the 30 day period', function() {
    $chart = Hiccup::getInstance()->getInbox()->getWidgetData('30d', 'new', 5)['chart'];

    expect($chart['unit'])->toBe('day')
        ->and($chart['buckets'])->toHaveCount(30)
        ->and($chart['buckets'][29]['start']->format('Y-m-d'))->toBe(CarbonImmutable::now('UTC')->format('Y-m-d'));
});

it('charts only the days retention keeps, while the list still reads the whole period', function() {
    Hiccup::getInstance()->getSettings()->retentionDays = 14;
    $now = CarbonImmutable::now('UTC');

    $data = Hiccup::getInstance()->getInbox()->getWidgetData('30d', 'new', 5);
    $week = Hiccup::getInstance()->getInbox()->getWidgetData('7d', 'new', 5)['chart'];

    expect($data['chart']['buckets'])->toHaveCount(14)
        ->and($data['chart']['buckets'][0]['start']->format('Y-m-d'))->toBe($now->subDays(13)->format('Y-m-d'))
        ->and($data['chart']['buckets'][13]['start']->format('Y-m-d'))->toBe($now->format('Y-m-d'))
        ->and($data['window']['start'])->toBe($now->startOfDay()->subDays(29)->toIso8601ZuluString())
        ->and($week['buckets'])->toHaveCount(7);
});

it('charts console errors without a people and bots split', function() {
    $id = widgetDataTestError(['source' => Source::CONSOLE]);
    widgetDataTestDay($id, 0, 3, 0, 0);

    $chart = Hiccup::getInstance()->getInbox()->getWidgetData('7d', 'new', 5, 'console')['chart'];

    expect($chart['buckets'][6])->toMatchArray(['count' => 3, 'people' => null, 'bots' => null])
        ->and(array_unique(array_column($chart['buckets'], 'people')))->toBe([null]);
});

it('reports the window it read for whole days', function(string $period, int $days) {
    $now = CarbonImmutable::now('UTC');

    expect(Hiccup::getInstance()->getInbox()->getWidgetData($period, 'new', 5)['window'])
        ->toBe(['start' => $now->startOfDay()->subDays($days - 1)->toIso8601ZuluString(), 'unit' => 'day']);
})->with([
    '7 days' => ['7d', 7],
    '30 days' => ['30d', 30],
]);

it('keeps the counts, the list and the state to the same span, either side of UTC midnight', function() {
    $now = widgetDataTestFreeze();
    // 23:30 UTC yesterday: inside the last 24 hours, before today's UTC day.
    $lateYesterday = $now->startOfDay()->subMinutes(30);
    $fresh = widgetDataTestError(['firstSeen' => $lateYesterday, 'lastSeen' => $lateYesterday]);
    $reopened = widgetDataTestError(['firstSeen' => $now->subDays(40), 'lastSeen' => $lateYesterday]);
    widgetDataTestReopened($reopened, $lateYesterday);
    $today = widgetDataTestError(['firstSeen' => $now->subHour(), 'lastSeen' => $now->subHour()]);

    $covered = Hiccup::getInstance()->getInbox()->getWidgetData('24h', 'new', 5);

    expect($covered['window'])->toBe(['start' => $now->startOfHour()->subHours(23)->toIso8601ZuluString(), 'unit' => 'hour'])
        ->and($covered['newCount'])->toBe(2)
        // fresh and reopened tie on last seen, so the later id comes first.
        ->and(widgetDataTestIds($covered))->toBe([$today, $reopened, $fresh])
        ->and(array_column($covered['errors'], 'state'))->toBe(['new', 'reopened', 'new']);
});

it('takes the oldest day of the period and leaves out the day before it', function() {
    $id = widgetDataTestError();
    widgetDataTestDay($id, 6, 2, 2, 0);
    widgetDataTestDay($id, 7, 50, 50, 0);

    $data = Hiccup::getInstance()->getInbox()->getWidgetData('7d', 'count', 5);

    expect($data['errors'][0]['periodCount'])->toBe(2)
        ->and($data['chart']['buckets'][0]['count'])->toBe(2)
        ->and(array_sum(array_column($data['chart']['buckets'], 'count')))->toBe(2);
});

it('takes the oldest hour of the period and leaves out the hour before it', function() {
    $inbox = Hiccup::getInstance()->getInbox();
    $id = widgetDataTestError();
    widgetDataTestHour($id, 23, 2, 2);
    widgetDataTestHour($id, 24, 50, 50);

    $data = $inbox->getWidgetData('24h', 'count', 5);

    expect($data['errors'][0]['periodCount'])->toBe(2)
        ->and($data['chart']['buckets'][0]['count'])->toBe(2)
        ->and(array_sum(array_column($data['chart']['buckets'], 'count')))->toBe(2);
});

it('keeps the UTC periods when the system time zone is not UTC', function(string $timeZone) {
    Craft::$app->setTimeZone($timeZone);
    $now = widgetDataTestFreeze();
    $start = $now->startOfDay()->subDays(6);
    $inside = widgetDataTestError(['firstSeen' => $start, 'lastSeen' => $start]);
    $outside = widgetDataTestError(['firstSeen' => $start->subSecond(), 'lastSeen' => $start->subSecond()]);
    widgetDataTestDay($inside, 6, 3);
    widgetDataTestDay($outside, 7, 9);

    $data = Hiccup::getInstance()->getInbox()->getWidgetData('7d', 'new', 5);

    expect($data['window']['start'])->toBe($start->toIso8601ZuluString())
        ->and($data['newCount'])->toBe(1)
        ->and(widgetDataTestIds($data))->toBe([$inside])
        ->and($data['chart']['buckets'][0]['start']->format('Y-m-d H:i:s'))->toBe($start->format('Y-m-d H:i:s'))
        ->and($data['chart']['buckets'][0]['count'])->toBe(3);
})->with([
    'behind UTC' => ['America/Los_Angeles'],
    'ahead of UTC' => ['Pacific/Auckland'],
]);

it('reads the 24 hour period by the hour', function() {
    $now = CarbonImmutable::now('UTC');
    $inbox = Hiccup::getInstance()->getInbox();
    $id = widgetDataTestError(['firstSeen' => $now->subHours(2)]);
    widgetDataTestHour($id, 0, 2, 1, 1);
    widgetDataTestHour($id, 5, 3, 3);
    widgetDataTestHour($id, 30, 4, 4);
    widgetDataTestDay($id, 0, 9, 9, 0);

    $data = $inbox->getWidgetData('24h', 'count', 5);
    $buckets = $data['chart']['buckets'];

    expect($data['window'])->toBe(['start' => $now->startOfHour()->subHours(23)->toIso8601ZuluString(), 'unit' => 'hour'])
        ->and($data['newCount'])->toBe(1)
        ->and($data['chart']['unit'])->toBe('hour')
        ->and($buckets)->toHaveCount(24)
        ->and($buckets[0]['start']->format('Y-m-d H:i:s'))->toBe($now->startOfHour()->subHours(23)->format('Y-m-d H:i:s'))
        ->and($buckets[23]['start']->format('Y-m-d H:i:s'))->toBe($now->startOfHour()->format('Y-m-d H:i:s'))
        ->and($buckets[23])->toMatchArray(['count' => 2, 'people' => 1, 'bots' => 1])
        ->and($buckets[18])->toMatchArray(['count' => 3, 'people' => 3, 'bots' => 0])
        ->and(array_sum(array_column($buckets, 'count')))->toBe(5)
        ->and($data['errors'][0]['periodCount'])->toBe(5);
});

it('keeps an uninstalled plugin handle as a filter', function() {
    expect(Craft::$app->getPlugins()->getPlugin('departed-plugin'))->toBeNull();

    $gone = widgetDataTestError(['plugin' => 'departed-plugin']);
    widgetDataTestError();

    $data = Hiccup::getInstance()->getInbox()->getWidgetData('7d', 'new', 5, plugin: 'departed-plugin');

    expect(widgetDataTestIds($data))->toBe([$gone])
        ->and($data['unresolvedCount'])->toBe(1);
});

it('rejects unknown periods, orders and sources', function(string $period, string $order, string $source) {
    Hiccup::getInstance()->getInbox()->getWidgetData($period, $order, 5, $source);
})->with([
    'period' => ['90d', 'new', 'any'],
    'order' => ['7d', 'oldest', 'any'],
    'source' => ['7d', 'new', 'log'],
])->throws(InvalidArgumentException::class);

it('reads in three queries, whatever the period and the limit, and in two with no list', function(string $order) {
    $now = CarbonImmutable::now('UTC');

    for ($i = 0; $i < 22; $i++) {
        $id = widgetDataTestError(['firstSeen' => $now->subDays($i % 3 === 0 ? 2 : 30)]);
        widgetDataTestDay($id, 0, 1);
        widgetDataTestHour($id, 0, 1);

        if ($i % 4 === 0) {
            widgetDataTestReopened($id, $now->subHours(2));
        }
    }

    expect(widgetDataTestQueries(fn() => (new Inbox())->getWidgetData('24h', $order, 3)))->toBe(3)
        ->and(widgetDataTestQueries(fn() => (new Inbox())->getWidgetData('24h', $order, 20)))->toBe(3)
        ->and(widgetDataTestQueries(fn() => (new Inbox())->getWidgetData('7d', $order, 3)))->toBe(3)
        ->and(widgetDataTestQueries(fn() => (new Inbox())->getWidgetData('7d', $order, 20)))->toBe(3)
        ->and(widgetDataTestQueries(fn() => (new Inbox())->getWidgetData('7d', $order, 0)))->toBe(2);
})->with(['new', 'count', 'recent']);
