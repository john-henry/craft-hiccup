<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

use Carbon\CarbonImmutable;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use HeadlessChromium\Communication\Message;
use HeadlessChromium\Page;
use johnhenry\hiccup\records\ErrorRecord;
use johnhenry\hiccupcore\Status;
use markhuot\craftpest\factories\User as UserFactory;

// ---------------------------------------------------------------------------
// Searching the inbox as you type, run by inbox.js in Chromium on the markup
// Craft serves: the fetched page's results swap in, the address follows, focus
// and the caret stay in the field, one announcement per search, a stale
// response is dropped, the rows work after a swap, and Enter submits the form
// without the script or after a failed fetch. Also the Last 14 days column
// giving way in a narrow table.
//
// fetch is stubbed: each request is recorded with its signal, and answered
// from pages rendered beforehand, either at once or when the test says.
// ---------------------------------------------------------------------------

beforeEach(function() {
    $now = Db::prepareDateForDb(CarbonImmutable::now('UTC'));

    foreach (['First', 'Second', 'Third'] as $name) {
        Db::insert(ErrorRecord::tableName(), [
            'fingerprint' => sha1(StringHelper::randomString(20)),
            'class' => 'App\\' . $name . 'SearchException',
            'message' => $name . ' search went wrong',
            'file' => 'modules/Foo.php',
            'line' => 12,
            'source' => 'web',
            'environment' => 'test',
            'status' => Status::UNRESOLVED,
            'count' => 1,
            'firstSeen' => $now,
            'lastSeen' => $now,
            'lastFrames' => '[]',
            'siteCount' => 1,
            'dateCreated' => $now,
            'dateUpdated' => $now,
            'uid' => StringHelper::UUID(),
        ]);
    }

    test()->actingAs(UserFactory::factory()->admin(true)->create());
});

/**
 * Returns the tabs, the toolbar and the results region of the inbox at a query, as the control panel serves them.
 *
 * @param string $query The query string, from `?`.
 * @return string
 */
function inboxSearchTestMarkup(string $query = ''): string
{
    $html = test()->get('admin/hiccup/all' . $query)->assertOk()->content;

    return pageScriptsTestCut($html, [
        '//a[@id="tab-unresolved"]',
        '//form[@id="hc-filters"]',
        '//form[@id="hc-filters"]/following-sibling::noscript[1]',
        '//div[@id="hc-results"]',
    ]);
}

/**
 * Wraps the inbox markup in a page at the inbox's address, with Garnish, the shortcuts and inbox.js unless left out.
 *
 * @param string $markup The markup.
 * @param bool $withScript Whether to load the plugin's scripts.
 * @return string
 */
function inboxSearchTestDocument(string $markup, bool $withScript = true): string
{
    $body = '<script>history.replaceState(null, "", "/admin/hiccup/all");'
        . ' window.addEventListener("error", function(e) { (window.pageErrors = window.pageErrors || []).push(e.message); });</script>'
        . '<style>.hidden { display: none !important; }'
        . '.visually-hidden { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0); white-space: nowrap; }</style>'
        . $markup;

    return pageScriptsTestDocument($body, array_values(array_filter([
        pageScriptsTestVendor('jquery/dist/jquery.js'),
        pageScriptsTestVendor('jqueryui/dist/jquery-ui.js'),
        pageScriptsTestVendor('velocity/dist/velocity.js'),
        pageScriptsTestVendor('garnish/dist/garnish.js'),
        $withScript ? pageScriptsTestScript('occurrence.js') : null,
        $withScript ? pageScriptsTestScript('inbox.js') : null,
    ])));
}

/**
 * Stubs fetch with recorded requests, answered from the given pages by their search, and records the live region's announcements.
 *
 * With `$hold` the requests wait until `window.answer(index)` answers them.
 *
 * @param Page $page The page.
 * @param array<string, string> $answers Page markup by the search it answers.
 * @param bool $hold Whether to hold each request until the test answers it.
 * @return void
 */
function inboxSearchTestStub(Page $page, array $answers, bool $hold = false): void
{
    pageScriptsTestEval($page, '(function() {'
        . ' var answers = ' . json_encode($answers) . ';'
        . ' window.requests = []; window.announced = [];'
        . ' window.answer = function(index) { var request = window.requests[index];'
        . ' request.resolve(new Response(answers[new URL(request.url).searchParams.get("search") || ""] || "", { status: 200, headers: { "Content-Type": "text/html" } })); };'
        . ' window.fetch = function(url, options) { return new Promise(function(resolve) {'
        . ' window.requests.push({ url: String(url), signal: options && options.signal, resolve: resolve });'
        . (!$hold ? ' window.answer(window.requests.length - 1);' : '')
        . ' }); };'
        . ' new MutationObserver(function() { var text = document.querySelector("[data-hc-search-status]").textContent; if (text) { window.announced.push(text); } })'
        . '.observe(document.querySelector("[data-hc-search-status]"), { childList: true, characterData: true, subtree: true });'
        . ' })()');
}

