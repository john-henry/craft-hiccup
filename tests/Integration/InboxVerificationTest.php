<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

use Carbon\CarbonImmutable;
use craft\elements\User;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use craft\models\Site;
use johnhenry\hiccup\helpers\ErrorHeading;
use johnhenry\hiccup\Hiccup;
use johnhenry\hiccup\records\ErrorRecord;
use johnhenry\hiccup\records\ErrorTagRecord;
use johnhenry\hiccup\records\ErrorUserRecord;
use johnhenry\hiccup\services\Inbox;
use johnhenry\hiccupcore\Status;
use johnhenry\hiccupcore\Visitor;
use markhuot\craftpest\factories\User as UserFactory;

// ---------------------------------------------------------------------------
// The inbox end to end: a long message's heading leads to the whole message,
// every filter rides along from page to page and into select-all, a page past
// the end shows the last page, and an erase leaves the user-filtered inbox empty.
// ---------------------------------------------------------------------------

// The sites service caches its sites for the process, so a site a test creates
// outlives the rollback: Craft still counts as multi-site and every later
// control panel URL gains its own `site` param.
afterEach(function() {
    Craft::$app->getSites()->refreshSites();
});

/**
 * Inserts an error and returns its ID.
 *
 * @param array<string, mixed> $attributes Column overrides.
 * @return int
 */
function inboxVerificationTestError(array $attributes = []): int
{
    $now = Db::prepareDateForDb(CarbonImmutable::now('UTC'));

    Db::insert(ErrorRecord::tableName(), array_merge([
        'fingerprint' => sha1(StringHelper::randomString(20)),
        'class' => 'App\\VerifyException',
        'message' => 'Inbox verification',
        'file' => 'modules/Verify.php',
        'line' => 7,
        'source' => 'web',
        'environment' => 'test',
        'status' => Status::UNRESOLVED,
        'count' => 1,
        'siteCount' => 1,
        'firstSeen' => $now,
        'lastSeen' => $now,
        'lastFrames' => '[]',
        'dateCreated' => $now,
        'dateUpdated' => $now,
        'uid' => StringHelper::UUID(),
    ], $attributes));

    return (int)Craft::$app->getDb()->getLastInsertID(ErrorRecord::tableName());
}

/**
 * Loads a page for XPath queries.
 *
 * @param string $html The page.
 * @return DOMXPath
 */
function inboxVerificationTestXpath(string $html): DOMXPath
{
    $document = new DOMDocument();
    libxml_use_internal_errors(true);
    $document->loadHTML($html);
    libxml_clear_errors();

    return new DOMXPath($document);
}

/**
 * Returns the error IDs of the rows on an inbox page.
 *
 * @param DOMXPath $xpath The page.
 * @return int[]
 */
function inboxVerificationTestRows(DOMXPath $xpath): array
{
    return array_map(fn(DOMNode $node) => (int)$node->nodeValue, iterator_to_array($xpath->query('//tr[@data-hc-row]/@data-hc-row')));
}

/**
 * Returns the query params of a link, decoded, without the `site` param Craft adds to every control panel URL on a multi-site install.
 *
 * @param string $href The link.
 * @return array<string, string>
 */
function inboxVerificationTestQuery(string $href): array
{
    parse_str((string)parse_url(html_entity_decode($href), PHP_URL_QUERY), $params);
    unset($params['site']);

    return $params;
}

/**
 * Returns the control panel path and query of a link, for `$this->get()`.
 *
 * @param string $href The link.
 * @return string
 */
function inboxVerificationTestPath(string $href): string
{
    $href = html_entity_decode($href);

    return ltrim((string)parse_url($href, PHP_URL_PATH), '/') . '?' . (string)parse_url($href, PHP_URL_QUERY);
}

