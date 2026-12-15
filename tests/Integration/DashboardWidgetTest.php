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
use craft\helpers\UrlHelper;
use craft\services\UserPermissions;
use johnhenry\hiccup\controllers\ErrorsController;
use johnhenry\hiccup\Hiccup;
use johnhenry\hiccup\helpers\ErrorHeading;
use johnhenry\hiccup\helpers\TimeLabel;
use johnhenry\hiccup\records\ActivityRecord;
use johnhenry\hiccup\records\ErrorDayRecord;
use johnhenry\hiccup\records\ErrorRecord;
use johnhenry\hiccup\records\ErrorTagRecord;
use johnhenry\hiccup\services\Inbox;
use johnhenry\hiccup\storage\DbErrorStore;
use johnhenry\hiccup\widgets\HiccupWidget;
use johnhenry\hiccupcore\Source;
use johnhenry\hiccupcore\Status;
use johnhenry\hiccupcore\Visitor;
use yii\log\Logger;

beforeEach(function() {
    $this->originalEdition = Craft::$app->edition;
    Craft::$app->edition = CmsEdition::Pro;

    // The logger exports and empties its buffer once it holds `flushInterval` messages, which can
    // land between a warning and the test reading it, so each test starts with an empty buffer.
    Craft::getLogger()->flush();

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

    Craft::$app->getCache()->delete(Inbox::UNRESOLVED_COUNT_CACHE_KEY);
});

afterEach(function() {
    Craft::$app->set('userPermissions', $this->originalPermissions);
    Craft::$app->edition = $this->originalEdition;
    Hiccup::getInstance()->set('inbox', new Inbox());
});

/**
 * Saves a non-admin control panel user holding the given permissions, and signs them in.
 *
 * @param ArrayObject<int, string[]> $grants The stand-in permission store.
 * @param string[] $permissions The permission names.
 * @return User The user.
 */
function dashboardWidgetTestUser(ArrayObject $grants, array $permissions = [ErrorsController::PERMISSION_VIEW]): User
{
    $user = new User();
    $user->username = 'widget-test-' . StringHelper::randomString(10);
    $user->email = $user->username . '@example.test';

    expect(Craft::$app->getElements()->saveElement($user))->toBeTrue();

    $grants[$user->id] = array_merge(['accessCp'], $permissions);
    test()->actingAs(fn() => $user);

    return $user;
}

/**
 * Inserts an unresolved web error, first seen 60 days ago and last seen an hour ago, and returns its id.
 *
 * @param array<string, mixed> $attributes Column overrides. Dates may be CarbonImmutable.
 * @return int The error id.
 */
