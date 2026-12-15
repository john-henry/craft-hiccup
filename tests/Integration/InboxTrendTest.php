<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

use Carbon\CarbonImmutable;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use johnhenry\hiccup\helpers\TimeLabel;
use johnhenry\hiccup\records\ErrorDayRecord;
use johnhenry\hiccup\records\ErrorRecord;
use johnhenry\hiccupcore\Status;
use markhuot\craftpest\factories\User as UserFactory;
use yii\log\Logger;

// ---------------------------------------------------------------------------
// The inbox's Last 14 days column: one bar per UTC day from the day counts
// the page already reads, scaled to each row's busiest day, with a 1px
// baseline for an empty day and a name that says the peak and the total.
// ---------------------------------------------------------------------------

/**
 * Inserts an error and its day counts, and returns its ID.
 *
 * @param string $class The class name.
 * @param array<string, int> $days Counts by UTC day, `Y-m-d`.
 * @return int
 */
function inboxTrendTestError(string $class, array $days = []): int
{
    $now = Db::prepareDateForDb(CarbonImmutable::now('UTC'));

    Db::insert(ErrorRecord::tableName(), [
        'fingerprint' => sha1(StringHelper::randomString(20)),
        'class' => 'App\\' . $class,
        'message' => 'Inbox trend test',
        'file' => 'modules/Foo.php',
        'line' => 12,
        'source' => 'web',
        'environment' => 'test',
        'status' => Status::UNRESOLVED,
        'count' => max(1, array_sum($days)),
        'siteCount' => 1,
        'firstSeen' => Db::prepareDateForDb(CarbonImmutable::now('UTC')->subDays(40)),
        'lastSeen' => $now,
        'lastFrames' => '[]',
        'dateCreated' => $now,
        'dateUpdated' => $now,
        'uid' => StringHelper::UUID(),
    ]);
    $id = (int)Craft::$app->getDb()->getLastInsertID(ErrorRecord::tableName());

    foreach ($days as $day => $count) {
        Db::insert(ErrorDayRecord::tableName(), ['errorId' => $id, 'day' => $day, 'count' => $count]);
    }

    return $id;
}

/**
 * Returns a row's trend strip: its accessible name, and each bar's height and whether it is a baseline.
 *
 * @param string $html The inbox page.
 * @param int $id The error ID.
 * @return array{role: string, label: string, heights: list<string>, empty: list<bool>}
 */
function inboxTrendTestStrip(string $html, int $id): array
{
    $document = new DOMDocument();
    libxml_use_internal_errors(true);
    $document->loadHTML($html);
    libxml_clear_errors();
    $xpath = new DOMXPath($document);
    $svg = $xpath->query('//tr[@data-hc-row="' . $id . '"]//td[@data-hc-trend]/*[local-name()="svg"]')->item(0);
    expect($svg)->toBeInstanceOf(DOMElement::class);
    $heights = [];
    $empty = [];

    foreach ($xpath->query('./*[local-name()="rect"]', $svg) as $rect) {
        $heights[] = $rect->getAttribute('height');
        $empty[] = str_contains($rect->getAttribute('class'), 'hc-trend-bar--empty');
    }

    return ['role' => $svg->getAttribute('role'), 'label' => $svg->getAttribute('aria-label'), 'heights' => $heights, 'empty' => $empty];
}

it('puts the Last 14 days column between Impact and Occurrences', function() {
    inboxTrendTestError('ColumnTrendException');
    $this->actingAs(UserFactory::factory()->admin(true)->create());

    $html = $this->get('admin/hiccup')->assertOk()->content;
    $document = new DOMDocument();
    libxml_use_internal_errors(true);
    $document->loadHTML($html);
    libxml_clear_errors();
    $xpath = new DOMXPath($document);
    $trend = $xpath->query('//table[@id="hc-inbox-table"]/thead/tr/th[contains(@class, "hc-trend")]')->item(0);

    expect($trend)->toBeInstanceOf(DOMElement::class)
        ->and(trim($trend->firstChild->textContent))->toBe('Last 14 days')
        ->and(trim($xpath->query('preceding-sibling::th[1]', $trend)->item(0)->textContent))->toBe('Impact')
        ->and(trim($xpath->query('following-sibling::th[1]', $trend)->item(0)->textContent))->toBe('Occurrences')
        ->and($xpath->query('.//span[@class="info"]', $trend)->item(0)->textContent)->toContain('UTC days');
});

