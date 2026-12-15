<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

use craft\helpers\App;
use HeadlessChromium\BrowserFactory;
use HeadlessChromium\Page;
use johnhenry\hiccup\models\EditorPreference;

// ---------------------------------------------------------------------------
// The editor links editor.js builds, its move of a browser-kept link to the
// account, and the site default it falls back on, run in Chromium.
//
// The links are built in the browser from the preference the page hands
// over, so the builders are called with the preference passed in.
//
// These tests need Chromium (/usr/bin/chromium or similar) and chrome-php
// (chrome-php/chrome) to drive it. Neither is a dependency of this plugin:
// in this monorepo chrome-php comes from the Accessibility Audit plugin and
// Chromium from the DDEV image. Without them the tests skip, except when the
// CI environment variable is set, where a skip would hide a gap and they fail.
// ---------------------------------------------------------------------------

/**
 * Evaluates each expression against editor.js in a blank page and returns the results.
 *
 * Expressions may return promises. They are evaluated after the page has
 * settled, so the load-time move of a browser-kept link has finished.
 *
 * @param array<string, string> $expressions JavaScript expressions by name.
 * @param array<string, mixed>|null $config What the page hands over as `window.Hiccup.editorConfig`, if anything.
 * @param string $setup JavaScript run before editor.js loads, after the stubs.
 * @return array<string, mixed> The JSON-decoded results by name.
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */
function editorLinkTestRun(array $expressions, ?array $config = null, string $setup = ''): array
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
            test()->fail('CI is set, but there is no Chromium or no chrome-php to run the editor link tests.');
        }

        test()->markTestSkipped('No Chromium, or no chrome-php to drive it.');
    }

    $script = (string)file_get_contents(dirname(__DIR__, 2) . '/src/assets/dist/js/editor.js');
    // A data: page has no localStorage, so a memory one stands in. fetch is
    // stubbed to record each request and answer with window.fetchAnswer.
    $stubs = 'window.Craft = { t: function(category, message) { return message; },'
        . ' getActionUrl: function(action) { return "/actions/" + action; },'
        . ' csrfTokenName: "CRAFT_CSRF_TOKEN", csrfTokenValue: "token-value" };'
        . 'var store = {}; Object.defineProperty(window, "localStorage", { value: {'
        . ' getItem: function(key) { return key in store ? store[key] : null; },'
        . ' setItem: function(key, value) { store[key] = String(value); },'
        . ' removeItem: function(key) { delete store[key]; } } });'
        . 'window.fetchCalls = []; window.fetchAnswer = { ok: false, body: {} };'
        . 'window.fetch = function(url, init) { var fields = {};'
        . ' init.body.forEach(function(value, key) { fields[key] = value; });'
        . ' window.fetchCalls.push({ url: url, method: init.method, credentials: init.credentials, accept: init.headers.Accept, fields: fields });'
        . ' var answer = window.fetchAnswer;'
        . ' return Promise.resolve({ ok: answer.ok, json: function() { return Promise.resolve(answer.body); } }); };'
        . ($config !== null ? 'window.Hiccup = { editorConfig: ' . json_encode($config) . ' };' : '')
        . $setup;
    $html = '<!doctype html><script>' . $stubs . '</script><script>' . $script . '</script>';
    $names = json_encode(array_keys($expressions));
    $calls = 'new Promise(function(resolve) { setTimeout(resolve, 50); })'
        . '.then(function() { return Promise.all([' . implode(',', array_map(fn(string $expression) => '(function() { return ' . $expression . '; })()', $expressions)) . ']); })'
        . '.then(function(values) { var out = {}; ' . $names . '.forEach(function(name, i) { out[name] = values[i] === undefined ? null : values[i]; }); return JSON.stringify(out); })';

    $browser = (new BrowserFactory($chromePath))->createBrowser([
        'headless' => true,
        'noSandbox' => true,
        'startupTimeout' => 30,
        'customFlags' => ['--disable-dev-shm-usage'],
    ]);

    try {
        $page = $browser->createPage();
        $page->navigate('data:text/html;charset=utf-8,' . rawurlencode($html))->waitForNavigation(Page::LOAD, 15000);
        $json = (string)$page->evaluate($calls)->getReturnValue(15000);

        return json_decode($json, true) ?: [];
    } finally {
        $browser->close();
    }
}

