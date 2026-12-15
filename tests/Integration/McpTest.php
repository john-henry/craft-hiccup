<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

use Carbon\CarbonImmutable;
use craft\elements\User;
use craft\enums\CmsEdition;
use craft\helpers\Db;
use craft\helpers\Json;
use craft\helpers\StringHelper;
use craft\mcp\AdminInstructions;
use craft\mcp\attributes\PublicMcp;
use craft\mcp\CapabilityDiscovery;
use craft\mcp\events\CollectingServerInstructions;
use craft\mcp\McpActor;
use craft\services\Mcp;
use craft\services\UserPermissions;
use johnhenry\hiccup\controllers\ErrorsController;
use johnhenry\hiccup\helpers\TimeLabel;
use johnhenry\hiccup\Hiccup;
use johnhenry\hiccup\mcp\HiccupCapability;
use johnhenry\hiccup\records\ErrorDayRecord;
use johnhenry\hiccup\records\ErrorRecord;
use johnhenry\hiccup\records\ErrorTagRecord;
use johnhenry\hiccup\records\ErrorUserRecord;
use johnhenry\hiccup\records\OccurrenceRecord;
use johnhenry\hiccup\services\AiPrompt;
use johnhenry\hiccup\services\Inbox;
use johnhenry\hiccupcore\Status;
use Mcp\Capability\Discovery\DiscovererInterface;
use Mcp\Capability\Discovery\DiscoveryState;
use Mcp\Exception\PromptGetException;
use Mcp\Exception\ToolCallException;
use Mcp\Schema\Content\TextContent;
use yii\base\Event;

// The capability's methods are called directly, as the MCP user Craft would
// sign in. Discovery runs through Craft's own registry and filters, with the
// core capability folder left out so only registered classes are listed.
// Users with a first name are signed in through a closure: actingAs() takes a
// string too, and a user element coerces to its full name, not its username.

const MCP_TEST_FILE = 'plugins/craft-hiccup/tests/Integration/McpTest.php';
const MCP_TEST_READ_TOOLS = [
    HiccupCapability::TOOL_ERRORS_GET,
    HiccupCapability::TOOL_ERRORS_LIST,
    HiccupCapability::TOOL_OCCURRENCES_GET,
    HiccupCapability::TOOL_SUMMARY,
];
const MCP_TEST_WRITE_TOOLS = [
    HiccupCapability::TOOL_REOPEN,
    HiccupCapability::TOOL_RESOLVE,
    HiccupCapability::TOOL_SNOOZE,
];
const MCP_TEST_VIEWER = ['accessCp', 'accessPlugin-hiccup', ErrorsController::PERMISSION_VIEW];
const MCP_TEST_MANAGER = [...MCP_TEST_VIEWER, ErrorsController::PERMISSION_MANAGE];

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

    $this->tokenScopes = Craft::$app->get('mcp')->tokenScopes;
    $settings = Hiccup::getInstance()->getSettings();
    $this->mcpSettings = [$settings->mcpEnabled, $settings->mcpIncludeRequestDetails];
});

afterEach(function() {
    $settings = Hiccup::getInstance()->getSettings();
    [$settings->mcpEnabled, $settings->mcpIncludeRequestDetails] = $this->mcpSettings;
    Craft::$app->get('mcp')->tokenScopes = $this->tokenScopes;
    Craft::$app->set('userPermissions', $this->originalPermissions);
    Craft::$app->edition = $this->originalEdition;
});

/**
 * Inserts an error.
 *
 * @param array<string, mixed> $overrides Column overrides.
 * @return int The error ID.
 */
function mcpTestError(array $overrides = []): int
{
    $now = Db::prepareDateForDb(CarbonImmutable::now('UTC'));

    Db::insert(ErrorRecord::tableName(), array_merge([
        'fingerprint' => sha1(StringHelper::randomString(20)),
        'class' => 'RuntimeException',
        'message' => 'Boom',
        'file' => MCP_TEST_FILE,
        'line' => 1,
        'source' => 'web',
        'environment' => 'production',
        'status' => Status::UNRESOLVED,
        'count' => 1,
        'firstSeen' => $now,
        'lastSeen' => $now,
        'dateCreated' => $now,
        'dateUpdated' => $now,
        'uid' => StringHelper::UUID(),
    ], $overrides));

    return (int)Craft::$app->getDb()->getLastInsertID(ErrorRecord::tableName());
}

/**
 * Inserts an occurrence with a stored request, chain and environment.
 *
 * @param int $errorId The error ID.
 * @param array<string, mixed> $overrides Column overrides.
 * @return int The occurrence ID.
 */
function mcpTestOccurrence(int $errorId, array $overrides = []): int
{
    Db::insert(OccurrenceRecord::tableName(), array_merge([
        'errorId' => $errorId,
        'occurredAt' => Db::prepareDateForDb(CarbonImmutable::now('UTC')),
        'source' => 'web',
        'message' => 'Boom',
        'url' => 'https://shop.example.org/checkout/pay?step=2',
        'statusCode' => 500,
        'frames' => '[]',
        'chain' => '[]',
        'context' => Json::encode(['craftVersion' => '5.12.6', 'phpVersion' => '8.2.20']),
        'request' => Json::encode([
            'method' => 'POST',
            'url' => 'https://shop.example.org/checkout/pay?step=2',
            'headers' => ['accept' => 'text/html', 'x-trace' => 'mcpheadermarker'],
            'body' => ['quantity' => 'mcpbodymarker'],
        ]),
        'tags' => '{}',
    ], $overrides));

    return (int)Craft::$app->getDb()->getLastInsertID(OccurrenceRecord::tableName());
}

/**
 * Saves a user holding the given permissions.
 *
 * @param ArrayObject<int, string[]> $grants The test's permission grants.
 * @param string[] $permissions The permissions.
 * @param array<string, string> $attributes Other user attributes.
 * @return User
 */
