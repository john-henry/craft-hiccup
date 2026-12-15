<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

use Carbon\CarbonImmutable;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use craft\models\Site;
use johnhenry\hiccup\Hiccup;
use johnhenry\hiccup\records\ErrorRecord;
use johnhenry\hiccup\records\ErrorTagRecord;
use johnhenry\hiccup\services\Inbox;
use johnhenry\hiccupcore\Status;
use markhuot\craftpest\factories\User as UserFactory;

// ---------------------------------------------------------------------------
// What each inbox count covers. The status tabs split the errors with no
// overlap and no gap, on every site and on one; the nav badge is the
// Unresolved tab on every site; the Raised in choices add up to the tab;
// and the page shows those same counts.
// ---------------------------------------------------------------------------

beforeEach(function() {
    $sites = Craft::$app->getSites();
    $this->primary = $sites->getPrimarySite();
    $this->other = current(array_filter($sites->getAllSites(), fn(Site $site) => $site->id !== $this->primary->id)) ?: null;

    if ($this->other === null) {
        $this->markTestSkipped('db_test has one site; these tests need two.');
    }

    Craft::$app->getCache()->flush();
});

afterEach(function() {
    Craft::$app->getSites()->refreshSites();
});

/**
 * Inserts an error tagged with a site and returns its ID.
 *
 * @param string $class The class name.
 * @param string $site The site handle it is tagged with.
 * @param array<string, mixed> $attributes Column overrides.
 * @return int
 */
function inboxCountScopeTestError(string $class, string $site, array $attributes = []): int
{
    $now = Db::prepareDateForDb(CarbonImmutable::now('UTC'));

    Db::insert(ErrorRecord::tableName(), array_merge([
        'fingerprint' => sha1(StringHelper::randomString(20)),
        'class' => 'App\\' . $class,
        'message' => 'Count scope test',
        'file' => 'modules/Foo.php',
        'line' => 12,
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
    $id = (int)Craft::$app->getDb()->getLastInsertID(ErrorRecord::tableName());
    Db::insert(ErrorTagRecord::tableName(), ['errorId' => $id, 'tagKey' => 'site', 'tagValue' => $site, 'count' => 1]);

    return $id;
}

/**
 * Seeds an error in every state the tabs split on, across two sites.
 *
 * On every site: 4 unresolved (one snoozed with no end, one whose snooze has
 * run out, one queue error), 1 snoozed, 1 resolved. On the primary site: 3
 * unresolved, since a queue error is never on a site. On the other site: 1
 * snoozed and 1 resolved.
 *
 * @param string $primary The primary site's handle.
 * @param string $other The other site's handle.
 * @return void
 */
function inboxCountScopeTestSeed(string $primary, string $other): void
{
    $now = CarbonImmutable::now('UTC');

    inboxCountScopeTestError('OpenException', $primary, ['plugin' => 'acme']);
    inboxCountScopeTestError('NoEndSnoozeException', $primary, ['status' => Status::SNOOZED, 'snoozedUntil' => null]);
    inboxCountScopeTestError('RunOutSnoozeException', $primary, ['status' => Status::SNOOZED, 'snoozedUntil' => Db::prepareDateForDb($now->subHour())]);
    inboxCountScopeTestError('QueueException', $primary, ['source' => 'queue', 'siteCount' => 0, 'plugin' => 'acme']);
    inboxCountScopeTestError('SnoozedException', $other, ['status' => Status::SNOOZED, 'snoozedUntil' => Db::prepareDateForDb($now->addDay())]);
    inboxCountScopeTestError('ResolvedException', $other, ['status' => Status::RESOLVED, 'siteCount' => 0, 'cpCount' => 1, 'plugin' => 'module:shop']);
}

it('splits every error into exactly one status tab, on every site and on each site', function() {
    inboxCountScopeTestSeed($this->primary->handle, $this->other->handle);
    $inbox = Hiccup::getInstance()->getInbox();

    $expected = [
        'all sites' => [null, ['unresolved' => 4, 'snoozed' => 1, 'resolved' => 1, 'all' => 6]],
        'primary' => [$this->primary->handle, ['unresolved' => 3, 'snoozed' => 0, 'resolved' => 0, 'all' => 3]],
        'other' => [$this->other->handle, ['unresolved' => 0, 'snoozed' => 1, 'resolved' => 1, 'all' => 2]],
    ];

    foreach ($expected as $name => [$site, $counts]) {
        $tabs = $inbox->getTabCounts($site);

        expect($tabs)->toBe($counts, $name)
            ->and($tabs['unresolved'] + $tabs['snoozed'] + $tabs['resolved'])->toBe($tabs['all'], $name);
    }
});

it('counts the nav badge as the Unresolved tab on every site, run-out snoozes included', function() {
    inboxCountScopeTestSeed($this->primary->handle, $this->other->handle);
    $inbox = Hiccup::getInstance()->getInbox();

    expect($inbox->getUnresolvedCount())->toBe(4)
        ->and($inbox->getUnresolvedCount())->toBe($inbox->getTabCounts()['unresolved']);
});

it('gives Everywhere the tab count and Raised in choices that add up to it, on every site and on each site', function() {
    inboxCountScopeTestSeed($this->primary->handle, $this->other->handle);
    // The facets are kept for the life of the request, which a console test shares with earlier tests.
    $inbox = new Inbox();

    foreach ([null, $this->primary->handle, $this->other->handle] as $site) {
        $tabs = $inbox->getTabCounts($site);

        foreach (['unresolved', 'snoozed', 'resolved', 'all'] as $tab) {
            expect(array_sum($inbox->getSitePluginFacets($tab, $site)))->toBe($tabs[$tab], ($site ?? 'all sites') . " $tab");
        }
    }
});

it('shows the scoped tab counts, Everywhere and the footer total on the page, and says each row covers every site', function() {
    inboxCountScopeTestSeed($this->primary->handle, $this->other->handle);
    $this->actingAs(UserFactory::factory()->admin(true)->create());

    $html = $this->get('admin/hiccup?onSite=' . $this->primary->handle . '&search=Snooze')->assertOk()->content;
    $document = new DOMDocument();
    libxml_use_internal_errors(true);
    $document->loadHTML($html);
    libxml_clear_errors();
    $xpath = new DOMXPath($document);
    $text = fn(string $query) => array_map(fn(DOMNode $node) => trim((string)preg_replace('/\s+/', ' ', $node->textContent)), iterator_to_array($xpath->query($query)));

    // The tabs and Everywhere count the site's errors on each tab; the footer counts the ones the search keeps.
    expect($text('//a[@id="tab-unresolved" or @id="tab-snoozed" or @id="tab-resolved" or @id="tab-all"]//span[contains(@class, "tab-label")]'))->toBe(['Unresolved (3)', 'Snoozed (0)', 'Resolved (0)', 'All (3)'])
        ->and($text('//select[@id="hc-plugin"]/option[1]'))->toBe(['Everywhere (3)'])
        ->and($text('//div[@class="hc-footer"]/span[@class="light"]'))->toBe(['1 to 2 of 2 unresolved'])
        ->and($text('//*[@data-hc-site-note]')[0] ?? '')->toEndWith('Each row’s counts cover every site, not only this one.');
});