describe('A page past the end', function() {
    beforeEach(function() {
        $this->actingAs(UserFactory::factory()->admin(true)->create());
        $this->ids = [];

        for ($i = 0; $i < Inbox::PER_PAGE + 2; $i++) {
            $this->ids[] = inboxVerificationTestError([
                'class' => 'App\\PagedVerifyException',
                'lastSeen' => Db::prepareDateForDb(CarbonImmutable::now('UTC')->subMinutes($i)),
            ]);
        }
    });

    it('shows the last page, with its paging and footer, rather than an empty inbox', function() {
        $xpath = inboxVerificationTestXpath($this->get('admin/hiccup/unresolved?search=PagedVerify&page=9')->assertOk()->content);
        $previous = (string)$xpath->query('//div[@class="hc-footer"]//nav//a/@href')->item(0)?->nodeValue;

        expect(inboxVerificationTestRows($xpath))->toBe(array_slice($this->ids, Inbox::PER_PAGE))
            ->and($xpath->query('//div[contains(@class, "zilch")]')->length)->toBe(0)
            ->and(trim((string)preg_replace('/\s+/', ' ', (string)$xpath->query('//div[@class="hc-footer"]/span[contains(@class, "light")]')->item(0)?->textContent)))
            ->toBe('26 to 27 of 27 unresolved')
            ->and(inboxVerificationTestQuery($previous))->toBe(['search' => 'PagedVerify', 'page' => '1']);
    });

    it('lands on the last page left after a bulk action empties the page it was taken on', function() {
        $this->postJson('actions/hiccup/errors/bulk', ['bulkAction' => 'resolve', 'ids' => array_slice($this->ids, Inbox::PER_PAGE)])
            ->assertOk()
            ->assertJson(['changed' => 2]);

        $xpath = inboxVerificationTestXpath($this->get('admin/hiccup/unresolved?search=PagedVerify&page=2')->assertOk()->content);

        expect(inboxVerificationTestRows($xpath))->toBe(array_slice($this->ids, 0, Inbox::PER_PAGE))
            ->and($xpath->query('//div[contains(@class, "zilch")]')->length)->toBe(0);
    });
});

it('links a heading cut short to the error page, which holds the whole message, by mouse, keyboard and screen reader', function() {
    $message = 'The basket total could not be recalculated because the gateway answered with an unexpected currency for the order '
        . 'and the tax adjuster refused to run on a line item whose product type was deleted while the cart was open';
    $id = inboxVerificationTestError(['class' => 'App\\BasketVerifyException', 'message' => $message]);
    $this->actingAs(UserFactory::factory()->admin(true)->create());

    $xpath = inboxVerificationTestXpath($this->get('admin/hiccup?search=BasketVerify')->assertOk()->content);
    $link = $xpath->query('//tr[@data-hc-row="' . $id . '"]//a[@data-hc-row-link]')->item(0);
    $name = trim((string)$link?->textContent);
    $page = $this->get(inboxVerificationTestPath((string)$link?->getAttribute('href')))->assertOk()->content;
    $squash = fn(string $text) => trim((string)preg_replace('/\s+/u', ' ', $text));

    // A plain link: focusable by keyboard, named by the heading, with no tabindex or hidden state to keep it from either.
    expect($link)->not->toBeNull()
        ->and($link?->hasAttribute('tabindex'))->toBeFalse()
        ->and($link?->hasAttribute('aria-hidden'))->toBeFalse()
        ->and($name)->toEndWith('…')
        ->and(mb_strlen($name))->toBeLessThanOrEqual(ErrorHeading::MAX_LENGTH)
        ->and($message)->toStartWith(mb_substr($name, 0, -1))
        ->and($link?->getAttribute('href'))->toContain('hiccup/errors/' . $id)
        ->and($squash(inboxVerificationTestXpath($page)->query('//body')->item(0)?->textContent ?? ''))->toContain($squash($message));
});