/**
 * Returns a JavaScript call to the editor's link builder.
 *
 * @param string $serverFile The absolute file on the server.
 * @param string $relative The file's path inside the project.
 * @param int $line The line.
 * @param array<string, string> $preference The preference to build with.
 * @return string
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */
function editorLinkTestLink(string $serverFile, string $relative, int $line, array $preference): string
{
    $preference += ['kind' => 'none', 'template' => '', 'from' => '', 'to' => '', 'project' => '', 'distro' => ''];

    return 'Hiccup.editor.link(' . json_encode($serverFile) . ', ' . json_encode($relative) . ', ' . $line . ', ' . json_encode($preference) . ')';
}

const EDITOR_LINK_TEST_RELATIVE = 'plugins/craft-hiccup/src/controllers/ErrorsController.php';

it('builds PhpStorm Toolbox links from the project name and the path inside the project', function() {
    $toolbox = ['kind' => 'phpstorm-toolbox', 'project' => 'craft-5-boilerplate', 'from' => '/var/www/html', 'to' => 'C:\\elsewhere'];

    expect(editorLinkTestRun([
        'plain' => editorLinkTestLink('/var/www/html/' . EDITOR_LINK_TEST_RELATIVE, EDITOR_LINK_TEST_RELATIVE, 857, $toolbox),
        'space' => editorLinkTestLink('/var/www/html/plugins/my plugin/src/A.php', 'plugins/my plugin/src/A.php', 12, $toolbox),
        'spaced project' => editorLinkTestLink('/var/www/html/src/A.php', 'src/A.php', 3, ['project' => 'My Site'] + $toolbox),
        'outside the project' => editorLinkTestLink('/opt/lib/A.php', '/opt/lib/A.php', 3, $toolbox),
        'climbs out' => editorLinkTestLink('/var/www/A.php', '../A.php', 3, $toolbox),
        'no project' => editorLinkTestLink('/var/www/html/src/A.php', 'src/A.php', 3, ['project' => ''] + $toolbox),
        'bad project' => editorLinkTestLink('/var/www/html/src/A.php', 'src/A.php', 3, ['project' => 'a&b=c'] + $toolbox),
    ]))->toBe([
        'plain' => 'jetbrains://php-storm/navigate/reference?project=craft-5-boilerplate&path=plugins/craft-hiccup/src/controllers/ErrorsController.php:857',
        'space' => 'jetbrains://php-storm/navigate/reference?project=craft-5-boilerplate&path=plugins/my%20plugin/src/A.php:12',
        'spaced project' => 'jetbrains://php-storm/navigate/reference?project=My%20Site&path=src/A.php:3',
        'outside the project' => null,
        'climbs out' => null,
        'no project' => null,
        'bad project' => null,
    ]);
});