it('draws a known series to scale, names its peak and total, and draws a baseline for each empty day', function() {
    $today = CarbonImmutable::now('UTC')->startOfDay();
    $series = [0, 0, 3, 0, 12, 6, 0, 0, 0, 0, 1, 0, 12, 9];
    $days = [];

    foreach ($series as $i => $count) {
        if ($count > 0) {
            $days[$today->subDays(13 - $i)->format('Y-m-d')] = $count;
        }
    }

    // Outside the 14 days, so it is neither drawn nor counted.
    $days[$today->subDays(14)->format('Y-m-d')] = 99;
    $id = inboxTrendTestError('SeriesTrendException', $days);
    $this->actingAs(UserFactory::factory()->admin(true)->create());

    $strip = inboxTrendTestStrip($this->get('admin/hiccup')->assertOk()->content, $id);

    expect($strip['role'])->toBe('img')
        ->and($strip['label'])->toBe('14 days, peak 12 on ' . TimeLabel::compactDay($today->subDay(), 'UTC') . ', 43 in total')
        ->and($strip['heights'])->toBe(['1', '1', '6', '1', '24', '12', '1', '1', '1', '1', '2', '1', '24', '18'])
        ->and($strip['empty'])->toBe(array_map(fn(int $count) => $count === 0, $series));
});

it('draws fourteen baselines and says so when there were no occurrences in the 14 days', function() {
    $id = inboxTrendTestError('QuietTrendException', [CarbonImmutable::now('UTC')->subDays(20)->format('Y-m-d') => 5]);
    $this->actingAs(UserFactory::factory()->admin(true)->create());

    $strip = inboxTrendTestStrip($this->get('admin/hiccup')->assertOk()->content, $id);

    expect($strip['label'])->toBe('14 days, no occurrences')
        ->and($strip['heights'])->toBe(array_fill(0, 14, '1'))
        ->and(array_unique($strip['empty']))->toBe([true]);
});

it('counts UTC days, as the error page chart does, even where the site clock is already on the next day', function() {
    $zone = Craft::$app->getTimeZone();
    // 23:30 UTC on 9 Dec is 13:30 on 10 Dec in Kiritimati.
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-09 23:30:00', 'UTC'));
    Craft::$app->setTimeZone('Pacific/Kiritimati');

    try {
        $id = inboxTrendTestError('BoundaryTrendException', ['2026-12-09' => 4, '2026-11-26' => 2, '2026-11-25' => 50]);
        $this->actingAs(UserFactory::factory()->admin(true)->create());
        $strip = inboxTrendTestStrip($this->get('admin/hiccup')->assertOk()->content, $id);
    } finally {
        Craft::$app->setTimeZone($zone);
        CarbonImmutable::setTestNow();
    }

    expect($strip['label'])->toBe('14 days, peak 4 on 9 Dec, 6 in total')
        ->and($strip['heights'][0])->toBe('12')
        ->and($strip['heights'][13])->toBe('24');
});

it('reads every row\'s trend in the one day-count query the page already makes', function() {
    $today = CarbonImmutable::now('UTC')->startOfDay();

    for ($i = 0; $i < 30; $i++) {
        inboxTrendTestError('PagedTrendException' . $i, [$today->format('Y-m-d') => $i + 1, $today->subDays(3)->format('Y-m-d') => 2]);
    }

    $this->actingAs(UserFactory::factory()->admin(true)->create());
    $db = Craft::$app->getDb();
    $logger = Craft::getLogger();
    $profiling = $db->enableProfiling;
    $flushInterval = $logger->flushInterval;
    $db->enableProfiling = true;
    $logger->flushInterval = PHP_INT_MAX;
    $before = count($logger->messages);

    try {
        $html = $this->get('admin/hiccup')->assertOk()->content;
    } finally {
        $db->enableProfiling = $profiling;
        $logger->flushInterval = $flushInterval;
    }

    $dayTable = $db->getSchema()->getRawTableName(ErrorDayRecord::tableName());
    $dayQueries = array_filter(
        array_slice($logger->messages, $before),
        fn(array $message) => $message[1] === Logger::LEVEL_PROFILE_BEGIN
            && str_starts_with((string)$message[2], 'yii\db\Command::')
            && str_contains((string)$message[0], $dayTable),
    );

    expect(substr_count($html, 'data-hc-trend'))->toBe(25)
        ->and($dayQueries)->toHaveCount(1);
});