function dashboardWidgetTestError(array $attributes = []): int
{
    $now = CarbonImmutable::now('UTC');

    foreach ($attributes as $name => $value) {
        if ($value instanceof DateTimeInterface) {
            $attributes[$name] = Db::prepareDateForDb($value);
        }
    }

    Db::insert(ErrorRecord::tableName(), array_merge([
        'fingerprint' => sha1(StringHelper::randomString(20)),
        'class' => 'App\\Dashboard\\DialException',
        'message' => 'The dial spun',
        'file' => 'modules/dashboard/Dial.php',
        'line' => 9,
        'source' => Source::WEB,
        'environment' => 'test',
        'status' => Status::UNRESOLVED,
        'count' => 1,
        'firstSeen' => Db::prepareDateForDb($now->subDays(60)),
        'lastSeen' => Db::prepareDateForDb($now->subHour()),
        'lastFrames' => '[]',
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
 * @param int|null $people The occurrences from people; all of them when null. Zero for a console or queue error, as the store counts it.
 * @param int $bots The occurrences from bots.
 * @param int $system The console, queue and log occurrences.
 * @return void
 */
function dashboardWidgetTestDay(int $errorId, int $daysAgo, int $count, ?int $people = null, int $bots = 0, int $system = 0): void
{
    Db::insert(ErrorDayRecord::tableName(), [
        'errorId' => $errorId,
        'day' => CarbonImmutable::now('UTC')->startOfDay()->subDays($daysAgo)->format('Y-m-d'),
        'count' => $count,
        'people' => $people ?? $count - $bots - $system,
        'bots' => $bots,
        'system' => $system,
    ]);
}

/**
 * Loads an HTML fragment for XPath queries.
 *
 * @param string $html The fragment.
 * @return DOMXPath
 */
function dashboardWidgetTestDom(string $html): DOMXPath
{
    $document = new DOMDocument();
    libxml_use_internal_errors(true);
    $document->loadHTML('<html><head><meta charset="utf-8"></head><body>' . $html . '</body></html>');
    libxml_clear_errors();

    return new DOMXPath($document);
}

/**
 * Returns a node's visible text, leaving out visually hidden parts, with whitespace collapsed.
 *
 * @param DOMNode $node The node.
 * @return string
 */
function dashboardWidgetTestVisible(DOMNode $node): string
{
    $text = '';

    foreach ($node->childNodes as $child) {
        if ($child instanceof DOMElement && str_contains(' ' . $child->getAttribute('class') . ' ', ' visually-hidden ')) {
            continue;
        }

        $text .= $child instanceof DOMElement ? dashboardWidgetTestVisible($child) : $child->textContent;
    }

    return trim((string)preg_replace('/\s+/u', ' ', $text));
}

/**
 * Returns the text of each node an XPath query matches, with whitespace collapsed.
 *
 * @param string $html The fragment.
 * @param string $query The XPath query.
 * @return string[]
 */
function dashboardWidgetTestXpath(string $html, string $query): array
{
    $texts = [];

    foreach (dashboardWidgetTestDom($html)->query($query) as $node) {
        $texts[] = trim((string)preg_replace('/\s+/u', ' ', $node->textContent));
    }

    return $texts;
}

/**
 * Returns a link's query parameters.
 *
 * @param string $href The link.
 * @return array<string, string>
 */
function dashboardWidgetTestQuery(string $href): array
{
    parse_str((string)parse_url(html_entity_decode($href), PHP_URL_QUERY), $params);
    unset($params[Craft::$app->getConfig()->getGeneral()->pathParam]);

    return $params;
}

/**
 * Returns each headline figure's visible label and value, by its key.
 *
 * @param string $html The widget body.
 * @return array<string, string> "{label}: {value}" by key.
 */
function dashboardWidgetTestFigures(string $html): array
{
    $xpath = dashboardWidgetTestDom($html);
    $figures = [];

    foreach ($xpath->query('//*[@data-hc-widget-figures]/div[@data-hc-widget-figure]') as $figure) {
        $figures[$figure->getAttribute('data-hc-widget-figure')] = dashboardWidgetTestVisible($xpath->query('dt', $figure)->item(0))
            . ': ' . dashboardWidgetTestVisible($xpath->query('dd', $figure)->item(0));
    }

    return $figures;
}

/**
 * Returns what the widget chart's info icon and its accessible description say: the four parts of the key, the time scope and how to read it.
 *
 * @param bool $hourly Whether the chart is the 24 hour one.
 * @return string
 */
function dashboardWidgetTestChartHelp(bool $hourly = false): string
{
    return 'People are signed-in and likely-human visitors. Bots are known bots and possible bots.'
        . ' Other counts occurrences in console commands, queue jobs and logged errors, which have no visitor.'
        . ' Not classified covers occurrences whose daily count has no visitor type, such as those counted before visitors were classified. '
        . ($hourly
            ? 'The last bar covers the current hour so far. Hover over a bar, or focus the chart and use the arrow keys, to read each hour.'
            : 'Days run from midnight to midnight UTC. Today is a partial day, so its bar and the figures count only what came in so far. Hover over a bar, or focus the chart and use the arrow keys, to read each day.');
}

/**
 * Returns the warnings logged under the plugin's category.
 *
 * @return string[]
 */
function dashboardWidgetTestWarnings(): array
{
    $warnings = [];

    foreach (Craft::getLogger()->messages as $message) {
        if ($message[1] === Logger::LEVEL_WARNING && $message[2] === 'hiccup') {
            $warnings[] = (string)$message[0];
        }
    }

    return $warnings;
}

it('is registered as a dashboard widget type', function() {
    expect(Craft::$app->getDashboard()->getAllWidgetTypes())->toContain(HiccupWidget::class);
});

it('is offered only to users who may view the inbox', function() {
    dashboardWidgetTestUser($this->grants);
    $viewer = HiccupWidget::isSelectable();
    dashboardWidgetTestUser($this->grants, []);

    expect($viewer)->toBeTrue()
        ->and(HiccupWidget::isSelectable())->toBeFalse();
});

it('renders nothing for a user who lost the view permission', function() {
    dashboardWidgetTestError();
    dashboardWidgetTestUser($this->grants, []);

    expect((new HiccupWidget())->getBodyHtml())->toBeNull();
});

it('names itself, takes a custom title and spans at most two columns', function() {
    expect((new HiccupWidget())->getTitle())->toBe('Hiccup')
        ->and((new HiccupWidget(['title' => 'Commerce errors']))->getTitle())->toBe('Commerce errors')
        ->and((new HiccupWidget(['title' => '   ']))->getTitle())->toBe('Hiccup')
        ->and(HiccupWidget::displayName())->toBe('Hiccup')
        ->and(HiccupWidget::maxColspan())->toBe(2);
});

it('shows the unresolved, new and occurrence figures, the first two linked to the inbox', function() {
    $now = CarbonImmutable::now('UTC');
    dashboardWidgetTestDay(dashboardWidgetTestError(['firstSeen' => $now->subDays(2)]), 1, 1200);
    dashboardWidgetTestDay(dashboardWidgetTestError(['firstSeen' => $now->subDays(3)]), 2, 34);
    dashboardWidgetTestDay(dashboardWidgetTestError(), 10, 99);

    for ($i = 0; $i < 2; $i++) {
        dashboardWidgetTestError();
    }

    dashboardWidgetTestDay(dashboardWidgetTestError(['status' => Status::RESOLVED, 'firstSeen' => $now->subDay()]), 0, 50);
    dashboardWidgetTestUser($this->grants);

    $html = (string)(new HiccupWidget(['id' => 42]))->getBodyHtml();
    $xpath = dashboardWidgetTestDom($html);
    $new = $xpath->query('//a[@data-hc-widget-link="new"]')->item(0);
    $unresolved = $xpath->query('//a[@data-hc-widget-link="unresolved"]')->item(0);

    expect(dashboardWidgetTestFigures($html))->toBe([
        'unresolved' => 'Unresolved: 5',
        'new' => 'New · 7 days: 2',
        'occurrences' => 'Occurrences · 7 days: 1,234',
    ])
        // The short label is hidden from screen readers, which read the period in words instead.
        ->and(dashboardWidgetTestXpath($html, '//*[@data-hc-widget-figures]//dt/span[@aria-hidden="true"]'))->toBe(['New · 7 days', 'Occurrences · 7 days'])
        ->and(dashboardWidgetTestXpath($html, '//*[@data-hc-widget-figures]//dt/span[@class="visually-hidden"]'))->toBe(['New in the last 7 days', 'Occurrences in the last 7 days'])
        ->and($xpath->query('//*[@data-hc-widget-figures]')->item(0)->nodeName)->toBe('dl')
        ->and(trim((string)preg_replace('/\s+/', ' ', $new->textContent)))->toBe('2 new in the last 7 days (unresolved errors, newest first)')
        ->and($new->getAttribute('title'))->toBe('Unresolved errors, newest first')
        ->and(trim((string)preg_replace('/\s+/', ' ', $unresolved->textContent)))->toBe('5 unresolved in total')
        ->and($new->getAttribute('href'))->toBe(UrlHelper::cpUrl('hiccup/unresolved', ['sort' => 'firstSeen']))
        ->and($unresolved->getAttribute('href'))->toBe(UrlHelper::cpUrl('hiccup/unresolved'))
        ->and(dashboardWidgetTestXpath($html, '//*[@data-hc-widget-figure="occurrences"]//a'))->toBe([]);
});

it('ends with a link to every unresolved error the widget counts', function(int $errors, string $text) {
    for ($i = 0; $i < $errors; $i++) {
        dashboardWidgetTestError();
    }

    dashboardWidgetTestUser($this->grants);

    $html = (string)(new HiccupWidget())->getBodyHtml();
    $link = dashboardWidgetTestDom($html)->query('//div[@class="hc-widget"]/p[last()]/a[@data-hc-widget-link="inbox"]')->item(0);

    expect(trim($link->textContent))->toBe($text)
        ->and($link->getAttribute('class'))->toBe('go')
        ->and($link->getAttribute('href'))->toBe(UrlHelper::cpUrl('hiccup/unresolved'));
})->with([
    'none' => [0, 'Open the inbox'],
    'one' => [1, 'View the unresolved error'],
    'several' => [3, 'View all 3 unresolved errors'],
]);

it('carries the plugin, where and bot filters on every link, and never the source', function() {
    dashboardWidgetTestError(['plugin' => 'commerce', 'cpCount' => 1]);
    dashboardWidgetTestUser($this->grants);

    $html = (string)(new HiccupWidget(['plugin' => 'commerce', 'where' => 'cp', 'hideBots' => true]))->getBodyHtml();
    $xpath = dashboardWidgetTestDom($html);
    $href = fn(string $link) => dashboardWidgetTestQuery($xpath->query('//a[@data-hc-widget-link="' . $link . '"]/@href')->item(0)->nodeValue);

    expect($href('new'))->toEqualCanonicalizing(['sort' => 'firstSeen', 'plugin' => 'commerce', 'where' => 'cp', 'hideBots' => '1'])
        ->and($href('unresolved'))->toEqualCanonicalizing(['plugin' => 'commerce', 'where' => 'cp', 'hideBots' => '1'])
        ->and($href('inbox'))->toEqualCanonicalizing(['plugin' => 'commerce', 'where' => 'cp', 'hideBots' => '1']);
});

it('shows the figures as plain text when a source is set, and says the inbox link shows every source', function() {
    dashboardWidgetTestError(['firstSeen' => CarbonImmutable::now('UTC')->subDay()]);
    dashboardWidgetTestUser($this->grants);

    $html = (string)(new HiccupWidget(['source' => Source::WEB, 'plugin' => 'commerce']))->getBodyHtml();
    $xpath = dashboardWidgetTestDom($html);
    $inbox = $xpath->query('//a[@data-hc-widget-link="inbox"]')->item(0);

    expect(dashboardWidgetTestXpath($html, '//*[@data-hc-widget-figures]//a'))->toBe([])
        ->and(dashboardWidgetTestFigures($html))->toMatchArray(['unresolved' => 'Unresolved: 0', 'new' => 'New · 7 days: 0'])
        ->and(trim($inbox->textContent))->toBe('View unresolved errors from every source')
        ->and(dashboardWidgetTestQuery($inbox->getAttribute('href')))->toBe(['plugin' => 'commerce']);
});

it('lists each error with its link, period count, chip and last seen time', function() {
    $now = CarbonImmutable::now('UTC');
    $new = dashboardWidgetTestError(['message' => 'Brand new', 'firstSeen' => $now->subDays(2), 'lastSeen' => $now->subMinutes(30)]);
    dashboardWidgetTestDay($new, 2, 3);
    $reopened = dashboardWidgetTestError(['message' => 'Came back', 'lastSeen' => $now->subHours(2)]);
    dashboardWidgetTestDay($reopened, 1, 2);
    Db::insert(ActivityRecord::tableName(), ['errorId' => $reopened, 'action' => DbErrorStore::ACTION_REOPENED, 'dateCreated' => Db::prepareDateForDb($now->subDay())]);
    $old = dashboardWidgetTestError(['message' => 'Old faithful', 'lastSeen' => $now->subHours(3)]);
    dashboardWidgetTestDay($old, 0, 1);
    dashboardWidgetTestUser($this->grants);

    $html = (string)(new HiccupWidget())->getBodyHtml();
    $rows = '//li[@data-hc-widget-error]';
    $xpath = dashboardWidgetTestDom($html);
    $times = $xpath->query($rows . '//time/@datetime');
    $visible = fn(string $query) => array_map(fn(DOMNode $node) => dashboardWidgetTestVisible($node), iterator_to_array($xpath->query($query)));

    expect(dashboardWidgetTestXpath($html, $rows . '/div/a'))->toBe(['Brand new', 'Came back', 'Old faithful'])
        ->and(array_map(fn(DOMAttr $href) => $href->nodeValue, iterator_to_array(dashboardWidgetTestDom($html)->query($rows . '/div/a/@href'))))->toBe([
            UrlHelper::cpUrl('hiccup/errors/' . $new),
            UrlHelper::cpUrl('hiccup/errors/' . $reopened),
            UrlHelper::cpUrl('hiccup/errors/' . $old),
        ])
        // The chip follows the heading on the first line: a short "New" that a screen reader hears with its period.
        ->and($visible($rows . '/*[contains(@class, "hc-widget-title")]'))->toBe(['Brand new New', 'Came back Reopened', 'Old faithful'])
        ->and(dashboardWidgetTestXpath($html, $rows . '/div/*[contains(@class, "hc-chip")]'))->toBe(['New in the last 7 days', 'Reopened'])
        ->and(dashboardWidgetTestXpath($html, $rows . '//*[@data-hc-widget-state]/@data-hc-widget-state'))->toBe(['new', 'reopened'])
        ->and($visible($rows . '/*[@data-hc-widget-meta]'))->toBe([
            'DialException · Dial.php:9',
            'DialException · Dial.php:9',
            'DialException · Dial.php:9',
        ])
        ->and($visible($rows . '/*[@data-hc-widget-count]'))->toBe(['3', '2', '1'])
        ->and(dashboardWidgetTestXpath($html, $rows . '/*[@data-hc-widget-count]'))->toBe(['3 occurrences in the last 7 days', '2 occurrences in the last 7 days', '1 occurrence in the last 7 days'])
        ->and($visible($rows . '[1]/*[@data-hc-widget-seen]'))->toBe(['30 min ago'])
        ->and(dashboardWidgetTestXpath($html, $rows . '[1]/*[@data-hc-widget-seen]'))->toBe(['Last seen 30 min ago (' . TimeLabel::exact($now->subMinutes(30)) . ')'])
        // The exact time is visually hidden text; a title would repeat it to a screen reader.
        ->and(dashboardWidgetTestXpath($html, $rows . '//time[@title]'))->toBe([])
        ->and($times->length)->toBe(3)
        ->and(strtotime($times->item(0)->nodeValue))->toBe($now->subMinutes(30)->getTimestamp())
        ->and($visible('//h3[@data-hc-widget-caption]'))->toBe(['Recent errors'])
        ->and(dashboardWidgetTestXpath($html, '//h3[@data-hc-widget-caption]'))->toBe(['Recent errors, seen in the last 7 days, new and reopened first'])
        ->and(dashboardWidgetTestXpath($html, '//ol[@aria-labelledby="' . $xpath->query('//h3[@data-hc-widget-caption]/@id')->item(0)->nodeValue . '"]'))->toHaveCount(1);
});

it('heads the list by its order', function(string $order, string $visible, string $whole) {
    dashboardWidgetTestError();
    dashboardWidgetTestUser($this->grants);

    $html = (string)(new HiccupWidget(['order' => $order, 'period' => '30d']))->getBodyHtml();
    $heading = dashboardWidgetTestDom($html)->query('//h3[@data-hc-widget-caption]')->item(0);

    expect(dashboardWidgetTestVisible($heading))->toBe($visible)
        ->and(trim((string)preg_replace('/\s+/', ' ', $heading->textContent)))->toBe($whole)
        // Craft's own small heading style, under a rule that parts the list from the chart.
        ->and($heading->getAttribute('class'))->toBe('h6 hc-widget-list-heading');
})->with([
    'new first' => ['new', 'Recent errors', 'Recent errors, seen in the last 30 days, new and reopened first'],
    'most frequent' => ['count', 'Most frequent', 'Most frequent, seen in the last 30 days, most frequent first'],
    'most recent' => ['recent', 'Most recent', 'Most recent, seen in the last 30 days, most recent first'],
]);

it('names every filter in use over the figures, and nothing without one', function() {
    dashboardWidgetTestError(['plugin' => 'commerce', 'cpCount' => 1]);
    dashboardWidgetTestUser($this->grants);
    $label = Hiccup::getInstance()->getInbox()->getPluginLabel('commerce');

    $filtered = (string)(new HiccupWidget(['plugin' => 'commerce', 'where' => 'cp', 'source' => Source::WEB, 'hideBots' => true]))->getBodyHtml();
    $plugin = (string)(new HiccupWidget(['plugin' => 'commerce']))->getBodyHtml();
    $none = (string)(new HiccupWidget())->getBodyHtml();

    expect(dashboardWidgetTestXpath($filtered, '//div[@class="hc-widget"]/*[1][@data-hc-widget-filters]'))->toBe(["Filtered to: $label · Control panel · Web requests · Bot-only errors hidden"])
        ->and(dashboardWidgetTestXpath($plugin, '//*[@data-hc-widget-filters]'))->toBe(["Filtered to: $label"])
        ->and(dashboardWidgetTestXpath($none, '//*[@data-hc-widget-filters]'))->toBe([]);
});

it('heads each row as the inbox does, with the class and the file without their folders', function() {
    $now = CarbonImmutable::now('UTC');
    dashboardWidgetTestError([
        'class' => 'johnhenry\\shop\\services\\ProductsException',
        'message' => "Product 42 not found\nin the catalogue",
        'file' => 'vendor/johnhenry/craft-shop/src/services/ServicesTrait.php',
        'line' => 118,
        'lastSeen' => $now->subMinutes(10),
    ]);
    dashboardWidgetTestError(['class' => 'log:commerce', 'message' => '', 'file' => '', 'line' => 0, 'lastSeen' => $now->subMinutes(20)]);
    dashboardWidgetTestError(['class' => 'Twig\\Error\\RuntimeError', 'message' => 'Boom', 'file' => 'templates:_shop/cart.twig', 'line' => 4, 'lastSeen' => $now->subMinutes(30)]);
    dashboardWidgetTestError(['message' => '<b>x</b> ' . str_repeat('very long message ', 20), 'file' => 'C:\\sites\\shop\\Dial.php', 'lastSeen' => $now->subMinutes(40)]);
    dashboardWidgetTestUser($this->grants);

    $html = (string)(new HiccupWidget(['order' => 'recent']))->getBodyHtml();
    $rows = '//li[@data-hc-widget-error]';
    $headings = dashboardWidgetTestXpath($html, $rows . '/div/a');

    expect(array_slice($headings, 0, 3))->toBe(['Product 42 not found', 'Logged error: commerce', 'Boom'])
        ->and($headings[3])->toBe(ErrorHeading::errorHeading(['class' => 'App\\Dashboard\\DialException', 'message' => '<b>x</b> ' . str_repeat('very long message ', 20)]))
        ->and(mb_strlen($headings[3]))->toBeLessThanOrEqual(ErrorHeading::MAX_LENGTH)
        ->and($html)->not->toContain('<b>x</b>')
        ->and(dashboardWidgetTestXpath($html, $rows . '//*[@data-hc-widget-class]'))->toBe(['ProductsException', 'Log category commerce', 'RuntimeError', 'DialException'])
        ->and(dashboardWidgetTestXpath($html, $rows . '//*[@data-hc-widget-location]'))->toBe(['ServicesTrait.php:118', '_shop/cart.twig:4', 'Dial.php:9'])
        ->and(dashboardWidgetTestXpath($html, $rows . '[2]/*[@data-hc-widget-meta]'))->toBe(['Log category commerce']);
});

it('says when nothing was new, or nothing was seen, in the period', function(string $order, string $empty) {
    dashboardWidgetTestError(['lastSeen' => CarbonImmutable::now('UTC')->subDays(20)]);
    dashboardWidgetTestUser($this->grants);

    $html = (string)(new HiccupWidget(['order' => $order]))->getBodyHtml();

    expect(dashboardWidgetTestXpath($html, '//*[@data-hc-widget-empty]'))->toBe([$empty])
        ->and(dashboardWidgetTestXpath($html, '//li[@data-hc-widget-error]'))->toBe([])
        ->and(dashboardWidgetTestXpath($html, '//a[@data-hc-widget-link]'))->toHaveCount(3)
        ->and(dashboardWidgetTestXpath($html, '//*[@data-hc-chart]'))->toBe([]);
})->with([
    'new first' => ['new', 'No new errors in the last 7 days.'],
    'most frequent' => ['count', 'No errors in the last 7 days.'],
    'most recent' => ['recent', 'No errors in the last 7 days.'],
]);

it('shows only the figures and the inbox link with no issues to list and the chart off', function() {
    $id = dashboardWidgetTestError(['firstSeen' => CarbonImmutable::now('UTC')->subDay()]);
    dashboardWidgetTestDay($id, 0, 4);
    dashboardWidgetTestUser($this->grants);

    $html = (string)(new HiccupWidget(['limit' => 0, 'showChart' => false]))->getBodyHtml();
    $children = array_map(
        fn(DOMElement $node) => $node->nodeName . ($node->hasAttribute('class') ? '.' . $node->getAttribute('class') : ''),
        iterator_to_array(dashboardWidgetTestDom($html)->query('//div[@class="hc-widget"]/*')),
    );

    expect($children)->toBe(['dl.hc-widget-figures', 'p.hc-widget-footer'])
        ->and(dashboardWidgetTestFigures($html))->toBe([
            'unresolved' => 'Unresolved: 1',
            'new' => 'New · 7 days: 1',
            'occurrences' => 'Occurrences · 7 days: 4',
        ])
        ->and(dashboardWidgetTestXpath($html, '//a[@data-hc-widget-link="inbox"]'))->toBe(['View the unresolved error']);
});

it('keeps the chart with no issues to list', function() {
    $id = dashboardWidgetTestError();
    dashboardWidgetTestDay($id, 0, 4);
    dashboardWidgetTestUser($this->grants);

    $html = (string)(new HiccupWidget(['limit' => 0]))->getBodyHtml();

    expect(dashboardWidgetTestXpath($html, '//*[@data-hc-chart]'))->toHaveCount(1)
        ->and(dashboardWidgetTestXpath($html, '//li[@data-hc-widget-error]'))->toBe([])
        ->and(dashboardWidgetTestXpath($html, '//*[@data-hc-widget-empty]'))->toBe([]);
});

it('leaves out the count when an error has no occurrences counted in the period', function() {
    $now = CarbonImmutable::now('UTC');
    dashboardWidgetTestError(['message' => 'Uncounted', 'lastSeen' => $now->subHours(2)]);
    dashboardWidgetTestUser($this->grants);

    $xpath = dashboardWidgetTestDom((string)(new HiccupWidget(['order' => 'recent']))->getBodyHtml());
    $relative = TimeLabel::relative($now->subHours(2));

    expect($xpath->query('//li[@data-hc-widget-error]/*[@data-hc-widget-count]')->length)->toBe(0)
        ->and(dashboardWidgetTestVisible($xpath->query('//li[@data-hc-widget-error]/*[@data-hc-widget-seen]')->item(0)))
        ->toBe(mb_strtoupper(mb_substr($relative, 0, 1)) . mb_substr($relative, 1));
});

it('heads the row with the class in words when the message is empty', function() {
    dashboardWidgetTestError(['message' => '']);
    dashboardWidgetTestUser($this->grants);

    expect(dashboardWidgetTestXpath((string)(new HiccupWidget())->getBodyHtml(), '//a[contains(@class, "hc-widget-message")]'))->toBe(['Dial exception']);
});

it('shows the shared chart with its own hint, or none when switched off', function() {
    $id = dashboardWidgetTestError();
    dashboardWidgetTestDay($id, 0, 4);
    dashboardWidgetTestDay($id, 3, 2);
    dashboardWidgetTestUser($this->grants);

    $view = Craft::$app->getView();
    $view->js = [];
    $on = (string)(new HiccupWidget(['id' => 42]))->getBodyHtml();
    $js = implode("\n", array_merge(...array_values(array_map('array_values', $view->js))));
    $off = (string)(new HiccupWidget(['id' => 43, 'showChart' => false]))->getBodyHtml();

    expect(dashboardWidgetTestXpath($on, '//div[@data-hc-chart][@role="group"]'))->toHaveCount(1)
        ->and(dashboardWidgetTestXpath($on, '//p[@id="hc-widget-42-chart-hint"][@data-hc-chart-hint][@class="hc-chart-hint visually-hidden"]'))->toBe([dashboardWidgetTestChartHelp()])
        ->and(dashboardWidgetTestXpath($on, '//*[@id="hc-chart-hint"]'))->toBe([])
        ->and(dashboardWidgetTestXpath($on, '//table[@data-hc-chart-table]/caption'))->toBe(['Occurrences per day over the last 7 days (UTC days).'])
        ->and(dashboardWidgetTestXpath($on, '//table[@data-hc-chart-table]/tbody/tr'))->toHaveCount(7)
        // The caption is for screen readers; the key, with the definitions and the instructions behind its info icon, is the one line on show.
        ->and(dashboardWidgetTestXpath($on, '//figcaption/span[@class="visually-hidden"]'))->toBe(['Occurrences per day over the last 7 days (UTC days).'])
        ->and(array_map(fn(DOMElement $node) => $node->getAttribute('class'), iterator_to_array(dashboardWidgetTestDom($on)->query('//figcaption/*'))))->toBe(['visually-hidden', 'hc-chart-key'])
        ->and(dashboardWidgetTestXpath($on, '//*[@data-hc-chart-totals]/li'))->toBe(['People 6'])
        ->and(dashboardWidgetTestXpath($on, '//figcaption//span[@class="info"]'))->toBe([dashboardWidgetTestChartHelp()])
        ->and(dashboardWidgetTestXpath($on, '//figure[@class="hc-chart-figure hc-chart-figure--compact"]'))->toHaveCount(1)
        ->and($on)->not->toContain('Total in chart')
        // A table can't shrink to the 1px of a hidden element, so a wrapper clips it in a one-column widget.
        ->and(dashboardWidgetTestXpath($on, '//div[@class="visually-hidden"]/table[@data-hc-chart-table]'))->toHaveCount(1)
        ->and(dashboardWidgetTestXpath($on, '//table[@data-hc-chart-table][contains(@class, "visually-hidden")]'))->toBe([])
        ->and($js)->toContain('Hiccup.initTrace(document.getElementById("hc-widget-42"))')
        ->and(dashboardWidgetTestXpath($off, '//*[@data-hc-chart]'))->toBe([]);
});

it('splits a web error\'s bars by visitor type, leaving out a type with none, and draws console and queue errors as counts only', function(string $source, int $people, int $total, array $legend) {
    $id = dashboardWidgetTestError(['source' => $source]);
    dashboardWidgetTestDay($id, 0, 4, $people === 0 ? 0 : null);
    dashboardWidgetTestDay($id, 2, 2, $people === 0 ? 0 : null);
    dashboardWidgetTestUser($this->grants);

    $html = (string)(new HiccupWidget(['source' => $source]))->getBodyHtml();

    expect(dashboardWidgetTestXpath($html, '//*[@data-hc-chart]//span[contains(@class, "hc-chart-bar--people")]'))->toHaveCount($people)
        ->and(dashboardWidgetTestXpath($html, '//*[@data-hc-chart]//span[contains(@class, "hc-chart-bar--total")]'))->toHaveCount($total)
        ->and(dashboardWidgetTestXpath($html, '//figcaption//*[contains(@class, "hc-chart-legend")]/li'))->toBe($legend)
        // A chart with no key still says what its days cover, behind the info icon and in its description.
        ->and(dashboardWidgetTestXpath($html, '//figcaption/span[@class="hc-chart-key"]/span[@class="info"]'))->toBe([dashboardWidgetTestChartHelp()])
        ->and(dashboardWidgetTestXpath($html, '//p[@data-hc-chart-hint]'))->toBe([dashboardWidgetTestChartHelp()])
        ->and(dashboardWidgetTestXpath($html, '//figcaption//ul'))->toHaveCount($legend === [] ? 0 : 1)
        ->and($html)->not->toContain('unsplit')
        ->and($html)->not->toContain('Not split');
})->with([
    'web' => [Source::WEB, 2, 0, ['People 6']],
    'console' => [Source::CONSOLE, 0, 2, []],
    'queue' => [Source::QUEUE, 0, 2, []],
]);

it('draws console, queue or log and not classified as their own labelled parts at the base of the split', function() {
    $web = dashboardWidgetTestError();
    $console = dashboardWidgetTestError(['source' => Source::CONSOLE]);
    dashboardWidgetTestDay($web, 0, 4, 2, 1);
    dashboardWidgetTestDay($console, 0, 2, 0, 0, 2);
    dashboardWidgetTestDay($web, 1, 4, 3, 1);
    dashboardWidgetTestUser($this->grants);

    $html = (string)(new HiccupWidget(['id' => 44]))->getBodyHtml();
    $now = CarbonImmutable::now('UTC');
    $todayLabel = 'Today, ' . TimeLabel::compactDay($now, 'UTC') . ' (UTC day so far)';
    $yesterdayLabel = TimeLabel::compactDay($now->subDay(), 'UTC');
    $today = '//*[@data-hc-chart]/div[last()]';
    $yesterday = '//*[@data-hc-chart]/div[last() - 1]';

    // A column lays its bars out top to bottom in source order, so the last one is the base.
    expect(dashboardWidgetTestXpath($html, $today . '/span/@class'))->toBe(['hc-chart-bar hc-chart-bar--unclassified', 'hc-chart-bar hc-chart-bar--system', 'hc-chart-bar hc-chart-bar--bots', 'hc-chart-bar hc-chart-bar--people'])
        ->and(dashboardWidgetTestXpath($html, '//div[@data-hc-chart][contains(concat(" ", @class, " "), " hc-chart--split ")]'))->toHaveCount(1)
        ->and(dashboardWidgetTestXpath($html, $today . '/@data-hc-chart-readout'))->toBe([$todayLabel . ': 6 occurrences, 2 from people, 1 from bots, 2 from console, queue or log, 1 not classified'])
        ->and(dashboardWidgetTestXpath($html, $yesterday . '/@data-hc-chart-readout'))->toBe([$yesterdayLabel . ': 4 occurrences, 3 from people, 1 from bots'])
        // Other is named in full for a screen reader, and kept apart from the occurrences not classified.
        ->and(array_map(fn(DOMElement $item) => dashboardWidgetTestVisible($item), iterator_to_array(dashboardWidgetTestDom($html)->query('//*[@data-hc-chart-totals]/li'))))->toBe(['People 5', 'Bots 2', 'Other 2', 'Not classified 1'])
        ->and(dashboardWidgetTestXpath($html, '//*[@data-hc-chart-totals]/li'))->toBe(['People 5', 'Bots 2', 'Other (console, queue or log) 2', 'Not classified 1'])
        ->and(dashboardWidgetTestXpath($html, '//figcaption//*[@data-hc-chart-legend="system"]/span[1]/@class'))->toBe(['hc-chart-swatch hc-chart-swatch--system'])
        ->and(dashboardWidgetTestXpath($html, '//figcaption//span[@class="info"]'))->toBe([dashboardWidgetTestChartHelp()])
        ->and(dashboardWidgetTestXpath($html, '//table[@data-hc-chart-table]/thead/tr/th'))->toBe(['Day (UTC)', 'Occurrences', 'People', 'Bots', 'Console, queue or log', 'Not classified', 'Events'])
        ->and(dashboardWidgetTestXpath($html, '//table[@data-hc-chart-table]/tbody/tr[last()]/*'))->toBe([$todayLabel, '6', '2', '1', '2', '1', ''])
        ->and(dashboardWidgetTestXpath($html, '//table[@data-hc-chart-table]/tbody/tr[last() - 1]/*'))->toBe([$yesterdayLabel, '4', '3', '1', '0', '0', '']);
});

it('leaves the remainder series out of a chart that splits every occurrence', function() {
    $web = dashboardWidgetTestError();
    dashboardWidgetTestDay($web, 0, 3, 2, 1);
    dashboardWidgetTestUser($this->grants);

    $html = (string)(new HiccupWidget(['id' => 45]))->getBodyHtml();

    expect(dashboardWidgetTestXpath($html, '//figcaption//*[@data-hc-chart-legend="system" or @data-hc-chart-legend="unclassified"]'))->toBe([])
        ->and(dashboardWidgetTestXpath($html, '//*[@data-hc-chart-totals]/li'))->toBe(['People 2', 'Bots 1'])
        ->and(dashboardWidgetTestXpath($html, '//table[@data-hc-chart-table]/thead/tr/th'))->toBe(['Day (UTC)', 'Occurrences', 'People', 'Bots', 'Events'])
        ->and(dashboardWidgetTestXpath($html, '//*[@data-hc-chart]/div[last()]/@data-hc-chart-readout'))->toBe(['Today, ' . TimeLabel::compactDay(CarbonImmutable::now('UTC'), 'UTC') . ' (UTC day so far): 3 occurrences, 2 from people, 1 from bots']);
});

it('reads the last 24 hours by the hour, in the viewer’s time zone as the error page does', function() {
    $now = CarbonImmutable::now('UTC');
    $id = dashboardWidgetTestError(['firstSeen' => $now->subHours(2), 'lastSeen' => $now->subHours(2)]);
    Db::insert(DbErrorStore::HOURS_TABLE, ['errorId' => $id, 'hour' => Db::prepareDateForDb($now->subHours(2)->startOfHour()), 'count' => 1, 'people' => 1, 'bots' => 0]);
    dashboardWidgetTestUser($this->grants);

    $html = (string)(new HiccupWidget(['period' => '24h']))->getBodyHtml();
    $zone = TimeLabel::viewerZoneLabel();

    expect(dashboardWidgetTestFigures($html))->toBe([
        'unresolved' => 'Unresolved: 1',
        'new' => 'New · 24 hours: 1',
        'occurrences' => 'Occurrences · 24 hours: 1',
    ])
        ->and(dashboardWidgetTestXpath($html, '//table[@data-hc-chart-table]/caption'))->toBe(['Occurrences per hour over the last 24 hours, ' . $zone . '.'])
        ->and(dashboardWidgetTestXpath($html, '//table[@data-hc-chart-table]/thead/tr/th[1]'))->toBe(['Hour (' . $zone . ')'])
        ->and(dashboardWidgetTestXpath($html, '//table[@data-hc-chart-table]/tbody/tr[last()]/th'))->toBe([TimeLabel::compact($now->startOfHour()) . ' (hour so far)'])
        ->and(dashboardWidgetTestXpath($html, '//table[@data-hc-chart-table]/tbody/tr[last() - 1]/th'))->toBe([TimeLabel::compact($now->startOfHour()->subHour())])
        ->and(dashboardWidgetTestXpath($html, '//div[contains(@class, "hc-chart-axis")]/span[last()]'))->toBe([TimeLabel::compact($now->startOfHour())])
        ->and(dashboardWidgetTestXpath($html, '//figcaption//span[@class="info"]'))->toBe([dashboardWidgetTestChartHelp(true)])
        ->and(dashboardWidgetTestXpath($html, '//p[@data-hc-chart-hint]'))->toBe([dashboardWidgetTestChartHelp(true)])
        ->and(dashboardWidgetTestXpath($html, '//table[@data-hc-chart-table]/tbody/tr'))->toHaveCount(24);
});

it('keeps the chart on the widget\'s own period and look, whatever the age of the errors behind it', function() {
    $now = CarbonImmutable::now('UTC');
    $id = dashboardWidgetTestError(['firstSeen' => $now->subDays(3)]);
    dashboardWidgetTestDay($id, 0, 4);
    dashboardWidgetTestUser($this->grants);

    $html = (string)(new HiccupWidget(['id' => 46, 'period' => '30d']))->getBodyHtml();
    $days = dashboardWidgetTestXpath($html, '//table[@data-hc-chart-table]/tbody/tr/th');

    expect($days)->toHaveCount(30)
        ->and($days[29] ?? '')->toBe('Today, ' . TimeLabel::compactDay($now, 'UTC') . ' (UTC day so far)')
        ->and($days[28] ?? '')->toBe(TimeLabel::compactDay($now->subDay(), 'UTC'))
        ->and(dashboardWidgetTestXpath($html, '//table[@data-hc-chart-table]/caption'))->toBe(['Occurrences per day over the last 30 days (UTC days).'])
        ->and(dashboardWidgetTestXpath($html, '//div[contains(@class, "hc-chart-axis")]/span'))->toHaveCount(4)
        ->and(dashboardWidgetTestXpath($html, '//div[contains(@class, "hc-chart-axis")]/span[last()]'))->toBe(['Today'])
        ->and(dashboardWidgetTestXpath($html, '//div[contains(@class, "hc-chart-axis")]/span[1]'))->toBe([TimeLabel::compactDay($now->subDays(29), 'UTC')])
        ->and(dashboardWidgetTestXpath($html, '//*[@data-hc-chart-totals]/li'))->toBe(['People 4'])
        ->and(dashboardWidgetTestXpath($html, '//figure/*[last()]/preceding-sibling::figcaption[@class="hc-chart-caption"]'))->toHaveCount(1)
        ->and(dashboardWidgetTestXpath($html, '//p[@data-hc-chart-hint][@class="hc-chart-hint visually-hidden"]'))->toHaveCount(1)
        ->and($html)->not->toContain('hc-chart-figure--page');
});

it('captions the chart with the days it draws when retention keeps fewer than the period', function() {
    Hiccup::getInstance()->getSettings()->retentionDays = 14;
    $id = dashboardWidgetTestError(['firstSeen' => CarbonImmutable::now('UTC')->subDays(3)]);
    dashboardWidgetTestDay($id, 0, 4);
    dashboardWidgetTestUser($this->grants);

    $html = (string)(new HiccupWidget(['id' => 47, 'period' => '30d']))->getBodyHtml();

    expect(dashboardWidgetTestXpath($html, '//table[@data-hc-chart-table]/tbody/tr/th'))->toHaveCount(14)
        ->and(dashboardWidgetTestXpath($html, '//table[@data-hc-chart-table]/caption'))->toBe(['Occurrences per day over the last 14 days (UTC days).']);
});

it('labels the hours for a viewer whose zone is half an hour off UTC, as the error page does', function() {
    $now = CarbonImmutable::now('UTC');
    $id = dashboardWidgetTestError(['firstSeen' => $now->subHours(2), 'lastSeen' => $now->subHours(2)]);
    Db::insert(DbErrorStore::HOURS_TABLE, ['errorId' => $id, 'hour' => Db::prepareDateForDb($now->subHours(2)->startOfHour()), 'count' => 1, 'people' => 1, 'bots' => 0]);
    dashboardWidgetTestUser($this->grants);
    $zone = Craft::$app->getTimeZone();
    Craft::$app->setTimeZone('Asia/Kolkata');

    try {
        $html = (string)(new HiccupWidget(['period' => '24h']))->getBodyHtml();
        $label = TimeLabel::viewerZoneLabel();
        $twoHoursAgo = TimeLabel::compact($now->subHours(2)->startOfHour());
    } finally {
        Craft::$app->setTimeZone($zone);
    }

    $rows = dashboardWidgetTestXpath($html, '//table[@data-hc-chart-table]/tbody/tr/th');

    expect($label)->not->toBe('UTC')
        ->and(dashboardWidgetTestXpath($html, '//table[@data-hc-chart-table]/thead/tr/th[1]'))->toBe(['Hour (' . $label . ')'])
        ->and($rows)->toHaveCount(24)
        ->and($rows[21] ?? '')->toBe($twoHoursAgo)
        ->and($rows[21] ?? '')->toEndWith(':30')
        ->and(dashboardWidgetTestXpath($html, '//table[@data-hc-chart-table]/tbody/tr[22]/td[1]'))->toBe(['1'])
        ->and(dashboardWidgetTestXpath($html, '//div[contains(@class, "hc-chart-axis")]/span[last()]'))->not->toBe(['Today (UTC)']);
});

it('rejects settings out of range with a message', function(array $settings, string $attribute, string $message) {
    $widget = new HiccupWidget($settings);

    expect($widget->validate())->toBeFalse()
        ->and($widget->getFirstError($attribute))->toBe($message);
})->with([
    'negative' => [['limit' => -1], 'limit', 'Maximum issues to show must be no less than 0.'],
    'too many' => [['limit' => 500], 'limit', 'Maximum issues to show must be no greater than 20.'],
    'not a number' => [['limit' => 'lots'], 'limit', 'Maximum issues to show must be no less than 0.'],
    'unknown period' => [['period' => '90d'], 'period', 'Period is invalid.'],
    'unknown order' => [['order' => 'oldest'], 'order', 'Order by is invalid.'],
    'log source' => [['source' => 'log'], 'source', 'Source is invalid.'],
    'unknown where' => [['where' => 'nowhere'], 'where', 'Where is invalid.'],
    'long plugin' => [['plugin' => str_repeat('a', 101)], 'plugin', 'Raised in should contain at most 100 characters.'],
    'long title' => [['title' => str_repeat('a', 256)], 'title', 'Widget title should contain at most 255 characters.'],
]);

it('accepts the smallest and the largest list', function(int $limit) {
    expect((new HiccupWidget(['limit' => $limit]))->validate())->toBeTrue();
})->with([0, 20]);

it('keeps the stored widget when a save is refused', function() {
    dashboardWidgetTestUser($this->grants);
    $dashboard = Craft::$app->getDashboard();
    $widget = $dashboard->createWidget(['type' => HiccupWidget::class, 'settings' => ['limit' => 8, 'period' => '30d']]);

    expect($dashboard->saveWidget($widget))->toBeTrue();

    $refused = $dashboard->createWidget(['type' => HiccupWidget::class, 'id' => $widget->id, 'settings' => ['limit' => '500', 'period' => '90d']]);

    expect($dashboard->saveWidget($refused))->toBeFalse()
        ->and($refused->getErrors())->toHaveKeys(['limit', 'period'])
        ->and($dashboard->getWidgetById($widget->id)->getSettings())->toMatchArray(['limit' => 8, 'period' => '30d']);
});

it('builds from stored settings of the wrong shape without throwing', function() {
    $widget = Craft::$app->getDashboard()->createWidget([
        'type' => HiccupWidget::class,
        'settings' => ['limit' => ['x'], 'title' => ['y'], 'plugin' => '', 'retired' => 1],
    ]);

    expect($widget)->toBeInstanceOf(HiccupWidget::class)
        ->and($widget->limit)->toBe(5)
        ->and($widget->title)->toBeNull()
        ->and($widget->plugin)->toBeNull();
});

it('renders invalid stored settings with their defaults and logs why', function() {
    dashboardWidgetTestError();
    dashboardWidgetTestUser($this->grants);
    $widget = new HiccupWidget(['id' => 7, 'period' => '90d', 'order' => 'oldest']);

    $html = (string)$widget->getBodyHtml();

    expect(dashboardWidgetTestFigures($html))->toMatchArray(['unresolved' => 'Unresolved: 1', 'new' => 'New · 7 days: 0'])
        ->and($widget->period)->toBe('90d')
        ->and(dashboardWidgetTestWarnings())->toContain('Hiccup widget 7 has invalid settings (order, period); their defaults are shown.');
});

it('shows a short message and logs a warning when the inbox cannot be read', function() {
    dashboardWidgetTestUser($this->grants);
    Hiccup::getInstance()->set('inbox', new class extends Inbox {
        /**
         * @inheritdoc
         */
        public function getWidgetData(string $period, string $order, int $limit, string $source = 'any', ?string $where = null, ?string $plugin = null, bool $hideBots = false): array
        {
            throw new RuntimeException('inbox down');
        }
    });

    expect((new HiccupWidget())->getBodyHtml())->toBe('<p class="light">The errors couldn’t be read just now. The reason is in Craft’s logs.</p>')
        ->and(dashboardWidgetTestWarnings())->toContain('Could not render the Hiccup widget: RuntimeException');
});

it('logs no settings warning when only a value other than a setting fails', function() {
    dashboardWidgetTestError();
    dashboardWidgetTestUser($this->grants);
    $widget = new HiccupWidget(['id' => 'not-a-number']);

    expect($widget->validate())->toBeFalse()
        ->and(dashboardWidgetTestFigures((string)$widget->getBodyHtml()))->toMatchArray(['unresolved' => 'Unresolved: 1', 'new' => 'New · 7 days: 0'])
        ->and(array_filter(dashboardWidgetTestWarnings(), fn(string $warning) => str_contains($warning, 'widget not-a-number')))->toBe([]);
});

it('validates an empty title without trimming a null', function() {
    $widget = new HiccupWidget();

    expect($widget->validate())->toBeTrue()
        ->and($widget->title)->toBeNull();

    $widget->title = '  Commerce  ';

    expect($widget->validate())->toBeTrue()
        ->and($widget->title)->toBe('Commerce');
});

it('lists exactly the settings Craft stores', function() {
    expect(HiccupWidget::SETTINGS)->toEqualCanonicalizing(array_keys((new HiccupWidget())->getSettings()));
});

it('leaves the subtitle out and logs a warning when the plugin name cannot be read', function() {
    Hiccup::getInstance()->set('inbox', new class extends Inbox {
        /**
         * @inheritdoc
         */
        public function getPluginLabel(?string $plugin): string
        {
            throw new RuntimeException('labels down');
        }
    });

    expect((new HiccupWidget(['plugin' => 'commerce', 'where' => 'site']))->getSubtitle())->toBeNull()
        ->and(dashboardWidgetTestWarnings())->toContain('Could not name the Hiccup widget filters: RuntimeException');
});

it('still offers Everywhere and the stored plugin when the plugin list cannot be read', function() {
    dashboardWidgetTestUser($this->grants);
    Hiccup::getInstance()->set('inbox', new class extends Inbox {
        /**
         * @inheritdoc
         */
        public function getPluginFacets(string $tab): array
        {
            throw new RuntimeException('facets down');
        }
    });

    $html = (string)(new HiccupWidget(['plugin' => 'gone-plugin']))->getSettingsHtml();

    expect(dashboardWidgetTestXpath($html, '//select[@name="plugin"]/option'))->toBe(['Everywhere', 'gone-plugin'])
        ->and(dashboardWidgetTestWarnings())->toContain('Could not list the plugins for the Hiccup widget settings: RuntimeException');
});

it('labels the plugin setting Raised in', function() {
    $html = (string)(new HiccupWidget())->getSettingsHtml();

    expect(dashboardWidgetTestXpath($html, '//label[@for="plugin"]'))->toBe(['Raised in'])
        ->and($html)->not->toContain('Blamed on');
});

it('keeps the current settings as hidden inputs, with a notice, when the settings cannot be rendered', function() {
    dashboardWidgetTestUser($this->grants);
    Hiccup::getInstance()->set('inbox', new class extends Inbox {
        /**
         * @inheritdoc
         */
        public function getPluginFacets(string $tab): array
        {
            return ['commerce' => 1];
        }

        /**
         * @inheritdoc
         */
        public function getPluginLabel(?string $plugin): string
        {
            throw new RuntimeException('labels down');
        }
    });

    $widget = new HiccupWidget(['title' => 'Shop', 'order' => 'count', 'period' => '30d', 'limit' => 8, 'source' => Source::QUEUE, 'plugin' => 'commerce', 'hideBots' => true, 'showChart' => false]);
    $html = (string)$widget->getSettingsHtml();
    $xpath = dashboardWidgetTestDom($html);
    $inputs = [];

    foreach ($xpath->query('//input[@type="hidden"]') as $input) {
        $inputs[$input->getAttribute('name')] = $input->getAttribute('value');
    }

    expect(dashboardWidgetTestXpath($html, '//p[@data-hc-widget-settings-fallback]'))->toBe(['The settings couldn’t be shown just now, so saving keeps the current ones. The reason is in Craft’s logs.'])
        ->and($xpath->query('//select')->length)->toBe(0)
        ->and($inputs)->toBe([
            'title' => 'Shop',
            'order' => 'count',
            'period' => '30d',
            'limit' => '8',
            'source' => Source::QUEUE,
            'where' => '',
            'plugin' => 'commerce',
            'hideBots' => '1',
            'showChart' => '',
        ])
        ->and(dashboardWidgetTestWarnings())->toContain('Could not render the Hiccup widget settings: RuntimeException');

    $saved = new HiccupWidget($inputs);

    expect($saved->validate())->toBeTrue()
        ->and($saved->getSettings())->toMatchArray(['title' => 'Shop', 'order' => 'count', 'period' => '30d', 'limit' => 8, 'plugin' => 'commerce', 'where' => null, 'hideBots' => true, 'showChart' => false]);
});

it('filters on a stored plugin that is no longer installed, and names it by its handle', function() {
    dashboardWidgetTestError(['message' => 'From the gone plugin', 'plugin' => 'gone-plugin']);
    dashboardWidgetTestError(['message' => 'From site code']);
    dashboardWidgetTestUser($this->grants);
    $widget = new HiccupWidget(['plugin' => 'gone-plugin', 'where' => 'site', 'source' => Source::QUEUE]);

    expect(dashboardWidgetTestXpath((string)(new HiccupWidget(['plugin' => 'gone-plugin']))->getBodyHtml(), '//li[@data-hc-widget-error]/div/a'))->toBe(['From the gone plugin'])
        ->and($widget->getSubtitle())->toBe('gone-plugin, Front end, Queue jobs')
        ->and((new HiccupWidget())->getSubtitle())->toBeNull();
});

it('has a settings field for every setting, and keeps a stored plugin that is no longer installed', function() {
    dashboardWidgetTestError(['plugin' => 'still-here']);
    dashboardWidgetTestUser($this->grants);

    $html = (string)(new HiccupWidget(['plugin' => 'gone-plugin']))->getSettingsHtml();
    $options = fn(string $name) => dashboardWidgetTestXpath($html, '//select[@name="' . $name . '"]/option');

    foreach (HiccupWidget::SETTINGS as $name) {
        expect(dashboardWidgetTestDom($html)->query('//*[@name="' . $name . '"]')->length)->toBeGreaterThan(0, $name);
    }

    expect($options('order'))->toBe(['New and reopened first', 'Most frequent', 'Most recent'])
        ->and($options('period'))->toBe(['24 hours', '7 days', '30 days'])
        ->and($options('source'))->toBe(['Any source', 'Web requests', 'Console commands', 'Queue jobs'])
        ->and($options('where'))->toBe(['Anywhere', 'Front end', 'Control panel'])
        ->and($options('plugin'))->toBe(['Everywhere', 'still-here', 'gone-plugin'])
        ->and(dashboardWidgetTestXpath($html, '//select[@name="plugin"]/option[@selected]/@value'))->toBe(['gone-plugin']);
});

it('groups the settings under General, Filter errors and Display, in the inbox filters’ words', function() {
    $html = (string)(new HiccupWidget())->getSettingsHtml();

    expect(dashboardWidgetTestXpath($html, '//h3 | //div[contains(@class, "heading")]/label'))->toBe([
        'General',
        'Widget title',
        'Period',
        'Order by',
        'Filter errors',
        'Raised in',
        'Source',
        'Where',
        'Hide bot-only errors',
        'Display',
        'Maximum issues to show',
        'Show activity chart',
    ])
        ->and(dashboardWidgetTestXpath($html, '//h3[2]/following-sibling::p[1]'))->toBe(['Choose which part of your Craft installation this widget monitors. The filters apply to every figure, the chart and the list.'])
        ->and(dashboardWidgetTestXpath($html, '//*[@id="period-instructions"]'))->toBe(['The span of New, Occurrences, the chart and the list. Unresolved counts every unresolved error.'])
        ->and(dashboardWidgetTestXpath($html, '//*[@id="plugin-instructions"]'))->toBe(['The plugin or module the error came from, or Site code for your own templates and code.'])
        ->and(dashboardWidgetTestXpath($html, '//*[@id="source-instructions"]'))->toBe(['What was running when the error happened: a web request, a console command or a queue job.'])
        ->and(dashboardWidgetTestXpath($html, '//*[@id="where-instructions"]'))->toBe(['Whether the error was seen on the front end or in the control panel. Anywhere also takes in console commands and queue jobs.'])
        ->and(dashboardWidgetTestXpath($html, '//*[@id="limit-instructions"]'))->toBe(['From 0 to 20. At 0, the widget shows its figures and a link to the inbox, without a list.']);
});

it('adds the key’s parts up to the Occurrences figure and the chart, and counts unresolved errors not seen in the period', function() {
    $now = CarbonImmutable::now('UTC');
    $web = dashboardWidgetTestError(['firstSeen' => $now->subDays(2)]);
    dashboardWidgetTestDay($web, 0, 9, 5, 3);
    dashboardWidgetTestDay($web, 3, 6, 2, 1, 1);
    $console = dashboardWidgetTestError(['source' => Source::CONSOLE]);
    dashboardWidgetTestDay($console, 1, 4, 0, 0, 4);
    // Counted before visitors were classified: none of the parts, so all of it is not classified.
    dashboardWidgetTestDay(dashboardWidgetTestError(), 5, 7, 0);
    dashboardWidgetTestDay(dashboardWidgetTestError(['lastSeen' => $now->subDays(9)]), 9, 50);
    dashboardWidgetTestError(['lastSeen' => $now->subDays(20)]);
    dashboardWidgetTestDay(dashboardWidgetTestError(['status' => Status::RESOLVED]), 0, 70);
    dashboardWidgetTestUser($this->grants);

    $html = (string)(new HiccupWidget(['id' => 48, 'limit' => 20]))->getBodyHtml();
    $xpath = dashboardWidgetTestDom($html);
    $number = fn(string $text) => (int)preg_replace('/\D/', '', $text);
    $parts = [];

    foreach ($xpath->query('//*[@data-hc-chart-totals]/li[@data-hc-chart-legend]') as $item) {
        $parts[$item->getAttribute('data-hc-chart-legend')] = $number($xpath->query('strong', $item)->item(0)->textContent);
    }

    $tableTotal = array_sum(array_map(fn(DOMNode $cell) => $number($cell->textContent), iterator_to_array($xpath->query('//table[@data-hc-chart-table]/tbody/tr/td[1]'))));
    $figures = dashboardWidgetTestFigures($html);

    expect($parts)->toBe(['people' => 7, 'bots' => 4, 'system' => 5, 'unclassified' => 10])
        ->and(array_sum($parts))->toBe(26)
        ->and($tableTotal)->toBe(26)
        ->and($figures['occurrences'])->toBe('Occurrences · 7 days: 26')
        // Unresolved counts every unresolved error; the list only those seen in the period, so not the ones last seen 9 and 20 days ago.
        ->and($figures['unresolved'])->toBe('Unresolved: 5')
        ->and($xpath->query('//li[@data-hc-widget-error]')->length)->toBe(3)
        ->and($figures['new'])->toBe('New · 7 days: 1');
});

it('lands its inbox links on the errors its figures count', function(array $settings) {
    $now = CarbonImmutable::now('UTC');
    dashboardWidgetTestError(['plugin' => 'commerce', 'cpCount' => 1, 'firstSeen' => $now->subDay()]);
    dashboardWidgetTestError(['plugin' => 'commerce', 'siteCount' => 1]);
    dashboardWidgetTestError(['cpCount' => 1, 'firstSeen' => $now->subDays(3)]);
    dashboardWidgetTestError(['siteCount' => 1, 'lastSeen' => $now->subDays(40)]);
    dashboardWidgetTestError(['source' => Source::CONSOLE, 'plugin' => 'commerce']);
    $botOnly = dashboardWidgetTestError(['siteCount' => 1, 'plugin' => 'commerce', 'firstSeen' => $now->subDays(2)]);
    Db::insert(ErrorTagRecord::tableName(), ['errorId' => $botOnly, 'tagKey' => 'visitor', 'tagValue' => Visitor::BOT, 'count' => 1]);
    dashboardWidgetTestError(['status' => Status::RESOLVED, 'plugin' => 'commerce', 'cpCount' => 1]);
    dashboardWidgetTestError(['status' => Status::SNOOZED, 'snoozedUntil' => $now->addDay(), 'cpCount' => 1]);
    dashboardWidgetTestUser($this->grants, [ErrorsController::PERMISSION_VIEW, 'accessPlugin-hiccup']);

    $html = (string)(new HiccupWidget($settings))->getBodyHtml();
    $xpath = dashboardWidgetTestDom($html);
    $figures = dashboardWidgetTestFigures($html);
    $path = function(string $link) use ($xpath): string {
        $href = html_entity_decode((string)$xpath->query('//a[@data-hc-widget-link="' . $link . '"]/@href')->item(0)?->nodeValue);

        return ltrim((string)parse_url($href, PHP_URL_PATH), '/') . '?' . (string)parse_url($href, PHP_URL_QUERY);
    };
    $rows = fn(string $link) => array_map('intval', dashboardWidgetTestXpath($this->get($path($link))->assertOk()->content, '//tr[@data-hc-row]/@data-hc-row'));
    $value = fn(string $figure) => (int)preg_replace('/\D/', '', (string)strrchr($figure, ':'));
    $unresolved = $value($figures['unresolved']);
    $new = $value($figures['new']);
    $newRows = $rows('new');
    $periodStart = Db::prepareDateForDb($now->startOfDay()->subDays(6));
    $firstSeenInPeriod = fn(array $ids) => (int)(new Query())->from(ErrorRecord::tableName())->where(['id' => $ids])->andWhere(['>=', 'firstSeen', $periodStart])->count();

    expect($unresolved)->toBeGreaterThan(0)
        ->and($rows('inbox'))->toHaveCount($unresolved)
        ->and($rows('unresolved'))->toHaveCount($unresolved)
        ->and($newRows)->toHaveCount($unresolved)
        // Sorted newest first, the errors the New figure counts come first. With no status changes here, new is first seen in the period.
        ->and($firstSeenInPeriod(array_slice($newRows, 0, $new)))->toBe($new)
        ->and($firstSeenInPeriod(array_slice($newRows, $new)))->toBe(0);
})->with([
    'no filter' => [[]],
    'one plugin' => [['plugin' => 'commerce']],
    'control panel' => [['where' => 'cp']],
    'bots hidden' => [['hideBots' => true]],
    'all three' => [['plugin' => 'commerce', 'where' => 'site', 'hideBots' => true]],
]);

it('links each row to an error page that keeps the whole message', function(string $class, string $message, string $file, bool $folded) {
    $id = dashboardWidgetTestError(['class' => $class, 'message' => $message, 'file' => $file, 'line' => 202]);
    dashboardWidgetTestUser($this->grants, [ErrorsController::PERMISSION_VIEW, 'accessPlugin-hiccup']);

    $row = dashboardWidgetTestDom((string)(new HiccupWidget())->getBodyHtml())->query('//li[@data-hc-widget-error]/div/a/@href')->item(0);
    $page = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;
    $document = new DOMDocument();
    libxml_use_internal_errors(true);
    $document->loadHTML($page);
    libxml_clear_errors();
    $xpath = new DOMXPath($document);
    $squash = fn(string $text) => trim((string)preg_replace('/\s+/u', ' ', $text));

    expect($row?->nodeValue)->toBe(UrlHelper::cpUrl('hiccup/errors/' . $id))
        ->and($squash($xpath->query('//body')->item(0)?->textContent ?? ''))->toContain($squash($message))
        ->and(array_map(fn(DOMNode $node) => $squash($node->textContent), iterator_to_array($xpath->query('//details[@data-hc-exception-original]/pre'))))->toBe($folded ? [$squash($message)] : []);
})->with([
    'namespaced method' => ['yii\\base\\UnknownMethodException', 'Calling unknown method: johnhenry\\hiccup\\controllers\\ErrorsController::_siteParam()', 'plugins/craft-hiccup/src/controllers/ErrorsController.php', false],
    'heading cut' => ['Error', 'Class "johnhenry\\hiccup\\mcp\\HiccupCapability" not found while building the settings screen for the plugin, with a long tail that runs past the heading limit', 'plugins/craft-hiccup/src/controllers/SettingsController.php', true],
    'rewritten Twig' => ['Twig\\Error\\RuntimeError', "Key \"file\" for sequence/mapping with keys \"id, line\" does not exist in \"hiccup/index\" at line 388.\nIn the inbox rows.", 'templates:hiccup/_partials/other.twig', true],
]);

it('renders on the real dashboard', function() {
    $id = dashboardWidgetTestError(['message' => 'On the dashboard']);
    dashboardWidgetTestDay($id, 0, 1);
    dashboardWidgetTestUser($this->grants);
    $widget = Craft::$app->getDashboard()->createWidget(HiccupWidget::class);
    expect(Craft::$app->getDashboard()->saveWidget($widget))->toBeTrue();

    $this->get('admin/dashboard')
        ->assertOk()
        ->assertSee('On the dashboard')
        ->assertSee('Hiccup.initTrace(document.getElementById("hc-widget-' . $widget->id . '"))');
});
