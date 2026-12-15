<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

use Carbon\CarbonImmutable;
use craft\db\Query;
use craft\enums\CmsEdition;
use craft\helpers\Db;
use craft\helpers\Json;
use craft\services\UserPermissions;
use johnhenry\hiccup\controllers\ErrorsController;
use johnhenry\hiccup\Hiccup;
use johnhenry\hiccup\records\ErrorTagRecord;
use johnhenry\hiccup\records\ErrorUserRecord;
use johnhenry\hiccup\records\OccurrenceRecord;
use johnhenry\hiccup\services\ErasureLog;
use johnhenry\hiccupcore\Occurrence;
use johnhenry\hiccupcore\RequestSnapshot;
use johnhenry\hiccupcore\Source;
use johnhenry\hiccupcore\UserContext;
use johnhenry\hiccupcore\Visitor;
use yii\web\ForbiddenHttpException;

// The error page end to end: filtered occurrence navigation, the chart's
// buckets and visitor split, credentials in every export, the permission
// behind each part, and what erasure leaves. Every row is synthetic.
// The error, occurrence, user and HTML helpers are in tests/helpers/occurrences.php.

beforeEach(function() {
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
 * Records one synthetic web occurrence through the store, as capture does, and returns its error id.
 *
 * @param string $fingerprint The grouping hash.
 * @param CarbonImmutable $at When it happened.
 * @param array<string, mixed> $options `verdict`, `user` (a `UserContext`), `request` (a snapshot), `url` and `tags`.
 * @return int The error id.
 */
function errorPageChecksTestRecord(string $fingerprint, CarbonImmutable $at, array $options = []): int
{
    $occurrence = new Occurrence(
        fingerprint: $fingerprint,
        class: 'App\\Library\\ShelfException',
        message: 'The shelf collapsed',
        file: 'plugins/craft-hiccup/tests/Integration/ErrorPageChecksTest.php',
        line: 30,
        source: Source::WEB,
        url: $options['url'] ?? 'https://example.test/library',
        statusCode: 500,
        frames: [],
        environment: 'production',
        occurredAt: $at->toDateTimeImmutable(),
        userContext: $options['user'] ?? null,
        tags: $options['tags'] ?? [],
    );

    return Hiccup::getInstance()->getRecorder()->getStore()->record(
        $occurrence,
        null,
        $options['request'] ?? null,
        ['verdict' => $options['verdict'] ?? Visitor::LIKELY_HUMAN, 'reasons' => []],
        'site',
    )->errorId;
}

/**
 * Returns the ids of an error's kept occurrences, newest first.
 *
 * @param int $errorId The error id.
 * @param array<string, mixed> $filter As for `Inbox::getOccurrences()`.
 * @return int[]
 */
function errorPageChecksTestIds(int $errorId, array $filter = []): array
{
    return array_column(Hiccup::getInstance()->getInbox()->getOccurrences($errorId, $filter), 'id');
}

/**
 * Returns the `occurrences` and `occurrence` parameters of a link.
 *
 * @param string|null $href The link.
 * @return array{occurrences: ?string, occurrence: ?string}
 */
function errorPageChecksTestParams(?string $href): array
{
    parse_str((string)parse_url((string)$href, PHP_URL_QUERY), $query);

    return ['occurrences' => $query['occurrences'] ?? null, 'occurrence' => $query['occurrence'] ?? null];
}

/**
 * Returns a link on the page as the path and query a test request takes.
 *
 * @param string $href The link.
 * @return string
 */
function errorPageChecksTestPath(string $href): string
{
    return ltrim((string)parse_url($href, PHP_URL_PATH), '/') . '?' . (string)parse_url($href, PHP_URL_QUERY);
}

/**
 * Returns the occurrence pane as the JSON action renders it.
 *
 * @param string $query The action's query string.
 * @return string
 */
function errorPageChecksTestPane(string $query): string
{
    return Json::decode(test()->http('get', 'actions/hiccup/errors/occurrence?' . $query)
        ->addHeader('Accept', 'application/json')
        ->send()
        ->assertOk()
        ->content)['html'];
}

/**
 * Builds a request snapshot from a sign-in callback, with a synthetic credential in every place one can sit.
 *
 * @return array<string, mixed>
 */
function errorPageChecksTestCallback(): array
{
    return RequestSnapshot::build(
        'POST',
        'https://example.test/sso/callback?code=synthCode1&state=synthState1&id_token=synthIdToken1&page=2',
        [
            'Accept' => 'text/html',
            'Referer' => 'https://idp.example.test/authorize?client_id=synth&state=synthState2&code=synthCode2',
            'X-Original-URL' => '/sso/callback?code=synthCode3&state=synthState3',
            'X-Api-Key' => 'synthApiKey4',
            'Authorization' => 'Bearer synthBearer5abcdef',
            'Cookie' => 'CraftSessionId=synthSession6',
        ],
        null,
        [
            'SAMLResponse' => 'c3ludGhTYW1sNw==',
            'state' => 'synthState8',
            'access_token' => 'synthAccess9',
            'refresh_token' => 'synthRefresh10',
            'payload' => '{"token":"synthNested11","type":"block_actions"}',
            'returnUrl' => 'https://example.test/account?reset_token=synthReset12&tab=profile',
            'order' => ['state' => 'paid', 'reference' => 'ORD-1'],
            'fullName' => 'Siobhan Synthetic',
        ],
        [],
        'Mozilla/5.0',
    );
}

/**
 * @var string[] The synthetic credentials `errorPageChecksTestCallback()` puts in a request.
 */
const ERROR_PAGE_CHECKS_TEST_SECRETS = [
    'synthCode1', 'synthState1', 'synthIdToken1', 'synthState2', 'synthCode2', 'synthCode3', 'synthState3',
    'synthApiKey4', 'synthBearer5abcdef', 'synthSession6', 'c3ludGhTYW1sNw', 'synthState8', 'synthAccess9',
    'synthRefresh10', 'synthNested11', 'synthReset12',
];

it('narrows the occurrences to a selected user, says how many match, and steps through those only', function() {
    $member = occurrencesTestUser();
    $member->fullName = 'Aoife Synthetic';
    expect(Craft::$app->getElements()->saveElement($member))->toBeTrue();
    $context = new UserContext((int)$member->id);
    $fingerprint = sha1('checks-user-filter');
    $now = CarbonImmutable::now('UTC');

    $id = errorPageChecksTestRecord($fingerprint, $now->subMinutes(50));
    errorPageChecksTestRecord($fingerprint, $now->subMinutes(40), ['user' => $context, 'verdict' => Visitor::USER]);
    errorPageChecksTestRecord($fingerprint, $now->subMinutes(30));
    errorPageChecksTestRecord($fingerprint, $now->subMinutes(20), ['user' => $context, 'verdict' => Visitor::USER]);
    errorPageChecksTestRecord($fingerprint, $now->subMinutes(10));
    $mine = errorPageChecksTestIds($id, ['userId' => (int)$member->id]);

    $this->actingAs(occurrencesTestViewer([ErrorsController::PERMISSION_VIEW_USERS]));
    $page = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;
    $userLink = (string)occurrencesTestAttr($page, '//*[@id="hc-users-list"]//a[@data-hc-filter-link]', 'href')[0];
    $filtered = $this->get(errorPageChecksTestPath($userLink))->assertOk()->content;
    $older = (string)occurrencesTestAttr($filtered, '//*[@data-hc-occurrence-nav="older"]', 'href')[0];
    $second = $this->get(errorPageChecksTestPath($older))->assertOk()->content;

    expect($mine)->toHaveCount(2)
        ->and(errorPageChecksTestParams($userLink))->toBe(['occurrences' => 'user:' . $member->id, 'occurrence' => null])
        ->and(occurrencesTestXpath($filtered, '//h2[@id="hc-occurrence-heading"]'))->toBe(['Occurrence 1 of 2'])
        ->and(occurrencesTestXpath($filtered, '//*[@data-hc-occurrence-scope]')[0] ?? '')->toStartWith('Showing 2 of 5 occurrences')
        ->and(occurrencesTestAttr($filtered, '//section[@id="hc-occurrence"]', 'data-occurrence-id'))->toBe([(string)$mine[0]])
        ->and(errorPageChecksTestParams($older))->toBe(['occurrences' => 'user:' . $member->id, 'occurrence' => (string)$mine[1]])
        ->and(occurrencesTestXpath($second, '//h2[@id="hc-occurrence-heading"]'))->toBe(['Occurrence 2 of 2'])
        ->and(occurrencesTestAttr($second, '//section[@id="hc-occurrence"]', 'data-occurrence-id'))->toBe([(string)$mine[1]])
        ->and(occurrencesTestXpath($second, '//*[@data-hc-occurrence-nav="older"]'))->toBe([]);
});

// Clearing goes to the newest occurrence, where the page opens, from the chip and from the filtering row alike.
it('clears a filter back to the newest occurrence of all, from wherever the filtered list was', function() {
    $member = occurrencesTestUser();
    $context = new UserContext((int)$member->id);
    $fingerprint = sha1('checks-clear');
    $now = CarbonImmutable::now('UTC');

    $id = errorPageChecksTestRecord($fingerprint, $now->subMinutes(30), ['user' => $context, 'verdict' => Visitor::USER]);
    errorPageChecksTestRecord($fingerprint, $now->subMinutes(20), ['user' => $context, 'verdict' => Visitor::USER]);
    errorPageChecksTestRecord($fingerprint, $now->subMinutes(10));
    $all = errorPageChecksTestIds($id);
    $mine = errorPageChecksTestIds($id, ['userId' => (int)$member->id]);

    $this->actingAs(occurrencesTestViewer([ErrorsController::PERMISSION_VIEW_USERS]));
    $second = $this->get('admin/hiccup/errors/' . $id . '?occurrences=user:' . $member->id . '&occurrence=' . $mine[1])->assertOk()->content;
    $chip = (string)occurrencesTestAttr($second, '//a[@data-hc-occurrence-clear]', 'href')[0];
    $row = occurrencesTestAttr($second, '//*[@id="hc-users-list"]//a[@aria-current="true"]', 'href')[0];
    $cleared = $this->get(errorPageChecksTestPath($chip))->assertOk()->content;

    expect(occurrencesTestXpath($second, '//h2[@id="hc-occurrence-heading"]'))->toBe(['Occurrence 2 of 2'])
        ->and(errorPageChecksTestParams($chip))->toBe(['occurrences' => null, 'occurrence' => null])
        ->and(errorPageChecksTestParams($row))->toBe(['occurrences' => null, 'occurrence' => null])
        ->and(occurrencesTestXpath($cleared, '//h2[@id="hc-occurrence-heading"]'))->toBe(['Occurrence 1 of 3'])
        ->and(occurrencesTestAttr($cleared, '//section[@id="hc-occurrence"]', 'data-occurrence-id'))->toBe([(string)$all[0]])
        ->and(occurrencesTestXpath($cleared, '//a[@data-hc-occurrence-clear]'))->toBe([]);
});

// The filter holds one value: choosing another dimension replaces it, and a value it can't read, such as a list, reads as no filter.
it('replaces one filter with another across dimensions rather than combining them', function() {
    $member = occurrencesTestUser();
    $context = new UserContext((int)$member->id);
    $fingerprint = sha1('checks-dimensions');
    $now = CarbonImmutable::now('UTC');

    $id = errorPageChecksTestRecord($fingerprint, $now->subMinutes(30), ['user' => $context, 'verdict' => Visitor::USER, 'tags' => ['site' => ['hub']]]);
    errorPageChecksTestRecord($fingerprint, $now->subMinutes(20), ['tags' => ['site' => ['spoke']], 'verdict' => Visitor::BOT]);
    errorPageChecksTestRecord($fingerprint, $now->subMinutes(10), ['tags' => ['site' => ['spoke']]]);
    $mine = errorPageChecksTestIds($id, ['userId' => (int)$member->id]);

    $this->actingAs(occurrencesTestViewer([ErrorsController::PERMISSION_VIEW_USERS]));
    $bySite = $this->get('admin/hiccup/errors/' . $id . '?occurrences=' . rawurlencode('tag:site=spoke'))->assertOk()->content;
    $userLinks = occurrencesTestAttr($bySite, '//*[@id="hc-users-list"]//a[@data-hc-filter-link]', 'href');
    $stepLinks = occurrencesTestAttr($bySite, '//*[@data-hc-occurrence-nav]', 'href');
    $listed = $this->get('admin/hiccup/errors/' . $id . '?occurrences[]=bots&occurrences[]=' . rawurlencode('tag:site=spoke'))->assertOk()->content;
    $outside = $this->get('admin/hiccup/errors/' . $id . '?occurrences=bots&occurrence=' . $mine[0])->assertOk()->content;

    expect(occurrencesTestXpath($bySite, '//h2[@id="hc-occurrence-heading"]'))->toBe(['Occurrence 1 of 2'])
        ->and(array_map(fn(?string $href) => errorPageChecksTestParams($href)['occurrences'], $userLinks))->toBe(['user:' . $member->id])
        ->and(array_map(fn(?string $href) => errorPageChecksTestParams($href)['occurrences'], $stepLinks))->toBe(['tag:site=spoke'])
        ->and(occurrencesTestXpath($listed, '//h2[@id="hc-occurrence-heading"]'))->toBe(['Occurrence 1 of 3'])
        ->and(occurrencesTestXpath($listed, '//a[@data-hc-occurrence-clear]'))->toBe([])
        ->and(occurrencesTestXpath($outside, '//h2[@id="hc-occurrence-heading"]'))->toBe(['Occurrence 3 of 3'])
        ->and(occurrencesTestXpath($outside, '//a[@data-hc-occurrence-clear]'))->toBe([]);
});

it('says plainly when a user\'s occurrences are counted but none is kept, and shows no other occurrence\'s trace', function() {
    $member = occurrencesTestUser();
    $context = new UserContext((int)$member->id);
    $fingerprint = sha1('checks-expired');
    $now = CarbonImmutable::now('UTC');

    $id = errorPageChecksTestRecord($fingerprint, $now->subMinutes(30), ['user' => $context, 'verdict' => Visitor::USER]);
    errorPageChecksTestRecord($fingerprint, $now->subMinutes(20), ['user' => $context, 'verdict' => Visitor::USER]);
    errorPageChecksTestRecord($fingerprint, $now->subMinutes(10));
    Db::delete(OccurrenceRecord::tableName(), ['errorId' => $id, 'userId' => $member->id]);

    $this->actingAs(occurrencesTestViewer([ErrorsController::PERMISSION_VIEW_USERS]));
    $html = $this->get('admin/hiccup/errors/' . $id . '?occurrences=user:' . $member->id)->assertOk()->content;
    $pane = errorPageChecksTestPane('id=' . $id . '&occurrences=user:' . $member->id);

    foreach ([$html, $pane] as $part) {
        expect(occurrencesTestXpath($part, '//*[@data-hc-occurrence-empty]'))->toBe(['2 occurrences match. Their details are no longer kept. Show the latest occurrence'])
            ->and(occurrencesTestXpath($part, '//*[@id="hc-trace-heading"] | //*[@data-hc-trace-version]'))->toBe([])
            ->and(errorPageChecksTestParams(occurrencesTestAttr($part, '//a[@data-hc-occurrence-latest]', 'href')[0] ?? null))->toBe(['occurrences' => null, 'occurrence' => null]);
    }

    expect(occurrencesTestXpath($html, '//nav[@data-hc-jump]//a'))->not->toContain('Stack trace');
});

// An occurrence a second either side of UTC midnight belongs to two days, whatever the system time zone.
it('charts occurrences either side of UTC midnight on their own UTC days, in a system time zone behind UTC', function() {
    $zone = Craft::$app->getTimeZone();
    Craft::$app->setTimeZone('America/Los_Angeles');
    $midnight = CarbonImmutable::now('UTC')->startOfDay();
    $byDay = [];

    try {
        $fingerprint = sha1('checks-midnight');
        $id = errorPageChecksTestRecord($fingerprint, $midnight->subDays(5)->addHours(12));
        errorPageChecksTestRecord($fingerprint, $midnight->subDay()->subSecond(), ['verdict' => Visitor::BOT]);
        errorPageChecksTestRecord($fingerprint, $midnight->subDay()->addSecond(), ['verdict' => Visitor::USER]);
        $timeline = Hiccup::getInstance()->getInbox()->getTimeline($id);

        foreach ($timeline['buckets'] as $bucket) {
            $byDay[$bucket['start']->setTimezone('UTC')->format('Y-m-d')] = [$bucket['count'], $bucket['people'], $bucket['bots']];
        }
    } finally {
        Craft::$app->setTimeZone($zone);
    }

    expect($timeline['unit'])->toBe('day')
        ->and($byDay[$midnight->subDays(2)->format('Y-m-d')])->toBe([1, 0, 1])
        ->and($byDay[$midnight->subDay()->format('Y-m-d')])->toBe([1, 1, 0])
        ->and(array_sum(array_column($byDay, 0)))->toBe(3);
});

it('charts a young error by the UTC hour, each occurrence in its own hour and every hour since', function() {
    $hour = CarbonImmutable::now('UTC')->startOfHour();
    $fingerprint = sha1('checks-hours');
    $id = errorPageChecksTestRecord($fingerprint, $hour->subHours(3)->addMinutes(59), ['verdict' => Visitor::USER]);
    errorPageChecksTestRecord($fingerprint, $hour->subHours(2)->addSecond(), ['verdict' => Visitor::POSSIBLE_BOT]);
    $timeline = Hiccup::getInstance()->getInbox()->getTimeline($id);

    expect($timeline['unit'])->toBe('hour')
        ->and(array_map(fn(array $bucket) => [$bucket['start']->format('Y-m-d H'), $bucket['count'], $bucket['people'], $bucket['bots']], $timeline['buckets']))->toBe([
            [$hour->subHours(3)->format('Y-m-d H'), 1, 1, 0],
            [$hour->subHours(2)->format('Y-m-d H'), 1, 0, 1],
            [$hour->subHour()->format('Y-m-d H'), 0, 0, 0],
            [$hour->format('Y-m-d H'), 0, 0, 0],
        ]);
});

// People are signed-in and likely-human visitors, and bots are known and possible bots, wherever a split is shown.
it('counts people and bots the same way in the chart, the breakdown, the filters and the dashboard widget', function() {
    $fingerprint = sha1('checks-people-bots');
    $at = CarbonImmutable::now('UTC')->subMinutes(5);
    $member = occurrencesTestUser();
    $id = errorPageChecksTestRecord($fingerprint, $at, ['verdict' => Visitor::USER, 'user' => new UserContext((int)$member->id)]);

    foreach ([Visitor::LIKELY_HUMAN, Visitor::LIKELY_HUMAN, Visitor::BOT, Visitor::POSSIBLE_BOT, Visitor::POSSIBLE_BOT, Visitor::POSSIBLE_BOT] as $verdict) {
        errorPageChecksTestRecord($fingerprint, $at, ['verdict' => $verdict]);
    }

    $inbox = Hiccup::getInstance()->getInbox();
    $timeline = $inbox->getTimeline($id);
    $visitors = $inbox->getSummary($id)['users']['visitors'];
    $widget = $inbox->getWidgetData('24h', 'count', 5);

    expect(array_sum(array_column($timeline['buckets'], 'people')))->toBe(3)
        ->and(array_sum(array_column($timeline['buckets'], 'bots')))->toBe(4)
        ->and($inbox->getSplitTotals($id))->toBe(['people' => 3, 'bots' => 4])
        ->and([$visitors['people'], $visitors['bots']])->toBe([3, 4])
        ->and([$inbox->getFilterTotal($id, ['who' => 'people']), $inbox->getFilterTotal($id, ['who' => 'bots'])])->toBe([3, 4])
        ->and([count($inbox->getOccurrences($id, ['who' => 'people'])), count($inbox->getOccurrences($id, ['who' => 'bots']))])->toBe([3, 4])
        ->and(array_sum(array_column($widget['chart']['buckets'], 'people')))->toBe(3)
        ->and(array_sum(array_column($widget['chart']['buckets'], 'bots')))->toBe(4);
});

// Credentials are masked when the request is stored, so the page, Copy as cURL, Copy for AI, MCP and the GitHub draft only ever read the masked copy.
it('masks every credential of a sign-in callback on the page and in each export from it, and keeps the personal data for a viewer who may see it', function() {
    $id = errorPageChecksTestRecord(sha1('checks-callback'), CarbonImmutable::now('UTC')->subMinutes(5), [
        'url' => 'https://example.test/sso/callback?code=synthCode1&state=synthState1&id_token=synthIdToken1&page=2',
        'request' => errorPageChecksTestCallback(),
    ]);
    $occurrenceId = errorPageChecksTestIds($id)[0];
    $viewer = occurrencesTestViewer([ErrorsController::PERMISSION_VIEW_REQUEST, ErrorsController::PERMISSION_VIEW_USERS]);
    Hiccup::getInstance()->getSettings()->mcpIncludeRequestDetails = true;
    $this->actingAs($viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;
    $curl = (string)occurrencesTestAttr($html, '//*[contains(@class, "hc-request-curl")]', 'data-hc-copy-text')[0];
    $prompt = Hiccup::getInstance()->getAiPrompt()->build($id, $occurrenceId, $viewer);
    $mcp = Json::encode(Hiccup::getInstance()->getAiPrompt()->forMcp($id, $occurrenceId, $viewer));
    $draft = Hiccup::getInstance()->getIssues()->draftFor($id, true, true, true);
    $stored = (string)(new Query())->select('request')->from(OccurrenceRecord::tableName())->where(['id' => $occurrenceId])->scalar();

    foreach (ERROR_PAGE_CHECKS_TEST_SECRETS as $secret) {
        expect($stored)->not->toContain($secret)
            ->and($html)->not->toContain($secret)
            ->and($curl)->not->toContain($secret)
            ->and($prompt['text'])->not->toContain($secret)
            ->and($mcp)->not->toContain($secret)
            ->and($draft->body)->not->toContain($secret);
    }

    expect($prompt['included'])->toContain('request headers', 'request body')
        ->and($curl)->toContain('page=2')
        ->and($curl)->not->toContain('Referer', 'X-Original-URL', 'Authorization', 'Cookie', 'X-Api-Key')
        ->and($html)->toContain('ORD-1', 'Siobhan Synthetic', 'paid', 'block_actions', 'tab=profile');
});

it('keeps request details, users and issue drafting off the page and out of its exports without their permissions', function() {
    $member = occurrencesTestUser();
    $member->fullName = 'Ciaran Synthetic';
    expect(Craft::$app->getElements()->saveElement($member))->toBeTrue();
    $id = errorPageChecksTestRecord(sha1('checks-permissions'), CarbonImmutable::now('UTC')->subMinutes(5), [
        'user' => new UserContext((int)$member->id),
        'verdict' => Visitor::USER,
        'request' => errorPageChecksTestCallback(),
    ]);
    $occurrenceId = errorPageChecksTestIds($id)[0];
    $settings = Hiccup::getInstance()->getSettings();
    $settings->githubEnabled = true;
    $settings->mcpIncludeRequestDetails = true;
    $viewer = occurrencesTestViewer();
    $this->actingAs($viewer);

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;
    $pane = errorPageChecksTestPane('id=' . $id);
    $prompt = Hiccup::getInstance()->getAiPrompt()->build($id, $occurrenceId, $viewer);
    $mcp = Hiccup::getInstance()->getAiPrompt()->forMcp($id, $occurrenceId, $viewer);

    expect(occurrencesTestXpath($html . $pane, '//*[contains(@class, "hc-request-curl")] | //*[@id="hc-request-headers"] | //*[@id="hc-request-body"]'))->toBe([])
        ->and($html . $pane)->not->toContain('Ciaran Synthetic', 'ORD-1')
        ->and(occurrencesTestXpath($html, '//*[@data-hc-create-issue]'))->toBe([])
        ->and(occurrencesTestXpath($html, '//*[@data-hc-copy-ai]'))->toHaveCount(1)
        ->and($prompt['included'])->not->toContain('request headers', 'request body')
        ->and($prompt['text'])->not->toContain('ORD-1')
        ->and(Json::encode($mcp))->not->toContain('ORD-1', 'Ciaran Synthetic')
        ->and($mcp['occurrence'])->not->toHaveKey('userId')
        ->and(fn() => $this->http('get', 'actions/hiccup/issues/draft?id=' . $id)->addHeader('Accept', 'application/json')->send())->toThrow(ForbiddenHttpException::class);
});

// Erasing a person reaches every part of the error page that holds them: their occurrences with the request, headers and query each carries, their affected-user row, and tags holding their address.
it('leaves nothing of an erased user on the error page, and nothing of them in the erasure log', function() {
    $member = occurrencesTestUser();
    $member->fullName = 'Niamh Erasable';
    expect(Craft::$app->getElements()->saveElement($member))->toBeTrue();
    $email = (string)$member->email;
    $fingerprint = sha1('checks-erasure');
    $now = CarbonImmutable::now('UTC');
    $url = 'https://example.test/account?email=' . rawurlencode($email);
    $request = RequestSnapshot::build('POST', $url, ['X-Forwarded-For' => '203.0.113.9'], null, ['fullName' => 'Niamh Erasable', 'phone' => '+353 1 555 0100'], [], 'Mozilla/5.0');
    $id = errorPageChecksTestRecord($fingerprint, $now->subMinutes(20), ['user' => new UserContext((int)$member->id, plan: 'Gold'), 'verdict' => Visitor::USER, 'request' => $request, 'url' => $url]);
    errorPageChecksTestRecord($fingerprint, $now->subMinutes(10));
    Db::insert(ErrorTagRecord::tableName(), ['errorId' => $id, 'tagKey' => 'form-page', 'tagValue' => '/account/' . $email, 'count' => 1]);

    Hiccup::getInstance()->getRetention()->eraseUserOnRequest((int)$member->id);
    Hiccup::getInstance()->getRetention()->eraseByEmail($email, ErasureLog::INITIATED_CONSOLE);

    $this->actingAs(occurrencesTestViewer([ErrorsController::PERMISSION_VIEW_USERS, ErrorsController::PERMISSION_VIEW_REQUEST]));
    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;
    $filtered = $this->get('admin/hiccup/errors/' . $id . '?occurrences=user:' . $member->id)->assertOk()->content;
    $log = Json::encode((new Query())->from(ErasureLog::TABLE)->all());

    expect($html . $filtered)->not->toContain('Niamh Erasable', $email, rawurlencode($email), '+353 1 555 0100', '203.0.113.9', 'Gold')
        ->and((int)(new Query())->from(OccurrenceRecord::tableName())->where(['userId' => $member->id])->count())->toBe(0)
        ->and((int)(new Query())->from(ErrorUserRecord::tableName())->where(['userId' => $member->id])->count())->toBe(0)
        ->and((int)(new Query())->from(ErrorTagRecord::tableName())->where(['like', 'tagValue', $email])->count())->toBe(0)
        ->and($log)->not->toContain($email)
        ->and((int)(new Query())->from(ErasureLog::TABLE)->where(['userId' => $member->id])->count())->toBe(0);
});