it('maps server paths to Windows and WSL paths with one separator', function() {
    $file = '/var/www/html/' . EDITOR_LINK_TEST_RELATIVE;
    $vscode = fn(string $from, string $to) => editorLinkTestLink($file, EDITOR_LINK_TEST_RELATIVE, 857, ['kind' => 'vscode', 'from' => $from, 'to' => $to]);
    $map = fn(string $from, string $to) => 'Hiccup.editor.mapPath(' . json_encode($file) . ', ' . json_encode(['kind' => 'none', 'template' => '', 'from' => $from, 'to' => $to, 'project' => '']) . ')';
    $wsl = '//wsl.localhost/Ubuntu/home/vinny/Code/craft-5-boilerplate';

    expect(editorLinkTestRun([
        'wsl' => $map('/var/www/html', $wsl),
        'wsl backslashes' => $map('/var/www/html/', '\\\\wsl.localhost\\Ubuntu\\home\\vinny\\Code\\craft-5-boilerplate\\'),
        'drive' => $map('/var/www/html', 'C:\\Sites\\x'),
        'from with backslashes' => $map('\\var\\www\\html\\', 'C:\\Sites\\x'),
        'sibling folder' => 'Hiccup.editor.mapPath("/var/www/html2/a.php", ' . json_encode(['from' => '/var/www/html', 'to' => '/x']) . ')',
        'vscode wsl' => $vscode('/var/www/html', '\\\\wsl.localhost\\Ubuntu\\home\\vinny\\Code\\craft-5-boilerplate\\'),
        'vscode drive' => $vscode('/var/www/html', 'C:\\Sites\\x'),
        'phpstorm drive' => editorLinkTestLink($file, EDITOR_LINK_TEST_RELATIVE, 857, ['kind' => 'phpstorm', 'from' => '/var/www/html', 'to' => 'C:\\Sites\\x']),
    ]))->toBe([
        'wsl' => $wsl . '/' . EDITOR_LINK_TEST_RELATIVE,
        'wsl backslashes' => $wsl . '/' . EDITOR_LINK_TEST_RELATIVE,
        'drive' => 'C:/Sites/x/' . EDITOR_LINK_TEST_RELATIVE,
        'from with backslashes' => 'C:/Sites/x/' . EDITOR_LINK_TEST_RELATIVE,
        'sibling folder' => '/var/www/html2/a.php',
        'vscode wsl' => 'vscode://file/' . $wsl . '/' . EDITOR_LINK_TEST_RELATIVE . ':857',
        'vscode drive' => 'vscode://file/C:/Sites/x/' . EDITOR_LINK_TEST_RELATIVE . ':857',
        'phpstorm drive' => 'phpstorm://open?file=C%3A%2FSites%2Fx%2Fplugins%2Fcraft-hiccup%2Fsrc%2Fcontrollers%2FErrorsController.php&line=857',
    ]);
});

it('builds VS Code and Cursor links that open the file inside WSL', function() {
    $file = '/var/www/html/' . EDITOR_LINK_TEST_RELATIVE;
    $wsl = ['from' => '/var/www/html', 'to' => '/home/vinny/Code/craft-5-boilerplate', 'distro' => 'Ubuntu'];

    expect(editorLinkTestRun([
        'vscode' => editorLinkTestLink($file, EDITOR_LINK_TEST_RELATIVE, 857, ['kind' => 'vscode-wsl'] + $wsl),
        'cursor' => editorLinkTestLink($file, EDITOR_LINK_TEST_RELATIVE, 857, ['kind' => 'cursor-wsl'] + $wsl),
        'space' => editorLinkTestLink('/var/www/html/plugins/my plugin/A.php', 'plugins/my plugin/A.php', 4, ['kind' => 'vscode-wsl'] + $wsl),
        'trailing slash' => editorLinkTestLink($file, EDITOR_LINK_TEST_RELATIVE, 857, ['kind' => 'vscode-wsl', 'from' => '/var/www/html/', 'to' => '/home/vinny/Code/craft-5-boilerplate/'] + $wsl),
        'other distro' => editorLinkTestLink($file, EDITOR_LINK_TEST_RELATIVE, 1, ['kind' => 'vscode-wsl', 'distro' => 'Ubuntu-24.04'] + $wsl),
        'windows path' => editorLinkTestLink($file, EDITOR_LINK_TEST_RELATIVE, 857, ['kind' => 'vscode-wsl', 'to' => 'C:\\Sites\\x'] + $wsl),
        'no distro' => editorLinkTestLink($file, EDITOR_LINK_TEST_RELATIVE, 857, ['kind' => 'vscode-wsl', 'distro' => ''] + $wsl),
        'bad distro' => editorLinkTestLink($file, EDITOR_LINK_TEST_RELATIVE, 857, ['kind' => 'vscode-wsl', 'distro' => 'a/b'] + $wsl),
    ]))->toBe([
        'vscode' => 'vscode://vscode-remote/wsl+Ubuntu/home/vinny/Code/craft-5-boilerplate/plugins/craft-hiccup/src/controllers/ErrorsController.php:857',
        'cursor' => 'cursor://vscode-remote/wsl+Ubuntu/home/vinny/Code/craft-5-boilerplate/plugins/craft-hiccup/src/controllers/ErrorsController.php:857',
        'space' => 'vscode://vscode-remote/wsl+Ubuntu/home/vinny/Code/craft-5-boilerplate/plugins/my%20plugin/A.php:4',
        'trailing slash' => 'vscode://vscode-remote/wsl+Ubuntu/home/vinny/Code/craft-5-boilerplate/plugins/craft-hiccup/src/controllers/ErrorsController.php:857',
        'other distro' => 'vscode://vscode-remote/wsl+Ubuntu-24.04/home/vinny/Code/craft-5-boilerplate/plugins/craft-hiccup/src/controllers/ErrorsController.php:1',
        'windows path' => null,
        'no distro' => null,
        'bad distro' => null,
    ]);
});

