<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

use Carbon\CarbonImmutable;
use craft\db\Query;
use craft\elements\User;
use craft\enums\CmsEdition;
use craft\helpers\Db;
use craft\helpers\Json;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use johnhenry\hiccup\Hiccup;
use johnhenry\hiccup\events\RegisterIssueTrackersEvent;
use johnhenry\hiccup\helpers\CsrfFailure;
use johnhenry\hiccup\helpers\TagKeys;
use johnhenry\hiccup\issues\GitHubIssueTracker;
use johnhenry\hiccup\issues\IssueTrackerException;
use johnhenry\hiccup\records\ActivityRecord;
use johnhenry\hiccup\records\ErrorRecord;
use johnhenry\hiccup\records\ErrorTagRecord;
use johnhenry\hiccup\records\OccurrenceRecord;
use johnhenry\hiccup\storage\DbErrorStore;
use johnhenry\hiccup\tests\support\Seeder;
use johnhenry\hiccupcore\Occurrence;
use johnhenry\hiccupcore\Source;
use johnhenry\hiccupcore\Status;
use johnhenry\hiccupcore\Visitor;
use johnhenry\hiccup\services\Issues;
use yii\base\Event;

beforeEach(function() {
    $this->originalEdition = Craft::$app->edition;
    Craft::$app->edition = CmsEdition::Pro;

    $this->devMode = Craft::$app->getConfig()->getGeneral()->devMode;
    Craft::$app->getConfig()->getGeneral()->devMode = true;

    $this->now = CarbonImmutable::parse('2026-12-01 12:00:00', 'UTC');
});

afterEach(function() {
    Craft::$app->getConfig()->getGeneral()->devMode = $this->devMode;
    Craft::$app->edition = $this->originalEdition;
});

/**
 * Returns how many error rows there are.
 *
 * @return int
 */
function seederTestErrorCount(): int
{
    return (int)(new Query())->from(ErrorRecord::tableName())->count();
}

/**
 * Returns the ids of the errors carrying the seed tag.
 *
 * @return int[]
 */
function seederTestSeedIds(): array
{
    return array_map('intval', (new Query())
        ->select('errorId')
        ->from(ErrorTagRecord::tableName())
        ->where(['tagKey' => TagKeys::SEED, 'tagValue' => '1'])
        ->column());
}

/**
 * Returns a comparable snapshot of every error.
 *
 * @return array<int, array<string, mixed>>
 */
function seederTestSnapshot(): array
{
    return (new Query())
        ->select(['fingerprint', 'class', 'message', 'source', 'url', 'status', 'count', 'userCount', 'anonymousCount', 'firstSeen', 'lastSeen', 'plugin'])
        ->from(ErrorRecord::tableName())
        ->orderBy(['fingerprint' => SORT_ASC])
        ->all();
}

it('seeds the requested number of errors covering every source, status and visitor verdict', function() {
    $result = (new Seeder())->seed(60, 30, 7, $this->now);

    expect($result['errors'])->toBe(60)
        ->and(seederTestErrorCount())->toBe(60)
        ->and(count(seederTestSeedIds()))->toBe(60);

    $sources = (new Query())->select('source')->distinct()->from(ErrorRecord::tableName())->column();
    expect($sources)->toContain(Source::WEB, Source::CONSOLE, Source::QUEUE, Source::LOG);

    $statuses = (new Query())->select('status')->distinct()->from(ErrorRecord::tableName())->column();
    expect($statuses)->toContain(Status::UNRESOLVED, Status::SNOOZED, Status::RESOLVED);

    $verdicts = (new Query())->select('visitor')->distinct()->from(OccurrenceRecord::tableName())->column();
    expect($verdicts)->toContain(Visitor::USER, Visitor::LIKELY_HUMAN, Visitor::POSSIBLE_BOT, Visitor::BOT, Visitor::SYSTEM);

    $nowDb = $this->now->format('Y-m-d H:i:s');
    $snoozed = (new Query())->select('snoozedUntil')->from(ErrorRecord::tableName())->where(['status' => Status::SNOOZED])->column();
    expect(array_filter($snoozed, fn($until) => $until < $nowDb))->not->toBeEmpty()
        ->and(array_filter($snoozed, fn($until) => $until > $nowDb))->not->toBeEmpty();

    $actions = (new Query())->select('action')->distinct()->from(ActivityRecord::tableName())->column();
    expect($actions)->toContain('first-seen', 'resolved', 'snoozed', 'reopened', 'issue-created');

    $linked = (new Query())->from(ErrorRecord::tableName())->where(['not', ['issueNumber' => null]])->all();
    expect($linked)->toHaveCount(1)
        ->and($linked[0]['issueState'])->toBe('open')
        ->and($linked[0]['issueUrl'])->toStartWith('https://github.com/');

    $keys = (new Query())->select('tagKey')->distinct()->from(ErrorTagRecord::tableName())->column();
    expect($keys)->toContain('path', 'site', 'plugin', 'plan', 'browser', 'os', 'visitor', 'source', TagKeys::SEED, 'action', 'form-page');

    if (Craft::$app->getUserGroups()->getAllGroups() !== []) {
        expect($keys)->toContain('group');
    }

    expect((int)(new Query())->from(ErrorRecord::tableName())->where(['alertPending' => true])->count())->toBe(0);

    expect(strcmp((string)(new Query())->from(ErrorRecord::tableName())->max('lastSeen'), $nowDb))->toBeLessThanOrEqual(0);
});

