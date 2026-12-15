<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

use Carbon\CarbonImmutable;
use craft\helpers\Db;
use craft\helpers\Json;
use craft\helpers\StringHelper;
use craft\helpers\UrlHelper;
use craft\web\View;
use HeadlessChromium\Browser;
use HeadlessChromium\Communication\Message;
use HeadlessChromium\Page;
use johnhenry\hiccup\models\EditorPreference;
use johnhenry\hiccup\records\ActivityRecord;
use johnhenry\hiccup\records\ErrorRecord;
use johnhenry\hiccup\records\ErrorTagRecord;
use johnhenry\hiccupcore\Status;
use johnhenry\hiccupcore\Visitor;
use markhuot\craftpest\factories\User as UserFactory;

// ---------------------------------------------------------------------------
// The control panel scripts run in Chromium: trace.js folding the Where and
// who rows, occurrence.js's Shift+J and Shift+K shortcuts, and inbox.js's
// filter panel and bulk bar, with Craft's own jQuery and Garnish and real key
// events.
//
// The pages are written into a document served from the web container, so
// the links resolve against an http origin as they do in the control panel.
// fetch is stubbed to record each request and never answer, so a step is
// seen without the pane changing. The page without JavaScript is the same
// markup with the plugin scripts left out.
//
// These tests need Chromium and chrome-php, as EditorLinkTest does. Without
// them the tests skip, except when the CI environment variable is set.
// ---------------------------------------------------------------------------

// The Chromium and document helpers are in tests/helpers/page-scripts.php.

describe('Folding the Where and who rows', function() {
    // Rendered with the plugin's stylesheet, so the folding is checked against the rules the page ships.
    $render = fn(int $rows = 7, string $filter = 'all'): string => Craft::$app->getView()->renderTemplate('hiccup/_error/where-who', [
        'error' => ['id' => 7, 'count' => 70],
        'breakdown' => [
            // Seven rows make up all 70 occurrences; six leave a "No page recorded" row, which never folds.
            'path' => array_slice(['/page-1' => 20, '/page-2' => 15, '/page-3' => 10, '/page-4' => 8, '/page-5' => 7, '/page-6' => 6, '/page-7' => 4], 0, $rows),
            'site' => ['main' => 3],
        ],
        'canViewUsers' => false,
        'users' => [],
        'showGroups' => false,
        'showPlan' => false,
        'activeFilter' => $filter,
    ], View::TEMPLATE_MODE_CP)
        . '<style>' . (string)file_get_contents(dirname(__DIR__, 2) . '/src/assets/dist/css/cp.css') . '</style>';
    $state = '(function() {'
        . ' var group = document.querySelector("[data-hc-breakdown=\"path\"]");'
        . ' var button = group.querySelector("[data-hc-rows-toggle]");'
        . ' var rows = Array.prototype.slice.call(group.querySelectorAll("li"));'
        . ' return { shown: rows.filter(function(row) { return row.offsetParent !== null; }).length,'
        . ' buttonShown: !button.hidden && button.offsetParent !== null,'
        . ' expanded: button.getAttribute("aria-expanded"), text: button.textContent.trim(),'
        . ' siteButtons: document.querySelectorAll("[data-hc-breakdown=\"site\"] [data-hc-rows-toggle]").length }; })()';

    it('folds the rows past the fifth, and the button shows and hides them by click and by Enter', function() use ($render, $state) {
        $browser = pageScriptsTestBrowser();

        try {
            $page = pageScriptsTestOpen($browser, pageScriptsTestDocument($render(), [pageScriptsTestScript('trace.js')]));
            $loaded = pageScriptsTestEval($page, $state);
            pageScriptsTestEval($page, 'document.querySelector("[data-hc-breakdown=\"path\"] [data-hc-rows-toggle]").click()');
            $opened = pageScriptsTestEval($page, $state);
            pageScriptsTestEval($page, 'document.querySelector("[data-hc-breakdown=\"path\"] [data-hc-rows-toggle]").focus()');
            pageScriptsTestPress($page, 'Enter', 13, text: "\r");
            $closedByKey = pageScriptsTestEval($page, $state);
        } finally {
            $browser->close();
        }

        expect($loaded)->toBe(['shown' => 5, 'buttonShown' => true, 'expanded' => 'false', 'text' => 'Show all 7', 'siteButtons' => 0])
            ->and($opened)->toBe(['shown' => 7, 'buttonShown' => true, 'expanded' => 'true', 'text' => 'Show fewer', 'siteButtons' => 0])
            ->and($closedByKey)->toBe(['shown' => 5, 'buttonShown' => true, 'expanded' => 'false', 'text' => 'Show all 7', 'siteButtons' => 0]);
    });

    it('shows every row and no button without JavaScript', function() use ($render, $state) {
        $browser = pageScriptsTestBrowser();

        try {
            $page = pageScriptsTestOpen($browser, pageScriptsTestDocument($render(), []));
            $result = pageScriptsTestEval($page, $state);
        } finally {
            $browser->close();
        }

        expect($result)->toBe(['shown' => 7, 'buttonShown' => false, 'expanded' => 'false', 'text' => 'Show all 7', 'siteButtons' => 0]);
    });

    it('lays each row out in its own three columns, and still folds, where subgrid is not supported', function() use ($render, $state) {
        // Chromium has subgrid, so the fallback block is switched on by its condition instead.
        $css = (string)file_get_contents(dirname(__DIR__, 2) . '/src/assets/dist/css/cp.css');
        $fallback = '@supports not (grid-template-columns: subgrid) {';

        expect(substr_count($css, $fallback))->toBe(1);

        // Craft's visually-hidden class takes the screen-reader colon out of the row's grid, as in the control panel.
        $html = '<style>.visually-hidden { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0); white-space: nowrap; }</style>'
            . str_replace($fallback, '@supports (display: block) {', $render());
        $rows = '(function() { return Array.prototype.map.call(document.querySelectorAll("[data-hc-breakdown=\"path\"] li:not([hidden]) .hc-rank-row"), function(row) {'
            . ' var parts = Array.prototype.map.call(row.querySelectorAll(":scope > .hc-rank-name, :scope > .hc-rank-track, :scope > .hc-rank-count, :scope > .hc-rank-share"), function(part) { return part.getBoundingClientRect(); });'
            . ' var box = row.closest(".hc-breakdown-group").getBoundingClientRect();'
            . ' return { display: getComputedStyle(row.parentNode).display, inOneLine: parts[0].right <= parts[1].left && parts[1].right <= parts[2].left && parts[2].right <= parts[3].left && Math.abs(parts[0].top + parts[0].height / 2 - (parts[3].top + parts[3].height / 2)) < 4,'
            . ' track: Math.round(parts[1].width), inside: parts[3].right <= box.right }; }); })()';
        $browser = pageScriptsTestBrowser();

        try {
            $page = pageScriptsTestOpen($browser, pageScriptsTestDocument($html, [pageScriptsTestScript('trace.js')]));
            $folded = pageScriptsTestEval($page, $state);
            $layout = pageScriptsTestEval($page, $rows);
        } finally {
            $browser->close();
        }

        expect($folded)->toMatchArray(['shown' => 5, 'buttonShown' => true])
            ->and($layout)->toHaveCount(5)
            ->and(array_unique(array_map('serialize', $layout)))->toBe([serialize(['display' => 'block', 'inOneLine' => true, 'track' => 110, 'inside' => true])]);
    });

    it('lines the label, track, count and share up in the same columns down a list, whatever the width of each count', function() use ($render) {
        $columns = '(function() { var rows = document.querySelectorAll("[data-hc-breakdown=\"path\"] .hc-rank-row");'
            . ' return [".hc-rank-name", ".hc-rank-track", ".hc-rank-share"].map(function(part) {'
            . ' return Array.prototype.map.call(rows, function(row) { return Math.round(row.querySelector(":scope > " + part).getBoundingClientRect().left); })'
            . '.filter(function(left, index, all) { return all.indexOf(left) === index; }).length; }); })()';
        $browser = pageScriptsTestBrowser();

        try {
            $page = pageScriptsTestOpen($browser, pageScriptsTestDocument('<div style="width: 900px">' . $render() . '</div>', []));
            $result = pageScriptsTestEval($page, $columns);
        } finally {
            $browser->close();
        }

        expect($result)->toBe([1, 1, 1]);
    });

    // The page labels in view and the toggle's state.
    $labels = '(function() { var group = document.querySelector("[data-hc-breakdown=\"path\"]"); var button = group.querySelector("[data-hc-rows-toggle]");'
        . ' return { labels: Array.prototype.filter.call(group.querySelectorAll("li"), function(row) { return row.offsetParent !== null; })'
        . '.map(function(row) { return row.querySelector(".hc-rank-label").textContent; }),'
        . ' expanded: button.getAttribute("aria-expanded"), text: button.textContent.trim() }; })()';
    $click = 'document.querySelector("[data-hc-breakdown=\"path\"] [data-hc-rows-toggle]").click()';

    it('keeps the filtering row in view when it is the only row past the fifth, and the toggle still works', function() use ($render, $labels, $click) {
        $browser = pageScriptsTestBrowser();

        try {
            $page = pageScriptsTestOpen($browser, pageScriptsTestDocument($render(6, 'tag:path=/page-6'), [pageScriptsTestScript('trace.js')]));
            $loaded = pageScriptsTestEval($page, $labels);
            pageScriptsTestEval($page, $click);
            $opened = pageScriptsTestEval($page, $labels);
            pageScriptsTestEval($page, $click);
            $closed = pageScriptsTestEval($page, $labels);
        } finally {
            $browser->close();
        }

        $all = ['/page-1', '/page-2', '/page-3', '/page-4', '/page-5', '/page-6', 'No page recorded'];

        expect($loaded)->toBe(['labels' => $all, 'expanded' => 'false', 'text' => 'Show all 6'])
            ->and($opened)->toBe(['labels' => $all, 'expanded' => 'true', 'text' => 'Show fewer'])
            ->and($closed)->toBe(['labels' => $all, 'expanded' => 'false', 'text' => 'Show all 6']);
    });

    it('keeps a row chosen past the fifth in view on Show fewer after the pane swaps in place, and folds it once it is no longer chosen', function() use ($render, $labels, $click) {
        // The pane swap answers with a pane and the URL the server settled on, as the occurrence action does.
        $answer = 'function(filter) { window.fetch = function() { return Promise.resolve({ ok: true, json: function() { return Promise.resolve({'
            . ' success: true, html: \'<section data-hc-occurrence-pane data-error-id="7"><h2 id="hc-occurrence-heading" tabindex="-1">Occurrence</h2></section>\','
            . ' url: location.pathname + (filter ? "?occurrences=" + encodeURIComponent(filter) : "") }); } }); }; }';
        $marked = fn(?string $filter) => $filter === null
            ? '!document.querySelector("#hc-where-who [aria-current]")'
            : '!!document.querySelector("#hc-where-who [aria-current][data-hc-filter-value=\"" + ' . json_encode($filter) . ' + "\"]")';
        $browser = pageScriptsTestBrowser();

        try {
            $page = pageScriptsTestOpen($browser, pageScriptsTestDocument($render() . '<section data-hc-occurrence-pane data-error-id="7"></section>', [
                pageScriptsTestScript('trace.js'),
                pageScriptsTestScript('occurrence.js'),
            ]));
            pageScriptsTestEval($page, $click);
            pageScriptsTestEval($page, '(' . $answer . ')("tag:path=/page-7"), window.Hiccup.loadOccurrence(location.pathname + "?occurrences=tag%3Apath%3D%2Fpage-7#hc-occurrence")');
            $chosen = pageScriptsTestWaitFor($page, $marked('tag:path=/page-7'));
            $open = pageScriptsTestEval($page, $labels);
            pageScriptsTestEval($page, $click);
            $fewer = pageScriptsTestEval($page, $labels);
            pageScriptsTestEval($page, '(' . $answer . ')(""), window.Hiccup.loadOccurrence(location.pathname + "#hc-occurrence")');
            $cleared = pageScriptsTestWaitFor($page, $marked(null));
            $unchosen = pageScriptsTestEval($page, $labels);
        } finally {
            $browser->close();
        }

        $top = ['/page-1', '/page-2', '/page-3', '/page-4', '/page-5'];

        expect($chosen)->toBeTrue()
            ->and($open)->toBe(['labels' => [...$top, '/page-6', '/page-7'], 'expanded' => 'true', 'text' => 'Show fewer'])
            ->and($fewer)->toBe(['labels' => [...$top, '/page-7'], 'expanded' => 'false', 'text' => 'Show all 7'])
            ->and($cleared)->toBeTrue()
            ->and($unchosen)->toBe(['labels' => $top, 'expanded' => 'false', 'text' => 'Show all 7']);
    });

    it('draws the missing row\'s bar in CanvasText with the others in forced colours', function() {
        $html = Craft::$app->getView()->renderTemplate('hiccup/_error/where-who', [
            'error' => ['id' => 7, 'count' => 98],
            'breakdown' => ['path' => ['/a' => 50]],
            'canViewUsers' => false,
            'users' => [],
            'showGroups' => false,
            'showPlan' => false,
        ], View::TEMPLATE_MODE_CP) . pageScriptsTestCpStyles();
        $fills = '(function() { return Array.prototype.map.call(document.querySelectorAll("[data-hc-breakdown=\"path\"] .hc-rank-fill"), function(fill) { return getComputedStyle(fill).backgroundColor; }); })()';
        $browser = pageScriptsTestBrowser();

        try {
            $page = pageScriptsTestOpen($browser, pageScriptsTestDocument($html, []));
            $normal = pageScriptsTestEval($page, $fills);
            $page->getSession()->sendMessageSync(new Message('Emulation.setEmulatedMedia', ['features' => [['name' => 'forced-colors', 'value' => 'active']]]), 5000);
            $forced = pageScriptsTestEval($page, '({ active: matchMedia("(forced-colors: active)").matches, fills: ' . $fills . ', text: getComputedStyle(document.body).color })');
        } finally {
            $browser->close();
        }

        expect($normal)->toHaveCount(2)
            ->and($normal[0])->not->toBe($normal[1])
            ->and($forced['active'])->toBeTrue()
            ->and($forced['fills'])->toBe([$forced['text'], $forced['text']]);
    });

    it('gives every list a count column wide enough for five digits, and stops a wide list at its measure', function() {
        $html = '<div style="width: 1400px">' . Craft::$app->getView()->renderTemplate('hiccup/_error/where-who', [
            'error' => ['id' => 7, 'count' => 30000],
            'breakdown' => [
                'path' => ['/a' => 12345, '/b' => 2],
                'site' => ['main' => 3],
                'plan' => ['gold' => 2],
            ],
            'canViewUsers' => false,
            'users' => [],
            'showGroups' => false,
            'showPlan' => true,
        ], View::TEMPLATE_MODE_CP) . '</div>' . pageScriptsTestCpStyles();
        $measure = '(function() { return Array.prototype.map.call(document.querySelectorAll(".hc-rank-list"), function(list) {'
            . ' return { key: list.closest("[data-hc-breakdown]").getAttribute("data-hc-breakdown"), count: Math.round(list.querySelector(".hc-rank-count").getBoundingClientRect().width),'
            . ' list: Math.round(list.getBoundingClientRect().width), group: Math.round(list.closest("[data-hc-breakdown]").getBoundingClientRect().width),'
            . ' fontRem: parseFloat(getComputedStyle(document.documentElement).fontSize) }; }); })()';
        $browser = pageScriptsTestBrowser();

        try {
            $page = pageScriptsTestOpen($browser, pageScriptsTestDocument($html, []));
            $lists = pageScriptsTestEval($page, $measure);
        } finally {
            $browser->close();
        }

        $byKey = array_column($lists, null, 'key');

        expect(array_keys($byKey))->toBe(['path', 'site', 'plan'])
            ->and(array_unique(array_column($lists, 'count')))->toHaveCount(1)
            // Pages runs the full width of the pane, and its list stops at 40rem inside it.
            ->and($byKey['path']['group'])->toBeGreaterThan((int)round(40 * $byKey['path']['fontRem']))
            ->and($byKey['path']['list'])->toBe((int)round(40 * $byKey['path']['fontRem']));
    });
});

describe('The Browser and OS lines', function() {
    it('draws the dot between values on one line and never at the start of a wrapped line', function() {
        $body = Craft::$app->getView()->renderTemplate('hiccup/_error/where-who', [
            'error' => ['id' => 7, 'count' => 20],
            'breakdown' => ['os' => ['macOS' => 3, 'Android' => 2, 'iOS' => 2, 'Linux' => 1, 'Windows' => 1]],
            'canViewUsers' => false,
            'users' => [],
            'showGroups' => false,
            'showPlan' => false,
        ], View::TEMPLATE_MODE_CP)
            // Craft's visually-hidden class keeps the spoken counts out of the line's width, as in the control panel.
            . '<style>.visually-hidden { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0); white-space: nowrap; }</style>'
            . '<style>' . (string)file_get_contents(dirname(__DIR__, 2) . '/src/assets/dist/css/cp.css') . '</style>';
        $measure = '(function() { var list = document.querySelector("[data-hc-breakdown=\"os\"] .hc-compact-list"); var box = list.getBoundingClientRect(); var items = list.children; var out = [];'
            . ' for (var i = 1; i < items.length; i++) { var prev = items[i - 1].getBoundingClientRect(); var r = items[i].getBoundingClientRect(); var dot = getComputedStyle(items[i], "::before");'
            . ' var left = r.left + parseFloat(dot.left); var startsLine = r.top > prev.top + 2;'
            . ' out.push({ startsLine: startsLine, drawn: left >= box.left - 0.5, inGap: startsLine || (left >= prev.right - 0.5 && left + parseFloat(dot.width) <= r.left + 0.5) }); }'
            . ' return { clip: getComputedStyle(list).clipPath, items: out }; })()';
        $browser = pageScriptsTestBrowser();

        try {
            $page = pageScriptsTestOpen($browser, pageScriptsTestDocument('<div style="width: 900px">' . $body . '</div>', []));
            $wide = pageScriptsTestEval($page, $measure);
            $page = pageScriptsTestOpen($browser, pageScriptsTestDocument('<div style="width: 260px">' . $body . '</div>', []));
            $narrow = pageScriptsTestEval($page, $measure);
        } finally {
            $browser->close();
        }

        expect($wide['clip'])->toBe('inset(-4px 0px)')
            ->and(array_unique(array_map('serialize', $wide['items'])))->toBe([serialize(['startsLine' => false, 'drawn' => true, 'inGap' => true])])
            ->and(array_filter($narrow['items'], fn(array $item) => $item['startsLine']))->not->toBe([]);

        foreach ($narrow['items'] as $item) {
            expect($item['drawn'])->toBe(!$item['startsLine'])
                ->and($item['inGap'])->toBeTrue();
        }
    });
});

