<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

use Carbon\CarbonImmutable;
use craft\db\Query;
use craft\elements\User;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use johnhenry\hiccup\Hiccup;
use johnhenry\hiccup\jobs\PurgeErrors;
use johnhenry\hiccup\records\ErrorDayRecord;
use johnhenry\hiccup\records\ErrorRecord;
use johnhenry\hiccup\records\ErrorTagRecord;
use johnhenry\hiccup\records\OccurrenceRecord;
use johnhenry\hiccup\storage\DbErrorStore;
use johnhenry\hiccupcore\Occurrence;
use johnhenry\hiccupcore\Source;
use johnhenry\hiccupcore\UserContext;
use johnhenry\hiccupcore\Visitor;

// The error, day and hour row helpers are in tests/helpers/counters.php.

/**
 * Records one occurrence through the store and returns its error id.
 *
 * @param string $fingerprint The grouping hash.
 * @param string|null $verdict The visitor verdict, or null for none.
 * @param string $source One of the `Source` constants.
 * @param CarbonImmutable|null $at When it happened; now when null.
 * @return int The error id.
 */
function countersTestRecord(string $fingerprint, ?string $verdict, string $source = Source::WEB, ?CarbonImmutable $at = null): int
{
    $occurrence = new Occurrence(
        fingerprint: $fingerprint,
        class: 'App\\Library\\CounterException',
        message: 'The counter fell over',
        file: 'plugins/craft-hiccup/tests/Integration/CountersTest.php',
        line: 30,
        source: $source,
        url: $source === Source::WEB ? 'https://example.test/counter' : null,
        statusCode: $source === Source::WEB ? 500 : null,
        frames: [],
        environment: 'production',
        occurredAt: ($at ?? CarbonImmutable::now('UTC'))->toDateTimeImmutable(),
        userContext: null,
    );

    $visitor = $verdict === null ? null : ['verdict' => $verdict, 'reasons' => []];

    return Hiccup::getInstance()->getRecorder()->getStore()->record($occurrence, null, null, $visitor)->errorId;
}

/**
 * Inserts tag counts for one key on an error.
 *
 * @param int $errorId The error id.
 * @param string $key The tag key.
 * @param array<string, int> $counts The count per tag value.
 * @return void
 */
function countersTestTags(int $errorId, string $key, array $counts): void
{
    foreach ($counts as $value => $count) {
        Db::insert(ErrorTagRecord::tableName(), ['errorId' => $errorId, 'tagKey' => $key, 'tagValue' => $value, 'count' => $count]);
    }
}

it('counts every occurrence by hour and day, split into people, bots and system, with no verdict counted as none of them', function() {
    $fingerprint = sha1('counters-split');
    $at = CarbonImmutable::now('UTC')->startOfHour()->addMinutes(1);

    $id = countersTestRecord($fingerprint, Visitor::USER, Source::WEB, $at);
    countersTestRecord($fingerprint, Visitor::BOT, Source::WEB, $at);
    countersTestRecord($fingerprint, null, Source::WEB, $at);
    countersTestRecord($fingerprint, Visitor::SYSTEM, Source::CONSOLE, $at);

    $row = (new Query())->from(DbErrorStore::HOURS_TABLE)->where(['errorId' => $id])->one();
    $day = (new Query())->from(ErrorDayRecord::tableName())->where(['errorId' => $id])->one();

    expect((int)$row['count'])->toBe(4)
        ->and((int)$row['people'])->toBe(1)
        ->and((int)$row['bots'])->toBe(1)
        ->and((int)$row['system'])->toBe(1)
        ->and((int)$day['count'])->toBe(4)
        ->and((int)$day['people'])->toBe(1)
        ->and((int)$day['bots'])->toBe(1)
        ->and((int)$day['system'])->toBe(1);
});

it('counts possible bots as bots and likely humans as people', function() {
    $fingerprint = sha1('counters-possible');
    $at = CarbonImmutable::now('UTC')->startOfHour()->addMinutes(1);

    $id = countersTestRecord($fingerprint, Visitor::POSSIBLE_BOT, Source::WEB, $at);
    countersTestRecord($fingerprint, Visitor::LIKELY_HUMAN, Source::WEB, $at);
    countersTestRecord($fingerprint, null, Source::QUEUE, $at);

    $row = (new Query())->from(DbErrorStore::HOURS_TABLE)->where(['errorId' => $id])->one();

    expect((int)$row['count'])->toBe(3)
        ->and((int)$row['people'])->toBe(1)
        ->and((int)$row['bots'])->toBe(1)
        ->and((int)$row['system'])->toBe(0);
});