it('seeds front end and control panel errors, with the control panel ones signed in and under the control panel', function() {
    (new Seeder())->seed(60, 30, 7, $this->now);

    $site = (int)(new Query())->from(ErrorRecord::tableName())->where(['>', 'siteCount', 0])->count();
    $cp = (int)(new Query())->from(ErrorRecord::tableName())->where(['>', 'cpCount', 0])->count();
    $neither = (int)(new Query())->from(ErrorRecord::tableName())->where(['siteCount' => 0, 'cpCount' => 0])->count();
    $nonWeb = (int)(new Query())->from(ErrorRecord::tableName())->where(['not', ['source' => Source::WEB]])->count();

    expect($site)->toBeGreaterThan($cp)
        ->and($cp)->toBeGreaterThan(0)
        ->and($neither)->toBe($nonWeb);

    $trigger = Craft::$app->getConfig()->getGeneral()->cpTrigger ?? 'admin';
    $cpOccurrences = array_filter(
        (new Query())->select(['context', 'url', 'visitor'])->from(OccurrenceRecord::tableName())->all(),
        fn(array $row) => in_array(Json::decode((string)$row['context'])['requestType'] ?? null, ['cp', 'action'], true)
            && str_contains((string)$row['url'], '/' . $trigger . '/'),
    );

    expect($cpOccurrences)->not->toBeEmpty();

    foreach ($cpOccurrences as $row) {
        expect($row['visitor'])->toBe(Visitor::USER);
    }
});

it('points seeded frames at statement lines outside Hiccup and groups CSRF failures on Yii\'s throw line', function() {
    (new Seeder())->seed(60, 30, 7, $this->now);
    $root = rtrim(str_replace('\\', '/', (string)Craft::getAlias('@root')), '/');
    $rows = (new Query())->select(['file', 'line', 'message', 'lastFrames'])->from(ErrorRecord::tableName())->all();
    $checked = 0;

    foreach ($rows as $row) {
        expect((string)$row['file'])->not->toStartWith('plugins/craft-hiccup/');

        foreach (Json::decode((string)($row['lastFrames'] ?? '[]')) ?? [] as $frame) {
            $file = ltrim(str_replace($root, '', str_replace('\\', '/', (string)$frame['file'])), '/');

            if (!str_ends_with($file, '.php') || !is_file($root . '/' . $file)) {
                continue;
            }

            $text = trim(file($root . '/' . $file, FILE_IGNORE_NEW_LINES)[(int)$frame['line'] - 1] ?? '');
            expect($text)->not->toMatch('#^(\*|/[/*]|\#)#')
                ->and($text)->not->toBe('');
            $checked++;
        }
    }

    expect($checked)->toBeGreaterThan(0);

    $csrf = array_values(array_filter($rows, fn(array $row) => $row['message'] === CsrfFailure::MESSAGE));
    expect($csrf)->toHaveCount(1)
        ->and(file($root . '/' . $csrf[0]['file'], FILE_IGNORE_NEW_LINES)[(int)$csrf[0]['line'] - 1])->toContain(CsrfFailure::MESSAGE);
});

