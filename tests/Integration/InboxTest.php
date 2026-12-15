<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

use Carbon\CarbonImmutable;
use craft\db\Query;
use craft\elements\User;
use craft\enums\CmsEdition;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use johnhenry\hiccup\Hiccup;
use johnhenry\hiccup\records\ActivityRecord;
use johnhenry\hiccup\records\ErrorDayRecord;
use johnhenry\hiccup\records\ErrorRecord;
use johnhenry\hiccup\records\ErrorTagRecord;
use johnhenry\hiccup\records\ErrorUserRecord;
use johnhenry\hiccup\services\Inbox;
use johnhenry\hiccup\storage\DbErrorStore;
use johnhenry\hiccupcore\QuotedSource;
use johnhenry\hiccupcore\Status;

beforeEach(function() {
    $this->originalEdition = Craft::$app->edition;
    Craft::$app->edition = CmsEdition::Pro;
    Craft::$app->getCache()->delete(Inbox::UNRESOLVED_COUNT_CACHE_KEY);

    // Every row a test makes carries this marker, so searches only see them.
    $this->marker = 'inboxtest' . StringHelper::randomString(8);
});

afterEach(function() {
    Craft::$app->edition = $this->originalEdition;
    Craft::$app->getCache()->delete(Inbox::UNRESOLVED_COUNT_CACHE_KEY);
});

/**
 * Inserts an error row and returns its id.
 *
 * @param array<string, mixed> $attributes Column overrides. Dates may be CarbonImmutable.
 * @return int The new error id.
 */
function inboxTestError(array $attributes = []): int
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
        'message' => 'Boom',
        'file' => 'modules/members/Foo.php',
        'line' => 12,
        'source' => 'web',
        'environment' => 'test',
        'status' => Status::UNRESOLVED,
        'count' => 1,
        'userCount' => 0,
        'anonymousCount' => 1,
        'firstSeen' => Db::prepareDateForDb($now),
        'lastSeen' => Db::prepareDateForDb($now),
        'dateCreated' => Db::prepareDateForDb($now),
        'dateUpdated' => Db::prepareDateForDb($now),
        'uid' => StringHelper::UUID(),
    ], $attributes));

    return (int)Craft::$app->getDb()->getLastInsertID(ErrorRecord::tableName());
}

/**
 * Saves a throwaway user and returns it.
 *
 * @param string $name The first name.
 * @return User The saved user.
 */
function inboxTestUser(string $name = 'Aoife'): User
{
    $user = new User();
    $user->username = 'inbox-test-' . StringHelper::randomString(10);
    $user->email = $user->username . '@example.test';
    $user->firstName = $name;

    expect(Craft::$app->getElements()->saveElement($user))->toBeTrue();

    return $user;
}

/**
 * Records a user against an error.
 *
 * @param int $errorId The error id.
 * @param int $userId The user id.
 * @param CarbonImmutable $lastSeen When the user last hit it.
 * @param array<string, mixed> $attributes Column overrides.
 * @return void
 */
function inboxTestErrorUser(int $errorId, int $userId, CarbonImmutable $lastSeen, array $attributes = []): void
{
    Db::insert(ErrorUserRecord::tableName(), array_merge([
        'errorId' => $errorId,
        'userId' => $userId,
        'count' => 1,
        'firstSeen' => Db::prepareDateForDb($lastSeen),
        'lastSeen' => Db::prepareDateForDb($lastSeen),
        'lastMethod' => 'GET',
    ], $attributes));
}

/**
 * Returns the ids of a page of errors.
 *
 * @param array{errors: array, total: int} $page The page.
 * @return int[]
 */
function inboxTestIds(array $page): array
{
    return array_map(fn(array $error) => $error['id'], $page['errors']);
}

/**
 * Returns an error's activity actions, oldest first.
 *
 * @param int $id The error id.
 * @return array<int, array<string, mixed>>
 */
function inboxTestActivity(int $id): array
{
    return (new Query())
        ->from(ActivityRecord::tableName())
        ->where(['errorId' => $id])
        ->orderBy(['id' => SORT_ASC])
        ->all();
}

it('registers the service on the plugin', function() {
    expect(Hiccup::getInstance()->getInbox())->toBeInstanceOf(Inbox::class);
});

it('puts each error on the tab for its status', function() {
    $inbox = Hiccup::getInstance()->getInbox();
    $now = CarbonImmutable::now('UTC');

    $unresolved = inboxTestError(['message' => $this->marker]);
    $snoozed = inboxTestError(['message' => $this->marker, 'status' => Status::SNOOZED, 'snoozedUntil' => $now->addHours(5)]);
    $expired = inboxTestError(['message' => $this->marker, 'status' => Status::SNOOZED, 'snoozedUntil' => $now->subHour()]);
    $resolved = inboxTestError(['message' => $this->marker, 'status' => Status::RESOLVED]);

    expect(inboxTestIds($inbox->getPage('unresolved', $this->marker, 1)))->toEqualCanonicalizing([$unresolved, $expired])
        ->and(inboxTestIds($inbox->getPage('snoozed', $this->marker, 1)))->toBe([$snoozed])
        ->and(inboxTestIds($inbox->getPage('resolved', $this->marker, 1)))->toBe([$resolved])
        ->and($inbox->getPage('all', $this->marker, 1)['total'])->toBe(4);
});

it('rejects an unknown tab', function() {
    Hiccup::getInstance()->getInbox()->getPage('archived', '', 1);
})->throws(InvalidArgumentException::class);

