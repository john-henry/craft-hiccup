<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

use Carbon\CarbonImmutable;
use craft\db\Query;
use craft\elements\User;
use craft\enums\CmsEdition;
use craft\helpers\App;
use craft\helpers\Db;
use craft\helpers\Json;
use craft\helpers\StringHelper;
use craft\services\UserPermissions;
use craft\web\Request;
use johnhenry\hiccup\controllers\ErrorsController;
use johnhenry\hiccup\Hiccup;
use johnhenry\hiccup\records\ErrorRecord;
use johnhenry\hiccup\records\ErrorTagRecord;
use johnhenry\hiccup\records\OccurrenceRecord;
use johnhenry\hiccupcore\Source;
use johnhenry\hiccupcore\Status;
use johnhenry\hiccupcore\UserContext;
use johnhenry\hiccupcore\Visitor;
use yii\caching\ArrayCache;

const VISITOR_TEST_CHROME = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/129.0.6668.58 Safari/537.36';

// Declared away from the tests that use it: the AI prompt quotes the code around in-app frames, and
// this file is in-app.
const VISITOR_TEST_ODD_BOT = 'Zorblatbot/9.9';

beforeEach(function() {
    $cache = Craft::$app->getCache();
    expect($cache)->toBeInstanceOf(ArrayCache::class);
    $cache->flush();

    $this->originalEdition = Craft::$app->edition;
    Craft::$app->edition = CmsEdition::Pro;

    $this->originalPermissions = Craft::$app->getUserPermissions();
    $this->grants = new ArrayObject();
    $grants = $this->grants;

    Craft::$app->set('userPermissions', new class($grants) extends UserPermissions {
        /**
         * @param ArrayObject<int, string[]> $grants Permission names by user id.
         */
        public function __construct(private ArrayObject $grants)
        {
            parent::__construct();
        }

        /**
         * @inheritdoc
         */
        public function getPermissionsByUserId(int $userId): array
        {
            return array_map('strtolower', $this->grants[$userId] ?? []);
        }

        /**
         * @inheritdoc
         */
        public function doesUserHavePermission(int $userId, string $checkPermission): bool
        {
            return in_array(strtolower($checkPermission), $this->getPermissionsByUserId($userId), true);
        }
    });
});

afterEach(function() {
    Craft::$app->set('userPermissions', $this->originalPermissions);
    Craft::$app->edition = $this->originalEdition;
});

/**
 * Saves a throwaway user who may view the inbox and returns it.
 *
 * @param string[] $extra Extra permission names.
 * @return User
 */
function visitorTestViewer(array $extra = []): User
{
    $user = new User();
    $user->username = 'visitor-' . StringHelper::randomString(10);
    $user->email = $user->username . '@example.test';
    expect(Craft::$app->getElements()->saveElement($user))->toBeTrue();
    test()->grants[$user->id] = ['accessCp', 'accessPlugin-hiccup', ErrorsController::PERMISSION_VIEW, ErrorsController::PERMISSION_VIEW_USERS, ...$extra];

    return $user;
}

/**
 * Runs a callback while the app serves a request with the given user agent and headers.
 *
 * @param string|null $userAgent The user agent, or null for none.
 * @param array<string, string> $headers The other headers.
 * @param callable $callback The callback.
 * @return mixed What the callback returned.
 */
function visitorTestDuringRequest(?string $userAgent, array $headers, callable $callback): mixed
{
    $original = Craft::$app->getRequest();

    /** @var Request $request */
    $request = Craft::createObject(App::webRequestConfig());
    $request->setHostInfo('https://site.test');

    foreach ($headers as $name => $value) {
        $request->getHeaders()->set($name, $value);
    }

    if ($userAgent !== null) {
        $request->getHeaders()->set('User-Agent', $userAgent);
    }

    Craft::$app->set('request', $request);

    try {
        return $callback();
    } finally {
        Craft::$app->set('request', $original);
    }
}

/**
 * Captures one web error during a request and returns the newest stored occurrence row.
 *
 * @param string|null $userAgent The request's user agent.
 * @param array<string, string> $headers The request's other headers.
 * @param UserContext|null $userContext The signed-in user's context.
 * @return array<string, mixed>
 */
