<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

// Chromium helpers shared by PageScriptsTest and TraceTest. They need Chromium
// and chrome-php; without them a test that starts the browser is skipped,
// except when the CI environment variable is set.

use craft\helpers\App;
use HeadlessChromium\Browser;
use HeadlessChromium\BrowserFactory;
use HeadlessChromium\Communication\Message;
use HeadlessChromium\Page;

const PAGE_SCRIPTS_TEST_ORIGIN = 'http://localhost/mix-manifest.json';

// The width the control panel gives the inbox table at each window width, with its navigation open
// where the window is wide enough to show it (75rem and up). Every width but 1366 was measured in the
// control panel. 1366 is the 1424 width less the 58px between them, since the navigation and the
// padding around the table are fixed widths at both; it puts the table just over 64rem.
const PAGE_SCRIPTS_TEST_TABLE_WIDTHS = [1920 => 1598, 1440 => 1118, 1424 => 1102, 1366 => 1044, 1280 => 958, 1024 => 928, 768 => 672, 720 => 688];

/**
 * Starts Chromium, or skips the test when it can't run.
 *
 * @return Browser The browser, which the caller closes.
 */
function pageScriptsTestBrowser(): Browser
{
    $chromePath = '';

    foreach (['/usr/bin/chromium', '/usr/bin/chromium-browser', '/usr/bin/google-chrome'] as $candidate) {
        if (file_exists($candidate)) {
            $chromePath = $candidate;
            break;
        }
    }

    if ($chromePath === '' || !class_exists(BrowserFactory::class)) {
        if (App::env('CI')) {
            test()->fail('CI is set, but there is no Chromium or no chrome-php to run the page script tests.');
        }

        test()->markTestSkipped('No Chromium, or no chrome-php to drive it.');
    }

    return (new BrowserFactory($chromePath))->createBrowser([
        'headless' => true,
        'noSandbox' => true,
        'startupTimeout' => 30,
        'customFlags' => ['--disable-dev-shm-usage'],
    ]);
}

/**
 * Opens a page on the web container's origin and writes the HTML into it.
 *
 * @param Browser $browser The browser.
 * @param string $html The document.
 * @return Page The page, with focus emulated so key events and focus changes reach it.
 */
function pageScriptsTestOpen(Browser $browser, string $html): Page
{
    $page = $browser->createPage();
    $page->getSession()->sendMessageSync(new Message('Emulation.setFocusEmulationEnabled', ['enabled' => true]), 5000);
    $page->navigate(PAGE_SCRIPTS_TEST_ORIGIN)->waitForNavigation(Page::LOAD, 15000);
    $page->evaluate('document.open(); document.write(' . json_encode($html) . '); document.close(); true')->getReturnValue(15000);

    return $page;
}

/**
 * Evaluates an expression after the page has settled, and returns its value.
 *
 * @param Page $page The page.
 * @param string $expression A JavaScript expression; it may return a promise.
 * @return mixed The JSON-decoded value.
 */
function pageScriptsTestEval(Page $page, string $expression): mixed
{
    $json = $page->evaluate('new Promise(function(resolve) { setTimeout(resolve, 30); })'
        . '.then(function() { return ' . $expression . '; })'
        . '.then(function(value) { return JSON.stringify(value === undefined ? null : value); })')->getReturnValue(15000);

    return json_decode((string)$json, true);
}

/**
 * Waits until an expression is truthy in the page, checking every 25ms up to a deadline.
 *
 * @param Page $page The page.
 * @param string $expression A JavaScript expression.
 * @param int $timeout The most milliseconds to wait.
 * @return bool Whether the expression became truthy before the deadline.
 */
function pageScriptsTestWaitFor(Page $page, string $expression, int $timeout = 5000): bool
{
    return (bool)$page->evaluate('new Promise(function(resolve) { var deadline = Date.now() + ' . $timeout . ';'
        . ' (function check() { var value; try { value = ' . $expression . '; } catch (e) { value = false; }'
        . ' if (value) { resolve(true); } else if (Date.now() > deadline) { resolve(false); } else { setTimeout(check, 25); } })(); })')
        ->getReturnValue($timeout + 5000);
}

/**
 * Presses a key through the DevTools protocol, so the page gets trusted key events.
 *
 * @param Page $page The page.
 * @param string $key The key, as `KeyboardEvent.key` names it.
 * @param int $keyCode The Windows virtual key code.
 * @param int $modifiers Alt 1, Ctrl 2, Meta 4 and Shift 8, added together.
 * @param bool $repeat Whether it is a held key repeating.
 * @param string|null $text The text the key types, for a key that activates a button.
 * @return void
 */