it('searches the class, message and file', function() {
    $inbox = Hiccup::getInstance()->getInbox();

    $byClass = inboxTestError(['class' => 'App\\' . $this->marker . 'Exception']);
    $byMessage = inboxTestError(['message' => 'Price ' . $this->marker . ' missing']);
    $byFile = inboxTestError(['file' => 'modules/' . $this->marker . '/Pricing.php']);
    inboxTestError(['message' => 'Unrelated']);

    expect(inboxTestIds($inbox->getPage('all', $this->marker, 1)))->toEqualCanonicalizing([$byClass, $byMessage, $byFile]);
});

it('treats search wildcards as literal text', function() {
    $inbox = Hiccup::getInstance()->getInbox();
    inboxTestError(['message' => $this->marker . ' plain']);

    expect($inbox->getPage('all', $this->marker . '%', 1)['total'])->toBe(0);
});

it('sorts by each sort column, highest first', function(string $sort, string $column) {
    $inbox = Hiccup::getInstance()->getInbox();
    $now = CarbonImmutable::now('UTC');

    $values = [
        'lastSeen' => [$now->subDays(3), $now->subDay(), $now->subDays(2)],
        'firstSeen' => [$now->subDays(30), $now->subDays(10), $now->subDays(20)],
        'count' => [5, 50, 10],
        'userCount' => [1, 9, 4],
    ];

    $ids = [];

    foreach ($values[$column] as $value) {
        $ids[] = inboxTestError(['message' => $this->marker, $column => $value]);
    }

    expect(inboxTestIds($inbox->getPage('all', $this->marker, 1, $sort)))->toBe([$ids[1], $ids[2], $ids[0]]);
})->with([
    ['lastSeen', 'lastSeen'],
    ['firstSeen', 'firstSeen'],
    ['count', 'count'],
    ['userCount', 'userCount'],
]);

it('pages 25 at a time', function() {
    $inbox = Hiccup::getInstance()->getInbox();

    for ($i = 0; $i < 27; $i++) {
        inboxTestError(['message' => $this->marker]);
    }

    expect($inbox->getPage('all', $this->marker, 1)['errors'])->toHaveCount(25)
        ->and($inbox->getPage('all', $this->marker, 2)['errors'])->toHaveCount(2)
        ->and($inbox->getPage('all', $this->marker, 2)['total'])->toBe(27);
});

it('filters by plugin, with site code as its own choice', function() {
    $inbox = Hiccup::getInstance()->getInbox();

    $blitz = inboxTestError(['message' => $this->marker, 'plugin' => 'blitz']);
    $site = inboxTestError(['message' => $this->marker]);
    $module = inboxTestError(['message' => $this->marker, 'plugin' => 'module:members']);

    expect(inboxTestIds($inbox->getPage('all', $this->marker, 1, 'lastSeen', 'blitz')))->toBe([$blitz])
        ->and(inboxTestIds($inbox->getPage('all', $this->marker, 1, 'lastSeen', Inbox::SITE_CODE)))->toBe([$site])
        ->and(inboxTestIds($inbox->getPage('all', $this->marker, 1, 'lastSeen', 'module:members')))->toBe([$module]);
});

it('counts errors per plugin for the filter menu', function() {
    // Fresh services, since each reads the facets once per request.
    $before = (new Inbox())->getPluginFacets('unresolved');

    inboxTestError(['plugin' => 'blitz']);
    inboxTestError(['plugin' => 'blitz']);
    inboxTestError();
    inboxTestError(['plugin' => 'blitz', 'status' => Status::RESOLVED]);

    $after = (new Inbox())->getPluginFacets('unresolved');

    expect(($after['blitz'] ?? 0) - ($before['blitz'] ?? 0))->toBe(2)
        ->and(($after[Inbox::SITE_CODE] ?? 0) - ($before[Inbox::SITE_CODE] ?? 0))->toBe(1);
});

it('reads the plugin facets once per request, and afresh after a triage action', function() {
    $inbox = new Inbox();
    $siteError = inboxTestError();
    $before = $inbox->getPluginFacets('unresolved');

    inboxTestError(['plugin' => 'blitz']);
    $same = $inbox->getPluginFacets('unresolved');

    $inbox->resolve($siteError);
    $afterResolve = $inbox->getPluginFacets('unresolved');

    $originalRequest = Craft::$app->getRequest();
    inboxTestError(['plugin' => 'blitz']);
    Craft::$app->set('request', clone $originalRequest);

    try {
        $nextRequest = $inbox->getPluginFacets('unresolved');
    } finally {
        Craft::$app->set('request', $originalRequest);
    }

    expect($same)->toBe($before)
        ->and($afterResolve['blitz'] ?? 0)->toBe(($before['blitz'] ?? 0) + 1)
        ->and($afterResolve[Inbox::SITE_CODE] ?? 0)->toBe(($before[Inbox::SITE_CODE] ?? 0) - 1)
        ->and($nextRequest['blitz'] ?? 0)->toBe(($before['blitz'] ?? 0) + 2);
});

it('filters by tag', function() {
    $inbox = Hiccup::getInstance()->getInbox();

    $gold = inboxTestError(['message' => $this->marker]);
    $silver = inboxTestError(['message' => $this->marker]);

    Db::insert(ErrorTagRecord::tableName(), ['errorId' => $gold, 'tagKey' => 'plan', 'tagValue' => 'Gold', 'count' => 3]);
    Db::insert(ErrorTagRecord::tableName(), ['errorId' => $silver, 'tagKey' => 'plan', 'tagValue' => 'Silver', 'count' => 1]);

    expect(inboxTestIds($inbox->getPage('all', $this->marker, 1, 'lastSeen', null, ['plan' => 'Gold'])))->toBe([$gold]);
});

