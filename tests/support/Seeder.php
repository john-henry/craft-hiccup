<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

namespace johnhenry\hiccup\tests\support;

use Carbon\CarbonImmutable;
use Craft;
use craft\db\Query;
use craft\elements\User;
use craft\enums\CmsEdition;
use craft\helpers\Db;
use craft\helpers\Json;
use craft\models\UserGroup;
use Error;
use ErrorException;
use Exception;
use GuzzleHttp\Exception\ConnectException;
use johnhenry\hiccup\helpers\CsrfFailure;
use johnhenry\hiccup\helpers\EnvironmentContext;
use johnhenry\hiccup\helpers\PluginAttribution;
use johnhenry\hiccup\helpers\TagKeys;
use johnhenry\hiccup\Hiccup;
use johnhenry\hiccup\models\SettingsModel;
use johnhenry\hiccup\records\ActivityRecord;
use johnhenry\hiccup\records\ErrorRecord;
use johnhenry\hiccup\records\ErrorTagRecord;
use johnhenry\hiccup\records\OccurrenceRecord;
use johnhenry\hiccup\services\Inbox;
use johnhenry\hiccup\services\Issues;
use johnhenry\hiccup\storage\DbErrorStore;
use johnhenry\hiccupcore\Fingerprinter;
use johnhenry\hiccupcore\Occurrence;
use johnhenry\hiccupcore\OccurrenceFactory;
use johnhenry\hiccupcore\Redactor;
use johnhenry\hiccupcore\RequestSnapshot;
use johnhenry\hiccupcore\Source;
use johnhenry\hiccupcore\Status;
use johnhenry\hiccupcore\UserAgentSummary;
use johnhenry\hiccupcore\UserContext;
use johnhenry\hiccupcore\VisitorClassifier;
use PDOException;
use Random\Engine\Mt19937;
use Random\Randomizer;
use ReflectionClass;
use ReflectionProperty;
use RuntimeException;
use Throwable;
use Twig\Error\RuntimeError as TwigRuntimeError;
use Twig\Source as TwigSource;
use TypeError;
use yii\base\Exception as YiiException;
use yii\base\InvalidConfigException;
use yii\db\Exception as YiiDbException;
use yii\web\BadRequestHttpException;
use yii\web\ForbiddenHttpException;

/**
 * Fills the inbox with realistic fake errors, for tests and for capture harnesses that need a full inbox.
 *
 * Test support only: it is not part of the plugin package, and the Pest
 * bootstrap loads it. Every occurrence is built the way a real capture
 * builds it: a throwable goes through `OccurrenceFactory`, and the
 * occurrence, request snapshot and visitor verdict go through
 * `DbErrorStore::record()`, so grouping, tags, occurrence caps, masking and
 * counters all apply. Only rate limiting is skipped, since a seed is not a
 * capture. Every seeded error carries the `TAG_KEY` tag. Seed users are
 * `hc-seed-1` to `hc-seed-{USER_COUNT}`, and the showcase adds crowd users
 * `hc-seed-crowd-1` to `hc-seed-crowd-{CROWD_USER_COUNT}`, one of them left
 * in the trash; each is the username and the local part of an
 * `@example.com` address. `purge()` deletes exactly those, trashed or not,
 * and nothing that only looks like them. The same seed and time give the
 * same data.
 *
 * A seed of `SHOWCASE_MIN_ERRORS` or more ends with one error for each state
 * of the error page that random data rarely reaches (see `SHOWCASE`). Those
 * go through `record()` too; only the cURL guard error has one stored method
 * rewritten afterwards.
 *
 * @author John Henry Donovan
 * @since 1.0.0
 */
class Seeder
{
    // =========================================================================
    // Const Properties
    // =========================================================================

    /**
     * @var string The tag key every seeded error carries.
     */
    public const TAG_KEY = TagKeys::SEED;

    /**
     * @var string The tag value every seeded error carries.
     */
    public const TAG_VALUE = '1';

    /**
     * @var string The prefix of every seed user's username.
     */
    public const USER_PREFIX = 'hc-seed-';

    /**
     * @var string The tracker handle of the seeded issue link. No tracker is registered under it, so viewing or reopening the error never reaches a real issue tracker.
     */
    public const ISSUE_TRACKER = 'seed';

    /**
     * @var string The domain of every seed user's email address.
     */
    public const USER_DOMAIN = 'example.com';

    /**
     * @var int How many seed users there are.
     */
    public const USER_COUNT = 8;

    /**
     * @var string The fake password that appears in seeded login and registration requests.
     */
    public const FAKE_PASSWORD = 'Hunter2-Not-A-Real-Pass!';

    /**
     * @var string The prefix, after `USER_PREFIX`, of the extra seed users that the crowd error happens to.
     */
    public const CROWD_PREFIX = 'crowd-';

    /**
     * @var int How many crowd users there are. The last one is trashed after seeding, so the error shows a deleted user.
     */
    public const CROWD_USER_COUNT = 22;

    /**
     * @var int The fewest errors a seed needs before it includes the showcase errors.
     */
    public const SHOWCASE_MIN_ERRORS = 40;

    /**
     * @var array<string, string> The showcase errors, by label, with what each one shows on the error page.
     */
    public const SHOWCASE = [
        'hourly-now' => 'Happening every hour right now: an hourly chart.',
        'console-chain' => 'A console command error with its arguments and a chain of two previous exceptions.',
        'queue-job' => 'A queue job error with the job, its attempt and one previous exception.',
        'cp-template' => 'An error inside a control panel template, templates:_layouts/elementindex.',
        'crawler' => 'Visitors that include crawlers, so the browser breakdown has a Crawler row.',
        'curl-guard' => 'The newest occurrence has a stored method of ;id, as a row from before the method was checked would, so Copy as cURL leaves out -X.',
        'crowd' => 'More than 20 signed-in users, the most recent of them a deleted user.',
        'tag-key' => 'A third-party tag key, tenant, in the breakdowns.',
        'older-than-30-days' => 'First seen more than 30 days ago and reopened, so the chart shows the last 30 days.',
        'trimmed' => 'More occurrences than are kept, so browsing says how many of the total are kept.',
    ];

    /**
     * @var int The most occurrences one seeded error gets.
     */
    private const MAX_OCCURRENCES = 120;

    /**
     * @var int The fewest seconds between two occurrences of one error.
     */
    private const MIN_GAP = 120;

    /**
     * @var array<string, int> Where a seeded web error happens, relative to the others: the front end, the control panel, or both.
     */
    private const WHERE_WEIGHTS = ['site' => 72, 'cp' => 22, 'both' => 6];

    /**
     * @var string[] Control panel page paths, below the control panel trigger, that a control panel occurrence is given. Seeded control panel occurrences are GET page views, so there are no action paths.
     */
    private const CP_PATHS = [
        'entries/blog/{id}',
        'entries/pages/{id}',
        'commerce/orders/{id}',
        'utilities/clear-caches',
        'assets/images',
    ];

    /**
     * @var array<string, int> How often each kind of error is seeded, relative to the others.
     */
    private const KIND_WEIGHTS = [
        'type-error' => 12,
        'undefined-key' => 13,
        'db' => 10,
        'config' => 5,
        'twig' => 9,
        'guzzle' => 7,
        'forbidden' => 6,
        'csrf' => 3,
        'plugin' => 14,
        'queue' => 7,
        'console' => 6,
        'log' => 8,
    ];

    /**
     * @var array<string, int> How often each triage state is seeded.
     */
    private const SCENARIO_WEIGHTS = [
        'unresolved' => 46,
        'resolved' => 20,
        'snoozed' => 9,
        'snoozed-expired' => 7,
        'reopened' => 12,
    ];

    /**
     * @var array<string, string[]> Log messages by category. Digits and quoted text do not affect grouping, so each entry is a separate error.
     */
    private const LOG_MESSAGES = [
        'blitz' => [
            'Could not purge the cached page "%s": the cache folder is not writable.',
            'Cache warming stopped after %d requests: the server returned 503.',
            'Could not delete the cache record for site %d: lock wait timeout exceeded.',
            'Refreshing the cache for %d elements timed out.',
            'The cache file for "%s" is corrupt and was skipped.',
            'Could not connect to the CDN to purge "%s": operation timed out.',
            'Blitz found %d expired cache records it could not remove.',
            'Could not store the generated page "%s": the disk is full.',
        ],
        'seomatic' => [
            'Could not build the sitemap for site "%s": too many entries.',
            'Unable to fetch the schema.org type "%s".',
            'The meta bundle for section %d has no source handle.',
            'Could not generate the social image for "%s": unsupported file type.',
            'Invalid JSON-LD for entry %d was dropped.',
            'The robots.txt template for site "%s" is empty.',
            'SEOmatic could not reach the sitemap ping endpoint: connection reset.',
            'Redirect lookup for "%s" failed: the table is locked.',
        ],
    ];

    /**
     * @var string[] First names.
     */
    private const FIRST_NAMES = ['Aoife', 'Ciaran', 'Niamh', 'Declan', 'Sinead', 'Eoin', 'Orla', 'Cathal', 'Roisin', 'Padraig', 'Maeve', 'Liam'];

    /**
     * @var string[] Last names.
     */
    private const LAST_NAMES = ['Murphy', 'Kelly', 'Walsh', 'Byrne', 'Ryan', 'Doyle', 'McCarthy', 'Lynch', 'Brennan', 'Nolan'];

    /**
     * @var array<string, string[]> User agents by kind of visitor.
     */
    private const USER_AGENTS = [
        'human' => [
            'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/129.0.6668.58 Safari/537.36',
            'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.5 Safari/605.1.15',
            'Mozilla/5.0 (iPhone; CPU iPhone OS 17_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.5 Mobile/15E148 Safari/604.1',
            'Mozilla/5.0 (X11; Linux x86_64; rv:130.0) Gecko/20100101 Firefox/130.0',
            'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/129.0.0.0 Safari/537.36 Edg/129.0.0.0',
            'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/129.0.6668.70 Mobile Safari/537.36',
        ],
        'bot' => [
            'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)',
            'Mozilla/5.0 (compatible; bingbot/2.0; +http://www.bing.com/bingbot.htm)',
            'Mozilla/5.0 (compatible; AhrefsBot/7.0; +http://ahrefs.com/robot/)',
            'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; GPTBot/1.1; +https://openai.com/gptbot)',
        ],
        'tool' => [
            'python-requests/2.31.0',
            'curl/8.4.0',
            'Go-http-client/2.0',
            'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) HeadlessChrome/120.0.0.0 Safari/537.36',
        ],
    ];

    // =========================================================================
    // Private Properties
    // =========================================================================

    /**
     * @var Randomizer The seeded random source.
     */
    private Randomizer $_rng;

    /**
     * @var string The project root, without a trailing slash.
     */
    private string $_root = '';

    /**
     * @var CarbonImmutable The moment the data counts back from.
     */
    private CarbonImmutable $_now;