function visitorTestCapture(?string $userAgent, array $headers = [], ?UserContext $userContext = null): array
{
    static $line = 0;
    $line++;

    $id = visitorTestDuringRequest($userAgent, $headers, fn() => Hiccup::getInstance()->getRecorder()->capture(
        new RuntimeException('Visitor test ' . $line . ' ' . StringHelper::randomString(8)),
        Source::WEB,
        'https://site.test/page',
        500,
        $userContext,
    ));
    expect($id)->toBeInt();

    $row = (new Query())->from(OccurrenceRecord::tableName())->where(['errorId' => $id])->orderBy(['id' => SORT_DESC])->one();
    expect($row)->toBeArray();

    return $row;
}

/**
 * Returns the stored `visitor` tag values of an error, with their counts.
 *
 * @param int $errorId The error id.
 * @return array<string, int>
 */
function visitorTestTagCounts(int $errorId): array
{
    $rows = (new Query())
        ->select(['tagValue', 'count'])
        ->from(ErrorTagRecord::tableName())
        ->where(['errorId' => $errorId, 'tagKey' => 'visitor'])
        ->all();

    $counts = [];

    foreach ($rows as $row) {
        $counts[(string)$row['tagValue']] = (int)$row['count'];
    }

    ksort($counts);

    return $counts;
}

/**
 * Inserts an error whose occurrences carry the given visitor verdicts.
 *
 * Each verdict is stored on its own occurrence row and counted in the `visitor` tag.
 *
 * @param array<string, int> $verdicts Occurrence counts by verdict.
 * @param array<string, mixed> $attributes Error column overrides.
 * @return int The error id.
 */
function visitorTestError(array $verdicts, array $attributes = []): int
{
    $now = CarbonImmutable::now('UTC');
    $total = array_sum($verdicts);

    Db::insert(ErrorRecord::tableName(), array_merge([
        'fingerprint' => sha1(StringHelper::randomString(20)),
        'class' => 'App\\Library\\Visitor' . StringHelper::randomString(6) . 'Exception',
        'message' => 'The visitor test failed',
        'file' => 'plugins/craft-hiccup/tests/Integration/VisitorTest.php',
        'line' => 20,
        'source' => 'web',
        'statusCode' => 500,
        'environment' => 'production',
        'status' => Status::UNRESOLVED,
        'count' => $total,
        'userCount' => 0,
        'anonymousCount' => $total,
        'firstSeen' => Db::prepareDateForDb($now->subDays(3)),
        'lastSeen' => Db::prepareDateForDb($now),
        'dateCreated' => Db::prepareDateForDb($now),
        'dateUpdated' => Db::prepareDateForDb($now),
        'uid' => StringHelper::UUID(),
    ], $attributes));
    $errorId = (int)Craft::$app->getDb()->getLastInsertID(ErrorRecord::tableName());
    $minutes = 0;

    foreach ($verdicts as $verdict => $count) {
        Db::insert(ErrorTagRecord::tableName(), ['errorId' => $errorId, 'tagKey' => 'visitor', 'tagValue' => $verdict, 'count' => $count]);

        for ($i = 0; $i < $count; $i++) {
            Db::insert(OccurrenceRecord::tableName(), [
                'errorId' => $errorId,
                'occurredAt' => Db::prepareDateForDb($now->subMinutes(++$minutes)),
                'source' => $attributes['source'] ?? 'web',
                'message' => 'The visitor test failed',
                'url' => 'https://site.test/page',
                'statusCode' => 500,
                'userId' => null,
                'frames' => '[]',
                'tags' => Json::encode(['visitor' => [$verdict]]),
                'visitor' => $verdict,
                'visitorReasons' => $verdict === Visitor::POSSIBLE_BOT ? Json::encode(['No Accept-Language header']) : null,
            ]);
        }
    }

    return $errorId;
}

/**
 * Returns the ids of the errors on an inbox page.
 *
 * @param bool $hideBots Whether bot-only errors are hidden.
 * @return int[]
 */