it('marks errors first seen within 24 hours as new', function() {
    $inbox = Hiccup::getInstance()->getInbox();
    $now = CarbonImmutable::now('UTC');

    $recent = inboxTestError(['message' => $this->marker, 'firstSeen' => $now->subHours(23)]);
    $old = inboxTestError(['message' => $this->marker, 'firstSeen' => $now->subHours(25)]);

    $rows = [];

    foreach ($inbox->getPage('all', $this->marker, 1)['errors'] as $error) {
        $rows[$error['id']] = $error;
    }

    expect($rows[$recent]['isNew'])->toBeTrue()
        ->and($rows[$old]['isNew'])->toBeFalse();
});

it('marks an error reopened only while reopening is its latest activity', function() {
    $inbox = Hiccup::getInstance()->getInbox();
    $id = inboxTestError(['message' => $this->marker]);
    $now = CarbonImmutable::now('UTC');

    Db::insert(ActivityRecord::tableName(), ['errorId' => $id, 'action' => DbErrorStore::ACTION_REOPENED, 'dateCreated' => Db::prepareDateForDb($now->subHour())]);

    expect($inbox->getPage('all', $this->marker, 1)['errors'][0]['reopened'])->toBeTrue();

    Db::insert(ActivityRecord::tableName(), ['errorId' => $id, 'action' => Inbox::ACTION_RESOLVED, 'dateCreated' => Db::prepareDateForDb($now)]);

    expect($inbox->getPage('all', $this->marker, 1)['errors'][0]['reopened'])->toBeFalse();
});

it('returns one error, or null for a missing one', function() {
    $inbox = Hiccup::getInstance()->getInbox();
    $id = inboxTestError(['message' => $this->marker, 'count' => 7, 'plugin' => 'blitz']);

    $error = $inbox->getError($id);

    expect($error)->toBeArray()
        ->and($error['id'])->toBe($id)
        ->and($error['count'])->toBe(7)
        ->and($error['plugin'])->toBe('blitz')
        ->and($error['lastSeen'])->toBeInstanceOf(DateTimeInterface::class)
        ->and($inbox->getError($id + 100000))->toBeNull();
});

it('zero-fills thirty UTC days of counts', function() {
    $inbox = Hiccup::getInstance()->getInbox();
    $id = inboxTestError();
    $today = CarbonImmutable::now('UTC')->startOfDay();

    Db::insert(ErrorDayRecord::tableName(), ['errorId' => $id, 'day' => $today->format('Y-m-d'), 'count' => 3]);
    Db::insert(ErrorDayRecord::tableName(), ['errorId' => $id, 'day' => $today->subDays(29)->format('Y-m-d'), 'count' => 2]);
    Db::insert(ErrorDayRecord::tableName(), ['errorId' => $id, 'day' => $today->subDays(30)->format('Y-m-d'), 'count' => 99]);

    $days = $inbox->getDailyCounts($id);

    expect($days)->toHaveCount(30)
        ->and(array_key_first($days))->toBe($today->subDays(29)->format('Y-m-d'))
        ->and(array_key_last($days))->toBe($today->format('Y-m-d'))
        ->and($days[$today->format('Y-m-d')])->toBe(3)
        ->and($days[$today->subDays(29)->format('Y-m-d')])->toBe(2)
        ->and(array_sum($days))->toBe(5);
});

it('counts occurrences and users for the day, week and month', function() {
    $inbox = Hiccup::getInstance()->getInbox();
    $id = inboxTestError();
    $now = CarbonImmutable::now('UTC');
    $today = $now->startOfDay();

    foreach ([[0, 3], [3, 4], [20, 5], [40, 100]] as [$ago, $count]) {
        Db::insert(ErrorDayRecord::tableName(), ['errorId' => $id, 'day' => $today->subDays($ago)->format('Y-m-d'), 'count' => $count]);
    }

    inboxTestErrorUser($id, inboxTestUser()->id, $now);
    inboxTestErrorUser($id, inboxTestUser()->id, $now->subDays(5));
    inboxTestErrorUser($id, inboxTestUser()->id, $now->subDays(25));
    inboxTestErrorUser($id, inboxTestUser()->id, $now->subDays(45));

    expect($inbox->getWindowCounts($id))->toBe([
        'day' => ['days' => 1, 'count' => 3, 'users' => 1],
        'week' => ['days' => 7, 'count' => 7, 'users' => 2],
        'month' => ['days' => 30, 'count' => 12, 'users' => 3],
    ]);

    Hiccup::getInstance()->getSettings()->retentionDays = 21;

    expect($inbox->getWindowCounts($id)['month'])->toBe(['days' => 21, 'count' => 12, 'users' => 2]);

    Hiccup::getInstance()->getSettings()->retentionDays = 14;

    expect($inbox->getWindowCounts($id)['month'])->toBe(['days' => 14, 'count' => 7, 'users' => 2]);
});

