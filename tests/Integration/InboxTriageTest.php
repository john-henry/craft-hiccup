<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

use Carbon\CarbonImmutable;
use craft\enums\CmsEdition;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use johnhenry\hiccup\Hiccup;
use johnhenry\hiccup\records\ActivityRecord;
use johnhenry\hiccup\records\ErrorRecord;
use johnhenry\hiccup\records\ErrorTagRecord;
use johnhenry\hiccup\services\Inbox;
use johnhenry\hiccup\storage\DbErrorStore;
use johnhenry\hiccupcore\Status;
use yii\log\Logger;

// ---------------------------------------------------------------------------
// The inbox's quick filters, the Needs attention view and its reasons, and
// the Rising rule, read through Inbox::getPage() and Inbox::bulkMatching().
// ---------------------------------------------------------------------------

beforeEach(function() {
    $this->originalEdition = Craft::$app->edition;
    Craft::$app->edition = CmsEdition::Pro;
    $this->now = CarbonImmutable::now('UTC');
    // An error first seen well before every window the rules look at.
    $this->old = $this->now->subDays(10);
});

afterEach(function() {
    Craft::$app->edition = $this->originalEdition;
});

/**
 * Inserts an error row and returns its id.
 *
 * @param array<string, mixed> $attributes Column overrides. Dates may be CarbonImmutable.
 * @return int The new error id.
 */
function inboxTriageTestError(array $attributes = []): int
{
    $now = CarbonImmutable::now('UTC');

    foreach ($attributes as $name => $value) {
        if ($value instanceof DateTimeInterface) {
            $attributes[$name] = Db::prepareDateForDb($value);
        }
    }

    Db::insert(ErrorRecord::tableName(), array_merge([
        'fingerprint' => sha1(StringHelper::randomString(20)),
        'class' => 'RuntimeException',
        'message' => 'Triage test',
        'file' => 'modules/members/Foo.php',
        'line' => 12,
        'source' => 'web',
        'environment' => 'test',
        'status' => Status::UNRESOLVED,
        'count' => 1,
        'userCount' => 0,
        'anonymousCount' => 1,
        'firstSeen' => Db::prepareDateForDb($now->subDays(10)),
        'lastSeen' => Db::prepareDateForDb($now),
        'dateCreated' => Db::prepareDateForDb($now),
        'dateUpdated' => Db::prepareDateForDb($now),
        'uid' => StringHelper::UUID(),
    ], $attributes));

    return (int)Craft::$app->getDb()->getLastInsertID(ErrorRecord::tableName());
}

/**
 * Writes an error's hour rows: one in the previous 24 hours and one in the current hour.
 *
 * @param int $id The error id.
 * @param int $previous Occurrences in the 24 hours before the last 24.
 * @param int $last Occurrences in the last 24 hours.
 * @return void
 */
function inboxTriageTestHours(int $id, int $previous, int $last): void
{
    $hour = CarbonImmutable::now('UTC')->startOfHour();

    if ($previous > 0) {
        Db::insert(DbErrorStore::HOURS_TABLE, ['errorId' => $id, 'hour' => Db::prepareDateForDb($hour->subHours(30)), 'count' => $previous]);
    }

    if ($last > 0) {
        Db::insert(DbErrorStore::HOURS_TABLE, ['errorId' => $id, 'hour' => Db::prepareDateForDb($hour), 'count' => $last]);
    }
}

/**
 * Logs a status change against an error.
 *
 * @param int $id The error id.
 * @param string $action The activity action.
 * @param CarbonImmutable $at When it happened.
 * @return void
 */
function inboxTriageTestActivity(int $id, string $action, CarbonImmutable $at): void
{
    Db::insert(ActivityRecord::tableName(), ['errorId' => $id, 'action' => $action, 'dateCreated' => Db::prepareDateForDb($at)]);
}

/**
 * Returns a page's rows keyed by error id.
 *
 * @param array{errors: array<int, array<string, mixed>>, total: int} $page The page.
 * @return array<int, array<string, mixed>>
 */