function visitorTestListed(bool $hideBots): array
{
    $result = Hiccup::getInstance()->getInbox()->getPage('all', '', 1, hideBots: $hideBots);

    return array_map(fn(array $error) => (int)$error['id'], $result['errors']);
}

/**
 * Returns the text of the elements matching an XPath query in an HTML page.
 *
 * @param string $html The page.
 * @param string $query The XPath query.
 * @return string[]
 */
function visitorTestXpath(string $html, string $query): array
{
    $document = new DOMDocument();
    libxml_use_internal_errors(true);
    $document->loadHTML($html);
    libxml_clear_errors();

    return array_map(
        fn(DOMNode $node) => trim(preg_replace('/\s+/', ' ', $node->textContent)),
        iterator_to_array((new DOMXPath($document))->query($query)),
    );
}

describe('Recording a visitor', function() {
    it('stores a likely-human verdict and a visitor tag for a browser', function() {
        $row = visitorTestCapture(VISITOR_TEST_CHROME, ['Accept' => 'text/html', 'Accept-Language' => 'en-IE']);

        expect($row['visitor'])->toBe(Visitor::LIKELY_HUMAN)
            ->and($row['visitorReasons'])->toBeNull()
            ->and(Json::decode($row['tags'])['visitor'])->toBe([Visitor::LIKELY_HUMAN])
            ->and(visitorTestTagCounts((int)$row['errorId']))->toBe([Visitor::LIKELY_HUMAN => 1]);
    });

    it('stores a bot verdict and its reasons for a crawler', function() {
        $row = visitorTestCapture('Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)');

        expect($row['visitor'])->toBe(Visitor::BOT)
            ->and(Json::decode($row['visitorReasons']))->toBe(['User agent names a crawler: Googlebot'])
            ->and(visitorTestTagCounts((int)$row['errorId']))->toBe([Visitor::BOT => 1]);
    });

    it('stores a possible-bot verdict for a browser user agent with no Accept-Language header', function() {
        $row = visitorTestCapture(VISITOR_TEST_CHROME, ['Accept' => 'text/html']);

        expect($row['visitor'])->toBe(Visitor::POSSIBLE_BOT)
            ->and(Json::decode($row['visitorReasons']))->toBe(['No Accept-Language header']);
    });

    it('skips the header rules when request details are not stored', function() {
        Hiccup::getInstance()->getSettings()->storeRequestDetails = false;

        $row = visitorTestCapture(VISITOR_TEST_CHROME, ['Accept' => 'text/html']);

        expect($row['visitor'])->toBe(Visitor::LIKELY_HUMAN)
            ->and($row['request'])->toBeNull();
    });

    it('still classifies a crawler from the user agent when request details are not stored', function() {
        Hiccup::getInstance()->getSettings()->storeRequestDetails = false;

        expect(visitorTestCapture('curl/8.5.0')['visitor'])->toBe(Visitor::POSSIBLE_BOT);
    });

    it('never calls a signed-in user a bot', function() {
        $user = visitorTestViewer();
        $row = visitorTestCapture('Mozilla/5.0 (compatible; Googlebot/2.1)', [], new UserContext((int)$user->id));

        expect($row['visitor'])->toBe(Visitor::USER)
            ->and(visitorTestTagCounts((int)$row['errorId']))->toBe([Visitor::USER => 1]);
    });

    it('marks console, queue and log occurrences as system', function() {
        $recorder = Hiccup::getInstance()->getRecorder();
        $ids = [
            $recorder->capture(new RuntimeException('Visitor console'), Source::CONSOLE),
            $recorder->capture(new RuntimeException('Visitor queue'), Source::QUEUE),
            $recorder->captureLog('visitor-test', 'Visitor log'),
        ];

        foreach ($ids as $id) {
            $row = (new Query())->from(OccurrenceRecord::tableName())->where(['errorId' => $id])->one();

            expect($row['visitor'])->toBe(Visitor::SYSTEM)
                ->and(visitorTestTagCounts($id))->toBe([Visitor::SYSTEM => 1]);
        }
    });

    it('counts each occurrence under its own verdict', function() {
        $recorder = Hiccup::getInstance()->getRecorder();
        $id = null;

        foreach ([VISITOR_TEST_CHROME => ['Accept' => '*/*', 'Accept-Language' => 'en'], 'curl/8.5.0' => [], 'Googlebot/2.1' => []] as $ua => $headers) {
            $id = visitorTestDuringRequest((string)$ua, $headers, fn() => $recorder->capture(
                new RuntimeException('Visitor same error'),
                Source::WEB,
                'https://site.test/same',
                500,
            ));
        }

        expect(visitorTestTagCounts($id))->toBe([Visitor::BOT => 1, Visitor::LIKELY_HUMAN => 1, Visitor::POSSIBLE_BOT => 1]);
    });

    it('replaces a visitor tag added by a before-record listener', function() {
        $recorder = Hiccup::getInstance()->getRecorder();
        $recorder->on($recorder::EVENT_BEFORE_RECORD, function($event) {
            $event->tags['Visitor'] = ['spoofed'];
        });

        $row = visitorTestCapture('Mozilla/5.0 (compatible; Googlebot/2.1)');

        expect(Json::decode($row['tags'])['visitor'])->toBe([Visitor::BOT]);
    });

    it('adds nothing about visitors to the AI prompt', function() {
        $row = visitorTestCapture(VISITOR_TEST_ODD_BOT);
        $text = Hiccup::getInstance()->getAiPrompt()->forError((int)$row['errorId']);

        expect($text)->not->toContain(VISITOR_TEST_ODD_BOT)
            ->and($text)->not->toContain('looks like a ' . 'crawler');
    });
});
describe('Hiding bot-only errors', function() {
    it('hides an error whose every occurrence was a bot', function() {
        $botOnly = visitorTestError([Visitor::BOT => 3, Visitor::POSSIBLE_BOT => 2]);

        expect(visitorTestListed(true))->not->toContain($botOnly)
            ->and(visitorTestListed(false))->toContain($botOnly);
    });

    it('keeps an error with one human occurrence', function() {
        $mixed = visitorTestError([Visitor::BOT => 30, Visitor::LIKELY_HUMAN => 1]);

        expect(visitorTestListed(true))->toContain($mixed);
    });

    it('keeps an error with a signed-in user among bots', function() {
        $withUser = visitorTestError([Visitor::BOT => 4, Visitor::USER => 1]);

        expect(visitorTestListed(true))->toContain($withUser);
    });

    it('keeps console errors and errors recorded before visitors were classified', function() {
        $system = visitorTestError([Visitor::SYSTEM => 2], ['source' => 'console']);
        $legacy = visitorTestError([]);

        expect(visitorTestListed(true))->toContain($system)->and(visitorTestListed(true))->toContain($legacy);
    });

    it('leaves the tab counts and the nav badge unfiltered', function() {
        visitorTestError([Visitor::BOT => 3]);
        visitorTestError([Visitor::LIKELY_HUMAN => 1]);
        $inbox = Hiccup::getInstance()->getInbox();

        expect($inbox->getTabCounts()['unresolved'])->toBe(2)
            ->and($inbox->getUnresolvedCount())->toBe(2)
            ->and($inbox->getPage('unresolved', '', 1, hideBots: true)['total'])->toBe(1);
    });

    it('applies the hideBots query parameter to the list and keeps the toggle', function() {
        $this->actingAs(visitorTestViewer());
        $bot = visitorTestError([Visitor::BOT => 3], ['class' => 'App\\BotOnlyException']);
        $person = visitorTestError([Visitor::LIKELY_HUMAN => 1], ['class' => 'App\\PersonException']);

        $all = $this->get('admin/hiccup/all')->assertOk()->content;
        $hidden = $this->get('admin/hiccup/all?hideBots=1')->assertOk()->content;

        expect($all)->toContain('BotOnlyException')->and($all)->toContain('PersonException')
            ->and($all)->toContain('Hide bot-only errors')
            ->and($hidden)->not->toContain('BotOnlyException')
            ->and($hidden)->toContain('PersonException')
            ->and(visitorTestXpath($hidden, '//input[@name="hideBots"][@checked]'))->toHaveCount(1)
            ->and($hidden)->toContain('hiccup/errors/' . $person)
            ->and($hidden)->not->toContain('hiccup/errors/' . $bot);
    });
});

