<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

use Carbon\CarbonImmutable;
use craft\elements\User;
use craft\enums\CmsEdition;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use johnhenry\hiccup\helpers\TimeLabel;
use johnhenry\hiccup\records\ActivityRecord;
use johnhenry\hiccup\records\ErrorDayRecord;
use johnhenry\hiccup\records\ErrorRecord;
use johnhenry\hiccup\services\Inbox;
use johnhenry\hiccup\storage\DbErrorStore;
use johnhenry\hiccup\widgets\HiccupWidget;
use johnhenry\hiccupcore\Source;
use johnhenry\hiccupcore\Status;

// The widget as Chromium lays it out with Craft's control panel styles, in the
// dashboard's own markup, at the width of a two-column widget.

beforeEach(function() {
    $this->originalEdition = Craft::$app->edition;
    Craft::$app->edition = CmsEdition::Pro;
    Craft::$app->getCache()->delete(Inbox::UNRESOLVED_COUNT_CACHE_KEY);

    $user = new User();
    $user->username = 'widget-layout-' . StringHelper::randomString(10);
    $user->email = $user->username . '@example.test';
    $user->admin = true;

    expect(Craft::$app->getElements()->saveElement($user))->toBeTrue();

    $this->actingAs(fn() => $user);
});

afterEach(function() {
    Craft::$app->edition = $this->originalEdition;
});

/**
 * Inserts four unresolved errors with long messages and deep paths, seen over the last week by people, bots and the console.
 *
 * @return void
 */
function dashboardWidgetLayoutTestErrors(): void
{
    $now = CarbonImmutable::now('UTC');
    $errors = [
        ['TypeError', 'johnhenry\\shop\\services\\Products::getById(): Argument #1 ($id) must be of type int, string given, called in /var/www/html/vendor/johnhenry/craft-shop/src/controllers/ProductsController.php on line 52', 'vendor/johnhenry/craft-shop/src/services/ServicesTrait.php', 118, 223],
        ['yii\\db\\IntegrityException', "SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry 'abc-123' for key 'shop_orders_reference_unq'\nThe SQL being executed was: INSERT INTO `shop_orders` (`reference`, `total`) VALUES ('abc-123', 10)", 'vendor/yiisoft/yii2/db/Schema.php', 676, 61],
        ['Twig\\Error\\RuntimeError', 'Variable "entry" does not exist in "_partials/cards/product-card.twig" at line 14.', 'templates:_partials/cards/product-card.twig', 14, 12],
        ['GuzzleHttp\\Exception\\ConnectException', 'cURL error 28: Operation timed out after 10001 milliseconds with 0 bytes received (see https://curl.haxx.se/libcurl/c/libcurl-errors.html) for https://api.example.com/v1/rates', 'vendor/guzzlehttp/guzzle/src/Handler/CurlFactory.php', 210, 4],
    ];

    foreach ($errors as $i => [$class, $message, $file, $line, $count]) {
        Db::insert(ErrorRecord::tableName(), [
            'fingerprint' => sha1(StringHelper::randomString(20)),
            'class' => $class,
            'message' => $message,
            'file' => $file,
            'line' => $line,
            'source' => Source::WEB,
            'environment' => 'test',
            'status' => Status::UNRESOLVED,
            'count' => $count,
            'firstSeen' => Db::prepareDateForDb($i === 0 ? $now->subDays(2) : $now->subDays(40)),
            'lastSeen' => Db::prepareDateForDb($now->subHours($i + 1)),
            'lastFrames' => '[]',
            'dateCreated' => Db::prepareDateForDb($now),
            'dateUpdated' => Db::prepareDateForDb($now),
            'uid' => StringHelper::UUID(),
        ]);
        $id = (int)Craft::$app->getDb()->getLastInsertID(ErrorRecord::tableName());

        for ($day = 0; $day < 7; $day++) {
            $total = max(1, intdiv($count, 7));
            $system = $i === 3 ? $total : 0;
            $bots = $i === 0 ? intdiv($total, 3) : 0;

            Db::insert(ErrorDayRecord::tableName(), [
                'errorId' => $id,
                'day' => $now->startOfDay()->subDays($day)->format('Y-m-d'),
                'count' => $total,
                'people' => $total - $bots - $system,
                'bots' => $bots,
                'system' => $system,
            ]);
        }
    }
}

/**
 * Inserts two more unresolved errors with long headings and five and four figure counts today: one new, one reopened.
 *
 * @return void
 */