/**
 * Types text into the focused field, one character at a time, as trusted input.
 *
 * @param Page $page The page.
 * @param string $text The text.
 * @return void
 */
function inboxSearchTestType(Page $page, string $text): void
{
    foreach (mb_str_split($text) as $character) {
        $page->getSession()->sendMessageSync(new Message('Input.insertText', ['text' => $character]), 5000);
        usleep(60000);
    }
}

$state = '({ url: location.pathname + location.search,'
    . ' rows: Array.prototype.map.call(document.querySelectorAll("tr[data-hc-row] [data-hc-row-link]"), function(link) { return link.textContent.trim(); }),'
    . ' focus: document.activeElement ? document.activeElement.id : null, caret: document.getElementById("hc-search").selectionStart,'
    . ' requests: window.requests.map(function(request) { return new URL(request.url).search; }),'
    . ' aborted: window.requests.map(function(request) { return !!(request.signal && request.signal.aborted); }),'
    . ' trend: Array.prototype.map.call(document.querySelectorAll("td[data-hc-trend] svg[role=img]"), function(strip) { return strip.getAttribute("aria-label"); }),'
    . ' announced: window.announced, tab: document.getElementById("tab-unresolved").getAttribute("href"),'
    . ' errors: window.pageErrors || [] })';

it('searches as you type, swaps in the results, keeps focus and the caret, follows in the address and the links, and announces once', function() use ($state) {
    $markup = inboxSearchTestMarkup();
    $answers = ['First' => inboxSearchTestMarkup('?search=First')];
    $browser = pageScriptsTestBrowser();

    try {
        $page = pageScriptsTestOpen($browser, inboxSearchTestDocument($markup));
        pageScriptsTestWaitFor($page, 'window.Hiccup && window.Hiccup.inboxReady === true', 10000);
        inboxSearchTestStub($page, $answers);
        $before = pageScriptsTestEval($page, $state);
        pageScriptsTestEval($page, 'document.getElementById("hc-search").focus()');
        inboxSearchTestType($page, 'F');
        // One character is too few to search on.
        usleep(500000);
        $one = pageScriptsTestEval($page, 'window.requests.length');
        inboxSearchTestType($page, 'irst');
        pageScriptsTestWaitFor($page, 'document.querySelectorAll("tr[data-hc-row]").length === 1 && window.announced.length > 0');
        usleep(400000);
        $after = pageScriptsTestEval($page, $state);
    } finally {
        $browser->close();
    }

    expect($before['rows'])->toHaveCount(3)
        ->and($before['trend'])->toHaveCount(3)
        ->and($one)->toBe(0)
        ->and($after)->toMatchArray([
            'url' => '/admin/hiccup/all?search=First',
            'rows' => ['First search went wrong'],
            'trend' => ['14 days, no occurrences'],
            'focus' => 'hc-search',
            'caret' => 5,
            'requests' => ['?search=First'],
            'announced' => ['1 of 1 error'],
            'errors' => [],
        ])
        ->and(html_entity_decode($after['tab']))->toContain('search=First')
        ->and(html_entity_decode($before['tab']))->not->toContain('search=');
});

it('drops a response that arrives after a newer search started, and aborts the older request', function() use ($state) {
    $markup = inboxSearchTestMarkup();
    $answers = [
        'Se' => inboxSearchTestMarkup('?search=Se'),
        'Second' => inboxSearchTestMarkup('?search=Second'),
    ];
    $browser = pageScriptsTestBrowser();

    try {
        $page = pageScriptsTestOpen($browser, inboxSearchTestDocument($markup));
        pageScriptsTestWaitFor($page, 'window.Hiccup && window.Hiccup.inboxReady === true', 10000);
        inboxSearchTestStub($page, $answers, true);
        pageScriptsTestEval($page, 'document.getElementById("hc-search").focus()');
        inboxSearchTestType($page, 'Se');
        pageScriptsTestWaitFor($page, 'window.requests.length === 1');
        inboxSearchTestType($page, 'cond');
        pageScriptsTestWaitFor($page, 'window.requests.length === 2');
        // The newer answer lands first, then the stale one.
        pageScriptsTestEval($page, 'window.answer(1)');
        pageScriptsTestWaitFor($page, 'window.announced.length > 0');
        pageScriptsTestEval($page, 'window.answer(0)');
        usleep(500000);
        $after = pageScriptsTestEval($page, $state);
    } finally {
        $browser->close();
    }

    expect($after)->toMatchArray([
        'url' => '/admin/hiccup/all?search=Second',
        'rows' => ['Second search went wrong'],
        'requests' => ['?search=Se', '?search=Second'],
        'aborted' => [true, false],
        'announced' => ['1 of 1 error'],
        'focus' => 'hc-search',
        'errors' => [],
    ]);
});