describe('Bulk actions on the filtered list', function() {
    it('changes only the errors the filtered list shows', function() {
        $bot = visitorTestError([Visitor::BOT => 3]);
        $person = visitorTestError([Visitor::LIKELY_HUMAN => 1]);
        $inbox = Hiccup::getInstance()->getInbox();

        expect($inbox->bulkMatching('resolve', 'all', '', null, null, true))->toBe(1)
            ->and($inbox->getError($person)['status'])->toBe(Status::RESOLVED)
            ->and($inbox->getError($bot)['status'])->toBe(Status::UNRESOLVED);
    });

    it('changes every matching error when the filter is off', function() {
        $bot = visitorTestError([Visitor::BOT => 3]);
        $person = visitorTestError([Visitor::LIKELY_HUMAN => 1]);
        $inbox = Hiccup::getInstance()->getInbox();

        expect($inbox->bulkMatching('resolve', 'all', '', null))->toBe(2)
            ->and($inbox->getError($bot)['status'])->toBe(Status::RESOLVED);
    });

    it('applies the posted hideBots value to select-all through the controller', function() {
        $this->actingAs(visitorTestViewer([ErrorsController::PERMISSION_MANAGE]));
        $bot = visitorTestError([Visitor::BOT => 3]);
        $person = visitorTestError([Visitor::LIKELY_HUMAN => 1]);
        $inbox = Hiccup::getInstance()->getInbox();

        $this->postJson('actions/hiccup/errors/bulk', ['bulkAction' => 'resolve', 'all' => 1, 'tab' => 'all', 'hideBots' => 1])
            ->assertOk()
            ->assertJson(['success' => true, 'changed' => 1]);

        expect($inbox->getError($person)['status'])->toBe(Status::RESOLVED)
            ->and($inbox->getError($bot)['status'])->toBe(Status::UNRESOLVED);
    });

    it('changes the bot-only error too when hideBots is not posted', function() {
        $this->actingAs(visitorTestViewer([ErrorsController::PERMISSION_MANAGE]));
        $bot = visitorTestError([Visitor::BOT => 3]);

        $this->postJson('actions/hiccup/errors/bulk', ['bulkAction' => 'resolve', 'all' => 1, 'tab' => 'all'])
            ->assertOk()
            ->assertJson(['success' => true]);

        expect(Hiccup::getInstance()->getInbox()->getError($bot)['status'])->toBe(Status::RESOLVED);
    });
});