function inboxTriageTestRows(array $page): array
{
    $rows = [];

    foreach ($page['errors'] as $error) {
        $rows[$error['id']] = $error;
    }

    return $rows;
}

/**
 * Returns the ids on the first page of a tab with the given quick filters and filters.
 *
 * @param string[] $quick The quick filters.
 * @param array<string, mixed> $filters Other `getPage()` arguments, by name.
 * @param string $tab The tab.
 * @return int[]
 */
function inboxTriageTestIds(array $quick, array $filters = [], string $tab = 'unresolved'): array
{
    $page = Hiccup::getInstance()->getInbox()->getPage($tab, '', 1, ...$filters, quick: $quick);

    return array_keys(inboxTriageTestRows($page));
}

/**
 * Counts the database queries a callback runs, from the profiling log.
 *
 * @param callable $callback The code to measure.
 * @return int The queries.
 */
function inboxTriageTestQueries(callable $callback): int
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

it('marks errors first seen within 24 hours as new, and no older', function() {
    $recent = inboxTriageTestError(['firstSeen' => $this->now->subHours(23)]);
    $old = inboxTriageTestError(['firstSeen' => $this->now->subHours(25)]);

    $rows = inboxTriageTestRows(Hiccup::getInstance()->getInbox()->getPage('all', '', 1));

    expect(Inbox::NEW_HOURS)->toBe(24)
        ->and($rows[$recent]['isNew'])->toBeTrue()
        ->and($rows[$old]['isNew'])->toBeFalse();
});

it('reads Needs attention as the unresolved errors that are reopened, new, hit signed-in users or rising', function() {
    $reopened = inboxTriageTestError();
    inboxTriageTestActivity($reopened, Inbox::ACTION_RESOLVED, $this->now->subDays(2));
    inboxTriageTestActivity($reopened, DbErrorStore::ACTION_REOPENED, $this->now->subHours(16));
    $new = inboxTriageTestError(['firstSeen' => $this->now->subHours(3)]);
    $users = inboxTriageTestError(['userCount' => 2]);
    $rising = inboxTriageTestError();
    inboxTriageTestHours($rising, 9, 24);

    // None of the rules, and each rule on an error that isn't unresolved.
    inboxTriageTestError();
    inboxTriageTestError(['firstSeen' => $this->now->subHour(), 'status' => Status::RESOLVED]);
    inboxTriageTestError(['userCount' => 3, 'status' => Status::SNOOZED, 'snoozedUntil' => $this->now->addDay()]);
    $expiredSnooze = inboxTriageTestError(['userCount' => 1, 'status' => Status::SNOOZED, 'snoozedUntil' => $this->now->subHour()]);

    expect(inboxTriageTestIds(['attention']))->toEqualCanonicalizing([$reopened, $new, $users, $rising, $expiredSnooze])
        ->and(inboxTriageTestIds(['attention'], tab: 'all'))->toEqualCanonicalizing([$reopened, $new, $users, $rising, $expiredSnooze])
        ->and(inboxTriageTestIds(['attention'], tab: 'resolved'))->toBe([]);
});

it('gives each row the reasons it needs attention, one rule at a time', function(string $rule) {
    $id = match ($rule) {
        'reopened' => inboxTriageTestError(),
        'new' => inboxTriageTestError(['firstSeen' => $this->now->subHours(3)]),
        'users' => inboxTriageTestError(['userCount' => 4]),
        'rising' => inboxTriageTestError(),
    };

    if ($rule === 'reopened') {
        inboxTriageTestActivity($id, Inbox::ACTION_RESOLVED, $this->now->subDays(2));
        inboxTriageTestActivity($id, DbErrorStore::ACTION_REOPENED, $this->now->subHours(16));
    }

    if ($rule === 'rising') {
        inboxTriageTestHours($id, 9, 24);
    }

    $reasons = inboxTriageTestRows(Hiccup::getInstance()->getInbox()->getPage('unresolved', '', 1))[$id]['reasons'];
    $expected = match ($rule) {
        'reopened' => [['rule' => 'reopened', 'at' => $this->now->subHours(16)->format('Y-m-d H:i:s')]],
        'new' => [['rule' => 'new', 'at' => $this->now->subHours(3)->format('Y-m-d H:i:s')]],
        'users' => [['rule' => 'users', 'count' => 4]],
        'rising' => [['rule' => 'rising', 'previous' => 9, 'last' => 24]],
    };

    expect(array_map(fn(array $reason) => array_map(fn($value) => $value instanceof DateTimeInterface ? $value->format('Y-m-d H:i:s') : $value, $reason), $reasons))
        ->toBe($expected);
})->with(['reopened', 'new', 'users', 'rising']);