    /**
     * @var OccurrenceFactory The factory real captures use.
     */
    private OccurrenceFactory $_factory;

    /**
     * @var Fingerprinter The fingerprinter real captures use.
     */
    private Fingerprinter $_fingerprinter;

    /**
     * @var string The site base URL, without a trailing slash.
     */
    private string $_baseUrl = '';

    /**
     * @var string[] The site handles that occurrences are spread over.
     */
    private array $_siteHandles = [];

    /**
     * @var array<int, array{id: int, groups: string[], plan: ?string}> The seed users.
     */
    private array $_users = [];

    /**
     * @var int|null The admin that triage activity is attributed to.
     */
    private ?int $_adminId = null;

    /**
     * @var array<string, list<string>> Candidate files by pool name, relative to the project root.
     */
    private array $_pools = [];

    /**
     * @var array<string, array{file: string, line: int}> Vendor lines chosen once per run, so several errors can be thrown from the same one.
     */
    private array $_fixedSites = [];

    /**
     * @var array<string, list<string>> The lines of files read so far, by relative path.
     */
    private array $_fileLines = [];

    /**
     * @var array<string, list<int>> The statement line numbers of files read so far, by relative path.
     */
    private array $_statementLines = [];

    /**
     * @var array<string, int> Lines chosen once per run for files that have no known dispatch line, by relative path.
     */
    private array $_fixedLines = [];

    /**
     * @var array<string, array<string, mixed>> The environment context by source, built once.
     */
    private array $_contexts = [];

    /**
     * @var array<string, bool> The fingerprints already taken in this run.
     */
    private array $_taken = [];

    /**
     * @var array<string, bool> The log messages already used in this run.
     */
    private array $_usedLogs = [];

    /**
     * @var bool Whether request snapshots and the header rules of visitor classification are used, as the `storeRequestDetails` setting says.
     */
    private bool $_storeRequests = true;

    // =========================================================================
    // Public Methods
    // =========================================================================

