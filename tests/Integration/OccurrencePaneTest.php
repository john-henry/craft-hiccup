<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

use craft\enums\CmsEdition;
use craft\helpers\Db;
use craft\helpers\Json;
use craft\services\UserPermissions;
use craft\web\View;
use johnhenry\hiccup\controllers\ErrorsController;
use johnhenry\hiccup\Hiccup;
use johnhenry\hiccup\records\ErrorTagRecord;
use yii\caching\ArrayCache;
use yii\web\NotFoundHttpException;

// The error and occurrence helpers are in tests/helpers/occurrences.php.

beforeEach(function() {
    $cache = Craft::$app->getCache();
    expect($cache)->toBeInstanceOf(ArrayCache::class);
    $cache->flush();

    $this->originalEdition = Craft::$app->edition;
    Craft::$app->edition = CmsEdition::Pro;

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
});

afterEach(function() {
    Craft::$app->set('userPermissions', $this->originalPermissions);
    Craft::$app->edition = $this->originalEdition;
});

/**
 * Stores an occurrence with the given tags, on top of the `source` tag.
 *
 * @param int $errorId The error id.
 * @param int $minutesAgo How long ago it happened.
 * @param array<string, string[]> $tags Tag values by key.
 * @param array<string, mixed> $attributes Column overrides.
 * @return int The occurrence id.
 */
function occurrencePaneTestTagged(int $errorId, int $minutesAgo, array $tags, array $attributes = []): int
{
    return occurrencesTestOccurrence($errorId, $minutesAgo, ['tags' => Json::encode(['source' => ['web'], ...$tags]), ...$attributes]);
}

/**
 * Counts a tag value on an error, as capture does.
 *
 * @param int $errorId The error id.
 * @param string $key The tag key.
 * @param string $value The tag value.
 * @param int $count The count.
 * @return void
 */
function occurrencePaneTestTagCount(int $errorId, string $key, string $value, int $count): void
{
    Db::insert(ErrorTagRecord::tableName(), ['errorId' => $errorId, 'tagKey' => $key, 'tagValue' => $value, 'count' => $count]);
}

/**
 * Returns the pane heading of an error page or pane.
 *
 * @param string $html The page or pane.
 * @return string
 */
function occurrencePaneTestHeading(string $html): string
{
    return occurrencesTestXpath($html, '//h2[@id="hc-occurrence-heading"]')[0] ?? '';
}

/**
 * Returns the line under the pane heading that says what the occurrences shown cover, or null when there is none.
 *
 * @param string $html The page or pane.
 * @return string|null
 */
function occurrencePaneTestScope(string $html): ?string
{
    return occurrencesTestXpath($html, '//*[@data-hc-occurrence-scope]')[0] ?? null;
}

/**
 * Returns the filter chip's text and accessible name, or an empty array when there is no chip.
 *
 * @param string $html The page or pane.
 * @return string[]
 */
function occurrencePaneTestChip(string $html): array
{
    return occurrencesTestXpath($html, '//section[@id="hc-occurrence"]//a[@data-hc-occurrence-clear]');
}

/**
 * Returns the Show menu items' filter values, marking the selected one with a leading `*`.
 *
 * @param string $html The page or pane.
 * @return string[]
 */
function occurrencePaneTestShow(string $html): array
{
    return array_map(
        fn(?string $class, ?string $value) => (str_contains((string)$class, 'sel') ? '*' : '') . $value,
        occurrencesTestAttr($html, '//a[@data-hc-occurrence-show]', 'class'),
        occurrencesTestAttr($html, '//a[@data-hc-occurrence-show]', 'data-hc-occurrence-show'),
    );
}

/**
 * Returns the `occurrences` parameter of a link, decoded.
 *
 * @param string $href The link.
 * @return string|null
 */
function occurrencePaneTestFilterOf(string $href): ?string
{
    parse_str((string)parse_url(html_entity_decode($href), PHP_URL_QUERY), $query);

    return $query['occurrences'] ?? null;
}

it('filters kept occurrences by an empty tag value and names the filter (empty)', function() {
    $id = occurrencesTestError();
    $empty = occurrencePaneTestTagged($id, 20, ['vendor' => ['']]);
    occurrencePaneTestTagged($id, 10, ['vendor' => ['acme']]);
    occurrencePaneTestTagCount($id, 'vendor', '', 1);
    occurrencePaneTestTagCount($id, 'vendor', 'acme', 1);

    $this->actingAs(occurrencesTestViewer());
    $html = $this->get('admin/hiccup/errors/' . $id . '?occurrences=' . rawurlencode('tag:vendor='))->assertOk()->content;

    expect(occurrencesTestAttr($html, '//*[@data-hc-breakdown="vendor"]//a[@aria-current="true"]', 'data-hc-filter-value'))->toBe(['tag:vendor='])
        ->and(occurrencesTestAttr($html, '//section[@id="hc-occurrence"]', 'data-occurrence-id'))->toBe([(string)$empty])
        ->and(implode(' ', occurrencePaneTestChip($html)))->toContain('(empty)');
});

it('filters kept occurrences by any tag value', function() {
    $id = occurrencesTestError();
    $spokeOld = occurrencePaneTestTagged($id, 30, ['site' => ['spoke']]);
    occurrencePaneTestTagged($id, 20, ['site' => ['hub']]);
    $spokeNew = occurrencePaneTestTagged($id, 10, ['site' => ['spoke']]);
    occurrencePaneTestTagCount($id, 'site', 'spoke', 2);

    expect(array_column(Hiccup::getInstance()->getInbox()->getOccurrences($id, ['tag' => ['site', 'spoke']]), 'id'))->toBe([$spokeNew, $spokeOld]);

    $this->actingAs(occurrencesTestViewer());
    $html = $this->get('admin/hiccup/errors/' . $id . '?occurrences=' . rawurlencode('tag:site=spoke'))->assertOk()->content;
    $older = occurrencesTestAttr($html, '//*[@data-hc-occurrence-nav="older"]', 'href')[0];

    expect(occurrencePaneTestHeading($html))->toBe('Occurrence 1 of 2')
        ->and(occurrencePaneTestScope($html))->toBe('Showing 2 of 3 occurrences, on spoke')
        ->and($older)->toContain('occurrence=' . $spokeOld)
        ->and(occurrencePaneTestFilterOf($older))->toBe('tag:site=spoke')
        ->and(occurrencesTestAttr($html, '//select[@name="occurrences"]/option[@selected]', 'value'))->toBe(['all'])
        ->and(occurrencePaneTestShow($html))->toBe(['all', 'signed-in', 'anonymous', 'people', 'bots'])
        ->and(occurrencesTestXpath($html, '//button[@id="hc-occurrence-show"]'))->toBe(['Filtered'])
        ->and(occurrencePaneTestChip($html))->toBe(['Clear filter: On spoke']);
});

it('states the tag total when it is more than the kept occurrences', function() {
    $id = occurrencesTestError(['count' => 40]);
    occurrencePaneTestTagged($id, 10, ['site' => ['spoke']]);
    occurrencePaneTestTagCount($id, 'site', 'spoke', 25);
    $this->actingAs(occurrencesTestViewer());

    $html = $this->get('admin/hiccup/errors/' . $id . '?occurrences=' . rawurlencode('tag:site=spoke'))->assertOk()->content;

    expect(occurrencePaneTestHeading($html))->toBe('Occurrence 1 of 1')
        ->and(occurrencePaneTestScope($html))->toBe('Showing 25 of 40 occurrences, on spoke. The newest is kept.')
        ->and(Hiccup::getInstance()->getInbox()->getFilterTotal($id, ['tag' => ['site', 'spoke']]))->toBe(25)
        ->and(Hiccup::getInstance()->getInbox()->getFilterTotal($id, ['tag' => ['site', 'folded']]))->toBeNull();
});

it('splits a tag filter on the first equals sign', function() {
    $value = 'Café / a=b c';
    $id = occurrencesTestError();
    $older = occurrencePaneTestTagged($id, 20, ['action' => [$value]]);
    occurrencePaneTestTagged($id, 15, ['action' => ['a']]);
    occurrencePaneTestTagged($id, 10, ['action' => [$value]]);
    $this->actingAs(occurrencesTestViewer());

    $html = $this->get('admin/hiccup/errors/' . $id . '?occurrences=' . rawurlencode('tag:action=' . $value))->assertOk()->content;
    $link = occurrencesTestAttr($html, '//*[@data-hc-occurrence-nav="older"]', 'href')[0];

    expect(occurrencePaneTestHeading($html))->toBe('Occurrence 1 of 2')
        ->and(occurrencePaneTestChip($html))->toBe(['Clear filter: On ' . $value])
        ->and($link)->toContain('occurrence=' . $older)
        ->and(occurrencePaneTestFilterOf($link))->toBe('tag:action=' . $value)
        ->and($html)->toContain('templates/occurrence-10.twig');
});

it('ignores the (other) bucket as a filter', function() {
    $id = occurrencesTestError();
    occurrencePaneTestTagged($id, 30, ['site' => ['(other)']]);
    occurrencePaneTestTagged($id, 20, ['site' => ['hub']]);
    occurrencePaneTestTagged($id, 10, ['site' => ['hub']]);
    $this->actingAs(occurrencesTestViewer());

    $html = $this->get('admin/hiccup/errors/' . $id . '?occurrences=' . rawurlencode('tag:site=(other)'))->assertOk()->content;

    expect(occurrencePaneTestHeading($html))->toBe('Occurrence 1 of 3')
        ->and(occurrencePaneTestScope($html))->toBeNull()
        ->and(occurrencePaneTestChip($html))->toBe([]);
});