it('selects rows, selects the page and moves with j and k in the swapped-in results, and clearing the field restores every row at once', function() use ($state) {
    $markup = inboxSearchTestMarkup('?search=First');
    $answers = [
        'Search' => inboxSearchTestMarkup('?search=Search'),
        '' => inboxSearchTestMarkup(),
    ];
    $browser = pageScriptsTestBrowser();

    try {
        $page = pageScriptsTestOpen($browser, inboxSearchTestDocument($markup));
        pageScriptsTestWaitFor($page, 'window.Hiccup && window.Hiccup.inboxReady === true', 10000);
        inboxSearchTestStub($page, $answers);
        pageScriptsTestEval($page, '(function() { var input = document.getElementById("hc-search"); input.focus(); input.select(); })()');
        inboxSearchTestType($page, 'Search');
        pageScriptsTestWaitFor($page, 'document.querySelectorAll("tr[data-hc-row]").length === 3');
        pageScriptsTestEval($page, 'document.querySelectorAll(".hc-select")[1].click()');
        $one = pageScriptsTestEval($page, '({ count: document.getElementById("hc-bulk-count").textContent, status: document.getElementById("hc-bulk-status").textContent,'
            . ' selecting: document.getElementById("hc-band").classList.contains("hc-band--selecting") })');
        pageScriptsTestEval($page, 'document.getElementById("hc-select-page").click()');
        $all = pageScriptsTestEval($page, '({ count: document.getElementById("hc-bulk-count").textContent,'
            . ' ticked: Array.prototype.map.call(document.querySelectorAll(".hc-select"), function(box) { return box.checked; }) })');
        pageScriptsTestEval($page, 'document.activeElement.blur()');
        pageScriptsTestPress($page, 'j', 74);
        pageScriptsTestPress($page, 'j', 74);
        $moved = pageScriptsTestEval($page, '({ row: Array.prototype.indexOf.call(document.querySelectorAll("tr[data-hc-row]"), document.activeElement.closest("tr[data-hc-row]")),'
            . ' stops: Array.prototype.map.call(document.querySelectorAll("[data-hc-row-link]"), function(link) { return link.getAttribute("tabindex"); }) })');
        $requests = pageScriptsTestEval($page, 'window.requests.length');
        pageScriptsTestEval($page, '(function() { var input = document.getElementById("hc-search"); input.focus(); input.select(); })()');
        pageScriptsTestPress($page, 'Backspace', 8);
        // Cleared, it searches at once rather than after the pause.
        $cleared = pageScriptsTestWaitFor($page, 'window.requests.length === ' . ($requests + 1), 200);
        pageScriptsTestWaitFor($page, 'location.search === "" && window.announced.length === 2');
        usleep(300000);
        $after = pageScriptsTestEval($page, $state);
    } finally {
        $browser->close();
    }

    expect($one)->toBe(['count' => '1 selected', 'status' => '1 selected', 'selecting' => true])
        ->and($all)->toBe(['count' => '3 selected', 'ticked' => [true, true, true]])
        ->and($moved)->toBe(['row' => 1, 'stops' => ['-1', '0', '-1']])
        ->and($cleared)->toBeTrue()
        ->and($after['rows'])->toHaveCount(3)
        ->and(array_intersect_key($after, array_flip(['url', 'requests', 'focus', 'announced', 'errors'])))->toBe([
            'url' => '/admin/hiccup/all',
            'focus' => 'hc-search',
            'requests' => ['?search=Search', ''],
            'announced' => ['3 of 3 errors', '3 of 3 errors'],
            'errors' => [],
        ]);
});