describe('Marking the filtering row in Where and who', function() {
    $render = fn(string $filter): string => Craft::$app->getView()->renderTemplate('hiccup/_error/where-who', [
        'error' => ['id' => 7, 'count' => 70],
        'breakdown' => [
            'path' => ['/a' => 20, '/b' => 15],
            'site' => ['main' => 70],
            'browser' => ['Chrome' => 70],
        ],
        'canViewUsers' => false,
        'users' => [],
        'showGroups' => false,
        'showPlan' => false,
        'activeFilter' => $filter,
    ], View::TEMPLATE_MODE_CP);
    // The pane swap answers with a pane and the URL the server settled on, as the occurrence action does.
    $answer = 'function(filter) { window.fetch = function() { return Promise.resolve({ ok: true, json: function() { return Promise.resolve({'
        . ' success: true, html: \'<section data-hc-occurrence-pane data-error-id="7"><h2 id="hc-occurrence-heading" tabindex="-1">Occurrence</h2></section>\','
        . ' url: location.pathname + (filter ? "?occurrences=" + encodeURIComponent(filter) : "") }); } }); }; }';
    $state = '(function() { return Array.prototype.map.call(document.querySelectorAll("[data-hc-filter-value]"), function(link) {'
        . ' var row = link.closest("[data-hc-filter-row]");'
        . ' return { value: link.getAttribute("data-hc-filter-value"), current: link.getAttribute("aria-current"), clears: link.getAttribute("href") === document.querySelector("#hc-where-who").getAttribute("data-hc-clear-href"),'
        . ' own: link.getAttribute("href") === link.getAttribute("data-hc-filter-href"), marked: row.classList.contains("hc-filtering"),'
        . ' tag: Array.prototype.some.call(row.querySelectorAll("[data-hc-filtering]"), function(tag) { return !tag.hidden; }) }; }); })()';
    $expected = fn(?string $on) => array_map(fn(string $value) => [
        'value' => $value,
        'current' => $value === $on ? 'true' : null,
        'clears' => $value === $on,
        'own' => $value !== $on,
        'marked' => $value === $on,
        'tag' => $value === $on,
    ], ['tag:path=/a', 'tag:path=/b', 'tag:site=main', 'tag:browser=Chrome']);

    it('moves the mark to the row the swapped-in pane is filtered on, and clears it when the pane has no filter', function() use ($render, $answer, $state, $expected) {
        $browser = pageScriptsTestBrowser();

        try {
            $page = pageScriptsTestOpen($browser, pageScriptsTestDocument($render('tag:path=/a') . '<section data-hc-occurrence-pane data-error-id="7"></section>', [
                pageScriptsTestScript('trace.js'),
                pageScriptsTestScript('occurrence.js'),
            ]));
            $loaded = pageScriptsTestEval($page, $state);
            pageScriptsTestEval($page, '(' . $answer . ')("tag:site=main"), window.Hiccup.loadOccurrence(location.pathname + "?occurrences=tag%3Asite%3Dmain#hc-occurrence")');
            $site = pageScriptsTestEval($page, $state);
            pageScriptsTestEval($page, '(' . $answer . ')(""), window.Hiccup.loadOccurrence(location.pathname + "#hc-occurrence")');
            $cleared = pageScriptsTestEval($page, $state);
        } finally {
            $browser->close();
        }

        expect($loaded)->toBe($expected('tag:path=/a'))
            ->and($site)->toBe($expected('tag:site=main'))
            ->and($cleared)->toBe($expected(null));
    });
});

describe('Shift+J and Shift+K', function() {
    $pane = function(bool $oldestEnd = false, bool $newestEnd = false): string {
        $url = fn(int $occurrence) => '/admin/hiccup/errors/7?occurrence=' . $occurrence;

        return '<div data-hc-occurrence-pane data-error-id="7" data-occurrence-id="3"'
            . ($newestEnd ? '' : ' data-hc-occurrence-newest="' . $url(5) . '"')
            . ($oldestEnd ? '' : ' data-hc-occurrence-oldest="' . $url(1) . '"') . '>'
            . '<h2 id="hc-occurrence-heading" tabindex="-1">Occurrence 3 of 5</h2>'
            . ($newestEnd ? '' : '<a href="' . $url(4) . '" data-hc-occurrence-nav="newer">Newer</a>')
            . ($oldestEnd ? '' : '<a href="' . $url(2) . '" data-hc-occurrence-nav="older">Older</a>')
            . '<form class="hc-occurrence-filter"><select id="hc-occurrence-filter" name="occurrences"><option value="">All</option></select></form>'
            . '</div><input id="hc-test-field" type="text">';
    };
    $document = fn(string $body): string => pageScriptsTestDocument($body, [
        pageScriptsTestVendor('jquery/dist/jquery.js'),
        pageScriptsTestVendor('garnish/dist/garnish.js'),
        pageScriptsTestScript('occurrence.js'),
    ]);
    // The occurrence each recorded request asks for.
    $requested = 'window.fetchCalls.map(function(url) { return new URL(url, location.href).searchParams.get("occurrence"); })';

    it('goes to the oldest and the newest kept occurrence, as j and k go one step', function(string $key, int $keyCode, int $modifiers, string $expected) use ($pane, $document, $requested) {
        $browser = pageScriptsTestBrowser();

        try {
            $page = pageScriptsTestOpen($browser, $document($pane()));
            pageScriptsTestPress($page, $key, $keyCode, $modifiers);
            $result = pageScriptsTestEval($page, $requested);
        } finally {
            $browser->close();
        }

        expect($result)->toBe([$expected]);
    })->with([
        'Shift+J, the oldest' => ['J', 74, 8, '1'],
        'Shift+K, the newest' => ['K', 75, 8, '5'],
        'j, one older' => ['j', 74, 0, '2'],
        'k, one newer' => ['k', 75, 0, '4'],
    ]);

    it('does nothing at the end it would go to', function(bool $oldestEnd, string $key, int $keyCode) use ($pane, $document, $requested) {
        $browser = pageScriptsTestBrowser();

        try {
            $page = pageScriptsTestOpen($browser, $document($pane($oldestEnd, !$oldestEnd)));
            pageScriptsTestPress($page, $key, $keyCode, 8);
            $result = pageScriptsTestEval($page, $requested);
        } finally {
            $browser->close();
        }

        expect($result)->toBe([]);
    })->with([
        'Shift+J on the oldest' => [true, 'J', 74],
        'Shift+K on the newest' => [false, 'K', 75],
    ]);

    it('ignores Shift+J with another modifier, and a held key', function(int $modifiers, bool $repeat) use ($pane, $document, $requested) {
        $browser = pageScriptsTestBrowser();

        try {
            $page = pageScriptsTestOpen($browser, $document($pane()));
            pageScriptsTestPress($page, 'J', 74, $modifiers, $repeat);
            $result = pageScriptsTestEval($page, $requested);
        } finally {
            $browser->close();
        }

        expect($result)->toBe([]);
    })->with([
        'Ctrl' => [8 | 2, false],
        'Alt' => [8 | 1, false],
        'Meta' => [8 | 4, false],
        'held' => [8, true],
    ]);

    it('leaves Shift+J to a field that takes typing, and takes it back once focus leaves', function() use ($pane, $document, $requested) {
        $browser = pageScriptsTestBrowser();

        try {
            $page = pageScriptsTestOpen($browser, $document($pane()));
            $results = [];

            foreach (['#hc-test-field', '#hc-occurrence-filter'] as $field) {
                pageScriptsTestEval($page, 'document.querySelector(' . json_encode($field) . ').focus()');
                pageScriptsTestPress($page, 'J', 74, 8);
                $results[$field] = pageScriptsTestEval($page, $requested);
            }

            pageScriptsTestEval($page, 'document.activeElement.blur()');
            pageScriptsTestPress($page, 'J', 74, 8);
            $results['after blur'] = pageScriptsTestEval($page, $requested);
        } finally {
            $browser->close();
        }

        expect($results)->toBe([
            '#hc-test-field' => [],
            '#hc-occurrence-filter' => [],
            'after blur' => ['1'],
        ]);
    });
});

describe('The occurrence pane bar and sections', function() {
    // An error with two bot occurrences and one from a person, each with a request, as an admin
    // sees it. The pane is cut from the page, and the bots pane comes from the occurrence action.
    $fixture = function(): array {
        $id = occurrencesTestError();
        $request = Json::encode([
            'method' => 'POST',
            'url' => 'https://example.test/login',
            'headers' => ['accept' => 'text/html', 'cookie' => '[masked]'],
            'body' => ['loginName' => 'siobhan', 'password' => '[masked]'],
        ]);
        occurrencesTestOccurrence($id, 30, ['visitor' => 'bot', 'request' => $request]);
        occurrencesTestOccurrence($id, 20, ['visitor' => 'bot', 'request' => $request]);
        occurrencesTestOccurrence($id, 10, ['visitor' => 'likely-human', 'request' => $request]);

        test()->actingAs(UserFactory::factory()->admin(true)->create());
        $page = test()->get('admin/hiccup/errors/' . $id)->assertOk()->content;
        $bots = Json::decode(test()->http('get', 'actions/hiccup/errors/occurrence?id=' . $id . '&occurrences=bots')
            ->addHeader('Accept', 'application/json')
            ->send()
            ->assertOk()
            ->content);

        // The links point at the control panel's own host; the test page has the web container's origin.
        $cpUrl = UrlHelper::cpUrl('hiccup/errors/' . $id);
        $host = (string)parse_url($cpUrl, PHP_URL_SCHEME) . '://' . (string)parse_url($cpUrl, PHP_URL_HOST);
        $local = fn(string $html) => str_replace($host, 'http://localhost', $html);

        return [
            'pane' => $local(pageScriptsTestCut($page, ['//section[@id="hc-occurrence"]'])),
            'bots' => ['html' => $local($bots['html']), 'url' => $local($bots['url'])] + $bots,
            'path' => (string)parse_url($cpUrl, PHP_URL_PATH),
        ];
    };
    $at = fn(array $data) => 'history.replaceState(null, "", ' . json_encode($data['path']) . ')';
    // Craft's cp.js defines the jQuery plugin and calls it on page load; this does the same, so the
    // scripts meet the menu as they do in the control panel.
    $menus = 'jQuery.fn.disclosureMenu = function() { return this.each(function() { var trigger = jQuery(this);'
        . ' if (!trigger.data("trigger") && trigger.attr("aria-controls")) { new Garnish.DisclosureMenu(trigger); } }); };'
        . ' jQuery("[data-disclosure-trigger]").disclosureMenu();';
    $document = fn(string $body) => pageScriptsTestDocument('<style>.menu:not(.visible) { display: none; }</style>'
        . '<script>window.addEventListener("error", function(e) { (window.pageErrors = window.pageErrors || []).push(e.message); });</script>'
        . $body, [
            pageScriptsTestVendor('jquery/dist/jquery.js'),
            pageScriptsTestVendor('jqueryui/dist/jquery-ui.js'),
            pageScriptsTestVendor('velocity/dist/velocity.js'),
            pageScriptsTestVendor('garnish/dist/garnish.js'),
            $menus,
            pageScriptsTestScript('trace.js'),
            pageScriptsTestScript('occurrence.js'),
        ]);
    // The next fetch answers with this JSON, and every fetch is still recorded.
    $answer = fn(array $json) => 'window.fetch = function(url) { window.fetchCalls.push(String(url)); return Promise.resolve({ ok: true,'
        . ' json: function() { return Promise.resolve(' . json_encode($json) . '); } }); }';
    $filters = 'window.fetchCalls.map(function(url) { return new URL(url, location.href).searchParams.get("occurrences"); })';
    // A section counts as open when its details element is open and its content takes room.
    $sections = '(function() { var out = {}; document.querySelectorAll("details[data-hc-section]").forEach(function(section) {'
        . ' out[section.id] = section.open && section.querySelector(".hc-disclosure-content").getClientRects().length > 0; }); return out; })()';

    it('applies a Show choice on choosing it, closes the menu, and leaves one working menu, the chip and the shortcuts after the pane swaps', function() use ($fixture, $document, $answer, $filters, $at) {
        $data = $fixture();
        $browser = pageScriptsTestBrowser();

        try {
            $page = pageScriptsTestOpen($browser, $document($data['pane']));
            pageScriptsTestEval($page, $at($data));
            pageScriptsTestEval($page, 'document.getElementById("hc-occurrence-show").click()');
            $opened = pageScriptsTestEval($page, 'document.getElementById("hc-occurrence-show").getAttribute("aria-expanded")');
            pageScriptsTestEval($page, $answer($data['bots']));
            pageScriptsTestEval($page, 'document.querySelector("[data-hc-occurrence-show=\"bots\"]").click()');
            pageScriptsTestWaitFor($page, 'document.querySelector("[data-hc-occurrence-chip]")');
            $swapped = pageScriptsTestEval($page, '({ filters: ' . $filters . ', focus: document.activeElement.id,'
                . ' menus: document.querySelectorAll("#hc-occurrence-show-menu").length, chip: document.querySelector("[data-hc-occurrence-chip]").textContent,'
                . ' label: document.getElementById("hc-occurrence-show").textContent.trim(), heading: document.getElementById("hc-occurrence-heading").textContent.trim(),'
                . ' scope: document.querySelector("[data-hc-occurrence-scope]").textContent.trim(),'
                . ' clear: (function(url) { return [url.pathname, url.searchParams.has("occurrences"), url.searchParams.has("occurrence"), url.hash]; })'
                . '(new URL(document.querySelector("[data-hc-occurrence-clear]").href)) })');
            pageScriptsTestEval($page, 'document.getElementById("hc-occurrence-show").click()');
            $reopened = pageScriptsTestEval($page, 'document.getElementById("hc-occurrence-show").getAttribute("aria-expanded")');
            pageScriptsTestPress($page, 'Escape', 27);
            pageScriptsTestEval($page, 'document.activeElement.blur()');
            pageScriptsTestPress($page, 'j', 74);
            $stepped = pageScriptsTestEval($page, 'window.fetchCalls.map(function(url) { var params = new URL(url, location.href).searchParams; return [params.get("occurrence") !== null, params.get("occurrences")]; })');
            pageScriptsTestEval($page, $answer($data['bots']));
            pageScriptsTestEval($page, '(window.fetchCalls = [], document.querySelector("[data-hc-occurrence-clear]").click())');
            $cleared = pageScriptsTestEval($page, $filters);
            $errors = pageScriptsTestEval($page, 'window.pageErrors || []');
        } finally {
            $browser->close();
        }

        expect($opened)->toBe('true')
            ->and($swapped)->toBe([
                'filters' => ['bots'],
                'focus' => 'hc-occurrence-show',
                'menus' => 1,
                'chip' => 'Bots',
                'label' => 'Bots',
                'heading' => 'Occurrence 1 of 2',
                'scope' => 'Showing 2 of the 3 kept occurrences, from bots',
                // The chip clears the filter: the error's page with no filter and no occurrence.
                'clear' => [$data['path'], false, false, '#hc-occurrence'],
            ])
            ->and($reopened)->toBe('true')
            ->and($stepped[1])->toBe([true, 'bots'])
            ->and($cleared)->toBe([null])
            ->and($errors)->toBe([]);
    });

    it('opens Request and closes the other sections at first, and keeps each one as it was left, across a reload and a pane swap', function() use ($fixture, $document, $answer, $sections) {
        $data = $fixture();
        $browser = pageScriptsTestBrowser();

        try {
            $page = pageScriptsTestOpen($browser, $document($data['pane']));
            $first = pageScriptsTestEval($page, $sections);
            pageScriptsTestEval($page, 'document.querySelector("#hc-request-headers > summary").click()');
            pageScriptsTestEval($page, 'document.querySelector("#hc-request > summary").click()');
            pageScriptsTestWaitFor($page, 'Object.keys(JSON.parse(localStorage.getItem("hiccup.sections") || "{}")).length === 2');
            $toggled = pageScriptsTestEval($page, $sections);
            $stored = pageScriptsTestEval($page, 'JSON.parse(localStorage.getItem("hiccup.sections"))');
            $page = pageScriptsTestOpen($browser, $document($data['pane']));
            $reloaded = pageScriptsTestEval($page, $sections);
            pageScriptsTestEval($page, $answer($data['bots']));
            pageScriptsTestEval($page, 'window.Hiccup.loadOccurrence(location.pathname + "?occurrences=bots#hc-occurrence")');
            pageScriptsTestWaitFor($page, 'document.querySelector("[data-hc-occurrence-chip]")');
            $swapped = pageScriptsTestEval($page, $sections);
        } finally {
            $browser->close();
        }

        $closed = ['hc-request' => true, 'hc-request-headers' => false, 'hc-request-body' => false, 'hc-environment' => false];
        $left = ['hc-request' => false, 'hc-request-headers' => true, 'hc-request-body' => false, 'hc-environment' => false];

        expect($first)->toBe($closed)
            ->and($toggled)->toBe($left)
            ->and($stored)->toBe(['hc-request-headers' => true, 'hc-request' => false])
            ->and($reloaded)->toBe($left)
            ->and($swapped)->toBe($left);
    });

    it('opens Request and closes the rest, and opens and closes each by its summary, when the script never runs, with each copy button first in the markup and drawn on the right', function() use ($fixture, $sections) {
        $data = $fixture();
        $browser = pageScriptsTestBrowser();

        try {
            // The page without occurrence.js, as when it fails to load: only the browser's own disclosure is left.
            $page = pageScriptsTestOpen($browser, pageScriptsTestDocument(pageScriptsTestCpStyles() . $data['pane'], []));
            $first = pageScriptsTestEval($page, $sections);
            pageScriptsTestEval($page, 'document.querySelector("#hc-request-headers > summary").click()');
            pageScriptsTestEval($page, 'document.querySelector("#hc-request > summary").click()');
            $toggled = pageScriptsTestEval($page, $sections);
            $look = pageScriptsTestEval($page, '(function() { var summary = document.querySelector("#hc-request-headers > summary");'
                . ' return { marker: getComputedStyle(summary).listStyleType, display: getComputedStyle(summary).display,'
                . ' chevron: getComputedStyle(summary.querySelector(".hc-disclosure-chevron")).transform !== "none",'
                . ' closedChevron: getComputedStyle(document.querySelector("#hc-environment .hc-disclosure-chevron")).transform,'
                . ' copyOutside: document.querySelector("#hc-request-headers").parentNode.querySelector(".hc-disclosure-tools > [data-hc-copy-text]") !== null,'
                . ' copyInSummary: document.querySelectorAll("summary [data-hc-copy-text], summary button").length,'
                . ' copyFirst: document.querySelector("#hc-request-headers").parentNode.firstElementChild.classList.contains("hc-disclosure-tools"),'
                . ' copyRight: (function(row) { var tools = row.querySelector(".hc-disclosure-tools").getBoundingClientRect(), details = row.querySelector("details").getBoundingClientRect();'
                . ' return tools.left >= details.right && Math.abs(tools.top - details.top) < 1; })(document.querySelector("#hc-request-headers").parentNode),'
                . ' stored: localStorage.getItem("hiccup.sections") }; })()');
        } finally {
            $browser->close();
        }

        expect($first)->toBe(['hc-request' => true, 'hc-request-headers' => false, 'hc-request-body' => false, 'hc-environment' => false])
            ->and($toggled)->toBe(['hc-request' => false, 'hc-request-headers' => true, 'hc-request-body' => false, 'hc-environment' => false])
            ->and($look)->toBe([
                'marker' => 'none',
                'display' => 'flex',
                'chevron' => true,
                'closedChevron' => 'none',
                'copyOutside' => true,
                'copyInSummary' => 0,
                'copyFirst' => true,
                'copyRight' => true,
                'stored' => null,
            ]);
    });

    it('sizes the copy link button as Craft sizes the Show and step buttons beside it, with and without the filter chip, at 1424 and 720', function() use ($fixture, $document, $answer, $at) {
        $data = $fixture();
        $browser = pageScriptsTestBrowser();
        $measure = '(function() { var height = function(selector) { var el = document.querySelector(selector); return el && el.offsetParent !== null ? Math.round(el.getBoundingClientRect().height * 10) / 10 : null; };'
            . ' var link = document.querySelector(".hc-occurrence-link");'
            . ' return { link: height(".hc-occurrence-link"), show: height("#hc-occurrence-show"), step: height("[data-hc-occurrence-nav]"),'
            . ' chip: !!document.querySelector("[data-hc-occurrence-chip]"),'
            // On the Show button's row, the two share a middle.
            . ' middle: (function(a, b) { return a.top >= b.bottom || b.top >= a.bottom || Math.abs((a.top + a.bottom) / 2 - (b.top + b.bottom) / 2) < 1; })(link.getBoundingClientRect(), document.getElementById("hc-occurrence-show").getBoundingClientRect()) }; })()';
        $results = [];

        try {
            foreach ([1424, 720] as $width) {
                $page = pageScriptsTestOpen($browser, $document(pageScriptsTestCpStyles() . $data['pane']));
                $page->getSession()->sendMessageSync(new Message('Emulation.setDeviceMetricsOverride', ['width' => $width, 'height' => 900, 'deviceScaleFactor' => 1, 'mobile' => false]), 5000);
                pageScriptsTestEval($page, $at($data));
                $results['all-' . $width] = pageScriptsTestEval($page, $measure);
                pageScriptsTestEval($page, $answer($data['bots']));
                pageScriptsTestEval($page, 'document.getElementById("hc-occurrence-show").click()');
                pageScriptsTestEval($page, 'document.querySelector("[data-hc-occurrence-show=\"bots\"]").click()');
                pageScriptsTestWaitFor($page, 'document.querySelector("[data-hc-occurrence-chip]")');
                $results['filtered-' . $width] = pageScriptsTestEval($page, $measure);
            }
        } finally {
            $browser->close();
        }

        foreach ($results as $key => $result) {
            expect($result['link'])->not->toBeNull()
                ->and($result['link'])->toBe($result['show'])
                ->and($result['link'])->toBe($result['step'])
                ->and($result['middle'])->toBeTrue()
                ->and($result['chip'])->toBe(str_starts_with($key, 'filtered'));
        }
    });

    it('draws no separator before a fact that wraps to a new line, and the facts hairline to the card edges', function() {
        // Red separators and a blue hairline, so the pixels show what the clip lets through. The
        // third fact can't fit beside the first two, so it starts the second line.
        $markup = '<style>body { margin: 0; background: #fff; } .hc-occurrence-fact + .hc-occurrence-fact::before { border-inline-start-color: rgb(255, 0, 0) !important; }'
            . ' .hc-occurrence-facts { border-bottom-color: rgb(0, 0, 255) !important; }</style>'
            . '<div id="card" style="width: 400px; margin: 20px; padding: 24px; --pane-padding: 24px;"><dl class="hc-occurrence-facts">'
            . '<div class="hc-occurrence-fact"><dt class="visually-hidden">When</dt><dd>11 Dec</dd></div>'
            . '<div class="hc-occurrence-fact"><dt class="visually-hidden">Who</dt><dd>Declan</dd></div>'
            . '<div class="hc-occurrence-fact"><dt class="visually-hidden">Site</dt><dd style="white-space: nowrap; display: inline-block; width: 300px;">Craft 5</dd></div>'
            . '</dl></div>';
        $browser = pageScriptsTestBrowser();

        try {
            $page = pageScriptsTestOpen($browser, pageScriptsTestDocument(pageScriptsTestCpStyles() . $markup, []));
            $page->getSession()->sendMessageSync(new Message('Emulation.setDeviceMetricsOverride', ['width' => 600, 'height' => 300, 'deviceScaleFactor' => 1, 'mobile' => false]), 5000);
            $layout = pageScriptsTestEval($page, '(function() { var list = document.querySelector(".hc-occurrence-facts"); var facts = list.children;'
                . ' var gap = parseFloat(getComputedStyle(list).columnGap) / 2; var box = function(n) { return n.getBoundingClientRect(); };'
                . ' var at = function(n) { var r = box(n); return { x: Math.round(r.left - gap - 0.5), y: Math.round(r.top + r.height / 2), top: Math.round(r.top) }; };'
                . ' var l = box(list); return { second: at(facts[1]), wrapped: at(facts[2]), first: at(facts[0]), list: { left: Math.round(l.left), right: Math.round(l.right), bottom: Math.round(l.bottom) },'
                . ' card: { left: Math.round(box(document.getElementById("card")).left), right: Math.round(box(document.getElementById("card")).right) } }; })()');
            $image = imagecreatefromstring((string)base64_decode($page->screenshot(['format' => 'png'])->getBase64()));
        } finally {
            $browser->close();
        }

        expect($image)->not->toBeFalse();

        // Whether any pixel a column either side of the point is mostly the colour on the given channel.
        $tinted = function(int $x, int $y, string $channel) use ($image): bool {
            foreach ([$x - 1, $x, $x + 1] as $column) {
                $rgb = imagecolorat($image, $column, $y);
                $colour = ['red' => ($rgb >> 16) & 0xFF, 'green' => ($rgb >> 8) & 0xFF, 'blue' => $rgb & 0xFF];
                $others = array_diff_key($colour, [$channel => true]);

                if ($colour[$channel] > 150 && max($others) < 120) {
                    return true;
                }
            }

            return false;
        };

        expect($layout['wrapped']['top'])->toBeGreaterThan($layout['first']['top'])
            ->and($layout['second']['top'])->toBe($layout['first']['top'])
            ->and($layout['list']['left'])->toBe($layout['card']['left'])
            ->and($tinted($layout['second']['x'], $layout['second']['y'], 'red'))->toBeTrue()
            ->and($tinted($layout['wrapped']['x'], $layout['wrapped']['y'], 'red'))->toBeFalse()
            ->and($tinted($layout['list']['left'] + 1, $layout['list']['bottom'] - 1, 'blue'))->toBeTrue()
            ->and($tinted($layout['list']['right'] - 2, $layout['list']['bottom'] - 1, 'blue'))->toBeTrue();
    });

    it('opens the section a link points at and brings it into view, on load and when the hash changes, without remembering it', function() use ($fixture, $document, $sections) {
        $data = $fixture();
        // Craft's control panel layout runs this in the head: it keeps the hash and takes it off the address.
        // The scroll is recorded rather than made, as the test page is too short to scroll.
        $layout = '<script>window.LOCATION_HASH = document.location.hash ? decodeURIComponent(document.location.hash.substr(1)) : null;'
            . ' history.replaceState(undefined, undefined, window.location.href.match(/^[^#]*/)[0]);'
            . ' window.scrolled = []; Element.prototype.scrollIntoView = function(options) { window.scrolled.push([this.id, options && options.block]); };</script>';
        $browser = pageScriptsTestBrowser();

        try {
            $page = $browser->createPage();
            $page->navigate(PAGE_SCRIPTS_TEST_ORIGIN . '#hc-request-body')->waitForNavigation(Page::LOAD, 15000);
            $page->evaluate('document.open(); document.write(' . json_encode($document($layout . $data['pane'])) . '); document.close(); true')->getReturnValue(15000);
            $loaded = pageScriptsTestEval($page, $sections);
            pageScriptsTestEval($page, 'location.hash = "#hc-environment"');
            $changed = pageScriptsTestEval($page, $sections);
            // A malformed escape names no section, and must not throw.
            pageScriptsTestEval($page, 'location.hash = "#hc-request-headers%E0%A4%A"');
            $malformed = pageScriptsTestEval($page, $sections);
            $result = pageScriptsTestEval($page, '({ stored: localStorage.getItem("hiccup.sections"), scrolled: window.scrolled, errors: window.pageErrors || [] })');
        } finally {
            $browser->close();
        }

        expect($loaded)->toBe(['hc-request' => true, 'hc-request-headers' => false, 'hc-request-body' => true, 'hc-environment' => false])
            ->and($changed)->toBe(['hc-request' => true, 'hc-request-headers' => false, 'hc-request-body' => true, 'hc-environment' => true])
            ->and($malformed)->toBe($changed)
            ->and($result)->toBe([
                'stored' => null,
                'scrolled' => [['hc-request-body', 'nearest'], ['hc-environment', 'nearest']],
                'errors' => [],
            ]);
    });

    it('keeps the shortcuts tip, across reloads and pane swaps, until it is dismissed or the shortcuts are opened, and never shows it while they are off', function() use ($fixture, $document, $answer) {
        $data = $fixture();
        $hint = '!document.querySelector("[data-hc-shortcuts-hint]").hidden';
        $browser = pageScriptsTestBrowser();

        try {
            $page = pageScriptsTestOpen($browser, $document($data['pane']));
            $first = pageScriptsTestEval($page, $hint);
            $page = pageScriptsTestOpen($browser, $document($data['pane']));
            $reloaded = pageScriptsTestEval($page, $hint);
            pageScriptsTestEval($page, $answer($data['bots']));
            pageScriptsTestEval($page, 'window.Hiccup.loadOccurrence(location.pathname + "?occurrences=bots#hc-occurrence")');
            pageScriptsTestWaitFor($page, 'document.querySelector("[data-hc-occurrence-chip]")');
            $swapped = pageScriptsTestEval($page, $hint);
            pageScriptsTestEval($page, 'document.querySelector("[data-hc-shortcuts-hint-dismiss]").click()');
            $dismissed = pageScriptsTestEval($page, '({ shown: ' . $hint . ', focus: document.activeElement.id, seen: localStorage.getItem("hiccup.shortcutsHint") })');
            $page = pageScriptsTestOpen($browser, $document($data['pane']));
            $afterDismiss = pageScriptsTestEval($page, $hint);
        } finally {
            $browser->close();
        }

        $browser = pageScriptsTestBrowser();

        try {
            $page = pageScriptsTestOpen($browser, $document($data['pane']));
            // Craft's lightswitch field, which the dialog builds its setting with.
            pageScriptsTestEval($page, 'window.Craft.ui = { createLightswitchField: function() { var field = document.createElement("div"); field.innerHTML = "<button class=\"lightswitch\" aria-checked=\"true\"></button>"; return [field]; } }');
            pageScriptsTestEval($page, 'document.activeElement.blur()');
            pageScriptsTestPress($page, '?', 191, 8);
            pageScriptsTestWaitFor($page, 'document.querySelector(".hc-shortcuts-modal")');
            $opened = pageScriptsTestEval($page, '({ shown: ' . $hint . ', dialog: document.querySelectorAll(".hc-shortcuts-modal").length, seen: localStorage.getItem("hiccup.shortcutsHint") })');
        } finally {
            $browser->close();
        }

        $browser = pageScriptsTestBrowser();

        try {
            $page = pageScriptsTestOpen($browser, $document('<script>localStorage.setItem("hiccup.shortcuts", "off");</script>' . $data['pane']));
            $off = pageScriptsTestEval($page, $hint);
        } finally {
            $browser->close();
        }

        expect($first)->toBeTrue()
            ->and($reloaded)->toBeTrue()
            ->and($swapped)->toBeTrue()
            ->and($dismissed)->toBe(['shown' => false, 'focus' => 'hc-occurrence-heading', 'seen' => 'seen'])
            ->and($afterDismiss)->toBeFalse()
            ->and($opened)->toBe(['shown' => false, 'dialog' => 1, 'seen' => 'seen'])
            ->and($off)->toBeFalse();
    });

    it('puts the shortcuts tip away without an error when the pane has no heading to move focus to', function() use ($fixture, $document) {
        $data = $fixture();
        $browser = pageScriptsTestBrowser();

        try {
            $page = pageScriptsTestOpen($browser, $document($data['pane']));
            pageScriptsTestEval($page, 'document.getElementById("hc-occurrence-heading").remove()');
            pageScriptsTestEval($page, 'document.querySelector("[data-hc-shortcuts-hint-dismiss]").click()');
            $dismissed = pageScriptsTestEval($page, '({ shown: !document.querySelector("[data-hc-shortcuts-hint]").hidden,'
                . ' seen: localStorage.getItem("hiccup.shortcutsHint"), errors: window.pageErrors || [] })');
        } finally {
            $browser->close();
        }

        expect($dismissed)->toBe(['shown' => false, 'seen' => 'seen', 'errors' => []]);
    });
});