it('ignores a tag value longer than a stored tag value can be', function() {
    $id = occurrencesTestError();
    occurrencePaneTestTagged($id, 30, ['site' => ['hub']]);
    occurrencePaneTestTagged($id, 20, ['site' => ['hub']]);
    occurrencePaneTestTagged($id, 10, ['site' => ['hub']]);
    $this->actingAs(occurrencesTestViewer());

    $html = $this->get('admin/hiccup/errors/' . $id . '?occurrences=' . rawurlencode('tag:site=' . str_repeat('x', 101)))->assertOk()->content;

    expect(occurrencePaneTestHeading($html))->toBe('Occurrence 1 of 3');
});

it('filters by user id', function() {
    $member = occurrencesTestUser();
    $member->fullName = 'Siobhán Murphy';
    expect(Craft::$app->getElements()->saveElement($member))->toBeTrue();

    $id = occurrencesTestError();
    occurrencesTestOccurrence($id, 30);
    $mine = occurrencesTestOccurrence($id, 20, ['userId' => $member->id]);
    occurrencesTestOccurrence($id, 10);
    Db::insert('{{%hiccup_error_users}}', [
        'errorId' => $id,
        'userId' => $member->id,
        'count' => 4,
        'firstSeen' => Db::prepareDateForDb(new DateTime()),
        'lastSeen' => Db::prepareDateForDb(new DateTime()),
        'lastMethod' => 'GET',
    ]);
    $url = 'admin/hiccup/errors/' . $id . '?occurrences=user:' . $member->id;

    $this->actingAs(occurrencesTestViewer([ErrorsController::PERMISSION_VIEW_USERS]));
    $with = $this->get($url)->assertOk()->content;

    $this->actingAs(occurrencesTestViewer());
    $without = $this->get($url)->assertOk()->content;

    expect(occurrencePaneTestHeading($with))->toBe('Occurrence 1 of 1')
        ->and(occurrencePaneTestScope($with))->toBe('Showing 4 of 4 occurrences, from Siobhán Murphy. The newest is kept.')
        ->and($with)->toContain('templates/occurrence-20.twig')
        ->and(occurrencePaneTestChip($with))->toBe(['Clear filter: Signed in as Siobhán Murphy'])
        ->and(occurrencesTestXpath($with, '//button[@id="hc-occurrence-show"]'))->toBe(['Filtered'])
        ->and(occurrencesTestXpath($without, '//button[@id="hc-occurrence-show"]'))->toBe(['All visitors'])
        ->and(array_column(Hiccup::getInstance()->getInbox()->getOccurrences($id, ['userId' => (int)$member->id]), 'id'))->toBe([$mine])
        ->and(occurrencePaneTestHeading($without))->toBe('Occurrence 1 of 3')
        ->and(occurrencePaneTestChip($without))->toBe([])
        ->and($without)->not->toContain('Siobhán');
});

it('states the kept and total counts when occurrences were trimmed', function() {
    $id = occurrencesTestError(['count' => 300]);

    foreach (range(1, 50) as $minutesAgo) {
        occurrencesTestOccurrence($id, $minutesAgo);
    }

    $this->actingAs(occurrencesTestViewer());
    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;

    expect(occurrencePaneTestHeading($html))->toBe('Occurrence 1 of 50')
        ->and(occurrencePaneTestScope($html))->toBe('The newest 50 of 300 occurrences are kept.')
        ->and(occurrencePaneTestChip($html))->toBe([]);
});

it('marks the Show choice in the menu and on the chip, and words the scope for each built-in filter', function(string $filter, string $chip, string $words, int $kept) {
    $id = occurrencesTestError(['count' => 3, 'anonymousCount' => 2]);
    $member = occurrencesTestUser();
    occurrencesTestOccurrence($id, 30, ['visitor' => 'bot']);
    occurrencesTestOccurrence($id, 20, ['userId' => $member->id, 'visitor' => 'user']);
    occurrencesTestOccurrence($id, 10, ['visitor' => 'likely-human']);
    $this->actingAs(occurrencesTestViewer());

    $html = $this->get('admin/hiccup/errors/' . $id . '?occurrences=' . $filter)->assertOk()->content;
    $shown = array_map(fn(string $value) => $value === $filter ? '*' . $value : $value, ['all', 'signed-in', 'anonymous', 'people', 'bots']);

    expect(occurrencePaneTestHeading($html))->toBe('Occurrence 1 of ' . $kept)
        ->and(occurrencePaneTestScope($html))->toStartWith('Showing ')
        ->and(occurrencePaneTestScope($html))->toContain('occurrences, ' . $words)
        ->and(occurrencePaneTestShow($html))->toBe($shown)
        ->and(occurrencesTestXpath($html, '//button[@id="hc-occurrence-show"]'))->toBe([$chip])
        ->and(occurrencesTestAttr($html, '//select[@name="occurrences"]/option[@selected]', 'value'))->toBe([$filter])
        ->and(occurrencePaneTestChip($html))->toBe(['Clear filter: ' . $chip]);
})->with([
    ['people', 'People', 'from people', 2],
    ['bots', 'Bots', 'from bots', 1],
    ['signed-in', 'Signed in', 'from signed-in users', 1],
    ['anonymous', 'Anonymous', 'from anonymous web visitors', 2],
]);

it('heads the pane "The only occurrence" for an error that happened once, with no steps, Show menu, chip or scope, and drops a filter in the URL', function() {
    $id = occurrencesTestError(['count' => 1, 'anonymousCount' => 1]);
    occurrencePaneTestTagged($id, 10, ['site' => ['spoke']]);
    $this->actingAs(occurrencesTestViewer());

    $html = $this->get('admin/hiccup/errors/' . $id . '?occurrences=' . rawurlencode('tag:site=spoke'))->assertOk()->content;
    $json = Json::decode($this->http('get', 'actions/hiccup/errors/occurrence?id=' . $id . '&occurrences=bots')
        ->addHeader('Accept', 'application/json')
        ->send()
        ->assertOk()
        ->content);

    foreach ([$html, $json['html']] as $pane) {
        expect(occurrencePaneTestHeading($pane))->toBe('The only occurrence')
            ->and(occurrencesTestXpath($pane, '//*[@data-hc-occurrence-nav]'))->toBe([])
            ->and(occurrencesTestXpath($pane, '//*[@id="hc-occurrence-show"]'))->toBe([])
            ->and(occurrencesTestXpath($pane, '//select[@name="occurrences"]'))->toBe([])
            ->and(occurrencePaneTestChip($pane))->toBe([])
            ->and(occurrencePaneTestScope($pane))->toBeNull()
            ->and(occurrencesTestAttr($pane, '//button[contains(@class, "hc-occurrence-link")]', 'data-hc-copy-text')[0])->not->toContain('occurrences=');
    }

    expect(occurrencePaneTestFilterOf($json['url']))->toBeNull();
});

it('says the occurrence details are no longer kept once every row has aged out, and heads a once-only error "The only occurrence" all the same', function(int $count, string $heading, string $trace) {
    $id = occurrencesTestError(['count' => $count]);
    $this->actingAs(occurrencesTestViewer());

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;

    expect(occurrencePaneTestHeading($html))->toBe($heading)
        ->and(occurrencesTestXpath($html, '//*[@data-hc-occurrence-aged]'))->toBe(['Occurrence details are no longer kept.'])
        ->and(occurrencesTestXpath($html, '//h3[@id="hc-trace-heading"]'))->toBe([$trace]);
})->with([
    'happened once' => [1, 'The only occurrence', 'Stack trace'],
    'happened often' => [7, 'Occurrences', 'Stack trace, latest occurrence'],
]);

it('leaves out Newer at the newest and Older at the oldest rather than showing them disabled, and the step bar when there is nowhere to go', function() {
    $id = occurrencesTestError();
    $oldest = occurrencesTestOccurrence($id, 30);
    occurrencesTestOccurrence($id, 20);
    occurrencesTestOccurrence($id, 10);
    $single = occurrencesTestError(['count' => 5]);
    occurrencesTestOccurrence($single, 10);
    $this->actingAs(occurrencesTestViewer());

    $newestPage = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;
    $oldestPage = $this->get('admin/hiccup/errors/' . $id . '?occurrence=' . $oldest)->assertOk()->content;
    $singlePage = $this->get('admin/hiccup/errors/' . $single)->assertOk()->content;

    expect(occurrencesTestAttr($newestPage, '//*[@data-hc-occurrence-nav]', 'data-hc-occurrence-nav'))->toBe(['older'])
        ->and(occurrencesTestAttr($oldestPage, '//*[@data-hc-occurrence-nav]', 'data-hc-occurrence-nav'))->toBe(['newer'])
        ->and(occurrencesTestXpath($newestPage . $oldestPage, '//*[@aria-disabled]'))->toBe([])
        ->and(occurrencePaneTestHeading($singlePage))->toBe('Occurrence 1 of 1')
        ->and(occurrencesTestXpath($singlePage, '//nav[contains(@class, "hc-occurrence-steps")]'))->toBe([])
        ->and(occurrencesTestXpath($singlePage, '//*[@id="hc-occurrence-show"]'))->toHaveCount(1);
});

it('shows the newest with a notice when the requested occurrence is no longer kept', function() {
    $id = occurrencesTestError();
    occurrencesTestOccurrence($id, 30);
    occurrencesTestOccurrence($id, 10);
    $this->actingAs(occurrencesTestViewer());

    $html = $this->get('admin/hiccup/errors/' . $id . '?occurrence=999999999')->assertOk()->content;

    expect(occurrencesTestXpath($html, '//*[@data-hc-occurrence-missing]'))->toBe(['That occurrence is no longer kept. Showing the newest.'])
        ->and(occurrencePaneTestHeading($html))->toBe('Occurrence 1 of 2')
        ->and(occurrencePaneTestScope($html))->toBe('The newest 2 of 3 occurrences are kept.')
        ->and($html)->toContain('templates/occurrence-10.twig');
});