it('reads the preference the page hands over, with project and distribution empty when it has none', function() {
    $results = editorLinkTestRun([
        'read' => 'Hiccup.editor.read()',
        'link' => 'Hiccup.editor.link("/var/www/html/src/A.php", "src/A.php", 9)',
    ], ['preference' => ['kind' => 'vscode', 'template' => '', 'from' => '/var/www/html', 'to' => 'C:\\Sites\\x'], 'saveAction' => 'hiccup/editor/save']);

    expect($results['read'])->toBe(['kind' => 'vscode', 'template' => '', 'from' => '/var/www/html', 'to' => 'C:\\Sites\\x', 'project' => '', 'distro' => ''])
        ->and($results['link'])->toBe('vscode://file/C:/Sites/x/src/A.php:9');
});

it('reads no editor when the page hands over none, or an unknown kind', function() {
    $none = ['kind' => 'none', 'template' => '', 'from' => '', 'to' => '', 'project' => '', 'distro' => ''];

    expect(editorLinkTestRun(['read' => 'Hiccup.editor.read()'], ['preference' => null, 'saveAction' => 'x'])['read'])->toBe($none)
        ->and(editorLinkTestRun(['read' => 'Hiccup.editor.read()'], ['preference' => ['kind' => 'sublime'], 'saveAction' => 'x'])['read'])->toBe($none)
        ->and(editorLinkTestRun(['read' => 'Hiccup.editor.read()'])['read'])->toBe($none);
});

it('refuses in the browser what the server refuses, on the same field', function() {
    $problem = fn(array $values) => 'Hiccup.editor.problem(' . json_encode($values + ['kind' => 'none', 'template' => '', 'from' => '', 'to' => '', 'project' => '', 'distro' => '']) . ')';
    $cases = [
        'ok' => ['kind' => 'vscode-wsl', 'distro' => 'Ubuntu', 'to' => '/home/you/site'],
        'javascript' => ['kind' => 'custom', 'template' => 'javascript:alert(1)//{file}'],
        'windows handler' => ['kind' => 'custom', 'template' => 'MS-MSDT:/id PCWDiagnostic {file}'],
        'mail' => ['kind' => 'custom', 'template' => 'mailto:me@example.test?body={file}'],
        'socket' => ['kind' => 'custom', 'template' => 'wss://example.test/{file}'],
        'no file' => ['kind' => 'custom', 'template' => 'myeditor://open'],
        'no project' => ['kind' => 'phpstorm-toolbox'],
        'bad project' => ['kind' => 'phpstorm-toolbox', 'project' => 'my/site'],
        'no distro' => ['kind' => 'cursor-wsl'],
        'bad distro' => ['kind' => 'cursor-wsl', 'distro' => 'Ubuntu 24'],
        'windows path' => ['kind' => 'vscode-wsl', 'distro' => 'Ubuntu', 'to' => 'C:\\x'],
        'long path' => ['kind' => 'vscode', 'from' => str_repeat('a', 501)],
        'long name' => ['kind' => 'phpstorm-toolbox', 'project' => str_repeat('a', 101)],
    ];

    $results = editorLinkTestRun(array_map($problem, $cases));
    $browserFields = [];
    $serverFields = [];
    $browserMessages = [];
    $serverMessages = [];

    foreach ($cases as $name => $values) {
        $model = EditorPreference::fromValues($values);
        $model->validate();
        $field = $results[$name]['field'] ?? null;
        $browserFields[$name] = $field === null ? [] : [$field];
        $serverFields[$name] = array_keys($model->getFirstErrors());

        // The length messages differ in wording between Yii and the dialog.
        if ($field !== null && !str_starts_with($name, 'long')) {
            $browserMessages[$name] = $results[$name]['message'];
            $serverMessages[$name] = $model->getFirstError($field);
        }
    }

    // Keyed by case, so a failure names the case that differs.
    expect($browserFields)->toBe($serverFields)
        ->and($browserMessages)->toBe($serverMessages);
});