function dashboardWidgetLayoutTestLongErrors(): void
{
    $now = CarbonImmutable::now('UTC');
    $errors = [
        ['yii\\base\\UnknownMethodException', 'Calling unknown method: johnhenry\\shop\\controllers\\ProductsController::actionRecalculateShippingForAbandonedCarts()', 'vendor/johnhenry/craft-shop/src/controllers/ProductsController.php', 202, 12345, false],
        ['Twig\\Error\\RuntimeError', 'Key "file" for sequence/mapping with keys "id, line, message" does not exist in "shop/_partials/order-summary-line-items" at line 388.', 'templates:shop/_partials/order-summary-line-items.twig', 388, 1050, true],
    ];

    foreach ($errors as [$class, $message, $file, $line, $count, $reopened]) {
        Db::insert(ErrorRecord::tableName(), [
            'fingerprint' => sha1(StringHelper::randomString(20)),
            'class' => $class,
            'message' => $message,
            'file' => $file,
            'line' => $line,
            'source' => Source::WEB,
            'environment' => 'test',
            'status' => Status::UNRESOLVED,
            'count' => $count,
            'firstSeen' => Db::prepareDateForDb($reopened ? $now->subDays(40) : $now->subDay()),
            'lastSeen' => Db::prepareDateForDb($now->subMinutes(20)),
            'lastFrames' => '[]',
            'dateCreated' => Db::prepareDateForDb($now),
            'dateUpdated' => Db::prepareDateForDb($now),
            'uid' => StringHelper::UUID(),
        ]);
        $id = (int)Craft::$app->getDb()->getLastInsertID(ErrorRecord::tableName());

        Db::insert(ErrorDayRecord::tableName(), [
            'errorId' => $id,
            'day' => $now->startOfDay()->format('Y-m-d'),
            'count' => $count,
            'people' => $count,
            'bots' => 0,
            'system' => 0,
        ]);

        if ($reopened) {
            Db::insert(ActivityRecord::tableName(), ['errorId' => $id, 'action' => DbErrorStore::ACTION_REOPENED, 'dateCreated' => Db::prepareDateForDb($now->subDays(2))]);
        }
    }
}

/**
 * Lays the widget out in Chromium and returns what the expression reads.
 *
 * @param HiccupWidget $widget The widget.
 * @param string $expression A JavaScript expression, run once the chart is set up.
 * @param string|null $before A JavaScript statement run before the expression, such as focusing the chart.
 * @param int $width The widget's width in pixels.
 * @return mixed
 */
function dashboardWidgetLayoutTestRead(HiccupWidget $widget, string $expression, ?string $before = null, int $width = 660): mixed
{
    $body = (string)$widget->getBodyHtml();
    $markup = '<div style="width: ' . $width . 'px">'
        . '<div class="widget"><div class="front"><div class="pane">'
        . '<div class="widget-heading"><h2>Hiccup</h2></div>'
        . '<div class="body">' . $body . '</div>'
        . '</div></div></div></div>';
    $browser = pageScriptsTestBrowser();

    try {
        $page = pageScriptsTestOpen($browser, pageScriptsTestDocument(pageScriptsTestCpStyles() . $markup, [
            pageScriptsTestScript('trace.js'),
            'window.Hiccup.initTrace(document.querySelector(".hc-widget"));',
        ]));

        if ($before !== null) {
            pageScriptsTestEval($page, '(function() { ' . $before . ' })()');
        }

        return pageScriptsTestEval($page, $expression);
    } finally {
        $browser->close();
    }
}

it('fits four errors, the figures, the chart and the list heading in 580px, with each row on two lines', function() {
    dashboardWidgetLayoutTestErrors();

    $metrics = dashboardWidgetLayoutTestRead(new HiccupWidget(['id' => 90]), '(function() {'
        . ' var lines = function(node) { return Math.round(node.getBoundingClientRect().height / parseFloat(getComputedStyle(node).lineHeight)); };'
        . ' return { widget: Math.round(document.querySelector(".widget").getBoundingClientRect().height),'
        . ' legend: lines(document.querySelector(".hc-chart-legend")),'
        . ' meta: Array.prototype.map.call(document.querySelectorAll(".hc-widget-meta"), lines),'
        . ' figures: document.querySelectorAll(".hc-widget-figures dd").length,'
        . ' figureTops: Array.prototype.map.call(document.querySelectorAll(".hc-widget-figures dd"), function(dd) { return Math.round(dd.getBoundingClientRect().top); }) }; })()');

    expect($metrics['widget'])->toBeLessThanOrEqual(580)
        ->and($metrics['legend'])->toBe(1)
        ->and($metrics['meta'])->toBe([1, 1, 1, 1])
        ->and($metrics['figures'])->toBe(3)
        ->and(array_unique($metrics['figureTops']))->toHaveCount(1);
});