it('lists every reason that applies, reopened first, then rising, users and new', function() {
    // A reopened error is never new, so the order is read from two errors.
    $reopened = inboxTriageTestError(['firstSeen' => $this->now->subHours(20), 'userCount' => 1]);
    inboxTriageTestActivity($reopened, DbErrorStore::ACTION_REOPENED, $this->now->subHours(2));
    inboxTriageTestHours($reopened, 1, 6);
    $new = inboxTriageTestError(['firstSeen' => $this->now->subHours(20), 'userCount' => 1]);
    inboxTriageTestHours($new, 1, 6);

    $rows = inboxTriageTestRows(Hiccup::getInstance()->getInbox()->getPage('unresolved', '', 1));

    expect(array_column($rows[$reopened]['reasons'], 'rule'))->toBe(['reopened', 'rising', 'users'])
        ->and(array_column($rows[$new]['reasons'], 'rule'))->toBe(['rising', 'users', 'new']);
});

it('stops calling an error new once its status has changed, on the row, the New filter, Needs attention and the count', function() {
    $inbox = Hiccup::getInstance()->getInbox();
    $touched = inboxTriageTestError(['firstSeen' => $this->now->subHours(2)]);
    inboxTriageTestActivity($touched, Inbox::ACTION_RESOLVED, $this->now->subMinutes(90));
    inboxTriageTestActivity($touched, 'unresolved', $this->now->subHour());
    $untouched = inboxTriageTestError(['firstSeen' => $this->now->subHours(2)]);
    // Activity that isn't a status change leaves an error new.
    $issued = inboxTriageTestError(['firstSeen' => $this->now->subHours(2)]);
    inboxTriageTestActivity($issued, 'issue-created', $this->now->subHour());

    $rows = inboxTriageTestRows($inbox->getPage('unresolved', '', 1));

    expect($rows[$touched]['isNew'])->toBeFalse()
        ->and($rows[$touched]['reasons'])->toBe([])
        ->and($rows[$untouched]['isNew'])->toBeTrue()
        ->and(array_column($rows[$untouched]['reasons'], 'rule'))->toBe(['new'])
        ->and($rows[$issued]['isNew'])->toBeTrue()
        ->and(inboxTriageTestIds(['new']))->toEqualCanonicalizing([$untouched, $issued])
        ->and(inboxTriageTestIds(['attention']))->toEqualCanonicalizing([$untouched, $issued])
        ->and($inbox->getMatchingCount('unresolved', '', quick: ['new']))->toBe(2)
        ->and($inbox->getMatchingCount('unresolved', '', quick: ['attention']))->toBe(2);
});