describe('Recording through the store directly', function() {
    it('drops a visitor tag when no verdict is given', function() {
        $row = visitorTestCapture(VISITOR_TEST_CHROME);
        $errorId = (int)$row['errorId'];
        $occurrence = (new johnhenry\hiccupcore\Occurrence(
            fingerprint: (string)(new Query())->select('fingerprint')->from(ErrorRecord::tableName())->where(['id' => $errorId])->scalar(),
            class: 'RuntimeException',
            message: 'Store direct',
            file: 'x.php',
            line: 1,
            source: Source::WEB,
            url: null,
            statusCode: null,
            frames: [],
            environment: 'production',
            occurredAt: new DateTimeImmutable('now', new DateTimeZone('UTC')),
            userContext: null,
            tags: ['visitor' => ['spoofed']],
        ));

        Hiccup::getInstance()->getRecorder()->getStore()->record($occurrence);

        expect(array_keys(visitorTestTagCounts($errorId)))->not->toContain('spoofed');
    });
});

describe('Console, queue and log errors', function() {
    it('offer no People or Bots filter, chip or visitor breakdown', function() {
        $this->actingAs(visitorTestViewer());
        $id = visitorTestError([Visitor::SYSTEM => 2], ['source' => 'console']);

        $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;
        $options = visitorTestXpath($html, '//select[@id="hc-occurrence-filter"]/option');

        expect($options)->toBe(['All visitors', 'Signed in', 'Anonymous'])
            ->and(visitorTestXpath($html, '//a[@data-hc-occurrence-show="people" or @data-hc-occurrence-show="bots"]'))->toBe([])
            ->and(visitorTestXpath($html, '//*[@data-hc-visitor-verdict]'))->toBe([])
            ->and(visitorTestXpath($html, '//div[@class="hc-breakdown"]//h3'))->not->toContain('Visitors');
    });
});