it('gives a shared link one notice that says nothing is kept when every occurrence of the error was trimmed', function() {
    $id = occurrencesTestError();
    $this->actingAs(occurrencesTestViewer());

    $html = $this->get('admin/hiccup/errors/' . $id . '?occurrence=999999999')->assertOk()->content;
    $json = Json::decode($this->http('get', 'actions/hiccup/errors/occurrence?id=' . $id . '&occurrence=999999999')
        ->addHeader('Accept', 'application/json')
        ->send()
        ->assertOk()
        ->content);
    $notice = 'That occurrence is no longer kept, and neither is any other occurrence of this error. The trace and environment below are the ones stored with its latest occurrence.';

    expect(occurrencesTestXpath($html, '//*[@data-hc-occurrence-missing]'))->toBe([$notice])
        ->and(occurrencesTestXpath($html, '//*[@data-hc-occurrence-aged]'))->toBe([])
        ->and($html)->not->toContain('Showing the newest')
        ->and(occurrencesTestXpath($html, '//*[@data-hc-occurrence-nav]'))->toBe([])
        ->and($html)->toContain('templates/latest.twig')
        ->and(occurrencesTestXpath($json['html'], '//*[@data-hc-occurrence-missing]'))->toBe([$notice]);
});

it('gives a shared link to a trimmed occurrence the newest kept one when one is kept', function() {
    $id = occurrencesTestError();
    $kept = occurrencesTestOccurrence($id, 10);
    $this->actingAs(occurrencesTestViewer());

    $html = $this->get('admin/hiccup/errors/' . $id . '?occurrence=999999999')->assertOk()->content;

    expect(occurrencesTestXpath($html, '//*[@data-hc-occurrence-missing]'))->toBe(['That occurrence is no longer kept. Showing the newest.'])
        ->and(occurrencesTestAttr($html, '//section[@id="hc-occurrence"]', 'data-occurrence-id'))->toBe([(string)$kept])
        ->and(occurrencesTestXpath($html, '//*[@data-hc-occurrence-aged]'))->toBe([]);
});

it('says how many occurrences a filter matches when none of them is kept, with no other occurrence\'s trace or environment', function(string $filter, string $expected) {
    $member = occurrencesTestUser();
    $id = occurrencesTestError(['count' => 9, 'userCount' => 1, 'signedInCount' => 4]);
    occurrencesTestOccurrence($id, 10);
    occurrencePaneTestTagCount($id, 'path', '/gone', 4);
    Db::insert('{{%hiccup_error_users}}', [
        'errorId' => $id,
        'userId' => $member->id,
        'count' => 4,
        'firstSeen' => Db::prepareDateForDb(new DateTime()),
        'lastSeen' => Db::prepareDateForDb(new DateTime()),
        'lastMethod' => 'GET',
    ]);
    $filter = str_replace('{user}', (string)$member->id, $filter);

    $this->actingAs(occurrencesTestViewer([ErrorsController::PERMISSION_VIEW_USERS]));
    $html = $this->get('admin/hiccup/errors/' . $id . '?occurrences=' . rawurlencode($filter))->assertOk()->content;
    $json = Json::decode($this->http('get', 'actions/hiccup/errors/occurrence?id=' . $id . '&occurrences=' . rawurlencode($filter))
        ->addHeader('Accept', 'application/json')
        ->send()
        ->assertOk()
        ->content);
    $latest = occurrencesTestAttr($html, '//*[@data-hc-occurrence-empty]/a[@data-hc-occurrence-latest]', 'href');

    expect(occurrencesTestXpath($html, '//*[@data-hc-occurrence-empty]'))->toBe([$expected . ' Show the latest occurrence'])
        ->and($latest)->toHaveCount(1)
        ->and(occurrencePaneTestFilterOf((string)($latest[0] ?? '')))->toBeNull()
        ->and(occurrencePaneTestScope($html))->toBeNull()
        ->and(occurrencesTestXpath($html, '//h3[@id="hc-trace-heading"]'))->toBe([])
        ->and($html)->not->toContain('templates/latest.twig')
        ->and($html)->not->toContain('templates/occurrence-10.twig')
        ->and(occurrencesTestXpath($html, '//*[@data-hc-occurrence-aged]'))->toBe([])
        ->and($json['announce'])->toBe($expected)
        ->and(occurrencesTestXpath($json['html'], '//*[@data-hc-occurrence-empty]'))->toBe([$expected . ' Show the latest occurrence']);
})->with([
    'a pruned user' => ['user:{user}', '4 occurrences match. Their details are no longer kept.'],
    'a pruned page' => ['path:/gone', '4 occurrences match. Their details are no longer kept.'],
    'a filter nothing ever matched' => ['bots', 'No occurrences match this filter.'],
]);

it('keeps a shared link\'s user filter when the occurrence and the user\'s details are gone, and says the user\'s occurrences are no longer kept', function(bool $stub, array $expected) {
    $member = occurrencesTestUser();
    $id = occurrencesTestError(['count' => 9, 'userCount' => 1, 'signedInCount' => 4]);
    $kept = occurrencesTestOccurrence($id, 10);

    if ($stub) {
        Db::insert('{{%hiccup_error_users}}', [
            'errorId' => $id,
            'userId' => $member->id,
            'count' => 4,
            'firstSeen' => Db::prepareDateForDb(new DateTime('-200 days')),
        ]);
    }

    $this->actingAs(occurrencesTestViewer([ErrorsController::PERMISSION_VIEW_USERS]));
    $html = $this->get('admin/hiccup/errors/' . $id . '?occurrence=999999999&occurrences=' . rawurlencode('user:' . $member->id))->assertOk()->content;

    expect([
        'empty' => occurrencesTestXpath($html, '//*[@data-hc-occurrence-empty]'),
        'missing' => occurrencesTestXpath($html, '//*[@data-hc-occurrence-missing]'),
        'shown' => occurrencesTestAttr($html, '//section[@id="hc-occurrence"]', 'data-occurrence-id'),
    ])->toBe([
        'empty' => $expected['empty'],
        'missing' => $expected['missing'],
        'shown' => $expected['shown'] ? [(string)$kept] : [null],
    ]);
})->with([
    'the user is a stub' => [true, ['empty' => ['4 occurrences match. Their details are no longer kept. Show the latest occurrence'], 'missing' => [], 'shown' => false]],
    'the user was never recorded' => [false, ['empty' => [], 'missing' => ['That occurrence is no longer kept. Showing the newest.'], 'shown' => true]],
]);

it('counts the kept occurrences for each user and tag value in one read, with an untagged path counted from its URL', function() {
    $member = occurrencesTestUser();
    $id = occurrencesTestError(['count' => 20]);
    occurrencePaneTestTagged($id, 30, ['path' => ['/a'], 'browser' => ['Firefox']], ['userId' => $member->id]);
    occurrencePaneTestTagged($id, 20, ['path' => ['/a'], 'browser' => ['Chrome']]);
    occurrencesTestOccurrence($id, 10, ['tags' => Json::encode(['source' => ['web']]), 'url' => 'https://example.test/b?x=1']);
    $other = occurrencesTestError();
    occurrencePaneTestTagged($other, 10, ['path' => ['/a']]);

    $kept = Hiccup::getInstance()->getInbox()->getKeptCounts($id);

    expect($kept['total'])->toBe(3)
        ->and($kept['users'])->toBe([(int)$member->id => 1])
        ->and($kept['tags']['path'])->toEqual(['/a' => 2, '/b' => 1])
        ->and($kept['tags']['browser'])->toEqual(['Firefox' => 1, 'Chrome' => 1])
        ->and(Hiccup::getInstance()->getInbox()->getKeptCounts(999999999))->toBe(['total' => 0, 'users' => [], 'tags' => []]);
});

it('reads the all-time total for each built-in filter from the counters', function() {
    $inbox = Hiccup::getInstance()->getInbox();
    $split = occurrencesTestError(['count' => 10, 'signedInCount' => 3, 'anonymousCount' => 7]);
    occurrencePaneTestTagCount($split, 'visitor', 'likely-human', 6);
    occurrencePaneTestTagCount($split, 'visitor', 'possible-bot', 4);
    $console = occurrencesTestError(['source' => 'console', 'count' => 5, 'anonymousCount' => 0]);

    expect($inbox->getFilterTotal($split, []))->toBe(10)
        ->and($inbox->getFilterTotal($split, ['who' => 'signed-in']))->toBe(3)
        ->and($inbox->getFilterTotal($split, ['who' => 'anonymous']))->toBe(7)
        ->and($inbox->getFilterTotal($split, ['who' => 'people']))->toBe(6)
        ->and($inbox->getFilterTotal($split, ['who' => 'bots']))->toBe(4)
        ->and($inbox->getFilterTotal($console, ['who' => 'people']))->toBeNull()
        ->and($inbox->getFilterTotal($console, ['who' => 'bots']))->toBeNull()
        ->and($inbox->getFilterTotal(999999999, []))->toBeNull();
});

it('answers 400 to an error ID that is not a positive integer', function(string $query) {
    occurrencesTestOccurrence(occurrencesTestError(), 10);
    $this->actingAs(occurrencesTestViewer());

    $response = $this->http('get', 'actions/hiccup/errors/occurrence?' . $query)
        ->addHeader('Accept', 'application/json')
        ->send();

    expect($response->getStatusCode())->toBe(400)
        ->and(Json::decode($response->content))->toBe(['success' => false, 'error' => 'Invalid error ID.']);
})->with([
    'array' => ['id[]=x'],
    'word' => ['id=abc'],
    'zero' => ['id=0'],
    'negative' => ['id=-1'],
]);

it('still refuses an occurrence that belongs to another error', function() {
    $id = occurrencesTestError();
    occurrencesTestOccurrence($id, 10);
    $foreign = occurrencesTestOccurrence(occurrencesTestError(), 5);
    $this->actingAs(occurrencesTestViewer());

    expect(fn() => $this->get('admin/hiccup/errors/' . $id . '?occurrence=' . $foreign))->toThrow(NotFoundHttpException::class);

    $response = $this->http('get', 'actions/hiccup/errors/occurrence?id=' . $id . '&occurrence=' . $foreign)
        ->addHeader('Accept', 'application/json')
        ->send();

    expect($response->getStatusCode())->toBe(404)
        ->and(Json::decode($response->content)['success'])->toBeFalse();
});