describe('The inbox toolbar, band and keyboard', function() {
    // The toolbar, the bulk form with its band and table, the row snooze menu and the footer,
    // cut from the inbox as an admin sees it with two errors and two filters, so the script
    // runs on the markup Craft serves.
    $inbox = function(string $query = '?search=Script&where=cp&hideBots=1', string $tab = 'all'): string {
        $now = Db::prepareDateForDb(CarbonImmutable::now('UTC'));

        foreach (['FirstScriptException', 'SecondScriptException'] as $class) {
            Db::insert(ErrorRecord::tableName(), [
                'fingerprint' => sha1(StringHelper::randomString(20)),
                'class' => 'App\\' . $class,
                'message' => 'Inbox script test',
                'file' => 'modules/Foo.php',
                'line' => 12,
                'source' => 'web',
                'environment' => 'test',
                'status' => Status::UNRESOLVED,
                'count' => 1,
                'firstSeen' => $now,
                'lastSeen' => $now,
                'lastFrames' => '[]',
                'cpCount' => 1,
                'dateCreated' => $now,
                'dateUpdated' => $now,
                'uid' => StringHelper::UUID(),
            ]);
        }

        test()->actingAs(UserFactory::factory()->admin(true)->create());
        $html = test()->get('admin/hiccup/' . $tab . $query)->assertOk()->content;
        $document = new DOMDocument();
        libxml_use_internal_errors(true);
        $document->loadHTML($html);
        libxml_clear_errors();
        $xpath = new DOMXPath($document);
        $parts = '';

        foreach ([
            '//form[@id="hc-filters"]',
            '//form[@id="hc-filters"]/following-sibling::noscript[1]',
            '//form[@id="hc-bulk-form"]',
            '//button[@id="hc-row-snooze-button"]',
            '//div[@id="hc-row-snooze-menu"]',
            '//div[@class="hc-footer"]',
        ] as $query) {
            foreach ($xpath->query($query) as $node) {
                $parts .= $document->saveHTML($node);
            }
        }

        // Craft's hidden and visually-hidden utility classes, which the markup and the script use, and the plugin's own styles.
        return '<style>.hidden { display: none !important; }'
            . '.visually-hidden { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0); white-space: nowrap; }'
            . (string)file_get_contents(dirname(__DIR__, 2) . '/src/assets/dist/css/cp.css') . '</style>'
            . '<script>window.addEventListener("error", function(e) { (window.pageErrors = window.pageErrors || []).push(e.message); });</script>'
            . $parts;
    };
    // Garnish's HUD needs jQuery UI and Velocity, which the control panel loads before it, and the
    // inbox's shortcuts come from occurrence.js, which the asset bundle loads before inbox.js.
    $document = fn(string $body, bool $withScript = true, bool $withGarnish = true): string => pageScriptsTestDocument($body, array_values(array_filter([
        $withGarnish ? pageScriptsTestVendor('jquery/dist/jquery.js') : null,
        $withGarnish ? pageScriptsTestVendor('jqueryui/dist/jquery-ui.js') : null,
        $withGarnish ? pageScriptsTestVendor('velocity/dist/velocity.js') : null,
        $withGarnish ? pageScriptsTestVendor('garnish/dist/garnish.js') : null,
        $withScript ? pageScriptsTestScript('occurrence.js') : null,
        $withScript ? pageScriptsTestScript('inbox.js') : null,
    ])));
    $state = '(function() {'
        . ' var shown = function(el) { return !!el && el.offsetParent !== null && getComputedStyle(el).visibility !== "hidden"; };'
        . ' var bar = document.getElementById("hc-bulk-bar");'
        . ' return { filters: shown(document.getElementById("hc-filters-button")), sort: shown(document.getElementById("hc-sort-button")),'
        . ' sortSelect: shown(document.getElementById("hc-sort")), apply: shown(document.querySelector(".hc-filter-apply button")),'
        . ' inlinePanel: shown(document.querySelector("#hc-filters > #hc-filter-panel")),'
        . ' quick: shown(document.querySelector(".hc-quick-chip")),'
        . ' bar: shown(bar), resolve: shown(bar.querySelector("button[value=resolve]")), count: bar.querySelector("#hc-bulk-count").textContent.trim(),'
        . ' status: document.getElementById("hc-bulk-status").textContent, clear: shown(document.getElementById("hc-bulk-clear")),'
        . ' bandHeight: Math.round(document.getElementById("hc-band").getBoundingClientRect().height),'
        . ' tableTop: Math.round(document.querySelector(".tableview").getBoundingClientRect().top + window.scrollY),'
        . ' focus: document.activeElement ? document.activeElement.id : null }; })()';
    $recordSubmit = 'HTMLFormElement.prototype.submit = function() { window.submitted = Array.from(new FormData(this).entries()).map(function(pair) { return pair.join("="); }); }';
    $hud = '({ expanded: document.getElementById("hc-filters-button").getAttribute("aria-expanded"), focus: document.activeElement.id,'
        . ' inHud: !!document.activeElement.closest(".hc-filter-hud"), submitted: window.submitted || null, errors: window.pageErrors || [] })';

    it('shows the Filters and Sort buttons, with no Apply button and no inline panel, once the script runs', function() use ($inbox, $document, $state) {
        $markup = $inbox('?search=Script&sort=firstSeen&where=cp');
        $browser = pageScriptsTestBrowser();

        try {
            $page = pageScriptsTestOpen($browser, $document($markup));
            $result = pageScriptsTestEval($page, $state);
            $disabled = pageScriptsTestEval($page, '({ input: document.querySelector("[data-hc-sort-input]").disabled, select: document.getElementById("hc-sort").disabled,'
                . ' sent: Array.from(new FormData(document.getElementById("hc-filters")).getAll("sort")) })');
        } finally {
            $browser->close();
        }

        expect($result)->toMatchArray(['filters' => true, 'sort' => true, 'sortSelect' => false, 'apply' => false, 'inlinePanel' => false])
            ->and($disabled)->toBe(['input' => false, 'select' => true, 'sent' => ['firstSeen']]);
    });

    it('keeps the panel in the toolbar with its Apply button and sort select when there is no Garnish to build the HUD and Sort menu with', function() use ($inbox, $document, $state) {
        $markup = $inbox('?search=Script&sort=firstSeen&where=cp&hideBots=1');
        $browser = pageScriptsTestBrowser();

        try {
            $page = pageScriptsTestOpen($browser, $document($markup, true, false));
            $result = pageScriptsTestEval($page, $state);
            pageScriptsTestEval($page, 'document.getElementById("hc-sort").value = "count"');
            $sent = pageScriptsTestEval($page, 'Array.from(new FormData(document.getElementById("hc-filters")).getAll("sort"))');
        } finally {
            $browser->close();
        }

        expect($result)->toMatchArray(['filters' => false, 'sort' => false, 'sortSelect' => true, 'apply' => true, 'inlinePanel' => true])
            ->and($sent)->toBe(['count']);
    });

    it('says in the HUD when the filters apply, and applies them when the shade is clicked', function() use ($inbox, $document, $recordSubmit, $hud) {
        $markup = $inbox();
        $browser = pageScriptsTestBrowser();

        try {
            $page = pageScriptsTestOpen($browser, $document($markup));
            pageScriptsTestEval($page, $recordSubmit);
            pageScriptsTestEval($page, 'document.getElementById("hc-filters-button").focus() || document.getElementById("hc-filters-button").click()');
            $hint = pageScriptsTestEval($page, '(function() { var hint = document.getElementById("hc-filter-hint");'
                . ' return { shown: hint.offsetParent !== null && !!hint.closest(".hc-filter-hud"), text: hint.textContent.trim(),'
                . ' describes: document.getElementById("hc-filter-panel").getAttribute("aria-describedby") }; })()');
            pageScriptsTestEval($page, '(function() { var where = document.getElementById("hc-where"); where.value = "site"; where.dispatchEvent(new Event("change", { bubbles: true })); })()');
            pageScriptsTestEval($page, 'document.querySelector(".hud-shade").click()');
            $closed = pageScriptsTestEval($page, $hud);
        } finally {
            $browser->close();
        }

        expect($hint)->toBe(['shown' => true, 'text' => 'Filters apply when you close this panel.', 'describes' => 'hc-filter-hint'])
            ->and($closed)->toMatchArray(['expanded' => 'false', 'submitted' => ['search=Script', 'plugin=', 'where=site', 'hideBots=1']]);
    });

    it('hides the HUD hint where the panel has an Apply button', function() use ($inbox, $document) {
        $markup = $inbox();
        $browser = pageScriptsTestBrowser();

        try {
            $page = pageScriptsTestOpen($browser, $document($markup, true, false));
            $hint = pageScriptsTestEval($page, '({ shown: document.getElementById("hc-filter-hint").offsetParent !== null,'
                . ' describes: document.getElementById("hc-filter-panel").getAttribute("aria-describedby") })');
        } finally {
            $browser->close();
        }

        expect($hint)->toBe(['shown' => false, 'describes' => null]);
    });

    it('lets arrow keys move through a select in the HUD, and applies the change when the HUD closes', function() use ($inbox, $document, $recordSubmit, $hud) {
        $markup = $inbox();
        $browser = pageScriptsTestBrowser();

        try {
            $page = pageScriptsTestOpen($browser, $document($markup));
            pageScriptsTestEval($page, $recordSubmit);
            pageScriptsTestEval($page, 'document.getElementById("hc-filters-button").focus() || document.getElementById("hc-filters-button").click()');
            $opened = pageScriptsTestEval($page, $hud);
            pageScriptsTestEval($page, 'document.getElementById("hc-where").focus()');
            pageScriptsTestPress($page, 'ArrowUp', 38);
            // Windows fires change at each arrow step on a closed select; the script must not reload on it.
            pageScriptsTestEval($page, 'document.getElementById("hc-where").dispatchEvent(new Event("change", { bubbles: true }))');
            $browsing = pageScriptsTestEval($page, '({ where: document.getElementById("hc-where").value, submitted: window.submitted || null })');
            pageScriptsTestPress($page, 'Escape', 27);
            $closed = pageScriptsTestEval($page, $hud);
        } finally {
            $browser->close();
        }

        expect($opened)->toMatchArray(['expanded' => 'true', 'focus' => 'hc-plugin', 'inHud' => true, 'errors' => []])
            ->and($browsing)->toBe(['where' => 'site', 'submitted' => null])
            ->and($closed)->toMatchArray(['expanded' => 'false', 'focus' => 'hc-filters-button', 'submitted' => ['search=Script', 'plugin=', 'where=site', 'hideBots=1']]);
    });

    it('closes the HUD without reloading when nothing changed', function() use ($inbox, $document, $recordSubmit, $hud) {
        $markup = $inbox();
        $browser = pageScriptsTestBrowser();

        try {
            $page = pageScriptsTestOpen($browser, $document($markup));
            pageScriptsTestEval($page, $recordSubmit);
            pageScriptsTestEval($page, 'document.getElementById("hc-filters-button").focus() || document.getElementById("hc-filters-button").click()');
            pageScriptsTestEval($page, '(function() { var where = document.getElementById("hc-where"); where.value = "site"; where.value = "cp"; where.dispatchEvent(new Event("change", { bubbles: true })); })()');
            pageScriptsTestPress($page, 'Escape', 27);
            $closed = pageScriptsTestEval($page, $hud);
        } finally {
            $browser->close();
        }

        expect($closed)->toMatchArray(['expanded' => 'false', 'focus' => 'hc-filters-button', 'submitted' => null]);
    });

    it('opens the Sort menu under Garnish with the current order marked', function() use ($inbox, $document) {
        $markup = $inbox('?search=Script&sort=count');
        $browser = pageScriptsTestBrowser();

        try {
            $page = pageScriptsTestOpen($browser, $document($markup));
            // Craft's control panel sets up every disclosure trigger this way on load.
            pageScriptsTestEval($page, 'new Garnish.DisclosureMenu(jQuery("#hc-sort-button")) && document.getElementById("hc-sort-button").click()');
            $menu = pageScriptsTestEval($page, '(function() { var menu = document.getElementById("hc-sort-menu");'
                . ' return { expanded: document.getElementById("hc-sort-button").getAttribute("aria-expanded"), shown: menu.offsetParent !== null,'
                . ' items: Array.prototype.map.call(menu.querySelectorAll(".menu-item-label"), function(item) { return item.textContent.trim(); }),'
                . ' selected: Array.prototype.map.call(menu.querySelectorAll("a.sel .menu-item-label"), function(item) { return item.textContent.trim(); }),'
                . ' errors: window.pageErrors || [] }; })()');
        } finally {
            $browser->close();
        }

        expect($menu)->toBe([
            'expanded' => 'true',
            'shown' => true,
            'items' => ['Last seen', 'First seen', 'Occurrences', 'Signed-in users'],
            'selected' => ['Occurrences'],
            'errors' => [],
        ]);
    });

    it('swaps the quick filters for the bulk bar while rows are ticked, counts the selection, and Clear selection swaps back', function() use ($inbox, $document, $state) {
        $markup = $inbox();
        $browser = pageScriptsTestBrowser();

        try {
            $page = pageScriptsTestOpen($browser, $document($markup));
            $loaded = pageScriptsTestEval($page, $state);
            pageScriptsTestEval($page, 'document.querySelectorAll(".hc-select")[0].click()');
            $one = pageScriptsTestEval($page, $state);
            pageScriptsTestEval($page, 'document.querySelectorAll(".hc-select")[1].click()');
            $two = pageScriptsTestEval($page, $state);
            pageScriptsTestEval($page, 'document.getElementById("hc-bulk-clear").focus() || document.getElementById("hc-bulk-clear").click()');
            $cleared = pageScriptsTestEval($page, $state);
            $boxes = pageScriptsTestEval($page, 'Array.prototype.map.call(document.querySelectorAll(".hc-select"), function(box) { return box.checked; })');
        } finally {
            $browser->close();
        }

        expect($loaded)->toMatchArray(['quick' => true, 'bar' => false, 'resolve' => false, 'clear' => false, 'count' => '', 'status' => ''])
            ->and($one)->toMatchArray(['quick' => false, 'bar' => true, 'resolve' => true, 'count' => '1 selected', 'status' => '1 selected', 'clear' => true])
            ->and($one)->toMatchArray(['tableTop' => $loaded['tableTop'], 'bandHeight' => $loaded['bandHeight']])
            ->and($two)->toMatchArray(['bar' => true, 'count' => '2 selected', 'status' => '2 selected'])
            ->and($cleared)->toMatchArray(['quick' => true, 'bar' => false, 'count' => '', 'status' => 'Selection cleared.', 'focus' => 'hc-select-page'])
            ->and($cleared)->toMatchArray(['tableTop' => $loaded['tableTop'], 'bandHeight' => $loaded['bandHeight']])
            ->and($boxes)->toBe([false, false]);
    });

    it('keeps the band one height from first paint, and the table in place at 1424, 720 and 480 through a selection, the whole page and every match', function() use ($inbox, $document, $state) {
        $now = Db::prepareDateForDb(CarbonImmutable::now('UTC'));
        $rows = [];

        // More than one bulk request's worth, so Select all and the cap note both show.
        for ($i = 0; $i < 1001; $i++) {
            $rows[] = [sha1(StringHelper::randomString(20)), 'App\\BulkScriptException', 'Inbox script test', 'modules/Foo.php', 12, 'web', 'test', Status::UNRESOLVED, 1, $now, $now, '[]', 1, $now, $now, StringHelper::UUID()];
        }

        Db::batchInsert(ErrorRecord::tableName(), ['fingerprint', 'class', 'message', 'file', 'line', 'source', 'environment', 'status', 'count', 'firstSeen', 'lastSeen', 'lastFrames', 'cpCount', 'dateCreated', 'dateUpdated', 'uid'], $rows);
        $markup = $inbox('?search=Script');
        $browser = pageScriptsTestBrowser();
        $measure = '(function() { var shown = function(el) { return !!el && el.offsetParent !== null && getComputedStyle(el).visibility !== "hidden"; };'
            . ' return { matching: shown(document.getElementById("hc-select-matching")),'
            . ' cap: shown(document.getElementById("hc-cap-note")), width: document.documentElement.clientWidth }; })()';
        $confirm = 'window.confirm = function() { return true; }';

        $results = [];

        try {
            foreach ([1424, 720, 480] as $width) {
                // Each message carries its own id, so every page gets a new one.
                $metrics = fn() => new Message('Emulation.setDeviceMetricsOverride', ['width' => $width, 'height' => 900, 'deviceScaleFactor' => 1, 'mobile' => false]);
                // The markup as the browser first lays it out, before inbox.js has run.
                $painted = pageScriptsTestOpen($browser, $document($markup, false));
                $painted->getSession()->sendMessageSync($metrics(), 5000);
                $first = pageScriptsTestEval($painted, $state) + pageScriptsTestEval($painted, $measure);
                $page = pageScriptsTestOpen($browser, $document($markup));
                $page->getSession()->sendMessageSync($metrics(), 5000);
                pageScriptsTestEval($page, $confirm);
                $loaded = pageScriptsTestEval($page, $state) + pageScriptsTestEval($page, $measure);
                pageScriptsTestEval($page, 'document.querySelectorAll(".hc-select")[0].click()');
                $one = pageScriptsTestEval($page, $state) + pageScriptsTestEval($page, $measure);
                pageScriptsTestEval($page, 'document.getElementById("hc-select-page").click()');
                $page1 = pageScriptsTestEval($page, $state) + pageScriptsTestEval($page, $measure);
                pageScriptsTestEval($page, 'document.getElementById("hc-select-matching").click()');
                $all = pageScriptsTestEval($page, $state) + pageScriptsTestEval($page, $measure);
                $results[$width] = [$first, $loaded, $one, $page1, $all];
            }
        } finally {
            $browser->close();
        }

        foreach ($results as $width => [$first, $loaded, $one, $page1, $all]) {
            $still = ['tableTop' => $loaded['tableTop'], 'bandHeight' => $loaded['bandHeight']];

            // The script shows the Sort button, which can wrap the toolbar above the band, so first paint pins the band's own height.
            expect($loaded['width'])->toBe($width)
                ->and($first)->toMatchArray(['width' => $width, 'quick' => true, 'bar' => false, 'matching' => false, 'cap' => false, 'bandHeight' => $loaded['bandHeight']])
                ->and($loaded)->toMatchArray(['quick' => true, 'bar' => false])
                ->and($one)->toMatchArray(['count' => '1 selected', 'quick' => false, 'bar' => true, 'matching' => false] + $still)
                ->and($page1)->toMatchArray(['count' => '25 selected', 'matching' => true, 'cap' => false] + $still)
                ->and($all)->toMatchArray(['count' => 'All 1,003 that match are selected', 'matching' => true, 'cap' => true] + $still);
        }
    });

    it('asks before selecting every match, naming the count and the filters, and stays on this page when the answer is no', function() use ($inbox, $document) {
        $now = Db::prepareDateForDb(CarbonImmutable::now('UTC'));
        $rows = [];

        for ($i = 0; $i < 30; $i++) {
            $rows[] = [sha1(StringHelper::randomString(20)), 'App\\ConfirmScriptException', 'Inbox script test', 'modules/Foo.php', 12, 'web', 'test', Status::UNRESOLVED, 1, $now, $now, '[]', 1, $now, $now, StringHelper::UUID()];
        }

        Db::batchInsert(ErrorRecord::tableName(), ['fingerprint', 'class', 'message', 'file', 'line', 'source', 'environment', 'status', 'count', 'firstSeen', 'lastSeen', 'lastFrames', 'cpCount', 'dateCreated', 'dateUpdated', 'uid'], $rows);
        $markup = $inbox('?search=Script&where=cp');
        $browser = pageScriptsTestBrowser();
        $read = '({ asked: window.asked || [], pressed: document.getElementById("hc-select-matching").getAttribute("aria-pressed"),'
            . ' all: document.getElementById("hc-bulk-all").disabled ? null : document.getElementById("hc-bulk-all").value, count: document.getElementById("hc-bulk-count").textContent })';

        try {
            $page = pageScriptsTestOpen($browser, $document($markup));
            pageScriptsTestEval($page, '(function() { window.answer = false; window.confirm = function(message) { (window.asked = window.asked || []).push(message); return window.answer; }; })()');
            pageScriptsTestEval($page, 'document.getElementById("hc-select-page").click()');
            pageScriptsTestEval($page, 'document.getElementById("hc-select-matching").click()');
            $declined = pageScriptsTestEval($page, $read);
            pageScriptsTestEval($page, '(function() { window.answer = true; document.getElementById("hc-select-matching").click(); })()');
            $accepted = pageScriptsTestEval($page, $read);
            // Turning it off again doesn't ask.
            pageScriptsTestEval($page, 'document.getElementById("hc-select-matching").click()');
            $off = pageScriptsTestEval($page, $read);
        } finally {
            $browser->close();
        }

        $message = 'Select all 32 errors that match All, Where: Control panel, Search: “Script”? Bulk actions then change every one of them, not only this page.';

        expect($declined)->toBe(['asked' => [$message], 'pressed' => 'false', 'all' => null, 'count' => '25 selected'])
            ->and($accepted)->toBe(['asked' => [$message, $message], 'pressed' => 'true', 'all' => '1', 'count' => 'All 32 that match are selected'])
            ->and($off)->toMatchArray(['asked' => [$message, $message], 'pressed' => 'false', 'all' => null]);
    });

    it('shows the quick filters, not the bulk bar, at first paint before the script runs', function() use ($inbox, $document, $state) {
        $markup = $inbox();
        $browser = pageScriptsTestBrowser();

        try {
            $page = pageScriptsTestOpen($browser, $document($markup, false));
            $result = pageScriptsTestEval($page, $state);
        } finally {
            $browser->close();
        }

        expect($result)->toMatchArray(['quick' => true, 'bar' => false, 'resolve' => false, 'clear' => false, 'filters' => false]);
    });

    it('shows the quick filters and the bulk bar one under the other, without the script-only controls, when scripting is off', function() use ($inbox) {
        $markup = $inbox();
        $browser = pageScriptsTestBrowser();

        try {
            $page = $browser->createPage();
            $page->getSession()->sendMessageSync(new Message('Emulation.setScriptExecutionDisabled', ['value' => true]), 5000);
            $page->navigate('data:text/html;base64,' . base64_encode(pageScriptsTestDocument($markup, [])))->waitForNavigation(Page::LOAD, 15000);
            $result = $page->evaluate('(function() { var shown = function(el) { return el.offsetParent !== null && getComputedStyle(el).visibility !== "hidden"; };'
                . ' var quick = document.querySelector(".hc-quick").getBoundingClientRect(); var bar = document.getElementById("hc-bulk-bar").getBoundingClientRect();'
                . ' return { scripting: matchMedia("(scripting: none)").matches, clear: getComputedStyle(document.getElementById("hc-bulk-clear")).display,'
                . ' count: getComputedStyle(document.getElementById("hc-bulk-count")).display, quick: shown(document.querySelector(".hc-quick-chip")),'
                . ' resolve: shown(document.querySelector("#hc-bulk-bar button[value=resolve]")), stacked: bar.top >= quick.bottom }; })()')->getReturnValue(5000);
        } finally {
            $browser->close();
        }

        expect($result)->toBe(['scripting' => true, 'clear' => 'none', 'count' => 'none', 'quick' => true, 'resolve' => true, 'stacked' => true]);
    });

    // Where focus is, which row it is in, the rows' tab stops, the ticked boxes and the last form submitted.
    $keys = '(function() { var active = document.activeElement; var row = active ? active.closest("tr[data-hc-row]") : null;'
        . ' return { focus: active ? (active.hasAttribute("data-hc-row-link") ? "row link" : (active.id || active.tagName.toLowerCase())) : null,'
        . ' row: row ? Array.prototype.indexOf.call(row.parentNode.children, row) : null,'
        . ' stops: Array.prototype.map.call(document.querySelectorAll("[data-hc-row-link]"), function(link) { return link.getAttribute("tabindex"); }),'
        . ' ticked: Array.prototype.map.call(document.querySelectorAll(".hc-select"), function(box) { return box.checked; }),'
        . ' submitted: window.submitted || null }; })()';
    $rowIds = 'Array.prototype.map.call(document.querySelectorAll("tr[data-hc-row]"), function(row) { return row.getAttribute("data-hc-row"); })';
    $csrf = '(function() { window.Craft.csrfTokenName = "CRAFT_CSRF_TOKEN"; window.Craft.csrfTokenValue = "token-value"; })()';

    it('moves through the rows with j and k, ticks with x, resolves with e and snoozes with s', function() use ($inbox, $document, $recordSubmit, $keys, $rowIds, $csrf, $state) {
        $markup = $inbox();
        $browser = pageScriptsTestBrowser();

        try {
            $page = pageScriptsTestOpen($browser, $document($markup));
            pageScriptsTestEval($page, $recordSubmit);
            pageScriptsTestEval($page, $csrf);
            $ids = pageScriptsTestEval($page, $rowIds);
            $redirect = pageScriptsTestEval($page, 'document.querySelector("#hc-bulk-form input[name=redirect]").value');
            $loaded = pageScriptsTestEval($page, $keys);
            pageScriptsTestPress($page, 'j', 74);
            $first = pageScriptsTestEval($page, $keys);
            pageScriptsTestPress($page, 'j', 74);
            $second = pageScriptsTestEval($page, $keys);
            pageScriptsTestPress($page, 'j', 74);
            $end = pageScriptsTestEval($page, $keys);
            pageScriptsTestPress($page, 'k', 75);
            $back = pageScriptsTestEval($page, $keys);
            pageScriptsTestPress($page, 'x', 88);
            $ticked = pageScriptsTestEval($page, $keys) + pageScriptsTestEval($page, $state);
            pageScriptsTestPress($page, 'x', 88);
            $unticked = pageScriptsTestEval($page, $keys) + pageScriptsTestEval($page, $state);
            pageScriptsTestPress($page, 'e', 69);
            $resolved = pageScriptsTestEval($page, $keys);
            pageScriptsTestEval($page, 'window.submitted = null');
            pageScriptsTestPress($page, 'j', 74);
            pageScriptsTestPress($page, 's', 83);
            $menu = pageScriptsTestEval($page, '(function() { var menu = document.getElementById("hc-row-snooze-menu"); var button = document.getElementById("hc-row-snooze-button");'
                . ' return { shown: menu.offsetParent !== null, expanded: button.getAttribute("aria-expanded"), inRow: button.closest("tr[data-hc-row]").getAttribute("data-hc-row"),'
                . ' focusInMenu: menu.contains(document.activeElement), errors: window.pageErrors || [] }; })()');
            pageScriptsTestPress($page, 'Escape', 27);
            $closed = pageScriptsTestEval($page, $keys);
            pageScriptsTestPress($page, 's', 83);
            pageScriptsTestEval($page, 'document.querySelector("#hc-row-snooze-menu [data-hc-row-snooze-hours=\"168\"]").click()');
            $snoozed = pageScriptsTestEval($page, $keys);
        } finally {
            $browser->close();
        }

        expect($loaded)->toMatchArray(['stops' => ['0', '-1'], 'row' => null])
            ->and($first)->toMatchArray(['focus' => 'row link', 'row' => 0, 'stops' => ['0', '-1']])
            ->and($second)->toMatchArray(['focus' => 'row link', 'row' => 1, 'stops' => ['-1', '0']])
            ->and($end)->toMatchArray(['row' => 1])
            ->and($back)->toMatchArray(['focus' => 'row link', 'row' => 0, 'stops' => ['0', '-1']])
            ->and($ticked)->toMatchArray(['ticked' => [true, false], 'focus' => 'row link', 'bar' => true, 'count' => '1 selected'])
            ->and($unticked)->toMatchArray(['ticked' => [false, false], 'bar' => false])
            ->and($resolved['submitted'])->toBe(['action=hiccup/errors/resolve', 'redirect=' . $redirect, 'CRAFT_CSRF_TOKEN=token-value', 'id=' . $ids[0]])
            ->and($menu)->toBe(['shown' => true, 'expanded' => 'true', 'inRow' => $ids[1], 'focusInMenu' => true, 'errors' => []])
            ->and($closed)->toMatchArray(['focus' => 'row link', 'row' => 1, 'submitted' => null])
            ->and($snoozed['submitted'])->toBe(['action=hiccup/errors/snooze', 'redirect=' . $redirect, 'CRAFT_CSRF_TOKEN=token-value', 'id=' . $ids[1], 'hours=168']);
    });

    it('focuses the search with / and lists the inbox keys with ?, then returns focus to the content when nothing had it', function() use ($inbox, $document, $keys) {
        // Craft's content container, the skip link's target, which the dialog falls back to.
        $markup = $inbox() . '<div id="content-container" tabindex="-1"></div>';
        $browser = pageScriptsTestBrowser();

        try {
            $page = pageScriptsTestOpen($browser, $document($markup));
            // The keys are only listened for once inbox.js has set up, which a loaded machine can leave until after the page opens.
            // Each later step waits for what it needs too, with room for a slow machine, rather than reading straight after a key.
            $ready = pageScriptsTestWaitFor($page, 'window.Hiccup && window.Hiccup.inboxReady === true', 10000);
            // Craft's lightswitch field, which the dialog builds its setting with.
            pageScriptsTestEval($page, 'window.Craft.ui = { createLightswitchField: function() { var field = document.createElement("div"); field.innerHTML = "<button class=\"lightswitch\" aria-checked=\"true\"></button>"; return [field]; } }');
            pageScriptsTestPress($page, '/', 191);
            pageScriptsTestWaitFor($page, 'document.activeElement && document.activeElement.id === "hc-search"', 10000);
            $search = pageScriptsTestEval($page, $keys);
            pageScriptsTestEval($page, 'document.activeElement.blur()');
            pageScriptsTestWaitFor($page, 'document.activeElement === document.body', 10000);
            pageScriptsTestPress($page, '?', 191, 8);
            // Garnish fades the modal in, so the reading waits until it is drawn.
            $modal = 'document.querySelector(".hc-shortcuts-modal")';
            $shown = pageScriptsTestWaitFor($page, '!!' . $modal . ' && getComputedStyle(' . $modal . ').display !== "none" && ' . $modal . '.getClientRects().length > 0', 10000);
            $dialog = pageScriptsTestEval($page, '(function() { var modal = ' . $modal . ';'
                . ' return { shown: ' . json_encode($shown) . ', keys: modal ? Array.prototype.map.call(modal.querySelectorAll("dt"), function(term) { return term.textContent; }) : [],'
                . ' errors: window.pageErrors || [] }; })()');
            // Garnish's modal is the top layer now, so j does nothing until it closes.
            pageScriptsTestPress($page, 'j', 74);
            $underModal = pageScriptsTestEval($page, $keys);
            pageScriptsTestPress($page, 'Escape', 27);
            $returned = pageScriptsTestWaitFor($page, 'document.activeElement && document.activeElement.id === "content-container"', 10000);
        } finally {
            $browser->close();
        }

        expect($ready)->toBeTrue()
            ->and($search)->toMatchArray(['focus' => 'hc-search'])
            ->and($dialog)->toBe(['shown' => true, 'keys' => ['j', 'k', 'x', 'Enter', 'e', 's', '/', '?'], 'errors' => []])
            ->and($underModal['row'])->toBeNull()
            ->and($returned)->toBeTrue();
    });

    it('never acts on a key while typing in a field, or while the filters HUD or a menu is open', function() use ($inbox, $document, $keys) {
        $markup = $inbox() . '<textarea id="hc-test-area"></textarea><div id="hc-test-editable" contenteditable="true">Notes</div>';
        $browser = pageScriptsTestBrowser();

        try {
            $page = pageScriptsTestOpen($browser, $document($markup));
            $typing = [];

            foreach (['hc-search', 'hc-test-area', 'hc-test-editable'] as $field) {
                pageScriptsTestEval($page, 'document.getElementById(' . json_encode($field) . ').focus()');

                foreach ([['j', 74], ['x', 88], ['e', 69], ['s', 83], ['/', 191]] as [$key, $code]) {
                    pageScriptsTestPress($page, $key, $code, text: $key);
                }

                $typing[$field] = pageScriptsTestEval($page, $keys);
            }

            pageScriptsTestEval($page, 'document.activeElement.blur()');
            pageScriptsTestEval($page, 'document.getElementById("hc-filters-button").click()');
            pageScriptsTestEval($page, 'document.activeElement.blur()');
            pageScriptsTestPress($page, 'j', 74);
            $hud = pageScriptsTestEval($page, $keys);
            pageScriptsTestPress($page, 'Escape', 27);
            pageScriptsTestEval($page, 'new Garnish.DisclosureMenu(jQuery("#hc-sort-button")) && document.getElementById("hc-sort-button").click()');
            pageScriptsTestEval($page, 'document.activeElement.blur()');
            pageScriptsTestPress($page, 'j', 74);
            $menu = pageScriptsTestEval($page, $keys);
            pageScriptsTestPress($page, 'Escape', 27);
            pageScriptsTestEval($page, 'document.activeElement.blur()');
            pageScriptsTestPress($page, 'j', 74);
            $after = pageScriptsTestEval($page, $keys);
        } finally {
            $browser->close();
        }

        expect($typing['hc-search'])->toMatchArray(['focus' => 'hc-search', 'ticked' => [false, false], 'submitted' => null])
            ->and($typing['hc-test-area'])->toMatchArray(['focus' => 'hc-test-area', 'ticked' => [false, false], 'submitted' => null])
            ->and($typing['hc-test-editable'])->toMatchArray(['focus' => 'hc-test-editable', 'ticked' => [false, false], 'submitted' => null])
            ->and($hud['row'])->toBeNull()
            ->and($menu['row'])->toBeNull()
            ->and($after)->toMatchArray(['focus' => 'row link', 'row' => 0]);
    });

    it('returns from an error to the inbox page it was opened from, with its filters, scroll and focus, and to the plain inbox without session storage', function() use ($inbox, $document) {
        $now = CarbonImmutable::now('UTC');
        $rows = [];

        for ($i = 0; $i < 30; $i++) {
            $seen = Db::prepareDateForDb($now->subMinutes($i));
            $rows[] = [sha1(StringHelper::randomString(20)), 'App\\ReturnScriptException', 'Inbox return test', 'modules/Foo.php', 12, 'web', 'test', Status::RESOLVED, 1, 1, $seen, $seen, '[]', $seen, $seen, StringHelper::UUID()];
        }

        Db::batchInsert(ErrorRecord::tableName(), ['fingerprint', 'class', 'message', 'file', 'line', 'source', 'environment', 'status', 'count', 'userCount', 'firstSeen', 'lastSeen', 'lastFrames', 'dateCreated', 'dateUpdated', 'uid'], $rows);
        $markup = $inbox('?users=1&page=2', 'resolved');
        preg_match_all('/data-hc-row="(\d+)"/', $markup, $found);
        $id = (int)end($found[1]);
        $errorPage = test()->get('admin/hiccup/errors/' . $id)->assertOk()->content;
        $links = pageScriptsTestCut($errorPage, ['//a[@id="hc-crumb-inbox"]', '//a[@id="hc-crumb-status"]', '//a[@data-hc-inbox-link]']);
        preg_match_all('/href="([^"]+)"/', $links, $original);
        $inboxPath = '/admin/hiccup/resolved?users=1&page=2';
        $at = fn(string $path, string $body): string => '<script>history.replaceState(null, "", ' . json_encode($path) . ');</script>' . $body;
        $inboxDocument = $document($at($inboxPath, $markup . '<div style="height: 3000px"></div>'), true, false);
        $errorDocument = $document($at('/admin/hiccup/errors/' . $id, $links), true, false);
        $write = fn(Page $page, string $html) => $page->evaluate('document.open(); document.write(' . json_encode($html) . '); document.close(); true')->getReturnValue(15000);
        $hrefs = 'Array.prototype.map.call(document.querySelectorAll("#hc-crumb-inbox, #hc-crumb-status, [data-hc-inbox-link]"), function(link) { return link.getAttribute("href"); })';
        // Links are followed by writing the next page, so the clicks themselves go nowhere.
        $stay = 'document.addEventListener("click", function(event) { event.preventDefault(); })';
        $browser = pageScriptsTestBrowser();

        try {
            $page = pageScriptsTestOpen($browser, $inboxDocument);
            pageScriptsTestEval($page, $stay);
            pageScriptsTestEval($page, 'window.scrollTo(0, 400)');
            pageScriptsTestEval($page, 'document.querySelector("tr[data-hc-row=\"' . $id . '\"] [data-hc-row-link]").click()');
            $saved = pageScriptsTestEval($page, 'JSON.parse(sessionStorage.getItem("hiccup.return"))');

            $write($page, $errorDocument);
            pageScriptsTestEval($page, $stay);
            $rewritten = pageScriptsTestEval($page, $hrefs);
            pageScriptsTestEval($page, 'document.getElementById("hc-crumb-inbox").click()');
            $returning = pageScriptsTestEval($page, 'sessionStorage.getItem("hiccup.returning")');

            pageScriptsTestEval($page, 'window.scrollTo(0, 0)');
            $write($page, $inboxDocument);
            $restored = pageScriptsTestEval($page, '({ url: location.pathname + location.search, scroll: Math.round(window.scrollY),'
                . ' focus: document.activeElement.closest("tr[data-hc-row]") ? document.activeElement.closest("tr[data-hc-row]").getAttribute("data-hc-row") : null,'
                . ' link: document.activeElement.hasAttribute("data-hc-row-link"), returning: sessionStorage.getItem("hiccup.returning") })');

            // A stored inbox URL the page can't read once storage is blocked.
            $blocked = pageScriptsTestOpen($browser, '<script>sessionStorage.setItem("hiccup.return", JSON.stringify({ url: "/admin/hiccup/all", id: "1", scroll: 0 }));'
                . ' Object.defineProperty(window, "sessionStorage", { get: function() { throw new Error("blocked"); } });</script>' . $errorDocument);
            $plain = pageScriptsTestEval($blocked, $hrefs);
        } finally {
            $browser->close();
        }

        expect($saved)->toMatchArray(['url' => $inboxPath, 'id' => (string)$id, 'scroll' => 400])
            ->and($original[1])->toHaveCount(3)
            ->and($rewritten)->toBe([$inboxPath, $inboxPath, $inboxPath])
            ->and($returning)->toBe('back')
            ->and($restored)->toBe(['url' => $inboxPath, 'scroll' => 400, 'focus' => (string)$id, 'link' => true, 'returning' => null])
            ->and($plain)->toBe(array_map('html_entity_decode', $original[1]));
    });

    it('leaves the status breadcrumb alone when the inbox was left on another tab', function() use ($inbox, $document) {
        $markup = $inbox('?where=cp', 'all');
        preg_match('/data-hc-row="(\d+)"/', $markup, $found);
        Db::update(ErrorRecord::tableName(), ['status' => Status::RESOLVED], ['id' => (int)$found[1]]);
        $errorPage = test()->get('admin/hiccup/errors/' . $found[1])->assertOk()->content;
        $links = pageScriptsTestCut($errorPage, ['//a[@id="hc-crumb-inbox"]', '//a[@id="hc-crumb-status"]', '//a[@data-hc-inbox-link]']);
        $status = pageScriptsTestCut($errorPage, ['//a[@id="hc-crumb-status"]']);
        preg_match('/href="([^"]+)"/', $status, $statusHref);
        $browser = pageScriptsTestBrowser();

        try {
            $page = pageScriptsTestOpen($browser, $document('<script>history.replaceState(null, "", "/admin/hiccup/errors/' . $found[1] . '");'
                . ' sessionStorage.setItem("hiccup.return", JSON.stringify({ url: "/admin/hiccup/all?where=cp", id: "' . $found[1] . '", scroll: 0 }));</script>' . $links, true, false));
            $hrefs = pageScriptsTestEval($page, 'Array.prototype.map.call(document.querySelectorAll("#hc-crumb-inbox, #hc-crumb-status, [data-hc-inbox-link]"), function(link) { return link.getAttribute("href"); })');
        } finally {
            $browser->close();
        }

        expect($hrefs)->toBe(['/admin/hiccup/all?where=cp', html_entity_decode($statusHref[1]), '/admin/hiccup/all?where=cp']);
    });

    it('keeps the plain links when the stored URL leaves the inbox, or was saved from another error', function() use ($inbox, $document) {
        $markup = $inbox('?where=cp', 'all');
        preg_match('/data-hc-row="(\d+)"/', $markup, $found);
        $errorPage = test()->get('admin/hiccup/errors/' . $found[1])->assertOk()->content;
        $links = pageScriptsTestCut($errorPage, ['//a[@id="hc-crumb-inbox"]', '//a[@id="hc-crumb-status"]', '//a[@data-hc-inbox-link]']);
        preg_match_all('/href="([^"]+)"/', $links, $original);
        $stored = [
            'backslash host' => ['/\\evil.test/admin/hiccup', $found[1]],
            'encoded backslash host' => ['/%5Cevil.test/admin/hiccup', $found[1]],
            'protocol-relative' => ['//evil.test/admin/hiccup', $found[1]],
            // The URL parser drops tabs, so this reads as //evil.test.
            'protocol-relative split by a tab' => ["/\t/evil.test/admin/hiccup", $found[1]],
            'script' => ['javascript:alert(1)//admin/hiccup', $found[1]],
            'other origin' => ['http://evil.test/admin/hiccup', $found[1]],
            'other CP page' => ['/admin/entries', $found[1]],
            'lookalike path' => ['/admin/hiccup-copy', $found[1]],
            'an error page' => ['/admin/hiccup/errors/' . $found[1], $found[1]],
            'another error' => ['/admin/hiccup/all?where=cp', (string)((int)$found[1] + 1000)],
        ];
        $browser = pageScriptsTestBrowser();
        $hrefs = [];

        try {
            foreach ($stored as $name => [$url, $id]) {
                $page = pageScriptsTestOpen($browser, $document('<script>history.replaceState(null, "", "/admin/hiccup/errors/' . $found[1] . '");'
                    . ' sessionStorage.setItem("hiccup.return", ' . json_encode(json_encode(['url' => $url, 'id' => $id, 'scroll' => 0])) . ');</script>' . $links, true, false));
                $hrefs[$name] = pageScriptsTestEval($page, 'Array.prototype.map.call(document.querySelectorAll("#hc-crumb-inbox, #hc-crumb-status, [data-hc-inbox-link]"), function(link) { return link.getAttribute("href"); })');
            }
        } finally {
            $browser->close();
        }

        foreach ($hrefs as $name => $got) {
            expect($got)->toBe(array_map('html_entity_decode', $original[1]), $name);
        }
    });

    it('marks the return on a plain click only, and clears it on a modified or middle click', function() use ($inbox, $document) {
        $markup = $inbox('?where=cp', 'all');
        preg_match('/data-hc-row="(\d+)"/', $markup, $found);
        $errorPage = test()->get('admin/hiccup/errors/' . $found[1])->assertOk()->content;
        $links = pageScriptsTestCut($errorPage, ['//a[@id="hc-crumb-inbox"]', '//a[@id="hc-crumb-status"]', '//a[@data-hc-inbox-link]']);
        $click = fn(string $type, array $init): string => '(function() { sessionStorage.setItem("hiccup.returning", "stale");'
            . ' document.getElementById("hc-crumb-inbox").dispatchEvent(new MouseEvent(' . json_encode($type) . ', ' . json_encode($init + ['bubbles' => true, 'cancelable' => true]) . '));'
            . ' return sessionStorage.getItem("hiccup.returning"); })()';
        $browser = pageScriptsTestBrowser();

        try {
            $page = pageScriptsTestOpen($browser, $document('<script>history.replaceState(null, "", "/admin/hiccup/errors/' . $found[1] . '");'
                . ' sessionStorage.setItem("hiccup.return", JSON.stringify({ url: "/admin/hiccup/all?where=cp", id: "' . $found[1] . '", scroll: 0 }));'
                . ' document.addEventListener("click", function(event) { event.preventDefault(); });</script>' . $links, true, false));
            $marks = [
                'plain' => pageScriptsTestEval($page, $click('click', ['button' => 0])),
                'ctrl' => pageScriptsTestEval($page, $click('click', ['button' => 0, 'ctrlKey' => true])),
                'meta' => pageScriptsTestEval($page, $click('click', ['button' => 0, 'metaKey' => true])),
                'shift' => pageScriptsTestEval($page, $click('click', ['button' => 0, 'shiftKey' => true])),
                'middle' => pageScriptsTestEval($page, $click('auxclick', ['button' => 1])),
            ];
        } finally {
            $browser->close();
        }

        expect($marks)->toBe(['plain' => 'back', 'ctrl' => null, 'meta' => null, 'shift' => null, 'middle' => null]);
    });

    it('follows a breadcrumb without a script error when session storage is full', function() use ($inbox, $document) {
        $markup = $inbox('?where=cp', 'all');
        preg_match('/data-hc-row="(\d+)"/', $markup, $found);
        $errorPage = test()->get('admin/hiccup/errors/' . $found[1])->assertOk()->content;
        $links = pageScriptsTestCut($errorPage, ['//a[@id="hc-crumb-inbox"]', '//a[@id="hc-crumb-status"]', '//a[@data-hc-inbox-link]']);
        $browser = pageScriptsTestBrowser();

        try {
            $page = pageScriptsTestOpen($browser, $document('<script>history.replaceState(null, "", "/admin/hiccup/errors/' . $found[1] . '");'
                . ' sessionStorage.setItem("hiccup.return", JSON.stringify({ url: "/admin/hiccup/all?where=cp", id: "' . $found[1] . '", scroll: 0 }));'
                . ' window.hcErrors = []; window.addEventListener("error", function(event) { window.hcErrors.push(String(event.message)); });'
                . ' document.addEventListener("click", function(event) { event.preventDefault(); });</script>' . $links, true, false));
            $errors = pageScriptsTestEval($page, '(function() { Storage.prototype.setItem = function() { throw new DOMException("full", "QuotaExceededError"); };'
                . ' Storage.prototype.removeItem = function() { throw new DOMException("blocked", "SecurityError"); };'
                . ' document.getElementById("hc-crumb-inbox").dispatchEvent(new MouseEvent("click", { button: 0, bubbles: true, cancelable: true }));'
                . ' document.getElementById("hc-crumb-inbox").dispatchEvent(new MouseEvent("auxclick", { button: 1, bubbles: true, cancelable: true }));'
                . ' return window.hcErrors; })()');
        } finally {
            $browser->close();
        }

        expect($errors)->toBe([]);
    });

    it('puts focus back on the row in the acted-on place after e or s reloads the inbox, or the last row when the page got shorter', function() use ($inbox, $document, $recordSubmit, $csrf) {
        $markup = $inbox();
        $path = '/admin/hiccup/all?search=Script&where=cp&hideBots=1';
        $at = fn(string $body): string => '<script>history.replaceState(null, "", ' . json_encode($path) . ');</script>' . $body;
        // The reloaded inbox, without the row that left the tab, which is removed before inbox.js runs.
        $without = fn(int $index): string => $document($at($markup . '<script>document.querySelectorAll("tr[data-hc-row]")[' . $index . '].remove();</script>'));
        $write = fn(Page $page, string $html) => $page->evaluate('document.open(); document.write(' . json_encode($html) . '); document.close(); true')->getReturnValue(15000);
        $focused = '({ row: document.activeElement.closest("tr[data-hc-row]") ? document.activeElement.closest("tr[data-hc-row]").getAttribute("data-hc-row") : null,'
            . ' link: document.activeElement.hasAttribute("data-hc-row-link"), returning: sessionStorage.getItem("hiccup.returning") })';
        $rowIds = 'Array.prototype.map.call(document.querySelectorAll("tr[data-hc-row]"), function(row) { return row.getAttribute("data-hc-row"); })';
        $browser = pageScriptsTestBrowser();

        try {
            $page = pageScriptsTestOpen($browser, $document($at($markup)));
            $ids = pageScriptsTestEval($page, $rowIds);
            pageScriptsTestEval($page, $recordSubmit);
            pageScriptsTestEval($page, $csrf);
            pageScriptsTestPress($page, 'j', 74);
            pageScriptsTestPress($page, 'e', 69);
            $stored = pageScriptsTestEval($page, '({ saved: JSON.parse(sessionStorage.getItem("hiccup.return")), returning: sessionStorage.getItem("hiccup.returning") })');
            $write($page, $without(0));
            $afterFirst = pageScriptsTestEval($page, $focused);

            // Keys reach a page written only once, so the second case starts on a new page.
            $page = pageScriptsTestOpen($browser, $document($at($markup)));
            pageScriptsTestEval($page, $recordSubmit);
            pageScriptsTestEval($page, $csrf);
            pageScriptsTestPress($page, 'j', 74);
            pageScriptsTestPress($page, 'j', 74);
            pageScriptsTestPress($page, 'e', 69);
            $storedLast = pageScriptsTestEval($page, '({ saved: JSON.parse(sessionStorage.getItem("hiccup.return")), returning: sessionStorage.getItem("hiccup.returning") })');
            $write($page, $without(1));
            $afterLast = pageScriptsTestEval($page, $focused);
        } finally {
            $browser->close();
        }

        expect($stored)->toMatchArray(['returning' => 'action'])
            ->and($stored['saved'])->toMatchArray(['url' => $path, 'id' => $ids[0], 'index' => 0])
            ->and($afterFirst)->toBe(['row' => $ids[1], 'link' => true, 'returning' => null])
            ->and($storedLast)->toMatchArray(['returning' => 'action'])
            ->and($storedLast['saved'])->toMatchArray(['id' => $ids[1], 'index' => 1])
            ->and($afterLast)->toBe(['row' => $ids[0], 'link' => true, 'returning' => null]);
    });

    it('lists only j, k, Enter, / and ? for a user who cannot manage errors', function() use ($inbox, $document) {
        // A viewer's rows carry no select boxes, which are removed here before inbox.js runs.
        $markup = $inbox() . '<script>document.querySelectorAll(".hc-select").forEach(function(box) { box.remove(); });</script>';
        $browser = pageScriptsTestBrowser();

        try {
            $page = pageScriptsTestOpen($browser, $document($markup));
            // Each step waits for what it needs rather than a fixed time, since a loaded machine can be slow at any of them.
            $ready = pageScriptsTestWaitFor($page, 'window.Hiccup && window.Hiccup.inboxReady === true', 10000);
            pageScriptsTestEval($page, 'window.Craft.ui = { createLightswitchField: function() { var field = document.createElement("div"); field.innerHTML = "<button class=\"lightswitch\" aria-checked=\"true\"></button>"; return [field]; } }');
            pageScriptsTestPress($page, '?', 191, 8);
            $listed = pageScriptsTestWaitFor($page, 'document.querySelectorAll(".hc-shortcuts-modal dt").length > 0', 10000);
            $keys = pageScriptsTestEval($page, 'Array.prototype.map.call(document.querySelectorAll(".hc-shortcuts-modal dt"), function(term) { return term.textContent; })');
        } finally {
            $browser->close();
        }

        expect($ready)->toBeTrue()
            ->and($listed)->toBeTrue()
            ->and($keys)->toBe(['j', 'k', 'Enter', '/', '?']);
    });

    it('scrolls a long row inside the table, never the page, at 480 and 360 with the Error column kept wide, and keeps the header row sticky at 1424', function() use ($inbox, $document) {
        $now = Db::prepareDateForDb(CarbonImmutable::now('UTC'));
        Db::insert(ErrorRecord::tableName(), [
            'fingerprint' => sha1(StringHelper::randomString(20)),
            'class' => 'App\\' . str_repeat('LongScript', 20),
            'message' => 'Script' . str_repeat('x', 294),
            'file' => 'modules/' . str_repeat('nested/', 30) . 'Foo.php',
            'line' => 12,
            'source' => 'web',
            'environment' => 'test',
            'status' => Status::UNRESOLVED,
            'count' => 1,
            'firstSeen' => $now,
            'lastSeen' => $now,
            'lastFrames' => '[]',
            'cpCount' => 1,
            'dateCreated' => $now,
            'dateUpdated' => $now,
            'uid' => StringHelper::UUID(),
        ]);
        $markup = pageScriptsTestCpStyles() . $inbox();
        $measure = '(function() { var view = document.querySelector(".hc-tableview");'
            . ' return { page: document.documentElement.scrollWidth - document.documentElement.clientWidth, overflowX: getComputedStyle(view).overflowX,'
            . ' header: getComputedStyle(document.querySelector("#hc-inbox-table thead th")).position, rows: document.querySelectorAll("tr[data-hc-row]").length,'
            . ' errorCell: Math.round(document.querySelector("tr[data-hc-row] .hc-error-cell").getBoundingClientRect().width), scrolls: view.scrollWidth > view.clientWidth }; })()';
        $browser = pageScriptsTestBrowser();
        $results = [];

        try {
            foreach ([1424, 480, 360] as $width) {
                $page = pageScriptsTestOpen($browser, $document($markup, true, false));
                $page->getSession()->sendMessageSync(new Message('Emulation.setDeviceMetricsOverride', ['width' => $width, 'height' => 900, 'deviceScaleFactor' => 1, 'mobile' => false]), 5000);
                $results[$width] = pageScriptsTestEval($page, $measure);
            }
        } finally {
            $browser->close();
        }

        // At narrow widths the Error cell keeps its 16rem and the table scrolls in its wrapper instead.
        expect($results[1424])->toMatchArray(['page' => 0, 'header' => 'sticky', 'rows' => 3])
            ->and($results[480])->toMatchArray(['page' => 0, 'overflowX' => 'auto', 'header' => 'relative', 'rows' => 3, 'scrolls' => true])
            ->and($results[480]['errorCell'])->toBeGreaterThanOrEqual(256)
            ->and($results[360])->toMatchArray(['page' => 0, 'overflowX' => 'auto', 'header' => 'relative', 'rows' => 3, 'scrolls' => true])
            ->and($results[360]['errorCell'])->toBeGreaterThanOrEqual(256);
    });

    it('shows the row line whole or cut in the template folder, never mid-word, with a lone separator or with a sliver of folder, at 1424, 1024 and 720', function() use ($inbox, $document) {
        $now = Db::prepareDateForDb(CarbonImmutable::now('UTC'));
        $rows = [
            // A short line, a short folder, a vendor throw site, a long lead over a deep folder and a deep template.
            ['App\\ShortException', 'RowLine test', 'modules/Foo.php', 12, '[]'],
            ['App\\ShortFolderException', 'RowLine test', 'src/Boot.php', 5, '[]'],
            ['HeadlessChromium\\Exception\\OperationTimedOut', 'RowLine test', 'vendor/chrome-php/chrome/src/Exception/OperationTimedOut.php', 20, '[]'],
            ['App\\' . str_repeat('Nested', 8) . 'Exception', 'RowLine test with a message long enough to wrap the heading over more than one line of the cell at every width tested here', 'modules/' . str_repeat('deeply/', 12) . 'Handler.php', 3, '[]'],
            ['App\\TemplateException', 'RowLine test', 'templates:_components/organisms/cards/' . str_repeat('nested/', 6) . 'product-card', 8, '[]'],
        ];

        foreach ($rows as [$class, $message, $file, $line, $frames]) {
            Db::insert(ErrorRecord::tableName(), [
                'fingerprint' => sha1(StringHelper::randomString(20)),
                'class' => $class,
                'message' => $message,
                'file' => $file,
                'line' => $line,
                'source' => 'web',
                'environment' => 'test',
                'status' => Status::UNRESOLVED,
                'count' => 41,
                'userCount' => 6,
                'firstSeen' => $now,
                'lastSeen' => $now,
                'lastFrames' => $frames,
                'dateCreated' => $now,
                'dateUpdated' => $now,
                'uid' => StringHelper::UUID(),
            ]);
        }

        $markup = pageScriptsTestCpStyles() . $inbox('?search=RowLine');
        // Each part's text, whether it shows on the line's first line, whether it is cut short, and its width.
        $measure = 'Array.prototype.map.call(document.querySelectorAll("[data-hc-row-line]"), function(line) {'
            . ' var body = line.querySelector(".hc-row-line-body").getBoundingClientRect();'
            . ' var part = function(selector) { var el = line.querySelector(selector); if (!el) { return null; } var box = el.getBoundingClientRect();'
            . ' return { text: el.textContent, shown: box.width > 0 && box.top < body.bottom - 1, cut: el.scrollWidth > el.clientWidth + 0.5 || box.right > body.right + 0.5,'
            . ' wide: el.scrollWidth > body.width + 0.5, width: box.width }; };'
            . ' var lead = part(".hc-row-line-lead"), sep = part(".hc-row-line-sep"), dir = part(".hc-row-line-dir"), base = part(".hc-row-line-base");'
            . ' var text = lead.text + (lead.cut ? "…" : "");'
            . ' if (base && base.shown) { text += sep.text + (dir ? (dir.cut ? "…" : dir.text) : "") + base.text; }'
            . ' return { lead: lead, sep: sep, dir: dir, base: base, text: text, title: line.title, cell: line.closest("td").getBoundingClientRect().width,'
            . ' em: parseFloat(getComputedStyle(line).fontSize) }; })';
        $results = [];
        $browser = pageScriptsTestBrowser();

        try {
            foreach ([1424, 1024, 720] as $width) {
                $content = PAGE_SCRIPTS_TEST_TABLE_WIDTHS[$width];
                $page = pageScriptsTestOpen($browser, $document('<div style="width: ' . $content . 'px">' . $markup . '</div>', false, false));
                $page->getSession()->sendMessageSync(new Message('Emulation.setDeviceMetricsOverride', ['width' => $width, 'height' => 900, 'deviceScaleFactor' => 1, 'mobile' => false]), 5000);
                $results[$width] = pageScriptsTestEval($page, $measure);
            }
        } finally {
            $browser->close();
        }

        foreach ($results as $width => $lines) {
            expect($lines)->toHaveCount(5);

            foreach ($lines as $line) {
                [$lead, $tail] = explode(' · ', $line['title'], 2) + [1 => ''];
                $tail = explode(' · ', $tail, 2);
                $lead .= ' · ' . $tail[0];
                $base = substr($line['title'], (int)strrpos($line['title'], '/') + 1);

                // A cut directory keeps at least 3em, so it never shows a sliver of a glyph or a lone "…/" that reads as "../".
                // A folder name of four characters or fewer is never cut at all.
                if ($line['base']['shown'] && $line['dir'] !== null) {
                    expect(!$line['dir']['cut'] || $line['dir']['width'] >= 3 * $line['em'] - 0.5)->toBeTrue("$width: {$line['text']}")
                        ->and(mb_strlen($line['dir']['text']) > 4 && $line['dir']['cut'] || !$line['dir']['cut'])->toBeTrue("$width: {$line['text']}");
                }

                // The separator, the directory and the base go together; a base that shows is whole, and so is the lead beside it.
                expect($line['sep']['shown'])->toBe($line['base']['shown'], "$width: {$line['text']}")
                    ->and($line['lead']['text'])->toBe($lead)
                    ->and($line['text'])->not->toMatch('/(·|thrown|thrown at)\s*$/u');

                if ($line['base']['shown']) {
                    expect($line['base']['cut'])->toBeFalse("$width: {$line['text']}")
                        ->and($line['sep']['cut'])->toBeFalse()
                        ->and($line['lead']['cut'])->toBeFalse()
                        ->and($line['text'])->toStartWith($lead . ' · ')
                        ->and($line['text'])->toEndWith($base);
                } else {
                    // With the tail gone the lead shows alone, cut only when it alone is wider than the cell.
                    expect($line['text'])->toBe($line['lead']['cut'] ? $lead . '…' : $lead, "$width: {$line['text']}")
                        ->and(!$line['lead']['cut'] || $line['lead']['wide'])->toBeTrue();
                }
            }
        }

        // At 1424 the short lines show whole and the vendor throw site keeps its tail. At 720 the long lead
        // leaves no room for its tail, which goes whole. The Error column grows past the 33vw Craft caps data
        // table cells at, since its lines ask for more.
        $find = fn(int $width, string $class) => array_values(array_filter($results[$width], fn(array $line) => str_starts_with($line['title'], $class)))[0];
        // A PHP file shows by its name; the tooltip keeps the folder.
        $shown = fn(array $line) => preg_replace('#· [^ ]*/([^/]+)$#', '· $1', $line['title']);

        expect($find(1424, 'ShortException')['text'])->toBe($shown($find(1424, 'ShortException')))
            ->and($find(1424, 'ShortException')['title'])->toEndWith(' · modules/Foo.php:12')
            ->and($find(1424, 'ShortFolderException')['text'])->toBe($shown($find(1424, 'ShortFolderException')))
            ->and($find(1424, 'OperationTimedOut')['base']['shown'])->toBeTrue()
            ->and($find(720, str_repeat('Nested', 8))['base']['shown'])->toBeFalse()
            ->and($results[1424][0]['cell'])->toBeGreaterThan(1424 * 0.33);
    });

    it('fits the table at 720, 1366 and 1424 with a realistic Impact mix and Occurrences text, keeps each mix on one line from 64rem, and never starts a wrapped mix line with its dot', function() use ($inbox, $document) {
        $now = CarbonImmutable::now('UTC');
        // Rows as a busy site shows them: long class names, five-figure mixes of people and bots, a young error
        // whose Occurrences line gives the date it was first seen, and older ones that give a 30-day count.
        $rows = [
            ['yii\\base\\InvalidArgumentException', 'vendor/yiisoft/yii2/base/Component.php', 51242, 37, [Visitor::USER => 9480, Visitor::LIKELY_HUMAN => 3000, Visitor::BOT => 30762, Visitor::POSSIBLE_BOT => 8000], 3],
            ['craft\\errors\\SiteNotFoundException', 'modules/shop/services/Cart.php', 4120, 0, [Visitor::LIKELY_HUMAN => 1120, Visitor::BOT => 3000], 60],
            ['Twig\\Error\\RuntimeError', 'templates/_shop/cart.twig', 812, 4, [Visitor::USER => 12, Visitor::LIKELY_HUMAN => 600, Visitor::POSSIBLE_BOT => 200], 2],
            ['GuzzleHttp\\Exception\\ConnectException', 'vendor/guzzlehttp/guzzle/src/Handler/CurlFactory.php', 96, 1, [Visitor::USER => 6, Visitor::BOT => 90], 45],
        ];

        foreach ($rows as [$class, $file, $count, $users, $visitors, $daysOld]) {
            Db::insert(ErrorRecord::tableName(), [
                'fingerprint' => sha1(StringHelper::randomString(20)),
                'class' => $class,
                'message' => 'Realistic row ' . $class,
                'file' => $file,
                'line' => 214,
                'source' => 'web',
                'environment' => 'production',
                'status' => Status::UNRESOLVED,
                'count' => $count,
                'userCount' => $users,
                'firstSeen' => Db::prepareDateForDb($now->subDays($daysOld)->setTime(0, 24)),
                'lastSeen' => Db::prepareDateForDb($now->subMinutes(7)),
                'lastFrames' => '[]',
                'dateCreated' => Db::prepareDateForDb($now),
                'dateUpdated' => Db::prepareDateForDb($now),
                'uid' => StringHelper::UUID(),
            ]);
            $id = (int)Craft::$app->getDb()->getLastInsertID(ErrorRecord::tableName());

            foreach ($visitors as $verdict => $visits) {
                Db::insert(ErrorTagRecord::tableName(), ['errorId' => $id, 'tagKey' => 'visitor', 'tagValue' => $verdict, 'count' => $visits]);
            }
        }

        $markup = pageScriptsTestCpStyles() . $inbox('?search=Realistic');
        // The table's overflow in its wrapper, and for each mix its lines and, for its second part, whether that part
        // starts a line and whether its dot is drawn, and drawn in the gap before it.
        $measure = '(function() { var view = document.querySelector(".hc-tableview"); var viewBox = view.getBoundingClientRect();'
            . ' var mixes = Array.prototype.map.call(document.querySelectorAll("[data-hc-visitor-mix]"), function(mix) {'
            . ' var box = mix.getBoundingClientRect(); var parts = mix.children; var first = parts[0].getBoundingClientRect();'
            . ' var lines = Math.round(box.height / parseFloat(getComputedStyle(parts[0]).lineHeight));'
            . ' if (parts.length < 2) { return { lines: lines, parts: parts.length }; }'
            . ' var seen = Array.prototype.map.call(parts, function(part) { return Math.round(part.getBoundingClientRect().width); }).join(" + ") + " in " + Math.round(box.width);'
            . ' var second = parts[1].getBoundingClientRect(); var dot = getComputedStyle(parts[1], "::before"); var left = second.left + parseFloat(dot.left);'
            . ' var startsLine = second.top > first.top + 2;'
            . ' return { lines: lines, parts: parts.length, seen: seen, startsLine: startsLine, drawn: left >= box.left - 0.5,'
            . ' inGap: startsLine || (left >= first.right - 0.5 && left + parseFloat(dot.width) <= second.left + 0.5) }; });'
            . ' var last = document.querySelector("#hc-inbox-table thead th:last-child").getBoundingClientRect();'
            . ' return { rows: document.querySelectorAll("tr[data-hc-row]").length, overflow: view.scrollWidth - view.clientWidth,'
            . ' lastSeenInside: last.right <= viewBox.right + 0.5, mixes: mixes, tableRem: view.clientWidth / parseFloat(getComputedStyle(document.documentElement).fontSize),'
            . ' firstSeen: Array.prototype.filter.call(document.querySelectorAll("[data-hc-occurrences] .light"), function(n) { return n.textContent.indexOf("First seen") !== -1; }).length }; })()';
        $results = [];
        $browser = pageScriptsTestBrowser();

        try {
            foreach ([1424, 1366, 720] as $width) {
                $content = PAGE_SCRIPTS_TEST_TABLE_WIDTHS[$width];
                $page = pageScriptsTestOpen($browser, $document('<div style="width: ' . $content . 'px">' . $markup . '</div>', false, false));
                $page->getSession()->sendMessageSync(new Message('Emulation.setDeviceMetricsOverride', ['width' => $width, 'height' => 900, 'deviceScaleFactor' => 1, 'mobile' => false]), 5000);
                $results[$width] = pageScriptsTestEval($page, $measure);
            }
        } finally {
            $browser->close();
        }

        foreach ($results as $width => $result) {
            expect($result)->toMatchArray(['rows' => 4, 'overflow' => 0, 'lastSeenInside' => true, 'firstSeen' => 2], "at $width")
                ->and(array_column($result['mixes'], 'parts'))->toBe([2, 2, 2, 2]);

            foreach ($result['mixes'] as $mix) {
                expect($mix['drawn'])->toBe(!$mix['startsLine'], "at $width")
                    ->and($mix['inGap'])->toBeTrue("at $width");
            }
        }

        // At 1424 and 1366 every mix holds one line. 1366 gives a table just over 64rem, the width from which
        // the mix stops wrapping, so the fit above is checked at the rule's edge. At 720 at least one mix wraps,
        // so the dot rule above was put to the test.
        expect($results[1366]['tableRem'])->toBeGreaterThanOrEqual(64)
            ->and($results[1366]['tableRem'])->toBeLessThan(68)
            ->and(array_unique(array_column($results[1424]['mixes'], 'lines')))->toBe([1], implode('; ', array_column($results[1424]['mixes'], 'seen')))
            ->and(array_unique(array_column($results[1366]['mixes'], 'lines')))->toBe([1], implode('; ', array_column($results[1366]['mixes'], 'seen')))
            ->and(array_filter(array_column($results[720]['mixes'], 'startsLine')))->not->toBe([]);
    });

    it('fits the table at 768, 1024, 1280, 1440 and 1920 with long messages, classes and paths, clipping no heading or count and dropping no column but the trend below 64rem', function() use ($inbox, $document) {
        $now = CarbonImmutable::now('UTC');
        $rows = [
            ['App\\Commerce\\Gateways\\' . str_repeat('Nested', 6) . 'PaymentGatewayTimeoutException', 'Fit test: the gateway did not answer within thirty seconds while the order was being completed, so the payment was left pending and the customer saw a blank page', 'modules/' . str_repeat('deeply/', 10) . 'Gateway.php', 812, [Visitor::USER => 300, Visitor::LIKELY_HUMAN => 9000, Visitor::BOT => 42000, Visitor::POSSIBLE_BOT => 1200], 2],
            ['Twig\\Error\\RuntimeError', 'Fit test: Variable "productCardWithAVeryLongNameThatNeverBreaks" does not exist.', 'templates:_components/organisms/cards/' . str_repeat('nested/', 6) . 'product-card', 51242, [Visitor::LIKELY_HUMAN => 51000, Visitor::BOT => 242], 60],
            ['yii\\base\\InvalidArgumentException', 'Fit test: ' . str_repeat('Supercalifragilistic', 6), 'vendor/yiisoft/yii2/base/Component.php', 4, [], 0],
        ];

        foreach ($rows as [$class, $message, $file, $count, $visitors, $daysOld]) {
            Db::insert(ErrorRecord::tableName(), [
                'fingerprint' => sha1(StringHelper::randomString(20)),
                'class' => $class,
                'message' => $message,
                'file' => $file,
                'line' => 214,
                'source' => 'web',
                'environment' => 'production',
                'status' => Status::UNRESOLVED,
                'count' => $count,
                'userCount' => 12,
                'firstSeen' => Db::prepareDateForDb($now->subDays($daysOld)->setTime(0, 24)),
                'lastSeen' => Db::prepareDateForDb($now->subMinutes(7)),
                'lastFrames' => '[]',
                'cpCount' => 1,
                'dateCreated' => Db::prepareDateForDb($now),
                'dateUpdated' => Db::prepareDateForDb($now),
                'uid' => StringHelper::UUID(),
            ]);
            $id = (int)Craft::$app->getDb()->getLastInsertID(ErrorRecord::tableName());

            foreach ($visitors as $verdict => $visits) {
                Db::insert(ErrorTagRecord::tableName(), ['errorId' => $id, 'tagKey' => 'visitor', 'tagValue' => $verdict, 'count' => $visits]);
            }
        }

        $markup = pageScriptsTestCpStyles() . $inbox('?search=Fit');
        // Each column's width and whether it shows, and every heading, count and header cut short by its cell.
        $measure = '(function() { var view = document.querySelector(".hc-tableview"); var viewBox = view.getBoundingClientRect();'
            . ' var clipped = function(selector) { return Array.prototype.filter.call(document.querySelectorAll(selector), function(el) {'
            . ' var cell = el.closest("td, th").getBoundingClientRect(); var box = el.getBoundingClientRect();'
            . ' return el.scrollWidth > el.clientWidth + 0.5 || box.right > cell.right + 0.5 || box.left < cell.left - 0.5; }).length; };'
            . ' return { rows: document.querySelectorAll("tr[data-hc-row]").length,'
            . ' page: document.documentElement.scrollWidth - document.documentElement.clientWidth, overflow: view.scrollWidth - view.clientWidth,'
            . ' columns: Array.prototype.map.call(document.querySelectorAll("#hc-inbox-table thead th"), function(th) {'
            . ' return { text: th.textContent.trim().split("\n")[0].trim(), width: Math.round(th.getBoundingClientRect().width), shown: getComputedStyle(th).display !== "none" }; }),'
            . ' inside: Array.prototype.every.call(document.querySelectorAll("#hc-inbox-table tr > *:last-child"), function(cell) { return cell.getBoundingClientRect().right <= viewBox.right + 0.5; }),'
            . ' clipped: clipped("[data-hc-row-link] strong") + clipped("[data-hc-occurrences] strong") + clipped("[data-hc-last-seen]") + clipped("#hc-inbox-table thead th"),'
            . ' tableRem: view.clientWidth / parseFloat(getComputedStyle(document.documentElement).fontSize) }; })()';
        $results = [];
        $browser = pageScriptsTestBrowser();

        try {
            foreach ([768, 1024, 1280, 1440, 1920] as $width) {
                $page = pageScriptsTestOpen($browser, $document('<div style="width: ' . PAGE_SCRIPTS_TEST_TABLE_WIDTHS[$width] . 'px">' . $markup . '</div>', false, false));
                $page->getSession()->sendMessageSync(new Message('Emulation.setDeviceMetricsOverride', ['width' => $width, 'height' => 900, 'deviceScaleFactor' => 1, 'mobile' => false]), 5000);
                $results[$width] = pageScriptsTestEval($page, $measure);
            }
        } finally {
            $browser->close();
        }

        foreach ($results as $width => $result) {
            $wide = $result['tableRem'] >= 64;

            expect($result)->toMatchArray(['rows' => 3, 'page' => 0, 'overflow' => 0, 'inside' => true, 'clipped' => 0], "at $width")
                ->and(array_column($result['columns'], 'text'))->toBe(['', 'Error', 'Impact', 'Last 14 days', 'Occurrences', 'Last seen'], "at $width")
                ->and(array_column($result['columns'], 'shown'))->toBe([true, true, true, $wide, true, true], "at $width");

            foreach ($result['columns'] as $column) {
                if ($column['shown']) {
                    expect($column['width'])->toBeGreaterThan(0, "at $width: {$column['text']}");
                }
            }

            // The Error column keeps the room the headings need, whatever the width.
            expect($result['columns'][1]['width'])->toBeGreaterThanOrEqual(256, "at $width");
        }

        expect(array_map(fn(array $result) => $result['columns'][3]['shown'], $results))
            ->toBe([768 => false, 1024 => false, 1280 => false, 1440 => true, 1920 => true]);
    });

    // The table wrapper is a size container, which also makes it the containing block of positioned
    // elements inside it. The snooze button moves into the row, inside the wrapper; Garnish moves the
    // menu to the body and places it against the button by page offsets, so it opens under the button.
    it('opens the row snooze menu under its button at 1424, with the table wrapper a container', function() use ($inbox, $document) {
        $markup = pageScriptsTestCpStyles() . $inbox();
        $browser = pageScriptsTestBrowser();

        try {
            $page = pageScriptsTestOpen($browser, $document('<div style="width: ' . PAGE_SCRIPTS_TEST_TABLE_WIDTHS[1424] . 'px">' . $markup . '</div>'));
            $page->getSession()->sendMessageSync(new Message('Emulation.setDeviceMetricsOverride', ['width' => 1424, 'height' => 900, 'deviceScaleFactor' => 1, 'mobile' => false]), 5000);
            pageScriptsTestPress($page, 'j', 74);
            pageScriptsTestPress($page, 's', 83);
            $menu = pageScriptsTestEval($page, '(function() { var menu = document.getElementById("hc-row-snooze-menu"); var button = document.getElementById("hc-row-snooze-button");'
                . ' var m = menu.getBoundingClientRect(); var b = button.getBoundingClientRect();'
                . ' return { container: getComputedStyle(document.querySelector(".hc-tableview")).containerType, buttonInTable: !!button.closest(".hc-tableview"),'
                . ' menuInBody: menu.parentNode === document.body, shown: m.width > 0 && m.height > 0, below: Math.round(m.top - b.bottom),'
                . ' left: Math.round(m.left - b.left), right: Math.round(m.right - b.right), inView: m.left >= 0 && m.right <= innerWidth && m.bottom <= innerHeight,'
                . ' errors: window.pageErrors || [] }; })()');
        } finally {
            $browser->close();
        }

        expect($menu)->toMatchArray(['container' => 'inline-size', 'buttonInTable' => true, 'menuInBody' => true, 'shown' => true, 'below' => 0, 'inView' => true, 'errors' => []])
            ->and($menu['left'] === 0 || $menu['right'] === 0)->toBeTrue((string)json_encode($menu));
    });

    it('rings the focused row with Craft’s inner ring on its cells, and leaves the row outline as the one ring in forced colours', function() use ($inbox, $document) {
        $markup = pageScriptsTestCpStyles() . $inbox();
        $read = '(function() { var link = document.activeElement; var row = link.closest("tr"); var cells = row.children;'
            . ' var probe = document.createElement("div"); probe.style.boxShadow = "var(--focus-ring-inner)"; document.body.appendChild(probe);'
            . ' var craft = getComputedStyle(probe).boxShadow; probe.remove();'
            . ' var colours = function(value) { return (value.match(/[a-z]+\([^)]*\)/g) || []).filter(function(c, i, all) { return all.indexOf(c) === i; }).sort(); };'
            . ' var style = function(el) { var s = getComputedStyle(el); return { outline: s.outlineStyle + " " + s.outlineWidth, shadow: s.boxShadow }; };'
            // Each cell's shadow layers, as their x and y offsets.
            . ' var layers = function(el) { return (getComputedStyle(el).boxShadow.match(/-?\d+px -?\d+px 0px 0px inset/g) || []).map(function(layer) { return layer.split(" ").slice(0, 2).join(" "); }).sort(); };'
            . ' return { forced: matchMedia("(forced-colors: active)").matches, rowLink: link.hasAttribute("data-hc-row-link"), visible: link.matches(":focus-visible"),'
            . ' link: style(link), row: style(row), craft: colours(craft), first: colours(getComputedStyle(cells[0]).boxShadow),'
            . ' firstLayers: layers(cells[0]), middleLayers: layers(cells[1]), lastLayers: layers(cells[cells.length - 1]) }; })()';
        $browser = pageScriptsTestBrowser();
        $results = [];

        try {
            foreach ([false, true] as $forced) {
                $page = pageScriptsTestOpen($browser, $document($markup));
                $page->getSession()->sendMessageSync(new Message('Emulation.setEmulatedMedia', ['features' => [['name' => 'forced-colors', 'value' => $forced ? 'active' : 'none']]]), 5000);
                pageScriptsTestPress($page, 'j', 74);
                $results[$forced ? 'forced' : 'normal'] = pageScriptsTestEval($page, $read);
            }
        } finally {
            $browser->close();
        }

        expect($results['normal'])->toMatchArray(['forced' => false, 'rowLink' => true, 'visible' => true])
            ->and($results['normal']['firstLayers'])->toBe(['0px -1px', '0px -3px', '0px 1px', '0px 3px', '1px 0px', '3px 0px'])
            ->and($results['normal']['middleLayers'])->toBe(['0px -1px', '0px -3px', '0px 1px', '0px 3px'])
            ->and($results['normal']['lastLayers'])->toBe(['-1px 0px', '-3px 0px', '0px -1px', '0px -3px', '0px 1px', '0px 3px'])
            ->and($results['normal']['link']['outline'])->toStartWith('none ')
            ->and($results['normal']['link']['shadow'])->toBe('none')
            ->and($results['normal']['row']['outline'])->toBe('solid 2px')
            ->and($results['normal']['first'])->toBe($results['normal']['craft'])
            ->and($results['forced'])->toMatchArray(['forced' => true, 'visible' => true])
            ->and($results['forced']['link']['outline'])->toStartWith('none ')
            ->and($results['forced']['row']['outline'])->toBe('solid 2px');
    });

    it('submits the sort and the filters once each from the inline panel when scripting is off', function() use ($inbox) {
        $markup = $inbox('?search=Script&sort=firstSeen&where=cp&hideBots=1');
        preg_match('/<form class="hc-toolbar" method="get" action="([^"]+)"/', $markup, $action);
        // The browser submits to a page on the web container, so the query it builds is what is checked.
        $markup = str_replace($action[0], '<form class="hc-toolbar" method="get" action="http://localhost/hc-submit"', $markup);
        $browser = pageScriptsTestBrowser();

        try {
            $page = $browser->createPage();
            $session = $page->getSession();
            $session->sendMessageSync(new Message('Emulation.setScriptExecutionDisabled', ['value' => true]), 5000);
            $page->navigate('data:text/html;base64,' . base64_encode(pageScriptsTestDocument($markup, [])))->waitForNavigation(Page::LOAD, 15000);
            $before = $page->evaluate('(function() { var shown = function(el) { return !!el && el.offsetParent !== null; };'
                . ' return { panel: shown(document.getElementById("hc-filter-panel")), apply: shown(document.querySelector(".hc-filter-apply button")),'
                . ' sortSelect: shown(document.getElementById("hc-sort")), filters: shown(document.getElementById("hc-filters-button")) }; })()')->getReturnValue(5000);
            $root = $session->sendMessageSync(new Message('DOM.getDocument', ['depth' => 0]), 5000)->getData()['result']['root']['nodeId'];
            $node = fn(string $selector): int => $session->sendMessageSync(new Message('DOM.querySelector', ['nodeId' => $root, 'selector' => $selector]), 5000)->getData()['result']['nodeId'];

            foreach (['#hc-sort option[value="count"]', '#hc-where option[value="site"]'] as $option) {
                $session->sendMessageSync(new Message('DOM.setAttributeValue', ['nodeId' => $node($option), 'name' => 'selected', 'value' => '']), 5000);
            }

            $session->sendMessageSync(new Message('DOM.focus', ['nodeId' => $node('.hc-filter-apply button')]), 5000);
            pageScriptsTestPress($page, 'Enter', 13, text: "\r");
            $url = '';

            for ($i = 0; $i < 50 && !str_contains($url, 'hc-submit'); $i++) {
                usleep(100000);
                $url = (string)($session->sendMessageSync(new Message('Target.getTargetInfo', []), 5000)->getData()['result']['targetInfo']['url'] ?? '');
            }
        } finally {
            $browser->close();
        }

        parse_str((string)parse_url($url, PHP_URL_QUERY), $query);

        expect($action[1] ?? '')->toContain('/hiccup/all')
            ->and($before)->toBe(['panel' => true, 'apply' => true, 'sortSelect' => true, 'filters' => false])
            ->and(substr_count($url, 'sort='))->toBe(1)
            ->and($query)->toMatchArray(['search' => 'Script', 'sort' => 'count', 'where' => 'site', 'hideBots' => '1']);
    });
});