it('counts signed-in occurrences from any source and anonymous ones from the web only', function() {
    $fingerprint = sha1('counters-signed-in');
    $store = Hiccup::getInstance()->getRecorder()->getStore();
    $user = new User();
    $user->username = 'counters-' . StringHelper::randomString(8);
    $user->email = $user->username . '@example.test';
    expect(Craft::$app->getElements()->saveElement($user))->toBeTrue();
    $userId = (int)$user->id;
    $make = fn(string $source, ?int $userId) => new Occurrence(
        fingerprint: $fingerprint,
        class: 'App\\Library\\CounterException',
        message: 'The counter fell over',
        file: 'plugins/craft-hiccup/tests/Integration/CountersTest.php',
        line: 30,
        source: $source,
        url: $source === Source::WEB ? 'https://example.test/counter' : null,
        statusCode: null,
        frames: [],
        environment: 'production',
        occurredAt: CarbonImmutable::now('UTC')->toDateTimeImmutable(),
        userContext: $userId === null ? null : new UserContext($userId),
    );

    $id = $store->record($make(Source::WEB, null))->errorId;
    $store->record($make(Source::WEB, $userId));
    $store->record($make(Source::CONSOLE, null));
    $store->record($make(Source::QUEUE, $userId));

    $row = (new Query())->select(['count', 'userCount', 'signedInCount', 'anonymousCount'])->from(ErrorRecord::tableName())->where(['id' => $id])->one();
    $inbox = Hiccup::getInstance()->getInbox();

    expect(array_map('intval', $row))->toBe(['count' => 4, 'userCount' => 1, 'signedInCount' => 2, 'anonymousCount' => 1])
        ->and($inbox->getFilterTotal($id, ['who' => 'signed-in']))->toBe(2)
        ->and($inbox->getFilterTotal($id, ['who' => 'anonymous']))->toBe(1)
        ->and($inbox->getOccurrences($id, ['who' => 'anonymous']))->toHaveCount(1);
});

it('splits daily counts and keeps counting after occurrences are trimmed', function() {
    $store = Hiccup::getInstance()->getRecorder()->getStore();
    $kept = $store->occurrencesPerError;
    $store->occurrencesPerError = 2;

    try {
        $fingerprint = sha1('counters-trimmed');
        $at = CarbonImmutable::now('UTC')->startOfHour()->addMinutes(1);
        $id = 0;

        for ($i = 0; $i < 5; $i++) {
            $id = countersTestRecord($fingerprint, Visitor::LIKELY_HUMAN, Source::WEB, $at);
        }
    } finally {
        $store->occurrencesPerError = $kept;
    }

    $day = (new Query())->from(ErrorDayRecord::tableName())->where(['errorId' => $id])->one();
    $stored = (int)(new Query())->from(OccurrenceRecord::tableName())->where(['errorId' => $id])->count();

    expect((int)$day['count'])->toBe(5)
        ->and((int)$day['people'])->toBe(5)
        ->and((int)$day['bots'])->toBe(0)
        ->and($stored)->toBe(2);
});

it('uses the hourly timeline for a young error whose hours are complete', function() {
    $fingerprint = sha1('counters-hourly');
    $now = CarbonImmutable::now('UTC');

    $id = countersTestRecord($fingerprint, Visitor::USER, Source::WEB, $now->subHours(5));
    countersTestRecord($fingerprint, Visitor::BOT, Source::WEB, $now->subHours(2));
    countersTestRecord($fingerprint, null, Source::WEB, $now);
    $count = 3;

    $t = Hiccup::getInstance()->getInbox()->getTimeline($id);
    $last = $t['buckets'][array_key_last($t['buckets'])];

    expect($t['unit'])->toBe('hour')
        ->and(array_sum(array_column($t['buckets'], 'count')))->toBe($count)
        ->and(array_sum(array_column($t['buckets'], 'bots')))->toBe(1)
        ->and($t['buckets'])->toHaveCount(6)
        ->and($t['buckets'][0]['start']->format('Y-m-d H:i:s'))->toBe($now->subHours(5)->startOfHour()->format('Y-m-d H:i:s'))
        ->and($last['start']->format('Y-m-d H:i:s'))->toBe($now->startOfHour()->format('Y-m-d H:i:s'))
        ->and($t['max'])->toBe(1);
});