it('blocks the same schemes in the browser as on the server', function() {
    expect(editorLinkTestRun(['schemes' => 'Hiccup.editor.blockedSchemes'])['schemes'])->toBe(EditorPreference::BLOCKED_SCHEMES);
});

it('encodes #, ? and % in each path segment, keeping the slashes and a drive colon', function() {
    $file = '/var/www/html/src/a#b/c?d/100%.php';
    $encoded = 'src/a%23b/c%3Fd/100%25.php';
    $windows = ['from' => '/var/www/html', 'to' => 'C:\\Sites\\x'];

    expect(editorLinkTestRun([
        'vscode' => editorLinkTestLink($file, 'src/a#b/c?d/100%.php', 3, ['kind' => 'vscode'] + $windows),
        'vscode wsl' => editorLinkTestLink($file, 'src/a#b/c?d/100%.php', 3, ['kind' => 'vscode-wsl', 'from' => '/var/www/html', 'to' => '/home/you/site', 'distro' => 'Ubuntu']),
        'custom' => editorLinkTestLink($file, 'src/a#b/c?d/100%.php', 3, ['kind' => 'custom', 'template' => 'myeditor://open?file={file}&line={line}'] + $windows),
        'custom unc' => editorLinkTestLink($file, 'src/a#b/c?d/100%.php', 3, ['kind' => 'custom', 'template' => 'myeditor://open?file={file}', 'from' => '/var/www/html', 'to' => '\\\\wsl.localhost\\Ubuntu\\site']),
        'phpstorm' => editorLinkTestLink($file, 'src/a#b/c?d/100%.php', 3, ['kind' => 'phpstorm'] + $windows),
    ]))->toBe([
        'vscode' => 'vscode://file/C:/Sites/x/' . $encoded . ':3',
        'vscode wsl' => 'vscode://vscode-remote/wsl+Ubuntu/home/you/site/' . $encoded . ':3',
        'custom' => 'myeditor://open?file=C:/Sites/x/' . $encoded . '&line=3',
        'custom unc' => 'myeditor://open?file=//wsl.localhost/Ubuntu/site/' . $encoded,
        'phpstorm' => 'phpstorm://open?file=C%3A%2FSites%2Fx%2Fsrc%2Fa%23b%2Fc%3Fd%2F100%25.php&line=3',
    ]);
});

it('leaves the characters encodeURIComponent leaves, and encodes the $ of a \\\\wsl$\\ share', function() {
    // PHP's rawurlencode() encodes ! ' ( ) and *, and encodeURIComponent does not, so these are written out.
    $file = "/var/www/html/src/it's (copy)!*.php";
    $relative = "src/it's (copy)!*.php";
    $windows = ['from' => '/var/www/html', 'to' => 'C:\\Sites\\x'];
    $share = ['from' => '/var/www/html', 'to' => '\\\\wsl$\\Ubuntu\\site'];

    expect(editorLinkTestRun([
        'vscode' => editorLinkTestLink($file, $relative, 3, ['kind' => 'vscode'] + $windows),
        'phpstorm' => editorLinkTestLink($file, $relative, 3, ['kind' => 'phpstorm'] + $windows),
        'vscode share' => editorLinkTestLink('/var/www/html/src/A.php', 'src/A.php', 3, ['kind' => 'vscode'] + $share),
        'custom share' => editorLinkTestLink('/var/www/html/src/A.php', 'src/A.php', 3, ['kind' => 'custom', 'template' => 'myeditor://open?file={file}'] + $share),
        'phpstorm share' => editorLinkTestLink('/var/www/html/src/A.php', 'src/A.php', 3, ['kind' => 'phpstorm'] + $share),
    ]))->toBe([
        'vscode' => "vscode://file/C:/Sites/x/src/it's%20(copy)!*.php:3",
        'phpstorm' => "phpstorm://open?file=C%3A%2FSites%2Fx%2Fsrc%2Fit's%20(copy)!*.php&line=3",
        'vscode share' => 'vscode://file///wsl%24/Ubuntu/site/src/A.php:3',
        'custom share' => 'myeditor://open?file=//wsl%24/Ubuntu/site/src/A.php',
        'phpstorm share' => 'phpstorm://open?file=%2F%2Fwsl%24%2FUbuntu%2Fsite%2Fsrc%2FA.php&line=3',
    ]);
});