it('returns the pane as JSON for the requested occurrence', function() {
    $id = occurrencesTestError();
    occurrencesTestOccurrence($id, 30);
    $middle = occurrencesTestOccurrence($id, 20);
    occurrencesTestOccurrence($id, 10);
    $this->actingAs(occurrencesTestViewer());

    $json = Json::decode($this->http('get', 'actions/hiccup/errors/occurrence?id=' . $id . '&occurrence=' . $middle . '&occurrences=anonymous')
        ->addHeader('Accept', 'application/json')
        ->send()
        ->assertOk()
        ->content);
    $page = $this->get('admin/hiccup/errors/' . $id . '?occurrence=' . $middle . '&occurrences=anonymous')->assertOk()->content;
    $unfiltered = Json::decode($this->http('get', 'actions/hiccup/errors/occurrence?id=' . $id . '&occurrence=' . $middle)
        ->addHeader('Accept', 'application/json')
        ->send()
        ->assertOk()
        ->content);
    $scope = occurrencePaneTestScope($json['html']);

    // The position counts the filtered occurrences only, so the filter's scope is read out with it.
    expect($scope)->toStartWith('Showing ')
        ->and($json['success'])->toBeTrue()
        ->and($json['html'])->toContain('data-hc-occurrence-pane')
        ->and($json['html'])->toContain('templates/occurrence-20.twig')
        ->and($json['position'])->toBe(2)
        ->and($json['kept'])->toBe(3)
        ->and($json['announce'])->toBe('Occurrence 2 of 3. ' . $scope)
        ->and($unfiltered['announce'])->toBe('Occurrence 2 of 3')
        ->and($json['url'])->toContain('occurrence=' . $middle)
        ->and(occurrencePaneTestFilterOf($json['url']))->toBe('anonymous')
        ->and(occurrencePaneTestHeading($json['html']))->toBe(occurrencePaneTestHeading($page))
        ->and(occurrencesTestAttr($json['html'], '//*[@data-hc-occurrence-nav]', 'href'))->toBe(occurrencesTestAttr($page, '//*[@data-hc-occurrence-nav]', 'href'));
});

it('renders the JSON pane without request details for a viewer without view-request', function() {
    $id = occurrencesTestError();
    $occurrence = occurrencesTestOccurrence($id, 10, ['request' => Json::encode([
        'method' => 'POST',
        'url' => 'https://example.test/library?ref=paneuniquemarker',
        'headers' => ['x-pane-header' => 'paneheadervalue'],
        'body' => 'panebodymarker',
    ])]);
    $url = 'actions/hiccup/errors/occurrence?id=' . $id . '&occurrence=' . $occurrence;

    $this->actingAs(occurrencesTestViewer());
    $without = Json::decode($this->http('get', $url)->addHeader('Accept', 'application/json')->send()->assertOk()->content)['html'];

    $this->actingAs(occurrencesTestViewer([ErrorsController::PERMISSION_VIEW_REQUEST]));
    $with = Json::decode($this->http('get', $url)->addHeader('Accept', 'application/json')->send()->assertOk()->content)['html'];

    expect($without)->not->toContain('id="hc-request-heading"')
        ->and($without)->not->toContain('paneheadervalue')
        ->and($without)->not->toContain('panebodymarker')
        ->and(occurrencesTestXpath($without, '//dl[contains(@class, "hc-occurrence-facts")]//*[@data-hc-occurrence-request]'))->toBe(['/library 500'])
        ->and($with)->toContain('id="hc-request-heading"')
        ->and($with)->toContain('paneheadervalue')
        ->and(occurrencesTestXpath($with, '//dl[contains(@class, "hc-occurrence-facts")]//*[@data-hc-occurrence-request]'))->toBe(['POST /library?ref=paneuniquemarker 500'])
        ->and(occurrencesTestXpath($with, '//details[@id="hc-request"]/summary//*[@data-hc-request-summary]'))->toBe(['POST /library?ref=paneuniquemarker 500']);
});

it('leads the facts row with the request on one line, the full text in its title', function(bool $withRequest, string $text) {
    $id = occurrencesTestError();
    $occurrence = occurrencesTestOccurrence($id, 10, ['request' => Json::encode([
        'method' => 'POST',
        'url' => 'https://example.test/library?ref=paneuniquemarker',
    ])]);

    $this->actingAs(occurrencesTestViewer($withRequest ? [ErrorsController::PERMISSION_VIEW_REQUEST] : []));
    $html = $this->get('admin/hiccup/errors/' . $id . '?occurrence=' . $occurrence)->assertOk()->content;
    $facts = '//dl[contains(@class, "hc-occurrence-facts")]';

    expect(occurrencesTestXpath($html, $facts . '/div[1]/dd'))->toBe([$text])
        ->and(occurrencesTestAttr($html, $facts . '/div[1]/dd', 'title'))->toBe([$text])
        ->and(occurrencesTestAttr($html, $facts . '/div[1]/dd/span[contains(@class, "hc-occurrence-request-target")]', 'dir'))->toBe(['ltr'])
        ->and(occurrencesTestXpath($html, $facts . '//*[@data-hc-occurrence-request]'))->toHaveCount(1);
})->with([
    'with the request' => [true, 'POST /library?ref=paneuniquemarker 500'],
    'without it' => [false, '/library 500'],
]);

it('gives the request fact a one-line mono style that cuts the path with an ellipsis', function() {
    $css = (string)file_get_contents(dirname(__DIR__, 2) . '/src/assets/dist/css/cp.css');

    expect($css)->toMatch('/\.hc-occurrence-facts \.hc-occurrence-request \{[^}]*font-family: var\(--hc-code-font\);/')
        ->and($css)->toMatch('/\.hc-occurrence-request-target \{[^}]*text-overflow: ellipsis;[^}]*white-space: nowrap;/');
});

it('refuses the JSON action without the view permission or a JSON request', function() {
    $id = occurrencesTestError();
    occurrencesTestOccurrence($id, 10);
    $outsider = occurrencesTestUser();
    $this->grants[$outsider->id] = ['accessCp'];

    $this->actingAs(occurrencesTestViewer());
    expect(fn() => $this->get('actions/hiccup/errors/occurrence?id=' . $id))->toThrow(yii\web\BadRequestHttpException::class);

    $this->actingAs($outsider);
    expect(fn() => $this->http('get', 'actions/hiccup/errors/occurrence?id=' . $id)->addHeader('Accept', 'application/json')->send())
        ->toThrow(yii\web\ForbiddenHttpException::class);
});

it('shows job details for a queue occurrence and no request section', function() {
    $id = occurrencesTestError(['source' => 'queue', 'statusCode' => null]);
    occurrencesTestOccurrence($id, 10, [
        'source' => 'queue',
        'url' => null,
        'statusCode' => null,
        'context' => Json::encode([
            'requestType' => 'queue',
            'job' => ['class' => 'craft\\queue\\jobs\\ResaveElements', 'description' => 'Resaving entries', 'attempt' => 2, 'id' => '42'],
        ]),
    ]);
    $this->actingAs(occurrencesTestViewer([ErrorsController::PERMISSION_VIEW_REQUEST]));

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;
    $facts = occurrencesTestXpath($html, '//dl[contains(@class, "hc-occurrence-facts")]/div/dt');

    expect(occurrencesTestXpath($html, '//*[@data-hc-occurrence-job]'))->toBe(['Resaving entries (craft\\queue\\jobs\\ResaveElements), attempt 2'])
        ->and($facts)->toBe(['When', 'Job'])
        ->and($html)->not->toContain('id="hc-request-heading"')
        ->and(occurrencesTestXpath($html, '//select[@name="occurrences"]/option'))->toBe(['All visitors', 'Signed in', 'Anonymous'])
        ->and(occurrencePaneTestShow($html))->toBe(['*all', 'signed-in', 'anonymous']);
});

it('shows the command for a console occurrence', function() {
    $id = occurrencesTestError(['source' => 'console', 'statusCode' => null]);
    occurrencesTestOccurrence($id, 10, [
        'source' => 'console',
        'url' => null,
        'statusCode' => null,
        'context' => Json::encode(['requestType' => 'console', 'command' => ['route' => 'resave/entries', 'arguments' => ['--section=news', '--update-search-index']]]),
    ]);
    $this->actingAs(occurrencesTestViewer());

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;

    expect(occurrencesTestXpath($html, '//*[@data-hc-occurrence-command]'))->toBe(['resave/entries --section=news --update-search-index']);
});

it('lists the web facts in order and leaves out the ones with no value', function() {
    $id = occurrencesTestError();
    occurrencePaneTestTagged($id, 10, ['site' => ['nosuchsite']], [
        'visitor' => 'likely-human',
        'context' => Json::encode(['requestType' => 'site']),
    ]);
    $this->actingAs(occurrencesTestViewer());

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;

    expect(occurrencesTestXpath($html, '//dl[contains(@class, "hc-occurrence-facts")]/div/dt'))->toBe(['Request', 'When', 'Who', 'Visitor', 'Site', 'Area'])
        ->and(occurrencesTestXpath($html, '//dl[contains(@class, "hc-occurrence-facts")]/div/dd'))->toContain('Front end', 'nosuchsite', 'Nobody signed in')
        ->and($html)->not->toContain('>None<');
});