it('creates eight seed users and reuses them on a second run', function() {
    $seeder = new Seeder();
    $seeder->seed(10, 30, 3, $this->now);
    $seeder->seed(10, 30, 3, $this->now);

    $users = User::find()->status(null)->email('hc-seed-*')->all();

    expect($users)->toHaveCount(8);

    foreach ($users as $user) {
        expect($user->email)->toMatch('/^hc-seed-[1-8]@example\.com$/');
    }
});

it('purges only seeded errors and seed users', function() {
    $store = Hiccup::getInstance()->getRecorder()->getStore();
    $store->record(new Occurrence(
        sha1('real'),
        RuntimeException::class,
        'A real error',
        'modules/Module.php',
        10,
        Source::WEB,
        'https://example.com/real',
        500,
        [],
        'dev',
        $this->now,
        null,
        ['source' => ['web']],
    ));

    $real = new User();
    $real->username = 'real-person';
    $real->firstName = 'Real';
    $real->email = 'real-person@example.com';
    expect(Craft::$app->getElements()->saveElement($real))->toBeTrue();

    foreach (['hc-seed-1@other.com', 'hc-seed-9@example.com'] as $lookalike) {
        $other = new User();
        $other->username = $lookalike;
        $other->email = $lookalike;
        expect(Craft::$app->getElements()->saveElement($other))->toBeTrue();
    }

    $seeder = new Seeder();
    $seeder->seed(20, 30, 4, $this->now);

    expect(seederTestErrorCount())->toBe(21);

    $purged = $seeder->purge();

    expect($purged['errors'])->toBe(20)
        ->and($purged['users'])->toBe(8)
        ->and(seederTestErrorCount())->toBe(1)
        ->and(seederTestSeedIds())->toBe([])
        ->and((int)(new Query())->from(ErrorTagRecord::tableName())->where(['tagKey' => TagKeys::SEED])->count())->toBe(0)
        ->and(User::find()->status(null)->trashed(null)->email(['hc-seed-1@example.com', 'hc-seed-8@example.com'])->count())->toEqual(0)
        ->and($purged['failed'])->toBe(0)
        ->and(User::find()->status(null)->email('real-person@example.com')->count())->toEqual(1)
        ->and(User::find()->status(null)->email(['hc-seed-1@other.com', 'hc-seed-9@example.com'])->count())->toEqual(2);

    $store->record(new Occurrence(
        sha1('real'),
        RuntimeException::class,
        'A real error',
        'modules/Module.php',
        10,
        Source::WEB,
        'https://example.com/real',
        500,
        [],
        'dev',
        $this->now,
        null,
    ));

    expect((int)(new Query())->select('count')->from(ErrorRecord::tableName())->where(['fingerprint' => sha1('real')])->scalar())->toBe(2);
});

it('is repeatable with the same seed and differs with another', function() {
    $seeder = new Seeder();

    $seeder->seed(25, 30, 5, $this->now);
    $first = seederTestSnapshot();
    $seeder->purge();
    expect(seederTestErrorCount())->toBe(0);

    $seeder->seed(25, 30, 5, $this->now);
    $second = seederTestSnapshot();
    $seeder->purge();

    $seeder->seed(25, 30, 6, $this->now);
    $third = seederTestSnapshot();

    expect($second)->toBe($first)
        ->and($third)->not->toBe($first);
});

it('masks seeded passwords, cookies and authorization headers', function() {
    (new Seeder())->seed(60, 30, 7, $this->now);

    $requests = (new Query())->select('request')->from(OccurrenceRecord::tableName())->where(['not', ['request' => null]])->column();

    expect($requests)->not->toBeEmpty();

    $masked = false;
    $hasPasswordField = false;

    foreach ($requests as $json) {
        expect($json)->not->toContain('Hunter2-Not-A-Real-Pass')
            ->and($json)->not->toContain('seedsession')
            ->and($json)->not->toContain('seed-bearer-token')
            ->and($json)->not->toContain('seed-api-key')
            ->and($json)->not->toContain('seedcsrf')
            ->and($json)->not->toContain('seed-oauth-code');

        $request = json_decode($json, true);
        $masked = $masked || str_contains($json, '[masked]');

        if (is_array($request['body'] ?? null) && ($request['body']['password'] ?? null) === '[masked]') {
            $hasPasswordField = true;
        }
    }

    expect($masked)->toBeTrue()
        ->and($hasPasswordField)->toBeTrue();

    $unmaskedEmails = (new Query())->from(OccurrenceRecord::tableName())->where(['like', 'request', '@example.com'])->count();
    expect((int)$unmaskedEmails)->toBeGreaterThan(0);
});

