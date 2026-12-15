<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

use Carbon\CarbonImmutable;
use craft\helpers\Cp;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use craft\services\Sites;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use HeadlessChromium\Communication\Message;
use HeadlessChromium\Page;
use johnhenry\hiccup\events\RegisterIssueTrackersEvent;
use johnhenry\hiccup\Hiccup;
use johnhenry\hiccup\issues\GitHubIssueTracker;
use johnhenry\hiccup\models\SettingsModel;
use johnhenry\hiccup\records\ErrorRecord;
use johnhenry\hiccup\services\Issues;
use johnhenry\hiccupcore\Status;
use markhuot\craftpest\factories\User as UserFactory;
use yii\base\Event;

// ---------------------------------------------------------------------------
// The Create GitHub issue modal runs in Chromium with Craft's jQuery, Garnish
// and selectize and the plugin's issues.js, on markup cut from an error page
// as an admin sees it. fetch is stubbed: each action answers from
// `window.hcAnswers`, and every call is recorded in `window.fetchCalls`.
// GitHub itself is a mock handler with no responses, so any request the page
// render made would fail the test.
//
// These tests need Chromium and chrome-php; the helpers are in
// tests/helpers/page-scripts.php.
// ---------------------------------------------------------------------------

beforeEach(function() {
    // Craft memoizes the editable sites and the control panel's requested site
    // for the process. A page rendered here for an admin would otherwise add
    // `?site=` to every control panel URL in later tests.
    $this->editableSiteIds = new ReflectionProperty(Sites::class, '_editableSiteIds');
    $this->originalEditableSiteIds = $this->editableSiteIds->getValue(Craft::$app->getSites());
    $this->requestedSite = new ReflectionProperty(Cp::class, '_requestedSite');
    $this->originalRequestedSite = $this->requestedSite->getValue();
    $this->history = new ArrayObject();
    $stack = HandlerStack::create(new MockHandler());
    $stack->push(Middleware::history($this->history));
    $tracker = new GitHubIssueTracker(fn() => new Client(['handler' => $stack]));
    $this->trackerListener = function(RegisterIssueTrackersEvent $event) use ($tracker) {
        $event->trackers[$tracker->handle()] = $tracker;
    };
    Event::on(Issues::class, Issues::EVENT_REGISTER_ISSUE_TRACKERS, $this->trackerListener);

    /** @var SettingsModel $settings */
    $settings = Hiccup::getInstance()->getSettings();
    $settings->githubEnabled = true;
    $settings->githubRepository = 'acme/site';
    $settings->githubToken = 'github_pat_issueModalScript0123456789';
    $settings->githubLabels = 'bug, hiccup';
});

afterEach(function() {
    $this->editableSiteIds->setValue(Craft::$app->getSites(), $this->originalEditableSiteIds);
    $this->requestedSite->setValue(null, $this->originalRequestedSite);
    Event::off(Issues::class, Issues::EVENT_REGISTER_ISSUE_TRACKERS, $this->trackerListener);
});

/**
 * Returns the Create GitHub issue button and the modal template from an error page, as an admin sees it.
 *
 * @return string
 */