describe('Resolve with a note', function() {
    // The Resolve split button and the note form's template, cut from an error
    // page as an admin sees it, with Craft's rule that keeps a closed menu hidden.
    $markup = function(): string {
        $now = Db::prepareDateForDb(CarbonImmutable::now('UTC'));

        Db::insert(ErrorRecord::tableName(), [
            'fingerprint' => sha1(StringHelper::randomString(20)),
            'class' => 'App\\ResolveScriptException',
            'message' => 'Resolve script test',
            'file' => 'modules/Foo.php',
            'line' => 12,
            'source' => 'web',
            'environment' => 'test',
            'status' => Status::UNRESOLVED,
            'count' => 1,
            'firstSeen' => $now,
            'lastSeen' => $now,
            'lastFrames' => '[]',
            'dateCreated' => $now,
            'dateUpdated' => $now,
            'uid' => StringHelper::UUID(),
        ]);
        $id = (int)Craft::$app->getDb()->getLastInsertID(ErrorRecord::tableName());

        test()->actingAs(UserFactory::factory()->admin(true)->create());
        $html = test()->get('admin/hiccup/errors/' . $id)->assertOk()->content;
        $document = new DOMDocument();
        libxml_use_internal_errors(true);
        $document->loadHTML($html);
        libxml_clear_errors();
        $xpath = new DOMXPath($document);
        $parts = '';

        foreach (['//form[div[contains(@class, "hc-resolve-group")]]', '//template[@id="hc-resolve-template"]'] as $query) {
            foreach ($xpath->query($query) as $node) {
                $parts .= $document->saveHTML($node);
            }
        }

        return '<style>.menu:not(.visible) { display: none; }</style>'
            . '<script>window.addEventListener("error", function(e) { (window.pageErrors = window.pageErrors || []).push(e.message); });</script>'
            . $parts;
    };
    $document = fn(string $body): string => pageScriptsTestDocument($body, [
        pageScriptsTestVendor('jquery/dist/jquery.js'),
        pageScriptsTestVendor('jqueryui/dist/jquery-ui.js'),
        pageScriptsTestVendor('velocity/dist/velocity.js'),
        pageScriptsTestVendor('garnish/dist/garnish.js'),
        pageScriptsTestScript('issues.js'),
    ]);
    // Garnish fades the modal in and out, so each reading waits for the fade.
    $state = 'new Promise(function(resolve) { setTimeout(resolve, 900); }).then(function() {'
        . ' var modal = document.querySelector(".modal.hc-resolve-modal"); var active = document.activeElement;'
        . ' return { open: !!modal && modal.offsetParent !== null, role: modal ? modal.getAttribute("role") : null, ariaModal: modal ? modal.getAttribute("aria-modal") : null,'
        . ' focus: active ? (active.id || active.getAttribute("aria-controls") || active.tagName) : null,'
        . ' fields: modal ? Array.from(new FormData(modal).keys()).filter(function(key) { return !/csrf/i.test(key); }) : null,'
        . ' path: location.pathname, errors: window.pageErrors || [] }; })';
    $open = 'document.querySelector("[data-hc-resolve-note]").click()';

    it('opens the note form in a modal with focus in the note, and Cancel returns focus to the Resolve menu button', function() use ($markup, $document, $state, $open) {
        $body = $markup();
        $browser = pageScriptsTestBrowser();

        try {
            $page = pageScriptsTestOpen($browser, $document($body));
            pageScriptsTestEval($page, $open);
            $opened = pageScriptsTestEval($page, $state);
            pageScriptsTestEval($page, 'document.querySelector("[data-hc-resolve-cancel]").click()');
            $cancelled = pageScriptsTestEval($page, $state);
        } finally {
            $browser->close();
        }

        expect($opened)->toBe([
            'open' => true,
            'role' => 'dialog',
            'ariaModal' => 'true',
            'focus' => 'hc-resolve-note',
            'fields' => ['action', 'redirect', 'id', 'note'],
            'path' => '/mix-manifest.json',
            'errors' => [],
        ])
            ->and($cancelled)->toMatchArray(['open' => false, 'focus' => 'hc-resolve-menu', 'errors' => []]);
    });

    it('closes on Esc and returns focus to the Resolve menu button', function() use ($markup, $document, $state, $open) {
        $body = $markup();
        $browser = pageScriptsTestBrowser();

        try {
            $page = pageScriptsTestOpen($browser, $document($body));
            pageScriptsTestEval($page, $open);
            pageScriptsTestEval($page, $state);
            pageScriptsTestPress($page, 'Escape', 27);
            $closed = pageScriptsTestEval($page, $state);
        } finally {
            $browser->close();
        }

        expect($closed)->toMatchArray(['open' => false, 'focus' => 'hc-resolve-menu', 'errors' => []]);
    });

    it('shows the characters left only past 900 in the modal, and says it to a screen reader once typing pauses', function() use ($markup, $open) {
        $body = $markup();
        $browser = pageScriptsTestBrowser();
        $type = fn(int $length) => '(function() { var note = document.getElementById("hc-resolve-note"); note.value = "a".repeat(' . $length . ');'
            . ' note.dispatchEvent(new Event("input", { bubbles: true })); return true; })()';
        $read = '(function() { var counter = document.querySelector(".hc-resolve-modal [data-hc-note-counter]");'
            . ' return { shown: !counter.hidden && counter.offsetParent !== null, text: counter.textContent,'
            . ' status: document.querySelector(".hc-resolve-modal [data-hc-note-status]").textContent,'
            . ' describedBy: document.getElementById("hc-resolve-note").getAttribute("aria-describedby"),'
            . ' limit: document.getElementById("hc-resolve-note-limit").textContent }; })()';

        try {
            $page = pageScriptsTestOpen($browser, pageScriptsTestNoteDocument($body));
            pageScriptsTestEval($page, $open);
            pageScriptsTestEval($page, 'new Promise(function(resolve) { setTimeout(resolve, 900); })');
            $empty = pageScriptsTestEval($page, $read);
            pageScriptsTestEval($page, $type(900));
            $atLimit = pageScriptsTestEval($page, $read);
            pageScriptsTestEval($page, $type(901));
            $past = pageScriptsTestEval($page, $read);
            pageScriptsTestEval($page, 'new Promise(function(resolve) { setTimeout(resolve, 1100); })');
            $paused = pageScriptsTestEval($page, $read);
            pageScriptsTestEval($page, $type(1000));
            $full = pageScriptsTestEval($page, $read);
        } finally {
            $browser->close();
        }

        expect($empty)->toBe(['shown' => false, 'text' => '', 'status' => '', 'describedBy' => 'hc-resolve-note-instructions hc-resolve-note-limit', 'limit' => 'Up to 1,000 characters'])
            ->and($atLimit)->toMatchArray(['shown' => false, 'text' => ''])
            ->and($past)->toMatchArray(['shown' => true, 'text' => 'Characters left: 99', 'status' => ''])
            ->and($paused)->toMatchArray(['shown' => true, 'text' => 'Characters left: 99', 'status' => 'Characters left: 99'])
            ->and($full)->toMatchArray(['shown' => true, 'text' => 'Characters left: 0']);
    });

    it('shows the characters left past 900 in the note form on the page too', function() {
        $now = Db::prepareDateForDb(CarbonImmutable::now('UTC'));
        Db::insert(ErrorRecord::tableName(), [
            'fingerprint' => sha1(StringHelper::randomString(20)),
            'class' => 'App\\ResolveInlineException',
            'message' => 'Resolve inline test',
            'file' => 'modules/Foo.php',
            'line' => 12,
            'source' => 'web',
            'environment' => 'test',
            'status' => Status::UNRESOLVED,
            'count' => 1,
            'firstSeen' => $now,
            'lastSeen' => $now,
            'lastFrames' => '[]',
            'dateCreated' => $now,
            'dateUpdated' => $now,
            'uid' => StringHelper::UUID(),
        ]);
        $id = (int)Craft::$app->getDb()->getLastInsertID(ErrorRecord::tableName());
        test()->actingAs(UserFactory::factory()->admin(true)->create());
        $section = pageScriptsTestCut(test()->get('admin/hiccup/errors/' . $id . '?resolveNote=1')->assertOk()->content, ['//section[contains(@class, "hc-resolve-inline")]']);
        $browser = pageScriptsTestBrowser();

        try {
            $page = pageScriptsTestOpen($browser, pageScriptsTestNoteDocument($section));
            $loaded = pageScriptsTestEval($page, 'document.querySelector("[data-hc-note-counter]").hidden');
            $result = pageScriptsTestEval($page, '(function() { var note = document.getElementById("hc-resolve-note-inline"); note.value = "a".repeat(950);'
                . ' note.dispatchEvent(new Event("input", { bubbles: true })); var counter = document.querySelector("[data-hc-note-counter]");'
                . ' return { shown: !counter.hidden, text: counter.textContent, errors: window.pageErrors || [] }; })()');
        } finally {
            $browser->close();
        }

        expect($section)->toContain('hc-resolve-note-inline-limit')
            ->and($loaded)->toBeTrue()
            ->and($result)->toBe(['shown' => true, 'text' => 'Characters left: 50', 'errors' => []]);
    });

    it('shows Resolve alone, with round corners, and no dead menu button when scripting is off', function() use ($markup) {
        $body = pageScriptsTestCpStyles() . $markup();
        $browser = pageScriptsTestBrowser();

        try {
            // Written in with scripting on, as Craft's whole stylesheet is too big to navigate to as a data: URL, then switched off.
            $page = pageScriptsTestOpen($browser, pageScriptsTestDocument($body, []));
            $page->getSession()->sendMessageSync(new Message('Emulation.setScriptExecutionDisabled', ['value' => true]), 5000);
            $result = $page->evaluate('(function() { var group = document.querySelector(".hc-resolve-group"); var resolve = group.querySelector("button[type=submit]");'
                . ' var style = getComputedStyle(resolve); return { scripting: matchMedia("(scripting: none)").matches,'
                . ' menuButton: getComputedStyle(group.querySelector(".menubtn")).display, resolve: resolve.offsetParent !== null,'
                . ' start: style.borderStartStartRadius, end: style.borderStartEndRadius, endBottom: style.borderEndEndRadius,'
                . ' noscript: document.querySelectorAll("noscript").length }; })()')->getReturnValue(5000);
        } finally {
            $browser->close();
        }

        expect($result)->toMatchArray(['scripting' => true, 'menuButton' => 'none', 'resolve' => true, 'noscript' => 0])
            ->and($result['start'])->not->toBe('0px')
            ->and($result['end'])->toBe($result['start'])
            ->and($result['endBottom'])->toBe($result['start']);
    });

    it('leaves the link to the note form on the page alone when there is no template to build the modal from', function() use ($document) {
        $body = '<a href="/mix-manifest.json?resolveNote=1" data-hc-resolve-note>Resolve with a note…</a>';
        $browser = pageScriptsTestBrowser();

        try {
            $page = pageScriptsTestOpen($browser, $document($body));
            // The window listener runs after the script's document listener, so it sees whether the script cancelled the click.
            $prevented = pageScriptsTestEval($page, '(function() { var seen = null;'
                . ' window.addEventListener("click", function(e) { seen = e.defaultPrevented; e.preventDefault(); }, { once: true });'
                . ' document.querySelector("[data-hc-resolve-note]").click(); return seen; })()');
        } finally {
            $browser->close();
        }

        expect($prevented)->toBeFalse();
    });
});