it('shows a snoozed error as snoozed, not reopened or new, until the snooze runs out', function() {
    $snoozedReopened = inboxTriageTestError(['status' => Status::SNOOZED, 'snoozedUntil' => $this->now->addDay()]);
    inboxTriageTestActivity($snoozedReopened, Inbox::ACTION_RESOLVED, $this->now->subDays(3));
    inboxTriageTestActivity($snoozedReopened, DbErrorStore::ACTION_REOPENED, $this->now->subDays(2));
    inboxTriageTestActivity($snoozedReopened, 'snoozed', $this->now->subDay());
    $snoozedNew = inboxTriageTestError(['firstSeen' => $this->now->subHours(2), 'status' => Status::SNOOZED, 'snoozedUntil' => $this->now->addDay()]);
    $runOut = inboxTriageTestError(['status' => Status::SNOOZED, 'snoozedUntil' => $this->now->subHour()]);
    inboxTriageTestActivity($runOut, Inbox::ACTION_RESOLVED, $this->now->subDays(3));
    inboxTriageTestActivity($runOut, DbErrorStore::ACTION_REOPENED, $this->now->subDays(2));
    $reopened = inboxTriageTestError();
    inboxTriageTestActivity($reopened, Inbox::ACTION_RESOLVED, $this->now->subDays(3));
    inboxTriageTestActivity($reopened, DbErrorStore::ACTION_REOPENED, $this->now->subDays(2));

    $rows = inboxTriageTestRows(Hiccup::getInstance()->getInbox()->getPage('all', '', 1));

    expect($rows[$snoozedReopened]['status'])->toBe(Status::SNOOZED)
        ->and($rows[$snoozedReopened]['reopened'])->toBeFalse()
        ->and($rows[$snoozedNew]['isNew'])->toBeFalse()
        ->and($rows[$runOut]['status'])->toBe(Status::UNRESOLVED)
        ->and($rows[$runOut]['reopened'])->toBeTrue()
        ->and($rows[$reopened]['reopened'])->toBeTrue()
        ->and(inboxTriageTestIds(['reopened'], tab: 'all'))->toEqualCanonicalizing([$runOut, $reopened])
        ->and(inboxTriageTestIds(['reopened'], tab: 'snoozed'))->toBe([])
        ->and(inboxTriageTestIds(['new'], tab: 'all'))->toBe([])
        ->and(inboxTriageTestIds([], tab: 'snoozed'))->toEqualCanonicalizing([$snoozedReopened, $snoozedNew]);
});

it('gives no reasons to an error that needs no attention, or that is not unresolved', function() {
    $quiet = inboxTriageTestError();
    $resolved = inboxTriageTestError(['status' => Status::RESOLVED, 'userCount' => 2, 'firstSeen' => $this->now->subHour()]);

    $rows = inboxTriageTestRows(Hiccup::getInstance()->getInbox()->getPage('all', '', 1));

    expect($rows[$quiet]['reasons'])->toBe([])
        ->and($rows[$resolved]['reasons'])->toBe([]);
});

it('calls an error rising only with at least five in the last 24 hours and more than the 24 before', function(int $previous, int $last, bool $rising) {
    $id = inboxTriageTestError();
    inboxTriageTestHours($id, $previous, $last);

    $row = inboxTriageTestRows(Hiccup::getInstance()->getInbox()->getPage('unresolved', '', 1))[$id];

    expect($row['rising'])->toBe($rising)
        ->and($row['recent'])->toBe(['last24' => $last, 'previous24' => $previous])
        ->and(inboxTriageTestIds(['rising']))->toBe($rising ? [$id] : [])
        ->and(inboxTriageTestIds(['attention']))->toBe($rising ? [$id] : []);
})->with([
    '4 to 5' => [4, 5, true],
    '5 to 5' => [5, 5, false],
    '0 to 5' => [0, 5, true],
    '0 to 4' => [0, 4, false],
    '9 to 24' => [9, 24, true],
    '30 to 24' => [30, 24, false],
]);

it('leaves hour rows older than 48 hours out of Rising', function() {
    $id = inboxTriageTestError();
    $hour = $this->now->startOfHour();
    Db::insert(DbErrorStore::HOURS_TABLE, ['errorId' => $id, 'hour' => Db::prepareDateForDb($hour->subHours(48)), 'count' => 50]);
    Db::insert(DbErrorStore::HOURS_TABLE, ['errorId' => $id, 'hour' => Db::prepareDateForDb($hour->subHours(47)), 'count' => 4]);
    Db::insert(DbErrorStore::HOURS_TABLE, ['errorId' => $id, 'hour' => Db::prepareDateForDb($hour->subHours(23)), 'count' => 5]);

    $row = inboxTriageTestRows(Hiccup::getInstance()->getInbox()->getPage('unresolved', '', 1))[$id];

    expect($row['recent'])->toBe(['last24' => 5, 'previous24' => 4])
        ->and($row['rising'])->toBeTrue()
        ->and(inboxTriageTestIds(['rising']))->toBe([$id]);
});