it('returns the top values per tag key, built-in keys first', function() {
    $inbox = Hiccup::getInstance()->getInbox();
    $id = inboxTestError();

    foreach ([
        ['blitz-cache', 'hit', 4],
        ['plan', 'Bronze', 1],
        ['plan', 'Gold', 5],
        ['plan', 'Silver', 2],
        ['path', '/library', 9],
        ['source', 'web', 9],
        ['plugin', 'blitz', 9],
        ['_hc-seed', '1', 9],
        ['seed', 'sourdough', 1],
        ['form-page', '/contact', 3],
        ['action', 'contact-form/send', 3],
    ] as [$key, $value, $count]) {
        Db::insert(ErrorTagRecord::tableName(), ['errorId' => $id, 'tagKey' => $key, 'tagValue' => $value, 'count' => $count]);
    }

    $breakdown = $inbox->getBreakdown($id, 2);

    expect(array_keys($breakdown))->toBe(['path', 'action', 'form-page', 'plan', 'blitz-cache', 'seed'])
        ->and($breakdown['plan'])->toBe(['Gold' => 5, 'Silver' => 2]);
});

it('gives code context for in-app and vendor frames, never storage or outside the project', function() {
    $inbox = Hiccup::getInstance()->getInbox();
    $self = 'plugins/craft-hiccup/tests/Integration/InboxTest.php';

    $id = inboxTestError([
        'file' => $self,
        'line' => 20,
        'lastFrames' => json_encode([
            ['file' => $self, 'line' => 10, 'class' => null, 'function' => 'inboxTestError'],
            ['file' => '../../etc/passwd', 'line' => 1, 'class' => null, 'function' => 'escape'],
            ['file' => 'vendor/craftcms/cms/src/Craft.php', 'line' => 30, 'class' => 'Craft', 'function' => 'boot'],
            ['file' => 'storage/runtime/compiled_templates/ab/abc.php', 'line' => 40, 'class' => null, 'function' => 'render'],
        ]),
    ]);

    $frames = $inbox->getFrames($id);
    $lines = file(CRAFT_BASE_PATH . '/' . $self, FILE_IGNORE_NEW_LINES);
    $vendorLines = file(CRAFT_BASE_PATH . '/vendor/craftcms/cms/src/Craft.php', FILE_IGNORE_NEW_LINES);

    expect($frames)->toHaveCount(5)
        ->and($frames[0]['headline'])->toBeTrue()
        ->and($frames[0]['line'])->toBe(20)
        ->and($frames[0]['context'])->toHaveKeys([15, 20, 25])
        ->and($frames[0]['context'][20])->toBe($lines[19])
        ->and($frames[1]['inApp'])->toBeTrue()
        ->and($frames[1]['context'])->toHaveKey(10)
        ->and($frames[2]['context'])->toBeNull()
        ->and($frames[3]['inApp'])->toBeFalse()
        ->and($frames[3]['context'])->toHaveKeys([25, 30, 35])
        ->and($frames[3]['context'][30])->toBe($vendorLines[29])
        ->and($frames[4]['inApp'])->toBeFalse()
        ->and($frames[4]['context'])->toBeNull();
});

it('shows no code for a frame in the config folder', function() {
    $inbox = Hiccup::getInstance()->getInbox();
    $id = inboxTestError([
        'file' => 'config/general.php',
        'line' => 1,
        'lastFrames' => json_encode([
            ['file' => './config/app.php', 'line' => 1, 'class' => null, 'function' => 'a'],
        ]),
    ]);

    $frames = $inbox->highlightFrames($inbox->getFrames($id));

    expect($frames[0]['inApp'])->toBeTrue()
        ->and($frames[0]['context'])->toBeNull()
        ->and($frames[0]['contextHtml'])->toBeNull()
        ->and($frames[1]['context'])->toBeNull();
});

it('masks credential values in the code lines the trace shows', function() {
    $inbox = Hiccup::getInstance()->getInbox();
    $relative = 'plugins/craft-hiccup/tests/hiccup-mask-' . StringHelper::randomString(6) . '.php';
    $absolute = CRAFT_BASE_PATH . '/' . $relative;

    file_put_contents($absolute, "<?php\n\$apiKey = 'sk_live_abc123secret';\n\$name = 'visible';\n");

    try {
        $id = inboxTestError(['file' => $relative, 'line' => 2, 'lastFrames' => '[]']);
        $frames = $inbox->highlightFrames($inbox->getFrames($id));
        $html = implode('', $frames[0]['contextHtml']);

        expect($frames[0]['context'][2])->toBe("\$apiKey = '" . QuotedSource::MASK . "';")
            ->and($frames[0]['context'][3])->toBe("\$name = 'visible';")
            ->and($html)->not->toContain('sk_live_abc123secret');
    } finally {
        if (is_file($absolute)) {
            unlink($absolute);
        }
    }
});

it('never reads code from a storage folder that is not named storage/', function() {
    // The `storage/` prefix rule cannot catch a custom storage folder such as
    // the suite's `storage-test/`, so only the real-path storage check stands
    // between these frames and the file's code.
    $inbox = Hiccup::getInstance()->getInbox();
    $root = realpath(CRAFT_BASE_PATH);
    $storage = realpath(Craft::$app->getPath()->getStoragePath());

    if ($storage === false || !str_starts_with($storage, $root . '/') || str_starts_with($storage, $root . '/storage/') || $storage === $root . '/storage') {
        $this->markTestSkipped('Needs a storage folder inside the project root with a name other than storage.');
    }

    $relative = substr($storage, strlen($root) + 1) . '/runtime/hiccup-test-' . StringHelper::randomString(6) . '.php';
    $absolute = $root . '/' . $relative;

    if (!is_dir(dirname($absolute))) {
        mkdir(dirname($absolute), 0775, true);
    }

    file_put_contents($absolute, "<?php\n// storage marker\n");

    try {
        $id = inboxTestError([
            'file' => $relative,
            'line' => 2,
            'lastFrames' => json_encode([
                ['file' => 'vendor/../' . $relative, 'line' => 2, 'class' => null, 'function' => 'a'],
            ]),
        ]);

        $frames = $inbox->getFrames($id);

        expect($frames[0]['inApp'])->toBeTrue()
            ->and($frames[0]['context'])->toBeNull()
            ->and($frames[1]['context'])->toBeNull();
    } finally {
        if (is_file($absolute)) {
            unlink($absolute);
        }
    }
});