describe('The header meta row', function() {
    // The heading block of a reopened web error as an admin sees it, with Craft's
    // stylesheet and the plugin's, so the row wraps and draws as in the control panel.
    $markup = function(): string {
        $now = CarbonImmutable::now('UTC');

        Db::insert(ErrorRecord::tableName(), [
            'fingerprint' => sha1(StringHelper::randomString(20)),
            'class' => 'App\\MetaRowException',
            'message' => 'Meta row test',
            'file' => 'modules/Foo.php',
            'line' => 12,
            'source' => 'web',
            'statusCode' => 500,
            'environment' => 'test',
            'status' => Status::UNRESOLVED,
            'count' => 3,
            'firstSeen' => Db::prepareDateForDb($now->subDays(5)),
            'lastSeen' => Db::prepareDateForDb($now),
            'lastFrames' => '[]',
            'dateCreated' => Db::prepareDateForDb($now),
            'dateUpdated' => Db::prepareDateForDb($now),
            'uid' => StringHelper::UUID(),
        ]);
        $id = (int)Craft::$app->getDb()->getLastInsertID(ErrorRecord::tableName());
        Db::insert(ActivityRecord::tableName(), ['errorId' => $id, 'action' => 'resolved', 'dateCreated' => Db::prepareDateForDb($now->subDays(3))]);
        Db::insert(ActivityRecord::tableName(), ['errorId' => $id, 'action' => 'reopened', 'dateCreated' => Db::prepareDateForDb($now->subDay())]);

        test()->actingAs(UserFactory::factory()->admin(true)->create());

        return pageScriptsTestCpStyles() . '<div style="padding: 0 24px">'
            . pageScriptsTestCut(test()->get('admin/hiccup/errors/' . $id)->assertOk()->content, ['//div[@class="hc-title"]'])
            . '</div>';
    };
    // Each separator is the ::before of an item after the first. The row clips its inline
    // edges, so a separator to the left of the row is not drawn.
    $measure = '(function() { var row = document.querySelector("[data-hc-header-meta]"); var box = row.getBoundingClientRect();'
        . ' return { width: document.documentElement.clientWidth, clip: getComputedStyle(row).clipPath,'
        . ' separators: Array.from(row.querySelectorAll(".hc-header-meta-item + .hc-header-meta-item")).map(function(item) {'
        . ' var rect = item.getBoundingClientRect(); var prev = item.previousElementSibling.getBoundingClientRect();'
        . ' var x = rect.left + parseFloat(getComputedStyle(item, "::before").left);'
        . ' return { startsLine: Math.abs(rect.left - box.left) < 1, drawn: x >= box.left && x < box.right,'
        . ' inGap: rect.top > prev.top + 1 || (x > prev.right && x < rect.left) }; }) }; })()';
    $open = function(Browser $browser, string $body, int $width): Page {
        $page = pageScriptsTestOpen($browser, pageScriptsTestDocument($body, []));
        $page->getSession()->sendMessageSync(new Message('Emulation.setDeviceMetricsOverride', ['width' => $width, 'height' => 900, 'deviceScaleFactor' => 1, 'mobile' => false]), 5000);

        return $page;
    };

    it('draws the separator between items on one line and never at the start of a wrapped line, at 720 and with a long label', function() use ($markup, $measure, $open) {
        $body = $markup();
        $browser = pageScriptsTestBrowser();
        $long = 'document.querySelector("[data-hc-source]").textContent = "Web request, status 500, from a long translated source label that runs on and on"; true';

        try {
            $page = $open($browser, $body, 1424);
            $wide = pageScriptsTestEval($page, $measure);
            $page = $open($browser, $body, 720);
            $narrow = pageScriptsTestEval($page, $measure);
            pageScriptsTestEval($page, $long);
            $longLabel = pageScriptsTestEval($page, $measure);
            $page = $open($browser, $body, 400);
            $tight = pageScriptsTestEval($page, $measure);
        } finally {
            $browser->close();
        }

        expect($wide['separators'])->toBe([['startsLine' => false, 'drawn' => true, 'inGap' => true]])
            ->and($wide['clip'])->toBe('inset(-8px 0px)')
            ->and($narrow['width'])->toBe(720)
            ->and($longLabel['separators'])->toBe([['startsLine' => true, 'drawn' => false, 'inGap' => true]]);

        foreach ([...$narrow['separators'], ...$tight['separators']] as $separator) {
            expect($separator['drawn'])->toBe(!$separator['startsLine'])
                ->and($separator['inGap'])->toBeTrue();
        }
    });

    it('tags Reopened in amber, with text at least 4.5:1 against its fill and an edge at least 3:1 against white', function() use ($markup, $open) {
        $browser = pageScriptsTestBrowser();
        $contrast = '(function() { var chip = document.querySelector("[data-hc-state-tag]"); var style = getComputedStyle(chip);'
            . ' var rgb = function(value) { return value.match(/\d+(\.\d+)?/g).slice(0, 3).map(Number); };'
            . ' var lum = function(c) { return c.map(function(v) { v /= 255; return v <= 0.04045 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4); })'
            . '.reduce(function(sum, v, i) { return sum + v * [0.2126, 0.7152, 0.0722][i]; }, 0); };'
            . ' var ratio = function(a, b) { var x = lum(rgb(a)), y = lum(rgb(b)); return Math.round((Math.max(x, y) + 0.05) / (Math.min(x, y) + 0.05) * 100) / 100; };'
            . ' var edge = style.getPropertyValue("--hc-chip-border").trim(); var probe = document.createElement("span"); probe.style.color = edge; document.body.appendChild(probe);'
            . ' var edgeColour = getComputedStyle(probe).color;'
            . ' return { text: chip.textContent.trim(), colour: style.color, fill: style.backgroundColor, edge: edgeColour,'
            . ' textRatio: ratio(style.color, style.backgroundColor), edgeRatio: ratio(edgeColour, "rgb(255, 255, 255)") }; })()';

        try {
            $result = pageScriptsTestEval($open($browser, $markup(), 1424), $contrast);
        } finally {
            $browser->close();
        }

        // Craft's --amber-900 on --amber-100, edged in --amber-600.
        expect($result)->toMatchArray(['text' => 'Reopened', 'colour' => 'rgb(120, 53, 15)', 'fill' => 'rgb(254, 243, 199)', 'edge' => 'rgb(217, 119, 6)'])
            ->and($result['textRatio'])->toBeGreaterThanOrEqual(4.5)
            ->and($result['edgeRatio'])->toBeGreaterThanOrEqual(3.0);
    });
});