describe('Moving a link kept in the browser to the account', function() {
    $legacy = fn(mixed $value) => 'store["hiccup.editor"] = ' . json_encode(is_string($value) ? $value : json_encode($value)) . ';';
    $answer = fn(bool $ok, array $body) => 'window.fetchAnswer = ' . json_encode(['ok' => $ok, 'body' => $body]) . ';';
    $state = [
        'stored' => 'localStorage.getItem("hiccup.editor")',
        'calls' => 'window.fetchCalls',
        'read' => 'Hiccup.editor.read()',
    ];
    $config = fn(?array $preference, ?string $source = null) => [
        'preference' => $preference,
        'source' => $source ?? ($preference !== null ? 'user' : null),
        'saveAction' => 'hiccup/editor/save',
    ];
    $none = ['kind' => 'none', 'template' => '', 'from' => '', 'to' => '', 'project' => '', 'distro' => ''];

    it('keeps the account’s link and removes the browser’s copy without saving', function() use ($legacy, $state, $config) {
        $account = ['kind' => 'cursor', 'template' => '', 'from' => '', 'to' => '', 'project' => '', 'distro' => ''];

        $results = editorLinkTestRun($state, $config($account), $legacy(['kind' => 'vscode', 'from' => '/a', 'to' => '/b']));

        expect($results)->toBe(['stored' => null, 'calls' => [], 'read' => $account]);
    });

    it('leaves an invalid or unreadable copy where it is and saves nothing', function(string $value) use ($legacy, $state, $config, $none) {
        $results = editorLinkTestRun($state, $config(null), $legacy($value));

        expect($results)->toBe(['stored' => $value, 'calls' => [], 'read' => $none]);
    })->with([
        'blocked scheme' => [json_encode(['kind' => 'custom', 'template' => 'javascript:alert(1)//{file}'])],
        'unknown kind' => [json_encode(['kind' => 'sublime'])],
        'not JSON' => ['{nope'],
    ]);

    it('posts the copy to the save action and removes it once the save succeeds', function() use ($legacy, $answer, $state, $config) {
        $saved = ['kind' => 'vscode', 'template' => '', 'from' => '/var/www/html', 'to' => 'C:\\Sites\\x', 'project' => '', 'distro' => ''];

        $results = editorLinkTestRun(
            $state,
            $config(null),
            $legacy(['kind' => 'vscode', 'from' => '/var/www/html', 'to' => 'C:\\Sites\\x']) . $answer(true, ['success' => true, 'preference' => $saved]),
        );

        expect($results)->toBe([
            'stored' => null,
            'calls' => [[
                'url' => '/actions/hiccup/editor/save',
                'method' => 'POST',
                'credentials' => 'same-origin',
                'accept' => 'application/json',
                'fields' => [
                    'editor[kind]' => 'vscode',
                    'editor[template]' => '',
                    'editor[from]' => '/var/www/html',
                    'editor[to]' => 'C:\\Sites\\x',
                    'editor[project]' => '',
                    'editor[distro]' => '',
                    'CRAFT_CSRF_TOKEN' => 'token-value',
                ],
            ]],
            'read' => $saved,
        ]);
    });

    it('moves the copy ahead of a site default, which only applies to people with no link of their own', function() use ($legacy, $answer, $state, $config) {
        $default = ['kind' => 'phpstorm-toolbox', 'template' => '', 'from' => '', 'to' => '', 'project' => 'site', 'distro' => ''];
        $saved = ['kind' => 'cursor', 'template' => '', 'from' => '', 'to' => '', 'project' => '', 'distro' => ''];

        $results = editorLinkTestRun(
            $state + ['source' => 'window.Hiccup.editorConfig.source'],
            $config($default, 'site'),
            $legacy(['kind' => 'cursor']) . $answer(true, ['success' => true, 'preference' => $saved, 'source' => 'user']),
        );

        expect($results['stored'])->toBeNull()
            ->and($results['calls'])->toHaveCount(1)
            ->and($results['read'])->toBe($saved)
            ->and($results['source'])->toBe('user');
    });

    it('keeps the copy when the save fails', function() use ($legacy, $answer, $state, $config, $none) {
        $value = json_encode(['kind' => 'phpstorm']);

        $results = editorLinkTestRun($state, $config(null), $legacy($value) . $answer(false, ['success' => false, 'error' => 'No']));

        expect($results['stored'])->toBe($value)
            ->and($results['calls'])->toHaveCount(1)
            ->and($results['read'])->toBe($none);
    });
});