it('groups runs of vendor frames between in-app frames', function() {
    $inbox = Hiccup::getInstance()->getInbox();
    $frames = [
        ['file' => 'modules/a.php', 'inApp' => true],
        ['file' => 'vendor/a.php', 'inApp' => false],
        ['file' => 'vendor/b.php', 'inApp' => false],
        ['file' => 'modules/b.php', 'inApp' => true],
        ['file' => 'modules/c.php', 'inApp' => true],
        ['file' => 'storage/c.php', 'inApp' => false],
    ];

    $groups = $inbox->groupFrames($frames);

    expect(array_map(fn(array $group) => [$group['inApp'], array_column($group['frames'], 'file')], $groups))->toBe([
        [true, ['modules/a.php']],
        [false, ['vendor/a.php', 'vendor/b.php']],
        [true, ['modules/b.php', 'modules/c.php']],
        [false, ['storage/c.php']],
    ])
        ->and(array_column(array_merge(...array_column($groups, 'frames')), 'index'))->toBe([0, 1, 2, 3, 4, 5]);
});

it('summarises an error for the strip', function() {
    $inbox = Hiccup::getInstance()->getInbox();
    $now = CarbonImmutable::now('UTC');
    $today = $now->startOfDay();
    $id = inboxTestError([
        'count' => 120,
        'userCount' => 2,
        'anonymousCount' => 7,
        'plugin' => 'module:members',
        'source' => 'web',
        'firstSeen' => $now->subDays(40),
        'lastSeen' => $now,
    ]);

    foreach ([[0, 3], [5, 4], [29, 2], [30, 100]] as [$ago, $count]) {
        Db::insert(ErrorDayRecord::tableName(), ['errorId' => $id, 'day' => $today->subDays($ago)->format('Y-m-d'), 'count' => $count]);
    }

    foreach ([['/library', 9], ['/shop', 4], ['/about', 1], ['source', 9]] as [$value, $count]) {
        Db::insert(ErrorTagRecord::tableName(), [
            'errorId' => $id,
            'tagKey' => $value === 'source' ? 'source' : 'path',
            'tagValue' => $value === 'source' ? 'web' : $value,
            'count' => $count,
        ]);
    }

    $summary = $inbox->getSummary($id);

    expect($summary['occurrences']['total'])->toBe(120)
        ->and($summary['occurrences']['last30'])->toBe(9)
        ->and($summary['occurrences']['days'])->toHaveCount(30)
        ->and($summary['urls'])->toBe(['count' => 3, 'top' => '/library', 'capped' => false])
        ->and($summary['users'])->toBe([
            'count' => 2,
            'signedIn' => 0,
            'anonymous' => 7,
            'visitors' => [
                'user' => 0,
                'likely-human' => 0,
                'bot' => 0,
                'possible-bot' => 0,
                'people' => 0,
                'bots' => 0,
                'system' => 0,
                'unclassified' => 120,
                'recorded' => 0,
            ],
        ])
        ->and($summary['plugin'])->toBe('module:members')
        ->and($summary['pluginLabel'])->toBe('Module: members')
        ->and($summary['source'])->toBe('web')
        ->and($summary['firstSeen']->toDateString())->toBe($now->subDays(40)->toDateString())
        ->and($summary['lastSeen']->toDateString())->toBe($now->toDateString());
});

it('marks the URL count capped once paths overflow into (other), and has nothing for a missing error', function() {
    $inbox = Hiccup::getInstance()->getInbox();
    $id = inboxTestError();

    Db::insert(ErrorTagRecord::tableName(), ['errorId' => $id, 'tagKey' => 'path', 'tagValue' => '/a', 'count' => 1]);
    Db::insert(ErrorTagRecord::tableName(), ['errorId' => $id, 'tagKey' => 'path', 'tagValue' => '(other)', 'count' => 30]);

    expect($inbox->getSummary($id)['urls'])->toBe(['count' => 1, 'top' => '/a', 'capped' => true])
        ->and($inbox->getSummary($id + 100000))->toBe([]);
});

it('decodes the stored environment on the error', function() {
    $inbox = Hiccup::getInstance()->getInbox();
    $id = inboxTestError(['lastContext' => json_encode([
        'craftVersion' => '5.6.0',
        'craftEdition' => 'Pro',
        'phpVersion' => '8.2.1',
        'requestType' => 'cp',
        'isLivePreview' => false,
        'plugins' => ['seomatic' => '5.1.0'],
        'browser' => 'Chrome 129',
        'os' => 'Windows',
    ])]);
    $bare = inboxTestError();

    expect($inbox->getError($id)['lastContext'])->toMatchArray([
        'craftVersion' => '5.6.0',
        'requestType' => 'cp',
        'plugins' => ['seomatic' => '5.1.0'],
        'browser' => 'Chrome 129',
    ])
        ->and($inbox->getError($bare)['lastContext'])->toBeNull();
});