describe('The code pane on a served error page', function() {
    // The error page as Craft serves it to someone, with or without an editor link saved on their
    // account: the editor config from the page head and the stack trace, run with editor.js and
    // trace.js. This ties the button to what the server hands over, not to a hand-written config.
    $served = function(?array $preference): array {
        $user = UserFactory::factory()->admin(true)->create();

        if ($preference !== null) {
            Craft::$app->getUsers()->saveUserPreferences($user, [EditorPreference::USER_PREFERENCE_KEY => $preference + ['template' => '', 'from' => '', 'to' => '', 'project' => '', 'distro' => '']]);
        }

        $file = 'plugins/craft-hiccup/src/Hiccup.php';
        $id = occurrencesTestError(['file' => $file, 'line' => 20, 'lastFrames' => Json::encode([['file' => $file, 'line' => 30, 'class' => 'johnhenry\\hiccup\\Hiccup', 'function' => 'init']])]);
        test()->actingAs($user);
        $page = test()->get('admin/hiccup/errors/' . $id)->assertOk()->content;
        preg_match('/window\.Hiccup\.editorConfig = (\{.*?\});/', $page, $config);

        return [
            'config' => $config[1] ?? null,
            'trace' => pageScriptsTestCut($page, ['//section[@data-hc-trace]']),
        ];
    };
    $actions = '(function() { return Array.prototype.map.call(document.querySelectorAll(".hc-trace-viewer-actions a, .hc-trace-viewer-actions button"), function(action) {'
        . ' return [action.tagName, action.textContent, action.getAttribute("data-icon"), action.getAttribute("href")]; }); })()';
    $run = function(array $served) use ($actions): array {
        $browser = pageScriptsTestBrowser();

        try {
            $page = pageScriptsTestOpen($browser, pageScriptsTestDocument(
                '<script>window.addEventListener("error", function(e) { (window.pageErrors = window.pageErrors || []).push(e.message); });</script>' . $served['trace'],
                [
                    'window.Hiccup = { editorConfig: ' . $served['config'] . ' };',
                    pageScriptsTestScript('editor.js'),
                    pageScriptsTestScript('trace.js'),
                ],
            ));

            return [
                'actions' => pageScriptsTestEval($page, $actions),
                'dialog' => pageScriptsTestEval($page, 'typeof window.Hiccup.editor.openDialog'),
                'errors' => pageScriptsTestEval($page, 'window.pageErrors || []'),
            ];
        } finally {
            $browser->close();
        }
    };

    it('builds the Open in PhpStorm link from a PhpStorm (Toolbox) link saved on the account, with Copy path beside it and no editor settings button', function() use ($served, $run) {
        $page = $served(['kind' => 'phpstorm-toolbox', 'project' => 'craft-5-boilerplate']);

        expect($page['config'])->toContain('"kind":"phpstorm-toolbox"')
            ->and($page['trace'])->not->toBe('');

        $result = $run($page);

        expect($result['errors'])->toBe([])
            ->and($result['dialog'])->toBe('undefined')
            ->and(array_column($result['actions'], 0))->toBe(['A', 'BUTTON'])
            // The stand-in Craft.t returns the message unfilled; the link names PhpStorm through its URL.
            ->and($result['actions'][0][1])->toBe('Open in {editor}')
            ->and($result['actions'][0][3])->toMatch('#^jetbrains://php-storm/navigate/reference\?project=craft-5-boilerplate&path=plugins/craft-hiccup/src/Hiccup\.php:(20|30)$#')
            ->and($result['actions'][1])->toBe(['BUTTON', '', 'clipboard', null]);
    });

    it('links to the Your editor link tab in place of Open when no editor link is set', function() use ($served, $run) {
        $result = $run($served(null));

        expect($result['errors'])->toBe([])
            ->and($result['actions'])->toBe([
                ['A', 'Choose your editor in Settings', null, UrlHelper::cpUrl('hiccup/settings') . '#hc-settings-editor'],
                ['BUTTON', '', 'clipboard', null],
            ]);
    });
});