describe('Filters across pages and into select-all', function() {
    beforeEach(function() {
        $sites = Craft::$app->getSites();
        $primary = $sites->getPrimarySite();
        $other = current(array_filter($sites->getAllSites(), fn(Site $site) => $site->id !== $primary->id)) ?: null;

        if ($other === null) {
            $this->markTestSkipped('db_test has one site; these tests need two.');
        }

        $this->site = $other->handle;
        $this->primarySite = $primary->handle;
        $this->actingAs(UserFactory::factory()->admin(true)->create());

        $member = new User();
        $member->username = 'inbox-verify-' . StringHelper::randomString(8);
        $member->email = $member->username . '@example.test';
        expect(Craft::$app->getElements()->saveElement($member))->toBeTrue();
        $this->member = (int)$member->id;
    });

    /**
     * Seeds errors that pass every filter, and one more for each filter that fails only that one.
     *
     * @param string $site The site handle the filter picks.
     * @param string $otherSite Another site's handle.
     * @param int $member The user the filter picks.
     * @return array{match: int[], miss: array<string, int>}
     */
    $seed = function(string $site, string $otherSite, int $member): array {
        $now = CarbonImmutable::now('UTC');
        $make = function(?string $fails, int $minutesAgo) use ($now, $site, $otherSite, $member): int {
            $id = inboxVerificationTestError([
                'class' => $fails === 'search' ? 'App\\OtherVerifyException' : 'App\\ComboVerifyException',
                'message' => $fails === 'search' ? 'Inbox verification' : 'Combo verification',
                'plugin' => $fails === 'plugin' ? 'formie' : 'commerce',
                'siteCount' => $fails === 'where' ? 0 : 1,
                'cpCount' => $fails === 'where' ? 1 : 0,
                'issueNumber' => $fails === 'githubIssue' ? 42 : null,
                'userCount' => $fails === 'users' ? 0 : 1,
                'count' => 2,
                'firstSeen' => Db::prepareDateForDb($fails === 'new' ? $now->subDays(3) : $now->subHours(2)),
                'lastSeen' => Db::prepareDateForDb($now->subMinutes($minutesAgo)),
            ]);

            Db::insert(ErrorTagRecord::tableName(), ['errorId' => $id, 'tagKey' => 'site', 'tagValue' => $fails === 'onSite' ? $otherSite : $site, 'count' => 2]);

            if ($fails === 'hideBots') {
                Db::insert(ErrorTagRecord::tableName(), ['errorId' => $id, 'tagKey' => 'visitor', 'tagValue' => Visitor::BOT, 'count' => 2]);
            }

            if ($fails !== 'user') {
                Db::insert(ErrorUserRecord::tableName(), ['errorId' => $id, 'userId' => $member, 'count' => 1, 'firstSeen' => Db::prepareDateForDb($now), 'lastSeen' => Db::prepareDateForDb($now)]);
            }

            return $id;
        };

        $match = [];

        for ($i = 0; $i < Inbox::PER_PAGE + 1; $i++) {
            $match[] = $make(null, $i);
        }

        $miss = [];

        foreach (['search', 'plugin', 'where', 'githubIssue', 'hideBots', 'users', 'new', 'onSite', 'user'] as $i => $filter) {
            $miss[$filter] = $make($filter, 100 + $i);
        }

        return ['match' => $match, 'miss' => $miss];
    };

    it('carries every filter to the next and previous page, the return link and the bulk form, and select-all changes exactly what they match', function(array $filters) use ($seed) {
        $seeded = $seed($this->site, $this->primarySite, $this->member);
        $params = array_map(fn(string $value) => strtr($value, ['{site}' => $this->site, '{user}' => (string)$this->member]), $filters);
        // `noIssue` and `githubIssue=none` read the same column. Every error seeded is unresolved and either new or
        // hit a signed-in user, so Needs attention keeps them all.
        $narrowedBy = array_map(fn(string $key) => $key === 'noIssue' ? 'githubIssue' : $key, array_keys($params));
        $expected = $seeded['match'];

        foreach ($seeded['miss'] as $filter => $id) {
            if (!in_array($filter, $narrowedBy, true)) {
                $expected[] = $id;
            }
        }

        $first = inboxVerificationTestXpath($this->get('admin/hiccup/unresolved?' . http_build_query($params))->assertOk()->content);
        $next = (string)$first->query('//div[@class="hc-footer"]//nav//a/@href')->item(0)?->nodeValue;
        $second = inboxVerificationTestXpath($this->get(inboxVerificationTestPath($next))->assertOk()->content);
        $previous = (string)$second->query('//div[@class="hc-footer"]//nav//a/@href')->item(0)?->nodeValue;
        $form = [];

        foreach ($second->query('//form[@id="hc-bulk-form"]//input[@type="hidden"][not(@disabled)]') as $input) {
            $form[$input->getAttribute('name')] = $input->getAttribute('value');
        }

        $redirect = Craft::$app->getSecurity()->validateData($form['redirect'] ?? '');
        $rows = [...inboxVerificationTestRows($first), ...inboxVerificationTestRows($second)];

        expect(inboxVerificationTestQuery($next))->toEqual([...$params, 'page' => '2'])
            ->and(inboxVerificationTestQuery($previous))->toEqual([...$params, 'page' => '1'])
            ->and(inboxVerificationTestQuery((string)$redirect))->toEqual([...$params, 'page' => '2'])
            ->and($rows)->toEqualCanonicalizing($expected);

        $post = array_diff_key($form, array_flip([Craft::$app->getConfig()->getGeneral()->csrfTokenName, 'action', 'redirect']));
        $this->postJson('actions/hiccup/errors/bulk', [...$post, 'bulkAction' => 'resolve', 'all' => 1])
            ->assertOk()
            ->assertJson(['success' => true, 'changed' => count($expected)]);

        $resolved = array_map('intval', (new craft\db\Query())->select(['id'])->from(ErrorRecord::tableName())->where(['status' => Status::RESOLVED])->column());

        expect($resolved)->toEqualCanonicalizing($expected);
    })->with([
        'search' => [['search' => 'ComboVerify']],
        'sort' => [['sort' => 'count']],
        'raised in' => [['plugin' => 'commerce']],
        'where' => [['where' => 'site']],
        'GitHub issue' => [['githubIssue' => 'none']],
        'hide bots' => [['hideBots' => '1']],
        'quick filters' => [['users' => '1', 'new' => '1', 'noIssue' => '1']],
        'needs attention' => [['attention' => '1']],
        'site' => [['onSite' => '{site}']],
        'user' => [['user' => '{user}']],
        'site and user' => [['onSite' => '{site}', 'user' => '{user}']],
        'everything' => [[
            'search' => 'ComboVerify',
            'sort' => 'count',
            'plugin' => 'commerce',
            'where' => 'site',
            'githubIssue' => 'none',
            'hideBots' => '1',
            'users' => '1',
            'new' => '1',
            'noIssue' => '1',
            'onSite' => '{site}',
            'user' => '{user}',
        ]],
    ]);
});

