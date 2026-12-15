<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

use Carbon\CarbonImmutable;
use craft\db\Query;
use craft\db\Table;
use craft\elements\User;
use craft\enums\CmsEdition;
use craft\helpers\Db;
use craft\helpers\Json;
use craft\helpers\StringHelper;
use craft\services\UserPermissions;
use craft\web\View;
use johnhenry\hiccup\assets\HiccupAsset;
use johnhenry\hiccup\controllers\ErrorsController;
use johnhenry\hiccup\Hiccup;
use johnhenry\hiccup\helpers\TagKeys;
use johnhenry\hiccup\helpers\TimeLabel;
use johnhenry\hiccup\records\ActivityRecord;
use johnhenry\hiccup\records\ErrorDayRecord;
use johnhenry\hiccup\records\ErrorRecord;
use johnhenry\hiccup\records\ErrorTagRecord;
use johnhenry\hiccup\records\ErrorUserRecord;
use johnhenry\hiccup\records\OccurrenceRecord;
use johnhenry\hiccup\services\Inbox;
use johnhenry\hiccup\storage\DbErrorStore;
use johnhenry\hiccupcore\Status;

beforeEach(function() {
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

    $viewer = new User();
    $viewer->username = 'error-page-' . StringHelper::randomString(10);
    $viewer->email = $viewer->username . '@example.test';
    expect(Craft::$app->getElements()->saveElement($viewer))->toBeTrue();
    $this->grants[$viewer->id] = [
        'accessCp',
        'accessPlugin-hiccup',
        ErrorsController::PERMISSION_VIEW,
        ErrorsController::PERMISSION_VIEW_USERS,
    ];
    $this->viewer = $viewer;
});

afterEach(function() {
    Craft::$app->set('userPermissions', $this->originalPermissions);
    Craft::$app->edition = $this->originalEdition;
    Hiccup::getInstance()->set('inbox', new Inbox());
});

/**
 * Inserts an error whose trace runs in-app, then through two vendor frames, then in-app again.
 *
 * @param array<string, mixed> $attributes Column overrides.
 * @return int The new error id.
 */
function errorPageTestError(array $attributes = []): int
{
    $now = CarbonImmutable::now('UTC');
    $self = 'plugins/craft-hiccup/tests/Integration/ErrorPageTest.php';

    Db::insert(ErrorRecord::tableName(), array_merge([
        'fingerprint' => sha1(StringHelper::randomString(20)),
        'class' => 'App\\Library\\ShelfException',
        'message' => 'The shelf <collapsed>',
        'file' => $self,
        'line' => 20,
        'source' => 'web',
        'statusCode' => 500,
        'environment' => 'production',
        'status' => Status::UNRESOLVED,
        'count' => 120,
        'userCount' => 0,
        'anonymousCount' => 7,
        'plugin' => 'module:library',
        'firstSeen' => Db::prepareDateForDb($now->subDays(40)),
        'lastSeen' => Db::prepareDateForDb($now),
        'lastFrames' => Json::encode([
            ['file' => $self, 'line' => 30, 'class' => 'App\\Shelf', 'function' => 'collapse'],
            ['file' => 'vendor/craftcms/cms/src/Craft.php', 'line' => 36, 'class' => 'Craft', 'function' => 'boot'],
            ['file' => 'vendor/yiisoft/yii2/base/Application.php', 'line' => 50, 'class' => 'yii\\base\\Application', 'function' => 'run'],
            ['file' => $self, 'line' => 60, 'class' => null, 'function' => 'errorPageTestError'],
        ]),
        'dateCreated' => Db::prepareDateForDb($now),
        'dateUpdated' => Db::prepareDateForDb($now),
        'uid' => StringHelper::UUID(),
    ], $attributes));

    $id = (int)Craft::$app->getDb()->getLastInsertID(ErrorRecord::tableName());

    // The store splits only web occurrences into people and bots; the rest count as neither.
    $people = ($attributes['source'] ?? 'web') === 'web' ? 4 : 0;
    Db::insert(ErrorDayRecord::tableName(), ['errorId' => $id, 'day' => $now->format('Y-m-d'), 'count' => 4, 'people' => $people, 'bots' => 0]);

    foreach ([['/library', 9], ['/library/reports', 3], ['/shop', 1]] as [$path, $count]) {
        Db::insert(ErrorTagRecord::tableName(), ['errorId' => $id, 'tagKey' => 'path', 'tagValue' => $path, 'count' => $count]);
    }

    return $id;
}

/**
 * Returns a recorded environment, with overrides.
 *
 * @param array<string, mixed> $overrides Keys to replace.
 * @return string JSON.
 */
function errorPageTestContext(array $overrides = []): string
{
    return Json::encode(array_merge([
        'craftVersion' => '5.6.7',
        'craftEdition' => 'Team',
        'phpVersion' => '8.3.9',
        'requestType' => 'site',
        'isLivePreview' => false,
        'plugins' => ['seomatic' => '5.1.2', 'blitz' => '5.9.0'],
        'browser' => 'Firefox 140',
        'os' => 'macOS',
    ], $overrides));
}

it('renders the impact pane, the chart and the sidebar facts in place of the window boxes', function() {
    $id = errorPageTestError(['lastContext' => errorPageTestContext()]);
    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;

    expect($html)->toContain('class="pane hc-impact"')
        ->and(errorPageTestXpath($html, '//div[@data-hc-chart][contains(concat(" ", @class, " "), " hc-chart ")]'))->toHaveCount(1)
        ->and(errorPageTestXpath($html, '//*[@data-hc-breakdown="path"]//li[1]//*[contains(@class, "hc-rank-label")]'))->toBe(['/library'])
        ->and(errorPageTestXpath($html, '//*[@data-hc-impact="where"]//*[contains(@class, "hc-impact-value")]'))->toBe(['3 pages, go to Impact breakdown'])
        ->and(errorPageTestXpath($html, '//*[@data-hc-impact="users"]//*[contains(@class, "hc-impact-sub")]'))->toBe(['plus 7 anonymous web occurrences'])
        ->and(errorPageTestXpath($html, '//*[@data-hc-fact="blamed"]'))->toBe(['Module: library'])
        ->and($html)->toContain('First seen')
        ->and($html)->toContain('The shelf &lt;collapsed&gt;')
        ->and($html)->not->toContain('hc-windows')
        ->and($html)->not->toContain('Last 7 days');
});

it('names the top page and its share under Where whatever the share, drops it for a single page, and puts the plus before the noun on a capped count', function() {
    $low = errorPageTestError();
    $high = errorPageTestError(['count' => 12]);
    $capped = errorPageTestError();
    $single = errorPageTestError();
    Db::delete(ErrorTagRecord::tableName(), ['errorId' => $single, 'tagKey' => 'path', 'tagValue' => ['/library/reports', '/shop']]);
    $this->actingAs($this->viewer);
    Hiccup::getInstance()->set('inbox', new class() extends Inbox {
        /**
         * @inheritdoc
         */
        public function getSummary(int $id): array
        {
            $summary = parent::getSummary($id);
            $summary['urls']['count'] = 50;
            $summary['urls']['capped'] = true;

            return $summary;
        }
    });
    $cappedHtml = $this->get('admin/hiccup/errors/' . $capped)->assertOk()->content;
    Hiccup::getInstance()->set('inbox', new Inbox());
    $sub ='//*[@data-hc-impact="where"]//*[@data-hc-impact-top-page]';

    $singleHtml = $this->get('admin/hiccup/errors/' . $single)->assertOk()->content;

    expect(errorPageTestXpath($this->get('admin/hiccup/errors/' . $low)->assertOk()->content, $sub))->toBe(['Top page /library, 8%'])
        ->and(errorPageTestXpath($this->get('admin/hiccup/errors/' . $high)->assertOk()->content, $sub))->toBe(['Top page /library, 75%'])
        ->and(errorPageTestXpath($singleHtml, '//*[@data-hc-impact="where"]//*[contains(@class, "hc-impact-value")]'))->toBe(['1 page, go to Impact breakdown'])
        ->and(errorPageTestXpath($singleHtml, $sub))->toBe([])
        ->and(errorPageTestXpath($cappedHtml, '//*[@data-hc-impact="where"]//*[contains(@class, "hc-impact-value")]'))->toBe(['50+ pages, go to Impact breakdown']);
});

it('wraps the Impact sublines without leaving one word alone on the last line', function() {
    $css = (string)file_get_contents(dirname(__DIR__, 2) . '/src/assets/dist/css/cp.css');

    expect($css)->toMatch('/\.hc-impact-sub \{[^}]*text-wrap: pretty;/');
});

it('gives the form tags readable headings in Impact breakdown, leaves the seeder marker out and keeps a site tag named seed', function() {
    $id = errorPageTestError();

    foreach ([['action', 'contact-form/send'], ['form-page', '/contact'], [TagKeys::SEED, '1'], ['seed', 'sourdough']] as [$key, $value]) {
        Db::insert(ErrorTagRecord::tableName(), ['errorId' => $id, 'tagKey' => $key, 'tagValue' => $value, 'count' => 2]);
    }

    $this->actingAs($this->viewer);

    $headings = errorPageTestXpath($this->get('admin/hiccup/errors/' . $id)->assertOk()->content, '//section[@aria-labelledby="hc-where-who-heading"]//div[contains(@class, "hc-breakdown-group")]/div[@class="hc-breakdown-head"]/h3');

    expect($headings)->toBe(['Pages', 'Form actions', 'Form pages', 'seed']);
});

it('uses the plain summary as the heading and keeps the original message on the page', function() {
    $message = 'SQLSTATE[HY000]: General error: 2006 MySQL server has gone away';
    $id = errorPageTestError(['class' => 'yii\\db\\Exception', 'message' => $message]);
    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;

    expect(errorPageTestXpath($html, '//h1[@id="page-heading"]'))->toBe(['MySQL server has gone away'])
        ->and(errorPageTestXpath($html, '//*[@data-hc-exception-condition]'))->toBe(['General error'])
        ->and(errorPageTestXpath($html, '//*[@data-hc-exception-fact="class"]/dd'))->toBe(['yii\\db\\Exception'])
        ->and(errorPageTestXpath($html, '//*[@data-hc-exception-codes]/li'))->toBe(['SQLSTATE HY000', 'Error 2006'])
        ->and(errorPageTestXpath($html, '//*[@data-hc-exception-original]/pre'))->toBe([$message])
        ->and(errorPageTestXpath($html, '//*[@data-hc-exception-original]/@open'))->toBe([])
        ->and(errorPageTestXpath($html, '//*[@data-hc-exception-location]//a[@href="#hc-trace-heading"]/code'))->toBe(['plugins/craft-hiccup/tests/Integration/ErrorPageTest.php:20'])
        ->and(errorPageTestXpath($html, '//*[@data-hc-exception-sql]'))->toBe([]);
});

it('lays out a database error with its SQL statement, the column the database named and a Copy SQL button', function() {
    $sql = "INSERT INTO `widgets` (`userId`, `type`, `sortOrder`) VALUES (1, '<b>x</b>', -10)";
    $message = "SQLSTATE[22003]: Numeric value out of range: 1264 Out of range value for column 'sortOrder' at row 1\nThe SQL being executed was: " . $sql;
    $id = errorPageTestError(['class' => 'yii\\db\\Exception', 'message' => $message, 'lastContext' => errorPageTestContext(['dbDriver' => 'MySQL'])]);
    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;
    $code = '//*[@data-hc-exception-sql-code]';

    expect(errorPageTestXpath($html, '//section[@id="hc-exception"]/h2[contains(@class, "visually-hidden")]'))->toBe(['Exception details'])
        ->and(errorPageTestAttr($html, '//section[@id="hc-exception"]', 'data-hc-exception'))->toBe(['database'])
        ->and(errorPageTestXpath($html, '//*[@data-hc-exception-fact="class"]/dd'))->toBe(['yii\\db\\Exception'])
        ->and(errorPageTestXpath($html, '//*[@data-hc-exception-codes]/li'))->toBe(['SQLSTATE 22003', 'MySQL error 1264'])
        ->and(errorPageTestXpath($html, '//*[@data-hc-exception-lead]'))->toBe([])
        ->and(errorPageTestXpath($html, '//*[@data-hc-exception-statement]'))->toBe(['INSERT into widgets'])
        ->and(errorPageTestXpath($html, '//*[@data-hc-exception-clue]'))->toBe([])
        ->and(errorPageTestAttr($html, '//*[@data-hc-copy-sql]', 'data-hc-copy-text'))->toBe([$sql])
        ->and(errorPageTestAttr($html, '//*[@data-hc-copy-sql]', 'hidden'))->toBe([''])
        ->and(errorPageTestXpath($html, $code . '//mark[@class="hc-sql-mark"]'))->toBe(['`sortOrder`'])
        ->and(errorPageTestXpath($html, $code . '//b'))->toBe([])
        ->and(preg_replace('/\s+/', ' ', errorPageTestXpath($html, $code)[0] ?? ''))->toBe($sql)
        ->and(errorPageTestXpath($html, '//*[@data-hc-exception-mark-note]'))->toBe(['Highlighted: column sortOrder, because the database’s message names it. It’s a clue, not a confirmed cause.'])
        ->and(errorPageTestAttr($html, '//*[@data-hc-exception-sql]//button[@data-hc-clamp-toggle]', 'aria-controls'))->toBe(['hc-exception-sql'])
        ->and(errorPageTestXpath($html, '//*[@data-hc-exception-original]/pre'))->toBe([preg_replace('/\s+/', ' ', $message)])
        ->and(errorPageTestXpath($html, '//*[@data-hc-exception-truncated]'))->toBe([]);
});

it('heads a log error with its category when the message adds nothing', function() {
    $id = errorPageTestError(['class' => 'log:payments', 'message' => 'log:payments', 'source' => 'log', 'statusCode' => null]);
    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;

    expect(errorPageTestXpath($html, '//h1[@id="page-heading"]'))->toBe(['Logged error: payments'])
        ->and(errorPageTestXpath($html, '//*[@data-hc-exception-codes]/li'))->toBe(['Log category payments'])
        ->and(errorPageTestAttr($html, '//section[@id="hc-exception"]', 'data-hc-exception'))->toBe(['compact'])
        ->and(errorPageTestXpath($html, '//*[@data-hc-source]'))->toBe(['Log message'])
        ->and(errorPageTestXpath($html, '//*[@data-hc-exception-message]'))->toBe([]);
});

it('shows a recorded message with its credentials masked in the heading and the page title', function() {
    $message = 'Callback https://shop.test/cb?code=4/0AY0e-g7&state=ok&api_key=sk_live_9 failed';
    $id = Hiccup::getInstance()->getRecorder()->capture(new RuntimeException($message . "\nAuthorization: Bearer abcdef123456"), 'web');
    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;
    $masked = 'Callback https://shop.test/cb?code=[masked]&state=[masked]&api_key=[masked] failed';

    // The trace quotes this test file's source, which holds the raw message, so only the message's own places are read.
    expect(errorPageTestXpath($html, '//h1[@id="page-heading"]'))->toBe([$masked])
        ->and(errorPageTestXpath($html, '//title')[0] ?? '')->toStartWith($masked)
        ->and(errorPageTestXpath($html, '//*[@data-hc-exception-lead]'))->toBe([])
        ->and(errorPageTestXpath($html, '//*[@data-hc-exception-tail]'))->toBe(['Authorization: Bearer [masked]'])
        ->and((string)(new Query())->select(['message'])->from(ErrorRecord::tableName())->where(['id' => $id])->scalar())->toBe($masked . "\nAuthorization: Bearer [masked]");
});

it('heads a recorded anonymous class by its parent and shows the class without the path PHP adds', function() {
    $e = new class('') extends RuntimeException {
    };
    $id = Hiccup::getInstance()->getRecorder()->capture($e, 'web');
    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;

    expect(get_class($e))->toContain("\0")
        ->and(errorPageTestXpath($html, '//h1[@id="page-heading"]'))->toBe(['Runtime exception (anonymous class)'])
        ->and(errorPageTestXpath($html, '//*[@data-hc-exception-fact="class"]/dd'))->toBe(['RuntimeException@anonymous'])
        ->and($html)->not->toContain("\0");
});

it('shows a stored anonymous class name from before capture cut it, without the NUL byte or the path', function() {
    $id = errorPageTestError(['class' => "RuntimeException@anonymous\0/var/www/modules/Thing.php:12\$0", 'message' => '']);
    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;

    expect(errorPageTestXpath($html, '//h1[@id="page-heading"]'))->toBe(['Runtime exception (anonymous class)'])
        ->and(errorPageTestXpath($html, '//*[@data-hc-exception-fact="class"]/dd'))->toBe(['RuntimeException@anonymous'])
        ->and(errorPageTestXpath($html, '//*[@data-hc-exception-location]//a/code'))->toBe(['plugins/craft-hiccup/tests/Integration/ErrorPageTest.php:20'])
        ->and($html)->not->toContain('modules/Thing.php');
});

it('puts the status pill, the New or Reopened tag, the source and the last seen time in the header meta row', function() {
    $now = CarbonImmutable::now('UTC');
    $id = errorPageTestError(['firstSeen' => Db::prepareDateForDb($now->subHours(2))]);
    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;
    $meta = '//*[@id="header"]//*[@data-hc-header-meta]';

    expect(errorPageTestXpath($html, $meta . '/@data-hc-status'))->toBe(['new'])
        ->and(errorPageTestXpath($html, $meta . '/span[contains(@class, "status-label")]'))->toBe(['Unresolved'])
        ->and(errorPageTestXpath($html, $meta . '/span[contains(@class, "status-label")]/@class'))->toBe(['status-label red'])
        ->and(errorPageTestXpath($html, $meta . '/*[@data-hc-state-tag]'))->toBe(['New'])
        ->and(errorPageTestXpath($html, $meta . '/*[@data-hc-source]'))->toBe(['Web request, status 500'])
        ->and(errorPageTestVisible($html, $meta . '/*[@data-hc-last-seen]')[0] ?? '')->toMatch('/^Last seen \S/')
        ->and(errorPageTestXpath($html, $meta . '/*[@data-hc-last-seen]/time/@datetime'))->toHaveCount(1)
        ->and(errorPageTestXpath($html, $meta . '/*[@data-hc-last-seen]/time/span[@class="visually-hidden"]')[0] ?? '')->toMatch('/^\(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}, /')
        ->and(errorPageTestXpath($html, '//*[@id="header"]//*[@data-hc-exception-facts]'))->toBe([])
        ->and(errorPageTestXpath($html, '//section[@id="hc-exception"]//*[@data-hc-exception-fact="class"]/dd'))->toBe(['App\\Library\\ShelfException'])
        ->and(errorPageTestXpath($html, '//*[contains(@class, "hc-status-pane")]'))->toBe([])
        ->and(errorPageTestXpath($html, '//*[@data-hc-story]'))->toBe([]);
});

it('drops the New tag from an error first seen today once it has been resolved and unresolved', function() {
    $now = CarbonImmutable::now('UTC');
    $id = errorPageTestError(['firstSeen' => Db::prepareDateForDb($now->subHours(2))]);
    Db::insert(ActivityRecord::tableName(), ['errorId' => $id, 'action' => Inbox::ACTION_RESOLVED, 'dateCreated' => Db::prepareDateForDb($now->subMinutes(90))]);
    Db::insert(ActivityRecord::tableName(), ['errorId' => $id, 'action' => 'unresolved', 'dateCreated' => Db::prepareDateForDb($now->subHour())]);
    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;
    $meta = '//*[@id="header"]//*[@data-hc-header-meta]';

    expect(errorPageTestXpath($html, $meta . '/*[@data-hc-state-tag]'))->toBe([])
        ->and(errorPageTestXpath($html, $meta . '/@data-hc-status'))->not->toBe(['new']);
});

it('gives the console source without a status code and a single occurrence one Occurred row', function() {
    $id = errorPageTestError(['source' => 'console', 'statusCode' => null, 'count' => 1]);
    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;
    $facts = '//*[@id="details-container"]//dl[contains(@class, "hc-facts")]/div/dt';

    expect(errorPageTestXpath($html, '//*[@data-hc-source]'))->toBe(['Console command'])
        ->and(errorPageTestXpath($html, $facts))->toBe(['Occurred', 'Raised in', 'Last alert'])
        ->and(errorPageTestXpath($html, '//*[@data-hc-fact="occurred"]/time/@datetime'))->toHaveCount(1);
});

it('gives the mix of sources for an error caught in more than one, in the header, the Source cell and Copy for AI', function() {
    $web = errorPageTestError(['source' => 'web', 'statusCode' => 500, 'count' => 6]);
    $console = errorPageTestError(['source' => 'console', 'statusCode' => null, 'count' => 3]);

    foreach ([[$web, 'web', 4], [$web, 'console', 2], [$console, 'console', 2], [$console, 'queue', 1]] as [$id, $source, $count]) {
        Db::insert(ErrorTagRecord::tableName(), ['errorId' => $id, 'tagKey' => 'source', 'tagValue' => $source, 'count' => $count]);
    }

    $this->actingAs($this->viewer);

    $webHtml = $this->get('admin/hiccup/errors/' . $web)->assertOk()->content;
    $consoleHtml = $this->get('admin/hiccup/errors/' . $console)->assertOk()->content;
    $prompt = Hiccup::getInstance()->getAiPrompt();

    expect(errorPageTestXpath($webHtml, '//*[@data-hc-source]'))->toBe(['Web 4 · Console 2, last status 500'])
        ->and(errorPageTestXpath($consoleHtml, '//*[@data-hc-source]'))->toBe(['Console 2 · Queue 1'])
        ->and(errorPageTestXpath($consoleHtml, '//*[@data-hc-impact="source"]//*[contains(@class, "hc-impact-value")]'))->toBe(['Console 2 · Queue 1'])
        ->and($prompt->forError($web))->toContain("\n- Source: Web 4 · Console 2\n")
        ->and($prompt->forError($console))->toContain("\n- Source: Console 2 · Queue 1\n");
});

it('shows only the part of the message the heading leaves out', function(string $message, string $heading, ?string $shown, string $mode) {
    $id = errorPageTestError(['message' => $message]);
    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;

    expect(errorPageTestXpath($html, '//h1[@id="page-heading"]'))->toBe([$heading])
        ->and(errorPageTestXpath($html, '//*[@data-hc-exception-message]'))->toBe($shown !== null ? [$shown] : [])
        ->and(errorPageTestAttr($html, '//section[@id="hc-exception"]', 'data-hc-exception'))->toBe([$mode]);
})->with([
    'equal to the heading' => ['The shelf collapsed', 'The shelf collapsed', null, 'compact'],
    'no message' => ['', 'Shelf exception', null, 'compact'],
    'humanised heading' => ['500', 'Shelf exception', '500', 'message'],
    'more lines than the heading' => ["The shelf collapsed\nunder the atlas", 'The shelf collapsed', 'under the atlas', 'message'],
    'cut for the heading, so only the original has it whole' => [
        str_repeat('The shelf collapsed. ', 15),
        rtrim(str_repeat('The shelf collapsed. ', 5)) . ' The shelf…',
        null,
        'message',
    ],
]);

// A heading cut short is already the start of the message, so the panel says it once, behind the disclosure.
it('gives a message the heading cut short only under Original exception message', function() {
    $message = str_repeat('The shelf collapsed. ', 15);
    $id = errorPageTestError(['message' => $message]);
    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;

    expect(errorPageTestXpath($html, '//*[@data-hc-exception-lead]'))->toBe([])
        ->and(errorPageTestXpath($html, '//*[@data-hc-exception-original]/summary'))->toBe(['Original exception message'])
        ->and(errorPageTestXpath($html, '//*[@data-hc-exception-original]/pre'))->toBe([rtrim($message)]);
});

it('renders the message whole and leaves the clamp and its toggle to the script', function() {
    $id = errorPageTestError(['message' => "The shelf collapsed\n" . str_repeat('The shelf collapsed. ', 15)]);
    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;
    $toggle = '//*[@data-hc-exception-message]/following-sibling::button[@data-hc-clamp-toggle]';

    expect(errorPageTestAttr($html, '//*[@data-hc-exception-message]', 'class'))->toBe(['hc-exception-message'])
        ->and(errorPageTestAttr($html, $toggle, 'hidden'))->toBe([''])
        ->and(errorPageTestAttr($html, $toggle, 'aria-controls'))->toBe(['hc-exception-message'])
        ->and(errorPageTestAttr($html, $toggle, 'data-hc-label-closed'))->toBe(['Show full message'])
        ->and($html)->not->toContain('data-hc-message-toggle');
});