it('reads a Twig error from the site templates folder', function() {
    $inbox = Hiccup::getInstance()->getInbox();
    $id = inboxTestError(['file' => 'templates:404', 'line' => 1, 'lastFrames' => '[]']);

    $frames = $inbox->getFrames($id);
    $lines = file(Craft::$app->getPath()->getSiteTemplatesPath() . '/404.twig', FILE_IGNORE_NEW_LINES);

    expect($frames)->toHaveCount(1)
        ->and($frames[0]['file'])->toBe('templates:404')
        ->and($frames[0]['inApp'])->toBeTrue()
        ->and($frames[0]['context'][1])->toBe($lines[0]);
});

it('counts only the sources it knows, so a source tag a plugin set cannot reach the header, Copy for AI or the email', function() {
    $inbox = Hiccup::getInstance()->getInbox();
    $id = inboxTestError();

    foreach (['web' => 3, 'console' => 1, 'Visit evil.example now' => 9] as $value => $count) {
        Db::insert(ErrorTagRecord::tableName(), ['errorId' => $id, 'tagKey' => 'source', 'tagValue' => $value, 'count' => $count]);
    }

    expect($inbox->getSourceCounts([$id]))->toEqual([$id => ['web' => 3, 'console' => 1]])
        ->and($inbox->sourceMixLabel($inbox->getSourceCounts([$id])[$id]))->toBe('Web 3 · Console 1');
});

it('refuses a Twig name that climbs out of the templates folder', function() {
    $inbox = Hiccup::getInstance()->getInbox();
    $id = inboxTestError(['file' => 'templates:../../../../etc/passwd', 'line' => 1, 'lastFrames' => '[]']);

    expect($inbox->getFrames($id)[0]['context'])->toBeNull();
});

it('lists the users an error hit, skipping trashed users', function() {
    $inbox = Hiccup::getInstance()->getInbox();
    $id = inboxTestError();
    $now = CarbonImmutable::now('UTC');

    $kept = inboxTestUser('Aoife');
    $trashed = inboxTestUser('Seán');

    inboxTestErrorUser($id, $kept->id, $now, ['plan' => 'Gold', 'groupHandles' => '["members"]', 'lastUrl' => 'https://example.test/library']);
    inboxTestErrorUser($id, $trashed->id, $now->subHour());

    expect(Craft::$app->getElements()->deleteElement($trashed))->toBeTrue();

    $users = $inbox->getUsers($id);

    expect($users)->toHaveCount(1)
        ->and($users[0]['userId'])->toBe($kept->id)
        ->and($users[0]['name'])->toBe('Aoife')
        ->and($users[0]['email'])->toBe($kept->email)
        ->and($users[0]['cpEditUrl'])->toBe($kept->getCpEditUrl())
        ->and($users[0]['plan'])->toBe('Gold')
        ->and($users[0]['groups'])->toBe(['members'])
        ->and($users[0]['thumbHtml'])->not->toContain('gravatar')
        // With no photo, Craft draws the user's initials rather than its generic silhouette.
        ->and($users[0]['thumbHtml'])->toContain('<svg')
        ->and($users[0]['thumbHtml'])->toContain('>A</text>');
});

it('ranks the users an error hit by occurrences, then by recency, keeping deleted users', function() {
    $inbox = Hiccup::getInstance()->getInbox();
    $id = inboxTestError();
    $now = CarbonImmutable::now('UTC');

    $recent = inboxTestUser('Recent');
    $most = inboxTestUser('Most');
    $tiedOlder = inboxTestUser('Older');
    $tiedNewer = inboxTestUser('Newer');
    $gone = inboxTestUser('Gone');

    // Deleting a user erases their rows, so the gone user is trashed before its row is written.
    expect(Craft::$app->getElements()->deleteElement($gone))->toBeTrue();

    inboxTestErrorUser($id, $recent->id, $now, ['count' => 1]);
    inboxTestErrorUser($id, $most->id, $now->subDays(30), ['count' => 9]);
    inboxTestErrorUser($id, $tiedOlder->id, $now->subDays(3), ['count' => 5]);
    inboxTestErrorUser($id, $tiedNewer->id, $now->subDays(2), ['count' => 5]);
    inboxTestErrorUser($id, $gone->id, $now->subDay(), ['count' => 7]);

    $top = $inbox->getTopUsers($id);

    expect(array_column($top, 'userId'))->toBe([$most->id, $gone->id, $tiedNewer->id])
        ->and(array_column($top, 'deleted'))->toBe([false, true, false])
        ->and(array_column($top, 'name'))->toBe(['Most', null, 'Newer'])
        ->and($inbox->getTopUsers($id, 5))->toHaveCount(5)
        ->and($inbox->getTopUsers(inboxTestError()))->toBe([]);
});

it('lists the errors a user hit, most recent first', function() {
    $inbox = Hiccup::getInstance()->getInbox();
    $user = inboxTestUser();
    $now = CarbonImmutable::now('UTC');

    $older = inboxTestError();
    $newer = inboxTestError();
    inboxTestErrorUser($older, $user->id, $now->subDay());
    inboxTestErrorUser($newer, $user->id, $now);

    expect(array_map(fn(array $error) => $error['id'], $inbox->getErrorsForUser($user->id)))->toBe([$newer, $older]);
});