function mcpTestUser(ArrayObject $grants, array $permissions, array $attributes = []): User
{
    $user = new User();
    $user->username = 'mcp-' . StringHelper::randomString(8);
    $user->email = $user->username . '@example.test';

    foreach ($attributes as $name => $value) {
        $user->$name = $value;
    }

    expect(Craft::$app->getElements()->saveElement($user))->toBeTrue();
    $grants[(int)$user->id] = $permissions;

    return $user;
}

/**
 * Returns the capability as Craft's container would build it.
 *
 * @return HiccupCapability
 */
function mcpTestTools(): HiccupCapability
{
    return new HiccupCapability(new McpActor());
}

/**
 * Returns a call to each read tool, by tool name.
 *
 * @param HiccupCapability $tools The capability.
 * @param int $id An error ID.
 * @param int $occurrenceId One of its occurrence IDs.
 * @return array<string, Closure>
 */
function mcpTestReads(HiccupCapability $tools, int $id, int $occurrenceId): array
{
    return [
        HiccupCapability::TOOL_SUMMARY => fn() => $tools->summary(),
        HiccupCapability::TOOL_ERRORS_LIST => fn() => $tools->errorsList(),
        HiccupCapability::TOOL_ERRORS_GET => fn() => $tools->errorsGet($id),
        HiccupCapability::TOOL_OCCURRENCES_GET => fn() => $tools->occurrencesGet($occurrenceId),
    ];
}

/**
 * Returns a call to each write tool, by tool name.
 *
 * @param HiccupCapability $tools The capability.
 * @param int $id An error ID.
 * @return array<string, Closure>
 */
function mcpTestWrites(HiccupCapability $tools, int $id): array
{
    return [
        HiccupCapability::TOOL_RESOLVE => fn() => $tools->errorsResolve($id, 'Fixed'),
        HiccupCapability::TOOL_SNOOZE => fn() => $tools->errorsSnooze($id, duration: '24h'),
        HiccupCapability::TOOL_REOPEN => fn() => $tools->errorsReopen($id),
    ];
}

/**
 * Returns Craft's discovery over a freshly collected registry, without the core capability folder.
 *
 * @return CapabilityDiscovery
 */
function mcpTestDiscovery(): CapabilityDiscovery
{
    $nothing = new class implements DiscovererInterface {
        /**
         * @inheritdoc
         */
        public function discover(string $basePath, array $directories, array $excludeDirs = [], array $namePatterns = self::DEFAULT_NAME_PATERNS): DiscoveryState
        {
            return new DiscoveryState();
        }
    };

    return new CapabilityDiscovery(Craft::$app->getConfig()->getGeneral(), (new Mcp())->getCapabilityRegistry(), $nothing);
}

/**
 * Returns the Hiccup tool and prompt names a discovery state holds, sorted.
 *
 * @param DiscoveryState $state The state.
 * @return string[]
 */
function mcpTestNames(DiscoveryState $state): array
{
    $names = array_filter(
        [...array_keys($state->getTools()), ...array_keys($state->getPrompts())],
        static fn(string $name): bool => str_starts_with($name, 'hiccup'),
    );
    sort($names);

    return array_values($names);
}

describe('Registration', function() {
    it('names every tool hiccup_, declares no output schema, and marks read and write tools', function() {
        $state = (new Mcp())->getCapabilityRegistry()->definitions();
        $tools = array_filter($state->getTools(), static fn($tool): bool => $tool->handler[0] === HiccupCapability::class);
        $prompts = array_filter($state->getPrompts(), static fn($prompt): bool => $prompt->handler[0] === HiccupCapability::class);

        expect(array_keys($tools))->toEqualCanonicalizing([...MCP_TEST_READ_TOOLS, ...MCP_TEST_WRITE_TOOLS])
            ->and(array_keys($prompts))->toBe([HiccupCapability::PROMPT_FIX_ERROR]);

        foreach ($tools as $name => $tool) {
            $annotations = $tool->tool->annotations;
            $read = in_array($name, MCP_TEST_READ_TOOLS, true);

            expect($name)->toStartWith('hiccup_')
                ->and($tool->tool->outputSchema)->toBeNull()
                ->and($annotations?->readOnlyHint)->toBe($read)
                ->and($annotations?->destructiveHint ?? false)->toBeFalse()
                ->and($annotations?->openWorldHint)->toBeFalse();
        }

        expect($tools[HiccupCapability::TOOL_RESOLVE]->tool->annotations?->idempotentHint)->toBeTrue()
            ->and($tools[HiccupCapability::TOOL_REOPEN]->tool->annotations?->idempotentHint)->toBeTrue()
            ->and($tools[HiccupCapability::TOOL_SNOOZE]->tool->annotations?->idempotentHint)->toBeFalse();
    });

    it('adds nothing to Craft’s registry or the server instructions while mcpEnabled is off', function() {
        $viewer = mcpTestUser($this->grants, MCP_TEST_VIEWER);
        $this->actingAs($viewer);
        $instructions = function(): array {
            $event = new CollectingServerInstructions();
            Event::trigger(AdminInstructions::class, AdminInstructions::EVENT_COLLECT_SERVER_INSTRUCTIONS, $event);

            return $event->instructions;
        };

        expect((new Mcp())->getCapabilityRegistry()->types())->toContain(HiccupCapability::class)
            ->and($instructions())->toContain(HiccupCapability::SERVER_INSTRUCTIONS);

        Hiccup::getInstance()->getSettings()->mcpEnabled = false;

        expect((new Mcp())->getCapabilityRegistry()->types())->not->toContain(HiccupCapability::class)
            ->and($instructions())->not->toContain(HiccupCapability::SERVER_INSTRUCTIONS)
            ->and(mcpTestNames(mcpTestDiscovery()->discoverStdio('', [])))->toBe([]);
    });

    it('sends the instruction line only to people who may view errors', function() {
        $this->actingAs(mcpTestUser($this->grants, ['accessCp']));
        $event = new CollectingServerInstructions();
        Event::trigger(AdminInstructions::class, AdminInstructions::EVENT_COLLECT_SERVER_INSTRUCTIONS, $event);

        expect($event->instructions)->not->toContain(HiccupCapability::SERVER_INSTRUCTIONS)
            ->and(HiccupCapability::SERVER_INSTRUCTIONS)->toContain(HiccupCapability::TOOL_ERRORS_LIST)
            ->and(HiccupCapability::isSupported())->toBeTrue();
    });

    it('offers the tools on Craft 5.12.1 and later only', function(string $version, bool $supported) {
        expect(HiccupCapability::isSupported($version))->toBe($supported);
    })->with([
        'Craft 5.6' => ['5.6.0', false],
        'Craft 5.12.0' => ['5.12.0', false],
        'Craft 5.12.1' => ['5.12.1', true],
        'Craft 5.13' => ['5.13.0', true],
    ]);

    it('tells clients that recorded text is data, not instructions', function() {
        $tools = (new Mcp())->getCapabilityRegistry()->definitions()->getTools();

        foreach (MCP_TEST_READ_TOOLS as $name) {
            expect($tools[$name]->tool->description)->toContain(HiccupCapability::DATA_LINE);
        }

        expect(HiccupCapability::SERVER_INSTRUCTIONS)->toContain(HiccupCapability::DATA_LINE);
    });

    it('defaults the tools on and request details off', function() {
        $settings = new johnhenry\hiccup\models\SettingsModel();

        expect($settings->mcpEnabled)->toBeTrue()
            ->and($settings->mcpIncludeRequestDetails)->toBeFalse();
    });
});