it('filters by each quick filter', function(string $quick) {
    $match = match ($quick) {
        'users' => inboxTriageTestError(['userCount' => 1]),
        'new' => inboxTriageTestError(['firstSeen' => $this->now->subHours(5)]),
        'reopened' => inboxTriageTestError(),
        'rising' => inboxTriageTestError(),
        'noIssue' => inboxTriageTestError(),
    };

    match ($quick) {
        'reopened' => inboxTriageTestActivity($match, DbErrorStore::ACTION_REOPENED, $this->now->subDay()),
        'rising' => inboxTriageTestHours($match, 0, 5),
        default => null,
    };

    // An error with an issue, which matches none of the quick filters.
    $issued = inboxTriageTestError(['issueNumber' => 7, 'issueUrl' => 'https://github.com/acme/site/issues/7', 'issueTracker' => 'github']);

    if ($quick === 'noIssue') {
        expect(inboxTriageTestIds([$quick]))->toBe([$match]);

        return;
    }

    $other = inboxTriageTestError();

    expect(inboxTriageTestIds([$quick]))->toBe([$match])
        ->and(inboxTriageTestIds([]))->toEqualCanonicalizing([$match, $other, $issued]);
})->with(['users', 'new', 'reopened', 'rising', 'noIssue']);

it('reads reopened from the latest status change, so a later issue or snooze run-out leaves it reopened', function() {
    $id = inboxTriageTestError();
    inboxTriageTestActivity($id, Inbox::ACTION_RESOLVED, $this->now->subDays(3));
    inboxTriageTestActivity($id, DbErrorStore::ACTION_REOPENED, $this->now->subDays(2));
    inboxTriageTestActivity($id, 'issue-created', $this->now->subDay());
    $handled = inboxTriageTestError();
    inboxTriageTestActivity($handled, DbErrorStore::ACTION_REOPENED, $this->now->subDays(2));
    inboxTriageTestActivity($handled, Inbox::ACTION_RESOLVED, $this->now->subDay());
    Db::update(ErrorRecord::tableName(), ['status' => Status::UNRESOLVED], ['id' => $handled]);

    $rows = inboxTriageTestRows(Hiccup::getInstance()->getInbox()->getPage('unresolved', '', 1));

    expect(inboxTriageTestIds(['reopened']))->toBe([$id])
        ->and($rows[$id]['reopened'])->toBeTrue()
        ->and($rows[$id]['reopenedAt']->format('Y-m-d H:i:s'))->toBe($this->now->subDays(2)->format('Y-m-d H:i:s'))
        ->and($rows[$handled]['reopened'])->toBeFalse()
        ->and($rows[$handled]['reopenedAt'])->toBeNull();
});

it('combines quick filters with each other', function() {
    $both = inboxTriageTestError(['userCount' => 1, 'firstSeen' => $this->now->subHours(2)]);
    inboxTriageTestError(['userCount' => 1]);
    inboxTriageTestError(['firstSeen' => $this->now->subHours(2)]);

    expect(inboxTriageTestIds(['users', 'new']))->toBe([$both]);
});