it('applies the per error occurrence cap', function() {
    (new Seeder())->seed(80, 60, 9, $this->now);

    $cap = Hiccup::getInstance()->getSettings()->occurrencesPerError;
    $perError = (new Query())->select(['errorId', 'n' => 'COUNT(*)'])->from(OccurrenceRecord::tableName())->groupBy('errorId')->all();

    expect($perError)->not->toBeEmpty();

    foreach ($perError as $row) {
        expect((int)$row['n'])->toBeLessThanOrEqual($cap);
    }
});

it('refuses to seed or purge from code without dev mode', function() {
    Craft::$app->getConfig()->getGeneral()->devMode = false;

    expect(fn() => (new Seeder())->seed(3, 5, 1, $this->now))->toThrow(RuntimeException::class)
        ->and(fn() => (new Seeder())->purge())->toThrow(RuntimeException::class)
        ->and(seederTestErrorCount())->toBe(0);
});

it('stores no request details when the setting is off', function() {
    Hiccup::getInstance()->getSettings()->storeRequestDetails = false;

    (new Seeder())->seed(30, 20, 2, $this->now);

    expect((int)(new Query())->from(OccurrenceRecord::tableName())->where(['not', ['request' => null]])->count())->toBe(0)
        ->and((int)(new Query())->from(OccurrenceRecord::tableName())->where(['not', ['visitor' => null]])->count())->toBeGreaterThan(0);
});

it('never calls an issue tracker for the seeded issue link', function() {
    $history = new ArrayObject();
    $stack = HandlerStack::create(new MockHandler());
    $stack->push(Middleware::history($history));
    $tracker = new GitHubIssueTracker(fn() => new Client(['handler' => $stack]));
    $listener = function(RegisterIssueTrackersEvent $event) use ($tracker) {
        $event->trackers[$tracker->handle()] = $tracker;
    };
    Event::on(Issues::class, Issues::EVENT_REGISTER_ISSUE_TRACKERS, $listener);

    $settings = Hiccup::getInstance()->getSettings();
    $settings->githubEnabled = true;
    $settings->githubRepository = 'acme/site';
    $settings->githubToken = 'github_pat_seederTestSecret0123456789';

    try {
        (new Seeder())->seed(20, 20, 3, $this->now);

        $row = (new Query())->from(ErrorRecord::tableName())->where(['not', ['issueNumber' => null]])->one();
        expect($row['issueTracker'])->toBe(Seeder::ISSUE_TRACKER);

        $id = (int)$row['id'];
        Db::update(ErrorRecord::tableName(), ['issueCheckedAt' => null], ['id' => $id]);
        $issues = Hiccup::getInstance()->getIssues();

        expect($issues->refreshState($id))->toBe('open')
            ->and(fn() => $issues->reopen($id))->toThrow(IssueTrackerException::class)
            ->and($history)->toHaveCount(0);

        $after = (new Query())->from(ErrorRecord::tableName())->where(['id' => $id])->one();
        expect($after['issueState'])->toBe('open')
            ->and($after['issueCheckedAt'])->toBeNull();
    } finally {
        Event::off(Issues::class, Issues::EVENT_REGISTER_ISSUE_TRACKERS, $listener);
    }
});