it('spreads the figures evenly over the width, and wraps the third under the first in a narrow widget', function(int $width, int $rows) {
    dashboardWidgetLayoutTestErrors();

    $figures = dashboardWidgetLayoutTestRead(new HiccupWidget(['id' => 92]), 'Array.prototype.map.call(document.querySelectorAll(".hc-widget-figure"), function(node) {'
        . ' var box = node.getBoundingClientRect(), dd = node.querySelector("dd");'
        . ' return { left: Math.round(box.left), top: Math.round(box.top), width: Math.round(box.width), overflow: dd.scrollWidth > dd.clientWidth }; })', null, $width);

    expect(count(array_unique(array_column($figures, 'top'))))->toBe($rows)
        ->and(array_column($figures, 'overflow'))->toBe([false, false, false]);

    if ($rows === 1) {
        // Rounded to whole pixels, so equal columns may differ by one.
        expect(max(array_column($figures, 'width')) - min(array_column($figures, 'width')))->toBeLessThanOrEqual(1)
            ->and(abs(($figures[1]['left'] - $figures[0]['left']) - ($figures[2]['left'] - $figures[1]['left'])))->toBeLessThanOrEqual(1);
    }
})->with([
    'two columns' => [660, 1],
    // One dashboard column at 1920 wide, as Craft lays it out.
    'one column' => [318, 1],
    'narrower' => [240, 2],
]);

it('keeps each chip at the end of its whole heading, and nothing in a row colliding or overflowing, in a narrow widget', function(int $width) {
    dashboardWidgetLayoutTestErrors();
    dashboardWidgetLayoutTestLongErrors();

    // Per row: whether each part fits its own box, whether the heading and the meta stay clear of the
    // count and the time, and where the chip sits against the last line of the heading.
    $metrics = dashboardWidgetLayoutTestRead(new HiccupWidget(['id' => 93, 'limit' => 10]), '(function() {'
        . ' var box = function(node) { return node.getBoundingClientRect(); }, fits = function(node) { return node.scrollWidth <= node.clientWidth + 1; };'
        . ' var widget = document.querySelector(".widget"), body = document.querySelector(".hc-widget");'
        . ' return { overflow: widget.scrollWidth > widget.clientWidth || body.scrollWidth > body.clientWidth,'
        . ' footer: document.querySelector("[data-hc-widget-link=inbox]").textContent.trim(),'
        . ' figures: Array.prototype.map.call(document.querySelectorAll(".hc-widget-figure dd"), fits),'
        . ' rows: Array.prototype.map.call(document.querySelectorAll("[data-hc-widget-error]"), function(row) {'
        . ' var title = row.querySelector(".hc-widget-title"), link = title.querySelector("a"), chip = title.querySelector(".hc-chip"),'
        . ' meta = row.querySelector("[data-hc-widget-meta]"), count = row.querySelector("[data-hc-widget-count]"), seen = row.querySelector("[data-hc-widget-seen]");'
        . ' var lines = link.getClientRects(), last = lines[lines.length - 1], out = { heading: link.textContent,'
        . ' fits: fits(title) && fits(meta) && fits(seen) && (!count || fits(count)),'
        . ' clear: (!count || box(title).right <= box(count).left + 0.5) && box(meta).right <= box(seen).left + 0.5,'
        . ' inside: box(seen).right <= box(row).right + 0.5 && (!count || box(count).right <= box(row).right + 0.5) };'
        . ' if (chip) { var c = box(chip), sameLine = Math.abs((c.top + c.bottom) / 2 - (last.top + last.bottom) / 2) <= 6;'
        . ' out.chip = { sameLine: sameLine, gap: Math.round(c.left - last.right), indent: Math.round(c.left - box(title).left),'
        . ' below: c.top >= last.bottom - 2, within: c.right <= box(title).right + 0.5 }; }'
        . ' return out; }) }; })()', null, $width);

    expect($metrics['overflow'])->toBeFalse()
        ->and($metrics['footer'])->toBe('View all 6 unresolved errors')
        ->and($metrics['figures'])->toBe([true, true, true])
        ->and($metrics['rows'])->toHaveCount(6);

    $chips = 0;

    foreach ($metrics['rows'] as $row) {
        expect($row['fits'])->toBeTrue($row['heading'] . ' overflows at ' . $width)
            ->and($row['clear'])->toBeTrue($row['heading'] . ' collides at ' . $width);

        if (!isset($row['chip'])) {
            continue;
        }

        $chips++;
        expect($row['chip']['within'])->toBeTrue($row['heading'] . ' chip at ' . $width);

        // Straight after the last word, or at the start of the next line when it doesn't fit there.
        if ($row['chip']['sameLine']) {
            expect($row['chip']['gap'])->toBeGreaterThanOrEqual(0)->toBeLessThanOrEqual(10);
        } else {
            expect($row['chip']['below'])->toBeTrue()
                ->and($row['chip']['indent'])->toBeLessThanOrEqual(4);
        }
    }

    expect($chips)->toBe(3);
})->with([
    'about 320px' => [320],
    'about 400px' => [400],
    'about 500px' => [500],
]);