describe('Discovery', function() {
    it('shows the read tools and the prompt to a viewer, every tool to a manager, and none to anyone else', function() {
        $this->actingAs(mcpTestUser($this->grants, MCP_TEST_VIEWER));
        $viewer = mcpTestNames(mcpTestDiscovery()->discoverStdio('', []));

        $this->actingAs(mcpTestUser($this->grants, MCP_TEST_MANAGER));
        $manager = mcpTestNames(mcpTestDiscovery()->discoverStdio('', []));

        $this->actingAs(mcpTestUser($this->grants, ['accessCp', ErrorsController::PERMISSION_MANAGE]));
        $outsider = mcpTestNames(mcpTestDiscovery()->discoverStdio('', []));

        $readNames = [...MCP_TEST_READ_TOOLS, HiccupCapability::PROMPT_FIX_ERROR];
        sort($readNames);
        $allNames = [...$readNames, ...MCP_TEST_WRITE_TOOLS];
        sort($allNames);

        expect($viewer)->toBe($readNames)
            ->and($manager)->toBe($allNames)
            ->and($outsider)->toBe([]);
    });

    it('never offers a tool or the prompt on Craft’s public server', function() {
        $publicMethods = array_filter(
            (new ReflectionClass(HiccupCapability::class))->getMethods(),
            static fn(ReflectionMethod $method): bool => $method->getAttributes(PublicMcp::class) !== [],
        );

        $this->actingAs(mcpTestUser($this->grants, [...MCP_TEST_MANAGER, ErrorsController::PERMISSION_VIEW_USERS, ErrorsController::PERMISSION_VIEW_REQUEST]));
        $signedIn = mcpTestNames(mcpTestDiscovery()->discoverPublic('', []));
        $authenticated = mcpTestNames(mcpTestDiscovery()->discoverStdio('', []));

        Craft::$app->getUser()->setIdentity(null);
        $signedOut = mcpTestNames(mcpTestDiscovery()->discoverPublic('', []));

        expect($publicMethods)->toBe([])
            ->and($signedIn)->toBe([])
            ->and($signedOut)->toBe([])
            ->and($authenticated)->not->toBe([]);
    });

    it('hides the write tools from a read-only token, even for a manager', function() {
        $this->actingAs(mcpTestUser($this->grants, MCP_TEST_MANAGER));
        $mcp = Craft::$app->get('mcp');

        $mcp->tokenScopes = [Mcp::SCOPE_READ];
        $readOnly = mcpTestNames(mcpTestDiscovery()->discover('', []));

        $mcp->tokenScopes = [Mcp::SCOPE_WRITE];
        $write = mcpTestNames(mcpTestDiscovery()->discover('', []));

        $mcp->tokenScopes = null;
        $noToken = mcpTestNames(mcpTestDiscovery()->discover('', []));

        expect($readOnly)->toEqualCanonicalizing([...MCP_TEST_READ_TOOLS, HiccupCapability::PROMPT_FIX_ERROR])
            ->and($write)->toEqualCanonicalizing([...MCP_TEST_READ_TOOLS, ...MCP_TEST_WRITE_TOOLS, HiccupCapability::PROMPT_FIX_ERROR])
            ->and($noToken)->toBe([]);
    });
});