it('resolves with a note and logs who did it', function() {
    $inbox = Hiccup::getInstance()->getInbox();
    $user = inboxTestUser();
    $this->actingAs(fn() => $user);
    $id = inboxTestError(['status' => Status::SNOOZED, 'snoozedUntil' => CarbonImmutable::now('UTC')->addDay()]);

    expect($inbox->resolve($id, 'Fixed in the members module'))->toBeTrue();

    $error = $inbox->getError($id);
    $activity = inboxTestActivity($id);

    expect($error['status'])->toBe(Status::RESOLVED)
        ->and($error['snoozedUntil'])->toBeNull()
        ->and($activity)->toHaveCount(1)
        ->and($activity[0]['action'])->toBe(Inbox::ACTION_RESOLVED)
        ->and((int)$activity[0]['userId'])->toBe($user->id)
        ->and($activity[0]['note'])->toBe('Fixed in the members module');
});

it('rejects a resolve note over 1000 characters', function() {
    $id = inboxTestError();

    Hiccup::getInstance()->getInbox()->resolve($id, str_repeat('a', 1001));
})->throws(InvalidArgumentException::class);

it('unresolves a resolved error', function() {
    $inbox = Hiccup::getInstance()->getInbox();
    $id = inboxTestError(['status' => Status::RESOLVED]);

    expect($inbox->unresolve($id))->toBeTrue()
        ->and($inbox->getError($id)['status'])->toBe(Status::UNRESOLVED)
        ->and(inboxTestActivity($id)[0]['action'])->toBe(Inbox::ACTION_UNRESOLVED)
        ->and($inbox->unresolve($id))->toBeFalse();
});

it('snoozes for 24 hours or 7 days', function(int $hours) {
    $inbox = Hiccup::getInstance()->getInbox();
    $id = inboxTestError();

    expect($inbox->snooze($id, $hours))->toBeTrue();

    $error = $inbox->getError($id);
    $expected = CarbonImmutable::now('UTC')->addHours($hours);

    expect($error['status'])->toBe(Status::SNOOZED)
        ->and(abs($error['snoozedUntil']->getTimestamp() - $expected->getTimestamp()))->toBeLessThan(60)
        ->and(inboxTestActivity($id)[0]['action'])->toBe(Inbox::ACTION_SNOOZED)
        ->and(inboxTestActivity($id)[0]['detail'])->toBe((string)$hours);
})->with([24, 168]);

it('rejects any other snooze length', function() {
    $id = inboxTestError();

    Hiccup::getInstance()->getInbox()->snooze($id, 5);
})->throws(InvalidArgumentException::class);

it('deletes an error with its rows', function() {
    $inbox = Hiccup::getInstance()->getInbox();
    $id = inboxTestError();

    expect($inbox->delete($id))->toBeTrue()
        ->and($inbox->getError($id))->toBeNull()
        ->and($inbox->delete($id))->toBeFalse();
});

it('bulk resolves only the given errors and logs each', function() {
    $inbox = Hiccup::getInstance()->getInbox();
    $user = inboxTestUser();
    $this->actingAs(fn() => $user);

    $a = inboxTestError();
    $b = inboxTestError();
    $c = inboxTestError();

    expect($inbox->bulk('resolve', [$a, $b]))->toBe(2)
        ->and($inbox->getError($a)['status'])->toBe(Status::RESOLVED)
        ->and($inbox->getError($b)['status'])->toBe(Status::RESOLVED)
        ->and($inbox->getError($c)['status'])->toBe(Status::UNRESOLVED)
        ->and(inboxTestActivity($a))->toHaveCount(1)
        ->and((int)inboxTestActivity($a)[0]['userId'])->toBe($user->id)
        ->and(inboxTestActivity($b))->toHaveCount(1)
        ->and(inboxTestActivity($c))->toHaveCount(0);
});

it('bulk snoozes, unresolves and deletes', function() {
    $inbox = Hiccup::getInstance()->getInbox();
    $a = inboxTestError();
    $b = inboxTestError(['status' => Status::RESOLVED]);
    $c = inboxTestError();

    expect($inbox->bulk('snooze', [$a], 24))->toBe(1)
        ->and($inbox->getError($a)['status'])->toBe(Status::SNOOZED)
        ->and($inbox->bulk('unresolve', [$b]))->toBe(1)
        ->and($inbox->getError($b)['status'])->toBe(Status::UNRESOLVED)
        ->and($inbox->bulk('delete', [$c]))->toBe(1)
        ->and($inbox->getError($c))->toBeNull();
});

it('rejects an unknown bulk action', function() {
    Hiccup::getInstance()->getInbox()->bulk('archive', [1]);
})->throws(InvalidArgumentException::class);

it('bulk resolves everything that matches the filter', function() {
    $inbox = Hiccup::getInstance()->getInbox();

    $a = inboxTestError(['message' => $this->marker, 'plugin' => 'blitz']);
    $b = inboxTestError(['message' => $this->marker, 'plugin' => 'blitz']);
    $other = inboxTestError(['message' => $this->marker]);

    expect($inbox->bulkMatching('resolve', 'unresolved', $this->marker, 'blitz'))->toBe(2)
        ->and($inbox->getError($a)['status'])->toBe(Status::RESOLVED)
        ->and($inbox->getError($b)['status'])->toBe(Status::RESOLVED)
        ->and($inbox->getError($other)['status'])->toBe(Status::UNRESOLVED);
});