it('uses the daily timeline for a young error whose hour rows do not add up to its total', function() {
    $now = CarbonImmutable::now('UTC');
    $id = countersTestError(['count' => 4, 'firstSeen' => Db::prepareDateForDb($now->subHours(3))]);
    countersTestDay($id, 0, 4, 3, 1);
    countersTestHour($id, 1, 1);

    $t = Hiccup::getInstance()->getInbox()->getTimeline($id);

    expect($t['unit'])->toBe('day')
        ->and($t['buckets'][array_key_last($t['buckets'])])->toMatchArray(['count' => 4, 'people' => 3, 'bots' => 1]);
});

it('uses the daily timeline for an older error, with empty days as zero', function() {
    $id = countersTestError(['count' => 5, 'firstSeen' => Db::prepareDateForDb(CarbonImmutable::now('UTC')->subDays(40))]);
    countersTestDay($id, 2, 3, 1, 2);
    countersTestDay($id, 0, 2, 2, 0);

    $t = Hiccup::getInstance()->getInbox()->getTimeline($id);

    expect($t['unit'])->toBe('day')
        ->and($t)->not->toHaveKey('splitFrom')
        ->and($t['buckets'])->toHaveCount(30)
        ->and($t['buckets'][29])->toMatchArray(['count' => 2, 'people' => 2, 'bots' => 0])
        ->and($t['buckets'][28])->toMatchArray(['count' => 0, 'people' => 0, 'bots' => 0])
        ->and($t['buckets'][27])->toMatchArray(['count' => 3, 'people' => 1, 'bots' => 2])
        ->and($t['buckets'][0]['start']->format('Y-m-d'))->toBe(CarbonImmutable::now('UTC')->subDays(29)->format('Y-m-d'))
        ->and($t['max'])->toBe(3);
});

it('reads split totals from the visitor tag counts, whatever day rows are left', function() {
    $inbox = Hiccup::getInstance()->getInbox();

    $split = countersTestError(['count' => 700]);
    countersTestTags($split, 'visitor', [Visitor::USER => 100, Visitor::LIKELY_HUMAN => 500, Visitor::BOT => 60, Visitor::POSSIBLE_BOT => 30]);
    countersTestDay($split, 1, 4, 1, 2);

    $console = countersTestError(['source' => Source::CONSOLE, 'count' => 4]);

    expect($inbox->getSplitTotals($split))->toBe(['people' => 600, 'bots' => 90])
        ->and($inbox->getSplitTotals($console))->toBeNull()
        ->and($inbox->getSplitTotals(0))->toBeNull();
});

it('counts an occurrence with no verdict as neither people nor bots', function() {
    $fingerprint = sha1('counters-error-row');

    $id = countersTestRecord($fingerprint, Visitor::USER);
    countersTestRecord($fingerprint, Visitor::POSSIBLE_BOT);
    countersTestRecord($fingerprint, null);

    expect(Hiccup::getInstance()->getInbox()->getSplitTotals($id))->toBe(['people' => 1, 'bots' => 1]);
});

it('splits a historic web error with console occurrences into console, queue or log and not classified', function() {
    $inbox = Hiccup::getInstance()->getInbox();
    $id = countersTestError(['count' => 6, 'userCount' => 1, 'signedInCount' => 4, 'anonymousCount' => 0]);
    countersTestTags($id, 'source', [Source::WEB => 4, Source::CONSOLE => 2]);
    countersTestTags($id, 'visitor', [Visitor::SYSTEM => 2]);

    $error = $inbox->getError($id);

    expect($error['visitors'])->toMatchArray([
        Visitor::USER => 0,
        Visitor::LIKELY_HUMAN => 0,
        Visitor::BOT => 0,
        Visitor::POSSIBLE_BOT => 0,
        'people' => 0,
        'bots' => 0,
        'system' => 2,
        'unclassified' => 4,
        'recorded' => 2,
    ])
        ->and($inbox->getSplitTotals($id))->toBe(['people' => 0, 'bots' => 0])
        ->and($inbox->getFilterTotal($id, ['who' => 'signed-in']))->toBe(4)
        ->and($inbox->getFilterTotal($id, ['who' => 'anonymous']))->toBe(0);
});