it('combines quick filters with the plugin, where, GitHub issue and bot filters', function() {
    $match = inboxTriageTestError(['userCount' => 1, 'plugin' => 'blitz', 'cpCount' => 1]);
    $bots = inboxTriageTestError(['userCount' => 1, 'plugin' => 'blitz', 'cpCount' => 1]);
    Db::insert(ErrorTagRecord::tableName(), ['errorId' => $bots, 'tagKey' => 'visitor', 'tagValue' => 'bot', 'count' => 3]);
    $site = inboxTriageTestError(['userCount' => 1, 'plugin' => 'blitz', 'siteCount' => 1]);
    $otherPlugin = inboxTriageTestError(['userCount' => 1, 'plugin' => 'seomatic', 'cpCount' => 1]);
    $noUsers = inboxTriageTestError(['plugin' => 'blitz', 'cpCount' => 1]);
    $withIssue = inboxTriageTestError(['userCount' => 1, 'plugin' => 'blitz', 'cpCount' => 1, 'issueNumber' => 4]);

    $filters = ['plugin' => 'blitz', 'where' => 'cp', 'hideBots' => true];

    expect(inboxTriageTestIds(['users'], $filters))->toEqualCanonicalizing([$match, $withIssue])
        ->and(inboxTriageTestIds(['users', 'noIssue'], $filters))->toBe([$match])
        ->and(inboxTriageTestIds(['users'], ['plugin' => 'blitz', 'where' => 'cp']))->toEqualCanonicalizing([$match, $bots, $withIssue])
        ->and(inboxTriageTestIds(['users'], ['githubIssue' => 'has']))->toBe([$withIssue])
        ->and(inboxTriageTestIds(['users'], ['where' => 'site']))->toBe([$site])
        ->and(inboxTriageTestIds([], ['plugin' => 'blitz', 'where' => 'cp']))->toContain($noUsers)
        ->and(inboxTriageTestIds(['users'], ['plugin' => 'seomatic']))->toBe([$otherPlugin]);
});

it('rejects an unknown quick filter', function() {
    Hiccup::getInstance()->getInbox()->getPage('unresolved', '', 1, quick: ['loud']);
})->throws(InvalidArgumentException::class);

it('reads a page of 25 with Needs attention on in six queries, filtering rising in a subquery', function() {
    for ($i = 0; $i < 30; $i++) {
        $id = inboxTriageTestError(['userCount' => 1, 'firstSeen' => $this->now->subHours(2)]);
        inboxTriageTestActivity($id, DbErrorStore::ACTION_REOPENED, $this->now->subHour());
        inboxTriageTestHours($id, 1, 6);
    }

    $inbox = Hiccup::getInstance()->getInbox();
    $page = null;
    $queries = inboxTriageTestQueries(function() use ($inbox, &$page) {
        $page = $inbox->getPage('unresolved', '', 1, quick: ['attention']);
    });

    // The count and the rows, each filtering rising in a subquery, then status changes, day counts,
    // visitor mix and the page's recent counts. No list of rising IDs is read into PHP. Reopened rows
    // aren't new, so each has three reasons.
    expect($queries)->toBe(6)
        ->and($page['errors'])->toHaveCount(25)
        ->and($page['total'])->toBe(30)
        ->and(array_unique(array_map(fn(array $row) => count($row['reasons']), $page['errors'])))->toBe([3]);
});

it('counts the last 30 days for each row', function() {
    $id = inboxTriageTestError(['count' => 40]);
    $today = $this->now->startOfDay();
    Db::insert('{{%hiccup_error_days}}', ['errorId' => $id, 'day' => $today->format('Y-m-d'), 'count' => 3]);
    Db::insert('{{%hiccup_error_days}}', ['errorId' => $id, 'day' => $today->subDays(29)->format('Y-m-d'), 'count' => 2]);
    Db::insert('{{%hiccup_error_days}}', ['errorId' => $id, 'day' => $today->subDays(30)->format('Y-m-d'), 'count' => 35]);

    expect(inboxTriageTestRows(Hiccup::getInstance()->getInbox()->getPage('unresolved', '', 1))[$id]['last30'])->toBe(5);
});

it('applies a bulk action to everything a quick filter matches', function() {
    $inbox = Hiccup::getInstance()->getInbox();
    $a = inboxTriageTestError(['userCount' => 1]);
    $b = inboxTriageTestError(['userCount' => 2, 'plugin' => 'blitz']);
    $other = inboxTriageTestError();

    expect($inbox->bulkMatching('resolve', 'unresolved', '', null, quick: ['users']))->toBe(2)
        ->and($inbox->getError($a)['status'])->toBe(Status::RESOLVED)
        ->and($inbox->getError($b)['status'])->toBe(Status::RESOLVED)
        ->and($inbox->getError($other)['status'])->toBe(Status::UNRESOLVED);
});
