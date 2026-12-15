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
// The inbox's breadcrumbs and site menu: All sites by default, one site by
// the onSite param, which keeps only errors seen on a web request to it and
// follows every link, count and select-all action on the page.
// ---------------------------------------------------------------------------

beforeEach(function() {
    $sites = Craft::$app->getSites();
    $this->primary = $sites->getPrimarySite();
    $this->other = current(array_filter($sites->getAllSites(), fn(Site $site) => $site->id !== $this->primary->id)) ?: null;

    if ($this->other === null) {
        $this->markTestSkipped('db_test has one site; these tests need two.');
    }
});

afterEach(function() {
    Craft::$app->getSites()->refreshSites();
});

/**
 * Inserts an error tagged with a site and returns its ID.
 *
 * @param string $class The class name.
 * @param string|null $site The site handle it is tagged with, or null for none.
 * @param array<string, mixed> $attributes Column overrides.
 * @return int
 */
function inboxSitesTestError(string $class, ?string $site, array $attributes = []): int
{
    $now = Db::prepareDateForDb(CarbonImmutable::now('UTC'));

    Db::insert(ErrorRecord::tableName(), array_merge([
        'fingerprint' => sha1(StringHelper::randomString(20)),
        'class' => 'App\\' . $class,
        'message' => 'Inbox sites test',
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

    if ($site !== null) {
        Db::insert(ErrorTagRecord::tableName(), ['errorId' => $id, 'tagKey' => 'site', 'tagValue' => $site, 'count' => 1]);
    }

    return $id;
}

/**
 * Loads a page for XPath queries.
 *
 * @param string $html The page.
 * @return DOMXPath
 */
function inboxSitesTestXpath(string $html): DOMXPath
{
    $document = new DOMDocument();
    libxml_use_internal_errors(true);
    $document->loadHTML($html);
    libxml_clear_errors();

    return new DOMXPath($document);
}

/**
 * Returns the text of the nodes an XPath query finds, each trimmed and with its spaces collapsed.
 *
 * @param DOMXPath $xpath The page.
 * @param string $query The query.
 * @return string[]
 */
function inboxSitesTestTexts(DOMXPath $xpath, string $query): array
{
    $texts = [];

    foreach ($xpath->query($query) as $node) {
        $texts[] = trim((string)preg_replace('/\s+/', ' ', $node->textContent));
    }

    return $texts;
}

/**
 * Seeds one web error on each site, a queue error tagged with the primary site, and a resolved control panel error on the other site.
 *
 * @param string $primary The primary site's handle.
 * @param string $other The other site's handle.
 * @return array{webPrimary: int, webOther: int, queue: int, resolvedOther: int}
 */
function inboxSitesTestSeed(string $primary, string $other): array
{
    return [
        'webPrimary' => inboxSitesTestError('WebPrimaryException', $primary),
        'webOther' => inboxSitesTestError('WebOtherException', $other),
        // Console and queue captures carry the site they ran under, but they never count as a web request.
        'queue' => inboxSitesTestError('QueueSitelessException', $primary, ['source' => 'queue', 'siteCount' => 0]),
        'resolvedOther' => inboxSitesTestError('ResolvedOtherException', $other, ['status' => Status::RESOLVED, 'siteCount' => 0, 'cpCount' => 1]),
    ];
}

it('lists every error under All sites by default, with the crumbs Hiccup and the tab', function() {
    inboxSitesTestSeed($this->primary->handle, $this->other->handle);
    $this->actingAs(UserFactory::factory()->admin(true)->create());

    $html = $this->get('admin/hiccup')->assertOk()->content;
    $xpath = inboxSitesTestXpath($html);

    expect(inboxSitesTestTexts($xpath, '//ul[@id="crumb-list"]/li/a[contains(@class, "crumb-link")]'))->toBe(['All sites', 'Hiccup', 'Unresolved'])
        ->and(inboxSitesTestTexts($xpath, '//*[@id="site-crumb-menu"]//a[contains(@class, "sel")]//*[contains(@class, "menu-item-label")]'))->toBe(['All sites'])
        ->and(inboxSitesTestTexts($xpath, '//*[@id="site-crumb-menu"]//a//*[contains(@class, "menu-item-label")]'))->toContain($this->other->name)
        ->and($html)->toContain('WebPrimaryException')
        ->and($html)->toContain('WebOtherException')
        ->and($html)->toContain('QueueSitelessException')
        ->and($html)->not->toContain('data-hc-site-note')
        ->and(inboxSitesTestTexts($xpath, '//a[@id="tab-unresolved" or @id="tab-resolved" or @id="tab-all"]//span[contains(@class, "tab-label")]'))
        ->toBe(['Unresolved (3)', 'Resolved (1)', 'All (4)']);
});

it('keeps only the errors seen on a web request to the chosen site, and the tab and filter counts follow it', function() {
    inboxSitesTestSeed($this->primary->handle, $this->other->handle);
    $this->actingAs(UserFactory::factory()->admin(true)->create());

    $html = $this->get('admin/hiccup?onSite=' . $this->other->handle)->assertOk()->content;
    $xpath = inboxSitesTestXpath($html);

    expect(inboxSitesTestTexts($xpath, '//ul[@id="crumb-list"]/li/a[contains(@class, "crumb-link")]'))->toBe([$this->other->name, 'Hiccup', 'Unresolved'])
        ->and(inboxSitesTestTexts($xpath, '//*[@id="site-crumb-menu"]//a[contains(@class, "sel")]//*[contains(@class, "menu-item-label")]'))->toBe([$this->other->name])
        ->and(inboxSitesTestTexts($xpath, '//a[@id="tab-unresolved" or @id="tab-resolved" or @id="tab-all"]//span[contains(@class, "tab-label")]'))
        ->toBe(['Unresolved (1)', 'Resolved (1)', 'All (2)'])
        ->and(inboxSitesTestTexts($xpath, '//select[@id="hc-where"]/option'))->toBe(['Anywhere (1)', 'Front end (1)', 'Control panel (0)'])
        ->and(inboxSitesTestTexts($xpath, '//tr[@data-hc-row]//a[@data-hc-row-link]'))->toHaveCount(1)
        ->and($html)->toContain('WebOtherException')
        ->and($html)->not->toContain('WebPrimaryException')
        ->and(inboxSitesTestTexts($xpath, '//*[@data-hc-site-note]'))->toBe(['Console, queue and log errors are only listed under All sites. Each row’s counts cover every site, not only this one.'])
        ->and($xpath->query('//form[@id="hc-filters"]//input[@type="hidden"][@name="onSite"][@value="' . $this->other->handle . '"]')->length)->toBe(1)
        ->and($xpath->query('//form[@id="hc-bulk-form"]//input[@type="hidden"][@name="onSite"][@value="' . $this->other->handle . '"]')->length)->toBe(1);
});

it('lists console, queue and log errors only under All sites', function() {
    inboxSitesTestSeed($this->primary->handle, $this->other->handle);
    $this->actingAs(UserFactory::factory()->admin(true)->create());

    $primary = $this->get('admin/hiccup?onSite=' . $this->primary->handle)->assertOk()->content;
    $all = $this->get('admin/hiccup')->assertOk()->content;

    expect($primary)->toContain('WebPrimaryException')
        ->and($primary)->not->toContain('QueueSitelessException')
        ->and($all)->toContain('QueueSitelessException')
        ->and(Hiccup::getInstance()->getInbox()->getTabCounts($this->primary->handle))->toBe(['unresolved' => 1, 'snoozed' => 0, 'resolved' => 0, 'all' => 1]);
});

it('carries the site in the tabs, quick filters, sort menu, paging, crumbs and site menu', function() {
    for ($i = 0; $i < 26; $i++) {
        inboxSitesTestError('PagedOtherException', $this->other->handle);
    }

    $this->actingAs(UserFactory::factory()->admin(true)->create());
    $handle = $this->other->handle;
    $html = $this->get("admin/hiccup/unresolved?onSite=$handle&search=Paged")->assertOk()->content;
    $xpath = inboxSitesTestXpath($html);
    $hrefs = fn(string $query) => array_map(fn(DOMNode $node) => html_entity_decode((string)$node->nodeValue), iterator_to_array($xpath->query($query)));

    $tabs = $hrefs('//a[starts-with(@id, "tab-")]/@href');
    $chips = $hrefs('//a[@data-hc-quick-chip]/@href');
    $sorts = $hrefs('//*[@id="hc-sort-menu"]//a/@href');
    $paging = $hrefs('//nav[contains(@class, "flex")]//a/@href');
    $crumb = $hrefs('//ul[@id="crumb-list"]/li[2]/a/@href');
    $siteItems = $hrefs('//*[@id="site-crumb-menu"]//a/@href');

    expect($tabs)->toHaveCount(4)
        ->and($chips)->not->toBe([])
        ->and($sorts)->toHaveCount(4)
        ->and($paging)->toHaveCount(1);

    foreach ([...$tabs, ...$chips, ...$sorts, ...$paging, ...$crumb] as $href) {
        expect($href)->toContain("onSite=$handle");
    }

    // Each site item keeps the search and swaps the site; All sites drops it.
    expect($siteItems[0])->not->toContain('onSite=')
        ->and($siteItems[0])->toContain('search=Paged');

    foreach (array_slice($siteItems, 1) as $href) {
        expect($href)->toMatch('/onSite=\w+/')
            ->and($href)->toContain('search=Paged')
            ->and($href)->not->toContain('page=');
    }
});

// Without the stored return link (a new tab, a shared URL, no session
// storage), the error page's links back to the inbox only know the site from
// the onSite param the row link carries.
it('keeps the chosen site on the error page\'s links back to the inbox when the page URL carries it', function() {
    $ids = inboxSitesTestSeed($this->primary->handle, $this->other->handle);
    $this->actingAs(UserFactory::factory()->admin(true)->create());
    $handle = $this->other->handle;
    $href = fn(DOMXPath $xpath, string $query) => html_entity_decode((string)$xpath->query($query)->item(0)?->nodeValue);
    $errorPage = fn(string $query) => inboxSitesTestXpath($this->get('admin/hiccup/errors/' . $ids['resolvedOther'] . $query)->assertOk()->content);

    $inbox = inboxSitesTestXpath($this->get("admin/hiccup?onSite=$handle")->assertOk()->content);
    $all = inboxSitesTestXpath($this->get('admin/hiccup')->assertOk()->content);

    expect($href($inbox, '//tr[@data-hc-row]//a[@data-hc-row-link]/@href'))->toContain("onSite=$handle")
        ->and($href($all, '//tr[@data-hc-row]//a[@data-hc-row-link]/@href'))->not->toContain('onSite=');

    $chosen = $errorPage("?onSite=$handle");

    expect($href($chosen, '//*[@id="hc-crumb-inbox"]/@href'))->toContain("onSite=$handle")
        ->and($href($chosen, '//*[@id="hc-crumb-status"]/@href'))->toContain("onSite=$handle")
        ->and($href($chosen, '//a[@data-hc-inbox-link]/@href'))->toContain("onSite=$handle");

    foreach (['', '?onSite=nowhere'] as $query) {
        $page = $errorPage($query);

        foreach (['//*[@id="hc-crumb-inbox"]/@href', '//*[@id="hc-crumb-status"]/@href', '//a[@data-hc-inbox-link]/@href'] as $link) {
            expect($href($page, $link))->toContain('/hiccup')
                ->not->toContain('onSite=');
        }
    }
});

it('counts the Raised in choices on the chosen site, kept apart from the counts for every site', function() {
    inboxSitesTestError('PluginPrimaryException', $this->primary->handle, ['plugin' => 'commerce']);
    inboxSitesTestError('PluginOtherException', $this->other->handle, ['plugin' => 'formie']);
    inboxSitesTestError('SiteCodeOtherException', $this->other->handle);
    // A fresh service, since the plugin's own keeps the facets an earlier test read in the same request.
    $inbox = new Inbox();

    expect($inbox->getSitePluginFacets('unresolved', $this->other->handle))->toEqualCanonicalizing(['formie' => 1, '_site' => 1])
        ->and($inbox->getPluginFacets('unresolved'))->toEqualCanonicalizing(['commerce' => 1, 'formie' => 1, '_site' => 1])
        ->and($inbox->getSitePluginFacets('unresolved', null))->toBe($inbox->getPluginFacets('unresolved'))
        ->and($inbox->getSitePluginFacets('unresolved', $this->primary->handle))->toBe(['commerce' => 1]);

    $this->actingAs(UserFactory::factory()->admin(true)->create());
    $xpath = inboxSitesTestXpath($this->get('admin/hiccup?onSite=' . $this->other->handle)->assertOk()->content);

    expect(inboxSitesTestTexts($xpath, '//select[@id="hc-plugin"]/option'))->toHaveCount(3)
        ->and(inboxSitesTestTexts($xpath, '//select[@id="hc-plugin"]/option')[0])->toBe('Everywhere (2)')
        ->and($xpath->query('//select[@id="hc-plugin"]/option[@value="commerce"]')->length)->toBe(0)
        ->and($xpath->query('//select[@id="hc-plugin"]/option[@value="formie"]')->length)->toBe(1);
});

it('limits a select-all bulk action to the chosen site', function() {
    $ids = inboxSitesTestSeed($this->primary->handle, $this->other->handle);
    $inbox = Hiccup::getInstance()->getInbox();
    $this->actingAs(UserFactory::factory()->admin(true)->create());

    $this->postJson('actions/hiccup/errors/bulk', ['bulkAction' => 'resolve', 'all' => 1, 'tab' => 'unresolved', 'onSite' => $this->other->handle])
        ->assertOk()
        ->assertJson(['success' => true, 'changed' => 1]);

    expect($inbox->getError($ids['webOther'])['status'])->toBe(Status::RESOLVED)
        ->and($inbox->getError($ids['webPrimary'])['status'])->toBe(Status::UNRESOLVED)
        ->and($inbox->getError($ids['queue'])['status'])->toBe(Status::UNRESOLVED);
});

it('ignores an unknown site, listing every error', function() {
    inboxSitesTestSeed($this->primary->handle, $this->other->handle);
    $this->actingAs(UserFactory::factory()->admin(true)->create());

    $html = $this->get('admin/hiccup?onSite=nowhere')->assertOk()->content;

    expect($html)->toContain('QueueSitelessException')
        ->and(inboxSitesTestTexts(inboxSitesTestXpath($html), '//ul[@id="crumb-list"]/li/a[contains(@class, "crumb-link")]'))->toBe(['All sites', 'Hiccup', 'Unresolved']);
});

it('shows no site crumb and ignores the site param on a single-site install', function() {
    inboxSitesTestSeed($this->primary->handle, $this->other->handle);
    $this->actingAs(UserFactory::factory()->admin(true)->create());

    // Only the primary site is left in the service's memo; afterEach reloads them.
    $sites = Craft::$app->getSites();
    $only = [$this->primary->id => $this->primary];
    (fn() => [$this->_allSitesById = $only, $this->_enabledSitesById = $only])->call($sites);
    expect(Craft::$app->getSites()->getAllSites())->toHaveCount(1);

    $html = $this->get('admin/hiccup?onSite=' . $this->other->handle)->assertOk()->content;
    $xpath = inboxSitesTestXpath($html);

    expect($xpath->query('//*[@id="site-crumb"]')->length)->toBe(0)
        ->and(inboxSitesTestTexts($xpath, '//ul[@id="crumb-list"]/li/a[contains(@class, "crumb-link")]'))->toBe(['Hiccup', 'Unresolved'])
        ->and($html)->toContain('QueueSitelessException')
        ->and($html)->not->toContain('onSite=');
});