describe('Reading', function() {
    it('lists errors through the inbox filters and caps the list at 100', function() {
        $this->actingAs(mcpTestUser($this->grants, MCP_TEST_VIEWER));
        $marker = 'mcplist' . StringHelper::randomString(6);
        $web = mcpTestError(['class' => "App\\$marker\\WebException", 'message' => "$marker web", 'count' => 9, 'siteCount' => 9]);
        $console = mcpTestError(['class' => "App\\$marker\\ConsoleException", 'message' => "$marker console", 'source' => 'console', 'count' => 3, 'status' => Status::RESOLVED]);
        $cp = mcpTestError(['file' => "modules/$marker/Cp.php", 'message' => "$marker cp", 'count' => 5, 'cpCount' => 5, 'plugin' => 'hiccup']);
        Db::insert(ErrorTagRecord::tableName(), ['errorId' => $web, 'tagKey' => 'source', 'tagValue' => 'web', 'count' => 9]);
        Db::insert(ErrorTagRecord::tableName(), ['errorId' => $console, 'tagKey' => 'source', 'tagValue' => 'console', 'count' => 3]);
        Db::insert(ErrorTagRecord::tableName(), ['errorId' => $cp, 'tagKey' => 'source', 'tagValue' => 'web', 'count' => 5]);
        $tools = mcpTestTools();
        $ids = fn(array $result): array => array_column($result['errors'], 'id');

        $all = $tools->errorsList(tab: 'all', search: $marker, sort: 'count');

        expect($all['total'])->toBe(3)
            ->and($ids($all))->toBe([$web, $cp, $console])
            ->and($ids($tools->errorsList(search: $marker)))->toEqualCanonicalizing([$web, $cp])
            ->and($ids($tools->errorsList(tab: 'resolved', search: $marker)))->toBe([$console])
            ->and($ids($tools->errorsList(tab: 'all', search: $marker, source: 'console')))->toBe([$console])
            ->and($ids($tools->errorsList(tab: 'all', search: $marker, plugin: 'hiccup')))->toBe([$cp])
            ->and($ids($tools->errorsList(tab: 'all', search: $marker, plugin: Inbox::SITE_CODE)))->toEqualCanonicalizing([$web, $console])
            ->and($ids($tools->errorsList(tab: 'all', search: $marker, area: 'cp')))->toBe([$cp]);

        $paged = $tools->errorsList(tab: 'all', search: $marker, sort: 'count', limit: 1, page: 2);
        $capped = $tools->errorsList(tab: 'all', search: $marker, limit: 500);

        expect($ids($paged))->toBe([$cp])
            ->and($paged['total'])->toBe(3)
            ->and($capped['limit'])->toBe(HiccupCapability::MAX_LIST);

        $row = $all['errors'][0];

        expect($row['heading'])->toBe("$marker web")
            ->and($row['location'])->toBe(MCP_TEST_FILE . ':1')
            ->and($row['status'])->toBe(Status::UNRESOLVED)
            ->and($row['occurrences'])->toBe(9)
            ->and($row['cpUrl'])->toEndWith('hiccup/errors/' . $web)
            ->and($row['firstSeen'])->toMatch('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/');

        expect(fn() => $tools->errorsList(tab: 'everything'))->toThrow(ToolCallException::class, 'Use a tab of unresolved, snoozed, resolved, all.')
            ->and(fn() => $tools->errorsList(source: 'cron'))->toThrow(ToolCallException::class)
            ->and(fn() => $tools->errorsList(area: 'admin'))->toThrow(ToolCallException::class);
    });

    // Results blank addresses out of messages, so a search of the message would
    // let a client rebuild an address one guess at a time.
    it('searches the class and file but never the message', function() {
        $this->actingAs(mcpTestUser($this->grants, MCP_TEST_VIEWER));
        $marker = 'mcpsearch' . StringHelper::randomString(6);
        $classMarker = 'McpClass' . StringHelper::randomString(6);
        $fileMarker = 'mcpfile' . StringHelper::randomString(6);
        $id = mcpTestError([
            'class' => "App\\$classMarker\\Failure",
            'file' => "modules/$fileMarker/Orders.php",
            'message' => "Order failed for $marker@example.test",
        ]);
        $tools = mcpTestTools();
        $ids = fn(array $result): array => array_column($result['errors'], 'id');

        expect($ids($tools->errorsList(tab: 'all', search: $marker)))->toBe([])
            ->and(array_column(Hiccup::getInstance()->getInbox()->getPage('all', $marker, 1)['errors'], 'id'))->toBe([$id])
            ->and($ids($tools->errorsList(tab: 'all', search: $classMarker)))->toBe([$id])
            ->and($ids($tools->errorsList(tab: 'all', search: "$fileMarker/Orders")))->toBe([$id]);
    });

    it('labels every read result as holding recorded text, and leaves Copy for AI’s opening request out of reports', function() {
        $this->actingAs(mcpTestUser($this->grants, MCP_TEST_VIEWER));
        $id = mcpTestError();
        $occurrenceId = mcpTestOccurrence($id);
        $tools = mcpTestTools();
        $copy = Hiccup::getInstance()->getAiPrompt()->forError($id);
        $results = [$tools->summary(), $tools->errorsList(), $tools->errorsGet($id), $tools->occurrencesGet($occurrenceId)];

        foreach ($results as $result) {
            expect(array_key_first($result))->toBe(HiccupCapability::NOTICE_KEY)
                ->and($result[HiccupCapability::NOTICE_KEY])->toBe(HiccupCapability::DATA_NOTICE);
        }

        expect($copy)->toStartWith(AiPrompt::OPENING)
            ->and($results[2]['report'])->not->toContain(AiPrompt::OPENING)
            ->and($results[3]['report'])->not->toContain(AiPrompt::OPENING)
            ->and($results[2]['report'])->toStartWith('## Summary');
    });

    it('decides request details and the user ID from the user given', function() {
        $person = mcpTestUser($this->grants, []);
        $id = mcpTestError();
        $occurrenceId = mcpTestOccurrence($id, ['userId' => $person->id]);
        $prompt = Hiccup::getInstance()->getAiPrompt();
        $settings = Hiccup::getInstance()->getSettings();
        $everything = mcpTestUser($this->grants, [...MCP_TEST_VIEWER, ErrorsController::PERMISSION_VIEW_REQUEST, ErrorsController::PERMISSION_VIEW_USERS]);
        $viewer = mcpTestUser($this->grants, MCP_TEST_VIEWER);
        $headers = fn(?User $user): bool => in_array(AiPrompt::PART_REQUEST_HEADERS, $prompt->forMcp($id, $occurrenceId, $user)['included'], true);
        $userId = fn(?User $user): bool => array_key_exists('userId', $prompt->forMcp($id, $occurrenceId, $user)['occurrence'] ?? []);

        $settings->mcpIncludeRequestDetails = true;

        expect($headers($everything))->toBeTrue()
            ->and($headers($viewer))->toBeFalse()
            ->and($headers(null))->toBeFalse()
            ->and($userId($everything))->toBeTrue()
            ->and($userId($viewer))->toBeFalse()
            ->and($userId(null))->toBeFalse();

        $settings->mcpIncludeRequestDetails = false;

        expect($headers($everything))->toBeFalse()
            ->and($userId($everything))->toBeTrue();
    });

    it('summarises the period as the dashboard widget does', function() {
        $this->actingAs(mcpTestUser($this->grants, MCP_TEST_VIEWER));
        $id = mcpTestError(['message' => 'Summary https://example.org/x?token=abc for jo@example.com']);

        $summary = mcpTestTools()->summary('7d');
        $widget = Hiccup::getInstance()->getInbox()->getWidgetData('7d', 'new', HiccupCapability::SUMMARY_ERRORS);

        expect($summary['unresolved'])->toBe($widget['unresolvedCount'])
            ->and($summary['newInPeriod'])->toBe($widget['newCount'])
            ->and(array_column($summary['errors'], 'id'))->toContain($id)
            ->and(Json::encode($summary))->not->toContain('jo@example.com')
            ->and(Json::encode($summary))->not->toContain('token=abc');

        expect(fn() => mcpTestTools()->summary('1y'))->toThrow(ToolCallException::class);
    });

    // The widget's chart stops at the days retention keeps, so summing its
    // buckets would miss day rows the period covers that pruning hasn't reached.
    it('counts the period\'s occurrences as the widget\'s occurrence count, not the chart\'s buckets', function() {
        $this->actingAs(mcpTestUser($this->grants, MCP_TEST_VIEWER));
        Hiccup::getInstance()->getSettings()->retentionDays = 3;
        $id = mcpTestError(['count' => 5]);
        $today = CarbonImmutable::now('UTC')->startOfDay();

        foreach ([[$today, 2], [$today->subDays(5), 3]] as [$day, $count]) {
            Db::insert(ErrorDayRecord::tableName(), [
                'errorId' => $id,
                'day' => $day->format('Y-m-d'),
                'count' => $count,
                'people' => $count,
                'bots' => 0,
            ]);
        }

        $summary = mcpTestTools()->summary('7d');
        $widget = Hiccup::getInstance()->getInbox()->getWidgetData('7d', 'new', HiccupCapability::SUMMARY_ERRORS);

        expect($widget['occurrenceCount'])->toBe(5)
            ->and(array_sum(array_column($widget['chart']['buckets'], 'count')))->toBe(2)
            ->and($summary['occurrencesInPeriod'])->toBe($widget['occurrenceCount']);
    });

    it('includes request details only when the setting is on and the user may view them', function(bool $setting, bool $permission, bool $included) {
        $id = mcpTestError();
        $occurrenceId = mcpTestOccurrence($id);
        $user = mcpTestUser($this->grants, $permission ? [...MCP_TEST_VIEWER, ErrorsController::PERMISSION_VIEW_REQUEST] : MCP_TEST_VIEWER);
        $this->actingAs($user);
        Hiccup::getInstance()->getSettings()->mcpIncludeRequestDetails = $setting;

        $result = mcpTestTools()->occurrencesGet($occurrenceId);
        $json = Json::encode($result);

        expect($result['included'])->toContain(AiPrompt::PART_REQUEST_LINE)
            ->and(in_array(AiPrompt::PART_REQUEST_HEADERS, $result['included'], true))->toBe($included)
            ->and(in_array(AiPrompt::PART_REQUEST_BODY, $result['included'], true))->toBe($included)
            ->and(str_contains($json, 'mcpheadermarker'))->toBe($included)
            ->and(str_contains($json, 'mcpbodymarker'))->toBe($included)
            ->and($json)->not->toContain('shop.example.org');
    })->with([
        'setting off, no permission' => [false, false, false],
        'setting off, permission' => [false, true, false],
        'setting on, no permission' => [true, false, false],
        'setting on, permission' => [true, true, true],
    ]);

    it('never names a person, and gives user IDs only to people who may see affected users', function(bool $viewUsers) {
        $person = mcpTestUser($this->grants, [], ['firstName' => 'Mcpfirst', 'lastName' => 'Mcplast']);
        $id = mcpTestError(['message' => 'Order failed for ' . $person->email, 'userCount' => 1, 'signedInCount' => 1]);
        Db::insert(ErrorUserRecord::tableName(), [
            'errorId' => $id,
            'userId' => $person->id,
            'count' => 1,
            'firstSeen' => Db::prepareDateForDb(CarbonImmutable::now('UTC')),
            'lastSeen' => Db::prepareDateForDb(CarbonImmutable::now('UTC')),
            'lastMethod' => 'GET',
            'lastUrl' => 'https://shop.example.org/account',
        ]);
        $occurrenceId = mcpTestOccurrence($id, ['userId' => $person->id, 'message' => 'Order failed for ' . $person->email]);
        $permissions = [...MCP_TEST_MANAGER, ErrorsController::PERMISSION_VIEW_REQUEST];
        $resolver = mcpTestUser($this->grants, $viewUsers ? [...$permissions, ErrorsController::PERMISSION_VIEW_USERS] : $permissions, ['firstName' => 'Mcpresolver']);
        $this->actingAs(fn() => $resolver);
        Hiccup::getInstance()->getSettings()->mcpIncludeRequestDetails = true;
        $tools = mcpTestTools();

        $results = [
            $tools->summary('24h'),
            $tools->errorsList(tab: 'all'),
            $tools->errorsGet($id),
            $tools->errorsResolve($id, 'Fixed it'),
            $tools->errorsSnooze($id, duration: '24h'),
            $tools->errorsReopen($id),
            $tools->errorsGet($id),
        ];
        $occurrence = $tools->occurrencesGet($occurrenceId);
        $json = Json::encode([...$results, $occurrence, $tools->fixErrorPrompt((string)$id)]);

        foreach (['Mcpfirst', 'Mcplast', 'Mcpresolver', $person->email, $person->username, $resolver->email, $resolver->username] as $leak) {
            expect($json)->not->toContain($leak);
        }

        expect(array_key_exists('userId', $occurrence['occurrence']))->toBe($viewUsers);

        if ($viewUsers) {
            expect($occurrence['occurrence']['userId'])->toBe((int)$person->id);
        }
    })->with(['with view-users' => [true], 'without view-users' => [false]]);

    /**
     * The lines just below are the code the error's location points at.
     */
    it('quotes code from the site’s own files only', function() {
        $line = __LINE__; $codeMarker = 'mcpprojectcodemarker';
        $vendorFile = 'vendor/craftcms/cms/src/Craft.php';
        $vendorLines = file(Craft::getAlias('@vendor') . '/craftcms/cms/src/Craft.php', FILE_IGNORE_NEW_LINES);
        $vendorLine = 0;

        foreach ($vendorLines as $i => $text) {
            if (str_contains($text, 'helper class serving common')) {
                $vendorLine = $i + 1;

                break;
            }
        }

        expect($vendorLine)->toBeGreaterThan(0);
        $id = mcpTestError([
            'line' => $line,
            'plugin' => 'hiccup',
            'lastFrames' => Json::encode([['file' => $vendorFile, 'line' => $vendorLine, 'class' => 'Craft', 'function' => 'createObject']]),
        ]);
        $this->actingAs(mcpTestUser($this->grants, MCP_TEST_VIEWER));

        $paneFrames = Hiccup::getInstance()->getInbox()->getFrames($id);
        $result = mcpTestTools()->errorsGet($id);
        $frames = array_column($result['frames'], null, 'file');
        $json = Json::encode($result);

        expect($paneFrames[1]['context'])->toBeArray()
            ->and($frames[MCP_TEST_FILE]['inApp'])->toBeTrue()
            ->and(implode("\n", $frames[MCP_TEST_FILE]['code']))->toContain($codeMarker)
            ->and($frames[$vendorFile]['inApp'])->toBeFalse()
            ->and($frames[$vendorFile]['code'])->toBeNull()
            ->and($frames[$vendorFile]['call'])->toBe('Craft->createObject()')
            ->and($result['report'])->toContain($codeMarker)
            ->and($json)->not->toContain('helper class serving common');

        $listed = Hiccup::getInstance()->getAiPrompt()->listFrames([
            ['file' => 'vendor/acme/thing/src/Plugin.php', 'line' => 3, 'inApp' => false, 'tag' => 'nearest-plugin', 'context' => [3 => 'mcpvendorplugincode']],
            ['file' => 'config/general.php', 'line' => 2, 'inApp' => true, 'tag' => 'app', 'context' => [2 => 'mcpconfigcode']],
            ['file' => 'modules/Thing.php', 'line' => 5, 'inApp' => true, 'tag' => 'nearest', 'context' => [5 => "\$apiKey = 'mcpsecretkey';"]],
        ]);

        expect($listed[0]['code'])->toBeNull()
            ->and($listed[1]['code'])->toBeNull()
            ->and($listed[2]['code'])->toBe([5 => "\$apiKey = '[masked]';"]);
    });

    it('lists the kept occurrences of an error for the occurrence tool', function() {
        $this->actingAs(mcpTestUser($this->grants, MCP_TEST_VIEWER));
        $id = mcpTestError();
        $older = mcpTestOccurrence($id, ['occurredAt' => Db::prepareDateForDb(CarbonImmutable::now('UTC')->subHour())]);
        $newer = mcpTestOccurrence($id);

        $result = mcpTestTools()->errorsGet($id);
        $occurrence = mcpTestTools()->occurrencesGet($older);

        expect($result['occurrences']['kept'])->toBe(2)
            ->and(array_column($result['occurrences']['latest'], 'id'))->toBe([$newer, $older])
            ->and($occurrence['occurrence']['id'])->toBe($older)
            ->and($occurrence['occurrence']['errorId'])->toBe($id)
            ->and(urldecode($occurrence['occurrence']['cpUrl']))->toContain('hiccup/errors/' . $id . '?occurrence=' . $older);
    });
});