it('names the occurrence\'s user as the affected users table does and leaves out the Visitor chip for a signed-in verdict', function() {
    $member = occurrencesTestUser();
    $gone = occurrencesTestUser();
    expect(Craft::$app->getElements()->deleteElement($gone))->toBeTrue();

    $id = occurrencesTestError(['userCount' => 2]);
    $mine = occurrencesTestOccurrence($id, 20, ['userId' => $member->id, 'visitor' => 'user']);
    $goneOccurrence = occurrencesTestOccurrence($id, 10, ['userId' => $gone->id, 'visitor' => 'user']);

    foreach ([$member, $gone] as $user) {
        Db::insert('{{%hiccup_error_users}}', [
            'errorId' => $id,
            'userId' => $user->id,
            'count' => 1,
            'firstSeen' => Db::prepareDateForDb(new DateTime()),
            'lastSeen' => Db::prepareDateForDb(new DateTime()),
            'lastMethod' => 'GET',
        ]);
    }

    $this->actingAs(occurrencesTestViewer([ErrorsController::PERMISSION_VIEW_USERS]));
    $deleted = $this->get('admin/hiccup/errors/' . $id . '?occurrence=' . $goneOccurrence)->assertOk()->content;
    $named = $this->get('admin/hiccup/errors/' . $id . '?occurrence=' . $mine)->assertOk()->content;

    $this->actingAs(occurrencesTestViewer());
    $hidden = $this->get('admin/hiccup/errors/' . $id . '?occurrence=' . $goneOccurrence)->assertOk()->content;

    expect(occurrencesTestXpath($deleted, '//*[@data-hc-occurrence-user]'))->toBe(['Deleted user #' . $gone->id])
        ->and(occurrencesTestXpath($deleted, '//table[@aria-labelledby="hc-users-heading"]/tbody/tr/th'))->toContain('Deleted user #' . $gone->id)
        ->and(occurrencesTestXpath($named, '//*[@data-hc-occurrence-user]/a'))->toBe([$member->getFriendlyName()])
        ->and(occurrencesTestXpath($named, '//*[@data-hc-occurrence-user]/a/@href'))->toBe([$member->getCpEditUrl()])
        ->and(occurrencesTestXpath($named, '//table[@aria-labelledby="hc-users-heading"]/tbody/tr//a/@aria-label'))->toContain($member->getFriendlyName() . ': 1 occurrence')
        ->and(occurrencesTestXpath($hidden, '//*[@data-hc-occurrence-user]'))->toBe(['Signed-in user']);

    foreach ([$deleted, $named, $hidden] as $html) {
        expect(occurrencesTestXpath($html, '//dl[contains(@class, "hc-occurrence-facts")]/div/dt'))->not->toContain('Visitor')
            ->and(occurrencesTestXpath($html, '//*[@data-hc-visitor-verdict]'))->toBe([]);
    }
});

it('shows the time as a short exact time, with the full time and zone in its title', function() {
    $id = occurrencesTestError();
    occurrencesTestOccurrence($id, 10);
    $this->actingAs(occurrencesTestViewer());

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;
    $time = '//dl[contains(@class, "hc-occurrence-facts")]//time';

    expect(occurrencesTestXpath($html, $time)[0])->toMatch('/^\d{1,2} [A-Z][a-z]{2}(,? \d{4})?, \d{2}:\d{2}$/')
        ->and(occurrencesTestAttr($html, $time, 'title')[0])->toMatch('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}, (UTC|[^,()]+ time)$/')
        ->and(occurrencesTestAttr($html, $time, 'datetime')[0])->toMatch('/^\d{4}-\d{2}-\d{2}T/');
});

it('keeps old path: links working', function() {
    $id = occurrencesTestError();
    $shop = occurrencesTestOccurrence($id, 30, ['url' => 'https://example.test/shop?x=1']);
    occurrencesTestOccurrence($id, 20, ['url' => 'https://example.test/library']);
    occurrencePaneTestTagged($id, 10, ['path' => ['/shop']], ['url' => 'https://example.test/shop']);
    $this->actingAs(occurrencesTestViewer());

    $html = $this->get('admin/hiccup/errors/' . $id . '?occurrences=' . rawurlencode('path:/shop'))->assertOk()->content;
    $older = occurrencesTestAttr($html, '//*[@data-hc-occurrence-nav="older"]', 'href')[0];

    expect(occurrencePaneTestHeading($html))->toBe('Occurrence 1 of 2')
        ->and(occurrencePaneTestChip($html))->toBe(['Clear filter: On /shop'])
        ->and(occurrencesTestXpath($html, '//button[@id="hc-occurrence-show"]'))->toBe(['Filtered'])
        ->and($older)->toContain('occurrence=' . $shop)
        ->and(occurrencePaneTestFilterOf($older))->toBe('tag:path=/shop');
});

it('marks the Where and who row the filter is on with aria-current and Filtering, and points it at the unfiltered pane', function(string $filter, string $selected) {
    $member = occurrencesTestUser();
    $id = occurrencesTestError(['count' => 40, 'userCount' => 1]);
    occurrencePaneTestTagged($id, 10, ['path' => ['/library'], 'site' => ['default'], 'browser' => ['Chrome']], ['userId' => $member->id]);

    foreach ([['path', '/library', 9], ['path', '/shop', 3], ['site', 'default', 6], ['browser', 'Chrome', 6]] as [$key, $value, $count]) {
        occurrencePaneTestTagCount($id, $key, $value, $count);
    }

    Db::insert('{{%hiccup_error_users}}', [
        'errorId' => $id,
        'userId' => $member->id,
        'count' => 1,
        'firstSeen' => Db::prepareDateForDb(new DateTime()),
        'lastSeen' => Db::prepareDateForDb(new DateTime()),
        'lastMethod' => 'GET',
    ]);

    $filter = str_replace('{user}', (string)$member->id, $filter);
    $selected = str_replace('{user}', (string)$member->id, $selected);
    $this->actingAs(occurrencesTestViewer([ErrorsController::PERMISSION_VIEW_USERS]));

    $html = $this->get('admin/hiccup/errors/' . $id . '?occurrences=' . rawurlencode($filter))->assertOk()->content;
    $section = '//section[@id="hc-where-who"]';
    $links = $section . '//a[@data-hc-filter-value]';
    $current = $links . '[@aria-current="true"]';
    $clear = '/hiccup/errors/' . $id . '#hc-occurrence';

    expect(occurrencesTestAttr($html, $current, 'data-hc-filter-value'))->toBe($selected === '' ? [] : [$selected])
        ->and(occurrencesTestXpath($html, $section . '//*[@data-hc-filtering][not(@hidden)]'))->toBe($selected === '' ? [] : ['Filtering'])
        ->and(occurrencesTestXpath($html, $section . '//*[contains(concat(" ", @class, " "), " hc-filtering ")]'))->toHaveCount($selected === '' ? 0 : 1)
        // Selecting the row again goes to the pane with no filter.
        ->and(array_map(fn(?string $href) => str_ends_with((string)$href, $clear), occurrencesTestAttr($html, $current, 'href')))->toBe($selected === '' ? [] : [true])
        ->and(array_map(fn(?string $href) => occurrencePaneTestFilterOf((string)$href), occurrencesTestAttr($html, $current, 'data-hc-filter-href')))->toBe($selected === '' ? [] : [$selected])
        ->and(occurrencesTestAttr($html, $section, 'data-hc-clear-href')[0] ?? '')->toEndWith($clear)
        // Every other row links to its own filter.
        ->and(array_map(fn(?string $href) => occurrencePaneTestFilterOf((string)$href), occurrencesTestAttr($html, $links . '[not(@aria-current)]', 'href')))
        ->toBe(occurrencesTestAttr($html, $links . '[not(@aria-current)]', 'data-hc-filter-value'));
})->with([
    'a page' => ['tag:path=/library', 'tag:path=/library'],
    'a site in the grid' => ['tag:site=default', 'tag:site=default'],
    'a browser on its line' => ['tag:browser=Chrome', 'tag:browser=Chrome'],
    'a user' => ['user:{user}', 'user:{user}'],
    'an old path: link with no kept occurrence' => ['path:/shop', 'tag:path=/shop'],
    'no filter' => ['all', ''],
    'a filter with no row' => ['signed-in', ''],
    'the (other) bucket' => ['tag:site=(other)', ''],
]);

it('marks every row past the top five for folding, the filtering one included, which the script keeps in view', function() {
    $id = occurrencesTestError(['count' => 60]);
    occurrencePaneTestTagged($id, 10, ['site' => ['site7']]);

    foreach (range(1, 7) as $i) {
        occurrencePaneTestTagCount($id, 'site', 'site' . $i, 10 - $i);
    }

    $this->actingAs(occurrencesTestViewer());

    $html = $this->get('admin/hiccup/errors/' . $id . '?occurrences=' . rawurlencode('tag:site=site7'))->assertOk()->content;
    $group = '//*[@data-hc-breakdown="site"]';

    expect(occurrencesTestXpath($html, $group . '//li[@data-hc-rows-more]//*[contains(@class, "hc-rank-label")]'))->toBe(['site6', 'site7'])
        ->and(occurrencesTestAttr($html, $group . '//li[@data-hc-rows-more]/a[@aria-current="true"]', 'data-hc-filter-value'))->toBe(['tag:site=site7']);
});

it('gives the occurrence JSON the canonical filter in its URL, which the Where and who rows are matched against', function() {
    $id = occurrencesTestError();
    occurrencePaneTestTagged($id, 10, ['path' => ['/shop']]);
    $this->actingAs(occurrencesTestViewer());

    $json = Json::decode($this->http('get', 'actions/hiccup/errors/occurrence?id=' . $id . '&occurrences=' . rawurlencode('path:/shop'))
        ->addHeader('Accept', 'application/json')
        ->send()
        ->assertOk()
        ->content);

    expect(occurrencePaneTestFilterOf($json['url']))->toBe('tag:path=/shop');
});