it('lists nothing for a user once their Hiccup data is erased, while the error stays for everyone else with one fewer user', function() {
    $admin = UserFactory::factory()->admin(true)->create();
    $member = new User();
    $member->username = 'inbox-erase-' . StringHelper::randomString(8);
    $member->email = $member->username . '@example.test';
    expect(Craft::$app->getElements()->saveElement($member))->toBeTrue();

    $now = Db::prepareDateForDb(CarbonImmutable::now('UTC'));
    $id = inboxVerificationTestError(['class' => 'App\\ErasedVerifyException', 'userCount' => 2]);
    Db::insert(ErrorUserRecord::tableName(), ['errorId' => $id, 'userId' => $member->id, 'count' => 1, 'firstSeen' => $now, 'lastSeen' => $now]);
    Db::insert(ErrorUserRecord::tableName(), ['errorId' => $id, 'userId' => $admin->id, 'count' => 1, 'firstSeen' => $now, 'lastSeen' => $now]);
    $this->actingAs($admin);
    $inbox = Hiccup::getInstance()->getInbox();

    expect(inboxVerificationTestRows(inboxVerificationTestXpath($this->get('admin/hiccup/all?user=' . $member->id)->assertOk()->content)))->toBe([$id]);

    $this->postJson('actions/hiccup/erase/erase-user', ['email' => $member->email, 'userId' => $member->id, 'confirmed' => true])->assertOk();

    $scoped = inboxVerificationTestXpath($this->get('admin/hiccup/all?user=' . $member->id)->assertOk()->content);

    expect(inboxVerificationTestRows($scoped))->toBe([])
        ->and($inbox->getTabCounts(null, (int)$member->id))->toBe(['unresolved' => 0, 'snoozed' => 0, 'resolved' => 0, 'all' => 0])
        ->and($inbox->getTabCounts()['all'])->toBe(1)
        ->and($inbox->getError($id)['userCount'])->toBe(1)
        ->and(inboxVerificationTestRows(inboxVerificationTestXpath($this->get('admin/hiccup/all?user=' . $admin->id)->assertOk()->content)))->toBe([$id]);
});