it('caps a bulk match at the limit per request', function() {
    $inbox = Hiccup::getInstance()->getInbox();
    $now = Db::prepareDateForDb(CarbonImmutable::now('UTC'));
    $rows = [];

    for ($i = 0; $i < Inbox::BULK_LIMIT + 1; $i++) {
        $rows[] = [sha1($this->marker . $i), 'RuntimeException', $this->marker, 'a.php', 1, 'web', 'test', Status::UNRESOLVED, $now, $now, $now, $now, StringHelper::UUID()];
    }

    Db::batchInsert(ErrorRecord::tableName(), ['fingerprint', 'class', 'message', 'file', 'line', 'source', 'environment', 'status', 'firstSeen', 'lastSeen', 'dateCreated', 'dateUpdated', 'uid'], $rows);

    expect($inbox->bulkMatching('delete', 'all', $this->marker, null))->toBe(Inbox::BULK_LIMIT)
        ->and($inbox->getPage('all', $this->marker, 1)['total'])->toBe(1);
});

it('lists activity newest first with the acting user name', function() {
    $inbox = Hiccup::getInstance()->getInbox();
    $user = inboxTestUser('Ciara');
    $this->actingAs(fn() => $user);
    $id = inboxTestError();

    Db::insert(ActivityRecord::tableName(), ['errorId' => $id, 'action' => DbErrorStore::ACTION_FIRST_SEEN, 'dateCreated' => Db::prepareDateForDb(CarbonImmutable::now('UTC')->subDay())]);
    $inbox->snooze($id, 24);

    $activity = $inbox->getActivity($id);

    expect($activity)->toHaveCount(2)
        ->and($activity[0]['action'])->toBe(Inbox::ACTION_SNOOZED)
        ->and($activity[0]['userName'])->toBe('Ciara')
        ->and($activity[1]['action'])->toBe(DbErrorStore::ACTION_FIRST_SEEN)
        ->and($activity[1]['userName'])->toBeNull();
});

it('caches the unresolved count until a triage action', function() {
    $inbox = Hiccup::getInstance()->getInbox();
    $before = $inbox->getUnresolvedCount();

    $id = inboxTestError();

    expect($inbox->getUnresolvedCount())->toBe($before);

    $inbox->resolve($id);
    $inbox->unresolve($id);

    expect($inbox->getUnresolvedCount())->toBe($before + 1);
});

it('restarts a snooze applied again straight away', function() {
    $inbox = Hiccup::getInstance()->getInbox();
    $id = inboxTestError();

    expect($inbox->snooze($id, 24))->toBeTrue()
        ->and($inbox->snooze($id, 24))->toBeTrue()
        ->and(inboxTestActivity($id))->toHaveCount(2)
        ->and($inbox->snooze($id + 100000, 24))->toBeFalse();
});

it('treats a path that steps into vendor or storage as not in-app', function() {
    $inbox = Hiccup::getInstance()->getInbox();

    $id = inboxTestError([
        'file' => 'modules/../vendor/craftcms/cms/src/Craft.php',
        'line' => 10,
        'lastFrames' => json_encode([
            ['file' => './storage/runtime/x.php', 'line' => 1, 'class' => null, 'function' => 'a'],
            ['file' => 'plugins/craft-hiccup/tests/../tests/Integration/InboxTest.php', 'line' => 10, 'class' => null, 'function' => 'b'],
        ]),
    ]);

    $frames = $inbox->getFrames($id);

    expect($frames[0]['inApp'])->toBeFalse()
        ->and($frames[0]['file'])->toBe('modules/../vendor/craftcms/cms/src/Craft.php')
        ->and($frames[0]['context'])->toHaveKey(10)
        ->and($frames[1]['inApp'])->toBeFalse()
        ->and($frames[1]['context'])->toBeNull()
        ->and($frames[2]['inApp'])->toBeTrue()
        ->and($frames[2]['context'])->toHaveKey(10);
});

it('works through more than the bulk limit on a tab the action does not empty', function(string $action, ?int $hours) {
    $inbox = Hiccup::getInstance()->getInbox();
    $now = Db::prepareDateForDb(CarbonImmutable::now('UTC'));
    $rows = [];

    for ($i = 0; $i < Inbox::BULK_LIMIT + 1; $i++) {
        $rows[] = [sha1($this->marker . $i), 'RuntimeException', $this->marker, 'a.php', 1, 'web', 'test', Status::UNRESOLVED, $now, $now, $now, $now, StringHelper::UUID()];
    }

    Db::batchInsert(ErrorRecord::tableName(), ['fingerprint', 'class', 'message', 'file', 'line', 'source', 'environment', 'status', 'firstSeen', 'lastSeen', 'dateCreated', 'dateUpdated', 'uid'], $rows);

    expect($inbox->bulkMatching($action, 'all', $this->marker, null, $hours))->toBe(Inbox::BULK_LIMIT)
        ->and($inbox->bulkMatching($action, 'all', $this->marker, null, $hours))->toBe(1)
        ->and($inbox->bulkMatching($action, 'all', $this->marker, null, $hours))->toBe(0)
        ->and($inbox->getPage('unresolved', $this->marker, 1)['total'])->toBe(0);

    if ($action !== 'resolve') {
        return;
    }

    expect($inbox->bulkMatching('unresolve', 'all', $this->marker, null))->toBe(Inbox::BULK_LIMIT)
        ->and($inbox->bulkMatching('unresolve', 'all', $this->marker, null))->toBe(1)
        ->and($inbox->bulkMatching('unresolve', 'all', $this->marker, null))->toBe(0);
})->with([
    ['resolve', null],
    ['snooze', 24],
]);