it('renders the trace, request and environment inside the pane', function() {
    $id = occurrencesTestError();
    occurrencesTestOccurrence($id, 10, [
        'context' => Json::encode(['craftVersion' => '5.9.98', 'requestType' => 'site']),
        'request' => Json::encode(['method' => 'GET', 'url' => 'https://example.test/library', 'headers' => []]),
    ]);
    $this->actingAs(occurrencesTestViewer([ErrorsController::PERMISSION_VIEW_REQUEST]));

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;
    $pane = '//section[@id="hc-occurrence" and @data-hc-occurrence-pane and @data-error-id="' . $id . '" and @aria-labelledby="hc-occurrence-heading"]';

    expect(occurrencesTestXpath($html, $pane . '//*[@data-hc-trace]'))->toHaveCount(1)
        ->and(occurrencesTestXpath($html, $pane . '//*[@id="hc-request-heading"]'))->toHaveCount(1)
        ->and(occurrencesTestXpath($html, $pane . '//*[@id="hc-environment-heading"]'))->toHaveCount(1)
        ->and(occurrencesTestXpath($html, '//*[@id="details"]//*[@id="hc-environment-heading"]'))->toBe([]);
});

it('renders the request in the occurrence pane and none of it in the sidebar', function() {
    $id = occurrencesTestError();
    occurrencesTestOccurrence($id, 10, ['request' => Json::encode([
        'method' => 'POST',
        'url' => 'https://example.test/library?ref=a',
        'headers' => ['accept' => 'text/html'],
        'body' => 'q=shelf',
    ])]);
    $this->actingAs(occurrencesTestViewer([ErrorsController::PERMISSION_VIEW_REQUEST]));

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;
    $request = '//section[@id="hc-occurrence"]//*[contains(concat(" ", normalize-space(@class), " "), " hc-request ")]';

    expect(occurrencesTestXpath($html, $request))->toHaveCount(1)
        ->and(occurrencesTestXpath($html, $request . '/ancestor-or-self::*[contains(concat(" ", normalize-space(@class), " "), " meta ")]'))->toBe([])
        ->and(occurrencesTestXpath($html, $request . '//*[contains(@class, "hc-request-line")]//*[contains(@class, "hc-request-url")]'))->toBe(['https://example.test/library?ref=a'])
        ->and(occurrencesTestXpath($html, $request . '//h3//*[contains(@class, "hc-disclosure-title")]'))->toBe(['Request', 'Headers (1)', 'Body'])
        ->and(occurrencesTestXpath($html, '//*[@id="details"]//*[contains(@class, "hc-request")]'))->toBe([])
        ->and(occurrencesTestXpath($html, '//*[@id="details"]//*[contains(., "example.test/library?ref=a")]'))->toBe([]);
});

it('copies the request as cURL without cookies, authorization or masked headers', function() {
    $id = occurrencesTestError();
    occurrencesTestOccurrence($id, 10, ['request' => Json::encode([
        'method' => 'POST',
        'url' => 'https://example.test/library?ref=a',
        'headers' => [
            'accept' => 'text/html',
            'Cookie' => 'CraftSessionId=cookiemarker',
            'authorization' => 'Bearer authmarker',
            'x-api-key' => '[masked]',
            'x-quote' => "it's here",
        ],
    ])]);
    $url = 'admin/hiccup/errors/' . $id;

    $this->actingAs(occurrencesTestViewer([ErrorsController::PERMISSION_VIEW_REQUEST]));
    $with = $this->get($url)->assertOk()->content;
    $curl = occurrencesTestAttr($with, '//button[normalize-space(.)="Copy as cURL"]', 'data-hc-copy-text');

    $this->actingAs(occurrencesTestViewer());
    $without = $this->get($url)->assertOk()->content;

    expect($curl)->toHaveCount(1)
        ->and($curl[0])->toBe("curl -X POST 'https://example.test/library?ref=a' \\\n  -H 'accept: text/html' \\\n  -H 'x-quote: it'\\''s here'")
        ->and($curl[0])->not->toContain('cookiemarker')
        ->and($curl[0])->not->toContain('authmarker')
        ->and($curl[0])->not->toContain('[masked]')
        ->and(occurrencesTestXpath($without, '//button[normalize-space(.)="Copy as cURL"]'))->toBe([]);
});

it('leaves the method out of the cURL command for a GET request', function() {
    $id = occurrencesTestError();
    occurrencesTestOccurrence($id, 10, ['request' => Json::encode(['method' => 'GET', 'url' => 'https://example.test/library', 'headers' => []])]);
    $this->actingAs(occurrencesTestViewer([ErrorsController::PERMISSION_VIEW_REQUEST]));

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;

    expect(occurrencesTestAttr($html, '//button[normalize-space(.)="Copy as cURL"]', 'data-hc-copy-text'))->toBe(["curl 'https://example.test/library'"]);
});

it('shows live preview in the environment only when the request was a live preview', function(bool $livePreview, array $expected) {
    $id = occurrencesTestError();
    occurrencesTestOccurrence($id, 10, ['context' => Json::encode(['requestType' => 'site', 'isLivePreview' => $livePreview])]);
    $this->actingAs(occurrencesTestViewer());

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;
    $env = '//section[@id="hc-occurrence"]//*[contains(concat(" ", normalize-space(@class), " "), " hc-env ")]';

    expect(occurrencesTestXpath($html, $env . '//dt'))->toBe($expected)
        ->and(occurrencesTestXpath($html, $env . '/ancestor-or-self::*[contains(concat(" ", normalize-space(@class), " "), " meta ")]'))->toBe([]);
})->with([
    'yes' => [true, ['Environment', 'Request', 'Live preview']],
    'no' => [false, ['Environment', 'Request']],
]);

it('copies the occurrence link, with its filter, from an icon button in the bar, and has no Clear filter or Keyboard shortcuts text buttons', function() {
    $id = occurrencesTestError();
    $occurrence = occurrencesTestOccurrence($id, 10);
    $this->actingAs(occurrencesTestViewer());

    $html = $this->get('admin/hiccup/errors/' . $id . '?occurrences=anonymous')->assertOk()->content;
    $link = '//div[@class="hc-occurrence-bar"]/button[contains(@class, "hc-occurrence-link")]';
    $copied = occurrencesTestAttr($html, $link, 'data-hc-copy-text')[0];

    // Craft's own button size, as the Show menu button and the step buttons beside it have.
    expect(occurrencesTestAttr($html, $link, 'aria-label'))->toBe(['Copy the link to this occurrence'])
        ->and(occurrencesTestAttr($html, $link, 'hidden'))->toBe([''])
        ->and(occurrencesTestAttr($html, $link, 'class'))->toBe(['btn hc-copy-btn hc-occurrence-link'])
        ->and(occurrencesTestAttr($html, $link, 'data-icon'))->toBe(['clipboard'])
        ->and(occurrencesTestXpath($html, $link . '/node()'))->toBe([])
        ->and($copied)->toStartWith('http')
        ->and($copied)->toContain('occurrence=' . $occurrence)
        ->and(occurrencePaneTestFilterOf($copied))->toBe('anonymous')
        ->and(occurrencesTestXpath($html, '//*[@data-hc-shortcuts]'))->toBe([])
        ->and(occurrencesTestXpath($html, '//section[@id="hc-occurrence"]//*[contains(normalize-space(.), "Keyboard shortcuts")]'))->toBe([])
        ->and(occurrencesTestXpath($html, '//section[@id="hc-occurrence"]//a[contains(@class, "btn")][@data-hc-occurrence-clear]'))->toBe([])
        ->and(occurrencesTestAttr($html, '//*[@data-hc-shortcuts-hint]', 'hidden'))->toBe([''])
        ->and(occurrencesTestAttr($html, '//*[@data-hc-shortcuts-hint]/button[@type="button"][@data-hc-shortcuts-hint-dismiss]', 'aria-label'))->toBe(['Dismiss tip'])
        ->and(occurrencesTestAttr($html, '//section[@id="hc-occurrence"]', 'data-occurrence-id'))->toBe([(string)$occurrence]);
});

it('puts the heading, the chip, the Show menu and the steps in one bar, with the select and its Filter button kept for no scripting', function() {
    $id = occurrencesTestError();
    occurrencesTestOccurrence($id, 10);
    occurrencesTestOccurrence($id, 20);
    occurrencesTestOccurrence($id, 30);
    $this->actingAs(occurrencesTestViewer());

    $html = $this->get('admin/hiccup/errors/' . $id . '?occurrence=' . occurrencesTestOccurrence($id, 15) . '&occurrences=anonymous')->assertOk()->content;
    $bar = '//div[@class="hc-occurrence-bar"]';
    $controls = $bar . '/div[@class="hc-occurrence-controls"]';
    $steps = $controls . '/nav[@class="hc-occurrence-steps"]';
    $show = $controls . '/div[@class="hc-occurrence-show"]';
    $menuId = occurrencesTestAttr($html, $show . '/button[@id="hc-occurrence-show"]', 'aria-controls')[0];

    expect(occurrencesTestXpath($html, $bar . '/div[@class="hc-occurrence-title"]/h2'))->not->toBe([])
        ->and(occurrencesTestAttr($html, $controls . '/*', 'class'))->toBe(['hc-filter-chip', 'hc-occurrence-show', 'hc-occurrence-steps'])
        ->and(occurrencesTestXpath($html, $show . '/span[@id="hc-occurrence-show-label"]'))->toBe(['Show:'])
        ->and(occurrencesTestAttr($html, $show . '/button[@id="hc-occurrence-show"]', 'aria-labelledby'))->toBe(['hc-occurrence-show-label hc-occurrence-show'])
        ->and(occurrencesTestAttr($html, $show . '/button[@id="hc-occurrence-show"]', 'data-disclosure-trigger'))->not->toBe([null])
        // Craft's menu adds the spoken ", selected" after the label's own white space.
        ->and(str_replace(' ,', ',', occurrencesTestXpath($html, '//div[@id="' . $menuId . '"]//a[@data-hc-occurrence-show]')))->toBe(['All visitors', 'Signed in', 'Anonymous, selected', 'People', 'Bots'])
        ->and(array_map(fn(?string $href) => str_ends_with((string)$href, '#hc-occurrence'), occurrencesTestAttr($html, '//a[@data-hc-occurrence-show]', 'href')))->each->toBeTrue()
        ->and(array_map(fn(?string $href) => occurrencePaneTestFilterOf((string)$href), occurrencesTestAttr($html, '//a[@data-hc-occurrence-show]', 'href')))->toBe([null, 'signed-in', 'anonymous', 'people', 'bots'])
        ->and(occurrencesTestXpath($html, $steps . '/a'))->toBe(['‹ Newer', 'Older ›'])
        ->and(occurrencesTestAttr($html, $steps . '/a', 'class'))->toBe(['btn', 'btn'])
        ->and(occurrencesTestXpath($html, $steps . '/a/span[@aria-hidden="true"]'))->toBe(['‹', '›'])
        ->and(occurrencesTestXpath($html, '//*[@data-hc-occurrence-nav="newest" or @data-hc-occurrence-nav="oldest"]'))->toBe([])
        ->and(occurrencesTestXpath($html, $show . '/noscript/form[contains(@class, "hc-occurrence-filter")]/button[@type="submit"]'))->toBe(['Filter'])
        ->and(occurrencesTestXpath($html, $show . '/noscript//label[@for="hc-occurrence-filter"]'))->toBe(['Show'])
        ->and(occurrencesTestXpath($html, $show . '/noscript//select[@id="hc-occurrence-filter"]/option'))->toBe(['All visitors', 'Signed in', 'Anonymous', 'People', 'Bots']);
});