it('lists the previous exceptions, each folded with its whole message', function() {
    $id = errorPageTestError(['lastChain' => Json::encode([['class' => 'PDOException', 'message' => 'gone away', 'file' => 'vendor/a.php', 'line' => 3]])]);
    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;
    $link = '//*[@data-hc-exception-chain]//li[@data-hc-chain-link]';

    expect(errorPageTestXpath($html, '//*[@data-hc-exception-chain]/h3'))->toBe(['Caused by'])
        ->and(errorPageTestXpath($html, $link . '/details/summary'))->toBe(['PDOException gone away a.php:3'])
        ->and(errorPageTestXpath($html, $link . '/details/@open'))->toBe([])
        ->and(errorPageTestXpath($html, $link . '/details/pre'))->toBe(['gone away'])
        ->and(errorPageTestXpath($html, $link . '/details/p'))->toBe(['vendor/a.php:3']);
});

it('shows an occurrence’s own message in the occurrence pane when it differs from the error’s', function() {
    $id = errorPageTestError(['lastContext' => errorPageTestContext(['dbDriver' => 'MySQL'])]);
    $message = "SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry 'a' for key 'handle'\nThe SQL being executed was: INSERT INTO `t` (`handle`) VALUES ('a')";
    occurrencesTestOccurrence($id, 1, ['message' => $message]);
    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;
    $pane = '//*[contains(@class, "hc-exception--occurrence")]';

    expect(errorPageTestXpath($html, $pane . '//*[@data-hc-exception-lead]'))->toBe(["Duplicate entry 'a' for key 'handle'"])
        ->and(errorPageTestXpath($html, $pane . '//*[@data-hc-exception-codes]'))->toBe([])
        ->and(errorPageTestAttr($html, $pane . '//*[@data-hc-copy-sql]', 'data-hc-copy-text'))->toBe(["INSERT INTO `t` (`handle`) VALUES ('a')"])
        ->and(errorPageTestAttr($html, $pane . '//pre[@data-hc-exception-sql-code]', 'id'))->toBe(['hc-occurrence-exception-sql']);
});

it('shows an occurrence’s own message that isn’t a database error in the occurrence pane, in full and without SQL', function() {
    $id = errorPageTestError(['message' => 'The shelf collapsed']);
    occurrencesTestOccurrence($id, 1, ['message' => "The shelf <b>collapsed</b> again\nunder the atlas"]);
    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;
    $pane = '//*[contains(@class, "hc-exception--occurrence")]';

    expect(errorPageTestAttr($html, $pane, 'data-hc-exception'))->toBe(['message'])
        ->and(errorPageTestXpath($html, $pane . '//*[@data-hc-exception-lead]'))->toBe(['The shelf <b>collapsed</b> again'])
        ->and(errorPageTestXpath($html, $pane . '//*[@data-hc-exception-tail]'))->toBe(['under the atlas'])
        ->and(errorPageTestXpath($html, $pane . '//b'))->toBe([])
        ->and(errorPageTestXpath($html, $pane . '//*[@data-hc-exception-codes]'))->toBe([])
        ->and(errorPageTestXpath($html, $pane . '//*[@data-hc-exception-location]'))->toBe([])
        ->and(errorPageTestXpath($html, $pane . '//*[@data-hc-exception-sql]'))->toBe([])
        ->and(errorPageTestAttr($html, $pane . '//button[@data-hc-clamp-toggle]', 'aria-controls'))->toBe(['hc-occurrence-exception-message']);
});

// The statement, clue, location and Caused by lines put names into translated text and print it raw, so each name must arrive escaped.
it('escapes markup in the names the panel puts into its sentences', function() {
    $column = '<img src=x onerror=alert(1)>' . str_repeat('x', 100);
    $message = "SQLSTATE[22001]: String data, right truncated: 1406 Data too long for column '{$column}' at row 1\n"
        . "The SQL being executed was: INSERT INTO `<b>evil</b>` (`{$column}`) VALUES ('a')";
    $id = errorPageTestError([
        'class' => 'yii\\db\\Exception',
        'message' => $message,
        'file' => 'templates:<script>alert(2)</script>.twig',
        'line' => 4,
        'lastContext' => errorPageTestContext(['dbDriver' => 'MySQL']),
        'lastChain' => Json::encode([['class' => '<i>PDO</i>Exception', 'message' => strtok($message, "\n"), 'file' => '', 'line' => 0]]),
    ]);
    $keyed = errorPageTestError([
        'class' => 'yii\\db\\IntegrityException',
        'message' => "SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry '" . str_repeat('y', 100) . "' for key '<img src=x onerror=alert(3)>'\nThe SQL being executed was: INSERT INTO `t` (`a`) VALUES ('y')",
    ]);
    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;
    $keyedHtml = $this->get('admin/hiccup/errors/' . $keyed)->assertOk()->content;
    $panel = '//section[@id="hc-exception"]';

    expect(errorPageTestXpath($html, $panel . '//img'))->toBe([])
        ->and(errorPageTestXpath($html, $panel . '//b'))->toBe([])
        ->and(errorPageTestXpath($html, $panel . '//i'))->toBe([])
        ->and(errorPageTestXpath($html, $panel . '//script'))->toBe([])
        ->and(errorPageTestXpath($html, '//*[@data-hc-exception-statement]/code'))->toBe(['INSERT', '<b>evil</b>'])
        ->and(errorPageTestXpath($html, '//*[@data-hc-exception-clue]/code'))->toBe([$column])
        ->and(errorPageTestXpath($html, '//*[@data-hc-exception-location]//code'))->toBe(['<script>alert(2)</script>.twig'])
        ->and(errorPageTestXpath($html, '//*[@data-hc-exception-caused]/code'))->toBe(['<i>PDO</i>Exception'])
        ->and(errorPageTestXpath($keyedHtml, $panel . '//img'))->toBe([])
        ->and(errorPageTestXpath($keyedHtml, '//*[@data-hc-exception-clue]/code'))->toBe(['<img src=x onerror=alert(3)>']);
});

it('says when the SQL holds placeholders and when it may have been cut', function() {
    $prepared = errorPageTestError([
        'class' => 'yii\\db\\Exception',
        'message' => "SQLSTATE[HY093]: Invalid parameter number: parameter was not defined\nFailed to prepare SQL: UPDATE `users` SET `email`=:qp0 WHERE `id`=:qp1",
    ]);
    $cut = errorPageTestError([
        'class' => 'yii\\db\\Exception',
        'message' => "SQLSTATE[22001]: String data, right truncated: 1406 Data too long for column 'bio' at row 1\nThe SQL being executed was: INSERT INTO `users` (`bio`, `password`) VALUES ('abc', '[masked]",
    ]);
    $this->actingAs($this->viewer);

    $preparedHtml = $this->get('admin/hiccup/errors/' . $prepared)->assertOk()->content;
    $cutHtml = $this->get('admin/hiccup/errors/' . $cut)->assertOk()->content;

    expect(errorPageTestXpath($preparedHtml, '//*[@data-hc-exception-prepared]'))->toBe(['The database couldn’t prepare this statement, so it holds placeholders rather than values.'])
        ->and(errorPageTestXpath($preparedHtml, '//*[@data-hc-exception-truncated]'))->toBe([])
        ->and(errorPageTestXpath($cutHtml, '//*[@data-hc-exception-truncated]'))->toBe(['The stored message was cut at 2,000 characters, so the statement may end early.'])
        ->and(errorPageTestXpath($cutHtml, '//*[@data-hc-exception-prepared]'))->toBe([]);
});

it('links the location to the stack trace with a name that says so, and shows it plain when no trace is shown', function() {
    $id = errorPageTestError();
    occurrencesTestOccurrence($id, 1);
    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;
    $unmatched = $this->get('admin/hiccup/errors/' . $id . '?occurrences=bots')->assertOk()->content;
    $location = '//*[@data-hc-exception-location]';

    expect(errorPageTestXpath($html, $location . '/dt'))->toBe(['File'])
        ->and(errorPageTestXpath($html, $location . '/dd/a[@href="#hc-trace-heading"]'))->toBe(['plugins/craft-hiccup/tests/Integration/ErrorPageTest.php:20, go to Stack trace'])
        ->and(errorPageTestVisible($html, $location . '/dd/a'))->toBe(['plugins/craft-hiccup/tests/Integration/ErrorPageTest.php:20'])
        ->and(errorPageTestAttr($html, $location . '/dd/a', 'data-file'))->toBe(['plugins/craft-hiccup/tests/Integration/ErrorPageTest.php'])
        ->and(errorPageTestAttr($html, $location . '/dd/a', 'data-line'))->toBe(['20'])
        ->and(errorPageTestXpath($unmatched, '//h3[@id="hc-trace-heading"]'))->toBe([])
        ->and(errorPageTestXpath($unmatched, $location . '//a'))->toBe([])
        ->and(errorPageTestXpath($unmatched, $location . '/dd/code'))->toBe(['plugins/craft-hiccup/tests/Integration/ErrorPageTest.php:20']);
});

it('folds a chain that only repeats the message into the original exception message', function() {
    $message = "SQLSTATE[22003]: Numeric value out of range: 1264 Out of range value for column 'sortOrder' at row 1\nThe SQL being executed was: INSERT INTO `widgets` (`sortOrder`) VALUES (-10)";
    $id = errorPageTestError([
        'class' => 'yii\\db\\Exception',
        'message' => $message,
        'lastChain' => Json::encode([['class' => 'PDOException', 'message' => strtok($message, "\n"), 'file' => 'vendor/yiisoft/yii2/db/Command.php', 'line' => 1320]]),
    ]);
    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;
    $original = '//*[@data-hc-exception-original]';

    expect(errorPageTestXpath($html, '//section[@id="hc-exception"]/*[@data-hc-exception-chain]'))->toBe([])
        ->and(errorPageTestXpath($html, $original . '/summary'))->toBe(['Original exception message Caused by PDOException'])
        ->and(errorPageTestXpath($html, $original . '//*[@data-hc-exception-chain]/h3'))->toBe(['Caused by'])
        ->and(errorPageTestXpath($html, $original . '//li[@data-hc-chain-link]'))->toBe(['PDOException Same message as above vendor/yiisoft/yii2/db/Command.php:1320'])
        ->and(errorPageTestXpath($html, $original . '//li[@data-hc-chain-link]//details'))->toBe([])
        ->and(errorPageTestXpath($html, '//*[@id="hc-exception-chain-heading"]'))->toHaveCount(1);
});

it('leaves the occurrence pane without a message when the occurrence’s matches the error’s', function() {
    $id = errorPageTestError(['message' => 'The shelf collapsed']);
    occurrencesTestOccurrence($id, 1);
    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;

    expect(errorPageTestXpath($html, '//*[contains(@class, "hc-exception--occurrence")]'))->toBe([]);
});

it('tells the reopen story on one line with who resolved it and their note', function() {
    $id = errorPageTestError();
    $now = CarbonImmutable::now('UTC');

    Db::insert(ActivityRecord::tableName(), ['errorId' => $id, 'action' => 'resolved', 'userId' => $this->viewer->id, 'note' => 'Raised the <pool> size', 'dateCreated' => Db::prepareDateForDb($now->subDays(3))]);
    Db::insert(ActivityRecord::tableName(), ['errorId' => $id, 'action' => 'reopened', 'dateCreated' => Db::prepareDateForDb($now->subDay())]);

    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;

    expect(errorPageTestXpath($html, '//*[@data-hc-header-meta]/@data-hc-status'))->toBe(['reopened'])
        ->and(errorPageTestXpath($html, '//*[@data-hc-header-meta]/*[@data-hc-state-tag]'))->toBe(['Reopened'])
        ->and(errorPageTestXpath($html, '//*[@data-hc-story]/@data-hc-story'))->toBe(['reopened'])
        ->and(errorPageTestXpath($html, '//*[@data-hc-story]/span[contains(@class, "hc-story-icon")][@aria-hidden="true"]/svg'))->toHaveCount(1)
        ->and(errorPageTestXpath($html, '//*[@data-hc-story-text]'))->toBe(['Came back 2 days after ' . $this->viewer->getFriendlyName() . ' resolved it: “Raised the <pool> size”'])
        ->and($html)->toContain('Raised the &lt;pool&gt; size')
        ->and($html)->not->toContain('Raised the <pool> size');
});

it('gives a snoozed and a resolved error their one-liner and a new one none', function() {
    $now = CarbonImmutable::now('UTC');
    $new = errorPageTestError(['firstSeen' => Db::prepareDateForDb($now->subHours(2))]);
    $snoozed = errorPageTestError(['status' => Status::SNOOZED, 'snoozedUntil' => Db::prepareDateForDb($now->addDay())]);
    $resolved = errorPageTestError(['status' => Status::RESOLVED]);
    Db::insert(ActivityRecord::tableName(), ['errorId' => $resolved, 'action' => 'resolved', 'userId' => $this->viewer->id, 'note' => 'Fixed the shelf', 'dateCreated' => Db::prepareDateForDb($now->subHours(3))]);

    $this->actingAs($this->viewer);
    $page = fn(int $id) => $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;
    $story = fn(string $html) => errorPageTestVisible($html, '//*[@data-hc-story-text]');
    $pill = fn(string $html) => errorPageTestXpath($html, '//*[@data-hc-header-meta]/span[contains(@class, "status-label")]');

    $newHtml = $page($new);
    $snoozedHtml = $page($snoozed);
    $resolvedHtml = $page($resolved);

    expect($story($newHtml))->toBe([])
        ->and($pill($newHtml))->toBe(['Unresolved'])
        ->and($story($snoozedHtml))->toBe(['Snoozed until ' . TimeLabel::compact($now->addDay()) . '.'])
        ->and($pill($snoozedHtml))->toBe(['Snoozed'])
        ->and(errorPageTestXpath($snoozedHtml, '//*[@data-hc-header-meta]/*[@data-hc-state-tag]'))->toBe([])
        ->and($story($resolvedHtml))->toBe(['Resolved ' . TimeLabel::relative($now->subHours(3)) . ' by ' . $this->viewer->getFriendlyName() . ': “Fixed the shelf”'])
        ->and($pill($resolvedHtml))->toBe(['Resolved']);
});

it('reads a plain unresolved error, and an expired snooze, as unresolved, with no one-liner', function() {
    $now = CarbonImmutable::now('UTC');
    $plain = errorPageTestError();
    $expired = errorPageTestError(['status' => Status::SNOOZED, 'snoozedUntil' => Db::prepareDateForDb($now->subHour())]);
    $this->actingAs($this->viewer);

    foreach ([$plain, $expired] as $id) {
        $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;

        expect(errorPageTestXpath($html, '//*[@data-hc-header-meta]/@data-hc-status'))->toBe(['unresolved'])
            ->and(errorPageTestXpath($html, '//*[@data-hc-header-meta]/span[contains(@class, "status-label")]'))->toBe(['Unresolved'])
            ->and(errorPageTestXpath($html, '//*[@data-hc-state-tag]'))->toBe([])
            ->and(errorPageTestXpath($html, '//*[@data-hc-story]'))->toBe([]);
    }
});

it('leaves the name out of the reopen story when the resolver no longer exists', function() {
    $id = errorPageTestError();
    $now = CarbonImmutable::now('UTC');

    $resolver = new User();
    $resolver->username = 'error-page-resolver-' . StringHelper::randomString(8);
    $resolver->email = $resolver->username . '@example.test';
    expect(Craft::$app->getElements()->saveElement($resolver))->toBeTrue()
        ->and(Craft::$app->getElements()->deleteElement($resolver))->toBeTrue();

    Db::insert(ActivityRecord::tableName(), ['errorId' => $id, 'action' => 'resolved', 'userId' => $resolver->id, 'dateCreated' => Db::prepareDateForDb($now->subDays(3))]);
    Db::insert(ActivityRecord::tableName(), ['errorId' => $id, 'action' => 'reopened', 'dateCreated' => Db::prepareDateForDb($now->subDay())]);

    $this->actingAs($this->viewer);

    $sentence = errorPageTestXpath($this->get('admin/hiccup/errors/' . $id)->assertOk()->content, '//*[@data-hc-story-text]')[0] ?? '';

    expect($sentence)->toBe('Came back 2 days after it was resolved.')
        ->and($sentence)->not->toContain($resolver->username);
});

it('hides Snooze, the actions menu and Resolve from a viewer who may not manage errors', function() {
    $id = errorPageTestError();
    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;

    expect(errorPageTestXpath($html, '//*[@id="hc-snooze-menu"]'))->toBe([])
        ->and(errorPageTestXpath($html, '//*[@id="hc-actions-menu"]'))->toBe([])
        ->and($html)->not->toContain('hiccup/errors/resolve')
        ->and($html)->not->toContain('hiccup/errors/snooze')
        ->and($html)->not->toContain('hiccup/errors/delete');
});

it('hides the users table and user ids from a viewer who may not view users', function() {
    $id = errorPageTestError(['userCount' => 1]);
    $now = CarbonImmutable::now('UTC');

    $user = new User();
    $user->username = 'error-page-hidden-' . StringHelper::randomString(8);
    $user->email = $user->username . '@example.test';
    expect(Craft::$app->getElements()->saveElement($user))->toBeTrue();

    Db::insert(ErrorUserRecord::tableName(), [
        'errorId' => $id,
        'userId' => $user->id,
        'count' => 3,
        'firstSeen' => Db::prepareDateForDb($now),
        'lastSeen' => Db::prepareDateForDb($now),
        'lastMethod' => 'GET',
    ]);

    $this->grants[$this->viewer->id] = array_values(array_diff($this->grants[$this->viewer->id], [ErrorsController::PERMISSION_VIEW_USERS]));
    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;

    expect(errorPageTestXpath($html, '//*[contains(@class, "hc-users")]'))->toBe([])
        ->and($html)->not->toContain('hc-users-heading')
        ->and(urldecode($html))->not->toContain('user:' . $user->id)
        ->and($html)->not->toContain($user->username);
});

it('renders the hourly chart for a young error, split into people and bots', function() {
    $now = CarbonImmutable::now('UTC');
    $id = errorPageTestError(['firstSeen' => Db::prepareDateForDb($now->subHours(5)), 'count' => 4]);

    foreach ([[5, 1, 1, 0], [1, 3, 2, 1]] as [$hoursAgo, $count, $people, $bots]) {
        Db::insert(DbErrorStore::HOURS_TABLE, [
            'errorId' => $id,
            'hour' => Db::prepareDateForDb($now->subHours($hoursAgo)->startOfHour()),
            'count' => $count,
            'people' => $people,
            'bots' => $bots,
        ]);
    }

    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;
    $busiest = '//div[contains(@class, "hc-chart-col")][span[contains(@class, "hc-chart-bar--bots")]]';

    $labels = errorPageTestXpath($html, '//div[contains(@class, "hc-chart-axis")]/span');
    $hours = errorPageTestXpath($html, '//table[@data-hc-chart-table]/tbody/tr/th');

    expect(errorPageTestXpath($html, '//table[@data-hc-chart-table]/caption')[0] ?? '')->toBe('Per hour since first seen, ' . TimeLabel::viewerZoneLabel())
        ->and(errorPageTestXpath($html, '//figure/figcaption[1]/*[@class="hc-chart-caption-text"]'))->toBe(['Per hour since first seen, ' . TimeLabel::viewerZoneLabel()])
        ->and(errorPageTestXpath($html, '//table[@data-hc-chart-table]/thead//th'))->toBe(['Hour (' . TimeLabel::viewerZoneLabel() . ')', 'Occurrences', 'People', 'Bots', 'Events'])
        ->and(errorPageTestXpath($html, '//table[@data-hc-chart-table]/tbody/tr'))->toHaveCount(6)
        ->and(errorPageTestXpath($html, '//table[@data-hc-chart-table]/tbody/tr[last() - 1]/td'))->toBe(['3', '2', '1', ''])
        ->and(errorPageTestXpath($html, $busiest . '/span/@class'))->toBe(['hc-chart-bar hc-chart-bar--bots', 'hc-chart-bar hc-chart-bar--people'])
        ->and($html)->not->toContain('unsplit')
        ->and($html)->not->toContain('Not split')
        // Gridlines at nought, the rounded-down midpoint and the scale maximum, hidden from assistive technology like the rest of the plot's furniture.
        ->and(errorPageTestXpath($html, '//div[@class="hc-chart-grid"][@aria-hidden="true"]/span[@class="hc-chart-gridline"]/span[@class="hc-chart-tick"]'))->toBe(['0', '1', '3'])
        ->and(errorPageTestAttr($html, '//div[@class="hc-chart-grid"]/span', 'style'))->toBe(['bottom: 0%', 'bottom: 33.33%', 'bottom: 100%'])
        // Three labels over the six hours: the first, the middle one and Now.
        ->and(errorPageTestAttr($html, '//div[contains(@class, "hc-chart-axis")]', 'aria-hidden'))->toBe(['true'])
        ->and($labels)->toBe([$hours[0], $hours[3], 'Now'])
        ->and(errorPageTestAttr($html, '//div[contains(@class, "hc-chart-axis")]/span', 'class'))->toBe([
            'hc-chart-axis-label hc-chart-axis-label--start',
            'hc-chart-axis-label hc-chart-axis-label--mid',
            'hc-chart-axis-label hc-chart-axis-label--end',
        ])
        // The legend sits above the plot and carries the totals for the bars shown; there is no separate total.
        ->and(errorPageTestXpath($html, '//figure/figcaption[1]/*[@data-hc-chart-totals]/span'))->toBe(['People 3', 'Bots 1'])
        ->and(errorPageTestXpath($html, '//*[@data-hc-chart-totals]/span/strong'))->toBe(['3', '1'])
        ->and(errorPageTestXpath($html, '//*[@data-hc-chart-totals]/span/@data-hc-chart-legend'))->toBe(['people', 'bots'])
        ->and(errorPageTestAttr($html, '//figure[contains(@class, "hc-chart-figure")]/*[1]', 'class'))->toBe(['hc-chart-caption hc-chart-head'])
        ->and(errorPageTestXpath($html, '//figure[contains(@class, "hc-chart-figure")]/figcaption'))->toHaveCount(1)
        ->and($html)->not->toContain('Total in chart');
});

it('writes the hourly chart\'s hours in the viewer\'s own time zone', function() {
    $now = CarbonImmutable::now('UTC');
    $id = errorPageTestError(['firstSeen' => Db::prepareDateForDb($now->subHours(3)), 'count' => 2]);
    Db::insert(DbErrorStore::HOURS_TABLE, ['errorId' => $id, 'hour' => Db::prepareDateForDb($now->subHours(3)->startOfHour()), 'count' => 2, 'people' => 2, 'bots' => 0]);
    Craft::$app->getUsers()->saveUserPreferences($this->viewer, ['timeZone' => 'Asia/Kolkata']);
    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;
    $first = $now->subHours(3)->startOfHour();

    expect(errorPageTestXpath($html, '//table[@data-hc-chart-table]/thead//th[1]'))->toBe(['Hour (Kolkata time)'])
        // The visible caption names the zone too, as the axis and readouts are in it.
        ->and(errorPageTestXpath($html, '//figure/figcaption[1]/*[@class="hc-chart-caption-text"]'))->toBe(['Per hour since first seen, Kolkata time'])
        ->and(errorPageTestXpath($html, '//table[@data-hc-chart-table]/caption'))->toBe(['Per hour since first seen, Kolkata time'])
        ->and(errorPageTestXpath($html, '//table[@data-hc-chart-table]/tbody/tr[1]/th'))->toBe([TimeLabel::compact($first, 'Asia/Kolkata')])
        ->and(errorPageTestXpath($html, '//table[@data-hc-chart-table]/tbody/tr[1]/th')[0] ?? '')->toEndWith(':30')
        ->and(errorPageTestAttr($html, '//div[@data-hc-chart]/div[1]', 'data-hc-chart-readout'))->toBe([TimeLabel::compact($first, 'Asia/Kolkata') . ': 2 occurrences, 2 from people']);
});

it('draws a console error\'s chart as a single series of counts', function() {
    $console = errorPageTestError(['source' => 'console', 'statusCode' => null]);
    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $console)->assertOk()->content;

    expect(errorPageTestXpath($html, '//div[contains(@class, "hc-chart-col")]/span[contains(@class, "hc-chart-bar")]/@class'))->toBe(['hc-chart-bar hc-chart-bar--total'])
        ->and(errorPageTestXpath($html, '//*[@data-hc-chart-totals]/span'))->toBe(['Occurrences 4'])
        ->and(errorPageTestXpath($html, '//*[@data-hc-chart-totals]/span/@data-hc-chart-legend'))->toBe(['total'])
        ->and(errorPageTestXpath($html, '//table[@data-hc-chart-table]/thead//th'))->toBe(['Day (UTC)', 'Occurrences', 'Events'])
        ->and(errorPageTestXpath($html, '//*[@data-hc-impact="bots"]'))->toBe([]);
});