it('sets the list counts in semibold tabular figures, end-aligned and in the text colour', function() {
    dashboardWidgetLayoutTestErrors();
    dashboardWidgetLayoutTestLongErrors();

    $counts = dashboardWidgetLayoutTestRead(new HiccupWidget(['id' => 94, 'order' => 'count', 'limit' => 10]), 'Array.prototype.map.call(document.querySelectorAll("[data-hc-widget-count]"), function(count) {'
        . ' var style = getComputedStyle(count), digits = document.createRange();'
        . ' digits.selectNodeContents(count.firstChild);'
        . ' return { text: count.firstChild.textContent.trim(), weight: style.fontWeight, numeric: style.fontVariantNumeric, align: style.textAlign,'
        . ' plain: style.color === getComputedStyle(count.closest("[data-hc-widget-error]")).color,'
        . ' right: Math.round(digits.getBoundingClientRect().right) }; })', null, 400);

    // The four from the week have a seventh of their count on each day, so 217, 56, 7 and 7 in the period.
    expect(array_column($counts, 'text'))->toBe(['12,345', '1,050', '217', '56', '7', '7'])
        ->and(array_unique(array_column($counts, 'weight')))->toBe(['600'])
        ->and(array_unique(array_column($counts, 'numeric')))->toBe(['tabular-nums'])
        ->and(array_unique(array_column($counts, 'align')))->toBe(['end'])
        ->and(array_unique(array_column($counts, 'plain')))->toBe([true])
        ->and(max(array_column($counts, 'right')) - min(array_column($counts, 'right')))->toBeLessThanOrEqual(1);
});

it('shows a day’s counts over the key while the chart has focus, without the widget growing', function() {
    dashboardWidgetLayoutTestErrors();

    $state = '(function() { var readout = document.querySelector("[data-hc-chart-output]"), key = document.querySelector(".hc-chart-key"), chart = document.querySelector("[data-hc-chart]");'
        . ' return { opacity: getComputedStyle(readout).opacity, text: readout.textContent, readoutTop: Math.round(readout.getBoundingClientRect().top), keyTop: Math.round(key.getBoundingClientRect().top),'
        . ' widget: Math.round(document.querySelector(".widget").getBoundingClientRect().height), describedBy: chart.getAttribute("aria-describedby"),'
        . ' hintHidden: document.getElementById(chart.getAttribute("aria-describedby")).classList.contains("visually-hidden") }; })()';
    $widget = new HiccupWidget(['id' => 91]);

    $before = dashboardWidgetLayoutTestRead($widget, $state);
    $focused = dashboardWidgetLayoutTestRead($widget, $state, 'document.querySelector("[data-hc-chart]").focus();');

    expect($before['opacity'])->toBe('0')
        ->and($before['text'])->toBe('')
        ->and($before['describedBy'])->toBe('hc-widget-91-chart-hint')
        ->and($before['hintHidden'])->toBeTrue()
        ->and($focused['opacity'])->toBe('1')
        ->and($focused['text'])->toStartWith('Today, ' . TimeLabel::compactDay(CarbonImmutable::now('UTC'), 'UTC') . ' (UTC day so far): ')
        ->and($focused['readoutTop'])->toBe($focused['keyTop'])
        ->and($focused['widget'])->toBe($before['widget']);
});