describe('The exception panel\'s links to the stack trace', function() {
    // The panel and the trace as the page serves them, run with trace.js: a link names a file and
    // line, and the trace has to open on that frame, not only scroll to its heading.
    it('opens the trace on the frame Called from or the file names, and leaves the hash to scroll to the heading', function() {
        $location = 'plugins/craft-hiccup/src/Hiccup.php';
        $caller = 'plugins/craft-hiccup/src/services/Inbox.php';
        $id = occurrencesTestError(['file' => $location, 'line' => 20, 'lastFrames' => Json::encode([
            ['file' => $caller, 'line' => 40, 'class' => 'johnhenry\\hiccup\\services\\Inbox', 'function' => 'getError'],
            ['file' => 'vendor/yiisoft/yii2/base/Module.php', 'line' => 547, 'class' => 'yii\\base\\Module', 'function' => 'runAction'],
        ])]);
        test()->actingAs(UserFactory::factory()->admin(true)->create());
        $served = test()->get('admin/hiccup/errors/' . $id)->assertOk()->content;
        $selected = 'document.querySelector("[role=option][aria-selected=true] .hc-trace-frame-file").textContent';
        $browser = pageScriptsTestBrowser();

        try {
            $page = pageScriptsTestOpen($browser, pageScriptsTestDocument(
                '<script>window.addEventListener("error", function(e) { (window.pageErrors = window.pageErrors || []).push(e.message); });</script>'
                    . pageScriptsTestCut($served, ['//section[@id="hc-exception"]', '//section[@data-hc-trace]']),
                [pageScriptsTestScript('trace.js')],
            ));
            $first = pageScriptsTestEval($page, $selected);
            $called = pageScriptsTestEval($page, '(function() { document.querySelector("[data-hc-exception-fact=called-from] a").click(); return [' . $selected . ', location.hash]; })()');
            $file = pageScriptsTestEval($page, '(function() { document.querySelector("[data-hc-exception-location] a").click(); return ' . $selected . '; })()');
            $errors = pageScriptsTestEval($page, 'window.pageErrors || []');
        } finally {
            $browser->close();
        }

        expect($errors)->toBe([])
            ->and($first)->toBe('Hiccup.php:20')
            ->and($called)->toBe(['Inbox.php:40', '#hc-trace-heading'])
            ->and($file)->toBe('Hiccup.php:20');
    });
});