it('searches at once on Enter, and goes back to submitting the form after a fetch fails', function() {
    $markup = inboxSearchTestMarkup();
    $browser = pageScriptsTestBrowser();
    // Registered after inbox.js, so it sees whether the script kept the form from submitting, then keeps the page here.
    $record = 'document.getElementById("hc-filters").addEventListener("submit", function(event) { window.submits.push(event.defaultPrevented); event.preventDefault(); })';

    try {
        $page = pageScriptsTestOpen($browser, inboxSearchTestDocument($markup));
        pageScriptsTestWaitFor($page, 'window.Hiccup && window.Hiccup.inboxReady === true', 10000);
        pageScriptsTestEval($page, '(function() { window.submits = []; window.requests = [];'
            . ' window.fetch = function(url) { window.requests.push(String(url)); return Promise.reject(new TypeError("Failed to fetch")); }; })()');
        pageScriptsTestEval($page, '(function() { ' . $record . '; })()');
        pageScriptsTestEval($page, 'document.getElementById("hc-search").focus()');
        inboxSearchTestType($page, 'Third');
        pageScriptsTestPress($page, 'Enter', 13, text: "\r");
        pageScriptsTestWaitFor($page, 'window.requests.length === 1');
        usleep(500000);
        $first = pageScriptsTestEval($page, '({ submits: window.submits, requests: window.requests.length, rows: document.querySelectorAll("tr[data-hc-row]").length, errors: window.pageErrors || [] })');
        pageScriptsTestPress($page, 'Enter', 13, text: "\r");
        $second = pageScriptsTestEval($page, '({ submits: window.submits, requests: window.requests.length })');
    } finally {
        $browser->close();
    }

    expect($first)->toBe(['submits' => [true], 'requests' => 1, 'rows' => 3, 'errors' => []])
        ->and($second)->toBe(['submits' => [true, false], 'requests' => 1]);
});

it('submits the search form on Enter without the script, and the served page holds only the matches', function() {
    $markup = inboxSearchTestMarkup();
    $browser = pageScriptsTestBrowser();

    try {
        $page = pageScriptsTestOpen($browser, inboxSearchTestDocument($markup, false));
        pageScriptsTestEval($page, '(function() { window.submits = []; document.getElementById("hc-filters").addEventListener("submit", function(event) {'
            . ' window.submits.push({ prevented: event.defaultPrevented, sent: Array.from(new FormData(event.target).getAll("search")), method: event.target.method });'
            . ' event.preventDefault(); }); })()');
        pageScriptsTestEval($page, 'document.getElementById("hc-search").focus()');
        inboxSearchTestType($page, 'Second');
        pageScriptsTestPress($page, 'Enter', 13, text: "\r");
        $submits = pageScriptsTestEval($page, 'window.submits');
    } finally {
        $browser->close();
    }

    $served = test()->get('admin/hiccup/all?search=Second')->assertOk()->content;

    expect($submits)->toBe([['prevented' => false, 'sent' => ['Second'], 'method' => 'get']])
        ->and($served)->toContain('SecondSearchException')
        ->and($served)->not->toContain('FirstSearchException');
});

it('hides the Last 14 days column in a table narrower than 64rem, and shows it from there', function() {
    $markup = pageScriptsTestCpStyles() . inboxSearchTestMarkup();
    $browser = pageScriptsTestBrowser();
    $shown = [];

    try {
        foreach ([1424, 1366, 1024, 720] as $width) {
            $page = pageScriptsTestOpen($browser, pageScriptsTestDocument('<div style="width: ' . PAGE_SCRIPTS_TEST_TABLE_WIDTHS[$width] . 'px">' . $markup . '</div>', []));
            $page->getSession()->sendMessageSync(new Message('Emulation.setDeviceMetricsOverride', ['width' => $width, 'height' => 900, 'deviceScaleFactor' => 1, 'mobile' => false]), 5000);
            $shown[$width] = pageScriptsTestEval($page, '({ head: getComputedStyle(document.querySelector("th.hc-trend")).display !== "none",'
                . ' cells: Array.prototype.filter.call(document.querySelectorAll("td.hc-trend"), function(cell) { return getComputedStyle(cell).display !== "none"; }).length,'
                . ' overflow: document.querySelector(".hc-tableview").scrollWidth - document.querySelector(".hc-tableview").clientWidth })');
        }
    } finally {
        $browser->close();
    }

    expect($shown)->toBe([
        1424 => ['head' => true, 'cells' => 3, 'overflow' => 0],
        1366 => ['head' => true, 'cells' => 3, 'overflow' => 0],
        1024 => ['head' => false, 'cells' => 0, 'overflow' => 0],
        720 => ['head' => false, 'cells' => 0, 'overflow' => 0],
    ]);
});