it('saves through save() with the field errors the server sends back', function() {
    $results = editorLinkTestRun(
        ['refused' => 'Hiccup.editor.save({ kind: "custom", template: "x", from: "", to: "", project: "", distro: "" }).then(function() { return "saved"; }, function(error) { return error; })'],
        ['preference' => null, 'saveAction' => 'hiccup/editor/save'],
        'window.fetchAnswer = ' . json_encode(['ok' => false, 'body' => ['success' => false, 'errors' => ['template' => 'Bad template']]]) . ';',
    );

    expect($results['refused'])->toBe(['field' => 'template', 'message' => 'Bad template']);
});

describe('The site default in the browser', function() {
    $default = ['kind' => 'phpstorm-toolbox', 'template' => '', 'from' => '', 'to' => '', 'project' => 'craft-5-boilerplate', 'distro' => ''];
    $own = ['kind' => 'cursor', 'template' => '', 'from' => '', 'to' => '', 'project' => '', 'distro' => ''];
    $settingsUrl = '/admin/hiccup/settings#hc-settings-editor';
    $config = fn(?array $preference, ?string $source) => [
        'preference' => $preference,
        'source' => $source,
        'saveAction' => 'hiccup/editor/save',
        'settingsUrl' => $settingsUrl,
    ];
    $state = [
        'read' => 'Hiccup.editor.read()',
        'settingsUrl' => 'Hiccup.editor.settingsUrl()',
        'calls' => 'window.fetchCalls',
    ];

    it('builds links from the site default for someone with no link of their own, and saves nothing', function() use ($default, $config, $state, $settingsUrl) {
        $results = editorLinkTestRun($state + ['link' => 'Hiccup.editor.link("/var/www/html/src/A.php", "src/A.php", 3)'], $config($default, 'site'));

        expect($results)->toBe([
            'read' => $default,
            'settingsUrl' => $settingsUrl,
            'calls' => [],
            'link' => 'jetbrains://php-storm/navigate/reference?project=craft-5-boilerplate&path=src/A.php:3',
        ]);
    });

    it('builds links from the person’s own link over the default', function() use ($own, $config, $state) {
        expect(editorLinkTestRun($state, $config($own, 'user'))['read'])->toBe($own);
    });

    it('sets the editor only on the settings tab: there is no dialog or reset in the page script, and no settings URL when the page gives none', function() use ($own, $config) {
        $results = editorLinkTestRun(
            ['api' => 'Object.keys(Hiccup.editor).sort()', 'settingsUrl' => 'Hiccup.editor.settingsUrl()'],
            ['preference' => $own, 'source' => 'user', 'saveAction' => 'hiccup/editor/save'],
        );

        expect($results['api'])->toBe(['blockedSchemes', 'link', 'mapPath', 'name', 'problem', 'read', 'save', 'settingsUrl', 'url'])
            ->and($results['settingsUrl'])->toBeNull();
    });
});