it('ends a large seed with one error for each showcase state', function() {
    $result = (new Seeder())->seed(60, 30, 7, $this->now);
    $showcase = $result['showcase'];
    $inbox = Hiccup::getInstance()->getInbox();

    expect($result['errors'])->toBe(60)
        ->and(array_keys($showcase))->toBe(array_keys(Seeder::SHOWCASE))
        ->and(array_unique(array_values($showcase)))->toHaveCount(count(Seeder::SHOWCASE));

    $errors = (new Query())->from(ErrorRecord::tableName())->where(['id' => array_values($showcase)])->indexBy('id')->all();

    expect(array_keys($showcase))->not->toContain('before-upgrade');

    $context = fn(int $errorId) => Json::decode((string)(new Query())->select(['context'])->from(OccurrenceRecord::tableName())->where(['errorId' => $errorId])->scalar());

    expect($errors[$showcase['console-chain']]['source'])->toBe(Source::CONSOLE)
        ->and(Json::decode((string)$errors[$showcase['console-chain']]['lastChain']))->toHaveCount(2)
        ->and($context($showcase['console-chain'])['command']['arguments'])->toContain('--api-key=[masked]')
        ->and($errors[$showcase['queue-job']]['source'])->toBe(Source::QUEUE)
        ->and($context($showcase['queue-job'])['job']['attempt'])->toBe(3)
        ->and($errors[$showcase['cp-template']]['file'])->toBe('templates:_layouts/elementindex')
        ->and((int)$errors[$showcase['trimmed']]['count'])->toBeGreaterThan(Hiccup::getInstance()->getSettings()->occurrencesPerError)
        ->and((string)$errors[$showcase['older-than-30-days']]['firstSeen'])->toBeLessThan($this->now->subDays(30)->format('Y-m-d H:i:s'));

    $tag = fn(int $errorId, string $key) => (new Query())->select(['tagValue'])->from(ErrorTagRecord::tableName())->where(['errorId' => $errorId, 'tagKey' => $key])->column();

    expect($tag($showcase['crawler'], 'browser'))->toContain('Crawler')
        ->and($tag($showcase['tag-key'], 'tenant'))->not->toBeEmpty();

    $newestMethod = (new Query())->select(['request'])->from(OccurrenceRecord::tableName())->where(['errorId' => $showcase['curl-guard']])->orderBy(['occurredAt' => SORT_DESC, 'id' => SORT_DESC])->scalar();
    expect(Json::decode((string)$newestMethod)['method'])->toBe(';id');

    $users = $inbox->getUsers($showcase['crowd'], 100, true);
    expect(count($users))->toBeGreaterThan(20)
        ->and(array_filter($users, fn(array $user) => $user['deleted']))->toHaveCount(1)
        ->and($users[0]['deleted'])->toBeTrue();

    $hours = fn(int $errorId) => (new Query())->from(DbErrorStore::HOURS_TABLE)->where(['errorId' => $errorId]);
    $store = Hiccup::getInstance()->getRecorder()->getStore();

    expect((int)$hours($showcase['hourly-now'])->count())->toBe(41)
        ->and((int)$hours($showcase['hourly-now'])->sum('[[count]]'))->toBe(41)
        ->and((int)(new Query())->from(OccurrenceRecord::tableName())->where(['errorId' => $showcase['trimmed']])->count())->toBe($store->occurrencesPerError);
});

it('purges every crowd user, the trashed one included, and leaves lookalikes alone', function() {
    $real = new User();
    $real->username = 'crowd-real-person';
    $real->email = 'crowd-real-person@example.com';
    expect(Craft::$app->getElements()->saveElement($real))->toBeTrue();

    $lookalikes = ['hc-seed-crowd-23@example.com', 'hc-seed-crowd-0@example.com', 'hc-seed-crowd-1@other.com'];

    foreach ($lookalikes as $lookalike) {
        $other = new User();
        $other->username = $lookalike;
        $other->email = $lookalike;
        expect(Craft::$app->getElements()->saveElement($other))->toBeTrue();
    }

    $seeder = new Seeder();
    $seeder->seed(Seeder::SHOWCASE_MIN_ERRORS, 30, 4, $this->now);

    $crowd = array_map(static fn(int $i) => 'hc-seed-crowd-' . $i . '@example.com', range(1, Seeder::CROWD_USER_COUNT));

    expect(User::find()->status(null)->trashed(null)->email($crowd)->count())->toEqual(Seeder::CROWD_USER_COUNT)
        ->and(User::find()->status(null)->trashed(true)->email($crowd)->count())->toEqual(1);

    $purged = $seeder->purge();

    expect($purged['failed'])->toBe(0)
        ->and($purged['users'])->toBe(Seeder::USER_COUNT + Seeder::CROWD_USER_COUNT)
        ->and(User::find()->status(null)->trashed(null)->email($crowd)->count())->toEqual(0)
        ->and(User::find()->status(null)->email($lookalikes)->count())->toEqual(count($lookalikes))
        ->and(User::find()->status(null)->email('crowd-real-person@example.com')->count())->toEqual(1);
});