function pageScriptsTestPress(Page $page, string $key, int $keyCode, int $modifiers = 0, bool $repeat = false, ?string $text = null): void
{
    foreach (['keyDown', 'keyUp'] as $type) {
        $params = [
            'type' => $type,
            'key' => $key,
            'code' => strlen($key) === 1 ? 'Key' . strtoupper($key) : $key,
            'windowsVirtualKeyCode' => $keyCode,
            'nativeVirtualKeyCode' => $keyCode,
            'modifiers' => $modifiers,
            'autoRepeat' => $repeat,
        ];

        if ($text !== null && $type === 'keyDown') {
            $params['text'] = $text;
        }

        $page->getSession()->sendMessageSync(new Message('Input.dispatchKeyEvent', $params), 5000);
    }
}

/**
 * Returns a plugin script's source.
 *
 * @param string $name The file name in `src/assets/dist/js`.
 * @return string
 */
function pageScriptsTestScript(string $name): string
{
    return (string)file_get_contents(dirname(__DIR__, 2) . '/src/assets/dist/js/' . $name);
}

/**
 * Returns a vendor script's source from Craft's own asset bundles.
 *
 * @param string $path The path under `vendor/craftcms/cms/src/web/assets`.
 * @return string
 */
function pageScriptsTestVendor(string $path): string
{
    return (string)file_get_contents(Craft::getAlias('@vendor') . '/craftcms/cms/src/web/assets/' . $path);
}

/**
 * Wraps markup and scripts in a document, with stand-ins for the parts of Craft the scripts call.
 *
 * @param string $body The markup.
 * @param string[] $scripts The scripts, in load order.
 * @return string
 */
function pageScriptsTestDocument(string $body, array $scripts): string
{
    $stubs = 'window.Craft = { t: function(category, message) { return message; },'
        . ' getActionUrl: function(action, params) { return "/actions/" + action + "?" + new URLSearchParams(params).toString(); },'
        . ' getCpUrl: function(path) { return location.origin + "/admin/" + path; },'
        . ' cp: { displayNotice: function() {}, displayError: function() {} } };'
        . 'window.fetchCalls = [];'
        . 'window.fetch = function(url) { window.fetchCalls.push(String(url)); return new Promise(function() {}); };';
    $tags = array_map(fn(string $script) => '<script>' . str_replace('</script', '<\/script', $script) . '</script>', $scripts);

    return '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Page scripts</title></head><body>'
        . $body . '<script>' . $stubs . '</script>' . implode('', $tags) . '</body></html>';
}

/**
 * Returns the outer HTML of the nodes an XPath query finds in a page, in order.
 *
 * @param string $html The page.
 * @param string[] $queries The XPath queries.
 * @return string
 */
function pageScriptsTestCut(string $html, array $queries): string
{
    $document = new DOMDocument();
    libxml_use_internal_errors(true);
    $document->loadHTML($html);
    libxml_clear_errors();
    $xpath = new DOMXPath($document);
    $parts = '';

    foreach ($queries as $query) {
        foreach ($xpath->query($query) as $node) {
            $parts .= $document->saveHTML($node);
        }
    }

    return $parts;
}

/**
 * Returns Craft's control panel theme and stylesheet and the plugin's, as one style element.
 *
 * @return string
 */
function pageScriptsTestCpStyles(): string
{
    return '<style>' . pageScriptsTestVendor('theme/dist/cp.css') . "\n" . pageScriptsTestVendor('cp/dist/css/cp.css') . "\n"
        . (string)file_get_contents(dirname(__DIR__, 2) . '/src/assets/dist/css/cp.css') . '</style>';
}

/**
 * Wraps markup with Garnish and issues.js, and a `Craft.t()` that fills in its parameters, as Craft's does.
 *
 * @param string $body The markup.
 * @return string
 */
function pageScriptsTestNoteDocument(string $body): string
{
    return pageScriptsTestDocument('<script>window.addEventListener("error", function(e) { (window.pageErrors = window.pageErrors || []).push(e.message); });</script>' . $body, [
        pageScriptsTestVendor('jquery/dist/jquery.js'),
        pageScriptsTestVendor('jqueryui/dist/jquery-ui.js'),
        pageScriptsTestVendor('velocity/dist/velocity.js'),
        pageScriptsTestVendor('garnish/dist/garnish.js'),
        'window.Craft.t = function(category, message, params) { return message.replace(/\{(\w+)\}/g, function(match, key) { return params && key in params ? String(params[key]) : match; }); };',
        pageScriptsTestScript('issues.js'),
    ]);
}