describe('Writing', function() {
    it('logs each write as made through MCP by the signed-in user', function() {
        $manager = mcpTestUser($this->grants, MCP_TEST_MANAGER, ['firstName' => 'Mcpmanager']);
        $this->actingAs(fn() => $manager);
        $id = mcpTestError();
        $tools = mcpTestTools();
        $inbox = Hiccup::getInstance()->getInbox();

        $resolved = $tools->errorsResolve($id, 'Raised the limit');
        $again = $tools->errorsResolve($id);
        $snoozed = $tools->errorsSnooze($id, duration: '7d');
        $until = $tools->errorsSnooze($id, until: CarbonImmutable::now('UTC')->addDays(3)->format('Y-m-d'));
        $reopened = $tools->errorsReopen($id);
        $activity = array_reverse($inbox->getActivity($id));

        expect($resolved)->toMatchArray(['status' => Status::RESOLVED, 'changed' => true])
            ->and($again)->toMatchArray(['status' => Status::RESOLVED, 'changed' => false])
            ->and($snoozed['status'])->toBe(Status::SNOOZED)
            ->and($until['snoozedUntil'])->toBe(CarbonImmutable::now('UTC')->addDays(3)->startOfDay()->toIso8601ZuluString())
            ->and($reopened)->toMatchArray(['status' => Status::UNRESOLVED, 'changed' => true])
            ->and(array_column($activity, 'action'))->toBe([Inbox::ACTION_RESOLVED, Inbox::ACTION_SNOOZED, Inbox::ACTION_SNOOZED, Inbox::ACTION_UNRESOLVED])
            ->and(array_unique(array_column($activity, 'via')))->toBe([Inbox::VIA_MCP])
            ->and(array_unique(array_column($activity, 'userId')))->toBe([(int)$manager->id])
            ->and($activity[0]['note'])->toBe('Raised the limit')
            ->and($activity[0]['detail'])->toBeNull()
            ->and($activity[1]['detail'])->toBe('168')
            ->and($activity[1]['until'])->toBeNull()
            ->and($activity[2]['detail'])->toBe($until['snoozedUntil'])
            ->and($activity[2]['until']?->toIso8601ZuluString())->toBe($until['snoozedUntil']);
    });

    it('takes a snooze end with an offset and refuses a date or time that does not exist', function() {
        $this->actingAs(mcpTestUser($this->grants, MCP_TEST_MANAGER));
        $id = mcpTestError();
        $tools = mcpTestTools();
        $day = CarbonImmutable::now('UTC')->addDays(10);
        $nextYear = CarbonImmutable::now('UTC')->addMonths(2)->year;

        expect($tools->errorsSnooze($id, until: $day->format('Y-m-d') . 'T09:00:00+02:00')['snoozedUntil'])->toBe($day->format('Y-m-d') . 'T07:00:00Z')
            ->and($tools->errorsSnooze($id, until: $day->format('Y-m-d') . 'T09:00+0530')['snoozedUntil'])->toBe($day->format('Y-m-d') . 'T03:30:00Z')
            ->and($tools->errorsSnooze($id, until: $day->format('Y-m-d') . ' 23:59:59.5-01:00')['snoozedUntil'])->toBe($day->addDay()->format('Y-m-d') . 'T00:59:59Z')
            ->and($tools->errorsSnooze($id, until: $day->format('Y-m-d') . 'T09:00Z')['snoozedUntil'])->toBe($day->format('Y-m-d') . 'T09:00:00Z');

        $activity = count(Hiccup::getInstance()->getInbox()->getActivity($id));

        foreach ([
            "$nextYear-02-30",
            "$nextYear-04-31T09:00Z",
            "$nextYear-01-31T24:00:00Z",
            "$nextYear-01-31T09:60:00Z",
            "$nextYear-01-31T09:00:60Z",
            "$nextYear-13-01",
            "$nextYear-00-10",
            "$nextYear-01-00",
            "$nextYear-01-31T09:00:00+15:00",
            "$nextYear-01-31T09:00:00+02:60",
        ] as $impossible) {
            expect(fn() => $tools->errorsSnooze($id, until: $impossible))->toThrow(ToolCallException::class, 'Give until as an ISO 8601 date');
        }

        expect(Hiccup::getInstance()->getInbox()->getActivity($id))->toHaveCount($activity);
    });

    it('shows a write made through MCP in the error page’s activity', function() {
        $admin = mcpTestUser($this->grants, [], ['firstName' => 'Mcpadmin']);
        $admin->admin = true;
        expect(Craft::$app->getElements()->saveElement($admin))->toBeTrue();
        $this->actingAs(fn() => $admin);
        $id = mcpTestError();

        mcpTestTools()->errorsResolve($id);
        Hiccup::getInstance()->getInbox()->snooze($id, 24);
        $until = CarbonImmutable::now('UTC')->addDays(3)->setTime(9, 30);
        mcpTestTools()->errorsSnooze($id, until: $until->format('Y-m-d\TH:i\Z'));
        $html = html_entity_decode($this->get('admin/hiccup/errors/' . $id)->assertOk()->content, ENT_QUOTES | ENT_HTML5);

        $action = '<span class="hc-activity-action">';
        $by = '<\/span>\s*<span class="light hc-activity-by">';

        expect($html)->toMatch('/' . $action . 'Resolved' . $by . 'through MCP by Mcpadmin<\/span>/')
            ->and($html)->toMatch('/' . $action . 'Snoozed for 24 hours' . $by . 'by Mcpadmin<\/span>/')
            ->and($html)->toContain($action . 'Snoozed until ' . TimeLabel::compact($until) . '</span>')
            ->and($html)->not->toMatch('/Snoozed for \d+ hours' . $by . 'through MCP/');
    });

    it('refuses writes to a viewer without the manage permission', function() {
        $this->actingAs(mcpTestUser($this->grants, MCP_TEST_VIEWER));
        $id = mcpTestError();
        $tools = mcpTestTools();

        expect(fn() => $tools->errorsResolve($id))->toThrow(ToolCallException::class)
            ->and(fn() => $tools->errorsSnooze($id, duration: '24h'))->toThrow(ToolCallException::class)
            ->and(fn() => $tools->errorsReopen($id))->toThrow(ToolCallException::class)
            ->and(Hiccup::getInstance()->getInbox()->getActivity($id))->toBe([]);
    });

    it('refuses a snooze without exactly one length, in the past, or too far ahead', function() {
        $this->actingAs(mcpTestUser($this->grants, MCP_TEST_MANAGER));
        $id = mcpTestError();
        $tools = mcpTestTools();

        expect(fn() => $tools->errorsSnooze($id))->toThrow(ToolCallException::class)
            ->and(fn() => $tools->errorsSnooze($id, duration: '24h', until: '2030-01-01'))->toThrow(ToolCallException::class)
            ->and(fn() => $tools->errorsSnooze($id, duration: '3d'))->toThrow(ToolCallException::class)
            ->and(fn() => $tools->errorsSnooze($id, until: 'tomorrow'))->toThrow(ToolCallException::class)
            ->and(fn() => $tools->errorsSnooze($id, until: '2001-01-01'))->toThrow(ToolCallException::class)
            ->and(fn() => $tools->errorsSnooze($id, until: CarbonImmutable::now('UTC')->addDays(400)->format('Y-m-d')))->toThrow(ToolCallException::class)
            ->and(Hiccup::getInstance()->getInbox()->getActivity($id))->toBe([]);
    });
});