it('takes the console, queue and log share from the source tags when no verdict was stored for them', function() {
    $id = countersTestError(['count' => 10]);
    countersTestTags($id, 'source', [Source::WEB => 7, Source::QUEUE => 3]);
    countersTestTags($id, 'visitor', [Visitor::USER => 2, Visitor::BOT => 1]);

    expect(Hiccup::getInstance()->getInbox()->getError($id)['visitors'])->toMatchArray([
        'people' => 2,
        'bots' => 1,
        'system' => 3,
        'unclassified' => 4,
        'recorded' => 3,
    ]);
});

it('gives a fully classified web error nothing not classified', function() {
    $id = countersTestError(['count' => 5]);
    countersTestTags($id, 'source', [Source::WEB => 5]);
    countersTestTags($id, 'visitor', [Visitor::LIKELY_HUMAN => 3, Visitor::POSSIBLE_BOT => 2]);

    expect(Hiccup::getInstance()->getInbox()->getError($id)['visitors'])->toMatchArray([
        'people' => 3,
        'bots' => 2,
        'system' => 0,
        'unclassified' => 0,
        'recorded' => 5,
    ]);
});

it('keeps an error with unclassified occurrences when bots are hidden', function() {
    $inbox = Hiccup::getInstance()->getInbox();
    $allBots = countersTestError(['count' => 3]);
    countersTestTags($allBots, 'visitor', [Visitor::BOT => 3]);
    $someUnclassified = countersTestError(['count' => 3]);
    countersTestTags($someUnclassified, 'visitor', [Visitor::BOT => 2]);

    $ids = array_map('intval', array_column($inbox->getPage('all', '', 1, hideBots: true)['errors'], 'id'));

    expect($ids)->toContain($someUnclassified)
        ->not->toContain($allBots);
});

it('clamps the daily chart to the retention period when that is under 30 days', function() {
    Hiccup::getInstance()->getSettings()->retentionDays = 7;
    $id = countersTestError(['count' => 3, 'firstSeen' => Db::prepareDateForDb(CarbonImmutable::now('UTC')->subDays(40))]);
    countersTestDay($id, 2, 3, 1, 2);

    $t = Hiccup::getInstance()->getInbox()->getTimeline($id);

    expect($t['unit'])->toBe('day')
        ->and($t['buckets'])->toHaveCount(7)
        ->and($t['clampedDays'])->toBe(7)
        ->and($t['buckets'][0]['start']->format('Y-m-d'))->toBe(CarbonImmutable::now('UTC')->subDays(6)->format('Y-m-d'));

    Hiccup::getInstance()->getSettings()->retentionDays = 90;

    expect(Hiccup::getInstance()->getInbox()->getTimeline($id)['clampedDays'])->toBeNull();
});

it('gives an error older than the chart with no day rows thirty empty days', function() {
    $inbox = Hiccup::getInstance()->getInbox();
    $id = countersTestError(['firstSeen' => Db::prepareDateForDb(CarbonImmutable::now('UTC')->subDays(40))]);

    $t = $inbox->getTimeline($id);

    expect($t['unit'])->toBe('day')
        ->and($t['buckets'])->toHaveCount(30)
        ->and(array_sum(array_column($t['buckets'], 'count')))->toBe(0)
        ->and($t['max'])->toBe(0)
        ->and($inbox->getSplitTotals($id))->toBe(['people' => 0, 'bots' => 0]);
});

it('gives a console error counts only', function() {
    $fingerprint = sha1('counters-console');
    $inbox = Hiccup::getInstance()->getInbox();

    $id = countersTestRecord($fingerprint, Visitor::SYSTEM, Source::CONSOLE);
    countersTestRecord($fingerprint, null, Source::CONSOLE);

    $t = $inbox->getTimeline($id);

    expect($inbox->getSplitTotals($id))->toBeNull()
        ->and($t['unit'])->toBe('hour')
        ->and(array_sum(array_column($t['buckets'], 'count')))->toBe(2)
        ->and(array_unique(array_column($t['buckets'], 'people')))->toBe([null])
        ->and(array_unique(array_column($t['buckets'], 'bots')))->toBe([null]);
});