describe('The visitor mix', function() {
    it('says how many of an error\'s occurrences came from people and from bots', function() {
        $this->actingAs(visitorTestViewer());
        $id = visitorTestError([Visitor::LIKELY_HUMAN => 8, Visitor::USER => 4, Visitor::BOT => 30, Visitor::POSSIBLE_BOT => 10]);

        $html = $this->get('admin/hiccup/all')->assertOk()->content;

        expect(visitorTestXpath($html, '//*[@data-hc-visitor-mix="' . $id . '"]'))->toBe(['12 human occurrences, signed in or likely human, 40 bot occurrences, 10 of them from possible bots']);
    });

    it('counts one occurrence from each side the same way', function() {
        $this->actingAs(visitorTestViewer());
        $one = visitorTestError([Visitor::LIKELY_HUMAN => 1, Visitor::BOT => 1]);

        $html = $this->get('admin/hiccup/all')->assertOk()->content;

        expect(visitorTestXpath($html, '//*[@data-hc-visitor-mix="' . $one . '"]'))->toBe(['1 human occurrence, signed in or likely human, 1 bot occurrence']);
    });

    it('says people alone, or bots alone, when only one side has occurrences', function() {
        $this->actingAs(visitorTestViewer());
        $people = visitorTestError([Visitor::LIKELY_HUMAN => 3]);
        $bots = visitorTestError([Visitor::BOT => 2]);

        $html = $this->get('admin/hiccup/all')->assertOk()->content;

        expect(visitorTestXpath($html, '//*[@data-hc-visitor-mix="' . $people . '"]'))->toBe(['3 human occurrences, signed in or likely human'])
            ->and(visitorTestXpath($html, '//*[@data-hc-visitor-mix="' . $bots . '"]'))->toBe(['2 bot occurrences']);
    });

    it('adds the web occurrences recorded with no visitor type, so the mix adds up to the count', function() {
        $this->actingAs(visitorTestViewer());
        $id = visitorTestError([Visitor::LIKELY_HUMAN => 3, Visitor::BOT => 2], ['count' => 9]);

        $html = $this->get('admin/hiccup/all')->assertOk()->content;

        expect(visitorTestXpath($html, '//*[@data-hc-visitor-mix="' . $id . '"]'))->toBe(['3 human occurrences, signed in or likely human, 2 bot occurrences, 4 not classified occurrences, no visitor type recorded'])
            ->and(visitorTestXpath($html, '//*[@data-hc-visitor-mix="' . $id . '"]/span[@data-hc-visitor-part="people"]/@title'))->toBe(['Signed in or likely human']);
    });

    it('shows nothing extra for system errors, and only the part not classified for web errors with no classified visitors', function() {
        $this->actingAs(visitorTestViewer());
        $system = visitorTestError([Visitor::SYSTEM => 2], ['source' => 'console']);
        $legacy = visitorTestError([], ['count' => 4]);

        $html = $this->get('admin/hiccup/all')->assertOk()->content;

        expect(visitorTestXpath($html, '//*[@data-hc-visitor-mix="' . $system . '"]'))->toBe([])
            ->and(visitorTestXpath($html, '//*[@data-hc-visitor-mix="' . $legacy . '"]'))->toBe(['4 not classified occurrences, no visitor type recorded'])
            ->and(visitorTestXpath($html, '//*[@data-hc-visitor-mix="' . $legacy . '"]/span[@data-hc-visitor-part]/@data-hc-visitor-part'))->toBe(['unclassified']);
    });

    it('shows the mix under Occurrence breakdown on the error page', function() {
        $this->actingAs(visitorTestViewer());
        $id = visitorTestError([Visitor::LIKELY_HUMAN => 2, Visitor::BOT => 5]);

        $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;

        expect(visitorTestXpath($html, '//*[@data-hc-who]//li'))->toBe(['Likely human 2 occurrences, 29%', 'Known bot 5 occurrences, 71%'])
            ->and(visitorTestXpath($html, '//*[@data-hc-impact="bots"]'))->toBe([]);
    });

    it('keeps the visitor mix in the breakdown, and leaves it out of Impact breakdown, where Occurrence breakdown already shows it', function() {
        $this->actingAs(visitorTestViewer());
        $id = visitorTestError([Visitor::LIKELY_HUMAN => 2, Visitor::BOT => 5]);

        expect(Hiccup::getInstance()->getInbox()->getBreakdown($id)['visitor'])->toBe([Visitor::BOT => 5, Visitor::LIKELY_HUMAN => 2]);

        $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;

        expect(visitorTestXpath($html, '//section[@id="hc-where-who"]//h3'))->not->toContain('Visitors')
            ->and(visitorTestXpath($html, '//section[@id="hc-where-who"]//*[@data-hc-breakdown="visitor"]'))->toBe([])
            ->and(visitorTestXpath($html, '//*[@data-hc-who-segment]'))->not->toBe([]);
    });
});