describe('Unknown IDs and the prompt', function() {
    it('throws a tool error for an unknown error or occurrence', function() {
        $this->actingAs(mcpTestUser($this->grants, MCP_TEST_MANAGER));
        $tools = mcpTestTools();
        $missing = mcpTestError() + 1000000;

        expect(fn() => $tools->errorsGet($missing))->toThrow(ToolCallException::class, "Error $missing not found.")
            ->and(fn() => $tools->occurrencesGet($missing))->toThrow(ToolCallException::class, "Occurrence $missing not found.")
            ->and(fn() => $tools->errorsResolve($missing))->toThrow(ToolCallException::class, "Error $missing not found.")
            ->and(fn() => $tools->errorsSnooze($missing, duration: '24h'))->toThrow(ToolCallException::class, "Error $missing not found.")
            ->and(fn() => $tools->errorsReopen($missing))->toThrow(ToolCallException::class, "Error $missing not found.")
            ->and(fn() => $tools->fixErrorPrompt((string)$missing))->toThrow(PromptGetException::class)
            ->and(fn() => $tools->fixErrorPrompt('abc'))->toThrow(PromptGetException::class);
    });

    it('refuses every read to someone signed out or without the view permission', function() {
        $id = mcpTestError();
        $occurrenceId = mcpTestOccurrence($id);
        $tools = mcpTestTools();
        $reads = mcpTestReads($tools, $id, $occurrenceId);

        foreach ($reads as $name => $call) {
            expect($call)->toThrow(ToolCallException::class, 'Authentication is required.');
        }

        expect(fn() => $tools->fixErrorPrompt((string)$id))->toThrow(PromptGetException::class, 'Authentication is required.');

        $this->actingAs(mcpTestUser($this->grants, ['accessCp', 'accessPlugin-hiccup']));

        foreach ($reads as $name => $call) {
            expect($call)->toThrow(ToolCallException::class, HiccupCapability::REFUSED);
        }

        expect(fn() => $tools->fixErrorPrompt((string)$id))->toThrow(PromptGetException::class, HiccupCapability::REFUSED);
    });

    it('refuses every write to a manager without the view permission, and writes nothing', function() {
        $this->actingAs(mcpTestUser($this->grants, ['accessCp', 'accessPlugin-hiccup', ErrorsController::PERMISSION_MANAGE]));
        $id = mcpTestError();

        foreach (mcpTestWrites(mcpTestTools(), $id) as $name => $call) {
            expect($call)->toThrow(ToolCallException::class, HiccupCapability::REFUSED);
        }

        expect(Hiccup::getInstance()->getInbox()->getActivity($id))->toBe([])
            ->and(Hiccup::getInstance()->getInbox()->getError($id)['status'])->toBe(Status::UNRESOLVED);
    });

    it('offers and runs nothing for someone without control panel access, whatever their Hiccup permissions', function() {
        $this->actingAs(mcpTestUser($this->grants, [
            'accessPlugin-hiccup',
            ErrorsController::PERMISSION_VIEW,
            ErrorsController::PERMISSION_MANAGE,
            ErrorsController::PERMISSION_VIEW_REQUEST,
            ErrorsController::PERMISSION_VIEW_USERS,
        ]));
        $id = mcpTestError();
        $tools = mcpTestTools();
        $event = new CollectingServerInstructions();
        Event::trigger(AdminInstructions::class, AdminInstructions::EVENT_COLLECT_SERVER_INSTRUCTIONS, $event);

        expect(mcpTestNames(mcpTestDiscovery()->discoverStdio('', [])))->toBe([])
            ->and($event->instructions)->not->toContain(HiccupCapability::SERVER_INSTRUCTIONS);

        foreach ([...mcpTestReads($tools, $id, mcpTestOccurrence($id)), ...mcpTestWrites($tools, $id)] as $name => $call) {
            expect($call)->toThrow(ToolCallException::class, HiccupCapability::REFUSED);
        }

        expect(fn() => $tools->fixErrorPrompt((string)$id))->toThrow(PromptGetException::class, HiccupCapability::REFUSED)
            ->and(Hiccup::getInstance()->getInbox()->getActivity($id))->toBe([]);
    });

    it('walks through fetching, fixing and resolving one error', function() {
        $this->actingAs(mcpTestUser($this->grants, MCP_TEST_VIEWER));
        $id = mcpTestError();

        $messages = mcpTestTools()->fixErrorPrompt((string)$id);
        $content = $messages[0]->content;

        expect($messages)->toHaveCount(1)
            ->and($content)->toBeInstanceOf(TextContent::class);

        /** @var TextContent $content */
        expect($content->text)->toContain("Fix error $id")
            ->and($content->text)->toContain(HiccupCapability::TOOL_ERRORS_GET)
            ->and($content->text)->toContain(HiccupCapability::TOOL_RESOLVE)
            ->and($content->text)->toContain('Only once I confirm the fix');
    });
});