function issueModalTestMarkup(): string
{
    $now = Db::prepareDateForDb(CarbonImmutable::now('UTC'));

    Db::insert(ErrorRecord::tableName(), [
        'fingerprint' => sha1(StringHelper::randomString(20)),
        'class' => 'App\\IssueModalException',
        'message' => 'Issue modal test',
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

    return pageScriptsTestCut($html, ['//button[@data-hc-create-issue]', '//template[@id="hc-issue-template"]']);
}

/**
 * Wraps the markup with Craft's scripts, issues.js, and stand-ins for fetch and the parts of Craft it calls.
 *
 * @param string $body The markup.
 * @param string $answers A JavaScript object literal: the answer to each action, as JSON data, `{status, data}`, a function of the URL, or `"hang"`.
 * @return string
 */
function issueModalTestDocument(string $body, string $answers): string
{
    $setup = 'window.addEventListener("error", function(e) { (window.pageErrors = window.pageErrors || []).push(e.message); });'
        . 'window.notices = [];'
        . 'Craft.t = function(category, message, params) { return message.replace(/\{(\w+)\}/g, function(match, key) { return params && key in params ? String(params[key]) : match; }); };'
        . 'Craft.escapeHtml = function(text) { var div = document.createElement("div"); div.textContent = text; return div.innerHTML; };'
        . 'Craft.cp.displaySuccess = function(message, settings) { window.notices.push({ type: "success", message: message, details: settings && settings.details ? settings.details.outerHTML : null }); };'
        . 'Craft.cp.displayNotice = function(message, settings) { window.notices.push({ type: "notice", message: message, details: settings && settings.details ? settings.details.outerHTML : null }); };'
        . 'window.hcAnswers = ' . $answers . ';'
        . 'window.fetchCalls = [];'
        . 'window.fetch = function(url, init) {'
        . ' var match = String(url).match(/hiccup\/issues\/(\w+)/); var action = match ? match[1] : null;'
        . ' var fields = {}; if (init && init.body) { init.body.forEach(function(value, name) { if (name !== "CRAFT_CSRF_TOKEN" && name !== "undefined") { fields[name] = fields[name] === undefined ? value : [].concat(fields[name], value); } }); }'
        . ' window.fetchCalls.push({ action: action, method: (init && init.method) || "GET", query: Object.fromEntries(new URL(String(url), location.href).searchParams), fields: fields });'
        . ' var answer = window.hcAnswers[action];'
        . ' if (typeof answer === "function") { answer = answer(String(url), fields); }'
        . ' if (answer === "hang") { return new Promise(function() {}); }'
        . ' var status = answer && answer.status ? answer.status : 200; var data = answer && answer.status ? answer.data : answer;'
        . ' return Promise.resolve(new Response(JSON.stringify(data || {}), { status: status, headers: { "Content-Type": "application/json" } })); };';

    return pageScriptsTestDocument($body, [
        pageScriptsTestVendor('jquery/dist/jquery.js'),
        pageScriptsTestVendor('jqueryui/dist/jquery-ui.js'),
        pageScriptsTestVendor('velocity/dist/velocity.js'),
        pageScriptsTestVendor('garnish/dist/garnish.js'),
        pageScriptsTestVendor('selectize/dist/selectize.js'),
        $setup,
        pageScriptsTestScript('issues.js'),
    ]);
}

/**
 * Returns the accessible name Chromium computes for the first element a selector matches.
 *
 * @param Page $page The page.
 * @param string $selector The CSS selector.
 * @return string|null Null when nothing matches.
 */
function issueModalTestName(Page $page, string $selector): ?string
{
    $session = $page->getSession();
    $root = $session->sendMessageSync(new Message('DOM.getDocument', ['depth' => 0]), 5000)->getData()['result']['root']['nodeId'];
    $node = $session->sendMessageSync(new Message('DOM.querySelector', ['nodeId' => $root, 'selector' => $selector]), 5000)->getData()['result']['nodeId'] ?? 0;

    if ($node === 0) {
        return null;
    }

    $tree = $session->sendMessageSync(new Message('Accessibility.getPartialAXTree', ['nodeId' => $node, 'fetchRelatives' => false]), 5000)->getData()['result'];

    return $tree['nodes'][0]['name']['value'] ?? null;
}

const ISSUE_MODAL_TEST_DRAFT = '{ draft: function(url) { var query = new URL(url, location.href).searchParams;'
    . ' return { success: true, title: "IssueModalException: Issue modal test", body: "Body frames=" + query.get("includeFrames") + " code=" + query.get("includeCode") + " message=" + query.get("includeMessage"), labels: "bug, hiccup", message: "" }; }';

const ISSUE_MODAL_TEST_OPEN = 'document.querySelector("[data-hc-create-issue]").click()';

const ISSUE_MODAL_TEST_READY = 'document.querySelector(".hc-issue-modal") && document.getElementById("hc-issue-body").value !== ""'
    . ' && document.querySelector("[data-hc-issue-visibility]").textContent !== "Checking visibility…"';

describe('The Create GitHub issue modal', function() {
    it('names the repository link and its visibility, and marks the labels the repository lacks', function() {
        $body = issueModalTestMarkup();
        $browser = pageScriptsTestBrowser();

        try {
            $page = pageScriptsTestOpen($browser, issueModalTestDocument($body, ISSUE_MODAL_TEST_DRAFT
                . ', repository: { success: true, repository: "acme/site", url: "https://github.com/acme/site", visibility: "private", labels: ["Bug", "triage"] } }'));
            pageScriptsTestEval($page, ISSUE_MODAL_TEST_OPEN);
            $ready = pageScriptsTestWaitFor($page, ISSUE_MODAL_TEST_READY);
            $state = pageScriptsTestEval($page, '(function() { var link = document.querySelector("[data-hc-issue-repository] a");'
                . ' var note = document.querySelector("[data-hc-issue-labels-note]");'
                . ' return { text: link.textContent.replace(/\s+/g, " ").trim(), html: link.innerHTML, hint: link.querySelectorAll(".visually-hidden").length,'
                . ' visibility: document.querySelector("[data-hc-issue-visibility]").textContent,'
                . ' items: Array.from(document.querySelectorAll("#hc-issue-labels-field .item")).map(function(item) { return item.textContent.replace(/\s+/g, " ").replace("×", "").trim(); }),'
                . ' note: note.hidden ? null : note.textContent, calls: window.fetchCalls.map(function(call) { return call.method + " " + call.action; }),'
                . ' errors: window.pageErrors || [] }; })()');
            // DevTools' querySelector also searches <template> content, so the live link is marked first.
            pageScriptsTestEval($page, 'document.querySelector("[data-hc-issue-repository] a").setAttribute("data-ax-target", "")');
            $name = issueModalTestName($page, '[data-ax-target]');
        } finally {
            $browser->close();
        }

        expect($ready)->toBeTrue()
            ->and($state['text'])->toBe('acme/site (opens in a new tab)')
            ->and($state['html'])->not->toContain('&lt;span')
            ->and($state['hint'])->toBe(1)
            ->and($name)->toEndWith('(opens in a new tab)')
            ->and($name)->not->toContain('<span')
            ->and($state['visibility'])->toBe('Private repository')
            ->and($state['items'])->toBe(['bug', 'hiccup new label'])
            ->and($state['note'])->toBe('Creating the issue adds the new labels to the repository.')
            ->and($state['calls'])->toEqualCanonicalizing(['GET repository', 'GET draft'])
            ->and($state['errors'])->toBe([])
            ->and($this->history)->toHaveCount(0);
    });

    it('says the visibility is unknown, and that missing labels are created, when GitHub could not tell', function() {
        $body = issueModalTestMarkup();
        $browser = pageScriptsTestBrowser();

        try {
            $page = pageScriptsTestOpen($browser, issueModalTestDocument($body, ISSUE_MODAL_TEST_DRAFT
                . ', repository: { status: 403, data: { success: false, error: "Forbidden" } } }'));
            pageScriptsTestEval($page, ISSUE_MODAL_TEST_OPEN);
            $ready = pageScriptsTestWaitFor($page, ISSUE_MODAL_TEST_READY);
            $state = pageScriptsTestEval($page, '({ visibility: document.querySelector("[data-hc-issue-visibility]").textContent,'
                . ' note: document.querySelector("[data-hc-issue-labels-note]").textContent,'
                . ' marked: document.querySelectorAll("#hc-issue-labels-field .hc-issue-new-label").length })');
        } finally {
            $browser->close();
        }

        expect($ready)->toBeTrue()
            ->and($state)->toBe([
                'visibility' => 'Visibility unknown',
                'note' => 'Labels the repository doesn’t have will be created.',
                'marked' => 0,
            ]);
    });

    it('rebuilds an untouched body when an option changes, and offers to regenerate an edited one instead', function() {
        $body = issueModalTestMarkup();
        $browser = pageScriptsTestBrowser();
        $read = '({ body: document.getElementById("hc-issue-body").value, stale: document.querySelector("[data-hc-issue-stale]").hidden,'
            . ' drafts: window.fetchCalls.filter(function(call) { return call.action === "draft"; }).map(function(call) { return call.query.includeCode + call.query.includeMessage; }) })';

        try {
            $page = pageScriptsTestOpen($browser, issueModalTestDocument($body, ISSUE_MODAL_TEST_DRAFT . ', repository: { success: true, visibility: "public", labels: ["bug", "hiccup"] } }'));
            pageScriptsTestEval($page, ISSUE_MODAL_TEST_OPEN);
            pageScriptsTestWaitFor($page, ISSUE_MODAL_TEST_READY);
            pageScriptsTestEval($page, 'document.getElementById("hc-issue-code").click()');
            pageScriptsTestWaitFor($page, 'document.getElementById("hc-issue-body").value.indexOf("code=1") !== -1');
            $untouched = pageScriptsTestEval($page, $read);

            pageScriptsTestEval($page, '(function() { var body = document.getElementById("hc-issue-body"); body.value += "\nMy note"; body.dispatchEvent(new Event("input", { bubbles: true })); return true; })()');
            pageScriptsTestEval($page, 'document.getElementById("hc-issue-message").click()');
            $edited = pageScriptsTestEval($page, $read);

            pageScriptsTestEval($page, 'document.querySelector("[data-hc-issue-regenerate]").click()');
            pageScriptsTestWaitFor($page, 'document.getElementById("hc-issue-body").value.indexOf("message=1") !== -1');
            $regenerated = pageScriptsTestEval($page, $read);
        } finally {
            $browser->close();
        }

        expect($untouched)->toBe(['body' => 'Body frames=1 code=1 message=0', 'stale' => true, 'drafts' => ['00', '10']])
            ->and($edited)->toBe(['body' => "Body frames=1 code=1 message=0\nMy note", 'stale' => false, 'drafts' => ['00', '10']])
            ->and($regenerated)->toBe(['body' => 'Body frames=1 code=1 message=1', 'stale' => true, 'drafts' => ['00', '10', '11']]);
    });

    it('previews the body the server renders from exactly what would be sent', function() {
        $body = issueModalTestMarkup();
        $browser = pageScriptsTestBrowser();

        try {
            $page = pageScriptsTestOpen($browser, issueModalTestDocument($body, ISSUE_MODAL_TEST_DRAFT
                . ', repository: { success: true, visibility: "public", labels: [] }'
                . ', preview: { success: true, html: "<p>Rendered &lt;img&gt;</p>" } }'));
            pageScriptsTestEval($page, ISSUE_MODAL_TEST_OPEN);
            pageScriptsTestWaitFor($page, ISSUE_MODAL_TEST_READY);
            pageScriptsTestEval($page, '(function() { document.getElementById("hc-issue-body").value = "Edited\r\nbody <img src=x>"; return true; })()');
            pageScriptsTestEval($page, 'document.querySelector("[data-hc-issue-mode=preview]").click()');
            pageScriptsTestWaitFor($page, 'document.querySelector("[data-hc-issue-preview]").textContent.indexOf("Rendered") !== -1');
            $preview = pageScriptsTestEval($page, '(function() { var preview = document.querySelector("[data-hc-issue-preview]");'
                . ' return { html: preview.innerHTML, previewShown: !preview.hidden, bodyShown: !document.getElementById("hc-issue-body").hidden,'
                . ' pressed: Array.from(document.querySelectorAll("[data-hc-issue-mode]")).map(function(button) { return button.getAttribute("aria-pressed"); }),'
                . ' images: preview.querySelectorAll("img").length,'
                . ' sent: window.fetchCalls.filter(function(call) { return call.action === "preview"; }).map(function(call) { return call.method + " " + call.fields.body; }) }; })()');
            pageScriptsTestEval($page, 'document.querySelector("[data-hc-issue-mode=write]").click()');
            $write = pageScriptsTestEval($page, '({ previewShown: !document.querySelector("[data-hc-issue-preview]").hidden, bodyShown: !document.getElementById("hc-issue-body").hidden })');
        } finally {
            $browser->close();
        }

        expect($preview)->toBe([
            'html' => '<p>Rendered &lt;img&gt;</p>',
            'previewShown' => true,
            'bodyShown' => false,
            'pressed' => ['false', 'true'],
            'images' => 0,
            'sent' => ["POST Edited\nbody <img src=x>"],
        ])
            ->and($write)->toBe(['previewShown' => false, 'bodyShown' => true]);
    });

    it('sends one create however often it is clicked, with the buttons disabled and a spinner while it runs', function() {
        $body = issueModalTestMarkup();
        $browser = pageScriptsTestBrowser();

        try {
            $page = pageScriptsTestOpen($browser, issueModalTestDocument($body, ISSUE_MODAL_TEST_DRAFT
                . ', repository: { success: true, visibility: "public", labels: ["bug", "hiccup"] }, create: "hang" }'));
            pageScriptsTestEval($page, ISSUE_MODAL_TEST_OPEN);
            pageScriptsTestWaitFor($page, ISSUE_MODAL_TEST_READY);
            pageScriptsTestEval($page, '(function() { var form = document.querySelector(".hc-issue-modal"); form.requestSubmit(); form.requestSubmit();'
                . ' form.dispatchEvent(new Event("submit", { cancelable: true })); return true; })()');
            $busy = pageScriptsTestEval($page, '(function() { var submit = document.querySelector(".hc-issue-modal button[type=submit]");'
                . ' return { creates: window.fetchCalls.filter(function(call) { return call.action === "create"; }).length,'
                . ' disabled: submit.disabled, loading: submit.classList.contains("loading"), spinner: !!submit.querySelector(".spinner"),'
                . ' cancel: document.querySelector("[data-hc-issue-cancel]").disabled,'
                . ' modes: Array.from(document.querySelectorAll("[data-hc-issue-mode]")).every(function(button) { return button.disabled; }),'
                . ' status: document.querySelector("[data-hc-issue-status]").textContent }; })()');
        } finally {
            $browser->close();
        }

        expect($busy)->toBe([
            'creates' => 1,
            'disabled' => true,
            'loading' => true,
            'spinner' => true,
            'cancel' => true,
            'modes' => true,
            'status' => 'Creating the issue…',
        ]);
    });

    it('swaps the button for a named link to the new issue and shows a notice linking to it', function() {
        $body = issueModalTestMarkup();
        $browser = pageScriptsTestBrowser();

        try {
            $page = pageScriptsTestOpen($browser, issueModalTestDocument($body, ISSUE_MODAL_TEST_DRAFT
                . ', repository: { success: true, visibility: "public", labels: ["bug", "hiccup"] }'
                . ', create: { success: true, number: 7, url: "https://github.com/acme/site/issues/7", message: "Issue #7 created." } }'));
            pageScriptsTestEval($page, ISSUE_MODAL_TEST_OPEN);
            pageScriptsTestWaitFor($page, ISSUE_MODAL_TEST_READY);
            pageScriptsTestEval($page, 'document.querySelector(".hc-issue-modal button[type=submit]").click()');
            pageScriptsTestWaitFor($page, 'window.notices.length > 0');
            pageScriptsTestEval($page, 'new Promise(function(resolve) { setTimeout(resolve, 900); })');
            $state = pageScriptsTestEval($page, '(function() { var link = document.querySelector("a.btn[href*=\'/issues/7\']");'
                . ' return { button: !!document.querySelector("[data-hc-create-issue]"), html: link ? link.innerHTML : null,'
                . ' focus: document.activeElement === link, notices: window.notices,'
                . ' sent: window.fetchCalls.filter(function(call) { return call.action === "create"; }).map(function(call) { return call.fields; }), errors: window.pageErrors || [] }; })()');
            $name = issueModalTestName($page, 'a.btn[href*="/issues/7"]');
            $page->evaluate('document.body.insertAdjacentHTML("beforeend", window.notices[0].details); true')->getReturnValue(5000);
            $noticeName = issueModalTestName($page, 'a:not(.btn)[href*="/issues/7"]');
        } finally {
            $browser->close();
        }

        expect($state['button'])->toBeFalse()
            ->and($state['html'])->not->toContain('&lt;span')
            ->and($name)->toBe('View issue #7 (opens in a new tab)')
            ->and($state['focus'])->toBeTrue()
            ->and($state['notices'])->toHaveCount(1)
            ->and($state['notices'][0]['type'])->toBe('success')
            ->and($state['notices'][0]['message'])->toBe('Issue #7 created.')
            ->and($noticeName)->toBe('Open issue #7 on GitHub (opens in a new tab)')
            ->and($state['sent'][0])->toMatchArray(['title' => 'IssueModalException: Issue modal test', 'labels[]' => ['bug', 'hiccup']])
            ->and($state['errors'])->toBe([]);
    });

    it('links the issue another request already filed, and keeps the modal open with the message on a failure', function() {
        $body = issueModalTestMarkup();
        $browser = pageScriptsTestBrowser();

        try {
            $page = pageScriptsTestOpen($browser, issueModalTestDocument($body, ISSUE_MODAL_TEST_DRAFT
                . ', repository: { success: true, visibility: "public", labels: ["bug", "hiccup"] }'
                . ', create: { status: 400, data: { success: false, error: "GitHub couldn’t find acme/site (404). Check the repository name, and that the token can reach it." } } }'));
            pageScriptsTestEval($page, ISSUE_MODAL_TEST_OPEN);
            pageScriptsTestWaitFor($page, ISSUE_MODAL_TEST_READY);
            pageScriptsTestEval($page, 'document.querySelector(".hc-issue-modal button[type=submit]").click()');
            pageScriptsTestWaitFor($page, '!document.querySelector("[data-hc-issue-error]").classList.contains("hidden")');
            $failed = pageScriptsTestEval($page, '({ error: document.querySelector("[data-hc-issue-error]").textContent,'
                . ' submit: document.querySelector(".hc-issue-modal button[type=submit]").disabled, cancel: document.querySelector("[data-hc-issue-cancel]").disabled,'
                . ' open: !!document.querySelector(".hc-issue-modal") && document.querySelector(".hc-issue-modal").offsetParent !== null })');

            pageScriptsTestEval($page, '(window.hcAnswers.create = { status: 409, data: { success: false, error: "This error already has issue #5.", number: 5, url: "https://github.com/acme/site/issues/5" } }, true)');
            pageScriptsTestEval($page, 'document.querySelector(".hc-issue-modal button[type=submit]").click()');
            pageScriptsTestWaitFor($page, 'window.notices.length > 0');
            $linked = pageScriptsTestEval($page, '({ link: !!document.querySelector("a.btn[href*=\'/issues/5\']"), notices: window.notices.map(function(notice) { return notice.type + ": " + notice.message; }) })');
        } finally {
            $browser->close();
        }

        expect($failed)->toBe([
            'error' => 'GitHub couldn’t find acme/site (404). Check the repository name, and that the token can reach it.',
            'submit' => false,
            'cancel' => false,
            'open' => true,
        ])
            ->and($linked)->toBe(['link' => true, 'notices' => ['notice: This error already has issue #5.']]);
    });

    it('keeps focus in the modal from the keyboard and returns it to the button on Esc', function() {
        $body = issueModalTestMarkup();
        $browser = pageScriptsTestBrowser();

        try {
            $page = pageScriptsTestOpen($browser, issueModalTestDocument($body, ISSUE_MODAL_TEST_DRAFT . ', repository: { success: true, visibility: "public", labels: ["bug"] } }'));
            pageScriptsTestEval($page, 'document.querySelector("[data-hc-create-issue]").focus()');
            pageScriptsTestPress($page, 'Enter', 13, text: "\r");
            pageScriptsTestWaitFor($page, ISSUE_MODAL_TEST_READY);
            pageScriptsTestEval($page, 'new Promise(function(resolve) { setTimeout(resolve, 600); })');
            $inside = [];

            for ($i = 0; $i < 30; $i++) {
                pageScriptsTestPress($page, 'Tab', 9);
                $inside[] = pageScriptsTestEval($page, '!!document.activeElement.closest(".hc-issue-modal") || !!document.activeElement.closest(".selectize-dropdown")');
            }

            pageScriptsTestPress($page, 'Escape', 27);
            pageScriptsTestEval($page, 'new Promise(function(resolve) { setTimeout(resolve, 900); })');
            $returned = pageScriptsTestEval($page, 'document.activeElement === document.querySelector("[data-hc-create-issue]")');
        } finally {
            $browser->close();
        }

        expect(array_unique($inside))->toBe([true])
            ->and($returned)->toBeTrue();
    });
});

it('renders the error page without asking GitHub anything', function() {
    issueModalTestMarkup();

    expect($this->history)->toHaveCount(0);
});

it('gives every new-tab link on an error page with an issue its hint as markup, never as escaped text', function() {
    $now = Db::prepareDateForDb(CarbonImmutable::now('UTC'));

    Db::insert(ErrorRecord::tableName(), [
        'fingerprint' => sha1(StringHelper::randomString(20)),
        'class' => 'App\\IssueLinkException',
        'message' => 'Issue link test',
        'file' => 'modules/Foo.php',
        'line' => 12,
        'source' => 'web',
        'environment' => 'test',
        'status' => Status::UNRESOLVED,
        'count' => 1,
        'firstSeen' => $now,
        'lastSeen' => $now,
        'lastFrames' => '[]',
        'issueTracker' => 'github',
        'issueNumber' => 12,
        'issueUrl' => 'https://github.com/acme/site/issues/12',
        'issueState' => 'open',
        'issueCheckedAt' => $now,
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
    $links = [];

    foreach ((new DOMXPath($document))->query('//a[@target="_blank"]') as $link) {
        $links[] = [
            'text' => trim((string)preg_replace('/\s+/', ' ', $link->textContent)),
            'hints' => (new DOMXPath($document))->query('.//span[@class="visually-hidden"]', $link)->length,
        ];
    }

    $issueLinks = array_values(array_filter($links, fn(array $link) => str_contains($link['text'], '#12')));

    expect($html)->not->toContain('&lt;span class=&quot;visually-hidden')
        ->and($issueLinks)->not->toBeEmpty()
        ->and(array_column($issueLinks, 'hints'))->each->toBe(1)
        ->and(array_filter($links, fn(array $link) => str_contains($link['text'], '<span')))->toBe([]);

    foreach ($issueLinks as $link) {
        expect($link['text'])->toEndWith('(opens in a new tab)');
    }
});