it('shows the sidebar times as short exact times, with the full time in the markup', function() {
    $id = errorPageTestError(['lastAlertedAt' => Db::prepareDateForDb(CarbonImmutable::now('UTC')->subHour())]);
    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;
    $times = '//*[@id="details-container"]//dl[contains(@class, "hc-facts")]//time';

    expect(errorPageTestXpath($html, '//*[@id="details-container"]//dl[contains(@class, "hc-facts")]/div/dt'))->toBe(['First seen', 'Last seen', 'Raised in', 'Last alert'])
        ->and(errorPageTestXpath($html, $times))->toHaveCount(3)
        ->and(array_filter(errorPageTestXpath($html, $times), fn(string $text) => preg_match('/^\d{1,2} [A-Z][a-z]{2,3}( \d{4})?, \d{2}:\d{2}$/', $text) !== 1))->toBe([])
        ->and(errorPageTestXpath($html, '//*[@id="hc-details-heading"]/following-sibling::*[1][@data-hc-details-zone][contains(@class, "light")]'))->toBe(['Times in ' . TimeLabel::viewerZoneLabel()])
        ->and(array_filter(errorPageTestAttr($html, $times, 'datetime'), fn(?string $value) => preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}$/', (string)$value) !== 1))->toBe([])
        ->and(errorPageTestXpath($html, '//*[@id="details-container"]//dl[contains(@class, "hc-facts")]//*[@title]'))->toBe([]);
});

it('leaves Total and Source out of the sidebar and heads it Details', function() {
    $id = errorPageTestError(['issueNumber' => 12, 'issueState' => 'open', 'siteCount' => 3]);
    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;

    expect(errorPageTestXpath($html, '//*[@id="details-container"]//h2[@id="hc-details-heading"]'))->toBe(['Details'])
        ->and(errorPageTestXpath($html, '//*[@id="details-container"]//dl[contains(@class, "hc-facts")]/div/dt'))->toBe(['First seen', 'Last seen', 'Area', 'Raised in', 'Last alert', 'Issue'])
        ->and(errorPageTestXpath($html, '//*[@data-hc-fact="alert"]'))->toBe(['None sent'])
        ->and(errorPageTestXpath($html, '//*[@data-hc-fact="issue"]'))->toBe(['#12'])
        ->and(errorPageTestXpath($html, '//*[@data-hc-fact="total"]'))->toBe([]);
});

it('renders the daily chart and its table over the last 30 days', function() {
    $now = CarbonImmutable::now('UTC');
    $id = errorPageTestError();
    Db::update(ErrorDayRecord::tableName(), ['people' => 3, 'bots' => 1], ['errorId' => $id]);
    Db::insert(ErrorDayRecord::tableName(), ['errorId' => $id, 'day' => $now->subDays(3)->format('Y-m-d'), 'count' => 5, 'people' => 4, 'bots' => 1]);
    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;
    $caption = errorPageTestXpath($html, '//table[@data-hc-chart-table]/caption')[0] ?? '';
    $days = errorPageTestXpath($html, '//table[@data-hc-chart-table]/tbody/tr/th');

    expect($html)->toContain('hc-chart-bar--people')
        ->and($html)->not->toContain('hc-chart-bar--total')
        ->and($days)->toHaveCount(30)
        ->and($days[0] ?? '')->toBe(TimeLabel::compactDay($now->startOfDay()->subDays(29), 'UTC'))
        ->and(errorPageTestXpath($html, '//table[@data-hc-chart-table]/thead//th'))->toBe(['Day (UTC)', 'Occurrences', 'People', 'Bots', 'Events'])
        ->and($caption)->toBe('Per day, ' . $days[0] . ' to today (UTC days)')
        ->and(errorPageTestXpath($html, '//figure/figcaption/*[@class="hc-chart-caption-text"]'))->toBe([$caption])
        ->and(errorPageTestXpath($html, '//span[@class="hc-chart-tick"]'))->toBe(['0', '2', '5'])
        ->and(errorPageTestXpath($html, '//div[contains(@class, "hc-chart-axis")]/span'))->toBe([$days[0], $days[15], 'Today (UTC)'])
        // The legend sums the 30 plotted days, not the 120 the error has had in all.
        ->and(errorPageTestXpath($html, '//*[@data-hc-chart-totals]/span'))->toBe(['People 7', 'Bots 2']);
});

it('captions the chart by its range, in one line, and says it starts at first seen only when it does', function(int $hoursAgo, string $caption, int $rows) {
    $now = CarbonImmutable::now('UTC');
    $id = errorPageTestError(['firstSeen' => Db::prepareDateForDb($now->subHours($hoursAgo)), 'count' => 4]);
    Db::insert(DbErrorStore::HOURS_TABLE, ['errorId' => $id, 'hour' => Db::prepareDateForDb($now->startOfHour()), 'count' => 4, 'people' => 4, 'bots' => 0]);
    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;

    $caption = str_replace(['{zone}', '{start}'], [TimeLabel::viewerZoneLabel(), TimeLabel::compactDay($now->startOfDay()->subDays($rows - 1), 'UTC')], $caption);

    expect(errorPageTestXpath($html, '//figure/figcaption/*[@class="hc-chart-caption-text"]'))->toBe([$caption])
        ->and(errorPageTestXpath($html, '//table[@data-hc-chart-table]/caption'))->toBe([$caption])
        ->and(errorPageTestXpath($html, '//table[@data-hc-chart-table]/tbody/tr'))->toHaveCount($rows);
})->with([
    'hourly' => [5, 'Per hour since first seen, {zone}', 6],
    'daily since first seen' => [10 * 24, 'Per day since first seen (UTC days)', 11],
    'daily, padded back before first seen' => [3 * 24, 'Per day, {start} to today (UTC days)', 7],
    'daily, the last 30' => [90 * 24, 'Per day, {start} to today (UTC days)', 30],
]);

it('labels the first, middle and last days, the last as Today (UTC), and puts a stub in a day with nothing', function() {
    $now = CarbonImmutable::now('UTC');
    $id = errorPageTestError(['firstSeen' => Db::prepareDateForDb($now->subDays(3)), 'count' => 6]);
    Db::update(ErrorDayRecord::tableName(), ['people' => 4], ['errorId' => $id]);
    Db::insert(ErrorDayRecord::tableName(), ['errorId' => $id, 'day' => $now->subDays(3)->format('Y-m-d'), 'count' => 2, 'people' => 2, 'bots' => 0]);
    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;
    $columns = '//div[@data-hc-chart]/div';

    // Seven days, padded back from the first-seen day: three before it, the first-seen day, two quiet days and today.
    expect(errorPageTestXpath($html, '//div[contains(@class, "hc-chart-axis")]/span'))->toBe([
        TimeLabel::compactDay($now->startOfDay()->subDays(6), 'UTC'),
        TimeLabel::compactDay($now->startOfDay()->subDays(3), 'UTC'),
        'Today (UTC)',
    ])
        ->and(errorPageTestAttr($html, $columns, 'class'))->toBe([
            'hc-chart-col hc-chart-col--empty',
            'hc-chart-col hc-chart-col--empty',
            'hc-chart-col hc-chart-col--empty',
            'hc-chart-col',
            'hc-chart-col hc-chart-col--empty',
            'hc-chart-col hc-chart-col--empty',
            'hc-chart-col',
        ])
        ->and(errorPageTestXpath($html, $columns . '[contains(@class, "hc-chart-col--empty")]/span'))->toBe([]);
});

it('gives legend totals that add up to the bars it plots, with a Not classified part for a web error when there is one', function() {
    $now = CarbonImmutable::now('UTC');
    $id = errorPageTestError(['firstSeen' => Db::prepareDateForDb($now->subDays(12)), 'count' => 20]);
    Db::update(ErrorDayRecord::tableName(), ['count' => 6, 'people' => 3, 'bots' => 1], ['errorId' => $id]);
    Db::insert(ErrorDayRecord::tableName(), ['errorId' => $id, 'day' => $now->subDays(12)->format('Y-m-d'), 'count' => 9, 'people' => 2, 'bots' => 7]);
    Db::insert(ErrorDayRecord::tableName(), ['errorId' => $id, 'day' => $now->subDays(4)->format('Y-m-d'), 'count' => 5, 'people' => 5, 'bots' => 0]);
    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;
    $legend = array_map('intval', errorPageTestXpath($html, '//*[@data-hc-chart-totals]/span/strong'));
    $counts = array_map('intval', errorPageTestXpath($html, '//table[@data-hc-chart-table]/tbody/tr/td[1]'));
    $people = array_map('intval', errorPageTestXpath($html, '//table[@data-hc-chart-table]/tbody/tr/td[2]'));
    $bots = array_map('intval', errorPageTestXpath($html, '//table[@data-hc-chart-table]/tbody/tr/td[3]'));

    $readouts = errorPageTestXpath($html, '//div[@data-hc-chart]/div[contains(@data-hc-chart-readout, "not classified")]/@data-hc-chart-readout');

    // Day rows with no system count leave their remainder as not classified.
    expect(errorPageTestXpath($html, '//*[@data-hc-chart-totals]/span'))->toBe(['People 10', 'Bots 8', 'Not classified 2'])
        ->and(errorPageTestXpath($html, '//table[@data-hc-chart-table]/thead//th'))->toBe(['Day (UTC)', 'Occurrences', 'People', 'Bots', 'Not classified', 'Events'])
        ->and($readouts)->toHaveCount(1)
        ->and($readouts[0] ?? '')->toEndWith(': 6 occurrences, 3 from people, 1 from bots, 2 not classified')
        ->and(errorPageTestXpath($html, '//*[@data-hc-chart-note]'))->toBe(['People are signed-in and likely-human visitors. Bots include possible bots. Not classified covers occurrences whose daily count has no visitor type, such as those counted before visitors were classified.'])
        ->and($counts)->toHaveCount(13)
        ->and(array_sum($legend))->toBe(array_sum($counts))
        ->and($legend[0])->toBe(array_sum($people))
        ->and($legend[1])->toBe(array_sum($bots));
});

it('draws no chart for a single occurrence and says when it happened', function() {
    $now = CarbonImmutable::now('UTC');
    $at = $now->subDays(3);
    $id = errorPageTestError(['count' => 1, 'firstSeen' => Db::prepareDateForDb($at), 'lastSeen' => Db::prepareDateForDb($at)]);
    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;

    expect(errorPageTestXpath($html, '//*[@data-hc-chart]'))->toBe([])
        ->and(errorPageTestXpath($html, '//*[@data-hc-impact="occurrences"]//*[contains(@class, "hc-impact-value")]'))->toBe(['1'])
        ->and(errorPageTestXpath($html, '//*[@data-hc-impact-once]'))->toBe(['Happened once, ' . TimeLabel::compact($at)])
        ->and(errorPageTestXpath($html, '//*[@data-hc-impact-once]/time[@datetime]'))->toBe([TimeLabel::compact($at)])
        ->and(errorPageTestXpath($html, '//*[@data-hc-impact-recent]'))->toBe([]);
});

it('leaves the 24-hour comparison out for an error first seen within the last day', function() {
    $now = CarbonImmutable::now('UTC');
    $id = errorPageTestError(['firstSeen' => Db::prepareDateForDb($now->subHours(20)), 'count' => 4]);
    countersTestHour($id, 2, 4);
    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;

    expect(errorPageTestXpath($html, '//*[@data-hc-impact-recent]'))->toBe([])
        ->and(errorPageTestXpath($html, '//*[@data-hc-impact="occurrences"]//*[contains(@class, "hc-impact-sub")]'))->toBe(['Since first seen']);
});

it('says under each impact figure what it covers', function() {
    $id = errorPageTestError(['count' => 300, 'userCount' => 8, 'signedInCount' => 66, 'anonymousCount' => 234]);
    Db::insert(ErrorTagRecord::tableName(), ['errorId' => $id, 'tagKey' => 'site', 'tagValue' => 'default', 'count' => 223]);
    Db::insert(ErrorTagRecord::tableName(), ['errorId' => $id, 'tagKey' => 'site', 'tagValue' => 'ie', 'count' => 77]);
    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;

    expect(errorPageTestXpath($html, '//dl[contains(@class, "hc-impact-cells")]/div/dt'))->toBe(['Occurrences', 'Signed-in users', 'Affected locations'])
        ->and(errorPageTestXpath($html, '//*[@data-hc-impact-scope="occurrences"]'))->toBe(['Since first seen'])
        ->and(errorPageTestXpath($html, '//*[@data-hc-impact-scope="users"]'))->toBe(['66 signed-in occurrences'])
        ->and(errorPageTestVisible($html, '//a[@data-hc-impact-link="where"]'))->toBe(['3 pages · 2 sites']);
});

it('hides the chart\'s key hint visually and leaves the script to point the chart at it', function() {
    $id = errorPageTestError();
    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;

    expect(errorPageTestAttr($html, '//p[@id="hc-chart-hint"]', 'class'))->toBe(['hc-chart-hint visually-hidden'])
        ->and(errorPageTestAttr($html, '//p[@id="hc-chart-hint"]', 'hidden'))->toBe([''])
        ->and((string)file_get_contents(dirname(__DIR__, 2) . '/src/assets/dist/js/trace.js'))->toMatch("/hint\.hidden = false;\s*chart\.setAttribute\('aria-describedby', hint\.id\);/");
});

it('shows who triggered a web error as four proportional segments with a counted legend, leaving out a class with none', function() {
    $id = errorPageTestError(['count' => 100, 'anonymousCount' => 80]);

    foreach (['user' => 20, 'likely-human' => 50, 'bot' => 30] as $verdict => $count) {
        Db::insert(ErrorTagRecord::tableName(), ['errorId' => $id, 'tagKey' => 'visitor', 'tagValue' => $verdict, 'count' => $count]);
    }

    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;

    expect(errorPageTestXpath($html, '//*[@data-hc-who]/h3'))->toBe(['Occurrence breakdown'])
        // The counts are occurrences, not people, which the line under the heading and each count say.
        ->and(errorPageTestXpath($html, '//*[@data-hc-who]/h3/following-sibling::*[1][self::p][@id="hc-who-desc"][contains(@class, "light")]'))->toBe(['Every one of the 100 occurrences has a recorded visitor type, all time.'])
        ->and(errorPageTestAttr($html, '//*[@data-hc-who]/div[@class="hc-who-bar"]', 'aria-hidden'))->toBe(['true'])
        ->and(errorPageTestAttr($html, '//*[@data-hc-who-segment]', 'data-hc-who-segment'))->toBe(['user', 'likely-human', 'bot'])
        ->and(errorPageTestAttr($html, '//*[@data-hc-who-segment]', 'style'))->toBe(['flex: 20 1 0', 'flex: 50 1 0', 'flex: 30 1 0'])
        ->and(errorPageTestAttr($html, '//ul[@aria-labelledby="hc-who-heading"]', 'role'))->toBe(['list'])
        ->and(errorPageTestAttr($html, '//ul[@aria-labelledby="hc-who-heading"]', 'aria-describedby'))->toBe(['hc-who-desc'])
        ->and(errorPageTestXpath($html, '//ul[@aria-labelledby="hc-who-heading"]/li'))->toBe(['Signed-in visitor 20 occurrences, 20%', 'Likely human 50 occurrences, 50%', 'Known bot 30 occurrences, 30%'])
        ->and(errorPageTestVisible($html, '//ul[@aria-labelledby="hc-who-heading"]/li'))->toBe(['Signed-in visitor 20 20%', 'Likely human 50 50%', 'Known bot 30 30%'])
        ->and(errorPageTestXpath($html, '//ul[@aria-labelledby="hc-who-heading"]/li/span[@class="visually-hidden"]'))->toBe(['occurrences,', 'occurrences,', 'occurrences,'])
        ->and(errorPageTestAttr($html, '//dl[contains(@class, "hc-impact-cells")]/div', 'data-hc-impact'))->toBe(['occurrences', 'users', 'where'])
        // With visitor types recorded, the Signed-in users cell adds no anonymous count.
        ->and(errorPageTestXpath($html, '//*[@data-hc-impact="users"]//*[contains(@class, "hc-impact-sub")]'))->toBe([]);
});

it('gives each visitor class a flex share of the bar equal to its count', function() {
    $id = errorPageTestError(['count' => 7]);

    foreach (['user' => 1, 'likely-human' => 2, 'bot' => 3, 'possible-bot' => 1] as $verdict => $count) {
        Db::insert(ErrorTagRecord::tableName(), ['errorId' => $id, 'tagKey' => 'visitor', 'tagValue' => $verdict, 'count' => $count]);
    }

    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;

    // Growing from a zero basis by the count, the segments fill the bar exactly, with no rounding gap or overflow.
    expect(errorPageTestAttr($html, '//*[@data-hc-who-segment]', 'class'))->toBe([
        'hc-who-segment hc-who-segment--user',
        'hc-who-segment hc-who-segment--likely-human',
        'hc-who-segment hc-who-segment--bot',
        'hc-who-segment hc-who-segment--possible-bot',
    ])
        ->and(errorPageTestAttr($html, '//*[@data-hc-who-segment]', 'style'))->toBe(['flex: 1 1 0', 'flex: 2 1 0', 'flex: 3 1 0', 'flex: 1 1 0'])
        ->and(errorPageTestXpath($html, '//ul[@aria-labelledby="hc-who-heading"]/li'))->toBe(['Signed-in visitor 1 occurrence, 14%', 'Likely human 2 occurrences, 29%', 'Known bot 3 occurrences, 43%', 'Possible bot 1 occurrence, 14%']);
});

it('splits a web error recorded before visitors were classified into what is known and Not classified, and counts as typed whatever is not Not classified', function(array $tags, string $desc, array $legend) {
    $id = errorPageTestError();

    foreach ($tags as [$key, $value, $count]) {
        Db::insert(ErrorTagRecord::tableName(), ['errorId' => $id, 'tagKey' => $key, 'tagValue' => $value, 'count' => $count]);
    }

    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;

    expect(errorPageTestXpath($html, '//*[@data-hc-who]/h3'))->toBe(['Occurrence breakdown'])
        ->and(errorPageTestXpath($html, '//*[@data-hc-who-desc]'))->toBe([$desc])
        ->and(errorPageTestXpath($html, '//ul[@aria-labelledby="hc-who-heading"]/li'))->toBe($legend)
        ->and(array_sum(array_map('intval', errorPageTestXpath($html, '//ul[@aria-labelledby="hc-who-heading"]/li/strong'))))->toBe(120);
})->with([
    'no visitor tags' => [[], 'None of the 120 occurrences has a recorded visitor type, all time.', ['Not classified 120 occurrences, 100%']],
    'system only' => [[['visitor', 'system', 4]], '4 of 120 occurrences have a recorded visitor type, all time.', ['Console, queue or log 4 occurrences, 3%', 'Not classified 116 occurrences, 97%']],
    'console occurrences known only from the source tags' => [[['source', 'web', 100], ['source', 'console', 20]], '20 of 120 occurrences have a recorded visitor type, all time.', ['Console, queue or log 20 occurrences, 17%', 'Not classified 100 occurrences, 83%']],
]);

it('gives the historic error 165 shape console occurrences and Not classified, with every signed-in occurrence kept as signed in', function() {
    $id = errorPageTestError(['count' => 6, 'userCount' => 1, 'signedInCount' => 4, 'anonymousCount' => 0]);
    Db::delete(ErrorDayRecord::tableName(), ['errorId' => $id]);
    Db::insert(ErrorTagRecord::tableName(), ['errorId' => $id, 'tagKey' => 'source', 'tagValue' => 'web', 'count' => 4]);
    Db::insert(ErrorTagRecord::tableName(), ['errorId' => $id, 'tagKey' => 'source', 'tagValue' => 'console', 'count' => 2]);
    Db::insert(ErrorTagRecord::tableName(), ['errorId' => $id, 'tagKey' => 'visitor', 'tagValue' => 'system', 'count' => 2]);
    errorPageTestUserRow($id, 'error-165', 4, CarbonImmutable::now('UTC')->subDays(2));

    foreach ([20, 10] as $minutesAgo) {
        Db::insert(OccurrenceRecord::tableName(), [
            'errorId' => $id,
            'occurredAt' => Db::prepareDateForDb(CarbonImmutable::now('UTC')->subMinutes($minutesAgo)),
            'source' => 'console',
            'visitor' => 'system',
            'message' => 'The shelf collapsed',
            'frames' => '[]',
            'tags' => Json::encode(['source' => ['console'], 'visitor' => ['system']]),
        ]);
    }

    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;

    expect(errorPageTestXpath($html, '//ul[@aria-labelledby="hc-who-heading"]/li'))->toBe(['Console, queue or log 2 occurrences, 33%', 'Not classified 4 occurrences, 67%'])
        ->and(errorPageTestXpath($html, '//*[@data-hc-who-desc]'))->toBe(['2 of 6 occurrences have a recorded visitor type, all time.'])
        ->and(errorPageTestXpath($html, '//*[@data-hc-impact="users"]//*[contains(@class, "hc-impact-value")]'))->toBe(['1, go to Affected users'])
        ->and(errorPageTestXpath($html, '//*[@data-hc-impact-anonymous]'))->toBe([])
        ->and(errorPageTestXpath($html, '//*[@data-hc-users-subline]'))->toBe(['1 signed-in user, no anonymous web occurrences. Sorted by occurrences.'])
        ->and(errorPageTestXpath($html, '//table[@aria-labelledby="hc-users-heading"]//*[@data-hc-user-kept]'))->toBe(['None'])
        ->and(errorPageTestXpath($html, '//*[@data-hc-kept-note]'))->toBe(['6 recorded occurrences · , 2 retained diagnostic records. Aggregate figures include every recorded occurrence. Details are kept for the newest 2.'])
        ->and(Hiccup::getInstance()->getInbox()->getSummary($id)['users'])->toMatchArray(['count' => 1, 'signedIn' => 4, 'anonymous' => 0]);
});

it('says how many users\' details are kept when retention has let some go', function() {
    $users = array_map(fn(int $i) => [
        'userId' => 200 + $i,
        'deleted' => true,
        'name' => null,
        'email' => null,
        'thumbHtml' => null,
        'groups' => [],
        'plan' => null,
        'count' => 2,
        'lastMethod' => 'GET',
        'lastPath' => '/a',
        'lastSeen' => CarbonImmutable::now('UTC'),
    ], range(1, 3));

    $html = Craft::$app->getView()->renderTemplate('hiccup/_error/where-who', [
        'error' => ['id' => 7, 'count' => 20, 'userCount' => 5, 'anonymousCount' => 4],
        'breakdown' => [],
        'canViewUsers' => true,
        'users' => $users,
        'userRows' => 3,
        'showGroups' => false,
        'showPlan' => false,
    ], View::TEMPLATE_MODE_CP);

    expect(errorPageTestXpath($html, '//*[@data-hc-users-subline]'))->toBe(['5 signed-in users, 4 anonymous web occurrences. Sorted by occurrences.'])
        ->and(errorPageTestXpath($html, '//*[@data-hc-kept-note]'))->toBe(['Details are kept for 3 of 5 signed-in users.'])
        ->and(errorPageTestXpath($html, '//*[@data-hc-users-kept]'))->toBe(['Details are kept for 3 of 5 signed-in users.']);
});

it('notes on each Impact breakdown row how many of its occurrences still have details, when some are kept', function() {
    $id = errorPageTestError(['count' => 12]);
    $member = errorPageTestUserRow($id, 'kept-rows', 3, CarbonImmutable::now('UTC'));

    foreach ([['/library', $member->id], ['/library', null], ['/shop', null]] as $i => [$path, $userId]) {
        Db::insert(OccurrenceRecord::tableName(), [
            'errorId' => $id,
            'occurredAt' => Db::prepareDateForDb(CarbonImmutable::now('UTC')->subMinutes(10 + $i)),
            'source' => 'web',
            'userId' => $userId,
            'message' => 'The shelf collapsed',
            'url' => 'https://example.test' . $path,
            'frames' => '[]',
            'tags' => Json::encode(['source' => ['web'], 'path' => [$path]]),
        ]);
    }

    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;
    $rows = '//*[@data-hc-breakdown="path"]//li/a';

    // Each row shows a short count and says the full sentence to a screen reader; the sentence about retention is said once, for the whole section.
    expect(errorPageTestAttr($html, $rows . '//*[@data-hc-kept]', 'data-hc-kept'))->toBe(['2', '0'])
        ->and(errorPageTestVisible($html, $rows . '//*[@data-hc-kept]'))->toBe(['2 retained', 'None retained'])
        ->and(errorPageTestXpath($html, $rows . '//*[@data-hc-kept]/span[@class="visually-hidden"]'))->toBe([', details kept for 2 of 9', ', details no longer kept'])
        ->and(errorPageTestXpath($html, $rows . '[contains(@data-hc-filter-value, "/shop")]//*[@data-hc-kept]'))->toBe([])
        ->and(errorPageTestXpath($html, '//table[@aria-labelledby="hc-users-heading"]//*[@data-hc-kept]'))->toBe([])
        ->and(errorPageTestXpath($html, '//table[@aria-labelledby="hc-users-heading"]/thead//th'))->toContain('Details retained')
        ->and(errorPageTestXpath($html, '//table[@aria-labelledby="hc-users-heading"]//*[@data-hc-user-kept]'))->toBe(['1'])
        ->and(errorPageTestXpath($html, '//*[@data-hc-kept-note]'))->toBe(['12 recorded occurrences · , 3 retained diagnostic records. Aggregate figures include every recorded occurrence. Details are kept for the newest 3.'])
        ->and(errorPageTestVisible($html, '//*[@data-hc-kept-note]'))->toBe(['12 recorded occurrences · 3 retained diagnostic records. Aggregate figures include every recorded occurrence. Details are kept for the newest 3.']);
});

it('leaves the Details retained column out while every occurrence is kept', function() {
    $id = errorPageTestError(['count' => 1]);
    errorPageTestUserRow($id, 'all-kept', 1, CarbonImmutable::now('UTC'));
    occurrencesTestOccurrence($id, 1);
    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;

    expect(errorPageTestXpath($html, '//table[@aria-labelledby="hc-users-heading"]/thead//th'))->not->toContain('Details retained')
        ->and(errorPageTestXpath($html, '//*[@data-hc-kept-note]'))->toBe([]);
});

it('leaves out the visitor type bar for a console error', function() {
    $id = errorPageTestError(['source' => 'console', 'statusCode' => null]);
    Db::insert(ErrorTagRecord::tableName(), ['errorId' => $id, 'tagKey' => 'visitor', 'tagValue' => 'system', 'count' => 4]);
    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;

    expect(errorPageTestXpath($html, '//*[@data-hc-who]'))->toBe([])
        ->and($html)->not->toContain('Occurrences by visitor type');
});

it('gives a console error no visitor type bar and no Signed-in users cell, even with visitor counts', function() {
    $id = errorPageTestError(['source' => 'console', 'statusCode' => null, 'userCount' => 2]);
    Db::insert(ErrorTagRecord::tableName(), ['errorId' => $id, 'tagKey' => 'visitor', 'tagValue' => 'user', 'count' => 4]);
    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;

    expect(errorPageTestXpath($html, '//*[@data-hc-who]'))->toBe([])
        ->and(errorPageTestXpath($html, '//*[@data-hc-impact="users"]'))->toBe([])
        ->and(errorPageTestAttr($html, '//dl[contains(@class, "hc-impact-cells")]/div', 'data-hc-impact'))->toBe(['occurrences', 'source']);
});

it('colours the visitor classes from Craft\'s blues, outlines possible bots at 3:1, and borders every segment in forced colours', function() {
    $css = (string)file_get_contents(dirname(__DIR__, 2) . '/src/assets/dist/css/cp.css');
    $forced = errorPageTestForcedBlock('.hc-who-segment');

    expect($css)->toMatch('/\.hc-who-bar \{[^}]*height: 8px;/')
        ->and($css)->toMatch('/\.hc-who-segment--user \{\s*background: var\(--blue-700\);/')
        ->and($css)->toMatch('/\.hc-who-segment--likely-human \{\s*background: var\(--blue-500\);/')
        ->and($css)->toMatch('/\.hc-who-segment--bot \{\s*background: var\(--blue-300\);/')
        ->and($css)->toMatch('/\.hc-who-segment--possible-bot \{\s*background: var\(--blue-100\);\s*box-shadow: inset 0 0 0 1px var\(--blue-500\);/')
        ->and($forced)->toMatch('/\.hc-who-segment,\s*\.hc-who-swatch \{\s*border: 1px solid CanvasText;/');
});

it('hides the bots cell and visitor table for a console error', function() {
    $id = errorPageTestError(['source' => 'console', 'statusCode' => null]);
    Db::insert(ErrorTagRecord::tableName(), ['errorId' => $id, 'tagKey' => 'visitor', 'tagValue' => 'system', 'count' => 4]);
    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;

    expect(errorPageTestXpath($html, '//*[@data-hc-impact="bots"]'))->toBe([])
        ->and(errorPageTestXpath($html, '//*[@data-hc-breakdown="visitor"]'))->toBe([])
        ->and($html)->not->toContain('hc-chart-bar--people');
});

it('links breakdown rows to tag filters but not the (other) row', function() {
    $id = errorPageTestError();

    foreach ([['main', 6], ['(other)', 2]] as [$value, $count]) {
        Db::insert(ErrorTagRecord::tableName(), ['errorId' => $id, 'tagKey' => 'site', 'tagValue' => $value, 'count' => $count]);
    }

    Db::insert(ErrorTagRecord::tableName(), ['errorId' => $id, 'tagKey' => 'action', 'tagValue' => 'a=b/c d', 'count' => 1]);
    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;
    $siteLinks = errorPageTestXpath($html, '//*[@data-hc-breakdown="site"]//a/@href');
    $actionLinks = errorPageTestXpath($html, '//*[@data-hc-breakdown="action"]//a/@href');
    $other = '//*[@data-hc-breakdown="site"]//li[2]';

    expect($siteLinks)->toHaveCount(1)
        ->and(urldecode($siteLinks[0]))->toEndWith('/hiccup/errors/' . $id . '?occurrences=tag:site=main#hc-occurrence')
        ->and(errorPageTestXpath($html, $other . '/*[contains(@class, "hc-rank-row")]//*[contains(@class, "hc-rank-label")]'))->toBe(['Other values'])
        ->and(errorPageTestVisible($html, $other . '//*[contains(@class, "hc-rank-count")]'))->toBe(['2'])
        ->and(errorPageTestVisible($html, $other . '//*[contains(@class, "hc-rank-share")]'))->toBe(['2%'])
        ->and(errorPageTestXpath($html, $other . '/div[contains(@class, "hc-rank-row")]/span[@class="hc-rank-track"]'))->toHaveCount(1)
        ->and(errorPageTestName($html, $other . '/*[contains(@class, "hc-rank-row")]'))->toBe(['Other values: 2 occurrences, 2% of all occurrences'])
        ->and(errorPageTestXpath($html, $other . '//a'))->toBe([])
        ->and(urldecode(str_replace('+', '%20', $actionLinks[0] ?? '')))->toEndWith('?occurrences=tag:action=a=b/c d#hc-occurrence');
});

it('lists third-party tag keys and form tags in where and who', function() {
    $id = errorPageTestError();

    foreach ([['action', 'contact-form/send'], ['vendor-x', 'blue'], ['site', 'default']] as [$key, $value]) {
        Db::insert(ErrorTagRecord::tableName(), ['errorId' => $id, 'tagKey' => $key, 'tagValue' => $value, 'count' => 2]);
    }

    $this->actingAs($this->viewer);

    $headings = errorPageTestXpath($this->get('admin/hiccup/errors/' . $id)->assertOk()->content, '//div[contains(@class, "hc-breakdown-group")]/div[@class="hc-breakdown-head"]/h3');

    expect($headings)->toBe(['Pages', 'Sites', 'Form actions', 'vendor-x']);
});

it('marks breakdown rows past the top five for Show all, and shows every row until JS folds them', function() {
    $id = errorPageTestError();

    foreach (range(1, 7) as $i) {
        Db::insert(ErrorTagRecord::tableName(), ['errorId' => $id, 'tagKey' => 'site', 'tagValue' => 'Site ' . $i, 'count' => 10 - $i]);
    }

    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;
    $group = '//*[@data-hc-breakdown="site"]';
    $listId = errorPageTestAttr($html, $group . '/ul', 'id')[0] ?? '';

    // The "No site recorded" row stays in view after folding, so it is not marked.
    expect(errorPageTestXpath($html, $group . '//li[not(@data-hc-rows-more)][not(@data-hc-missing)]'))->toHaveCount(5)
        ->and(errorPageTestXpath($html, $group . '//li[@data-hc-rows-more]'))->toHaveCount(2)
        ->and(errorPageTestXpath($html, $group . '//li[@data-hc-missing][@data-hc-rows-more]'))->toBe([])
        ->and(errorPageTestXpath($html, $group . '//li[@hidden]'))->toBe([])
        ->and(errorPageTestXpath($html, $group . '//li[@data-hc-rows-more][1]//*[contains(@class, "hc-rank-label")]'))->toBe(['Site 6'])
        ->and($listId)->toStartWith('hc-breakdown-list-')
        ->and(errorPageTestXpath($html, $group . '//button[@data-hc-rows-toggle]'))->toBe(['Show all 7'])
        ->and(errorPageTestAttr($html, $group . '//button[@data-hc-rows-toggle]', 'aria-controls'))->toBe([$listId])
        ->and(errorPageTestAttr($html, $group . '//button[@data-hc-rows-toggle]', 'aria-expanded'))->toBe(['false'])
        ->and(errorPageTestAttr($html, $group . '//button[@data-hc-rows-toggle]', 'hidden'))->toBe(['']);
});

it('offers Show all only when a breakdown has more than five rows', function(int $values, int $buttons, int $more) {
    $id = errorPageTestError();

    foreach (range(1, $values) as $i) {
        Db::insert(ErrorTagRecord::tableName(), ['errorId' => $id, 'tagKey' => 'plan', 'tagValue' => 'Plan ' . $i, 'count' => 10 - $i]);
    }

    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;

    expect(errorPageTestXpath($html, '//*[@data-hc-breakdown="plan"]//li[not(@data-hc-missing)]'))->toHaveCount($values)
        ->and(errorPageTestXpath($html, '//*[@data-hc-breakdown="plan"]//button[@data-hc-rows-toggle]'))->toHaveCount($buttons)
        ->and(errorPageTestXpath($html, '//*[@data-hc-breakdown="plan"]//li[@data-hc-rows-more]'))->toHaveCount($more);
})->with([
    'five rows' => [5, 0, 0],
    'six rows' => [6, 1, 1],
]);

it('folds only the marked rows in JS and shows a toggle that was hidden for no-JS readers', function() {
    $js = (string)file_get_contents(dirname(__DIR__, 2) . '/src/assets/dist/js/trace.js');

    expect($js)->toContain("target.querySelectorAll('[data-hc-rows-more]')")
        ->and($js)->toMatch('/if \(button\.hidden\) \{\s*fold\(false\);\s*button\.hidden = false;\s*\}/');
});

it('labels the impact numbers without an all-time or since-first-seen suffix, whatever the error\'s age', function(int $daysAgo) {
    $id = errorPageTestError(['firstSeen' => Db::prepareDateForDb(CarbonImmutable::now('UTC')->subDays($daysAgo))]);
    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;
    $cells = implode(' ', errorPageTestXpath($html, '//dl[contains(@class, "hc-impact-cells")]'));

    expect(errorPageTestXpath($html, '//*[@data-hc-impact="occurrences"]//*[contains(@class, "hc-impact-value")]'))->toBe(['120'])
        ->and(errorPageTestXpath($html, '//dl[contains(@class, "hc-impact-cells")]//*[contains(@class, "hc-impact-unit")]'))->toBe([])
        ->and($cells)->not->toContain('all time')
        ->and($cells)->not->toContain('since first seen')
        ->and($cells)->not->toContain('in the last 30 days')
        ->and($cells)->not->toContain('front end and control panel');
})->with([
    'older than 30 days' => [40],
    'two days old' => [2],
]);

it('says how many anonymous web occurrences there were only when no visitor type was recorded', function(int $anonymous, array $users) {
    $id = errorPageTestError(['anonymousCount' => $anonymous]);
    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;

    expect(errorPageTestXpath($html, '//*[@data-hc-impact="users"]//*[contains(@class, "hc-impact-sub")]'))->toBe($users);
})->with([
    'none' => [0, []],
    'one' => [1, ['plus 1 anonymous web occurrence']],
    'three' => [3, ['plus 3 anonymous web occurrences']],
]);

it('shows one Source card in place of signed-in users and where for console and queue errors', function(string $source, array $context, string $value, array $sub) {
    $id = errorPageTestError([
        'source' => $source,
        'statusCode' => null,
        'lastContext' => errorPageTestContext(['requestType' => $source, 'browser' => null, 'os' => null, ...$context]),
    ]);
    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;

    expect(errorPageTestAttr($html, '//dl[contains(@class, "hc-impact-cells")]/div', 'data-hc-impact'))->toBe(['occurrences', 'source'])
        ->and(errorPageTestXpath($html, '//*[@data-hc-impact="source"]/dt'))->toBe(['Source'])
        ->and(errorPageTestXpath($html, '//*[@data-hc-impact="source"]//*[contains(@class, "hc-impact-value")]'))->toBe([$value])
        ->and(errorPageTestXpath($html, '//*[@data-hc-impact="source"]//*[@data-hc-impact-source]'))->toBe($sub)
        ->and(errorPageTestAttr($html, '//*[@data-hc-impact="source"]//*[@data-hc-impact-source]', 'class'))->toBe($sub === [] ? [] : ['hc-impact-sub hc-location'])
        ->and(implode(' ', errorPageTestXpath($html, '//section[contains(@class, "hc-impact")]')))->not->toContain('--section=news')
        ->and($html)->not->toContain('No pages recorded')
        ->and($html)->not->toContain('anonymous web occurrence');
})->with([
    'command, route only' => ['console', ['command' => ['route' => 'resave/entries', 'arguments' => ['--section=news', '--email=<b>']]], 'Console command', ['resave/entries']],
    'command not recorded' => ['console', [], 'Console command', []],
    'job class' => ['queue', ['job' => ['class' => 'craft\\queue\\jobs\\ResaveElements', 'description' => 'Resaving <entries>', 'attempt' => 1]], 'Queue job', ['craft\\queue\\jobs\\ResaveElements']],
    'job class without a description' => ['queue', ['job' => ['class' => 'craft\\queue\\jobs\\ResaveElements', 'attempt' => 1]], 'Queue job', ['craft\\queue\\jobs\\ResaveElements']],
    'job not recorded' => ['queue', [], 'Queue job', []],
]);

it('keeps the signed-in users and where cards for a web error, with no bots cell', function() {
    $id = errorPageTestError();
    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;

    expect(errorPageTestAttr($html, '//dl[contains(@class, "hc-impact-cells")]/div', 'data-hc-impact'))->toBe(['occurrences', 'users', 'where'])
        ->and($html)->not->toContain('From bots');
});

it('keeps breakdown paths on one line with the full path in the title, and lets the users table\'s paths break only after a slash, escaped', function() {
    $id = errorPageTestError(['userCount' => 1]);
    $now = CarbonImmutable::now('UTC');
    Db::insert(ErrorTagRecord::tableName(), ['errorId' => $id, 'tagKey' => 'path', 'tagValue' => '/team/a<b>&c', 'count' => 50]);
    Db::insert(ErrorTagRecord::tableName(), ['errorId' => $id, 'tagKey' => 'form-page', 'tagValue' => '/contact/thanks', 'count' => 2]);

    $member = new User();
    $member->username = 'error-page-path-' . StringHelper::randomString(8);
    $member->email = $member->username . '@example.test';
    expect(Craft::$app->getElements()->saveElement($member))->toBeTrue();

    Db::insert(ErrorUserRecord::tableName(), [
        'errorId' => $id,
        'userId' => $member->id,
        'count' => 2,
        'firstSeen' => Db::prepareDateForDb($now),
        'lastSeen' => Db::prepareDateForDb($now),
        'lastMethod' => 'GET',
        'lastUrl' => 'https://example.test/team/settings?tab=1',
    ]);

    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;
    $part = fn(string $text) => '<span class="hc-path-part">' . $text . '</span>';

    $label = '//*[@data-hc-breakdown="path"]//li[1]//*[contains(@class, "hc-rank-label")]';

    expect($html)->toContain('<span class="hc-rank-label hc-rank-label--path" title="/team/a&lt;b&gt;&amp;c" dir="ltr">/team/a&lt;b&gt;&amp;c</span>')
        ->and($html)->toContain('<span class="hc-rank-label hc-rank-label--path" title="/contact/thanks" dir="ltr">/contact/thanks</span>')
        ->and($html)->toContain('<span dir="ltr">GET ' . $part('/team/') . '<wbr>' . $part('settings') . '</span></td>')
        ->and($html)->not->toContain('a<b>&c')
        ->and(errorPageTestXpath($html, '//div[contains(@class, "hc-breakdown")]//*[contains(@class, "hc-path-part")]'))->toBe([])
        ->and(errorPageTestXpath($html, $label))->toBe(['/team/a<b>&c'])
        ->and(errorPageTestAttr($html, $label, 'title'))->toBe(['/team/a<b>&c'])
        ->and(errorPageTestName($html, '//*[@data-hc-breakdown="path"]//li[1]/a'))->toBe(['/team/a<b>&c: 50 occurrences, 42% of all occurrences'])
        ->and(errorPageTestXpath($html, '//table[@aria-labelledby="hc-users-heading"]/tbody/tr[1]/td[contains(@class, "hc-path")]'))->toBe(['GET /team/settings']);
});

it('shows each affected user\'s last seen in the shared list form, with the exact time held in the time element, and no zone in the header', function() {
    $id = errorPageTestError(['userCount' => 1]);
    $lastSeen = CarbonImmutable::create(2026, 12, 11, 20, 26, 47, 'UTC');

    $member = new User();
    $member->username = 'error-page-seen-' . StringHelper::randomString(8);
    $member->email = $member->username . '@example.test';
    expect(Craft::$app->getElements()->saveElement($member))->toBeTrue();

    Db::insert(ErrorUserRecord::tableName(), [
        'errorId' => $id,
        'userId' => $member->id,
        'count' => 2,
        'firstSeen' => Db::prepareDateForDb($lastSeen),
        'lastSeen' => Db::prepareDateForDb($lastSeen),
        'lastMethod' => 'GET',
    ]);

    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;
    $cell = '//table[@aria-labelledby="hc-users-heading"]/tbody/tr[1]/td[last()]';

    expect(errorPageTestXpath($html, '//table[@aria-labelledby="hc-users-heading"]/thead//th[last()]'))->toBe(['Last seen'])
        ->and(errorPageTestXpath($html, $cell . '/time/text()'))->toBe([ucfirst(TimeLabel::relative($lastSeen))])
        ->and(errorPageTestXpath($html, $cell . '/time/span[@class="visually-hidden"]'))->toBe(['(' . TimeLabel::exact($lastSeen) . ')'])
        ->and(errorPageTestXpath($html, $cell . '/time[@title]'))->toBe([])
        ->and((new DateTimeImmutable(errorPageTestAttr($html, $cell . '/time', 'datetime')[0] ?? 'now'))->getTimestamp())->toBe($lastSeen->getTimestamp());
});

it('leaves the Group and Plan columns out of the affected users table when no row has one', function(?string $groups, ?string $plan, array $headings, int $cells) {
    $id = errorPageTestError(['userCount' => 1]);
    $now = Db::prepareDateForDb(CarbonImmutable::now('UTC'));

    $member = new User();
    $member->username = 'error-page-cols-' . StringHelper::randomString(8);
    $member->email = $member->username . '@example.test';
    expect(Craft::$app->getElements()->saveElement($member))->toBeTrue();

    Db::insert(ErrorUserRecord::tableName(), [
        'errorId' => $id,
        'userId' => $member->id,
        'count' => 2,
        'firstSeen' => $now,
        'lastSeen' => $now,
        'lastMethod' => 'GET',
        'groupHandles' => $groups,
        'plan' => $plan,
    ]);

    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;
    $table = '//table[@aria-labelledby="hc-users-heading"]';

    expect(array_map(fn(string $text) => explode(' (', $text)[0], errorPageTestXpath($html, $table . '/thead//th')))->toBe($headings)
        ->and(errorPageTestXpath($html, $table . '/tbody/tr[1]/*'))->toHaveCount($cells);
})->with([
    'neither' => ['[]', null, ['User', 'Occurrences', 'Last page', 'Last seen'], 4],
    'group only' => ['["members"]', null, ['User', 'Group', 'Occurrences', 'Last page', 'Last seen'], 5],
    'plan only' => [null, 'Gold', ['User', 'Plan', 'Occurrences', 'Last page', 'Last seen'], 5],
    'both' => ['["members"]', 'Gold', ['User', 'Group', 'Plan', 'Occurrences', 'Last page', 'Last seen'], 6],
]);

it('lets an affected user\'s email break only before the @, escaped', function() {
    $id = errorPageTestError(['userCount' => 1]);
    $now = Db::prepareDateForDb(CarbonImmutable::now('UTC'));

    $member = new User();
    $member->username = 'error-page-mail-' . StringHelper::randomString(8);
    $member->email = 'o\'brien&sons-' . strtolower(StringHelper::randomString(6)) . '@example.test';
    expect(Craft::$app->getElements()->saveElement($member))->toBeTrue();

    Db::insert(ErrorUserRecord::tableName(), [
        'errorId' => $id,
        'userId' => $member->id,
        'count' => 2,
        'firstSeen' => $now,
        'lastSeen' => $now,
        'lastMethod' => 'GET',
    ]);

    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;
    [$local, $domain] = explode('@', $member->email);

    expect($html)->toContain('<span class="hc-email-part">' . htmlspecialchars($local, ENT_QUOTES) . '</span><wbr><span class="hc-email-part">@' . $domain . '</span>')
        ->and($html)->toContain('o&#039;brien&amp;sons-')
        ->and($html)->not->toContain('o\'brien&sons-')
        ->and(errorPageTestXpath($html, '//table[@aria-labelledby="hc-users-heading"]/tbody/tr[1]/th//div[contains(@class, "light")]'))->toBe([$member->email]);
});

it('splits an email on its last @ only, and leaves an address with no @ whole', function(string $address, string $expected) {
    $html = Craft::$app->getView()->renderString(
        "{% import 'hiccup/_partials/email' as email %}{{ email.wrap(address) }}",
        ['address' => $address],
        View::TEMPLATE_MODE_CP,
        escapeHtml: true,
    );

    expect($html)->toBe($expected);
})->with([
    'one @' => ['a.b@example.test', '<span class="hc-email-part">a.b</span><wbr><span class="hc-email-part">@example.test</span>'],
    'several @' => ['"a@b"@example.test', '<span class="hc-email-part">&quot;a@b&quot;</span><wbr><span class="hc-email-part">@example.test</span>'],
    'no @' => ['<not an address> & co', '&lt;not an address&gt; &amp; co'],
    'trailing @' => ['someone@', '<span class="hc-email-part">someone</span><wbr><span class="hc-email-part">@</span>'],
]);

it('keeps the Group or Plan column when only a later row has a value', function(string $column) {
    $id = errorPageTestError(['userCount' => 2]);
    $now = Db::prepareDateForDb(CarbonImmutable::now('UTC'));

    foreach ([5, 1] as $i => $count) {
        $member = new User();
        $member->username = 'error-page-later-' . $i . '-' . StringHelper::randomString(8);
        $member->email = $member->username . '@example.test';
        expect(Craft::$app->getElements()->saveElement($member))->toBeTrue();

        Db::insert(ErrorUserRecord::tableName(), [
            'errorId' => $id,
            'userId' => $member->id,
            'count' => $count,
            'firstSeen' => $now,
            'lastSeen' => $now,
            'lastMethod' => 'GET',
            'groupHandles' => $column === 'Group' && $i === 1 ? '["latergroup"]' : '[]',
            'plan' => $column === 'Plan' && $i === 1 ? 'Gold' : null,
        ]);
    }

    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;
    $table = '//table[@aria-labelledby="hc-users-heading"]';
    $value = $column === 'Group' ? 'latergroup' : 'Gold';

    expect(errorPageTestXpath($html, $table . '/thead//th[2]'))->toBe([$column])
        ->and(errorPageTestXpath($html, $table . '/tbody/tr[1]/td[1]'))->toBe([''])
        ->and(errorPageTestXpath($html, $table . '/tbody/tr[2]/td[1]'))->toBe([$value])
        ->and(errorPageTestXpath($html, $table . '/tbody/tr[1]/*'))->toHaveCount(5)
        ->and(errorPageTestXpath($html, $table . '/tbody/tr[2]/*'))->toHaveCount(5);
})->with(['Group', 'Plan']);

it('ships the Where and who container rules: two columns of lists, one below 44rem', function() {
    $css = (string)file_get_contents(dirname(__DIR__, 2) . '/src/assets/dist/css/cp.css');

    expect($css)->toContain('container: hc-where-who / inline-size;')
        ->and($css)->toMatch('/\.hc-breakdown \{\s*display: grid;\s*grid-template-columns: repeat\(2, minmax\(0, 1fr\)\);/')
        ->and($css)->toMatch('/@container hc-where-who \(width < 44rem\) \{\s*\.hc-breakdown \{\s*grid-template-columns: minmax\(0, 1fr\);/')
        ->and($css)->toMatch('/\.hc-rank-label \{[^}]*overflow: hidden;\s*text-overflow: ellipsis;\s*white-space: nowrap;/')
        ->and($css)->not->toContain('.hc-rank-bar')
        ->and($css)->not->toContain('.hc-bar ')
        ->and($css)->not->toContain('--hc-share');
});

it('draws Where and who as plain sections split by hairlines, with no boxes and no equal-height cells', function() {
    $css = (string)file_get_contents(dirname(__DIR__, 2) . '/src/assets/dist/css/cp.css');
    preg_match('/\n\.hc-breakdown-group \{([^}]*)\}/', $css, $group);
    preg_match('/\n\.hc-breakdown-head \{([^}]*)\}/', $css, $head);
    preg_match('/\n\.hc-breakdown \{([^}]*)\}/', $css, $grid);

    expect($group[1] ?? null)->not->toBeNull()
        ->and($group[1])->not->toContain('border:')
        ->and($group[1])->not->toContain('border-radius')
        ->and($group[1])->not->toContain('background')
        ->and($group[1])->not->toContain('height')
        ->and($head[1] ?? '')->not->toContain('background')
        ->and($head[1] ?? '')->not->toContain('border')
        // Each list in the grid takes its own height; stretching would pad the shorter one in a row.
        ->and($grid[1] ?? '')->toContain('align-items: start;')
        ->and($css)->toMatch('/\.hc-ww-section \{[^}]*border-top: 1px solid var\(--hairline-color\);/')
        ->and($css)->toMatch('/\.hc-breakdown > \.hc-breakdown-group:nth-child\(n \+ 3\) \{[^}]*border-top: 1px solid var\(--hairline-color\);/')
        ->and($css)->not->toContain('.hc-breakdown-total');
});

it('lays each row out as label, a 110px track, count and share, in shared grid columns with tabular numbers', function() {
    $css = (string)file_get_contents(dirname(__DIR__, 2) . '/src/assets/dist/css/cp.css');

    // The count column is at least 6ch in every list, room for five tabular digits and a separator, and the list stops at a reading measure.
    expect($css)->toMatch('/\.hc-rank-list \{\s*display: grid;\s*grid-template-columns: minmax\(0, 1fr\) var\(--hc-rank-bar, 110px\) minmax\(var\(--hc-rank-count, 6ch\), auto\) auto;\s*column-gap: 8px;\s*max-width: var\(--hc-rank-measure, 40rem\);/')
        ->and($css)->toMatch('/\.hc-rank-list > li \{\s*display: grid;\s*grid-column: 1 \/ -1;\s*grid-template-columns: subgrid;/')
        ->and($css)->toMatch('/\.hc-rank-row \{\s*display: grid;\s*grid-column: 1 \/ -1;\s*grid-template-columns: subgrid;\s*align-items: center;/')
        ->and($css)->toMatch('/\.hc-rank-list \{[^}]*font-variant-numeric: tabular-nums;/')
        ->and($css)->toMatch('/\.hc-rank-track \{[^}]*height: 6px;[^}]*border-radius: 3px;\s*background: var\(--gray-100\);/')
        ->and($css)->toMatch('/\.hc-rank-fill \{[^}]*background: var\(--blue-600\);/')
        ->and($css)->toMatch('/\.hc-rank-count \{\s*text-align: end;/')
        ->and($css)->toMatch('/\.hc-rank-share \{[^}]*color: var\(--gray-550\);/')
        ->and($css)->toMatch('/@container hc-where-who \(width < 24rem\) \{\s*\.hc-rank-list \{\s*--hc-rank-bar: 48px;/')
        // The label is link-coloured, underlined on hover, and ringed on keyboard focus.
        ->and($css)->toMatch('/a\.hc-rank-row \.hc-rank-label,\s*\.hc-compact-link \{\s*color: var\(--link-color\);/')
        ->and($css)->toMatch('/a\.hc-rank-row:hover \.hc-rank-label,\s*\.hc-compact-link:hover \.hc-compact-value \{\s*text-decoration: underline;/')
        ->and($css)->toMatch('/a\.hc-rank-row:focus-visible,\s*\.hc-compact-link:focus-visible \{\s*box-shadow: var\(--focus-ring-inner\);\s*outline: 2px solid transparent;\s*outline-offset: -2px;/');
});

it('draws one focus ring per control, Craft\'s inner ring, with no outline on top of Craft\'s own', function() {
    $css = (string)file_get_contents(dirname(__DIR__, 2) . '/src/assets/dist/css/cp.css');

    // Craft rings every :focus-visible with a box shadow, so a coloured outline on the same element draws a second ring.
    // The inbox row's ring is Craft's inner ring drawn on its cells, with a transparent outline for forced colours.
    preg_match_all('/([^{}\/]*:focus-visible[^{]*)\{[^}]*outline: 2px solid var\(/', $css, $outlined);

    expect($outlined[1])->toBe([])
        ->and($css)->toMatch('/\.hc-trace-frame:focus-visible,\s*\.hc-trace-toggle:focus-visible \{\s*box-shadow: var\(--focus-ring-inner\);\s*outline: 2px solid transparent;/')
        ->and($css)->toMatch('/\.hc-trace-frame\[aria-selected=\'true\'\]:focus-visible \{\s*box-shadow: var\(--focus-ring-inner\), inset 3px 0 0 var\(--link-color\);/')
        ->and($css)->toMatch('/\.hc-disclosure-toggle:focus-visible \{\s*box-shadow: var\(--focus-ring-inner\);\s*outline: 2px solid transparent;/')
        ->and($css)->toMatch('/\.hc-inbox-table tbody tr:has\(\.hc-row-link:focus-visible\) \{[^}]*outline: 2px solid transparent;/')
        ->and($css)->toMatch('/\.hc-inbox-table \.hc-row-link:focus-visible \{\s*box-shadow: none;\s*outline: none;/');
});

it('marks the filtering row with a blue fill and an inset edge on its start side, kept in forced colours', function() {
    $css = (string)file_get_contents(dirname(__DIR__, 2) . '/src/assets/dist/css/cp.css');
    $forced = errorPageTestForcedBlock('.hc-filtering');

    expect($css)->toMatch('/a\.hc-rank-row\.hc-filtering,\s*\.hc-compact-link\.hc-filtering,\s*tr\.hc-filtering > th,\s*tr\.hc-filtering > td \{\s*position: relative;\s*background-color: var\(--blue-050\);/')
        ->and($css)->toMatch('/a\.hc-rank-row\.hc-filtering::before,\s*\.hc-compact-link\.hc-filtering::before,\s*tr\.hc-filtering > th::before \{[^}]*inset-inline-start: 0;[^}]*width: 3px;[^}]*background: var\(--blue-600\);/')
        ->and($css)->toMatch('/\.hc-rank-filtering \{[^}]*color: var\(--blue-700\);/')
        ->and($forced)->toMatch('/\.hc-filtering::before[^{]*\{\s*forced-color-adjust: none;\s*background: Highlight;/');
});

it('ships one fixed chart palette as custom properties that the chart and legend use', function() {
    $css = (string)file_get_contents(dirname(__DIR__, 2) . '/src/assets/dist/css/cp.css');

    expect($css)->toMatch('/:root \{\s*--hc-series-people: var\(--blue-600\);\s*--hc-series-bots: var\(--blue-300\);\s*--hc-series-total: var\(--gray-500\);\s*--hc-series-unclassified: repeating-linear-gradient\(135deg, var\(--gray-400\) 0 2px, var\(--gray-200\) 2px 4px\);\s*--hc-chart-height: 96px;\s*--hc-chart-gridline: var\(--gray-100\);\s*--hc-chart-bar-max: 24px;\s*--hc-code-font:/')
        ->and($css)->not->toContain('--hc-series-bots-pattern')
        ->and($css)->toMatch('/\.hc-chart-bar--people \{\s*background: var\(--hc-series-people\);/')
        ->and($css)->toMatch('/\.hc-chart-bar--bots \{\s*background: var\(--hc-series-bots\);/')
        ->and($css)->toMatch('/\.hc-chart-bar--total,\s*\.hc-chart-bar--system \{\s*background: var\(--hc-series-total\);/')
        ->and($css)->toMatch('/\.hc-chart-bar--unclassified \{\s*background: var\(--hc-series-unclassified\);/')
        ->and($css)->toMatch('/\.hc-chart-swatch--people \{\s*background: var\(--hc-series-people\);/')
        ->and($css)->toMatch('/\.hc-chart-swatch--bots \{\s*background: var\(--hc-series-bots\);/')
        ->and($css)->toMatch('/\.hc-chart-swatch--total,\s*\.hc-chart-swatch--system \{\s*background: var\(--hc-series-total\);/')
        ->and($css)->toMatch('/\.hc-chart-swatch--unclassified \{\s*background: var\(--hc-series-unclassified\);/')
        ->and($css)->not->toContain('unsplit')
        ->and(substr_count($css, 'repeating-linear-gradient'))->toBe(1);
});

it('draws slim bars with rounded tops, a see-through seam, faint gridlines and dot swatches', function() {
    $css = (string)file_get_contents(dirname(__DIR__, 2) . '/src/assets/dist/css/cp.css');

    expect($css)->toMatch('/\.hc-chart \{[^}]*gap: clamp\(1px, calc\(100% \/ var\(--hc-chart-cols, 30\) \* 0\.3\), 5px\);\s*height: var\(--hc-chart-height\);/')
        ->and($css)->toMatch('/\.hc-chart-bar \{[^}]*width: 100%;\s*max-width: var\(--hc-chart-bar-max\);/')
        ->and($css)->toMatch('/\.hc-chart-col > \.hc-chart-bar:first-child \{\s*border-start-start-radius: 3px;\s*border-start-end-radius: 3px;/')
        ->and($css)->toMatch('/\.hc-chart-bar \+ \.hc-chart-bar \{\s*min-height: 4px;\s*border-top: 2px solid transparent;\s*background-clip: padding-box;/')
        ->and($css)->toMatch('/\.hc-chart-gridline \{[^}]*border-top: 1px dashed var\(--hc-chart-gridline\);/')
        ->and($css)->toMatch('/\.hc-chart-tick \{[^}]*color: var\(--gray-500\);/')
        ->and($css)->toMatch('/\.hc-chart-plot \{[^}]*font-size: 11px;/')
        ->and($css)->toMatch('/\.hc-chart-col--empty::before \{[^}]*height: 2px;[^}]*background: var\(--gray-200\);/')
        ->and($css)->toMatch('/\.hc-chart-swatch \{[^}]*border-radius: 50%;/')
        ->and($css)->toMatch('/\.hc-chart-figure--compact \.hc-chart-legend strong \{[^}]*font-weight: 600;/')
        ->and($css)->toMatch('/@container \(max-width: 30rem\) \{\s*\.hc-chart-axis-label--mid \{\s*display: none;/');
});

it('keeps the chart bars and the gridlines visible in forced colours', function() {
    $forced = errorPageTestForcedBlock('.hc-chart-bar,');

    expect($forced)->toMatch('/\.hc-chart-bar,\s*\.hc-chart-swatch,\s*\.hc-chart-gridline,\s*\.hc-chart-col--empty::before \{\s*forced-color-adjust: none;/')
        ->and($forced)->toMatch('/\.hc-chart-tick \{\s*forced-color-adjust: auto;/')
        ->and($forced)->toMatch('/\.hc-chart-bar--people,\s*\.hc-chart-bar--total,\s*\.hc-chart-swatch--people \{\s*background: CanvasText;/')
        ->and($forced)->toMatch('/\.hc-chart-bar--bots,\s*\.hc-chart-swatch--bots \{\s*background: Canvas;\s*outline: 1px solid CanvasText;\s*outline-offset: -1px;/')
        ->and($forced)->toMatch('/\.hc-chart--split \.hc-chart-bar--total,\s*\.hc-chart-bar--system,\s*\.hc-chart-swatch--total,\s*\.hc-chart-swatch--system \{\s*background: Canvas;\s*outline: 1px dashed GrayText;\s*outline-offset: -1px;\s*\}/')
        ->and($forced)->toMatch('/\.hc-chart-bar--unclassified,\s*\.hc-chart-swatch--unclassified \{\s*background: Canvas;\s*outline: 1px dotted GrayText;\s*outline-offset: -1px;\s*\}/')
        ->and($forced)->toMatch('/\.hc-chart-gridline \{\s*border-top-color: GrayText;/');
});

it('keeps the Where and who share bars visible in forced colours, the missing row\'s bar included', function() {
    $forced = errorPageTestForcedBlock('.hc-rank-track');

    // The rule is at least as specific as `.hc-rank-row--missing .hc-rank-fill`, which comes before it.
    expect($forced)->toMatch('/\.hc-rank-track \{\s*border: 1px solid CanvasText;\s*\}/')
        ->and($forced)->toMatch('/\n\s*\.hc-rank-row \.hc-rank-fill \{\s*forced-color-adjust: none;\s*background: CanvasText;\s*\}/');
});

it('sets code in Craft’s code font stack through its own custom property', function() {
    $css = (string)file_get_contents(dirname(__DIR__, 2) . '/src/assets/dist/css/cp.css');

    expect($css)->toContain('--hc-code-font: SFMono-Regular, Consolas, "Liberation Mono", Menlo, Courier, monospace;')
        ->and($css)->not->toContain('var(--code-font)')
        ->and(substr_count($css, 'font-family: var(--hc-code-font);'))->toBe(21);
});

it('lists each breakdown as rows that are one named link each, with no table', function() {
    $id = errorPageTestError();
    $long = '/library/reports/annual/' . str_repeat('very-long-segment-', 4) . 'end';

    foreach ([[$long, 2], ['(other)', 1]] as [$value, $count]) {
        Db::insert(ErrorTagRecord::tableName(), ['errorId' => $id, 'tagKey' => 'path', 'tagValue' => $value, 'count' => $count]);
    }

    foreach ([['visitor', 'bot', 1], ['visitor', 'likely-human', 30]] as [$key, $value, $count]) {
        Db::insert(ErrorTagRecord::tableName(), ['errorId' => $id, 'tagKey' => $key, 'tagValue' => $value, 'count' => $count]);
    }

    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;
    $rows = '//*[@data-hc-breakdown="path"]/ul[contains(@class, "hc-rank-list")]/li';
    $names = errorPageTestName($html, $rows . '/a');
    $shown = errorPageTestVisible($html, $rows . '/a');

    expect(errorPageTestXpath($html, '//div[contains(@class, "hc-breakdown")]//table'))->toBe([])
        ->and(errorPageTestXpath($html, '//div[contains(@class, "hc-breakdown")]//thead'))->toBe([])
        ->and(errorPageTestAttr($html, '//*[@data-hc-breakdown="path"]/ul', 'aria-labelledby'))->toBe(errorPageTestAttr($html, '//*[@data-hc-breakdown="path"]/div[@class="hc-breakdown-head"]/h3', 'id'))
        ->and(errorPageTestAttr($html, '//div[contains(@class, "hc-breakdown")]//ul', 'role'))->toBe(['list'])
        ->and(errorPageTestXpath($html, '//*[@data-hc-breakdown-total]'))->toBe([])
        // Four links, the (other) row, and the occurrences with no page.
        ->and(errorPageTestXpath($html, $rows))->toHaveCount(6)
        ->and(errorPageTestXpath($html, $rows . '[count(.//a) != 1 and not(./div[contains(@class, "hc-rank-row")])]'))->toBe([])
        ->and(errorPageTestXpath($html, $rows . '//a//a'))->toBe([])
        ->and(errorPageTestXpath($html, $rows . '//button'))->toBe([])
        // The name comes from the content, so it holds what is shown, in the same order.
        ->and(errorPageTestAttr($html, $rows . '/a', 'aria-label'))->toBe([null, null, null, null])
        ->and($names)->toBe([
            '/library: 9 occurrences, 8% of all occurrences',
            '/library/reports: 3 occurrences, 3% of all occurrences',
            $long . ': 2 occurrences, 2% of all occurrences',
            '/shop: 1 occurrence, <1% of all occurrences',
        ])
        ->and($shown)->toBe(['/library 9 8%', '/library/reports 3 3%', $long . ' 2 2%', '/shop 1 <1%'])
        // Four columns: the label, the share bar (hidden from assistive technology), the count and the muted share.
        ->and(errorPageTestAttr($html, $rows . '/a/span[not(contains(@class, "visually-hidden"))]', 'class'))->toBe(array_merge(...array_fill(0, 4, ['hc-rank-name', 'hc-rank-track', 'hc-rank-count', 'hc-rank-share'])))
        ->and(errorPageTestAttr($html, $rows . '/a/span[@class="hc-rank-track"]', 'aria-hidden'))->toBe(['true', 'true', 'true', 'true'])
        ->and(errorPageTestAttr($html, $rows . '/a/span[@class="hc-rank-track"]/span[@class="hc-rank-fill"]', 'style'))->toBe(['width: 7.5%', 'width: 2.5%', 'width: 1.67%', 'width: 0.83%'])
        ->and(errorPageTestXpath($html, $rows . '/a/span[@class="hc-rank-share"]'))->toBe(['8%', '3%', '2%', '<1%'])
        ->and(errorPageTestVisible($html, $rows . '/a/*[contains(@class, "hc-rank-count")]'))->toBe(['9', '3', '2', '1'])
        ->and(errorPageTestAttr($html, $rows . '/a//*[contains(@class, "hc-rank-label")]', 'dir'))->toBe(['ltr', 'ltr', 'ltr', 'ltr'])
        ->and(errorPageTestAttr($html, $rows . '/a[contains(@href, "very-long")]//*[contains(@class, "hc-rank-label")]', 'title'))->toBe([$long])
        ->and(errorPageTestAttr($html, $rows . '/a', 'style'))->toBe([null, null, null, null])
        ->and(errorPageTestAttr($html, $rows . '/a', 'data-hc-filter-link'))->toBe(['', '', '', ''])
        ->and(urldecode(errorPageTestAttr($html, $rows . '/a', 'href')[0] ?? ''))->toEndWith('/hiccup/errors/' . $id . '?occurrences=tag:path=/library#hc-occurrence')
        // Visitor types are shown under Impact's Occurrence breakdown.
        ->and(errorPageTestXpath($html, '//*[@data-hc-breakdown="visitor"]'))->toBe([])
        ->and($html)->not->toContain('?occurrences=tag%3Avisitor');
});

it('adds a muted No <key> recorded row with the remainder when a single-valued list covers fewer than every occurrence', function(array $breakdown, array $expected) {
    $html = Craft::$app->getView()->renderTemplate('hiccup/_error/where-who', [
        'error' => ['id' => 7, 'count' => 98],
        'breakdown' => $breakdown,
        'canViewUsers' => false,
        'users' => [],
        'showGroups' => false,
        'showPlan' => true,
    ], View::TEMPLATE_MODE_CP);

    $missing = [];

    foreach (array_keys($breakdown) as $key) {
        foreach (errorPageTestXpath($html, '//*[@data-hc-breakdown="' . $key . '"]//*[@data-hc-missing]') as $text) {
            $missing[$key] = $text;
        }
    }

    expect($missing)->toBe($expected)
        ->and(errorPageTestXpath($html, '//*[@data-hc-missing]//a'))->toBe([])
        ->and(errorPageTestXpath($html, '//*[@data-hc-breakdown-total]'))->toBe([]);
})->with([
    'every occurrence covered' => [['site' => ['main' => 98]], []],
    'rows past the count' => [['plan' => ['gold' => 70, 'silver' => 60]], []],
    'a page short' => [['path' => ['/a' => 90]], ['path' => 'No page recorded: 8 occurrences, 8% of all occurrences']],
    'plan, site and form keys' => [
        ['plan' => ['gold' => 40], 'site' => ['main' => 97], 'action' => ['contact-form/send' => 3], 'form-page' => ['/contact' => 3]],
        [
            'plan' => 'No plan recorded: 58 occurrences, 59% of all occurrences',
            'site' => 'No site recorded: 1 occurrence, 1% of all occurrences',
            'action' => 'No form action recorded: 95 occurrences, 97% of all occurrences',
            'form-page' => 'No form page recorded: 95 occurrences, 97% of all occurrences',
        ],
    ],
    'a third-party key' => [['tenant' => ['acme' => 50]], ['tenant' => 'No tenant recorded: 48 occurrences, 49% of all occurrences']],
    'browser and OS lines' => [
        ['browser' => ['Chrome' => 60], 'os' => ['macOS' => 98]],
        ['browser' => 'No browser recorded 39%, 38 occurrences'],
    ],
    'user groups never' => [['group' => ['editors' => 20]], []],
]);

it('never gives the user groups a missing row, and puts the note on overlapping shares beside the heading', function() {
    // 98 occurrences: 30 with nobody signed in, 68 from users, 20 of whom sit in both groups.
    $html = Craft::$app->getView()->renderTemplate('hiccup/_error/where-who', [
        'error' => ['id' => 7, 'count' => 98, 'userCount' => 3, 'anonymousCount' => 30],
        'breakdown' => [
            'group' => ['editors' => 48, 'authors' => 40],
            'site' => ['main' => 98],
        ],
        'canViewUsers' => false,
        'users' => [],
        'showGroups' => true,
        'showPlan' => false,
    ], View::TEMPLATE_MODE_CP);
    $group = '//*[@data-hc-breakdown="group"]';

    expect(errorPageTestXpath($html, $group . '//*[@data-hc-missing]'))->toBe([])
        ->and(errorPageTestXpath($html, $group . '/div[@class="hc-breakdown-head"]/p[@data-hc-breakdown-note]'))->toBe(['A user in two groups counts in both.'])
        ->and(errorPageTestXpath($html, $group . '//span[@class="hc-rank-share"]'))->toBe(['49%', '41%'])
        ->and(errorPageTestXpath($html, '//*[@data-hc-breakdown="site"]//*[@data-hc-breakdown-note]'))->toBe([]);
});

it('puts Affected users first, then the lists in a two-column grid from Pages and Sites, then Browser and OS behind a disclosure', function() {
    $id = errorPageTestError(['userCount' => 1]);
    errorPageTestUserRow($id, 'first', 2, CarbonImmutable::now('UTC'));

    foreach ([['tenant', 'acme'], ['form-page', '/contact'], ['action', 'contact-form/send'], ['group', 'editors'], ['plan', 'gold'], ['site', 'default'], ['browser', 'Chrome'], ['os', 'macOS'], ['visitor', 'bot']] as [$key, $value]) {
        Db::insert(ErrorTagRecord::tableName(), ['errorId' => $id, 'tagKey' => $key, 'tagValue' => $value, 'count' => 2]);
    }

    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;
    $section = '//section[@id="hc-where-who"]';

    expect(errorPageTestXpath($html, $section . '/p[1]'))->toBe(['Shares of all 120 occurrences. Select a row to filter the occurrences below.'])
        ->and(errorPageTestAttr($html, $section . '/*[contains(concat(" ", @class, " "), " hc-ww-section ")]', 'class'))->toBe([
            'hc-ww-section hc-users',
            'hc-breakdown hc-ww-section',
            'hc-disclosure-details hc-ww-section hc-ww-more',
        ])
        ->and(errorPageTestAttr($html, $section . '/*[contains(@class, "hc-ww-section")][1]', 'id'))->toBe(['hc-affected-users'])
        ->and(errorPageTestAttr($html, $section . '/div[@data-hc-breakdown]', 'data-hc-breakdown'))->toBe([])
        ->and(errorPageTestAttr($html, $section . '/div[contains(@class, "hc-breakdown ")]/div', 'data-hc-breakdown'))->toBe(['path', 'site', 'plan', 'group', 'action', 'form-page', 'tenant'])
        ->and(errorPageTestXpath($html, $section . '/details[@data-hc-breakdown-more]/summary'))->toBe(['Browser and operating system breakdown'])
        ->and(errorPageTestAttr($html, $section . '/details[@data-hc-breakdown-more]', 'open'))->toBe([null])
        ->and(errorPageTestAttr($html, $section . '/details/div[contains(@class, "hc-compact-lines")]/div', 'data-hc-breakdown'))->toBe(['browser', 'os'])
        ->and(errorPageTestXpath($html, $section . '//*[@data-hc-breakdown="visitor"]'))->toBe([])
        ->and(errorPageTestXpath($html, $section . '//*[contains(@class, "hc-users")]/h3'))->toBe(['Affected users']);
});

it('opens the Browser and OS disclosure while the occurrences are filtered on one of them', function() {
    $id = errorPageTestError();
    Db::insert(ErrorTagRecord::tableName(), ['errorId' => $id, 'tagKey' => 'browser', 'tagValue' => 'Chrome', 'count' => 120]);
    Db::insert(ErrorTagRecord::tableName(), ['errorId' => $id, 'tagKey' => 'site', 'tagValue' => 'default', 'count' => 120]);
    occurrencesTestOccurrence($id, 1);
    $this->actingAs($this->viewer);

    $more = '//details[@data-hc-breakdown-more]';
    $browser = $this->get('admin/hiccup/errors/' . $id . '?occurrences=' . rawurlencode('tag:browser=Chrome'))->assertOk()->content;
    $site = $this->get('admin/hiccup/errors/' . $id . '?occurrences=' . rawurlencode('tag:site=default'))->assertOk()->content;

    expect(errorPageTestAttr($browser, $more, 'open'))->toBe([''])
        ->and(errorPageTestAttr($site, $more, 'open'))->toBe([null]);
});

it('puts Impact breakdown above the occurrence pane, among the sections about the whole error', function() {
    $id = errorPageTestError();
    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;

    expect(errorPageTestAttr($html, '//section[@id="hc-where-who" or @id="hc-occurrence" or contains(@class, "hc-impact")]', 'id'))->toBe([null, 'hc-where-who', 'hc-occurrence']);
});

it('writes Browser and OS as one line each of filter links with their shares, the rest as other', function() {
    $id = errorPageTestError();

    // 120 in all, so the line has no "No browser recorded" part.
    foreach ([['Chrome', 82], ['Safari', 25], ['Firefox', 6], ['Edge', 3], ['Opera', 2], ['Brave', 1], ['(other)', 1]] as [$value, $count]) {
        Db::insert(ErrorTagRecord::tableName(), ['errorId' => $id, 'tagKey' => 'browser', 'tagValue' => $value, 'count' => $count]);
    }

    Db::insert(ErrorTagRecord::tableName(), ['errorId' => $id, 'tagKey' => 'os', 'tagValue' => 'macOS', 'count' => 120]);
    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;
    $line = '//*[@data-hc-breakdown="browser"]';
    $links = $line . '/ul[contains(@class, "hc-compact-list")]/li/a';

    expect(errorPageTestXpath($html, $line . '/h4'))->toBe(['Browser'])
        ->and(errorPageTestAttr($html, $line . '/ul', 'aria-labelledby'))->toBe(errorPageTestAttr($html, $line . '/h4', 'id'))
        ->and(errorPageTestXpath($html, $line . '//*[contains(@class, "hc-rank-list")]'))->toBe([])
        ->and(errorPageTestVisible($html, $links))->toBe(['Chrome 68%', 'Safari 21%', 'Firefox 5%', 'Edge 3%', 'Opera 2%'])
        ->and(errorPageTestName($html, '(' . $links . ')[1]'))->toBe(['Chrome 68%, 82 occurrences'])
        ->and(urldecode(errorPageTestAttr($html, $links, 'href')[0] ?? ''))->toEndWith('/hiccup/errors/' . $id . '?occurrences=tag:browser=Chrome#hc-occurrence')
        ->and(errorPageTestAttr($html, $links, 'data-hc-filter-link'))->toBe(['', '', '', '', ''])
        // Brave and the (other) bucket fold into one plain "other".
        ->and(errorPageTestVisible($html, $line . '/ul/li[not(a)]'))->toBe(['other 2%'])
        ->and(errorPageTestVisible($html, '//*[@data-hc-breakdown="os"]/ul/li'))->toBe(['macOS 100%'])
        ->and(errorPageTestXpath($html, '//*[@data-hc-breakdown="os"]/ul/li/a'))->toHaveCount(1);
});

it('shares one denominator, every occurrence of the error, across every bar and line', function() {
    $html = Craft::$app->getView()->renderTemplate('hiccup/_error/where-who', [
        'error' => ['id' => 7, 'count' => 200],
        'breakdown' => [
            'path' => ['/a' => 50, '/b' => 10],
            'site' => ['main' => 200],
            'plan' => ['gold' => 20],
            'browser' => ['Chrome' => 100],
        ],
        'canViewUsers' => false,
        'users' => [],
        'showGroups' => false,
        'showPlan' => true,
    ], View::TEMPLATE_MODE_CP);
    $fill = fn(string $key) => errorPageTestAttr($html, '//*[@data-hc-breakdown="' . $key . '"]//a//span[@class="hc-rank-fill"]', 'style');

    expect($fill('path'))->toBe(['width: 25%', 'width: 5%'])
        ->and($fill('site'))->toBe(['width: 100%'])
        ->and($fill('plan'))->toBe(['width: 10%'])
        ->and(errorPageTestAttr($html, '//*[@data-hc-breakdown="plan"]//*[@data-hc-missing]//span[contains(@class, "hc-rank-fill")]', 'style'))->toBe(['width: 90%'])
        ->and(errorPageTestVisible($html, '//*[@data-hc-breakdown="browser"]//a'))->toBe(['Chrome 50%']);
});

it('lists the top five affected users by occurrences, with Show all for the rest', function(int $shown, int $total, string $label, ?string $note) {
    $users = array_map(fn(int $i) => [
        'userId' => 100 + $i,
        'deleted' => true,
        'name' => null,
        'email' => null,
        'thumbHtml' => null,
        'groups' => [],
        'plan' => null,
        'count' => 30 - $i,
        'lastMethod' => 'GET',
        'lastPath' => '/a',
        'lastSeen' => CarbonImmutable::now('UTC'),
    ], range(1, $shown));

    $html = Craft::$app->getView()->renderTemplate('hiccup/_error/where-who', [
        'error' => ['id' => 7, 'count' => 98, 'userCount' => $total, 'anonymousCount' => 4],
        'breakdown' => [],
        'canViewUsers' => true,
        'users' => $users,
        'showGroups' => false,
        'showPlan' => false,
    ], View::TEMPLATE_MODE_CP);
    $body = '//table[@aria-labelledby="hc-users-heading"]/tbody';

    expect(errorPageTestXpath($html, $body . '/tr[not(@data-hc-rows-more)]/th'))->toBe(array_map(fn(int $i) => 'Deleted user #' . (100 + $i), range(1, 5)))
        ->and(errorPageTestXpath($html, $body . '/tr[@data-hc-rows-more]'))->toHaveCount($shown - 5)
        ->and(errorPageTestXpath($html, '//*[@id="hc-affected-users"]//button[@data-hc-rows-toggle]'))->toBe([$label])
        ->and(errorPageTestAttr($html, '//*[@id="hc-affected-users"]//button[@data-hc-rows-toggle]', 'aria-controls'))->toBe(errorPageTestAttr($html, $body, 'id'))
        ->and(errorPageTestAttr($html, '//*[@id="hc-affected-users"]//button[@data-hc-rows-toggle]', 'hidden'))->toBe([''])
        ->and(errorPageTestXpath($html, '//*[@id="hc-affected-users"]/p[contains(@class, "light")][1]'))->toBe([$total . ' signed-in users, 4 anonymous web occurrences. Sorted by occurrences.'])
        ->and(errorPageTestXpath($html, '//*[@id="hc-affected-users"]/p[contains(@class, "light")][2]'))->toBe($note === null ? [] : [$note]);
})->with([
    'every user listed' => [7, 7, 'Show all 7 users', null],
    'more users than listed' => [20, 31, 'Show the top 20 of 31 users', 'Showing the 20 users with the most occurrences, of 31.'],
]);

it('marks every user row past the fifth for folding, the filtering one included', function() {
    $users = array_map(fn(int $i) => [
        'userId' => 100 + $i,
        'deleted' => true,
        'name' => null,
        'email' => null,
        'thumbHtml' => null,
        'groups' => [],
        'plan' => null,
        'count' => 30 - $i,
        'lastMethod' => 'GET',
        'lastPath' => '/a',
        'lastSeen' => CarbonImmutable::now('UTC'),
    ], range(1, 6));

    $html = Craft::$app->getView()->renderTemplate('hiccup/_error/where-who', [
        'error' => ['id' => 7, 'count' => 98, 'userCount' => 6, 'anonymousCount' => 0],
        'breakdown' => [],
        'canViewUsers' => true,
        'users' => $users,
        'showGroups' => false,
        'showPlan' => false,
        'activeFilter' => 'user:106',
    ], View::TEMPLATE_MODE_CP);
    $body = '//table[@aria-labelledby="hc-users-heading"]/tbody';

    // The script keeps a marked row in view while it holds the filtering row, so the marks alone never fold it.
    expect(errorPageTestXpath($html, $body . '/tr[@data-hc-rows-more]/th'))->toBe(['Deleted user #106'])
        ->and(errorPageTestAttr($html, $body . '/tr[@data-hc-rows-more]', 'class'))->toBe(['hc-filtering'])
        ->and(errorPageTestAttr($html, $body . '/tr[@data-hc-rows-more]//a', 'aria-current'))->toBe(['true']);
});

it('puts a space before Filtering on a selected row, so it never runs into the words before it', function(string $filter, string $row, string $before) {
    $users = [[
        'userId' => 101,
        'deleted' => true,
        'name' => null,
        'email' => null,
        'thumbHtml' => null,
        'groups' => [],
        'plan' => null,
        'count' => 8,
        'lastMethod' => 'GET',
        'lastPath' => '/a',
        'lastSeen' => CarbonImmutable::now('UTC'),
    ]];
    $html = Craft::$app->getView()->renderTemplate('hiccup/_error/where-who', [
        'error' => ['id' => 7, 'count' => 98, 'userCount' => 1, 'anonymousCount' => 0],
        'breakdown' => ['path' => ['/a' => 50], 'browser' => ['Chrome' => 70]],
        'canViewUsers' => true,
        'users' => $users,
        'showGroups' => false,
        'showPlan' => false,
        'activeFilter' => $filter,
    ], View::TEMPLATE_MODE_CP);
    $document = new DOMDocument();
    libxml_use_internal_errors(true);
    $document->loadHTML($html);
    libxml_clear_errors();
    $node = (new DOMXPath($document))->query($row)->item(0);

    expect($node)->not->toBeNull()
        ->and($node->textContent)->toContain($before . ' Filtering')
        ->and((new DOMXPath($document))->query('.//*[@data-hc-filtering]', $node)->item(0)?->textContent)->toBe(' Filtering');
})->with([
    'a page row' => ['tag:path=/a', '//*[@data-hc-breakdown="path"]//a[@aria-current="true"]', '/a'],
    'a browser on its line' => ['tag:browser=Chrome', '//*[@data-hc-breakdown="browser"]//a[@aria-current="true"]', '70 occurrences'],
    'a user row' => ['user:101', '//tr[contains(@class, "hc-filtering")]/td[contains(@class, "hc-rank-num")]', '8 occurrences'],
]);

it('shows a value as plain text, with no filter link, when the server could not read its filter back', function(array $breakdown, string $key, int $links, int $plain) {
    $html = Craft::$app->getView()->renderTemplate('hiccup/_error/where-who', [
        'error' => ['id' => 7, 'count' => 98],
        'breakdown' => $breakdown,
        'canViewUsers' => false,
        'users' => [],
        'showGroups' => false,
        'showPlan' => false,
    ], View::TEMPLATE_MODE_CP);
    $group = '//*[@data-hc-breakdown="' . $key . '"]';

    // The server splits a tag filter on its first `=` and reads a key or value past the length limit as no filter.
    expect(errorPageTestXpath($html, $group . '//a'))->toHaveCount($links)
        ->and(errorPageTestXpath($html, $group . '//li[not(.//a)][not(@data-hc-missing)]'))->toHaveCount($plain);
})->with([
    'a key holding =' => [['a=b' => ['x' => 40, 'y' => 30]], 'a=b', 0, 2],
    'a key over the length limit' => [[str_repeat('k', 101) => ['x' => 40]], str_repeat('k', 101), 0, 1],
    'a key at the length limit' => [[str_repeat('k', 100) => ['x' => 40]], str_repeat('k', 100), 1, 0],
]);

it('names an empty tag value (empty), muted and italic, and still filters by it', function(string $key) {
    $html = Craft::$app->getView()->renderTemplate('hiccup/_error/where-who', [
        'error' => ['id' => 7, 'count' => 98, 'source' => 'web'],
        'breakdown' => [$key => ['' => 40, 'blue' => 30]],
        'canViewUsers' => false,
        'users' => [],
        'showGroups' => false,
        'showPlan' => false,
    ], View::TEMPLATE_MODE_CP);
    $empty = '//*[@data-hc-breakdown="' . $key . '"]//a[@data-hc-filter-value="tag:' . $key . '="]';

    expect(errorPageTestXpath($html, $empty . '//*[contains(@class, "hc-empty-value")]'))->toBe(['(empty)'])
        ->and(errorPageTestAttr($html, $empty, 'href')[0] ?? '')->toContain('occurrences=tag%3A' . $key . '%3D#hc-occurrence');
})->with([
    'in a list' => ['vendor'],
    'on the Browser line' => ['browser'],
]);

it('leaves out Impact breakdown for a non-web error whose rows would each read 100%', function() {
    $html = Craft::$app->getView()->renderTemplate('hiccup/_error/where-who', [
        'error' => ['id' => 7, 'count' => 1, 'source' => 'console'],
        'breakdown' => ['site' => ['default' => 1]],
        'canViewUsers' => true,
        'users' => [],
        'showGroups' => false,
        'showPlan' => false,
    ], View::TEMPLATE_MODE_CP);

    expect(errorPageTestXpath($html, '//section'))->toBe([])
        ->and($html)->not->toContain('Impact breakdown');
});

it('keeps the breakdowns that split a non-web error and leaves out the users block with no users', function() {
    $html = Craft::$app->getView()->renderTemplate('hiccup/_error/where-who', [
        'error' => ['id' => 7, 'count' => 10, 'source' => 'queue'],
        'breakdown' => ['site' => ['default' => 10], 'browser' => ['Chrome' => 6, 'Firefox' => 4]],
        'canViewUsers' => true,
        'users' => [],
        'showGroups' => false,
        'showPlan' => false,
    ], View::TEMPLATE_MODE_CP);

    expect(errorPageTestAttr($html, '//*[@data-hc-breakdown]', 'data-hc-breakdown'))->toBe(['browser'])
        ->and(errorPageTestXpath($html, '//*[@id="hc-affected-users"]'))->toBe([]);
});

it('drops the shares line when there is only the one occurrence', function() {
    $html = Craft::$app->getView()->renderTemplate('hiccup/_error/where-who', [
        'error' => ['id' => 7, 'count' => 1, 'source' => 'web'],
        'breakdown' => ['path' => ['/a' => 1]],
        'canViewUsers' => false,
        'users' => [],
        'showGroups' => false,
        'showPlan' => false,
    ], View::TEMPLATE_MODE_CP);

    expect($html)->not->toContain('Shares of all')
        ->and(errorPageTestXpath($html, '//*[@data-hc-breakdown="path"]//*[contains(@class, "hc-rank-label")]'))->toBe(['/a']);
});

it('shows a Log message source card for a log error with no page and no signed-in user', function() {
    $id = errorPageTestError(['class' => 'log:payments', 'message' => 'Gateway timed out', 'source' => 'log', 'statusCode' => null, 'userCount' => 0, 'anonymousCount' => 120]);
    Db::delete(ErrorTagRecord::tableName(), ['errorId' => $id]);
    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;

    expect(errorPageTestAttr($html, '//dl[contains(@class, "hc-impact-cells")]/div', 'data-hc-impact'))->toBe(['occurrences', 'source'])
        ->and(errorPageTestXpath($html, '//*[@data-hc-impact="source"]//*[contains(@class, "hc-impact-value")]'))->toBe(['Log message'])
        ->and(errorPageTestXpath($html, '//*[@data-hc-impact="source"]//*[@data-hc-impact-source]'))->toBe([]);
});

it('keeps the web cards for a log error that has a page or a signed-in user', function(bool $withPath, int $users) {
    $id = errorPageTestError(['class' => 'log:payments', 'message' => 'Gateway timed out', 'source' => 'log', 'statusCode' => null, 'userCount' => $users]);

    if (!$withPath) {
        Db::delete(ErrorTagRecord::tableName(), ['errorId' => $id]);
    }

    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;

    expect(errorPageTestAttr($html, '//dl[contains(@class, "hc-impact-cells")]/div', 'data-hc-impact'))->toBe(['occurrences', 'users', 'where'])
        ->and(implode(' ', errorPageTestXpath($html, '//dl[contains(@class, "hc-impact-cells")]')))->not->toContain('Log message');
})->with([
    'a page' => [true, 0],
    'a signed-in user' => [false, 1],
]);

it('pins the 24-hour comparison: gone when both spans are nought, kept whole when one is', function(array $hours, array $expected) {
    $id = errorPageTestError();

    foreach ($hours as $hoursAgo => $count) {
        countersTestHour($id, $hoursAgo, $count);
    }

    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;
    $subs = errorPageTestXpath($html, '//*[@data-hc-impact="occurrences"]//*[contains(@class, "hc-impact-sub")]');

    expect(array_values(array_filter($subs, fn(string $sub) => str_contains($sub, '24 h'))))->toBe($expected)
        ->and(errorPageTestXpath($html, '//*[@data-hc-impact-recent]'))->toBe($expected);
})->with([
    'both nought' => [[], []],
    'last 24 hours nought' => [[30 => 12], ['0 in the last 24 h, 12 in the 24 h before']],
    'the 24 before nought' => [[2 => 5], ['5 in the last 24 h, 0 in the 24 h before']],
]);

it('shows the blamed plugin with its version in the sidebar', function() {
    $id = errorPageTestError(['plugin' => 'seomatic', 'lastContext' => errorPageTestContext(['plugins' => ['seomatic' => '5.1.3']])]);
    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;

    expect(errorPageTestXpath($html, '//*[@data-hc-fact="blamed"]'))->toBe([Hiccup::getInstance()->getInbox()->getPluginLabel('seomatic') . ' 5.1.3'])
        ->and(errorPageTestXpath($html, '//*[@data-hc-fact="blamed"]/parent::dd/preceding-sibling::dt'))->toBe(['Raised in'])
        ->and($html)->not->toContain('Blamed on');
});

it('says how the latest occurrence was blamed, and which other code the other occurrences were blamed on', function() {
    $id = errorPageTestError(['plugin' => 'seomatic', 'count' => 6]);
    Db::insert(ErrorTagRecord::tableName(), ['errorId' => $id, 'tagKey' => 'plugin', 'tagValue' => 'seomatic', 'count' => 1]);
    Db::insert(ErrorTagRecord::tableName(), ['errorId' => $id, 'tagKey' => 'plugin', 'tagValue' => 'link-audit', 'count' => 4]);
    Db::insert(ErrorTagRecord::tableName(), ['errorId' => $id, 'tagKey' => 'plugin-basis', 'tagValue' => 'frame', 'count' => 5]);
    occurrencesTestOccurrence($id, 30, ['tags' => Json::encode(['source' => ['web'], 'plugin' => ['link-audit'], 'plugin-basis' => ['thrown']])]);
    occurrencesTestOccurrence($id, 5, ['tags' => Json::encode(['source' => ['web'], 'plugin' => ['seomatic'], 'plugin-basis' => ['frame']])]);
    $single = errorPageTestError(['plugin' => 'link-audit', 'count' => 2]);
    Db::insert(ErrorTagRecord::tableName(), ['errorId' => $single, 'tagKey' => 'plugin', 'tagValue' => 'link-audit', 'count' => 2]);
    occurrencesTestOccurrence($single, 5, ['tags' => Json::encode(['source' => ['web'], 'plugin' => ['link-audit'], 'plugin-basis' => ['reported']])]);
    $site = errorPageTestError(['plugin' => null]);
    $inbox = Hiccup::getInstance()->getInbox();
    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;
    $singleHtml = $this->get('admin/hiccup/errors/' . $single)->assertOk()->content;
    $siteHtml = $this->get('admin/hiccup/errors/' . $site)->assertOk()->content;

    expect(errorPageTestXpath($html, '//*[@data-hc-fact="blamed"]'))->toBe([$inbox->getPluginLabel('seomatic')])
        ->and(errorPageTestXpath($html, '//*[@data-hc-fact="blamed-basis"]'))->toBe(['Called from its code'])
        ->and(errorPageTestXpath($html, '//*[@data-hc-fact="blamed-also"]'))->toBe(['Also attributed to ' . $inbox->getPluginLabel('link-audit') . ' in 4 of 6 occurrences, Site code in 1 of 6 occurrences'])
        ->and(errorPageTestXpath($singleHtml, '//*[@data-hc-fact="blamed-basis"]'))->toBe(['Reported by it'])
        ->and(errorPageTestXpath($singleHtml, '//*[@data-hc-fact="blamed-also"]'))->toBe([])
        ->and(errorPageTestXpath($siteHtml, '//*[@data-hc-fact="blamed-basis"]'))->toBe([])
        ->and(errorPageTestXpath($siteHtml, '//*[@data-hc-fact="blamed-also"]'))->toBe([])
        ->and($html . $singleHtml)->not->toContain('aused by it')
        ->and(errorPageTestAttr($html, '//*[@data-hc-breakdown]', 'data-hc-breakdown'))->not->toContain('plugin-basis');
});

it('gives every activity entry one row, the action on the left and the time on the right, with no icon and any note under both', function() {
    $id = errorPageTestError();
    $now = CarbonImmutable::now('UTC');

    foreach ([['first-seen', null, 40 * 24], ['resolved', 'Raised the pool size', 3], ['reopened', null, 2], ['snoozed', null, 1]] as [$action, $note, $hoursAgo]) {
        Db::insert(ActivityRecord::tableName(), ['errorId' => $id, 'action' => $action, 'note' => $note, 'detail' => $action === 'snoozed' ? '24' : null, 'dateCreated' => Db::prepareDateForDb($now->subHours($hoursAgo))]);
    }

    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;
    $items = '//ol[contains(concat(" ", normalize-space(@class), " "), " meta ")][contains(@class, "hc-activity")]/li[contains(concat(" ", normalize-space(@class), " "), " field ")]';

    expect(errorPageTestAttr($html, $items, 'data-hc-activity'))->toBe(['snoozed', 'reopened', 'resolved', 'first-seen'])
        ->and(errorPageTestXpath($html, $items . '/div[contains(@class, "heading")]/*[contains(@class, "hc-activity-action")]'))->toBe(['Snoozed for 24 hours', 'Reopened', 'Resolved', 'First seen'])
        ->and(errorPageTestXpath($html, $items . '/div[contains(@class, "heading")]/*[contains(@class, "hc-activity-by")]'))->toBe(['by a new occurrence'])
        ->and(errorPageTestXpath($html, $items . '/div[contains(@class, "heading")]/following-sibling::*[1][contains(@class, "input")]/time[@datetime]'))->toHaveCount(4)
        ->and(errorPageTestXpath($html, $items . '/div[contains(@class, "input")]/following-sibling::blockquote[contains(@class, "hc-note")]'))->toBe(['Raised the pool size'])
        ->and(errorPageTestXpath($html, '//*[contains(@class, "hc-activity-section")]//svg'))->toBe([])
        ->and(errorPageTestXpath($html, $items . '//strong'))->toBe([])
        ->and(errorPageTestXpath($html, $items . '[@data-hc-activity="alert-sent"]'))->toBe([]);
});

it('adds an Alert sent entry to the activity when an alert went out', function() {
    $now = CarbonImmutable::now('UTC');
    $id = errorPageTestError(['lastAlertedAt' => Db::prepareDateForDb($now->subHours(2))]);

    foreach ([['first-seen', 30], ['resolved', 3], ['reopened', 1]] as [$action, $hoursAgo]) {
        Db::insert(ActivityRecord::tableName(), ['errorId' => $id, 'action' => $action, 'dateCreated' => Db::prepareDateForDb($now->subHours($hoursAgo))]);
    }

    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;
    $items = '//ol[contains(@class, "hc-activity")]/li';

    expect(errorPageTestAttr($html, $items, 'data-hc-activity'))->toBe(['reopened', 'alert-sent', 'resolved', 'first-seen'])
        ->and(errorPageTestXpath($html, $items . '[@data-hc-activity="alert-sent"]/div[contains(@class, "heading")]'))->toBe(['Alert emailed'])
        ->and(errorPageTestXpath($html, $items . '[@data-hc-activity="alert-sent"]/div[contains(@class, "input")]/time/@datetime'))->toHaveCount(1)
        ->and(errorPageTestXpath($html, '//*[@data-hc-fact="alert"]/time/@datetime'))->toHaveCount(1);
});

it('puts an alert sent in the same second as the first occurrence above it', function() {
    $now = CarbonImmutable::now('UTC')->subHour();
    $id = errorPageTestError(['lastAlertedAt' => Db::prepareDateForDb($now)]);
    Db::insert(ActivityRecord::tableName(), ['errorId' => $id, 'action' => 'first-seen', 'dateCreated' => Db::prepareDateForDb($now)]);
    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;

    expect(errorPageTestAttr($html, '//ol[contains(@class, "hc-activity")]/li', 'data-hc-activity'))->toBe(['alert-sent', 'first-seen']);
});

it('shows the last alert on each channel in the details and the activity, naming the channel', function() {
    $now = CarbonImmutable::now('UTC');
    $id = errorPageTestError([
        'lastAlertedAt' => Db::prepareDateForDb($now->subHours(3)),
        'slackAlertedAt' => Db::prepareDateForDb($now->subHour()),
    ]);
    Db::insert(ActivityRecord::tableName(), ['errorId' => $id, 'action' => 'first-seen', 'dateCreated' => Db::prepareDateForDb($now->subHours(4))]);
    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;
    $items = '//ol[contains(@class, "hc-activity")]/li';
    $facts = errorPageTestXpath($html, '//*[@data-hc-fact="alert"]');

    expect(errorPageTestAttr($html, $items, 'data-hc-activity'))->toBe(['slack-alert-sent', 'alert-sent', 'first-seen'])
        ->and(errorPageTestXpath($html, $items . '[@data-hc-activity="slack-alert-sent"]/div[contains(@class, "heading")]'))->toBe(['Alert posted to Slack'])
        ->and(errorPageTestXpath($html, $items . '[@data-hc-activity="slack-alert-sent"]/div[contains(@class, "input")]/time/@datetime'))->toHaveCount(1)
        ->and(errorPageTestAttr($html, '//*[@data-hc-fact="alert"]', 'data-hc-alert-channel'))->toBe(['email', 'slack'])
        ->and(errorPageTestXpath($html, '//*[@data-hc-fact="alert"]/time/@datetime'))->toHaveCount(2)
        ->and($facts[0])->toEndWith(' by email')
        ->and($facts[1])->toEndWith(' to Slack');
});

it('shows a Slack alert alone when no email went out', function() {
    $id = errorPageTestError(['slackAlertedAt' => Db::prepareDateForDb(CarbonImmutable::now('UTC')->subHour())]);
    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;

    expect(errorPageTestAttr($html, '//*[@data-hc-fact="alert"]', 'data-hc-alert-channel'))->toBe(['slack'])
        ->and(errorPageTestAttr($html, '//ol[contains(@class, "hc-activity")]/li', 'data-hc-activity'))->toBe(['slack-alert-sent'])
        ->and(implode(' ', errorPageTestXpath($html, '//*[@data-hc-fact="alert"]')))->not->toContain('None sent');
});

it('keeps a clean heading order', function() {
    $id = errorPageTestError(['lastContext' => errorPageTestContext()]);
    Db::insert(ErrorTagRecord::tableName(), ['errorId' => $id, 'tagKey' => 'site', 'tagValue' => 'default', 'count' => 2]);
    $this->grants[$this->viewer->id] = [...$this->grants[$this->viewer->id], ErrorsController::PERMISSION_MANAGE];
    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;

    $document = new DOMDocument();
    libxml_use_internal_errors(true);
    $document->loadHTML($html);
    libxml_clear_errors();
    $headings = (new DOMXPath($document))->query('//main//*[self::h1 or self::h2 or self::h3 or self::h4 or self::h5 or self::h6][not(ancestor::template)]');
    $levels = array_map(fn(DOMElement $heading) => (int)substr($heading->nodeName, 1), iterator_to_array($headings));

    // The sidebar sits inside main, so its headings are part of the same order.
    expect(errorPageTestXpath($html, '//main//*[@id="details-container"]//h2'))->toContain('Details')
        ->and($levels[0] ?? null)->toBe(1)
        ->and(count(array_keys($levels, 1)))->toBe(1);

    foreach (array_slice($levels, 1, null, true) as $i => $level) {
        expect($level)->toBeLessThanOrEqual($levels[$i - 1] + 1, 'Heading ' . $i . ' jumps from h' . $levels[$i - 1] . ' to h' . $level);
    }
});

it('puts Delete in the actions menu behind a confirmation', function() {
    $id = errorPageTestError(['status' => Status::RESOLVED]);
    $this->grants[$this->viewer->id] = [...$this->grants[$this->viewer->id], ErrorsController::PERMISSION_MANAGE];
    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;
    $menu = '//*[@id="hc-actions-menu"]';

    $delete = $menu . '//button[contains(@class, "menu-item") and contains(@class, "error") and contains(@class, "formsubmit") and @data-action="hiccup/errors/delete"]';

    expect(errorPageTestXpath($html, $delete))->toBe(['Delete'])
        ->and(errorPageTestXpath($html, $delete . '/@data-confirm')[0] ?? '')->toStartWith('Delete this error?')
        ->and(json_decode(errorPageTestXpath($html, $delete . '/@data-params')[0] ?? '', true))->toBe(['id' => $id])
        ->and(errorPageTestXpath($html, $delete . '/span[contains(@class, "icon")]/svg'))->toHaveCount(1)
        ->and(errorPageTestXpath($html, '//*[@data-action="hiccup/errors/delete"]'))->toHaveCount(1)
        ->and(errorPageTestXpath($html, $menu . '//button[contains(@class, "menu-item") and @data-action="hiccup/errors/unresolve"]'))->toBe(['Mark unresolved'])
        ->and(errorPageTestXpath($html, $menu . '//button[@data-action="hiccup/errors/unresolve"]/span[contains(@class, "icon")]/svg'))->toHaveCount(1)
        ->and(errorPageTestXpath($html, '//button[@aria-controls="hc-actions-menu"]/@aria-label'))->toBe(['More actions'])
        ->and(errorPageTestXpath($html, '//*[@id="action-buttons"]//button[contains(concat(" ", normalize-space(@class), " "), " submit ")]'))->toBe([]);
});

it('ends the header actions with the page-header actions menu after Resolve', function() {
    $id = errorPageTestError();
    $this->grants[$this->viewer->id] = [...$this->grants[$this->viewer->id], ErrorsController::PERMISSION_MANAGE];
    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;
    $buttons = '//*[@id="action-buttons"]//button[not(ancestor::*[contains(@class, "menu")])]';
    $menuButton = '//button[@aria-controls="hc-actions-menu"]';

    expect(array_map(
        fn(string $label, string $controls) => $label !== '' ? $label : $controls,
        errorPageTestXpath($html, $buttons),
        errorPageTestXpath($html, $buttons . '/@aria-controls | ' . $buttons . '[not(@aria-controls)]/@type'),
    ))->toBe(['Copy for AI', 'Snooze', 'Resolve', 'hc-resolve-menu', 'hc-actions-menu'])
        ->and(explode(' ', errorPageTestXpath($html, $menuButton . '/@class')[0] ?? ''))->toContain('action-btn', 'hairline-dark', 'm')
        ->and(errorPageTestXpath($html, $menuButton . '/@aria-label'))->toBe(['More actions'])
        ->and(errorPageTestXpath($html, $menuButton . '/@title'))->toBe(['More actions'])
        ->and(errorPageTestXpath($html, '//*[@id="hc-actions-menu"]//button[@data-action="hiccup/errors/delete"]/span[contains(@class, "icon")]/svg'))->toHaveCount(1);
});

it('names users who no longer exist and links each user to their occurrences', function() {
    $id = errorPageTestError(['userCount' => 2]);
    $now = CarbonImmutable::now('UTC');
    $users = [];

    foreach (['kept', 'gone'] as $name) {
        $user = new User();
        $user->username = 'error-page-' . $name . '-' . StringHelper::randomString(8);
        $user->email = $user->username . '@example.test';
        expect(Craft::$app->getElements()->saveElement($user))->toBeTrue();
        $users[$name] = $user;

        // Deleting a user erases their rows, so the gone user is trashed before its row is written.
        if ($name === 'gone') {
            expect(Craft::$app->getElements()->deleteElement($user))->toBeTrue();
        }

        Db::insert(ErrorUserRecord::tableName(), [
            'errorId' => $id,
            'userId' => $user->id,
            'count' => $name === 'kept' ? 5 : 1,
            'firstSeen' => Db::prepareDateForDb($now),
            'lastSeen' => Db::prepareDateForDb($now),
            'lastMethod' => 'GET',
        ]);
    }

    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;
    $rows = '//table[@aria-labelledby="hc-users-heading"]/tbody/tr';

    expect(errorPageTestXpath($html, $rows . '[2]/th'))->toBe(['Deleted user #' . $users['gone']->id])
        ->and(errorPageTestXpath($html, $rows . '[1]/td//a'))->toBe(['5 occurrences'])
        ->and(urldecode(errorPageTestXpath($html, $rows . '[1]/td//a/@href')[0] ?? ''))->toEndWith('?occurrences=user:' . $users['kept']->id . '#hc-occurrence')
        ->and(errorPageTestXpath($html, '//table[@aria-labelledby="hc-users-heading"]/thead//th'))->not->toContain('Plan');
});

it('gives every snooze in the activity a unit', function() {
    $id = errorPageTestError();
    $now = CarbonImmutable::now('UTC');

    foreach (['24', '168', '48', '1'] as $i => $hours) {
        Db::insert(ActivityRecord::tableName(), ['errorId' => $id, 'action' => 'snoozed', 'detail' => $hours, 'dateCreated' => Db::prepareDateForDb($now->subMinutes($i + 1))]);
    }

    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;

    expect($html)->toContain('Snoozed for 24 hours')
        ->and($html)->toContain('Snoozed for 7 days')
        ->and($html)->toContain('Snoozed for 48 hours')
        ->and($html)->toContain('Snoozed for 1 hour')
        ->and($html)->not->toMatch('/Snoozed for \d++(?! (hour|day))/');
});

it('renders the trace with every frame, vendor runs folded and code for each', function() {
    $id = errorPageTestError(['lastContext' => errorPageTestContext()]);
    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;

    expect($html)->toContain('data-hc-trace')
        ->and((new HiccupAsset())->js)->toContain('js/trace.js')
        ->and($html)->toContain('2 vendor frames')
        ->and($html)->toContain('Show all vendor frames')
        ->and(substr_count($html, 'data-hc-frame='))->toBe(5)
        ->and($html)->toContain('data-file="vendor/craftcms/cms/src/Craft.php"')
        ->and($html)->toContain('data-in-app="false"')
        ->and($html)->toContain('hc-code-line--current')
        ->and($html)->toContain('App\Shelf-&gt;collapse()');

    // The vendor frame's own line is shown, read from the file and highlighted.
    $vendorLine = file(CRAFT_BASE_PATH . '/vendor/craftcms/cms/src/Craft.php', FILE_IGNORE_NEW_LINES)[35];
    expect(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'))->toContain(trim($vendorLine));
});

it('renders the environment panel with a copy button for a web error', function() {
    $id = errorPageTestError(['lastContext' => errorPageTestContext(['isLivePreview' => true])]);
    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;

    expect($html)->toContain('id="hc-environment-heading"')
        ->and($html)->toContain('5.6.7 (Team)')
        ->and($html)->toContain('8.3.9')
        ->and($html)->toContain('Site request')
        ->and($html)->toContain('Firefox 140')
        ->and($html)->toContain('macOS')
        ->and($html)->toContain('data-hc-copy-text=')
        ->and($html)->toContain('Live preview');
});

it('leaves the enabled plugins out of the environment panel and its copy text', function() {
    $id = errorPageTestError(['lastContext' => errorPageTestContext()]);
    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;

    // Copy for AI still lists them; it builds its text on request, not from this page.
    expect($html)->not->toContain('enabled plugin')
        ->and($html)->not->toContain('hc-env-plugins')
        ->and($html)->not->toContain('seomatic')
        ->and($html)->not->toContain('5.1.2');
});

it('leaves the browser and OS out for a queue error', function() {
    $id = errorPageTestError([
        'source' => 'queue',
        'statusCode' => null,
        'lastContext' => errorPageTestContext(['requestType' => 'queue', 'browser' => null, 'os' => null]),
    ]);
    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;

    expect($html)->toContain('Queue job')
        ->and($html)->toContain('5.6.7 (Team)')
        ->and($html)->not->toContain('>Browser<')
        ->and($html)->not->toContain('>OS<');
});

/**
 * Returns the text of the elements matching an XPath query in an HTML page.
 *
 * @param string $html The page.
 * @param string $query The XPath query.
 * @return string[]
 */
function errorPageTestXpath(string $html, string $query): array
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

/**
 * Returns an attribute of the elements matching an XPath query in an HTML page.
 *
 * @param string $html The page.
 * @param string $query The XPath query.
 * @param string $attribute The attribute name.
 * @return array<int, string|null>
 */
function errorPageTestAttr(string $html, string $query, string $attribute): array
{
    $document = new DOMDocument();
    libxml_use_internal_errors(true);
    $document->loadHTML($html);
    libxml_clear_errors();

    return array_map(
        fn(DOMElement $node) => $node->hasAttribute($attribute) ? $node->getAttribute($attribute) : null,
        iterator_to_array((new DOMXPath($document))->query($query)),
    );
}

/**
 * Returns the text of the elements matching an XPath query, leaving out the descendants a second query matches.
 *
 * @param string $html The page.
 * @param string $query The XPath query.
 * @param string $hidden An XPath query, relative to each match, for the parts to leave out.
 * @return string[] Each element's text, whitespace collapsed.
 */
function errorPageTestTextWithout(string $html, string $query, string $hidden): array
{
    $document = new DOMDocument();
    libxml_use_internal_errors(true);
    $document->loadHTML($html);
    libxml_clear_errors();
    $xpath = new DOMXPath($document);
    $nodes = iterator_to_array($xpath->query($query));

    foreach ($nodes as $node) {
        foreach (iterator_to_array($xpath->query($hidden, $node)) as $part) {
            $part->parentNode?->removeChild($part);
        }
    }

    return array_map(fn(DOMNode $node) => trim(preg_replace('/\s+/', ' ', $node->textContent)), $nodes);
}

/**
 * Returns the name each matching element gets from its content: its text without the parts hidden from assistive technology or hidden outright.
 *
 * @param string $html The page.
 * @param string $query The XPath query.
 * @return string[]
 */
function errorPageTestName(string $html, string $query): array
{
    return errorPageTestTextWithout($html, $query, './/*[@aria-hidden="true" or @hidden]');
}

/**
 * Returns the text each matching element shows on screen: its text without the visually hidden or hidden parts.
 *
 * @param string $html The page.
 * @param string $query The XPath query.
 * @return string[]
 */
function errorPageTestVisible(string $html, string $query): array
{
    return errorPageTestTextWithout($html, $query, './/*[contains(concat(" ", @class, " "), " visually-hidden ") or @hidden]');
}

/**
 * Returns the body of the stylesheet's forced-colours block that holds a selector.
 *
 * @param string $selector Text the block must contain.
 * @return string The block's rules, or an empty string when no block holds the selector.
 */
function errorPageTestForcedBlock(string $selector): string
{
    $css = (string)file_get_contents(dirname(__DIR__, 2) . '/src/assets/dist/css/cp.css');
    preg_match_all('/@media \(forced-colors: active\) \{(.*?)\n\}/s', $css, $blocks);

    foreach ($blocks[1] as $block) {
        if (str_contains($block, $selector)) {
            return $block;
        }
    }

    return '';
}

it('says when no environment was recorded, and still names the environment', function() {
    $id = errorPageTestError();
    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;
    $panel = errorPageTestXpath($html, '//*[contains(concat(" ", normalize-space(@class), " "), " hc-env ")]');

    expect($panel)->toHaveCount(1)
        ->and($panel[0])->toContain('No environment was recorded for this error yet.')
        ->and($panel[0])->toContain('Environment production')
        ->and($html)->not->toContain('data-hc-copy-text=');
});

it('makes Resolve a split button whose menu offers Resolve with a note, and keeps no note form in the sidebar', function() {
    $id = errorPageTestError();
    $this->grants[$this->viewer->id] = [...$this->grants[$this->viewer->id], ErrorsController::PERMISSION_MANAGE];
    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;
    $group = '//*[@id="action-buttons"]//form[input[@name="action"][@value="hiccup/errors/resolve"]]/div[contains(@class, "btngroup") and contains(@class, "hc-resolve-group")]';
    $item = '//*[@id="hc-resolve-menu"]//a[contains(@class, "menu-item")]';
    $template = '//template[@id="hc-resolve-template"]/form[contains(@class, "modal")]';

    expect(errorPageTestXpath($html, $group . '/button[@type="submit"][contains(@class, "submit")]'))->toBe(['Resolve'])
        ->and(errorPageTestAttr($html, $group . '/button[@aria-controls="hc-resolve-menu"]', 'class'))->toBe(['btn menubtn submit btngroup-btn-last'])
        ->and(errorPageTestAttr($html, $group . '/button[@aria-controls="hc-resolve-menu"]', 'aria-label'))->toBe(['More ways to resolve'])
        ->and(errorPageTestXpath($html, $item))->toBe(['Resolve with a note…'])
        ->and(errorPageTestAttr($html, $item, 'href')[0] ?? '')->toEndWith('/hiccup/errors/' . $id . '?resolveNote=1')
        ->and(errorPageTestAttr($html, $item, 'aria-haspopup'))->toBe(['dialog'])
        ->and(errorPageTestAttr($html, $item, 'data-hc-resolve-note'))->toHaveCount(1)
        ->and(errorPageTestXpath($html, '//*[@id="action-buttons"]//noscript'))->toBe([])
        ->and(errorPageTestAttr($html, $template . '/input[@name="action"]', 'value'))->toBe(['hiccup/errors/resolve'])
        ->and(errorPageTestAttr($html, $template . '/input[@name="id"]', 'value'))->toBe([(string)$id])
        ->and(errorPageTestAttr($html, $template . '//textarea', 'name'))->toBe(['note'])
        ->and(errorPageTestAttr($html, $template . '//textarea', 'maxlength'))->toBe([(string)Inbox::MAX_NOTE_LENGTH])
        ->and(errorPageTestAttr($html, $template . '//textarea', 'aria-describedby'))->toBe(['hc-resolve-note-instructions hc-resolve-note-limit'])
        ->and(errorPageTestXpath($html, $template . '//*[@id="hc-resolve-note-instructions"]'))->toBe(['Shown in the activity log and in the reopen notice.'])
        ->and(errorPageTestXpath($html, $template . '//p[@id="hc-resolve-note-limit"][@class="visually-hidden"]'))->toBe(['Up to 1,000 characters'])
        ->and(errorPageTestAttr($html, $template . '//p[@data-hc-note-counter="hc-resolve-note"]', 'hidden'))->toHaveCount(1)
        ->and(errorPageTestAttr($html, $template . '//p[@data-hc-note-counter="hc-resolve-note"]', 'data-hc-note-from'))->toBe(['900'])
        ->and(errorPageTestAttr($html, $template . '//p[@data-hc-note-status]', 'role'))->toBe(['status'])
        ->and(errorPageTestXpath($html, $template . '//*[contains(@class, "instructions")]'))->toBe(['Shown in the activity log and in the reopen notice.'])
        ->and(errorPageTestXpath($html, $template . '//div[contains(@class, "footer")]//button'))->toBe(['Cancel', 'Resolve'])
        ->and(errorPageTestXpath($html, '//*[@id="details-container"]//form'))->toBe([])
        ->and(errorPageTestXpath($html, '//*[@id="details-container"]//textarea'))->toBe([])
        ->and(errorPageTestXpath($html, '//section[contains(@class, "hc-resolve-inline")]'))->toBe([]);
});

it('renders the note form on the page for resolveNote=1, for a manager and an error that is not resolved', function() {
    $id = errorPageTestError();
    $resolved = errorPageTestError(['status' => Status::RESOLVED]);
    $this->actingAs($this->viewer);
    $inline = '//section[contains(@class, "hc-resolve-inline")]/form';

    // A viewer who may not manage errors gets the page as usual.
    expect(errorPageTestXpath($this->get('admin/hiccup/errors/' . $id . '?resolveNote=1')->assertOk()->content, $inline))->toBe([]);

    $this->grants[$this->viewer->id] = [...$this->grants[$this->viewer->id], ErrorsController::PERMISSION_MANAGE];
    $html = $this->get('admin/hiccup/errors/' . $id . '?resolveNote=1')->assertOk()->content;

    expect(errorPageTestAttr($html, $inline . '/input[@name="action"]', 'value'))->toBe(['hiccup/errors/resolve'])
        ->and(errorPageTestAttr($html, $inline . '//textarea', 'name'))->toBe(['note'])
        ->and(errorPageTestAttr($html, $inline . '//textarea', 'autofocus'))->toHaveCount(1)
        ->and(errorPageTestAttr($html, $inline . '//textarea', 'aria-describedby'))->toBe(['hc-resolve-note-inline-instructions hc-resolve-note-inline-limit'])
        ->and(errorPageTestXpath($html, $inline . '//p[@id="hc-resolve-note-inline-limit"][@class="visually-hidden"]'))->toBe(['Up to 1,000 characters'])
        ->and(errorPageTestAttr($html, $inline . '//p[@data-hc-note-counter="hc-resolve-note-inline"]', 'hidden'))->toHaveCount(1)
        ->and(errorPageTestXpath($html, $inline . '//*[contains(@class, "instructions")]'))->toBe(['Shown in the activity log and in the reopen notice.'])
        ->and(errorPageTestXpath($html, $inline . '//div[contains(@class, "hc-resolve-buttons")]/*'))->toBe(['Cancel', 'Resolve'])
        ->and(errorPageTestAttr($html, $inline . '//a[contains(@class, "btn")]', 'href')[0] ?? '')->toEndWith('/hiccup/errors/' . $id)
        ->and(errorPageTestXpath($html, '//template[@id="hc-resolve-template"]'))->toBe([])
        ->and(errorPageTestXpath($this->get('admin/hiccup/errors/' . $resolved . '?resolveNote=1')->assertOk()->content, $inline))->toBe([]);
});

it('renders with and without affected user rows', function() {
    $id = errorPageTestError(['userCount' => 1, 'lastContext' => errorPageTestContext()]);
    $member = new User();
    $member->username = 'error-page-member-' . StringHelper::randomString(8);
    $member->email = $member->username . '@example.test';
    expect(Craft::$app->getElements()->saveElement($member))->toBeTrue();

    $this->actingAs($this->viewer);
    $this->get('admin/hiccup/errors/' . $id)
        ->assertOk()
        ->assertSee('Affected users')
        ->assertSee('1 signed-in user was recorded, but their details are no longer kept.')
        ->assertDontSee($member->email);

    $now = Db::prepareDateForDb(CarbonImmutable::now('UTC'));
    Db::insert(ErrorUserRecord::tableName(), [
        'errorId' => $id,
        'userId' => $member->id,
        'count' => 2,
        'firstSeen' => $now,
        'lastSeen' => $now,
        'lastMethod' => 'GET',
        'lastUrl' => 'https://example.test/library',
    ]);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;

    expect($html)->toContain($member->email)
        ->and(errorPageTestXpath($html, '//table[@aria-labelledby="hc-users-heading"]/tbody/tr[1]/td[contains(@class, "hc-path")]'))->toBe(['GET /library']);
});

/**
 * Saves a user and records them against an error.
 *
 * @param int $errorId The error id.
 * @param string $name The start of the username.
 * @param int $count The user's occurrences of the error.
 * @param CarbonImmutable $lastSeen When the user last hit it.
 * @param bool $deleted Whether the user is deleted before the row is written.
 * @return User
 */
function errorPageTestUserRow(int $errorId, string $name, int $count, CarbonImmutable $lastSeen, bool $deleted = false): User
{
    $user = new User();
    $user->username = $name . '-' . StringHelper::randomString(6);
    $user->email = $user->username . '@example.test';
    expect(Craft::$app->getElements()->saveElement($user))->toBeTrue();

    // Deleting a user erases their rows, so a gone user is trashed before its row is written.
    if ($deleted) {
        expect(Craft::$app->getElements()->deleteElement($user))->toBeTrue();
    }

    Db::insert(ErrorUserRecord::tableName(), [
        'errorId' => $errorId,
        'userId' => $user->id,
        'count' => $count,
        'firstSeen' => Db::prepareDateForDb($lastSeen),
        'lastSeen' => Db::prepareDateForDb($lastSeen),
        'lastMethod' => 'GET',
    ]);

    return $user;
}

it('names the users with the most occurrences under Signed-in users, and how many more there are', function() {
    $id = errorPageTestError(['userCount' => 22]);
    $now = CarbonImmutable::now('UTC');

    // The most recent user has the fewest occurrences, so a ranking by recency would put them first.
    errorPageTestUserRow($id, 'recent', 1, $now);
    $maeve = errorPageTestUserRow($id, 'maeve', 9, $now->subDays(20));
    $gone = errorPageTestUserRow($id, 'gone', 7, $now->subDays(10), true);
    $padraig = errorPageTestUserRow($id, 'padraig', 4, $now->subDays(2));
    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;

    expect(errorPageTestXpath($html, '//*[@data-hc-impact-users]'))->toBe([
        $maeve->username . ', Deleted user #' . $gone->id . ', ' . $padraig->username . ' and 19 more',
    ]);
});

it('fills the users table with the 20 users with the most occurrences when there are more, and names its first three under Impact', function() {
    $id = errorPageTestError(['userCount' => 23]);
    $now = CarbonImmutable::now('UTC');
    $users = [];

    // The more occurrences a user has, the longer ago they were last seen, so a ranking by recency would list the fewest first.
    foreach (range(1, 23) as $count) {
        $users[$count] = errorPageTestUserRow($id, 'ranked' . $count, $count, $now->subHours($count));
    }

    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;
    $body = '//table[@aria-labelledby="hc-users-heading"]/tbody';
    $top = array_map(fn(int $count) => $users[$count], range(23, 4));

    expect(errorPageTestXpath($html, $body . '/tr/th//div[@class="light"]'))->toBe(array_map(fn(User $user) => $user->email, $top))
        ->and(errorPageTestXpath($html, $body . '/tr/td[contains(@class, "hc-rank-num")]/a'))->toBe(array_map(fn(int $count) => $count . ' occurrences', range(23, 4)))
        ->and(errorPageTestXpath($html, '//*[@data-hc-impact-users]'))->toBe([implode(', ', array_map(fn(User $user) => $user->username, array_slice($top, 0, 3))) . ' and 20 more'])
        ->and(errorPageTestXpath($html, '//*[@id="hc-affected-users"]/p[contains(@class, "light")][2]'))->toBe(['Showing the 20 users with the most occurrences, of 23.']);
});

it('joins the last two names with "and" when every signed-in user is named', function(int $users, string $expected) {
    $id = errorPageTestError(['userCount' => $users]);
    $now = CarbonImmutable::now('UTC');
    $names = [];

    foreach (array_slice(['aoife', 'brian', 'ciara'], 0, $users) as $index => $name) {
        $names[] = errorPageTestUserRow($id, $name, 10 - $index, $now)->username;
    }

    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;

    expect(errorPageTestXpath($html, '//*[@data-hc-impact-users]'))->toBe([vsprintf($expected, $names)]);
})->with([
    'one user' => [1, '%s'],
    'two users' => [2, '%s and %s'],
    'three users' => [3, '%s, %s and %s'],
]);

it('links the Signed-in users and Affected locations values to their sections', function() {
    $id = errorPageTestError(['userCount' => 1]);
    errorPageTestUserRow($id, 'linked', 2, CarbonImmutable::now('UTC'));
    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;

    expect(errorPageTestAttr($html, '//a[@data-hc-impact-link="users"]', 'href'))->toBe(['#hc-affected-users'])
        ->and(errorPageTestXpath($html, '//a[@data-hc-impact-link="users"]'))->toBe(['1, go to Affected users'])
        ->and(errorPageTestAttr($html, '//a[@data-hc-impact-link="where"]', 'href'))->toBe(['#hc-where-who'])
        ->and(errorPageTestXpath($html, '//a[@data-hc-impact-link="where"]'))->toBe(['3 pages, go to Impact breakdown'])
        ->and(errorPageTestXpath($html, '//*[@id="hc-affected-users"]/h3'))->toBe(['Affected users'])
        ->and(errorPageTestXpath($html, '//section[@id="hc-where-who"]/h2'))->toBe(['Impact breakdown']);
});

// The jump links are plain in-page anchors in Craft's button group: navigation, so no pressed or current state, and each target has to exist on the page.
it('puts a row of links to the page\'s sections above the exception panel, each to a section the page has', function() {
    $id = errorPageTestError(['userCount' => 1]);
    errorPageTestUserRow($id, 'jumper', 2, CarbonImmutable::now('UTC'));
    occurrencesTestOccurrence($id, 1);
    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;
    $unmatched = $this->get('admin/hiccup/errors/' . $id . '?occurrences=bots')->assertOk()->content;
    $links = '//nav[@data-hc-jump]/div[@class="btngroup"]/a[@class="btn"]';

    expect(errorPageTestAttr($html, '//nav[@data-hc-jump]', 'aria-label'))->toBe(['Sections'])
        ->and(errorPageTestXpath($html, $links))->toBe(['Stack trace', 'Affected users', 'Impact breakdown', 'Occurrences'])
        ->and(errorPageTestAttr($html, $links, 'href'))->toBe(['#hc-trace-heading', '#hc-affected-users', '#hc-where-who', '#hc-occurrence'])
        ->and(errorPageTestXpath($html, '//nav[@data-hc-jump]//*[@aria-pressed or @aria-current]'))->toBe([])
        ->and(errorPageTestAttr($html, $links . '//*[@class="cp-icon"]/svg', 'aria-hidden'))->toBe(['true', 'true', 'true', 'true'])
        ->and(errorPageTestAttr($html, '//nav[@data-hc-jump]/following-sibling::section[1]', 'id'))->toBe(['hc-exception'])
        ->and(errorPageTestXpath($html, '//*[@id="hc-trace-heading"]'))->toHaveCount(1)
        ->and(errorPageTestXpath($html, '//*[@id="hc-affected-users"]'))->toHaveCount(1)
        ->and(errorPageTestXpath($unmatched, $links))->toBe(['Affected users', 'Impact breakdown', 'Occurrences']);
});

it('leaves Affected users out of the section links for a viewer who may not see them', function() {
    $id = errorPageTestError(['userCount' => 1]);
    errorPageTestUserRow($id, 'hidden-jump', 2, CarbonImmutable::now('UTC'));
    $this->grants[$this->viewer->id] = array_values(array_diff($this->grants[$this->viewer->id], [ErrorsController::PERMISSION_VIEW_USERS]));
    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;

    expect(errorPageTestXpath($html, '//nav[@data-hc-jump]//a'))->not->toContain('Affected users');
});

it('names nobody and links nowhere for a viewer who may not view users', function() {
    $id = errorPageTestError(['userCount' => 1]);
    $user = errorPageTestUserRow($id, 'unseen', 2, CarbonImmutable::now('UTC'));
    $this->grants[$this->viewer->id] = array_values(array_diff($this->grants[$this->viewer->id], [ErrorsController::PERMISSION_VIEW_USERS]));
    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;

    expect(errorPageTestXpath($html, '//*[@data-hc-impact-users]'))->toBe([])
        ->and(errorPageTestXpath($html, '//a[@data-hc-impact-link="users"]'))->toBe([])
        ->and(errorPageTestXpath($html, '//*[@data-hc-impact="users"]//*[contains(@class, "hc-impact-value")]'))->toBe(['1'])
        ->and($html)->not->toContain($user->username);
});

it('gives each affected user row one link, to their occurrences, named for the user', function() {
    $id = errorPageTestError(['userCount' => 2]);
    $now = CarbonImmutable::now('UTC');
    $kept = errorPageTestUserRow($id, 'kept', 5, $now);
    $gone = errorPageTestUserRow($id, 'gone', 1, $now, true);
    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;
    $rows = '//table[@aria-labelledby="hc-users-heading"]/tbody/tr';

    expect(errorPageTestXpath($html, $rows . '[1]//a'))->toBe(['5 occurrences'])
        ->and(errorPageTestXpath($html, $rows . '[2]//a'))->toBe(['1 occurrence'])
        ->and(errorPageTestXpath($html, $rows . '/th//a'))->toBe([])
        ->and(errorPageTestXpath($html, $rows . '[1]/th')[0] ?? '')->toContain($kept->username)
        ->and(errorPageTestAttr($html, $rows . '//a', 'aria-label'))->toBe([
            $kept->username . ': 5 occurrences',
            'Deleted user #' . $gone->id . ': 1 occurrence',
        ])
        ->and($html)->not->toContain('href="' . $kept->getCpEditUrl() . '"');
});

it('makes the chart one named group and gives every bar a readout in words', function() {
    $now = CarbonImmutable::now('UTC');
    $id = errorPageTestError();

    Db::update(ErrorDayRecord::tableName(), ['people' => 3, 'bots' => 1], ['errorId' => $id]);
    Db::insert(ErrorDayRecord::tableName(), ['errorId' => $id, 'day' => $now->subDays(5)->format('Y-m-d'), 'count' => 3, 'people' => 3, 'bots' => 0]);
    Db::insert(ErrorDayRecord::tableName(), ['errorId' => $id, 'day' => $now->subDays(3)->format('Y-m-d'), 'count' => 5, 'people' => 4, 'bots' => 1]);
    Db::insert(ErrorDayRecord::tableName(), ['errorId' => $id, 'day' => $now->subDays(2)->format('Y-m-d'), 'count' => 1, 'people' => 0, 'bots' => 1]);
    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;
    $chart = '//div[@data-hc-chart]';
    $day = fn(CarbonImmutable $date) => TimeLabel::compactDay($date, 'UTC');
    $readout = fn(CarbonImmutable $date) => errorPageTestAttr($html, $chart . '/div[starts-with(@data-hc-chart-readout, "' . $day($date) . ':")]', 'data-hc-chart-readout');

    expect(errorPageTestAttr($html, $chart, 'role'))->toBe(['group'])
        ->and(errorPageTestAttr($html, $chart, 'aria-label'))->toBe(['Occurrences per day, by visitor type. The same counts are in the table that follows.'])
        ->and(errorPageTestAttr($html, $chart, 'aria-hidden'))->toBe([null])
        ->and(errorPageTestAttr($html, $chart . '/div', 'aria-hidden'))->each->toBe('true')
        ->and(errorPageTestAttr($html, $chart . '/div', 'data-hc-chart-readout'))->toHaveCount(30)
        ->and(errorPageTestXpath($html, $chart . '//*[@title]'))->toBe([])
        ->and($readout($now->subDays(5)))->toBe([$day($now->subDays(5)) . ': 3 occurrences, 3 from people'])
        ->and($readout($now->subDays(3)))->toBe([$day($now->subDays(3)) . ': 5 occurrences, 4 from people, 1 from bots'])
        ->and($readout($now->subDays(2)))->toBe([$day($now->subDays(2)) . ': 1 occurrence, 1 from bots'])
        ->and($readout($now->subDays(1)))->toBe([$day($now->subDays(1)) . ': no occurrences'])
        ->and($readout($now))->toBe([$day($now) . ': 4 occurrences, 3 from people, 1 from bots'])
        ->and(errorPageTestAttr($html, '//p[@data-hc-chart-output]', 'aria-live'))->toBe(['polite'])
        ->and(errorPageTestAttr($html, '//p[@data-hc-chart-output]', 'hidden'))->toBe([''])
        // The live readout starts empty, so nothing is announced on load. The key hint stays hidden, and
        // undescribed, until the script that makes the keys work shows it and points the chart at it.
        ->and(errorPageTestXpath($html, '//p[@data-hc-chart-output]'))->toBe([''])
        ->and(errorPageTestAttr($html, $chart, 'aria-describedby'))->toBe([null])
        ->and(errorPageTestAttr($html, '//p[@id="hc-chart-hint"]', 'hidden'))->toBe([''])
        ->and((string)file_get_contents(dirname(__DIR__, 2) . '/src/assets/dist/js/trace.js'))->toMatch("/hint\.hidden = false;\s*chart\.setAttribute\('aria-describedby', hint\.id\);/")
        ->and(errorPageTestXpath($html, '//p[@id="hc-chart-hint"][@data-hc-chart-hint]'))->toBe(['Hover over a bar, or focus the chart and use the arrow keys, to read each day.'])
        ->and(errorPageTestAttr($html, '//p[@id="hc-chart-hint"]', 'aria-live'))->toBe([null])
        ->and(errorPageTestXpath($html, '//table[@data-hc-chart-table]/tbody/tr'))->toHaveCount(30);
});

it('names a console error\'s chart without people and bots and reads its bars as plain counts', function() {
    $now = CarbonImmutable::now('UTC');
    $id = errorPageTestError(['source' => 'console', 'statusCode' => null]);
    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;

    expect(errorPageTestAttr($html, '//div[@data-hc-chart]', 'aria-label'))->toBe(['Occurrences per day. The same counts are in the table that follows.'])
        ->and(errorPageTestAttr($html, '//div[@data-hc-chart]/div[last()]', 'data-hc-chart-readout'))->toBe([TimeLabel::compactDay($now, 'UTC') . ': 4 occurrences']);
});

it('puts the error page on white cards with no sheet behind them, on this page only, and the sidebar on Craft\'s own panes', function() {
    $id = errorPageTestError();
    $this->grants[$this->viewer->id] = [...$this->grants[$this->viewer->id], ErrorsController::PERMISSION_MANAGE];
    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;
    $card = '[contains(concat(" ", normalize-space(@class), " "), " hc-card ")]';

    expect(errorPageTestAttr($html, '//body', 'class')[0] ?? '')->toContain('hc-error-page')
        ->and(errorPageTestXpath($html, '//*[@id="details"]//*' . $card . '/@class'))->toBe([])
        ->and(errorPageTestXpath($html, '//*[@id="details"]//*[contains(concat(" ", normalize-space(@class), " "), " meta ")]/@class'))->toBe([
            'meta hc-facts',
            'meta hc-activity-empty',
        ])
        ->and(errorPageTestAttr($this->get('admin/hiccup')->assertOk()->content, '//body', 'class')[0] ?? '')->not->toContain('hc-error-page');
});

it('builds the sidebar from the entry sidebar\'s own markup: a small heading over each pane, and label and value rows', function() {
    $id = errorPageTestError([
        'plugin' => 'seomatic',
        'siteCount' => 3,
        'issueNumber' => 12,
        'lastAlertedAt' => Db::prepareDateForDb(CarbonImmutable::now('UTC')->subHour()),
        'lastContext' => errorPageTestContext(['plugins' => ['seomatic' => '5.1.3']]),
    ]);
    occurrencesTestOccurrence($id, 5, ['tags' => Json::encode(['source' => ['web'], 'plugin' => ['seomatic'], 'plugin-basis' => ['template']])]);
    Db::insert(ActivityRecord::tableName(), ['errorId' => $id, 'action' => 'first-seen', 'dateCreated' => Db::prepareDateForDb(CarbonImmutable::now('UTC')->subDays(40))]);
    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;
    $sections = '//*[@id="details"]/div[contains(@class, "details")]/section[contains(@class, "hc-sidebar-section")]';
    $rows = '//dl[contains(concat(" ", normalize-space(@class), " "), " meta ")][contains(@class, "hc-facts")]/div[@class="field"]';

    expect(errorPageTestXpath($html, $sections . '/*[1][self::h2][contains(concat(" ", @class, " "), " h6 ")]'))->toBe(['Details', 'Activity'])
        ->and(errorPageTestAttr($html, $sections, 'aria-labelledby'))->toBe(['hc-details-heading', 'hc-activity-heading'])
        ->and(errorPageTestXpath($html, $sections . '//*[contains(concat(" ", @class, " "), " meta ")]//h2'))->toBe([])
        ->and(errorPageTestXpath($html, $sections . '[1]/p[@data-hc-details-zone]/following-sibling::*[1][self::dl]/@class'))->toBe(['meta hc-facts'])
        ->and(errorPageTestXpath($html, $rows . '/*[1][self::dt][@class="heading"]'))->toBe(['First seen', 'Last seen', 'Area', 'Raised in', 'Last alert', 'Issue'])
        ->and(errorPageTestXpath($html, $rows . '/*[2][self::dd][@class="input"]'))->toHaveCount(6)
        ->and(errorPageTestXpath($html, $rows . '/*'))->toHaveCount(12)
        ->and(errorPageTestXpath($html, $rows . '/dd/*[@data-hc-fact="blamed"]/following-sibling::*[@data-hc-fact="blamed-basis"][contains(@class, "light")]'))->toBe(['In one of its templates'])
        ->and(errorPageTestAttr($html, '//ol[@class="meta hc-activity"]/li[@class="field"][count(*) = 2][div[1][@class="heading"]][div[2][@class="input hc-activity-time"]]', 'data-hc-activity'))->toBe(['alert-sent', 'first-seen'])
        ->and(errorPageTestXpath($html, $sections . '//svg'))->toBe([]);
});

it('offsets the sidebar headings as Craft offsets its own pane titles, and lets a value run over several lines', function() {
    $css = (string)file_get_contents(dirname(__DIR__, 2) . '/src/assets/dist/css/cp.css');

    expect($css)->toMatch('/body\.hc-error-page \.details > \.hc-sidebar-section > \.hc-sidebar-heading \{\s*margin-block: 0 var\(--s\);\s*margin-inline: calc\(var\(--m\) - var\(--padding\)\) 0;\s*color: var\(--gray-600\);\s*font-weight: 400;\s*\}/')
        ->and($css)->toMatch('/\.hc-facts > \.field > \.input,\s*\.hc-activity > \.field > \.input \{\s*flex-direction: column;\s*align-items: flex-start;\s*margin: 0;\s*padding-block: 12px;\s*line-height: 18px;/')
        ->and($css)->not->toContain('.hc-activity-icon')
        ->and($css)->not->toContain('.hc-details-heading');
});

it('ships the error page card and hidden rules, scoped to the error page', function() {
    $css = (string)file_get_contents(dirname(__DIR__, 2) . '/src/assets/dist/css/cp.css');

    expect($css)->toMatch('/body\.hc-error-page #content \{\s*padding: 0;\s*background: none;\s*box-shadow: none;\s*\}/')
        ->and($css)->toMatch('/body\.hc-error-page #content > \.pane,\s*body\.hc-error-page #content > \.hc-issue-closed,\s*body\.hc-error-page \.hc-card \{\s*--pane-bg: var\(--white\);\s*--secondary-pane-bg: var\(--white\);.*?background: var\(--white\);\s*box-shadow: var\(--pane-shadow\);\s*\}/s')
        ->and($css)->toMatch('/body\.hc-error-page \[hidden\] \{\s*display: none;\s*\}/')
        ->and($css)->not->toMatch('/(^|\})\s*\[hidden\]/');
});

it('leaves the Resolve buttons in Craft\'s own primary colour, tags Reopened in amber, and draws the resolve note with a left border', function() {
    $css = (string)file_get_contents(dirname(__DIR__, 2) . '/src/assets/dist/css/cp.css');

    expect($css)->not->toContain('--primary-button-bg')
        ->and($css)->toMatch('/\.hc-chip--reopened \{\s*--hc-chip-border: var\(--amber-600\);\s*background: var\(--amber-100\);\s*color: var\(--amber-900\);\s*\}/')
        ->and($css)->not->toMatch('/\.hc-chip--reopened \{[^}]*red/')
        ->and($css)->toMatch('/\.hc-note \{[^}]*border-inline-start: 3px solid var\(--gray-300\);/')
        ->and($css)->not->toContain('.hc-status-line')
        ->and($css)->not->toContain('.hc-resolve-note');
});

it('keeps a focus indicator on the chart in forced-colors mode and leaves modified arrow keys to the browser', function() {
    $css = (string)file_get_contents(dirname(__DIR__, 2) . '/src/assets/dist/css/cp.css');
    $js = (string)file_get_contents(dirname(__DIR__, 2) . '/src/assets/dist/js/trace.js');

    // Forced colors drop box shadows but draw a transparent outline in the system colour.
    expect($css)->toMatch('/\.hc-chart:focus-visible \.hc-chart-col--active \{[^}]*outline: 2px solid transparent;/')
        ->and($js)->toContain('if (event.altKey || event.ctrlKey || event.metaKey) {');
});

it('escapes a hostile user name in the Impact sub-line and the users table', function() {
    $id = errorPageTestError(['userCount' => 1]);
    $user = errorPageTestUserRow($id, 'hostile', 1, CarbonImmutable::now('UTC'));
    // The friendly name the page shows is the first name, falling back to the username.
    Db::update(Table::USERS, ['firstName' => '<b>"x"</b>', 'fullName' => '<b>"x"</b>'], ['id' => $user->id]);
    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;

    expect($html)->not->toContain('<b>"x"</b>')
        ->and(errorPageTestXpath($html, '//*[@data-hc-impact-users]'))->toBe(['<b>"x"</b>'])
        ->and(errorPageTestXpath($html, '//*[@data-hc-impact-users]/b'))->toBe([])
        ->and(errorPageTestAttr($html, '//*[@id="hc-affected-users"]//a[contains(@aria-label, "occurrence")]', 'aria-label'))->toBe(['<b>"x"</b>: 1 occurrence'])
        ->and(errorPageTestXpath($html, '//*[@id="hc-affected-users"]//b'))->toBe([]);
});

it('shows Where as plain text, not a link, when no pages were recorded', function() {
    $id = errorPageTestError();
    Db::delete(ErrorTagRecord::tableName(), ['errorId' => $id]);
    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;

    expect(errorPageTestXpath($html, '//*[@data-hc-impact="where"]//span[contains(@class, "hc-impact-value")]'))->toBe(['No pages recorded'])
        ->and(errorPageTestXpath($html, '//*[@data-hc-impact="where"]//a'))->toBe([])
        ->and(errorPageTestXpath($html, '//*[@data-hc-impact-link="where"]'))->toBe([]);
});

it('starts the breadcrumb with the plugin name, or Hiccup when none is set', function(string $setting, string $crumb) {
    Hiccup::getInstance()->getSettings()->pluginName = $setting;
    $id = errorPageTestError();
    $this->actingAs($this->viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;

    expect(errorPageTestXpath($html, '//ul[@id="crumb-list"]/li[1]'))->toBe([$crumb]);
})->with([
    'renamed' => ['Site Problems', 'Site Problems'],
    'empty' => ['', 'Hiccup'],
]);

it('clamps a long SQL statement to four lines and offers the toggle, and leaves a short one whole', function() {
    $rows = implode(",\n", array_map(fn(int $row) => "($row, 'row $row')", range(1, 12)));
    $long = errorPageTestError(['class' => 'yii\\db\\Exception', 'message' => "SQLSTATE[22003]: Numeric value out of range: 1264 Out of range value for column 'sortOrder' at row 1\nThe SQL being executed was: INSERT INTO `widgets` (`sortOrder`, `label`) VALUES " . $rows]);
    $short = errorPageTestError(['class' => 'yii\\db\\Exception', 'message' => "SQLSTATE[22003]: Numeric value out of range: 1264 Out of range value for column 'sortOrder' at row 1\nThe SQL being executed was: DELETE FROM `widgets` WHERE `id` = 1"]);
    $this->actingAs($this->viewer);
    $panels = array_map(fn(int $id) => pageScriptsTestCut($this->get('admin/hiccup/errors/' . $id)->assertOk()->content, ['//section[@id="hc-exception"]']), [$long, $short]);
    $state = '(function() {'
        . ' var pre = document.getElementById("hc-exception-sql"), code = pre.querySelector("code"), button = document.querySelector("[aria-controls=hc-exception-sql]");'
        . ' return { clamped: pre.classList.contains("hc-clamped"), lines: Math.round(code.clientHeight / parseFloat(getComputedStyle(code).lineHeight)),'
        . ' hidden: button.hidden, expanded: button.getAttribute("aria-expanded"), label: button.textContent, errors: window.pageErrors || [] }; })()';
    $browser = pageScriptsTestBrowser();

    try {
        $results = array_map(function(string $panel) use ($browser, $state) {
            $page = pageScriptsTestOpen($browser, pageScriptsTestDocument(pageScriptsTestCpStyles() . '<script>window.addEventListener("error", function(e) { (window.pageErrors = window.pageErrors || []).push(e.message); });</script>' . $panel, [
                pageScriptsTestScript('trace.js'),
            ]));
            $before = pageScriptsTestEval($page, $state);
            pageScriptsTestEval($page, 'document.querySelector("[aria-controls=hc-exception-sql]").click()');

            return [$before, pageScriptsTestEval($page, $state)];
        }, $panels);
    } finally {
        $browser->close();
    }

    [[$closed, $open], [$whole]] = $results;

    expect($closed)->toMatchArray(['clamped' => true, 'lines' => 4, 'hidden' => false, 'expanded' => 'false', 'label' => 'Show full SQL statement', 'errors' => []])
        ->and($open)->toMatchArray(['clamped' => false, 'hidden' => false, 'expanded' => 'true', 'label' => 'Show less'])
        ->and($open['lines'])->toBeGreaterThan(4)
        ->and($whole)->toMatchArray(['clamped' => false, 'hidden' => true, 'errors' => []])
        ->and($whole['lines'])->toBeLessThanOrEqual(4);
});