it('keeps the hourly timeline complete after occurrences are trimmed', function() {
    $store = Hiccup::getInstance()->getRecorder()->getStore();
    $kept = $store->occurrencesPerError;
    $store->occurrencesPerError = 2;
    $now = CarbonImmutable::now('UTC');

    try {
        $fingerprint = sha1('counters-trimmed-timeline');
        $id = 0;

        for ($i = 4; $i >= 0; $i--) {
            $id = countersTestRecord($fingerprint, Visitor::USER, Source::WEB, $now->subHours($i));
        }
    } finally {
        $store->occurrencesPerError = $kept;
    }

    $t = Hiccup::getInstance()->getInbox()->getTimeline($id);

    expect($t['unit'])->toBe('hour')
        ->and(array_sum(array_column($t['buckets'], 'count')))->toBe(5)
        ->and(array_sum(array_column($t['buckets'], 'people')))->toBe(5);
});

it('records an occurrence in Irish summer time against its UTC hour and day', function() {
    $at = new DateTimeImmutable('2026-07-15 00:30:00', new DateTimeZone('Europe/Dublin'));
    $occurrence = new Occurrence(
        fingerprint: sha1('counters-dublin'),
        class: 'App\\Library\\CounterException',
        message: 'The counter fell over',
        file: 'plugins/craft-hiccup/tests/Integration/CountersTest.php',
        line: 40,
        source: Source::WEB,
        url: 'https://example.test/counter',
        statusCode: 500,
        frames: [],
        environment: 'production',
        occurredAt: $at,
        userContext: null,
    );

    $id = Hiccup::getInstance()->getRecorder()->getStore()->record($occurrence)->errorId;

    $hour = (new Query())->select('hour')->from(DbErrorStore::HOURS_TABLE)->where(['errorId' => $id])->scalar();
    $day = (new Query())->select('day')->from(ErrorDayRecord::tableName())->where(['errorId' => $id])->scalar();

    expect(substr((string)$hour, 0, 19))->toBe('2026-07-14 23:00:00')
        ->and(substr((string)$day, 0, 10))->toBe('2026-07-14');
});

it('counts the last 24 hours against the 24 before', function() {
    $inbox = Hiccup::getInstance()->getInbox();
    $id = countersTestError();
    countersTestHour($id, 2);
    countersTestHour($id, 30);
    countersTestHour($id, 50);

    expect($inbox->getRecentCounts($id))->toBe(['last24' => 1, 'previous24' => 1])
        ->and($inbox->getRecentCounts(0))->toBeNull();
});

it('prunes hourly rows older than 49 hours', function() {
    $id = countersTestError();
    countersTestHour($id, 50);
    countersTestHour($id, 10);

    expect(Hiccup::getInstance()->getRetention()->pruneHours())->toBe(1)
        ->and((int)(new Query())->from(DbErrorStore::HOURS_TABLE)->where(['errorId' => $id])->count())->toBe(1);
});

it('prunes hourly rows on every retention run and purge job', function() {
    $id = countersTestError();
    $rows = fn() => (int)(new Query())->from(DbErrorStore::HOURS_TABLE)->where(['errorId' => $id])->count();

    countersTestHour($id, 60);
    countersTestHour($id, 5);
    Hiccup::getInstance()->getRetention()->purge();

    expect($rows())->toBe(1);

    countersTestHour($id, 60);
    (new PurgeErrors())->execute(Craft::$app->getQueue());

    expect($rows())->toBe(1);
});

it('has the hour rows and a people, bots and system split that is never null', function() {
    $db = Craft::$app->getDb();
    $column = fn(string $table, string $name) => $db->getSchema()->getTableSchema($table, true)?->getColumn($name);

    expect($db->tableExists(DbErrorStore::HOURS_TABLE))->toBeTrue();

    foreach ([
        [ErrorDayRecord::tableName(), 'people'],
        [ErrorDayRecord::tableName(), 'bots'],
        [ErrorDayRecord::tableName(), 'system'],
        [DbErrorStore::HOURS_TABLE, 'system'],
        [ErrorRecord::tableName(), 'signedInCount'],
    ] as [$table, $name]) {
        expect($column($table, $name))->not->toBeNull()
            ->and($column($table, $name)->allowNull)->toBeFalse()
            ->and((int)$column($table, $name)->defaultValue)->toBe(0);
    }
});