    /**
     * Seeds errors and the users they happen to, and returns what was written.
     *
     * @param int $errors How many distinct errors to create.
     * @param int $days How many days back the first occurrences reach.
     * @param int $seed The random seed.
     * @param CarbonImmutable|null $now The moment to count back from, or null for the current time.
     * @return array{errors: int, occurrences: int, users: int, sources: array<string, int>, statuses: array<string, int>, visitors: array<string, int>, showcase: array<string, int>} `showcase` holds the showcase error IDs by `SHOWCASE` label, or nothing for a seed below `SHOWCASE_MIN_ERRORS`.
     * @throws RuntimeException If dev mode is off, a seed user cannot be saved, the project has no file to point errors at, or a showcase error cannot be given its own fingerprint.
     * @throws Throwable If a write fails.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public function seed(int $errors, int $days, int $seed = 1, ?CarbonImmutable $now = null): array
    {
        $this->_requireDevMode();

        $errors = max(1, $errors);
        $days = max(1, $days);

        $this->_rng = new Randomizer(new Mt19937($seed));
        $this->_now = ($now ?? CarbonImmutable::now('UTC'))->setTimezone('UTC')->setMicrosecond(0);
        $this->_taken = [];
        $this->_usedLogs = [];
        $this->_fixedSites = [];
        $this->_fixedLines = [];
        $this->_prepare();

        $store = Hiccup::getInstance()->getRecorder()->getStore();
        $settings = Hiccup::getInstance()->getSettings();
        assert($settings instanceof SettingsModel);
        $store->occurrencesPerError = $settings->occurrencesPerError;
        $this->_storeRequests = $settings->storeRequestDetails;

        $this->_users = $this->_ensureUsers();
        $this->_adminId = $this->_findAdminId();

        $ids = [];
        $issueLinked = false;
        $attempts = 0;
        $withShowcase = $errors >= self::SHOWCASE_MIN_ERRORS;
        $random = $withShowcase ? $errors - count(self::SHOWCASE) : $errors;

        while (count($ids) < $random && $attempts < $random * 40) {
            $attempts++;

            // The first errors take each kind and triage state in turn, so a small seed still shows every one.
            $ordered = $random >= count(self::KIND_WEIGHTS) && count($ids) < count(self::KIND_WEIGHTS);
            $kind = $ordered ? array_keys(self::KIND_WEIGHTS)[count($ids)] : (string)$this->_weighted(self::KIND_WEIGHTS);
            $blueprint = $this->_blueprint($kind);

            if ($blueprint === null) {
                continue;
            }

            $scenario = $ordered
                ? array_keys(self::SCENARIO_WEIGHTS)[count($ids) % count(self::SCENARIO_WEIGHTS)]
                : (string)$this->_weighted(self::SCENARIO_WEIGHTS);
            $linkIssue = !$issueLinked && $scenario === 'unresolved' && $blueprint['source'] !== Source::LOG;
            $issueLinked = $issueLinked || $linkIssue;
            $ids[] = $this->_seedError($store, $blueprint, $scenario, $days, $linkIssue);
        }

        $showcase = $withShowcase ? $this->_seedShowcase($store) : [];
        $ids = [...$ids, ...array_values($showcase)];

        // `record()` flags every new error for an alert; seeded errors are not to be mailed or posted about.
        if ($ids !== []) {
            Db::update(ErrorRecord::tableName(), ['alertPending' => false, 'slackPending' => false], ['id' => $ids]);
        }

        Craft::$app->getCache()->delete(Inbox::UNRESOLVED_COUNT_CACHE_KEY);

        return $this->_summarise($ids) + ['showcase' => $showcase];
    }

    /**
     * Deletes the seeded errors and the seed users, and nothing else.
     *
     * @return array{errors: int, users: int, failed: int} How many errors and users were deleted, and how many seed users could not be.
     * @throws RuntimeException If dev mode is off.
     * @throws Throwable If a delete fails.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public function purge(): array
    {
        $this->_requireDevMode();

        $ids = array_map('intval', (new Query())
            ->select('errorId')
            ->distinct()
            ->from(ErrorTagRecord::tableName())
            ->where(['tagKey' => self::TAG_KEY, 'tagValue' => self::TAG_VALUE])
            ->column());

        foreach (array_chunk($ids, 500) as $chunk) {
            Db::delete(ErrorRecord::tableName(), ['id' => $chunk]);
        }

        $users = 0;
        $failed = 0;

        foreach (User::find()->status(null)->trashed(null)->email(self::USER_PREFIX . '*')->all() as $user) {
            if (!self::_isSeedEmail((string)$user->email)) {
                continue;
            }

            if (Craft::$app->getElements()->deleteElement($user, true)) {
                $users++;
            } else {
                $failed++;
            }
        }

        Craft::$app->getCache()->delete(Inbox::UNRESOLVED_COUNT_CACHE_KEY);

        return ['errors' => count($ids), 'users' => $users, 'failed' => $failed];
    }

    // =========================================================================
    // Private Methods
    // =========================================================================

    /**
     * Refuses to run unless dev mode is on, so a harness pointed at a live database writes nothing.
     *
     * @return void
     * @throws RuntimeException If dev mode is off.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _requireDevMode(): void
    {
        if (!Craft::$app->getConfig()->getGeneral()->devMode) {
            throw new RuntimeException('Seeding is only allowed with devMode on.');
        }
    }

    /**
     * Sets up what every error needs: the project paths, the site, the file pools and the capture helpers.
     *
     * @return void
     * @throws RuntimeException If the project has no file to point errors at.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _prepare(): void
    {
        $this->_root = rtrim(str_replace('\\', '/', (string)Craft::getAlias('@root')), '/');

        $webRoot = Craft::getAlias('@webroot', false);
        $webRoot = is_string($webRoot) ? (realpath($webRoot) ?: $webRoot) : null;

        $this->_fingerprinter = new Fingerprinter($this->_root, $webRoot, PluginAttribution::pluginPaths());
        $this->_factory = new OccurrenceFactory($this->_fingerprinter, $this->_root, (string)Craft::$app->env);

        $sites = Craft::$app->getSites();
        $this->_siteHandles = array_values(array_map(fn($site) => (string)$site->handle, $sites->getAllSites()));

        if ($this->_siteHandles === []) {
            $this->_siteHandles = ['default'];
        }

        $baseUrl = '';

        try {
            $baseUrl = rtrim((string)$sites->getPrimarySite()->getBaseUrl(), '/');
        } catch (Throwable) {
        }

        $this->_baseUrl = preg_match('#^https?://#', $baseUrl) === 1 ? $baseUrl : 'https://example.test';

        $this->_contexts = [];
        $site = $this->_glob(['modules/*.php', 'modules/*/*.php', 'modules/*/*/*.php', 'modules/*/*/*/*.php']);
        $plugins = $this->_glob($this->_pluginPatterns());

        $this->_pools = [
            'site' => $site,
            'plugins' => $plugins,
            'inapp' => [...$site, ...$plugins],
            'craft' => $this->_existing(['vendor/craftcms/cms/src/services/Elements.php', 'vendor/craftcms/cms/src/base/Element.php', 'vendor/craftcms/cms/src/services/Structures.php', 'vendor/craftcms/cms/src/web/View.php']),
            'craft-web' => $this->_existing(['vendor/craftcms/cms/src/web/Controller.php']),
            'yii-web' => $this->_existing(['vendor/yiisoft/yii2/web/Controller.php']),
            'db' => $this->_existing(['vendor/yiisoft/yii2/db/Command.php']),
            'guzzle' => $this->_existing(['vendor/guzzlehttp/guzzle/src/Handler/CurlFactory.php', 'vendor/guzzlehttp/guzzle/src/Handler/CurlHandler.php']),
            'twig' => $this->_existing(['vendor/twig/twig/src/Template.php']),
            'commerce' => $this->_glob(['vendor/craftcms/commerce/src/services/*.php']),
            'ckeditor' => $this->_existing(['vendor/craftcms/ckeditor/src/Field.php']),
            'blitz' => $this->_glob(['vendor/putyourlightson/craft-blitz/src/services/*.php']),
            'seomatic' => $this->_glob(['vendor/nystudio107/craft-seomatic/src/services/*.php']),
            'templates' => $this->_templateNames(),
        ];

        if ($this->_pools['inapp'] === []) {
            $this->_pools['inapp'] = $this->_glob(['config/*.php']);
        }

        if ($this->_pools['inapp'] === []) {
            throw new RuntimeException('The project has no module, plugin or config file to point seeded errors at.');
        }
    }

    /**
     * Returns glob patterns for the services, controllers and jobs of the installed plugins that live in the project, not under `vendor/`.
     *
     * Hiccup itself is left out, so seeded errors read as coming from
     * the site and the other plugins around it.
     *
     * @return string[]
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _pluginPatterns(): array
    {
        $patterns = [];

        foreach (Craft::$app->getPlugins()->getAllPlugins() as $plugin) {
            if ($plugin->id === Hiccup::getInstance()->id) {
                continue;
            }

            $base = realpath($plugin->getBasePath());

            if ($base === false) {
                continue;
            }

            $base = str_replace('\\', '/', $base);

            if (!str_starts_with($base, $this->_root . '/') || str_starts_with($base, $this->_root . '/vendor/')) {
                continue;
            }

            $relative = substr($base, strlen($this->_root) + 1);

            foreach (['services', 'controllers', 'jobs'] as $folder) {
                $patterns[] = $relative . '/' . $folder . '/*.php';
            }
        }

        return $patterns;
    }

    /**
     * Returns the files matching the patterns, relative to the project root, in a stable order.
     *
     * @param string[] $patterns The glob patterns, relative to the project root.
     * @return list<string>
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _glob(array $patterns): array
    {
        $found = [];

        foreach ($patterns as $pattern) {
            foreach (glob($this->_root . '/' . $pattern) ?: [] as $path) {
                $found[] = substr(str_replace('\\', '/', $path), strlen($this->_root) + 1);
            }
        }

        sort($found);

        return array_values(array_unique($found));
    }

    /**
     * Returns the listed files that exist, relative to the project root.
     *
     * @param string[] $files The files, relative to the project root.
     * @return list<string>
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _existing(array $files): array
    {
        return array_values(array_filter($files, fn(string $file) => is_file($this->_root . '/' . $file)));
    }

    /**
     * Returns the site's template names, as Twig knows them.
     *
     * @return list<string>
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _templateNames(): array
    {
        $names = [];
        $base = $this->_root . '/templates/';

        foreach (array_merge(glob($base . '*.twig') ?: [], glob($base . '*/*.twig') ?: [], glob($base . '*/*/*.twig') ?: []) as $path) {
            $names[] = substr(str_replace('\\', '/', $path), strlen($base));
        }

        sort($names);

        return $names === [] ? ['index.twig'] : $names;
    }

    /**
     * Draws a key from a map of weights.
     *
     * @param array<string|int, int> $weights The weights by key.
     * @return string|int
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _weighted(array $weights): string|int
    {
        $draw = $this->_rng->getInt(1, array_sum($weights));

        foreach ($weights as $key => $weight) {
            $draw -= $weight;

            if ($draw <= 0) {
                return $key;
            }
        }

        return array_key_first($weights);
    }

    /**
     * Draws a number between two bounds.
     *
     * @param int $min The lowest.
     * @param int $max The highest.
     * @return int
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _int(int $min, int $max): int
    {
        return $this->_rng->getInt($min, max($min, $max));
    }

    /**
     * Returns true about the given percentage of the time.
     *
     * @param int $percent The chance, from 0 to 100.
     * @return bool
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _chance(int $percent): bool
    {
        return $this->_rng->getInt(1, 100) <= $percent;
    }

    /**
     * Picks one item from a list.
     *
     * @param array<int, mixed> $items The items.
     * @return mixed
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _pick(array $items): mixed
    {
        $items = array_values($items);

        return $items[$this->_rng->getInt(0, count($items) - 1)];
    }

    /**
     * Returns a fake person.
     *
     * @return array{name: string, first: string, last: string, email: string, phone: string}
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _person(): array
    {
        $first = (string)$this->_pick(self::FIRST_NAMES);
        $last = (string)$this->_pick(self::LAST_NAMES);

        return [
            'name' => "$first $last",
            'first' => $first,
            'last' => $last,
            'email' => strtolower($first . '.' . $last) . $this->_int(1, 99) . '@example.com',
            'phone' => '+353 87 555 ' . str_pad((string)$this->_int(0, 199), 4, '0', STR_PAD_LEFT),
        ];
    }

    // -------------------------------------------------------------------------
    // Users
    // -------------------------------------------------------------------------

    /**
     * Returns the seed users, creating the ones that are missing.
     *
     * They go into the first two user groups there are; with no groups, or
     * below Craft Pro, they have none.
     *
     * @return array<int, array{id: int, groups: string[], plan: ?string}>
     * @throws RuntimeException If a user cannot be saved.
     * @throws Throwable If a write fails.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _ensureUsers(): array
    {
        $groups = [];

        if (Craft::$app->edition->value >= CmsEdition::Pro->value) {
            $groups = Craft::$app->getUserGroups()->getAllGroups();
            usort($groups, fn(UserGroup $a, UserGroup $b) => $a->id <=> $b->id);
            $groups = array_slice($groups, 0, 2);
        }

        $plans = ['free', 'free', 'pro', 'pro', 'team', null, 'pro', 'free'];
        $users = [];

        for ($i = 1; $i <= self::USER_COUNT; $i++) {
            $username = self::USER_PREFIX . $i;
            $email = $username . '@' . self::USER_DOMAIN;
            $user = User::find()->email($email)->status(null)->one();

            if ($user === null) {
                $user = new User();
                $user->username = $username;
                $user->email = $email;
                $user->firstName = self::FIRST_NAMES[($i - 1) % count(self::FIRST_NAMES)];
                $user->lastName = self::LAST_NAMES[($i - 1) % count(self::LAST_NAMES)];

                if (!Craft::$app->getElements()->saveElement($user)) {
                    throw new RuntimeException("Could not save seed user $username: " . implode(' ', $user->getFirstErrors()));
                }

                if ($groups !== []) {
                    Craft::$app->getUsers()->assignUserToGroups((int)$user->id, [(int)$groups[$i % count($groups)]->id]);
                    $user = User::find()->id($user->id)->status(null)->one() ?? $user;
                }
            }

            $users[] = [
                'id' => (int)$user->id,
                'groups' => array_values(array_map(fn(UserGroup $group) => (string)$group->handle, $user->getGroups())),
                'plan' => $plans[$i - 1],
            ];
        }

        return $users;
    }

    /**
     * Returns the first admin that is not a seed user, for triage activity to be attributed to.
     *
     * @return int|null
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _findAdminId(): ?int
    {
        foreach (User::find()->admin()->status(null)->orderBy(['elements.id' => SORT_ASC])->all() as $user) {
            if (!str_starts_with((string)$user->email, self::USER_PREFIX)) {
                return (int)$user->id;
            }
        }

        return null;
    }

    /**
     * Returns the crowd users, creating the ones that are missing.
     *
     * A crowd user trashed by an earlier run is reused as it is, since a new
     * user could not take its username.
     *
     * @return list<array{id: int, groups: string[], plan: ?string}>
     * @throws RuntimeException If a user cannot be saved.
     * @throws Throwable If a write fails.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _ensureCrowd(): array
    {
        $users = [];

        for ($i = 1; $i <= self::CROWD_USER_COUNT; $i++) {
            $username = self::USER_PREFIX . self::CROWD_PREFIX . $i;
            $email = $username . '@' . self::USER_DOMAIN;
            $user = User::find()->email($email)->status(null)->trashed(null)->one();

            if ($user === null) {
                $user = new User();
                $user->username = $username;
                $user->email = $email;
                $user->firstName = self::FIRST_NAMES[($i + 3) % count(self::FIRST_NAMES)];
                $user->lastName = self::LAST_NAMES[($i * 3) % count(self::LAST_NAMES)];

                if (!Craft::$app->getElements()->saveElement($user)) {
                    throw new RuntimeException("Could not save seed user $username: " . implode(' ', $user->getFirstErrors()));
                }
            }

            $users[] = ['id' => (int)$user->id, 'groups' => [], 'plan' => ['free', 'pro', 'team'][$i % 3]];
        }

        return $users;
    }

    /**
     * Returns whether an email address is one a seed user or crowd user was given.
     *
     * @param string $email The email address.
     * @return bool
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private static function _isSeedEmail(string $email): bool
    {
        $pattern = '/^' . preg_quote(self::USER_PREFIX, '/') . '(' . preg_quote(self::CROWD_PREFIX, '/') . ')?([1-9][0-9]*)@' . preg_quote(self::USER_DOMAIN, '/') . '$/';

        if (preg_match($pattern, $email, $match) !== 1) {
            return false;
        }

        return (int)$match[2] <= ($match[1] === '' ? self::USER_COUNT : self::CROWD_USER_COUNT);
    }

    // -------------------------------------------------------------------------
    // Files and frames
    // -------------------------------------------------------------------------

    /**
     * Returns the lines of a project file, or none when it cannot be read.
     *
     * @param string $file The file, relative to the project root.
     * @return list<string>
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _lines(string $file): array
    {
        if (!isset($this->_fileLines[$file])) {
            $lines = is_file($this->_root . '/' . $file) ? file($this->_root . '/' . $file, FILE_IGNORE_NEW_LINES) : false;
            $this->_fileLines[$file] = $lines === false ? [] : $lines;
        }

        return $this->_fileLines[$file];
    }

    /**
     * Picks a line that holds a statement, so the code view points at something that could have run.
     *
     * A statement line is one ending in `;` that is not a comment, an import,
     * a namespace or the close of a bracket. A file with none gets any
     * non-blank line, and an unreadable one a made-up number.
     *
     * @param string $file The file, relative to the project root.
     * @return int
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _codeLine(string $file): int
    {
        $lines = $this->_lines($file);

        if ($lines === []) {
            return $this->_int(5, 200);
        }

        $this->_statementLines[$file] ??= self::_statements($lines);
        $candidates = $this->_statementLines[$file];

        if ($candidates === []) {
            $candidates = array_keys(array_filter($lines, fn(string $text) => trim($text) !== ''));
            $candidates = array_map(fn(int $index) => $index + 1, $candidates);
        }

        return $candidates === [] ? 1 : (int)$this->_pick($candidates);
    }

    /**
     * Returns the 1-based numbers of the lines that hold a statement.
     *
     * @param list<string> $lines The file's lines.
     * @return list<int>
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private static function _statements(array $lines): array
    {
        $found = [];

        foreach ($lines as $index => $text) {
            $text = trim($text);

            if (!str_ends_with($text, ';') || preg_match('#^(\*|/[/*]|\#|use\s|namespace\s|declare\s*\(|[\]\)\}])#', $text) === 1) {
                continue;
            }

            $found[] = $index + 1;
        }

        return $found;
    }

    /**
     * Returns the first line of a file holding a piece of code outside a comment, or a statement line when none does.
     *
     * Used for the lines every real stack passes through, so seeded traces
     * point where real ones do.
     *
     * @param string $file The file, relative to the project root.
     * @param string $needle The code to look for.
     * @return int
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _lineHolding(string $file, string $needle): int
    {
        foreach ($this->_lines($file) as $index => $text) {
            $text = trim($text);

            if (str_contains($text, $needle) && preg_match('#^(\*|/[/*]|\#)#', $text) !== 1) {
                return $index + 1;
            }
        }

        return $this->_fixedLines[$file] ??= $this->_codeLine($file);
    }

    /**
     * Picks a file and a code line from a pool.
     *
     * @param string $pool The pool name.
     * @return array{file: string, line: int}
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _site(string $pool): array
    {
        $files = $this->_pools[$pool] ?? [];

        if ($files === []) {
            $files = $this->_pools['craft'] !== [] ? $this->_pools['craft'] : $this->_pools['inapp'];
        }

        $file = (string)$this->_pick($files);

        return ['file' => $file, 'line' => $this->_codeLine($file)];
    }

    /**
     * Returns the line in a pool's first file that holds a piece of code, with the file.
     *
     * @param string $pool The pool name.
     * @param string $needle The code to look for.
     * @return array{file: string, line: int}
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _dispatchSite(string $pool, string $needle): array
    {
        $files = $this->_pools[$pool] ?? [];

        if ($files === []) {
            return $this->_fixedSite($pool);
        }

        return ['file' => $files[0], 'line' => $this->_lineHolding($files[0], $needle)];
    }

    /**
     * Picks an in-app file and line for an error to be thrown from or called by: the site's own code or another plugin, about evenly.
     *
     * @return array{file: string, line: int}
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _callerSite(): array
    {
        $pools = array_values(array_filter(['site', 'plugins'], fn(string $pool) => $this->_pools[$pool] !== []));

        return $this->_site($pools === [] ? 'inapp' : (string)$this->_pick($pools));
    }

    /**
     * Returns the same vendor line on every call in a run, so several errors can be thrown from it.
     *
     * @param string $pool The pool name.
     * @return array{file: string, line: int}
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _fixedSite(string $pool): array
    {
        return $this->_fixedSites[$pool] ??= $this->_site($pool);
    }

    /**
     * Returns the class a project file declares: its namespace line plus its file name.
     *
     * @param string $file The file, relative to the project root.
     * @return string|null Null for a file with no namespace, such as an entry script.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _classFor(string $file): ?string
    {
        if (!str_ends_with($file, '.php')) {
            return null;
        }

        foreach ($this->_lines($file) as $text) {
            if (preg_match('/^namespace\s+([A-Za-z0-9_\\\\]+)\s*;/', trim($text), $match) === 1) {
                return $match[1] . '\\' . basename($file, '.php');
            }
        }

        return null;
    }

    /**
     * Builds a stack frame for a project file.
     *
     * @param array{file: string, line: int} $site The file and line.
     * @param string|null $function The function name, or null for a random one.
     * @return array<string, mixed>
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _frame(array $site, ?string $function = null): array
    {
        $class = $this->_classFor($site['file']);

        return [
            'file' => $this->_root . '/' . $site['file'],
            'line' => $site['line'],
            'function' => $function ?? (string)$this->_pick(['run', 'handle', 'process', 'execute', 'save', 'render', 'fetch', 'resolve']),
            'class' => $class,
            'type' => $class === null ? null : '->',
        ];
    }

    /**
     * Returns the frames that end every stack: the framework's dispatch and the entry script.
     *
     * @param string $source One of the `Source` constants.
     * @return list<array<string, mixed>>
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _tail(string $source): array
    {
        $frames = [];

        foreach (['vendor/yiisoft/yii2/base/Module.php' => ['$controller->runAction(', 'runAction'], 'vendor/yiisoft/yii2/base/Application.php' => ['$this->handleRequest(', 'run']] as $file => [$needle, $function]) {
            if (is_file($this->_root . '/' . $file)) {
                $frames[] = $this->_frame(['file' => $file, 'line' => $this->_lineHolding($file, $needle)], $function);
            }
        }

        $entry = $source === Source::WEB ? 'web/index.php' : 'craft';
        $frames[] = $this->_frame(['file' => $entry, 'line' => $this->_lineHolding($entry, '->run(')], 'run');

        return $frames;
    }

    // -------------------------------------------------------------------------
    // Blueprints
    // -------------------------------------------------------------------------

    /**
     * Describes one error: what is thrown, where, by which request, and who sees it.
     *
     * A blueprint whose fingerprint was already taken comes back as null. The
     * thrown line and the in-app caller are drawn each time, so repeated
     * attempts at one kind reach different errors.
     *
     * @param string $kind One of the `KIND_WEIGHTS` keys.
     * @return array<string, mixed>|null
     * @throws Throwable If the throwable cannot be built.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _blueprint(string $kind): ?array
    {
        if ($kind === 'log') {
            return $this->_logBlueprint();
        }

        $source = in_array($kind, [Source::QUEUE, Source::CONSOLE], true) ? $kind : Source::WEB;
        $caller = $this->_callerSite();
        $deeper = $this->_callerSite();
        $blueprint = [
            'kind' => $kind,
            'web' => $source === Source::WEB,
            'source' => $source,
            'status' => $source === Source::WEB ? 500 : null,
            'profile' => ['user' => 25, 'human' => 45, 'bot' => 18, 'tool' => 12],
            'method' => $source === Source::WEB && $this->_chance(30) ? 'POST' : 'GET',
            'form' => $this->_pick(['contact', 'login', 'register', 'checkout', 'newsletter', 'api-cart', 'api-login']),
            'paths' => $this->_paths(),
            'twig' => null,
            'csrf' => false,
            'plugin' => null,
        ] + self::_blueprintDefaults();

        $class = (string)$this->_classFor($caller['file']);
        $function = (string)$this->_pick(['getError', 'findOrder', 'buildPage', 'syncEntry', 'loadSettings', 'handleRequest', 'renderSummary']);
        $trace = [];

        switch ($kind) {
            case 'type-error':
                $blueprint += ['class' => TypeError::class, 'thrown' => $caller];
                $blueprint['message'] = fn() => sprintf(
                    '%s::%s(): Argument #%d ($%s) must be of type %s, %s given, called in %s on line %d',
                    $class,
                    $function,
                    $this->_int(1, 3),
                    $this->_pick(['id', 'handle', 'siteId', 'limit', 'options']),
                    $this->_pick(['int', 'string', 'array', 'craft\\elements\\Entry']),
                    $this->_pick(['string', 'null', 'array', 'bool']),
                    $deeper['file'],
                    $deeper['line'],
                );
                $trace = [$this->_frame($deeper, $function), $this->_frame($this->_fixedSite('craft'))];
                break;
            case 'undefined-key':
                $blueprint += ['class' => ErrorException::class, 'thrown' => $caller];
                $blueprint['message'] = $this->_pick([
                    fn() => 'Undefined array key "' . $this->_pick(['variants', 'price', 'sku', 'settings', 'siteId', 'handle', 'postDate']) . '"',
                    fn() => 'Attempt to read property "' . $this->_pick(['title', 'id', 'url', 'author']) . '" on null',
                    fn() => 'Undefined variable $' . $this->_pick(['entry', 'order', 'settings', 'result']),
                ]);
                $trace = [$this->_frame($deeper, $function), $this->_frame($this->_fixedSite('craft'))];
                break;
            case 'db':
                $variant = $this->_int(0, 3);
                $column = (string)$this->_pick(['legacyId', 'sku', 'reviewCount', 'region']);
                $table = (string)$this->_pick(['reviews', 'orders_extra', 'wishlist_items', 'imports']);
                $blueprint += ['class' => YiiDbException::class, 'thrown' => $this->_fixedSite('db')];
                $blueprint['message'] = fn() => $this->_dbMessage($variant, $column, $table);
                // Yii wraps the driver's exception, whose message is the first line of its own.
                $blueprint['chain'] = [['class' => PDOException::class, 'message' => null, 'site' => $this->_fixedSite('db')]];
                $trace = [$this->_frame($this->_fixedSite('craft')), $this->_frame($caller, $function)];
                break;
            case 'config':
                $blueprint += ['class' => InvalidConfigException::class, 'thrown' => $this->_fixedSite('craft')];
                $text = (string)$this->_pick([
                    'The "apiKey" setting is required.',
                    'Unable to find the "mailer" component configuration.',
                    'Invalid filesystem handle: ' . $this->_pick(['uploads', 'archive', 'cdn']),
                    'The "baseUrl" setting must be an absolute URL.',
                ]);
                $blueprint['message'] = fn() => $text;
                $trace = [$this->_frame($caller, $function)];
                break;
            case 'twig':
                $name = (string)$this->_pick($this->_pools['templates']);
                $variable = (string)$this->_pick(['entry', 'product', 'items', 'category', 'author', 'settings', 'cart']);
                $text = (string)$this->_pick([
                    "Variable \"$variable\" does not exist.",
                    "Impossible to access an attribute (\"title\") on a null variable (\"$variable\").",
                    "Neither the property \"$variable\" nor one of the methods \"$variable()\" exist and have public access in class \"craft\\elements\\Entry\".",
                ]);
                $blueprint['twig'] = ['name' => $name, 'line' => $this->_int(1, max(1, count($this->_lines('templates/' . $name))))];
                $blueprint += ['class' => TwigRuntimeError::class, 'thrown' => $this->_fixedSite('twig')];
                $blueprint['message'] = fn() => $text;
                $trace = [$this->_frame($this->_fixedSite('craft'))];
                break;
            case 'guzzle':
                $host = (string)$this->_pick(['api.example.com', 'payments.example.org', 'rates.example.com', 'hooks.example.net']);
                $variant = $this->_int(0, 2);
                $blueprint += ['class' => ConnectException::class, 'thrown' => $this->_fixedSite('guzzle')];
                $blueprint['message'] = fn() => $this->_guzzleMessage($variant, $host);
                $trace = [$this->_frame($caller, 'request')];
                break;
            case 'forbidden':
                $blueprint['profile'] = ['user' => 100];
                $blueprint['status'] = 403;
                $blueprint['method'] = 'GET';
                $blueprint['paths'] = [$this->_pick(['/account/billing', '/admin/reports', '/account/orders/{id}', '/team/settings'])];
                $text = (string)$this->_pick(['You are not permitted to access this resource.', 'Your account does not have permission to view this page.']);
                $blueprint += ['class' => ForbiddenHttpException::class, 'thrown' => $this->_fixedSite('craft-web')];
                $blueprint['message'] = fn() => $text;
                $trace = [$this->_frame($caller, 'requirePermission')];
                break;
            case 'csrf':
                $blueprint['profile'] = ['human' => 55, 'user' => 45];
                $blueprint['status'] = 400;
                $blueprint['method'] = 'POST';
                $blueprint['form'] = $this->_pick(['contact', 'login', 'register', 'newsletter']);
                $blueprint['csrf'] = true;
                // Every CSRF failure is thrown from the one line in Yii's controller, so they group as one error, as real ones do.
                $blueprint += ['class' => BadRequestHttpException::class, 'thrown' => $this->_dispatchSite('yii-web', CsrfFailure::MESSAGE)];
                $blueprint['message'] = fn() => CsrfFailure::MESSAGE;
                $trace = [$this->_frame($this->_dispatchSite('craft-web', 'parent::beforeAction('), 'beforeAction')];
                break;
            case 'plugin':
                $available = array_values(array_filter(['commerce', 'ckeditor', 'blitz', 'seomatic'], fn(string $pool) => $this->_pools[$pool] !== []));
                $pool = (string)$this->_pick($available === [] ? ['craft'] : $available);
                $blueprint += ['thrown' => $this->_site($pool)];
                [$blueprint['class'], $messages] = $this->_pluginSpec($pool);
                $text = (string)$this->_pick($messages);
                $blueprint['message'] = fn() => sprintf($text, $this->_int(1, 999));
                $trace = [$this->_frame($caller, 'run')];
                break;
            case 'queue':
                $blueprint += ['class' => RuntimeException::class, 'thrown' => $caller];
                $spec = (array)$this->_pick([
                    ['Could not send the order confirmation to %s: SMTP connect() failed.', 'craft\\commerce\\queue\\jobs\\SendEmail', 'Sending the order confirmation email'],
                    ['Image transform failed for asset #%d.', 'craft\\queue\\jobs\\GenerateImageTransform', 'Generating an image transform'],
                    ['Webhook delivery to https://hooks.example.com/seed failed with HTTP 502 (attempt %d).', 'modules\\jobs\\DeliverWebhook', 'Delivering a webhook'],
                    ['Resaving entries stopped at element #%d: out of memory.', 'craft\\queue\\jobs\\ResaveElements', 'Resaving Entries'],
                ]);
                $text = (string)$spec[0];
                $blueprint['message'] = fn() => sprintf($text, str_contains($text, '%s') ? $this->_person()['email'] : $this->_int(1, 9000));
                $blueprint['job'] = ['class' => (string)$spec[1], 'description' => (string)$spec[2], 'attempt' => $this->_int(1, 3), 'id' => (string)$this->_int(1000, 99999)];
                $trace = [$this->_frame($this->_fixedSite('craft'), 'execute')];
                break;
            default:
                $blueprint += ['class' => RuntimeException::class, 'thrown' => $caller];
                $spec = (array)$this->_pick([
                    ['Could not import row %d: the product handle is missing.', 'feed-me/feeds/run', ['--id=3']],
                    ['The export directory is not writable.', 'site-module/export/orders', ['--since=2026-11-01', '--format=csv']],
                    ['Could not rebuild the search index for site %d.', 'resave/entries', ['--update-search-index', '--site=default']],
                    ['Reindexing stopped after %d entries: the lock was lost.', 'site-module/search/reindex', ['--batch-size=200']],
                ]);
                $text = (string)$spec[0];
                $blueprint['message'] = fn() => sprintf($text, $this->_int(1, 4000));
                $blueprint['command'] = ['route' => (string)$spec[1], 'arguments' => (array)$spec[2]];
                $trace = [$this->_frame($this->_fixedSite('craft'), 'runAction')];
        }

        $blueprint['trace'] = [...$trace, ...$this->_tail($source)];
        $blueprint['plugin'] = PluginAttribution::forFrames([
            ['file' => $blueprint['thrown']['file']],
            ...array_map(fn(array $frame) => ['file' => substr((string)$frame['file'], strlen($this->_root) + 1)], $blueprint['trace']),
        ]);

        return $this->_claim($blueprint) ? $blueprint : null;
    }

    /**
     * Returns the blueprint entries that only some kinds of error fill in, with their empty values.
     *
     * `job` and `command` are the queue job and console command stored with
     * the environment. `chain` lists the previous exceptions, outermost
     * first, each a `class`, a `message` (null for the first line of the main
     * message) and a `site`. `where` fixes where a web error happens, as a
     * `WHERE_WEIGHTS` key. `extraTags` holds tag values by key, one drawn per
     * occurrence. `cpPaths` replaces `CP_PATHS`.
     *
     * @return array{job: ?array<string, mixed>, command: ?array<string, mixed>, chain: list<array{class: string, message: ?string, site: array{file: string, line: int}}>, where: ?string, extraTags: array<string, list<string>>, cpPaths: ?list<string>}
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private static function _blueprintDefaults(): array
    {
        return ['job' => null, 'command' => null, 'chain' => [], 'where' => null, 'extraTags' => [], 'cpPaths' => null];
    }

    /**
     * Takes the fingerprint of the error a blueprint describes, unless an earlier error has it.
     *
     * @param array<string, mixed> $blueprint The blueprint.
     * @return bool Whether the fingerprint was free.
     * @throws Throwable If the throwable cannot be built.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _claim(array $blueprint): bool
    {
        $fingerprint = $this->_fingerprinter->fingerprint($this->_throwable($blueprint, (string)$blueprint['message']()));

        if (isset($this->_taken[$fingerprint])) {
            return false;
        }

        $this->_taken[$fingerprint] = true;

        return true;
    }

    /**
     * Returns a string entry of a blueprint.
     *
     * @param array<string, mixed> $blueprint The blueprint.
     * @param string $key The entry name.
     * @return string
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _text(array $blueprint, string $key): string
    {
        return (string)$blueprint[$key];
    }

    /**
     * Returns whether a blueprint is for an error raised by a web request.
     *
     * @param array<string, mixed> $blueprint The blueprint.
     * @return bool
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _isWeb(array $blueprint): bool
    {
        return $blueprint['web'] === true;
    }

    /**
     * Builds a database error message.
     *
     * @param int $variant Which message, from 0 to 3.
     * @param string $column The column the SQL names.
     * @param string $table The table the SQL names.
     * @return string
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _dbMessage(int $variant, string $column, string $table): string
    {
        return match ($variant) {
            0 => "SQLSTATE[42S22]: Column not found: 1054 Unknown column '$column' in 'where clause'\nThe SQL being executed was: SELECT * FROM `$table` WHERE `$column` = " . $this->_int(1, 9999),
            1 => "SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry '" . $this->_int(1, 5000) . "' for key '{$table}_{$column}_unq_idx'\nThe SQL being executed was: INSERT INTO `$table` (`$column`) VALUES (" . $this->_int(1, 5000) . ')',
            2 => "SQLSTATE[HY000]: General error: 2006 MySQL server has gone away\nThe SQL being executed was: UPDATE `$table` SET `$column` = " . $this->_int(1, 99) . ' WHERE `id` = ' . $this->_int(1, 9999),
            default => "SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction\nThe SQL being executed was: DELETE FROM `$table` WHERE `id` = " . $this->_int(1, 9999),
        };
    }

    /**
     * Builds an HTTP client connection error message.
     *
     * @param int $variant Which message, from 0 to 2.
     * @param string $host The host the request went to.
     * @return string
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _guzzleMessage(int $variant, string $host): string
    {
        return match ($variant) {
            0 => "cURL error 6: Could not resolve host: $host (see https://curl.haxx.se/libcurl/c/libcurl-errors.html) for https://$host/v1/" . $this->_pick(['rates', 'quotes', 'status']),
            1 => "cURL error 28: Operation timed out after 10001 milliseconds with 0 bytes received (see https://curl.haxx.se/libcurl/c/libcurl-errors.html) for https://$host/v1/" . $this->_pick(['rates', 'orders']),
            default => "cURL error 7: Failed to connect to $host port 443 after " . $this->_int(100, 3000) . ' ms: Connection refused',
        };
    }

    /**
     * Returns the exception class and message templates for an error thrown inside a vendor plugin.
     *
     * @param string $pool The plugin's file pool.
     * @return array{0: class-string<Throwable>, 1: string[]}
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _pluginSpec(string $pool): array
    {
        return match ($pool) {
            'commerce' => [YiiException::class, ['Could not find a gateway with the ID "%d".', 'Unable to complete the payment for order %d: the gateway timed out.', 'The cart is empty.']],
            'ckeditor' => [TypeError::class, ['Call to a member function getFieldLayout() on null', 'Argument #1 ($value) must be of type string, array given']],
            'blitz' => [RuntimeException::class, ['Unable to write the cache file: permission denied.', 'The cached page for site %d could not be refreshed.']],
            'seomatic' => [ErrorException::class, ['Undefined array key "metaGlobalVars"', 'Attempt to read property "metaSiteVars" on null']],
            default => [RuntimeException::class, ['Unexpected state %d.']],
        };
    }

    /**
     * Describes an error that is a log message.
     *
     * @return array<string, mixed>|null Null when every message has been used.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _logBlueprint(): ?array
    {
        $category = (string)$this->_pick(array_keys(self::LOG_MESSAGES));
        $available = array_values(array_filter(self::LOG_MESSAGES[$category], fn(string $text) => !isset($this->_usedLogs[$category . $text])));

        if ($available === []) {
            return null;
        }

        $text = (string)$this->_pick($available);
        $this->_usedLogs[$category . $text] = true;

        return [
            'kind' => 'log',
            'web' => false,
            'source' => Source::LOG,
            'status' => null,
            'category' => $category,
            'message' => fn() => sprintf($text, str_contains($text, '"%s"') ? $this->_pick(['/shop/products/linen-shirt', '/blog/spring-sale', '/about', 'en']) : $this->_int(1, 480)),
            'profile' => [],
            'method' => 'GET',
            'paths' => [],
            'csrf' => false,
            'plugin' => $category,
        ] + self::_blueprintDefaults();
    }

    /**
     * Returns the one to three path templates an error is reached through.
     *
     * @return string[]
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _paths(): array
    {
        $all = [
            '/', '/shop', '/shop/products/{slug}', '/blog/{slug}', '/account', '/account/orders/{id}',
            '/search?q={slug}', '/about', '/api/cart', '/auth/callback?code=seed-oauth-code&state=abc123',
        ];
        $paths = [];

        for ($i = $this->_int(1, 3); $i > 0; $i--) {
            $paths[] = (string)$this->_pick($all);
        }

        return array_values(array_unique($paths));
    }

    /**
     * Builds the throwable a blueprint describes, with the file, line and trace set as if it had been thrown there.
     *
     * @param array<string, mixed> $blueprint The blueprint.
     * @param string $message The message.
     * @return Throwable
     * @throws Throwable If the class cannot be instantiated.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _throwable(array $blueprint, string $message): Throwable
    {
        $class = (string)$blueprint['class'];

        if ($blueprint['twig'] !== null) {
            $path = $blueprint['twig']['path'] ?? $this->_root . '/templates/' . $blueprint['twig']['name'];
            $e = new TwigRuntimeError($message, (int)$blueprint['twig']['line'], new TwigSource('', (string)$blueprint['twig']['name'], (string)$path));
        } else {
            $e = $this->_bare($class, $message);
        }

        $this->_set($e, 'file', $this->_root . '/' . $blueprint['thrown']['file']);
        $this->_set($e, 'line', (int)$blueprint['thrown']['line']);
        $this->_set($e, 'trace', $blueprint['trace']);

        $previous = null;

        foreach (array_reverse($blueprint['chain'] ?? []) as $link) {
            $inner = $this->_bare((string)$link['class'], $link['message'] ?? explode("\n", $message)[0]);
            $this->_set($inner, 'file', $this->_root . '/' . $link['site']['file']);
            $this->_set($inner, 'line', (int)$link['site']['line']);
            $this->_set($inner, 'trace', []);

            if ($previous !== null) {
                $this->_set($inner, 'previous', $previous);
            }

            $previous = $inner;
        }

        if ($previous !== null) {
            $this->_set($e, 'previous', $previous);
        }

        return $e;
    }

    /**
     * Creates a throwable of a class without running its constructor, so classes that need a request or a response can be built too.
     *
     * @param string $class The class, or a class that does not exist for `RuntimeException`.
     * @param string $message The message.
     * @return Throwable
     * @throws Throwable If the class cannot be instantiated.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _bare(string $class, string $message): Throwable
    {
        $class = class_exists($class) && is_subclass_of($class, Throwable::class) ? $class : RuntimeException::class;
        $e = (new ReflectionClass($class))->newInstanceWithoutConstructor();
        $this->_set($e, 'message', $message);

        return $e;
    }

    /**
     * Sets a property that PHP declares on `Exception` or `Error`.
     *
     * @param Throwable $e The throwable.
     * @param string $property The property name.
     * @param mixed $value The value.
     * @return void
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _set(Throwable $e, string $property, mixed $value): void
    {
        (new ReflectionProperty($e instanceof Error ? Error::class : Exception::class, $property))->setValue($e, $value);
    }

    // -------------------------------------------------------------------------
    // Seeding one error
    // -------------------------------------------------------------------------

    /**
     * Records one error's occurrences, then applies its triage state.
     *
     * @param DbErrorStore $store The store.
     * @param array<string, mixed> $blueprint The blueprint.
     * @param string $scenario One of the `SCENARIO_WEIGHTS` keys.
     * @param int $days How many days back the first occurrence may be.
     * @param bool $linkIssue Whether to link the error to a GitHub issue.
     * @param list<CarbonImmutable>|null $times When the occurrences happen, oldest first, or null to draw them.
     * @param array<int, array{id: int, groups: string[], plan: ?string}> $users The user each occurrence happens to, by its index in the times; the rest are drawn.
     * @return int The error's ID.
     * @throws Throwable If a write fails.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _seedError(DbErrorStore $store, array $blueprint, string $scenario, int $days, bool $linkIssue, ?array $times = null, array $users = []): int
    {
        $times ??= $this->_times($days, $scenario);
        $count = count($times);
        $errorId = 0;

        // Form posts stay on the front end, since their bodies are front-end forms.
        $where = match (true) {
            $blueprint['where'] !== null => (string)$blueprint['where'],
            $this->_isWeb($blueprint) && $blueprint['method'] === 'GET' && $blueprint['csrf'] !== true => (string)$this->_weighted(self::WHERE_WEIGHTS),
            default => 'site',
        };

        foreach ($times as $index => $at) {
            if ($scenario === 'reopened' && $index === $count - 1) {
                $previous = $times[$index - 1];
                $this->_markResolved($errorId, $previous->addSeconds((int)(($at->getTimestamp() - $previous->getTimestamp()) / 2)));
            }

            $inCp = $where === 'cp' || ($where === 'both' && $this->_chance(50));
            [$occurrence, $context, $request, $visitor, $area] = $this->_occurrence($blueprint, $at, $inCp, $users[$index] ?? null);
            $errorId = $store->record($occurrence, $context, $request, $visitor, $area)->errorId;
        }

        $first = $times[0];
        $last = $times[$count - 1];

        match ($scenario) {
            'resolved' => $this->_markResolved($errorId, $last->addMinutes($this->_int(5, 180))),
            'snoozed' => $this->_markSnoozed($errorId, $first, $this->_now->addHours($this->_int(2, 96)), $this->_int(1, 4) * 24),
            'snoozed-expired' => $this->_markSnoozed($errorId, $first, $last->addHours($this->_int(1, 5)), $this->_int(1, 3) * 24),
            default => null,
        };

        if ($linkIssue) {
            $this->_linkIssue($errorId, $first->addMinutes($this->_int(10, 90)));
        }

        return $errorId;
    }

    /**
     * Returns when an error's occurrences happen, oldest first.
     *
     * The first one is biased towards recent days. Some errors are still
     * happening and some stopped earlier; a snooze that has run out ends well
     * before now, so no later occurrence would have reopened it.
     *
     * @param int $days How many days back the first occurrence may be.
     * @param string $scenario The triage scenario.
     * @return list<CarbonImmutable>
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _times(int $days, string $scenario): array
    {
        $latest = $this->_now->subMinutes($scenario === 'snoozed-expired' ? 480 : 10);
        $draw = $this->_int(0, 999999) / 1000000;
        $first = $this->_now->subSeconds((int)($days * 86400 * $draw * $draw));

        if ($first >= $latest->subHour()) {
            $first = $latest->subHours($this->_int(2, 30));
        }

        $span = $latest->getTimestamp() - $first->getTimestamp();
        $ongoing = in_array($scenario, ['unresolved', 'snoozed', 'reopened'], true) && $this->_chance(65);
        $end = $ongoing ? $span : (int)($span * $this->_int(20, 85) / 100);

        $count = (int)$this->_weighted([1 => 30, 3 => 30, 12 => 24, 45 => 12, 100 => 4]);
        $count = $this->_int(max(1, intdiv($count, 2)), $count + 2);
        $count = min($count, self::MAX_OCCURRENCES, max(1, intdiv(max(1, $end), self::MIN_GAP)));

        if ($scenario === 'reopened') {
            $count = max(2, $count);
        }

        $offsets = [0];

        for ($i = 1; $i < $count; $i++) {
            $offsets[] = $this->_int(0, max(0, $end - $count * self::MIN_GAP));
        }

        sort($offsets);

        $times = [];

        foreach ($offsets as $i => $offset) {
            $times[] = $first->addSeconds($offset + $i * self::MIN_GAP);
        }

        return $times;
    }

    /**
     * Builds one occurrence with its environment, request snapshot and visitor verdict.
     *
     * @param array<string, mixed> $blueprint The blueprint.
     * @param CarbonImmutable $at When it happened.
     * @param bool $inCp Whether it happened in the control panel, to a signed-in user. Only a web GET blueprint is given one.
     * @param array{id: int, groups: string[], plan: ?string}|null $user The signed-in user it happened to, or null to draw one. Only a web blueprint uses it.
     * @return array{0: Occurrence, 1: array<string, mixed>, 2: array<string, mixed>|null, 3: array{verdict: string, reasons: list<string>}, 4: string|null}
     * @throws Throwable If the throwable cannot be built.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _occurrence(array $blueprint, CarbonImmutable $at, bool $inCp = false, ?array $user = null): array
    {
        $source = $this->_text($blueprint, 'source');
        $message = (string)$blueprint['message']();
        $isWeb = $this->_isWeb($blueprint);
        $actor = $isWeb ? ($inCp || $user !== null ? 'user' : (string)$this->_weighted($blueprint['profile'])) : null;
        $user = $actor === 'user' ? ($user ?? $this->_pick($this->_users)) : null;
        $method = (string)$blueprint['method'];
        $form = $isWeb && $method === 'POST' ? $this->_form((string)$blueprint['form']) : null;
        $path = match (true) {
            $form !== null => $form['path'],
            $isWeb && $inCp => $this->_cpPath($blueprint['cpPaths'] ?? self::CP_PATHS),
            $isWeb => $this->_fill((string)$this->_pick($blueprint['paths'])),
            default => null,
        };
        $url = $path === null ? null : $this->_baseUrl . $path;
        $userAgent = $actor === null ? null : $this->_userAgent($actor);
        $headers = $actor === null ? null : $this->_headers($actor, $method, $userAgent, $form, $user !== null);

        $userContext = $user === null ? null : new UserContext(
            $user['id'],
            $user['groups'],
            $user['plan'],
            $this->_chance(30) ? $this->_int(100, 900) : null,
            null,
            $method,
            $this->_baseUrl . $this->_fill((string)$this->_pick(['/', '/shop', '/account', '/blog/{slug}'])),
        );

        $tags = ['site' => [$this->_siteHandles[(int)($this->_int(0, 999) ** 2 / 1000000 * count($this->_siteHandles))]]];
        $tags += $this->_agentTags($userAgent);

        foreach ($blueprint['extraTags'] as $key => $values) {
            $tags[$key] = [(string)$this->_pick($values)];
        }

        if ($blueprint['csrf'] === true && $form !== null) {
            $tags['action'] = [$form['action']];
            $tags['form-page'] = [(string)$this->_pick(['/contact', '/login', '/account/register', '/newsletter'])];
        }

        if ($blueprint['kind'] === 'log') {
            $occurrence = $this->_factory->fromLogMessage((string)$blueprint['category'], $message, null, null, $at, $tags + ['plugin' => [(string)$blueprint['plugin']]]);
        } else {
            $occurrence = $this->_factory->fromThrowable(
                $this->_throwable($blueprint, $message),
                $source,
                $url,
                $blueprint['status'],
                $userContext,
                $at,
                $tags,
            );

            if (!isset($occurrence->tags['plugin']) && $blueprint['plugin'] !== null) {
                $occurrence = $occurrence->withTags(['plugin' => [(string)$blueprint['plugin']]]);
            }
        }

        $occurrence = $occurrence->withTags([self::TAG_KEY => [self::TAG_VALUE]]);

        $request = $this->_snapshot($isWeb, $method, (string)$occurrence->url, $headers, $form, $userAgent);

        $visitor = VisitorClassifier::classify(
            $source,
            $userContext !== null,
            $userAgent,
            $request === null ? null : $request['headers'],
        );

        $requestType = match (true) {
            $inCp => 'cp',
            $blueprint['csrf'] === true => 'action',
            default => 'site',
        };
        $area = $source === Source::WEB ? ($inCp ? EnvironmentContext::AREA_CP : EnvironmentContext::AREA_SITE) : null;

        $extra = array_filter(['job' => $blueprint['job'], 'command' => $blueprint['command']], fn(?array $value) => $value !== null);

        return [$occurrence, $this->_context($source, $userAgent, $requestType, $extra), $request, $visitor, $area];
    }

    /**
     * Returns the browser and OS tags for a user agent.
     *
     * @param string|null $userAgent The user agent, or null for a request that is not a web one.
     * @return array<string, list<string>>
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _agentTags(?string $userAgent): array
    {
        $summary = UserAgentSummary::fromUserAgent($userAgent);
        $tags = [];

        foreach (['browser', 'os'] as $key) {
            if ($summary[$key] !== null) {
                $tags[$key] = [$summary[$key]];
            }
        }

        return $tags;
    }

    /**
     * Builds the request snapshot of a web occurrence.
     *
     * @param bool $isWeb Whether the occurrence came from a web request.
     * @param string $method The HTTP method.
     * @param string $url The masked URL.
     * @param array<string, string>|null $headers The request headers.
     * @param array<string, mixed>|null $form The form being posted, if any.
     * @param string|null $userAgent The user agent.
     * @return array<string, mixed>|null Null for an occurrence that is not from a web request.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _snapshot(bool $isWeb, string $method, string $url, ?array $headers, ?array $form, ?string $userAgent): ?array
    {
        if (!$isWeb || !$this->_storeRequests) {
            return null;
        }

        return RequestSnapshot::build(
            $method,
            $url,
            $headers ?? [],
            $form['raw'] ?? null,
            $form['parsed'] ?? [],
            $form['files'] ?? [],
            $userAgent,
        );
    }

    /**
     * Returns the environment an occurrence is stored with.
     *
     * The versions and plugins are the real ones; the request type and user
     * agent summary are those of the seeded request, since a console process
     * has no web request to read them from.
     *
     * @param string $source One of the `Source` constants.
     * @param string|null $userAgent The user agent, for web occurrences.
     * @param string $requestType The request type of a web occurrence, one of `EnvironmentContext::REQUEST_TYPES`.
     * @param array<string, array<string, mixed>> $extra The queue job or console command, as a capture adds them.
     * @return array<string, mixed>
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _context(string $source, ?string $userAgent, string $requestType, array $extra = []): array
    {
        $this->_contexts[$source] ??= EnvironmentContext::capture(null, $source === Source::WEB ? Source::CONSOLE : $source);
        $context = $this->_contexts[$source];

        if ($source !== Source::WEB) {
            return [...$context, ...$extra];
        }

        $summary = UserAgentSummary::fromUserAgent($userAgent);

        return [
            ...$context,
            'requestType' => $requestType,
            'isLivePreview' => false,
            'browser' => $summary['browser'],
            'os' => $summary['os'],
        ];
    }

    /**
     * Returns a control panel path, under the control panel trigger.
     *
     * @param string[] $paths The path templates to pick from, below the trigger.
     * @return string
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _cpPath(array $paths): string
    {
        $trigger = Craft::$app->getConfig()->getGeneral()->cpTrigger ?? 'admin';
        $path = strtr((string)$this->_pick($paths), ['{id}' => (string)$this->_int(10, 4000)]);

        return '/' . $trigger . '/' . $path;
    }

    /**
     * Fills the placeholders in a path template.
     *
     * @param string $path The path template.
     * @return string
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _fill(string $path): string
    {
        return strtr($path, [
            '{slug}' => (string)$this->_pick(['linen-shirt', 'wool-jumper', 'spring-sale', 'new-arrivals', 'gift-cards', 'care-guide', 'sizing', 'returns', 'cork-tour', 'boots', 'summer-edit', 'faq']),
            '{id}' => (string)$this->_int(1000, 1040),
        ]);
    }

    /**
     * Returns a user agent for a kind of visitor.
     *
     * @param string $actor One of `user`, `human`, `bot` or `tool`.
     * @return string
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _userAgent(string $actor): string
    {
        return (string)$this->_pick(self::USER_AGENTS[$actor === 'user' ? 'human' : $actor]);
    }

    /**
     * Builds the request headers for a kind of visitor.
     *
     * @param string $actor One of `user`, `human`, `bot` or `tool`.
     * @param string $method The HTTP method.
     * @param string|null $userAgent The user agent.
     * @param array<string, mixed>|null $form The form being posted, if any.
     * @param bool $signedIn Whether a user is signed in.
     * @return array<string, string>
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _headers(string $actor, string $method, ?string $userAgent, ?array $form, bool $signedIn): array
    {
        $headers = ['Host' => (string)parse_url($this->_baseUrl, PHP_URL_HOST), 'User-Agent' => (string)$userAgent];

        if ($actor === 'bot') {
            return $headers + ['Accept' => '*/*', 'Accept-Encoding' => 'gzip'];
        }

        if ($actor === 'tool') {
            $headers['Accept'] = '*/*';

            if ($form !== null && $form['json']) {
                $headers['Authorization'] = 'Bearer seed-bearer-token-' . $this->_int(1000, 9999);
            }

            return $headers;
        }

        $headers += [
            'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
            'Accept-Encoding' => 'gzip, deflate, br',
            'Referer' => $this->_baseUrl . $this->_fill((string)$this->_pick(['/', '/shop', '/blog/{slug}'])),
        ];

        // A browser user agent without Accept-Language is how a scripted client dressed as a browser looks.
        if ($signedIn || !$this->_chance(8)) {
            $headers['Accept-Language'] = 'en-IE,en;q=0.9';
        }

        if ($signedIn || $this->_chance(60)) {
            $headers['Cookie'] = 'CraftSessionId=seedsession' . bin2hex($this->_rng->getBytes(6)) . '; CRAFT_CSRF_TOKEN=seedcsrf' . bin2hex($this->_rng->getBytes(4));
        }

        if ($method === 'POST' && $form !== null) {
            $headers['Content-Type'] = $form['json'] ? 'application/json' : 'application/x-www-form-urlencoded';
            $headers['Origin'] = $this->_baseUrl;
        }

        return $headers;
    }

    /**
     * Builds the form or JSON body a POST request carries.
     *
     * @param string $name The form name.
     * @return array{path: string, action: string, json: bool, parsed: array<string, mixed>, raw: ?string, files: list<array<string, mixed>>}
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _form(string $name): array
    {
        $person = $this->_person();
        $token = 'seedcsrf' . bin2hex($this->_rng->getBytes(4));

        $form = match ($name) {
            'contact' => [
                'path' => '/contact',
                'action' => 'contact-form/send',
                'parsed' => [
                    'action' => 'contact-form/send',
                    'fromName' => $person['name'],
                    'fromEmail' => $person['email'],
                    'phone' => $person['phone'],
                    'message' => ['body' => $this->_pick(['Hi, where is my order?', 'Do you ship to Cork?', 'Can I change my delivery address?'])],
                    'CRAFT_CSRF_TOKEN' => $token,
                ],
                'files' => $this->_chance(30) ? [['name' => 'screenshot.png', 'size' => $this->_int(20000, 900000), 'type' => 'image/png']] : [],
            ],
            'login' => [
                'path' => '/login',
                'action' => 'users/login',
                'parsed' => ['action' => 'users/login', 'loginName' => $person['email'], 'password' => self::FAKE_PASSWORD, 'rememberMe' => '1', 'CRAFT_CSRF_TOKEN' => $token],
            ],
            'register' => [
                'path' => '/account/register',
                'action' => 'users/save-user',
                'parsed' => [
                    'action' => 'users/save-user',
                    'email' => $person['email'],
                    'firstName' => $person['first'],
                    'lastName' => $person['last'],
                    'password' => self::FAKE_PASSWORD,
                    'confirmPassword' => self::FAKE_PASSWORD,
                    'CRAFT_CSRF_TOKEN' => $token,
                ],
            ],
            'checkout' => [
                'path' => '/shop/checkout',
                'action' => 'commerce/cart/update-cart',
                'parsed' => [
                    'action' => 'commerce/cart/update-cart',
                    'email' => $person['email'],
                    'billingAddress' => [
                        'fullName' => $person['name'],
                        'addressLine1' => $this->_int(1, 99) . ' Example Street',
                        'locality' => 'Cork',
                        'postalCode' => 'T12 ' . $this->_pick(['AB12', 'XY34', 'CD56']),
                        'phone' => $person['phone'],
                    ],
                    'gatewayId' => (string)$this->_int(1, 3),
                    'CRAFT_CSRF_TOKEN' => $token,
                ],
            ],
            'newsletter' => [
                'path' => '/newsletter',
                'action' => 'newsletter/subscribe',
                'parsed' => ['action' => 'newsletter/subscribe', 'email' => $person['email'], 'name' => $person['name'], 'CRAFT_CSRF_TOKEN' => $token],
            ],
            'api-login' => [
                'path' => '/api/login',
                'action' => 'api/login',
                'json' => ['email' => $person['email'], 'password' => self::FAKE_PASSWORD, 'device' => $this->_pick(['ios', 'android', 'web'])],
            ],
            default => [
                'path' => '/api/cart',
                'action' => 'api/cart',
                'json' => [
                    'customer' => ['name' => $person['name'], 'email' => $person['email'], 'phone' => $person['phone']],
                    'items' => [['sku' => 'SKU-' . $this->_int(100, 999), 'qty' => $this->_int(1, 4)]],
                    'apiKey' => 'seed-api-key-' . $this->_int(1000, 9999),
                ],
            ],
        };

        $json = isset($form['json']);

        return [
            'path' => $form['path'],
            'action' => $form['action'],
            'json' => $json,
            'parsed' => $json ? [] : $form['parsed'],
            'raw' => $json ? (string)json_encode($form['json']) : null,
            'files' => $form['files'] ?? [],
        ];
    }

    // -------------------------------------------------------------------------
    // Showcase
    // -------------------------------------------------------------------------

    /**
     * Seeds one error for each `SHOWCASE` state and returns their IDs by label.
     *
     * @param DbErrorStore $store The store.
     * @return array<string, int>
     * @throws RuntimeException If a crowd user cannot be saved, or a showcase error cannot be given its own fingerprint.
     * @throws Throwable If a write fails.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _seedShowcase(DbErrorStore $store): array
    {
        $now = $this->_now;
        $ids = [];

        $blueprint = $this->_showcaseBlueprint('guzzle');
        $times = [];

        // One occurrence inside each of the last 41 clock hours, the current one included, so each gets its own hour row.
        for ($hours = 40; $hours >= 0; $hours--) {
            $times[] = $now->startOfHour()->subHours($hours)->addMinutes($this->_int(0, $hours === 0 ? min(55, $now->minute) : 55));
        }

        $ids['hourly-now'] = $this->_seedError($store, $blueprint, 'unresolved', 0, false, $times);

        $blueprint = $this->_showcaseBlueprint('console');
        $blueprint['message'] = fn() => sprintf('Customer sync stopped at page %d: the database connection was lost.', $this->_int(2, 9));
        $blueprint['command'] = [
            'route' => 'site-module/sync/customers',
            'arguments' => ['--endpoint=https://crm.example.com/v2/customers', '--api-key=' . Redactor::MASK, '--limit=500'],
        ];
        $blueprint['chain'] = [
            ['class' => YiiDbException::class, 'message' => 'SQLSTATE[HY000] [2002] Connection refused', 'site' => $this->_fixedSite('db')],
            ['class' => PDOException::class, 'message' => 'SQLSTATE[HY000] [2002] Connection refused', 'site' => $this->_fixedSite('db')],
        ];
        $ids['console-chain'] = $this->_seedError($store, $blueprint, 'unresolved', 0, false, $this->_spread($now->subDays(3), $now->subHours(2), 6));

        $blueprint = $this->_showcaseBlueprint('queue');
        $blueprint['message'] = fn() => 'Webhook delivery to https://hooks.example.com/orders failed after 3 attempts.';
        $blueprint['job'] = ['class' => 'modules\\jobs\\DeliverWebhook', 'description' => 'Delivering a webhook', 'attempt' => 3, 'id' => (string)$this->_int(1000, 99999)];
        $blueprint['chain'] = [
            ['class' => ConnectException::class, 'message' => 'cURL error 28: Operation timed out after 10001 milliseconds with 0 bytes received', 'site' => $this->_fixedSite('guzzle')],
        ];
        $ids['queue-job'] = $this->_seedError($store, $blueprint, 'unresolved', 0, false, $this->_spread($now->subDays(2), $now->subMinutes(50), 9));

        $layout = 'vendor/craftcms/cms/src/templates/_layouts/elementindex.twig';
        $blueprint = $this->_showcaseBlueprint('twig');
        $blueprint['twig'] = ['name' => '_layouts/elementindex', 'line' => $this->_lineHolding($layout, 'selectedSite.uiLabel'), 'path' => $this->_root . '/' . $layout];
        $blueprint['message'] = fn() => 'Impossible to access an attribute ("uiLabel") on a null variable.';
        $blueprint['where'] = 'cp';
        $blueprint['cpPaths'] = ['entries/blog', 'entries/pages', 'entries'];

        if (!$this->_claim($blueprint)) {
            throw new RuntimeException('Could not find a free fingerprint for the showcase control panel template error.');
        }

        $ids['cp-template'] = $this->_seedError($store, $blueprint, 'unresolved', 0, false, $this->_spread($now->subDays(5), $now->subHours(3), 7));

        $blueprint = $this->_showcaseBlueprint('undefined-key');
        $blueprint['profile'] = ['human' => 40, 'bot' => 45, 'user' => 15];
        $blueprint['where'] = 'site';
        $ids['crawler'] = $this->_seedError($store, $blueprint, 'unresolved', 0, false, $this->_spread($now->subDays(6), $now->subMinutes(25), 40));

        $blueprint = $this->_showcaseBlueprint('type-error');
        $blueprint['method'] = 'POST';
        $blueprint['form'] = 'api-cart';
        $blueprint['profile'] = ['tool' => 50, 'human' => 50];
        $id = $this->_seedError($store, $blueprint, 'unresolved', 0, false, $this->_spread($now->subDays(3), $now->subMinutes(15), 8));
        $this->_setNewestMethod($id, ';id');
        $ids['curl-guard'] = $id;

        $crowd = $this->_ensureCrowd();
        $deleted = $crowd[count($crowd) - 1];
        $times = $this->_spread($now->subDays(10), $now->subMinutes(20), 30);
        $users = [];

        foreach (array_keys($times) as $index) {
            $users[$index] = $crowd[$index % count($crowd)];
        }

        $users[count($times) - 1] = $deleted;

        // Deleting a user erases its rows, so the user is trashed before its occurrences are recorded, as for a request still running when the user was deleted.
        $deletedUser = User::find()->id($deleted['id'])->status(null)->one();

        if ($deletedUser !== null) {
            Craft::$app->getElements()->deleteElement($deletedUser);
        }

        $blueprint = $this->_showcaseBlueprint('forbidden');
        $blueprint['where'] = 'site';
        $ids['crowd'] = $this->_seedError($store, $blueprint, 'unresolved', 0, false, $times, $users);

        $blueprint = $this->_showcaseBlueprint('config');
        $blueprint['extraTags'] = ['tenant' => ['acme', 'globex', 'initech', 'umbrella']];
        $ids['tag-key'] = $this->_seedError($store, $blueprint, 'unresolved', 0, false, $this->_spread($now->subDays(8), $now->subHours(2), 20));

        $blueprint = $this->_showcaseBlueprint('db');
        $ids['older-than-30-days'] = $this->_seedError($store, $blueprint, 'reopened', 0, false, $this->_spread($now->subDays(45), $now->subDays(1), 26));

        $blueprint = $this->_showcaseBlueprint('type-error');
        $ids['trimmed'] = $this->_seedError($store, $blueprint, 'unresolved', 0, false, $this->_spread($now->subDays(7), $now->subMinutes(5), $store->occurrencesPerError + 250));

        return $ids;
    }

    /**
     * Returns a blueprint of a kind whose fingerprint no earlier error has.
     *
     * @param string $kind One of the `KIND_WEIGHTS` keys other than `log`.
     * @return array<string, mixed>
     * @throws RuntimeException If every attempt reaches a fingerprint already taken.
     * @throws Throwable If the throwable cannot be built.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _showcaseBlueprint(string $kind): array
    {
        for ($attempt = 0; $attempt < 40; $attempt++) {
            $blueprint = $this->_blueprint($kind);

            if ($blueprint !== null) {
                return $blueprint;
            }
        }

        throw new RuntimeException("Could not find a free fingerprint for a showcase $kind error.");
    }

    /**
     * Returns times between two moments, oldest first, the first at the start.
     *
     * @param CarbonImmutable $from The first time.
     * @param CarbonImmutable $to The latest a time may be.
     * @param int $count How many times.
     * @return list<CarbonImmutable>
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _spread(CarbonImmutable $from, CarbonImmutable $to, int $count): array
    {
        $span = max(0, $to->getTimestamp() - $from->getTimestamp());
        $offsets = [0];

        for ($i = 1; $i < $count; $i++) {
            $offsets[] = $this->_int(0, $span);
        }

        sort($offsets);

        return array_map(fn(int $offset) => $from->addSeconds($offset), $offsets);
    }

    /**
     * Overwrites the stored method of an error's newest occurrence, as a row stored before methods were checked can hold anything.
     *
     * @param int $errorId The error's ID.
     * @param string $method The method to store.
     * @return void
     * @throws Throwable If the write fails.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _setNewestMethod(int $errorId, string $method): void
    {
        $row = (new Query())
            ->select(['id', 'request'])
            ->from(OccurrenceRecord::tableName())
            ->where(['errorId' => $errorId])
            ->orderBy(['occurredAt' => SORT_DESC, 'id' => SORT_DESC])
            ->one();

        if (!is_array($row) || $row['request'] === null) {
            return;
        }

        $request = Json::decode((string)$row['request']);

        if (!is_array($request)) {
            return;
        }

        $request['method'] = $method;
        Db::update(OccurrenceRecord::tableName(), ['request' => Json::encode($request)], ['id' => (int)$row['id']]);
    }

    // -------------------------------------------------------------------------
    // Triage state
    // -------------------------------------------------------------------------

    /**
     * Resolves an error, with an activity entry that sometimes carries a note.
     *
     * @param int $errorId The error's ID.
     * @param CarbonImmutable $at When it was resolved, capped at the seed's now.
     * @return void
     * @throws Throwable If a write fails.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _markResolved(int $errorId, CarbonImmutable $at): void
    {
        Db::update(ErrorRecord::tableName(), ['status' => Status::RESOLVED, 'snoozedUntil' => null], ['id' => $errorId]);
        $this->_activity($errorId, Inbox::ACTION_RESOLVED, $at, $this->_chance(60) ? (string)$this->_pick([
            'Fixed in the next release.',
            'Third-party API was down. Back up now.',
            'Bot traffic, nothing to fix.',
            'Missing null check added.',
            'Config was wrong on staging.',
        ]) : null, null);
    }

    /**
     * Snoozes an error until a time.
     *
     * @param int $errorId The error's ID.
     * @param CarbonImmutable $firstSeen When the error first happened; the snooze starts after it.
     * @param CarbonImmutable $until When the snooze ends.
     * @param int $hours The snooze length recorded in the activity.
     * @return void
     * @throws Throwable If a write fails.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _markSnoozed(int $errorId, CarbonImmutable $firstSeen, CarbonImmutable $until, int $hours): void
    {
        $start = $until->subHours($hours);
        $start = $start < $firstSeen ? $firstSeen->addMinutes($this->_int(5, 60)) : $start;

        Db::update(ErrorRecord::tableName(), [
            'status' => Status::SNOOZED,
            'snoozedUntil' => Db::prepareDateForDb($until),
        ], ['id' => $errorId]);
        $this->_activity($errorId, Inbox::ACTION_SNOOZED, $start, null, (string)$hours);
    }

    /**
     * Links an error to a GitHub issue without calling GitHub.
     *
     * @param int $errorId The error's ID.
     * @param CarbonImmutable $at When the issue was created.
     * @return void
     * @throws Throwable If a write fails.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _linkIssue(int $errorId, CarbonImmutable $at): void
    {
        $number = $this->_int(100, 400);

        Db::update(ErrorRecord::tableName(), [
            'issueTracker' => self::ISSUE_TRACKER,
            'issueNumber' => $number,
            'issueUrl' => "https://github.com/example-org/example-site/issues/$number",
            'issueState' => 'open',
            'issueCheckedAt' => Db::prepareDateForDb($this->_now),
        ], ['id' => $errorId]);
        $this->_activity($errorId, Issues::ACTION_ISSUE_CREATED, $at, null, '#' . $number);
    }

    /**
     * Adds an activity entry, attributed to an admin when there is one.
     *
     * @param int $errorId The error's ID.
     * @param string $action The activity action.
     * @param CarbonImmutable $at When it happened, capped at the seed's now.
     * @param string|null $note The note.
     * @param string|null $detail The detail.
     * @return void
     * @throws Throwable If the write fails.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _activity(int $errorId, string $action, CarbonImmutable $at, ?string $note, ?string $detail): void
    {
        Db::insert(ActivityRecord::tableName(), [
            'errorId' => $errorId,
            'action' => $action,
            'userId' => $this->_adminId,
            'note' => $note,
            'detail' => $detail,
            'dateCreated' => Db::prepareDateForDb(min($at, $this->_now)),
        ]);
    }

    // -------------------------------------------------------------------------
    // Summary
    // -------------------------------------------------------------------------

    /**
     * Counts what the seed wrote.
     *
     * @param int[] $ids The seeded error IDs.
     * @return array{errors: int, occurrences: int, users: int, sources: array<string, int>, statuses: array<string, int>, visitors: array<string, int>}
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _summarise(array $ids): array
    {
        $group = function(string $table, string $column, string $key) use ($ids): array {
            $rows = (new Query())
                ->select([$column, 'n' => 'COUNT(*)'])
                ->from($table)
                ->where([$key => $ids])
                ->groupBy($column)
                ->all();

            $counts = [];

            foreach ($rows as $row) {
                $counts[(string)($row[$column] ?? 'none')] = (int)$row['n'];
            }

            ksort($counts);

            return $counts;
        };

        $visitors = $group(OccurrenceRecord::tableName(), 'visitor', 'errorId');

        return [
            'errors' => count($ids),
            'occurrences' => array_sum($visitors),
            'users' => (int)User::find()->status(null)->email(self::USER_PREFIX . '*')->count(),
            'sources' => $group(ErrorRecord::tableName(), 'source', 'id'),
            'statuses' => $group(ErrorRecord::tableName(), 'status', 'id'),
            'visitors' => $visitors,
        ];
    }
}