it('keeps the j and k shortcuts, and applies a Show choice through the pane swap, in the pane script', function() {
    $script = (string)file_get_contents(dirname(__DIR__, 2) . '/src/assets/dist/js/occurrence.js');

    expect($script)->toContain("key: 'j', run: function() { step('older'); }")
        ->and($script)->toContain("key: 'k', run: function() { step('newer'); }")
        ->and($script)->toContain("link.closest('.menu--disclosure')")
        ->and($script)->toContain("loadOccurrence(url.href, { focus: 'show' })");
});

it('maps Shift+J to the oldest and Shift+K to the newest, with the same modifier checks, and lists both', function() {
    $script = (string)file_get_contents(dirname(__DIR__, 2) . '/src/assets/dist/js/occurrence.js');

    expect($script)->toContain("{ keyCode: 74, shift: true, key: 'j', run: function() { step('oldest'); } }")
        ->and($script)->toContain("{ keyCode: 75, shift: true, key: 'k', run: function() { step('newest'); } }")
        ->and($script)->toContain("root.getAttribute('data-hc-occurrence-' + direction)")
        ->and($script)->toContain('var href = target(pane(), direction);')
        ->and($script)->toContain('if (event.ctrlKey || event.metaKey || event.altKey || event.repeat)')
        ->and($script)->toContain("[['Shift', 'J'], t('Oldest occurrence')]")
        ->and($script)->toContain("[['Shift', 'K'], t('Newest occurrence')]");
});

it('gives the pane the newest and oldest URLs, leaving out the end it already shows', function() {
    $id = occurrencesTestError();
    $newest = occurrencesTestOccurrence($id, 10);
    $middle = occurrencesTestOccurrence($id, 20);
    $oldest = occurrencesTestOccurrence($id, 30);
    $this->actingAs(occurrencesTestViewer());
    $pane = '//section[@data-hc-occurrence-pane]';
    $ends = function(string $query) use ($id, $pane) {
        $html = $this->get('admin/hiccup/errors/' . $id . $query)->assertOk()->content;

        return [
            'newest' => occurrencesTestAttr($html, $pane, 'data-hc-occurrence-newest')[0],
            'oldest' => occurrencesTestAttr($html, $pane, 'data-hc-occurrence-oldest')[0],
        ];
    };

    $atNewest = $ends('');
    $atMiddle = $ends('?occurrence=' . $middle . '&occurrences=anonymous');
    $atOldest = $ends('?occurrence=' . $oldest);

    expect($atNewest['newest'])->toBeNull()
        ->and($atNewest['oldest'])->toContain('occurrence=' . $oldest)
        ->and($atMiddle['newest'])->toContain('occurrence=' . $newest)
        ->and($atMiddle['newest'])->toContain('occurrences=anonymous')
        ->and($atMiddle['oldest'])->toContain('occurrence=' . $oldest)
        ->and($atOldest['newest'])->toContain('occurrence=' . $newest)
        ->and($atOldest['oldest'])->toBeNull();
});

it('leads with the path and status when there is no Request section', function() {
    $id = occurrencesTestError();
    occurrencesTestOccurrence($id, 10, ['url' => 'https://example.test/shop', 'context' => Json::encode(['requestType' => 'site'])]);
    $this->actingAs(occurrencesTestViewer());

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;
    $facts = '//dl[contains(@class, "hc-occurrence-facts")]';

    expect(occurrencesTestXpath($html, $facts . '/div[1]/dt'))->toBe(['Request'])
        ->and(occurrencesTestXpath($html, $facts . '/div[1]/dd'))->toBe(['/shop 500'])
        ->and(occurrencesTestXpath($html, '//*[@id="hc-request-heading"]'))->toBe([]);
});

it('sets out the facts as one line of values, each label kept for screen readers, whatever the source', function(string $source, array $context, array $labels) {
    $id = occurrencesTestError(['source' => $source]);
    occurrencesTestOccurrence($id, 10, ['source' => $source, 'context' => Json::encode($context), 'url' => $source === 'web' ? 'https://example.test/shop' : null]);
    $this->actingAs(occurrencesTestViewer());

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;
    $facts = '//section[@id="hc-occurrence"]/dl[@class="hc-occurrence-facts"]';

    expect(occurrencesTestXpath($html, $facts))->toHaveCount(1)
        ->and(occurrencesTestXpath($html, $facts . '/div/dt[@class="visually-hidden"]'))->toBe($labels)
        ->and(occurrencesTestAttr($html, $facts . '/div', 'class'))->each->toStartWith('hc-occurrence-fact')
        ->and(occurrencesTestXpath($html, '//section[@id="hc-occurrence"]//*[@class="hc-occurrence-facts-row"]'))->toBe([]);
})->with([
    'web' => ['web', ['requestType' => 'site'], ['Request', 'When', 'Who', 'Area']],
    'console' => ['console', ['requestType' => 'console', 'command' => ['route' => 'resave/entries', 'arguments' => []]], ['When', 'Command']],
    'queue' => ['queue', ['requestType' => 'queue', 'job' => ['class' => 'app\\jobs\\Sync', 'description' => null, 'attempt' => 1, 'id' => '1']], ['When', 'Job']],
]);

it('draws the bar as a tinted band to the card edges, and the facts as one wrapping line with a hairline between values', function() {
    $css = (string)file_get_contents(dirname(__DIR__, 2) . '/src/assets/dist/css/cp.css');

    // The pane doesn't clip its content, which would cut focus rings at its edges; the band rounds its own top corners instead.
    expect($css)->not->toMatch('/\.hc-occurrence \{[^}]*overflow/')
        ->and($css)->toMatch('/\.hc-occurrence-bar \{[^}]*margin: calc\(var\(--pane-padding, 24px\) \* -1\) calc\(var\(--pane-padding, 24px\) \* -1\) 0;\s*padding: 12px var\(--pane-padding, 24px\);\s*border-bottom: 1px solid rgba\(155, 166, 179, 0\.35\);\s*background: var\(--gray-050\);\s*border-start-start-radius: inherit;\s*border-start-end-radius: inherit;/')
        ->and($css)->toMatch('/\.hc-occurrence-steps \{\s*display: flex;\s*gap: 8px;/')
        ->and($css)->toMatch('/\.hc-occurrence-facts \{[^}]*display: flex;\s*flex-wrap: wrap;[^}]*clip-path: polygon\(/')
        ->and($css)->toMatch('/\.hc-occurrence-fact \+ \.hc-occurrence-fact::before \{[^}]*border-inline-start: 1px solid var\(--gray-300\);/');
});

it('clips a wrapped fact’s separator inside the padding, keeps focus rings, and draws the hairline to the card edges', function() {
    $css = (string)file_get_contents(dirname(__DIR__, 2) . '/src/assets/dist/css/cp.css');
    preg_match('/\.hc-occurrence-facts \{([^}]*)\}/', $css, $rule);
    $block = $rule[1] ?? '';

    // The list pads its inline edges by the pane padding, so clipping at its border box would still
    // draw the separator of a value that wraps to the start of a line. A separator sits a whole gap
    // before its value; the clip leaves half a gap of padding for a focus ring.
    expect($block)->toContain('padding: 10px var(--pane-padding, 24px);')
        ->and($block)->toContain('--hc-facts-clip: calc(var(--pane-padding, 24px) - var(--hc-facts-gap) / 2);')
        ->and($css)->toMatch('/\.hc-occurrence-fact \+ \.hc-occurrence-fact::before \{[^}]*inset-inline-start: calc\(var\(--hc-facts-gap\) \* -1 - 0\.5px\);/')
        ->and(preg_replace('/\s+/', ' ', $block))->toContain(
            'clip-path: polygon( var(--hc-facts-clip) 0, calc(100% - var(--hc-facts-clip)) 0, calc(100% - var(--hc-facts-clip)) calc(100% - 4px),'
            . ' 100% calc(100% - 4px), 100% calc(100% + 4px), 0 calc(100% + 4px), 0 calc(100% - 4px), var(--hc-facts-clip) calc(100% - 4px) );',
        );
});