describe('Filtering occurrences by visitor', function() {
    it('selects people or bots', function() {
        $id = visitorTestError([Visitor::LIKELY_HUMAN => 2, Visitor::USER => 1, Visitor::BOT => 3, Visitor::POSSIBLE_BOT => 1, Visitor::SYSTEM => 1]);
        $inbox = Hiccup::getInstance()->getInbox();

        expect($inbox->getOccurrences($id, ['who' => 'people']))->toHaveCount(3)
            ->and($inbox->getOccurrences($id, ['who' => 'bots']))->toHaveCount(4)
            ->and($inbox->getOccurrences($id, []))->toHaveCount(8);
    });

    it('offers People and Bots in the filter and steps through the filtered list', function() {
        $this->actingAs(visitorTestViewer());
        $id = visitorTestError([Visitor::LIKELY_HUMAN => 2, Visitor::BOT => 3]);

        $html = $this->get('admin/hiccup/errors/' . $id . '?occurrences=bots')->assertOk()->content;

        expect(visitorTestXpath($html, '//select[@id="hc-occurrence-filter"]/option'))->toContain('People')->and(visitorTestXpath($html, '//select[@id="hc-occurrence-filter"]/option'))->toContain('Bots')
            ->and(visitorTestXpath($html, '//*[@data-hc-occurrence-count]'))->toBe(['Occurrence 1 of 3'])
            ->and(visitorTestXpath($html, '//*[@data-hc-occurrence-chip]'))->toBe(['Bots'])
            ->and(visitorTestXpath($html, '//select[@id="hc-occurrence-filter"]/option[@selected]'))->toBe(['Bots']);
    });
});

describe('Showing the verdict on an occurrence', function() {
    it('shows the chip and the reasons', function() {
        $this->actingAs(visitorTestViewer());
        $id = visitorTestError([Visitor::POSSIBLE_BOT => 1]);

        $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;

        expect(visitorTestXpath($html, '//*[@data-hc-visitor-verdict]'))->toBe(['Possible bot'])
            ->and(visitorTestXpath($html, '//*[@data-hc-visitor-reasons]//li'))->toBe(['No Accept-Language header']);
    });

    it('shows a chip with no reasons for a likely human', function() {
        $this->actingAs(visitorTestViewer());
        $id = visitorTestError([Visitor::LIKELY_HUMAN => 1]);

        $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;

        expect(visitorTestXpath($html, '//*[@data-hc-visitor-verdict]'))->toBe(['Likely human'])
            ->and(visitorTestXpath($html, '//*[@data-hc-visitor-reasons]'))->toBe([]);
    });

    it('leaves out the verdict for an occurrence recorded before classification', function() {
        $this->actingAs(visitorTestViewer());
        $id = visitorTestError([]);
        Db::insert(OccurrenceRecord::tableName(), [
            'errorId' => $id,
            'occurredAt' => Db::prepareDateForDb(CarbonImmutable::now('UTC')),
            'source' => 'web',
            'message' => 'Old one',
            'frames' => '[]',
        ]);

        $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;

        expect(visitorTestXpath($html, '//*[@data-hc-visitor-verdict]'))->toBe([]);
    });
});