it('gives each request and environment row a summary, with Request open and the others closed until opened', function() {
    $id = occurrencesTestError(['environment' => 'production']);
    occurrencesTestOccurrence($id, 10, [
        'context' => Json::encode(['craftVersion' => '5.6.0', 'craftEdition' => 'Pro', 'phpVersion' => '8.2.1', 'dbDriver' => 'MySQL', 'dbVersion' => '8.0.36']),
        'request' => Json::encode([
            'method' => 'POST',
            'url' => 'https://example.test/login?code=%5Bmasked%5D',
            'headers' => [
                'user-agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/129.0.0.0 Safari/537.36',
                'accept-language' => 'en-IE,en;q=0.9',
                'referer' => 'https://example.test/account',
                'cookie' => '[masked]',
                'content-type' => 'application/x-www-form-urlencoded',
            ],
            'body' => ['loginName' => 'siobhan', 'password' => '[masked]'],
            'files' => [['name' => 'cv.pdf', 'size' => 2048, 'type' => 'application/pdf']],
        ]),
    ]);
    $this->actingAs(occurrencesTestViewer([ErrorsController::PERMISSION_VIEW_REQUEST]));

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;
    $rows = '//section[@id="hc-occurrence"]//div[@class="hc-disclosure"]/details[@data-hc-section]';
    $summary = fn(string $section) => occurrencesTestXpath($html, '//details[@id="' . $section . '"]/summary/*[contains(@class, "hc-disclosure-summary")]')[0] ?? null;

    expect(occurrencesTestAttr($html, $rows, 'id'))->toBe(['hc-request', 'hc-request-headers', 'hc-request-body', 'hc-request-uploads', 'hc-environment'])
        ->and(occurrencesTestAttr($html, $rows, 'open'))->toBe(['', null, null, null, null])
        ->and(occurrencesTestXpath($html, $rows . '/summary/h3/span[@class="hc-disclosure-title"]'))->toBe(['Request', 'Headers (5)', 'Body', 'Uploads', 'Environment'])
        ->and(occurrencesTestAttr($html, $rows . '/summary/h3', 'id'))
        ->toBe(['hc-request-heading', 'hc-request-headers-heading', 'hc-request-body-heading', 'hc-request-uploads-heading', 'hc-environment-heading'])
        ->and(occurrencesTestXpath($html, $rows . '/summary//button'))->toBe([])
        ->and(occurrencesTestAttr($html, $rows . '/../div[@class="hc-disclosure-tools"]/button', 'aria-label'))->toBe([null, 'Copy headers', 'Copy body', 'Copy uploads', 'Copy environment'])
        // The copy tools come first, so they are reached before an open section's content.
        ->and(occurrencesTestAttr($html, $rows . '/../*[1]', 'class'))->toBe(array_fill(0, 5, 'hc-disclosure-tools'))
        ->and(occurrencesTestAttr($html, $rows . '/../*[2]', 'id'))->toBe(['hc-request', 'hc-request-headers', 'hc-request-body', 'hc-request-uploads', 'hc-environment'])
        ->and($summary('hc-request'))->toBe('POST /login?code=%5Bmasked%5D 500')
        ->and($summary('hc-request-headers'))->toBe('Chrome 129 on Windows · en-IE · from example.test · cookies hidden')
        ->and($summary('hc-request-body'))->toBe('application/x-www-form-urlencoded · 2 fields · password masked')
        ->and($summary('hc-request-uploads'))->toBe('1 file · 2.0 KB')
        ->and($summary('hc-environment'))->toBe('Craft 5.6.0 Pro · PHP 8.2.1 · production · MySQL 8.0.36')
        ->and(occurrencesTestXpath($html, '//details[@id="hc-environment"]//dl//div[dt="Database"]/dd'))->toBe(['MySQL 8.0.36']);

    // Every icon-only copy button draws Craft's clipboard glyph, as its copytext field and the trace's Copy path do.
    $iconOnly = '//button[@data-hc-copy-text][@aria-label]';

    expect(occurrencesTestAttr($html, $iconOnly, 'aria-label'))->toBe(['Copy the link to this occurrence', 'Copy headers', 'Copy body', 'Copy uploads', 'Copy environment'])
        ->and(occurrencesTestAttr($html, $iconOnly, 'data-icon'))->toBe(array_fill(0, 5, 'clipboard'))
        ->and(occurrencesTestXpath($html, $iconOnly . '/node()'))->toBe([])
        ->and(occurrencesTestXpath($html, '//button[@data-hc-copy-text][not(@aria-label)]'))->toBe(['Copy as cURL'])
        ->and(occurrencesTestXpath($html, '//*[contains(@class, "hc-activity-section")]//button'))->toBe([]);
});

it('opens and closes the sections natively, so they work without the script, with the marker replaced by the chevron', function() {
    $css = (string)file_get_contents(dirname(__DIR__, 2) . '/src/assets/dist/css/cp.css');
    preg_match_all('/@media \(scripting: none\) \{(.*?)\n\}/s', $css, $noScript);
    $noScriptRules = implode("\n", $noScript[1]);

    // The content is a details element's own, so no [hidden] or no-scripting rule shows or hides it.
    expect($noScriptRules)->not->toContain('hc-disclosure')
        ->and($noScriptRules)->toMatch('/\.hc-occurrence-show \.menubtn \{\s*display: none;/')
        ->and($css)->not->toMatch('/\.hc-disclosure-content\[hidden\]/')
        ->and($css)->toMatch('/\.hc-disclosure-toggle \{[^}]*list-style: none;/')
        ->and($css)->toMatch('/\.hc-disclosure-toggle::-webkit-details-marker \{\s*display: none;/')
        ->and($css)->toMatch('/\.hc-disclosure-details\[open\] > \.hc-disclosure-toggle \.hc-disclosure-chevron \{\s*transform: rotate\(90deg\);/')
        // The copy tools come first in the markup but are drawn after the section, with a copy fallback under both.
        ->and($css)->toMatch('/\.hc-disclosure-tools \{[^}]*order: 1;/')
        ->and($css)->toMatch('/\.hc-disclosure > \.hc-copy-fallback \{[^}]*flex-basis: 100%;[^}]*order: 2;/');
});

it('renders a row given only its id, heading id and title, with strict variables on', function() {
    $view = Craft::$app->getView();
    $twig = $view->getTwig();
    $strict = $twig->isStrictVariables();
    $twig->enableStrictVariables();

    try {
        $html = $view->renderTemplate('hiccup/_partials/disclosure-row', [
            'id' => 'hc-test-row',
            'headingId' => 'hc-test-row-heading',
            'title' => 'Test row',
        ], View::TEMPLATE_MODE_CP);
    } finally {
        if (!$strict) {
            $twig->disableStrictVariables();
        }
    }

    expect(occurrencesTestXpath($html, '//details[@id="hc-test-row"][not(@open)]/summary/h3[@id="hc-test-row-heading"]/span[@class="hc-disclosure-title"]'))->toBe(['Test row'])
        ->and(occurrencesTestXpath($html, '//*[contains(@class, "hc-disclosure-count") or contains(@class, "hc-disclosure-summary")]'))->toBe([])
        ->and(occurrencesTestXpath($html, '//div[@class="hc-disclosure-tools"]/*'))->toBe([]);
});

it('leaves a stored method that is not plain letters out of the cURL command', function(string $method) {
    $id = occurrencesTestError();
    occurrencesTestOccurrence($id, 10, ['request' => Json::encode(['method' => $method, 'url' => 'https://example.test/library', 'headers' => []])]);
    $this->actingAs(occurrencesTestViewer([ErrorsController::PERMISSION_VIEW_REQUEST]));

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;

    expect(occurrencesTestAttr($html, '//button[normalize-space(.)="Copy as cURL"]', 'data-hc-copy-text'))->toBe(["curl 'https://example.test/library'"])
        ->and(occurrencesTestXpath($html, '//*[contains(@class, "hc-request-method")]'))->toBe([$method, $method])
        ->and($html)->not->toContain('<b>x</span>');
})->with([
    'command separator' => [';id'],
    'command substitution' => ['$(x)'],
    'markup' => ['<b>x'],
]);

it('leaves connection and length headers out of the cURL command and keeps the content type', function() {
    $id = occurrencesTestError();
    occurrencesTestOccurrence($id, 10, ['request' => Json::encode([
        'method' => 'POST',
        'url' => 'https://example.test/library',
        'headers' => [
            'Host' => 'example.test',
            'Content-Length' => '12',
            'Connection' => 'keep-alive',
            'Transfer-Encoding' => 'chunked',
            'Expect' => '100-continue',
            'Keep-Alive' => 'timeout=5',
            'TE' => 'trailers',
            'Trailer' => 'Expires',
            'Upgrade' => 'h2c',
            'Accept-Encoding' => 'gzip',
            'Content-Type' => 'application/json',
        ],
    ])]);
    $this->actingAs(occurrencesTestViewer([ErrorsController::PERMISSION_VIEW_REQUEST]));

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;

    expect(occurrencesTestAttr($html, '//button[normalize-space(.)="Copy as cURL"]', 'data-hc-copy-text'))
        ->toBe(["curl -X POST 'https://example.test/library' \\\n  -H 'Content-Type: application/json'"]);
});

it('lets keyboard users scroll the headers table, which lists every header with no fold', function() {
    $headers = [];

    foreach (range(1, 9) as $i) {
        $headers['x-header-' . $i] = 'value ' . $i;
    }

    $id = occurrencesTestError();
    occurrencesTestOccurrence($id, 10, ['request' => Json::encode(['method' => 'GET', 'url' => 'https://example.test/library', 'headers' => $headers])]);
    $this->actingAs(occurrencesTestViewer([ErrorsController::PERMISSION_VIEW_REQUEST]));

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;

    expect(occurrencesTestAttr($html, '//div[contains(@class, "hc-table-scroll") and @tabindex="0" and @role="region"]', 'aria-labelledby'))->toBe(['hc-request-headers-heading'])
        ->and(occurrencesTestXpath($html, '//table[@aria-labelledby="hc-request-headers-heading"]//tr'))->toHaveCount(9)
        ->and(occurrencesTestXpath($html, '//div[@id="hc-request-headers"]//*[@data-hc-rows-toggle]'))->toBe([]);
});
