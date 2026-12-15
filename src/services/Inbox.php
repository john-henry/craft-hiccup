<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

namespace johnhenry\hiccup\services;

use Carbon\CarbonImmutable;
use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\elements\User;
use craft\helpers\Db;
use craft\helpers\Json;
use craft\helpers\UrlHelper;
use InvalidArgumentException;
use johnhenry\hiccup\helpers\CodeHighlighter;
use johnhenry\hiccup\helpers\EnvironmentContext;
use johnhenry\hiccup\helpers\ErrorHeading;
use johnhenry\hiccup\helpers\PluginAttribution;
use johnhenry\hiccup\helpers\QuotedCode;
use johnhenry\hiccup\helpers\RequestBody;
use johnhenry\hiccup\helpers\TagKeys;
use johnhenry\hiccup\Hiccup;
use johnhenry\hiccup\models\SettingsModel;
use johnhenry\hiccup\records\ActivityRecord;
use johnhenry\hiccup\records\ErrorDayRecord;
use johnhenry\hiccup\records\ErrorRecord;
use johnhenry\hiccup\records\ErrorTagRecord;
use johnhenry\hiccup\records\ErrorUserRecord;
use johnhenry\hiccup\records\OccurrenceRecord;
use johnhenry\hiccup\storage\DbErrorStore;
use johnhenry\hiccupcore\Fingerprinter;
use johnhenry\hiccupcore\MessageSummary;
use johnhenry\hiccupcore\Occurrence;
use johnhenry\hiccupcore\PersonalData;
use johnhenry\hiccupcore\QuotedSource;
use johnhenry\hiccupcore\Redactor;
use johnhenry\hiccupcore\Source;
use johnhenry\hiccupcore\Status;
use johnhenry\hiccupcore\Visitor;
use SplFileObject;
use Throwable;
use yii\db\Exception as DbException;
use yii\db\Expression;

/**
 * Reads the inbox and applies triage actions to it.
 *
 * The query methods are public so other plugins can show errors in their own
 * screens. They check no permissions: that stays with the caller.
 *
 * An error that was snoozed and whose snooze has run out counts as unresolved
 * everywhere the inbox reads, even before a new occurrence moves its stored
 * status back.
 *
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */
class Inbox extends Component
{
    // =========================================================================
    // Const Properties
    // =========================================================================

    /**
     * @var string[] The inbox tabs, in display order.
     */
    public const TABS = ['unresolved', 'snoozed', 'resolved', 'all'];

    /**
     * @var int[] The snooze lengths on offer, in hours.
     */
    public const SNOOZE_HOURS = [24, 168];

    /**
     * @var string[] The columns the inbox can be sorted by, highest first.
     */
    public const SORTS = ['lastSeen', 'firstSeen', 'count', 'userCount'];

    /**
     * @var string[] The orders the errors one user hit can be listed in: most recently hit first, or most often hit first.
     */
    public const USER_SORTS = ['recent', 'frequent'];

    /**
     * @var int How many hours after its first occurrence an error counts as new, as long as its status has never changed and it isn't snoozed.
     */
    public const NEW_HOURS = 24;

    /**
     * @var string[] The inbox's quick filters: needs attention, affecting signed-in users, new, reopened, rising, and without a GitHub issue.
     */
    public const QUICK_FILTERS = ['attention', 'users', 'new', 'reopened', 'rising', 'noIssue'];

    /**
     * @var string[] The rules that put an unresolved error under Needs attention, in the order its reasons are listed.
     */
    public const ATTENTION_RULES = ['reopened', 'rising', 'users', 'new'];

    /**
     * @var int The fewest occurrences in the last 24 hours that can make an error rising.
     */
    public const RISING_MIN = 5;

    /**
     * @var int Errors per inbox page.
     */
    public const PER_PAGE = 25;

    /**
     * @var int The UTC days an inbox row's trend covers, ending today.
     */
    public const TREND_DAYS = 14;

    /**
     * @var int The most errors one "select all that match" request changes.
     */
    public const BULK_LIMIT = 1000;

    /**
     * @var string[] The bulk actions.
     */
    public const BULK_ACTIONS = ['resolve', 'unresolve', 'snooze', 'delete'];

    /**
     * @var int The longest a resolve note may be, in characters.
     */
    public const MAX_NOTE_LENGTH = 1000;

    /**
     * @var string The plugin filter value for errors no plugin or module was attributed to.
     */
    public const SITE_CODE = '_site';

    /**
     * @var string[] The values of the GitHub issue filter: errors with an issue, or without one.
     */
    public const ISSUE_OPTIONS = ['has', 'none'];

    /**
     * @var string[] The values of the where filter: front end or control panel.
     */
    public const WHERE_OPTIONS = [EnvironmentContext::AREA_SITE, EnvironmentContext::AREA_CP];

    /**
     * @var string The cache key for the unresolved count.
     */
    public const UNRESOLVED_COUNT_CACHE_KEY = 'hiccup:unresolved-count';

    /**
     * @var int How long the unresolved count is cached, in seconds.
     */
    public const UNRESOLVED_COUNT_CACHE_DURATION = 300;

    /**
     * @var string The activity action for a resolve.
     */
    public const ACTION_RESOLVED = 'resolved';

    /**
     * @var string The activity action for an unresolve.
     */
    public const ACTION_UNRESOLVED = 'unresolved';

    /**
     * @var string The activity action for a snooze.
     */
    public const ACTION_SNOOZED = 'snoozed';

    /**
     * @var string Marks a resolve, unresolve or snooze made through Craft's MCP server, in place of the control panel.
     */
    public const VIA_MCP = 'mcp';

    /**
     * @var int The furthest ahead a snooze can be set to end, in days.
     */
    public const MAX_SNOOZE_DAYS = 365;

    /**
     * @var int The hours that count as recent: an error with an occurrence in them is still happening.
     */
    public const ACTIVE_HOURS = 24;

    /**
     * @var int The oldest an error can be, by its first occurrence, and still be charted by the hour.
     */
    public const HOURLY_MAX_AGE_HOURS = 48;

    /**
     * @var string[] The periods the dashboard widget can cover.
     */
    public const WIDGET_PERIODS = ['24h', '7d', '30d'];

    /**
     * @var string[] The orders the dashboard widget can list errors in: new and reopened first, most frequent in the period, or most recent.
     */
    public const WIDGET_ORDERS = ['new', 'count', 'recent'];

    /**
     * @var string[] The sources the dashboard widget can be limited to.
     */
    public const WIDGET_SOURCES = ['any', Source::WEB, Source::CONSOLE, Source::QUEUE];

    /**
     * @var int The most errors the dashboard widget lists.
     */
    public const WIDGET_MAX_LIMIT = 20;

    /**
     * @var int The days of history behind the chart and the month window.
     */
    private const CHART_DAYS = 30;

    /**
     * @var int The fewest days a daily chart shows, reaching back before the first occurrence when it is more recent.
     */
    private const CHART_MIN_DAYS = 7;

    /**
     * @var int Lines of code shown either side of a frame's line.
     */
    private const CONTEXT_LINES = 5;

    /**
     * @var int The longest code line shown, in characters.
     */
    private const MAX_CONTEXT_LINE_LENGTH = 500;

    /**
     * @var string[] Tag keys shown in the breakdown, in this order, ahead of any third-party keys.
     */
    private const BREAKDOWN_KEYS = ['path', 'action', 'form-page', 'plan', 'group', 'site', 'browser', 'os', 'visitor'];

    /**
     * @var int The most messages read at once when a search reads them masked.
     */
    private const SEARCH_BATCH = 500;

    /**
     * @var string The tag key that holds the handle of the site a request was on.
     */
    private const SITE_TAG = 'site';

    /**
     * @var string[] The activity actions that change an error's status.
     */
    private const STATUS_ACTIONS = [self::ACTION_RESOLVED, self::ACTION_UNRESOLVED, DbErrorStore::ACTION_REOPENED];

    /**
     * @var string[] The ways other than the control panel a triage action can be made, as `via` values.
     */
    private const VIAS = [self::VIA_MCP];

    /**
     * @var string[] Columns read for an inbox row.
     */
    private const LIST_COLUMNS = [
        'id', 'class', 'message', 'file', 'line', 'source', 'statusCode', 'status', 'snoozedUntil',
        'count', 'userCount', 'anonymousCount', 'firstSeen', 'lastSeen', 'plugin',
        'issueNumber', 'issueUrl', 'issueState',
    ];

    // =========================================================================
    // Private Properties
    // =========================================================================

    /**
     * @var array<string, array<string, int>> The plugin facets by tab, with `:site` for a site filter and `|user:id` for a user filter, read once for the request in [[_pluginFacetsRequest]].
     */
    private array $_pluginFacets = [];

    /**
     * @var object|null The request the plugin facets were read in.
     */
    private ?object $_pluginFacetsRequest = null;

    // =========================================================================
    // Public Methods
    // =========================================================================

    /**
     * Returns one page of errors, highest first by the sort column.
     *
     * Each row also carries:
     *
     * - `isNew`: first seen within [[NEW_HOURS]] hours, with no status change
     *   ever logged, and not snoozed
     * - `reopened`: its latest status change is a reopening and it isn't
     *   snoozed, with `reopenedAt` set to when
     * - `days`: its counts for the last 30 UTC days, oldest first, and `last30` their sum
     * - `trend`: the last [[TREND_DAYS]] of those days, oldest first, each
     *   with `day` (the UTC day's start) and `count`
     * - `recent`: `last24` and `previous24`, its occurrences in the current UTC
     *   hour and the 23 before it, and in the 24 hours before those, from its
     *   hour rows
     * - `rising`: `last24` is at least [[RISING_MIN]] and more than `previous24`
     * - `reasons`: why an unresolved error needs attention, empty otherwise. Each
     *   reason has `rule`, one of [[ATTENTION_RULES]], with `at` for `reopened` (when
     *   it was reopened) and `new` (when first seen), `count` for `users`, and
     *   `previous` and `last` for `rising`.
     *
     * The quick filters narrow the page further, all of them at once:
     *
     * - `attention`: unresolved, and reopened, new, hit signed-in users or rising
     * - `users`: hit signed-in users
     * - `new`: as `isNew` above
     * - `reopened`: as `reopened` above
     * - `rising`: as `rising` above
     * - `noIssue`: has no issue
     *
     * `$site` keeps the errors tagged with that site and seen on a web
     * request. Console commands, queue jobs and log messages run outside any
     * site, so an error seen only there is left out.
     *
     * The page reads in six queries. `attention` and `rising` filter with a
     * grouped subquery of the hour rows inside the count and the rows, and
     * the page's own rows are judged rising from their hour rows over the
     * same window, so a row the filter kept always reads as rising.
     *
     * @param string $tab One of [[TABS]].
     * @param string $search Text to find in the class, message or file.
     * @param int $page The page, from 1.
     * @param string $sort One of [[SORTS]].
     * @param string|null $plugin A plugin handle, `module:<name>`, or [[SITE_CODE]].
     * @param array<string, string> $tags Tag values the error must have, by key.
     * @param bool $hideBots Whether to leave out errors that only bots hit.
     * @param string|null $where One of [[WHERE_OPTIONS]] to keep only errors seen there, or null for anywhere.
     * @param string|null $githubIssue One of [[ISSUE_OPTIONS]] to keep only errors with or without an issue, or null for either.
     * @param string[] $quick Any of [[QUICK_FILTERS]].
     * @param int $perPage The errors per page, at least one.
     * @param bool $searchMessage Whether the search reads the message as well as the class and file.
     * @param string|null $site A site handle to keep only the errors seen on a web request to that site, or null for every error.
     * @param int|null $user A user ID to keep only the errors that user hit, stub rows included, or null for every error.
     * @param bool $maskPersonal Whether the search reads each message as `PersonalData::text()` masks it, for a viewer who may not see personal information, so masked text never matches.
     * @return array{errors: array<int, array<string, mixed>>, total: int}
     * @throws InvalidArgumentException If the tab, sort or a quick filter is unknown.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function getPage(
        string $tab,
        string $search,
        int $page,
        string $sort = 'lastSeen',
        ?string $plugin = null,
        array $tags = [],
        bool $hideBots = false,
        ?string $where = null,
        ?string $githubIssue = null,
        array $quick = [],
        int $perPage = self::PER_PAGE,
        bool $searchMessage = true,
        ?string $site = null,
        ?int $user = null,
        bool $maskPersonal = false,
    ): array {
        if (!in_array($sort, self::SORTS, true)) {
            throw new InvalidArgumentException("Unknown sort: $sort");
        }

        $perPage = max(1, $perPage);
        $window = $this->_recentWindow();
        $query = $this->_filteredQuery($tab, $search, $plugin, $tags, $hideBots, $where, $githubIssue, $quick, $window, $searchMessage, $site, $user, $maskPersonal);
        $total = (int)(clone $query)->count();

        $rows = $query
            ->select(self::LIST_COLUMNS)
            ->orderBy([$sort => SORT_DESC, 'id' => SORT_DESC])
            ->offset((max(1, $page) - 1) * $perPage)
            ->limit($perPage)
            ->all();

        return [
            'errors' => $this->_decorate(array_map(fn(array $row) => $this->_hydrate($row), $rows), true, $window),
            'total' => $total,
        ];
    }

    /**
     * Returns how many errors match an inbox filter, without reading any of them.
     *
     * Takes the same filters as [[getPage()]].
     *
     * @param string $tab One of [[TABS]].
     * @param string $search Text to find in the class, message or file.
     * @param string|null $plugin A plugin handle, `module:<name>`, or [[SITE_CODE]].
     * @param bool $hideBots Whether to leave out errors that only bots hit.
     * @param string|null $where One of [[WHERE_OPTIONS]], or null for anywhere.
     * @param string|null $githubIssue One of [[ISSUE_OPTIONS]], or null for either.
     * @param string[] $quick Any of [[QUICK_FILTERS]].
     * @param string|null $site A site handle, as [[getPage()]] takes it, or null for every error.
     * @param int|null $user A user ID, as [[getPage()]] takes it, or null for every error.
     * @param bool $maskPersonal Whether the search reads masked messages, as [[getPage()]] takes it.
     * @return int
     * @throws InvalidArgumentException If the tab or a quick filter is unknown.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function getMatchingCount(
        string $tab,
        string $search,
        ?string $plugin = null,
        bool $hideBots = false,
        ?string $where = null,
        ?string $githubIssue = null,
        array $quick = [],
        ?string $site = null,
        ?int $user = null,
        bool $maskPersonal = false,
    ): int {
        return (int)$this->_filteredQuery($tab, $search, $plugin, [], $hideBots, $where, $githubIssue, $quick, site: $site, user: $user, maskPersonal: $maskPersonal)->count();
    }

    /**
     * Returns how many errors each tab holds.
     *
     * @param string|null $site A site handle, as [[getPage()]] takes it, or null for every error.
     * @param int|null $user A user ID, as [[getPage()]] takes it, or null for every error.
     * @return array<string, int> Counts keyed by tab.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function getTabCounts(?string $site = null, ?int $user = null): array
    {
        $counts = [];

        foreach (self::TABS as $tab) {
            $counts[$tab] = (int)$this->_filteredQuery($tab, '', null, [], site: $site, user: $user)->count();
        }

        return $counts;
    }

    /**
     * Returns how many errors on a tab each plugin was attributed, for the filter menu.
     *
     * Errors with no attribution are counted under [[SITE_CODE]]. Each tab is
     * read once per request, since every dashboard widget's settings list
     * the plugins; a triage action through this service reads them afresh.
     *
     * @param string $tab One of [[TABS]].
     * @return array<string, int> Counts keyed by plugin, highest first.
     * @throws InvalidArgumentException If the tab is unknown.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function getPluginFacets(string $tab): array
    {
        return $this->getSitePluginFacets($tab, null);
    }

    /**
     * Returns how many errors on a tab each plugin was attributed, on one site or on every site.
     *
     * The same counts as [[getPluginFacets()]], read once per request for
     * each tab, site and user.
     *
     * @param string $tab One of [[TABS]].
     * @param string|null $site A site handle, as [[getPage()]] takes it, or null for every error.
     * @param int|null $user A user ID, as [[getPage()]] takes it, or null for every error.
     * @return array<string, int> Counts keyed by plugin, highest first.
     * @throws InvalidArgumentException If the tab is unknown.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public function getSitePluginFacets(string $tab, ?string $site, ?int $user = null): array
    {
        $request = Craft::$app->getRequest();
        $cacheKey = $tab . ($site === null ? '' : ":$site") . ($user === null ? '' : "|user:$user");

        if ($this->_pluginFacetsRequest !== $request) {
            $this->_pluginFacets = [];
            $this->_pluginFacetsRequest = $request;
        }

        if (isset($this->_pluginFacets[$cacheKey])) {
            return $this->_pluginFacets[$cacheKey];
        }

        $rows = $this->_filteredQuery($tab, '', null, [], site: $site, user: $user)
            ->select(['plugin', 'total' => 'COUNT(*)'])
            ->groupBy(['plugin'])
            ->all();

        $facets = [];

        foreach ($rows as $row) {
            $key = $row['plugin'] === null || $row['plugin'] === '' ? self::SITE_CODE : (string)$row['plugin'];
            $facets[$key] = ($facets[$key] ?? 0) + (int)$row['total'];
        }

        arsort($facets);

        return $this->_pluginFacets[$cacheKey] = $facets;
    }

    /**
     * Returns how many errors on a tab were seen on the front end and in the control panel, for the filter menu.
     *
     * An error seen in both is counted in both.
     *
     * @param string $tab One of [[TABS]].
     * @param string|null $site A site handle, as [[getPage()]] takes it, or null for every error.
     * @param int|null $user A user ID, as [[getPage()]] takes it, or null for every error.
     * @return array{site: int, cp: int}
     * @throws InvalidArgumentException If the tab is unknown.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function getWhereFacets(string $tab, ?string $site = null, ?int $user = null): array
    {
        return [
            'site' => (int)$this->_filteredQuery($tab, '', null, [], false, EnvironmentContext::AREA_SITE, site: $site, user: $user)->count(),
            'cp' => (int)$this->_filteredQuery($tab, '', null, [], false, EnvironmentContext::AREA_CP, site: $site, user: $user)->count(),
        ];
    }

    /**
     * Returns how many errors on a tab have a GitHub issue and how many don't, for the filter menu.
     *
     * @param string $tab One of [[TABS]].
     * @param string|null $site A site handle, as [[getPage()]] takes it, or null for every error.
     * @param int|null $user A user ID, as [[getPage()]] takes it, or null for every error.
     * @return array{has: int, none: int}
     * @throws InvalidArgumentException If the tab is unknown.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function getIssueFacets(string $tab, ?string $site = null, ?int $user = null): array
    {
        $counts = $this->_filteredQuery($tab, '', null, [], site: $site, user: $user)
            ->select(['total' => 'COUNT(*)', 'has' => 'COUNT([[issueNumber]])'])
            ->one();
        $has = (int)($counts['has'] ?? 0);

        return [
            'has' => $has,
            'none' => (int)($counts['total'] ?? 0) - $has,
        ];
    }

    /**
     * Returns a readable name for an attribution value.
     *
     * @param string|null $plugin A plugin handle, `module:<name>`, [[SITE_CODE]] or null.
     * @return string
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function getPluginLabel(?string $plugin): string
    {
        if ($plugin === null || $plugin === '' || $plugin === self::SITE_CODE) {
            return Craft::t('hiccup', 'Site code');
        }

        if (str_starts_with($plugin, 'module:')) {
            return Craft::t('hiccup', 'Module: {name}', ['name' => substr($plugin, 7)]);
        }

        return Craft::$app->getPlugins()->getPlugin($plugin)->name ?? $plugin;
    }

    /**
     * Returns who a file's code belongs to, as the stack trace labels a frame in it.
     *
     * That is the plugin or module that owns the file, else its Composer
     * package as `<org>/<pkg>`, else "Site code" for other files inside the
     * project, or null for a file outside it. A template is owned by the file
     * it resolves to.
     *
     * @param string $file The file, relative to the project root, or `templates:<name>`.
     * @return string|null
     *
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public function getFileOwnerLabel(string $file): ?string
    {
        $root = realpath((string)Craft::getAlias('@root'));
        $path = $this->_normalisePath($file, $root);

        if ($path === '') {
            return null;
        }

        $ownedPath = $path;

        if (str_starts_with($path, 'templates:')) {
            $storage = realpath(Craft::$app->getPath()->getStoragePath(false));
            $ownedPath = $this->_fileState($path, $root, $storage)['path'] ?? '';
        }

        return $this->_ownerLabel(PluginAttribution::forFile($ownedPath), $this->_package($ownedPath), $this->_isInApp($path));
    }

    /**
     * Returns the version of the blamed plugin recorded in an occurrence's environment.
     *
     * @param string|null $plugin The attributed plugin or `module:` handle.
     * @param array<string, mixed>|null $context The decoded environment, as `context` from [[getOccurrence()]].
     * @return string|null Null for modules, site code, or when no version was recorded.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function pluginVersion(?string $plugin, ?array $context): ?string
    {
        if ($plugin === null || $plugin === '' || str_starts_with($plugin, 'module:')) {
            return null;
        }

        $version = $context['plugins'][$plugin] ?? null;

        return is_scalar($version) && (string)$version !== '' ? (string)$version : null;
    }

    /**
     * Returns one error, or null when there is none with that ID.
     *
     * The stored frames are left out; see [[getFrames()]]. `lastContext` is
     * the latest occurrence's environment as an array, or null when none was
     * recorded. `lastChain` is the latest occurrence's previous exceptions,
     * outermost first, or an empty list.
     *
     * @param int $id The error ID.
     * @return array<string, mixed>|null
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function getError(int $id): ?array
    {
        $row = (new Query())
            ->from(ErrorRecord::tableName())
            ->where(['id' => $id])
            ->one();

        if (!is_array($row)) {
            return null;
        }

        unset($row['lastFrames']);
        $row['lastChain'] = $this->_decodeChain($row['lastChain'] ?? null);
        $row['lastContext'] = $this->_decodeContext($row['lastContext'] ?? null);

        return $this->_decorate([$this->_hydrate($row)])[0];
    }

    /**
     * Returns the figures for an error page's summary strip, or an empty array when there is no such error.
     *
     * `occurrences` holds `total` (lifetime), `last30` and `days` (the last 30
     * UTC days, oldest first). `urls` holds `count` (distinct paths), `top`
     * (the most frequent path) and `capped` (more paths were seen than are
     * counted one by one). `users` holds `count` (distinct signed-in users
     * ever recorded), `signedIn` (occurrences with a signed-in user),
     * `anonymous` (web occurrences with nobody signed in) and `visitors`
     * (occurrences by visitor type, as on an error row from [[getError()]]).
     *
     * @param int $id The error ID.
     * @return array{occurrences: array{total: int, last30: int, days: array<string, int>}, urls: array{count: int, top: ?string, capped: bool}, users: array{count: int, signedIn: int, anonymous: int, visitors: array<string, int>}, plugin: ?string, pluginLabel: string, source: string, firstSeen: CarbonImmutable, lastSeen: CarbonImmutable}|array{}
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function getSummary(int $id): array
    {
        $row = (new Query())
            ->select(['count', 'userCount', 'signedInCount', 'anonymousCount', 'plugin', 'source', 'firstSeen', 'lastSeen'])
            ->from(ErrorRecord::tableName())
            ->where(['id' => $id])
            ->one();

        if (!is_array($row)) {
            return [];
        }

        $days = $this->getDailyCounts($id);
        $paths = (new Query())
            ->select(['tagValue'])
            ->from(ErrorTagRecord::tableName())
            ->where(['errorId' => $id, 'tagKey' => 'path'])
            ->orderBy(['count' => SORT_DESC, 'tagValue' => SORT_ASC])
            ->column();
        $distinct = array_values(array_diff(array_map('strval', $paths), [Occurrence::OTHER_TAG_VALUE]));
        $plugin = $row['plugin'] === null || $row['plugin'] === '' ? null : (string)$row['plugin'];

        return [
            'occurrences' => [
                'total' => (int)$row['count'],
                'last30' => array_sum($days),
                'days' => $days,
            ],
            'urls' => [
                'count' => count($distinct),
                'top' => $distinct[0] ?? null,
                'capped' => count($distinct) < count($paths),
            ],
            'users' => [
                'count' => (int)$row['userCount'],
                'signedIn' => (int)$row['signedInCount'],
                'anonymous' => (int)$row['anonymousCount'],
                'visitors' => $this->_visitorMixes([$id => (int)$row['count']])[$id],
            ],
            'plugin' => $plugin,
            'pluginLabel' => $this->getPluginLabel($plugin),
            'source' => (string)$row['source'],
            'firstSeen' => $this->_toDate((string)$row['firstSeen']),
            'lastSeen' => $this->_toDate((string)$row['lastSeen']),
        ];
    }

    /**
     * Returns an error's counts for the last 30 UTC days, oldest first, with days it did not happen as zero.
     *
     * @param int $id The error ID.
     * @return array<string, int> Counts keyed by `Y-m-d`.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function getDailyCounts(int $id): array
    {
        return $this->_dailyCountsFor([$id])[$id];
    }

    /**
     * Returns an error's counts and distinct users for today, the last 7 days and the last 30 days.
     *
     * Each window is whole UTC days ending today, so it agrees with the
     * chart, and `days` says how many. The month window is shorter when
     * `retentionDays` deletes day rows sooner, as the chart is. Occurrences
     * come from the day rows, users from the user rows last seen since the
     * window began.
     *
     * @param int $id The error ID.
     * @return array{day: array{days: int, count: int, users: int}, week: array{days: int, count: int, users: int}, month: array{days: int, count: int, users: int}}
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function getWindowCounts(int $id): array
    {
        $today = CarbonImmutable::now('UTC')->startOfDay();
        $windows = [];

        foreach (['day' => 1, 'week' => 7, 'month' => $this->_chartDays()] as $name => $days) {
            $start = $today->subDays($days - 1);

            $windows[$name] = [
                'days' => $days,
                'count' => (int)(new Query())
                    ->from(ErrorDayRecord::tableName())
                    ->where(['errorId' => $id])
                    ->andWhere(['>=', 'day', $start->format('Y-m-d')])
                    ->sum('count'),
                'users' => (int)(new Query())
                    ->from(ErrorUserRecord::tableName())
                    ->where(['errorId' => $id])
                    ->andWhere(['>=', 'lastSeen', Db::prepareDateForDb($start)])
                    ->count(),
            ];
        }

        return $windows;
    }

    /**
     * Returns the buckets behind an error's chart: by the hour for a young error, otherwise by the day.
     *
     * Hourly buckets run from the hour of the first occurrence, or of an
     * earlier hour row, to the current hour, and are used only while the error is at most
     * `HOURLY_MAX_AGE_HOURS` old and its hour rows add up to its total. Daily
     * buckets run from the UTC day of the first occurrence, or of an earlier
     * day row, to today: at least `CHART_MIN_DAYS` days, reaching back before
     * the first occurrence when it is more recent, and at most the last 30.
     * `sinceFirstSeen` is true only when the first bucket is the day or hour
     * of the first occurrence. Both are oldest first, with empty buckets as zero, and `max`
     * is the largest bucket shown. `system` counts console, queue and log
     * occurrences; what `people`, `bots` and `system` leave of `count` was
     * not classified. A console, queue or log error has counts only: null
     * people, bots and system in every bucket. `clampedDays` is the number of
     * days a daily chart is cut to when `retentionDays` is under 30, otherwise null.
     *
     * @param int $id The error ID.
     * @return array{unit: 'hour'|'day', sinceFirstSeen: bool, buckets: list<array{start: CarbonImmutable, count: int, people: ?int, bots: ?int, system: ?int}>, max: int, clampedDays: ?int}
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function getTimeline(int $id): array
    {
        $error = (new Query())
            ->select(['count', 'firstSeen', 'source'])
            ->from(ErrorRecord::tableName())
            ->where(['id' => $id])
            ->one();

        $now = CarbonImmutable::now('UTC');
        $firstSeen = null;
        $timeline = null;

        if (is_array($error)) {
            $firstSeen = $this->_toDate((string)$error['firstSeen']);

            if ($firstSeen->greaterThanOrEqualTo($now->subHours(self::HOURLY_MAX_AGE_HOURS))) {
                $timeline = $this->_hourlyTimeline($id, (int)$error['count'], $firstSeen, $now);
            }
        }

        $timeline ??= $this->_dailyTimeline($id, $firstSeen, $now);

        if (is_array($error) && $error['source'] === Source::WEB) {
            return $timeline;
        }

        foreach ($timeline['buckets'] as $i => $bucket) {
            $timeline['buckets'][$i] = ['start' => $bucket['start'], 'count' => $bucket['count'], 'people' => null, 'bots' => null, 'system' => null];
        }

        return $timeline;
    }

    /**
     * Returns an error's occurrences in the last `ACTIVE_HOURS` hours and in the same span before them, from its hour rows.
     *
     * Each span is whole UTC hours, the latest one ending with the current
     * hour.
     *
     * @param int $id The error ID.
     * @return array{last24: int, previous24: int}|null Null for an unknown error.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function getRecentCounts(int $id): ?array
    {
        ['start' => $start, 'previousStart' => $previousStart] = $this->_recentWindow();

        $exists = (new Query())
            ->from(ErrorRecord::tableName())
            ->where(['id' => $id])
            ->exists();

        if (!$exists) {
            return null;
        }

        $query = (new Query())
            ->from(DbErrorStore::HOURS_TABLE)
            ->where(['errorId' => $id]);

        return [
            'last24' => (int)(clone $query)
                ->andWhere(['>=', 'hour', Db::prepareDateForDb($start)])
                ->sum('count'),
            'previous24' => (int)(clone $query)
                ->andWhere(['>=', 'hour', Db::prepareDateForDb($previousStart)])
                ->andWhere(['<', 'hour', Db::prepareDateForDb($start)])
                ->sum('count'),
        ];
    }

    /**
     * Returns an error's occurrences from people and from bots, from its `visitor` tag counts.
     *
     * People are signed-in and likely-human visitors, bots known and possible
     * bots. Occurrences with no verdict count as neither. Public API for
     * other code; inside the plugin it serves the `people` and `bots`
     * filters of [[getFilterTotal()]].
     *
     * @param int $id The error ID.
     * @return array{people: int, bots: int}|null Null for a console, queue or log error, or an unknown ID.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function getSplitTotals(int $id): ?array
    {
        $row = (new Query())
            ->select(['source', 'count'])
            ->from(ErrorRecord::tableName())
            ->where(['id' => $id])
            ->one();

        if (!is_array($row) || $row['source'] !== Source::WEB) {
            return null;
        }

        $mix = $this->_visitorMixes([$id => (int)$row['count']])[$id];

        return ['people' => $mix['people'], 'bots' => $mix['bots']];
    }

    /**
     * Returns the most common values of each tag key for an error.
     *
     * Keys come in this order: `path`, `action`, `form-page`, `plan`, `group`,
     * `site`, `browser`, `os`, `visitor`, then any third-party keys
     * alphabetically. `plugin`, `source` and the seed tag are left out.
     *
     * @param int $id The error ID.
     * @param int $limit The most values per key.
     * @return array<string, array<string, int>> Counts by value, highest first, keyed by tag key.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function getBreakdown(int $id, int $limit = 5): array
    {
        $rows = (new Query())
            ->select(['tagKey', 'tagValue', 'count'])
            ->from(ErrorTagRecord::tableName())
            ->where(['errorId' => $id])
            ->andWhere(['not', ['tagKey' => TagKeys::BREAKDOWN_HIDDEN]])
            ->orderBy(['count' => SORT_DESC, 'tagValue' => SORT_ASC])
            ->all();

        $byKey = [];

        foreach ($rows as $row) {
            $key = (string)$row['tagKey'];

            if (count($byKey[$key] ?? []) >= $limit) {
                continue;
            }

            $byKey[$key][(string)$row['tagValue']] = (int)$row['count'];
        }

        $breakdown = [];

        foreach (self::BREAKDOWN_KEYS as $key) {
            if (isset($byKey[$key])) {
                $breakdown[$key] = $byKey[$key];
                unset($byKey[$key]);
            }
        }

        ksort($byKey);

        return $breakdown + $byKey;
    }

    /**
     * Returns the latest occurrence's stack frames, headed by where the error was thrown.
     *
     * When the stored frames start with the throw site (marked `thrown`, stored
     * when the error's location is an in-app caller rather than the file that
     * threw), that frame is the headline. Otherwise the error's own location
     * heads the list.
     *
     * Each frame has `file`, `line`, `class`, `function`, `headline` (true for
     * where it was thrown), `inApp`, `context` (the code lines around `line`,
     * keyed by line number, or null) and `tag`, `markers`, `basename`,
     * `package`, `packageLabel`, `path`, `modifiedAt` and `missing`, as
     * described on [[_buildFrames()]]. The code is not highlighted here; see
     * [[highlightFrames()]].
     *
     * Frames under `vendor/` or `storage/` (judged after `..` segments and
     * links are resolved), and paths outside the project, are not in-app.
     * Code is read for in-app and `vendor/` frames, only from PHP files and
     * resolved templates (site first, then control panel) whose real path
     * sits inside the project root and outside the storage folder, which
     * holds compiled templates.
     *
     * @param int $id The error ID.
     * @return array<int, array{file: string, line: int, class: ?string, function: ?string, headline: bool, inApp: bool, context: ?array<int, string>, tag: string, markers: array<int, array{kind: string, label: string}>, basename: string, package: ?string, packageLabel: ?string, path: ?string, modifiedAt: ?CarbonImmutable, missing: bool}>
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function getFrames(int $id): array
    {
        $row = (new Query())
            ->select(['file', 'line', 'lastFrames', 'plugin'])
            ->from(ErrorRecord::tableName())
            ->where(['id' => $id])
            ->one();

        if (!is_array($row)) {
            return [];
        }

        return $this->_buildFrames((string)$row['file'], (int)$row['line'], $row['lastFrames'] ?? null, $row['plugin'] === null ? null : (string)$row['plugin']);
    }

    /**
     * Returns an error's latest frames, or one occurrence's, in the order the trace lists them, without reading any code.
     *
     * The same list as [[getFrames()]] with only `file`, `line`, `class`,
     * `function` and `headline`, plus `app`: true for a frame in the site's
     * own code or a plugin in the project, other than an entry script or a
     * template, which are the frames the trace view's "First frame in your
     * code" marker can fall back to. No file is opened, so it costs one read
     * of the stored frames. An occurrence that isn't one of the error's gives
     * an empty list.
     *
     * @param int $id The error ID.
     * @param int|null $occurrenceId The occurrence whose frames to list, or null for the error's latest.
     * @return array<int, array{file: string, line: int, class: ?string, function: ?string, headline: bool, app: bool}>
     *
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public function getTraceFrames(int $id, ?int $occurrenceId = null): array
    {
        $row = $occurrenceId === null
            ? (new Query())
                ->select(['file', 'line', 'frames' => 'lastFrames'])
                ->from(ErrorRecord::tableName())
                ->where(['id' => $id])
                ->one()
            : (new Query())
                ->select(['file' => 'e.file', 'line' => 'e.line', 'frames' => 'o.frames'])
                ->from(['o' => OccurrenceRecord::tableName()])
                ->innerJoin(['e' => ErrorRecord::tableName()], '[[e.id]] = [[o.errorId]]')
                ->where(['o.id' => $occurrenceId, 'o.errorId' => $id])
                ->one();

        if (!is_array($row)) {
            return [];
        }

        $stored = $this->_decodeFrames($row['frames'] ?? null);
        $root = realpath((string)Craft::getAlias('@root'));
        $frames = [];

        foreach ($this->_rawFrames((string)$row['file'], (int)$row['line'], $stored, ($stored[0]['thrown'] ?? false) === true) as $frame) {
            $path = $this->_normalisePath($frame['file'], $root);
            $frame['app'] = $this->_isInApp($path)
                && !str_starts_with($path, 'templates:')
                && !in_array($path, Fingerprinter::ENTRY_SCRIPTS, true);
            $frames[] = $frame;
        }

        return $frames;
    }

    /**
     * Returns why the code now at an error's location may not be the code that ran, or null when nothing says so.
     *
     * Two signals count, and both are exact about the file, not about the
     * line: `modifiedAt` is the file's modification time when it is later
     * than the error's last occurrence, and `version` holds the `plugin`
     * label and the `recorded` and `installed` versions when the plugin that
     * owns the file was recorded at one version and runs another now. A line
     * whose code merely looks unrelated to the error is never taken as a
     * signal on its own: PHP reports a frame by the function it called, not
     * the one it sits in.
     *
     * @param array<string, mixed> $error The error, from [[getError()]].
     * @return array{modifiedAt: ?CarbonImmutable, version: ?array{plugin: string, recorded: string, installed: string}}|null
     *
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public function getSourceChange(array $error): ?array
    {
        $root = realpath((string)Craft::getAlias('@root'));
        $path = $this->_normalisePath((string)($error['file'] ?? ''), $root);

        if ($path === '') {
            return null;
        }

        $state = $this->_fileState($path, $root, realpath(Craft::$app->getPath()->getStoragePath(false)));
        $lastSeen = $error['lastSeen'] ?? null;
        $modifiedAt = $state['modifiedAt'] !== null && $lastSeen instanceof CarbonImmutable && $state['modifiedAt'] > $lastSeen ? $state['modifiedAt'] : null;
        $owner = PluginAttribution::forFile(str_starts_with($path, 'templates:') ? ($state['path'] ?? '') : $path);
        $version = $this->_versionChange($owner, is_array($error['lastContext'] ?? null) ? $error['lastContext'] : null);

        if ($modifiedAt === null && $version === null) {
            return null;
        }

        return ['modifiedAt' => $modifiedAt, 'version' => $version];
    }

    /**
     * Returns, for each error, the frame its "Raised in" names: the file and line in the code it is blamed on.
     *
     * The frames are read from the throw site out, as in [[getFrames()]]. For
     * an error blamed on a plugin or module, it is the first frame whose file
     * (or template) that plugin or module owns. For site code, it is the
     * first in-app frame that is not an entry script, or a template that is
     * neither a plugin's nor under `vendor/`. When no frame qualifies, site
     * code falls back to its first template frame, so a Twig error is named
     * by its template. An error blamed on a plugin skips that step, because
     * a template the plugin doesn't own says nothing about the plugin. The
     * last fallback is the trace's first frame, where the exception was
     * thrown. `thrown` is true only for that throw site. A template keeps its
     * `templates:<name>` file. Other files are given relative to the project
     * root, links resolved. Source is not read, so a page of rows costs one
     * query.
     *
     * @param int[] $ids The error IDs.
     * @return array<int, array{file: string, line: int, thrown: bool}|null> Keyed by error ID; null when the trace has no file at all.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public function getRaisedAt(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $rows = (new Query())
            ->select(['id', 'file', 'line', 'lastFrames', 'plugin'])
            ->from(ErrorRecord::tableName())
            ->where(['id' => $ids])
            ->all();
        $root = realpath((string)Craft::getAlias('@root'));
        $raisedAt = [];

        foreach ($rows as $row) {
            $plugin = $row['plugin'] === null || $row['plugin'] === '' || $row['plugin'] === self::SITE_CODE ? null : (string)$row['plugin'];
            $stored = $this->_decodeFrames($row['lastFrames'] ?? null);
            $frames = $this->_rawFrames((string)$row['file'], (int)$row['line'], $stored, ($stored[0]['thrown'] ?? false) === true);
            $headline = $frames !== [] && $frames[0]['file'] !== '' ? $this->_normalisePath($frames[0]['file'], $root) : '';
            $thrownAt = $headline !== '' ? ['file' => $headline, 'line' => $frames[0]['line'], 'thrown' => true] : null;
            $firstTemplate = null;
            $found = null;

            foreach ($frames as $frame) {
                $path = $this->_normalisePath($frame['file'], $root);

                if ($path === '') {
                    continue;
                }

                $isTemplate = str_starts_with($path, 'templates:');

                if ($isTemplate && $firstTemplate === null && $plugin === null) {
                    $firstTemplate = ['file' => $path, 'line' => $frame['line'], 'thrown' => false];
                }

                $matches = match (true) {
                    $plugin !== null => PluginAttribution::forFile($path) === $plugin,
                    $isTemplate => $this->_isSiteTemplate($path),
                    default => $this->_isInApp($path) && !in_array($path, Fingerprinter::ENTRY_SCRIPTS, true),
                };

                if ($matches) {
                    $found = ['file' => $path, 'line' => $frame['line'], 'thrown' => false];

                    break;
                }
            }

            $raisedAt[(int)$row['id']] = $found ?? $firstTemplate ?? $thrownAt;
        }

        return $raisedAt;
    }

    /**
     * Returns how an error's plugin was decided, and the other code its occurrences were blamed on.
     *
     * `basis` is the newest kept occurrence's `plugin-basis` tag, one of the
     * `TagKeys::BASIS_*` values, when that occurrence names the error's
     * plugin; otherwise null, as for site code or occurrences recorded before
     * the basis was. `others` lists every other plugin or module the `plugin`
     * tag counts name, most occurrences first, then site code for the
     * occurrences no plugin tag counted (when any was), each with its
     * `plugin` (null for site code), `label` and `count`. `total` is the
     * error's count.
     *
     * @param int $id The error ID.
     * @return array{basis: ?string, others: list<array{plugin: ?string, label: string, count: int}>, total: int}
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public function getAttribution(int $id): array
    {
        $error = (new Query())
            ->select(['plugin', 'count'])
            ->from(ErrorRecord::tableName())
            ->where(['id' => $id])
            ->one();

        if (!is_array($error)) {
            return ['basis' => null, 'others' => [], 'total' => 0];
        }

        $plugin = $error['plugin'] === null || $error['plugin'] === '' ? null : (string)$error['plugin'];
        $total = (int)$error['count'];
        $counts = (new Query())
            ->select(['count', 'tagValue'])
            ->from(ErrorTagRecord::tableName())
            ->where(['errorId' => $id, 'tagKey' => 'plugin'])
            ->orderBy(['count' => SORT_DESC, 'tagValue' => SORT_ASC])
            ->all();
        $others = [];
        $tagged = 0;

        foreach ($counts as $row) {
            $value = (string)$row['tagValue'];
            $tagged += (int)$row['count'];

            if ($value !== $plugin && $value !== Occurrence::OTHER_TAG_VALUE) {
                $others[] = ['plugin' => $value, 'label' => $this->getPluginLabel($value), 'count' => (int)$row['count']];
            }
        }

        // With no plugin tag counted at all, nothing says the untagged occurrences were site code.
        if ($plugin !== null && $tagged > 0 && $total > $tagged) {
            $others[] = ['plugin' => null, 'label' => $this->getPluginLabel(null), 'count' => $total - $tagged];
        }

        return ['basis' => $plugin === null ? null : $this->_latestBasis($id, $plugin), 'others' => $others, 'total' => $total];
    }

    /**
     * Returns each error's occurrences by source, from its `source` tag counts.
     *
     * An error's `source` column stays the source it was first caught in;
     * these counts cover every occurrence. Only the sources in
     * `Source::SHORT_LABELS` are counted: a `source` tag a caller set to any
     * other text is left out, so it never reaches a header, a prompt or an email.
     *
     * @param int[] $ids The error IDs.
     * @return array<int, array<string, int>> Keyed by error ID; an error with no known source tags is left out.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public function getSourceCounts(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $rows = (new Query())
            ->select(['errorId', 'tagValue', 'count'])
            ->from(ErrorTagRecord::tableName())
            ->where(['errorId' => $ids, 'tagKey' => 'source', 'tagValue' => array_keys(Source::SHORT_LABELS)])
            ->all();
        $counts = [];

        // The column compares without case on MySQL, so the value is checked exactly here too.
        foreach ($rows as $row) {
            if (array_key_exists((string)$row['tagValue'], Source::SHORT_LABELS)) {
                $counts[(int)$row['errorId']][(string)$row['tagValue']] = (int)$row['count'];
            }
        }

        return $counts;
    }

    /**
     * Returns the sources an error was caught in, each with its count, as "Web 4 · Console 2", or null when it was caught in one.
     *
     * @param array<string, int> $counts Occurrences by source, as from [[getSourceCounts()]].
     * @return string|null
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public function sourceMixLabel(array $counts): ?string
    {
        return Source::mixLabel($counts, [
            Source::WEB => Craft::t('hiccup', 'Web'),
            Source::CONSOLE => Craft::t('hiccup', 'Console'),
            Source::QUEUE => Craft::t('hiccup', 'Queue'),
            Source::LOG => Craft::t('hiccup', 'Log'),
        ]);
    }

    /**
     * Returns an error's stored occurrences, newest first, within a filter.
     *
     * The filter takes `who` (`signed-in`, `anonymous`, `people` or `bots`, the
     * last two by the stored visitor verdict), `userId` (one user's
     * occurrences), `tag` (a `[key, value]` pair matched against each
     * occurrence's stored tags) and `path` (a page path, the same as a `path`
     * tag). `who` and `userId` are applied in SQL. `tag` and `path` are tested
     * in PHP on the kept rows, which `occurrencesPerError` caps at 500. An
     * occurrence stored without a `path` tag is matched on its URL's path.
     * Other keys, any other `who`, a `tag` with an empty key and an empty
     * `path` are ignored. A `tag` with an empty value matches occurrences
     * whose tag value is empty.
     *
     * @param int $errorId The error ID.
     * @param array{who?: ?string, userId?: ?int, tag?: ?array{0: string, 1: string}, path?: ?string} $filter The filter.
     * @return array<int, array{id: int, occurredAt: CarbonImmutable}>
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function getOccurrences(int $errorId, array $filter): array
    {
        $tag = $this->_filterTag($filter);
        $columns = ['id', 'occurredAt'];

        if ($tag !== null) {
            $columns[] = 'tags';
        }

        if ($tag !== null && $tag[0] === 'path') {
            $columns[] = 'url';
        }

        $rows = (new Query())
            ->select($columns)
            ->from(OccurrenceRecord::tableName())
            ->where(['errorId' => $errorId])
            ->andWhere($this->_occurrenceCondition($filter))
            ->orderBy(['occurredAt' => SORT_DESC, 'id' => SORT_DESC])
            ->all();

        $list = [];

        foreach ($rows as $row) {
            if ($tag !== null && !in_array($tag[1], $this->_occurrenceTagValues($row, $tag[0]), true)) {
                continue;
            }

            $list[] = ['id' => (int)$row['id'], 'occurredAt' => $this->_toDate((string)$row['occurredAt'])];
        }

        return $list;
    }

    /**
     * Returns how many times an error has happened within an occurrence filter, all time.
     *
     * Read from the error's counters rather than the kept occurrences, so it
     * includes occurrences that were trimmed:
     *
     * - no filter: the error's count
     * - `signed-in`: occurrences with a signed-in user, from any source
     * - `anonymous`: web occurrences with nobody signed in
     * - `people` and `bots`: from [[getSplitTotals()]]
     * - `userId`: that user's count on the error
     * - `tag` and `path`: the tag value's count
     *
     * Null when no counter covers the filter: people and bots on a non-web
     * error, and a tag value that was folded into `(other)`. Also null for an
     * unknown error.
     *
     * @param int $errorId The error ID.
     * @param array{who?: ?string, userId?: ?int, tag?: ?array{0: string, 1: string}, path?: ?string} $filter The filter, as for [[getOccurrences()]], with at most one part set.
     * @return int|null
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function getFilterTotal(int $errorId, array $filter): ?int
    {
        $row = (new Query())
            ->select(['count', 'signedInCount', 'anonymousCount'])
            ->from(ErrorRecord::tableName())
            ->where(['id' => $errorId])
            ->one();

        if (!is_array($row)) {
            return null;
        }

        if (isset($filter['userId'])) {
            $count = (new Query())
                ->select(['count'])
                ->from(ErrorUserRecord::tableName())
                ->where(['errorId' => $errorId, 'userId' => (int)$filter['userId']])
                ->scalar();

            return is_numeric($count) ? (int)$count : 0;
        }

        $tag = $this->_filterTag($filter);

        if ($tag !== null) {
            $count = (new Query())
                ->select(['count'])
                ->from(ErrorTagRecord::tableName())
                ->where(['errorId' => $errorId, 'tagKey' => $tag[0], 'tagValue' => $tag[1]])
                ->scalar();

            return is_numeric($count) ? (int)$count : null;
        }

        return match ($filter['who'] ?? null) {
            'signed-in' => (int)$row['signedInCount'],
            'anonymous' => (int)$row['anonymousCount'],
            'people' => $this->getSplitTotals($errorId)['people'] ?? null,
            'bots' => $this->getSplitTotals($errorId)['bots'] ?? null,
            default => (int)$row['count'],
        };
    }

    /**
     * Returns how many of an error's occurrences are still kept, in all and for each user and tag value the Where and who rows filter on.
     *
     * One query reads the kept rows, which `occurrencesPerError` caps at 500;
     * they are counted in PHP the way [[getOccurrences()]] matches a filter,
     * so an occurrence stored without a `path` tag counts under its URL's path.
     *
     * @param int $errorId The error ID.
     * @return array{total: int, users: array<int, int>, tags: array<string, array<string, int>>} `users` keyed by user ID, `tags` by tag key and then value.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public function getKeptCounts(int $errorId): array
    {
        $rows = (new Query())
            ->select(['userId', 'tags', 'url'])
            ->from(OccurrenceRecord::tableName())
            ->where(['errorId' => $errorId])
            ->all();

        $kept = ['total' => count($rows), 'users' => [], 'tags' => []];

        foreach ($rows as $row) {
            if ($row['userId'] !== null) {
                $kept['users'][(int)$row['userId']] = ($kept['users'][(int)$row['userId']] ?? 0) + 1;
            }

            $tags = $this->_decodeTags($row);
            $keys = array_keys($tags);

            if (!in_array('path', $keys, true)) {
                $keys[] = 'path';
            }

            foreach ($keys as $key) {
                foreach (array_unique($this->_tagValuesFrom($tags, $row, (string)$key)) as $value) {
                    $kept['tags'][(string)$key][$value] = ($kept['tags'][(string)$key][$value] ?? 0) + 1;
                }
            }
        }

        return $kept;
    }

    /**
     * Returns one stored occurrence of an error, or null when it isn't one of that error's.
     *
     * Has `id`, `errorId`, `occurredAt`, `source`, `message`, `url`, `path`,
     * `statusCode`, `userId`, `plugin` (the plugin or `module:` handle this
     * occurrence was blamed on, from its `plugin` tag, or null for site code),
     * `frames` (as from [[getFrames()]], marked by that plugin), `chain` (the
     * previous exceptions, outermost first, or an empty list), `context`
     * (as `lastContext` from [[getError()]]), `tags`, `visitor` (the visitor
     * verdict, or null when none was stored), `visitorReasons` (the reasons
     * for it, a list of strings) and `request`. `request` is null unless
     * `$withRequest` is set and a request was stored; it then holds the
     * stored snapshot plus `bodyText`, the body as text to copy, and `bodyHtml`, the body highlighted.
     *
     * @param int $errorId The error ID.
     * @param int $occurrenceId The occurrence ID.
     * @param bool $withRequest Whether to include the stored request.
     * @return array<string, mixed>|null
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function getOccurrence(int $errorId, int $occurrenceId, bool $withRequest): ?array
    {
        $row = (new Query())
            ->select(['o.*', 'errorFile' => 'e.file', 'errorLine' => 'e.line'])
            ->from(['o' => OccurrenceRecord::tableName()])
            ->innerJoin(['e' => ErrorRecord::tableName()], '[[e.id]] = [[o.errorId]]')
            ->where(['o.id' => $occurrenceId, 'o.errorId' => $errorId])
            ->one();

        if (!is_array($row)) {
            return null;
        }

        try {
            $tags = Json::decode((string)($row['tags'] ?? '{}'));
        } catch (Throwable) {
            $tags = [];
        }

        $tags = is_array($tags) ? $tags : [];
        $plugin = is_array($tags['plugin'] ?? null) && is_scalar($tags['plugin'][0] ?? null) && (string)$tags['plugin'][0] !== ''
            ? (string)$tags['plugin'][0]
            : null;

        return [
            'id' => (int)$row['id'],
            'errorId' => (int)$row['errorId'],
            'occurredAt' => $this->_toDate((string)$row['occurredAt']),
            'source' => (string)$row['source'],
            'message' => (string)$row['message'],
            'url' => $row['url'] === null ? null : (string)$row['url'],
            'path' => Redactor::path($row['url'] === null ? null : (string)$row['url']),
            'statusCode' => $row['statusCode'] === null ? null : (int)$row['statusCode'],
            'userId' => $row['userId'] === null ? null : (int)$row['userId'],
            'plugin' => $plugin,
            'frames' => $this->_buildFrames((string)$row['errorFile'], (int)$row['errorLine'], $row['frames'], $plugin),
            'chain' => $this->_decodeChain($row['chain'] ?? null),
            'context' => $this->_decodeContext($row['context'] ?? null),
            'tags' => $tags,
            'visitor' => $row['visitor'] === null ? null : (string)$row['visitor'],
            'visitorReasons' => $this->_decodeReasons($row['visitorReasons'] ?? null),
            'request' => $withRequest ? $this->_decodeRequest($row['request'] ?? null) : null,
        ];
    }

    /**
     * Returns the ID of the error a stored occurrence belongs to, or null when no such occurrence is kept.
     *
     * @param int $occurrenceId The occurrence ID.
     * @return int|null
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function getOccurrenceErrorId(int $occurrenceId): ?int
    {
        $errorId = (new Query())
            ->select(['errorId'])
            ->from(OccurrenceRecord::tableName())
            ->where(['id' => $occurrenceId])
            ->scalar();

        return is_numeric($errorId) ? (int)$errorId : null;
    }

    /**
     * Splits frames into runs of in-app frames and runs of other frames, for the trace view.
     *
     * Each frame gains `index`, its position in the given list. Each run has
     * `inApp`, `frames` and `packages`: the Composer packages its frames are
     * in, in order of first appearance, always empty for an in-app run.
     *
     * @param array<int, array<string, mixed>> $frames Frames from [[getFrames()]].
     * @return array<int, array{inApp: bool, frames: array<int, array<string, mixed>>, packages: string[]}>
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function groupFrames(array $frames): array
    {
        $groups = [];

        foreach (array_values($frames) as $index => $frame) {
            $inApp = (bool)($frame['inApp'] ?? false);
            $frame['index'] = $index;
            $last = array_key_last($groups);

            if ($last === null || $groups[$last]['inApp'] !== $inApp) {
                $groups[] = ['inApp' => $inApp, 'frames' => [], 'packages' => []];
                $last = array_key_last($groups);
            }

            $groups[$last]['frames'][] = $frame;
            $package = $frame['package'] ?? null;

            if (!$inApp && is_string($package) && !in_array($package, $groups[$last]['packages'], true)) {
                $groups[$last]['packages'][] = $package;
            }
        }

        return $groups;
    }

    /**
     * Adds the highlighted code to frames, for the trace view.
     *
     * Each frame gains `contextHtml`: its `context` as escaped HTML under the
     * same keys, highlighted for PHP files and Twig templates by
     * [[CodeHighlighter]], or null when it has no code. Only the page needs
     * it, so the frames other callers build are never tokenized.
     *
     * @param array<int, array<string, mixed>> $frames Frames from [[getFrames()]] or an occurrence.
     * @return array<int, array<string, mixed>>
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function highlightFrames(array $frames): array
    {
        foreach ($frames as $i => $frame) {
            $context = $frame['context'] ?? null;
            $frames[$i]['contextHtml'] = is_array($context) ? CodeHighlighter::lines($context, (string)($frame['file'] ?? '')) : null;
        }

        return $frames;
    }

    /**
     * Returns an error's activity, newest first.
     *
     * Each entry carries `userName` when the acting user still exists, and
     * `via` when the action was made other than in the control panel: one of
     * the `VIA_*` values, or null. A snooze's `detail` is its length in hours,
     * or for a snooze until a set time the end as an ISO 8601 UTC time, which
     * `until` then holds as a date; `until` is null for every other entry.
     *
     * @param int $id The error ID.
     * @return array<int, array{action: string, userId: ?int, userName: ?string, note: ?string, detail: ?string, via: ?string, until: ?CarbonImmutable, date: CarbonImmutable}>
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function getActivity(int $id): array
    {
        $rows = (new Query())
            ->from(ActivityRecord::tableName())
            ->where(['errorId' => $id])
            ->orderBy(['dateCreated' => SORT_DESC, 'id' => SORT_DESC])
            ->all();

        $userIds = array_values(array_unique(array_filter(array_map(fn(array $row) => $row['userId'] === null ? null : (int)$row['userId'], $rows))));
        $users = $this->_usersById($userIds);

        return array_map(function(array $row) use ($users) {
            [$detail, $via] = $this->_splitDetail($row['detail'] === null ? null : (string)$row['detail']);

            return [
                'action' => (string)$row['action'],
                'userId' => $row['userId'] === null ? null : (int)$row['userId'],
                'userName' => $row['userId'] === null ? null : ($users[(int)$row['userId']] ?? null)?->getFriendlyName(),
                'note' => $row['note'] === null ? null : (string)$row['note'],
                'detail' => $detail,
                'via' => $via,
                'until' => $row['action'] === self::ACTION_SNOOZED ? $this->_snoozeEnd($detail) : null,
                'date' => $this->_toDate((string)$row['dateCreated']),
            ];
        }, $rows);
    }

    /**
     * Returns the facts behind an error's status line, read from its row and its activity log.
     *
     * `state` is `resolved` or `snoozed` from the status, so a snooze shows
     * ahead of a reopening. An unresolved error is `reopened` when its latest
     * status change was a reopen by a new occurrence, `new` when it counts as
     * new by [[NEW_HOURS]], and `unresolved` otherwise. `active` is true
     * when the last occurrence falls within [[ACTIVE_HOURS]] hours. `by`,
     * `resolvedAt` and `note` describe the latest resolve, which for a
     * reopened error is the one before the reopen; `by` is null when the
     * resolving user no longer exists or there was none. `reopenedAt` is set
     * only for a reopened error.
     *
     * @param int $id The error ID.
     * @return array{state: 'new'|'reopened'|'unresolved'|'snoozed'|'resolved', active: bool, by: ?string, resolvedAt: ?CarbonImmutable, reopenedAt: ?CarbonImmutable, note: ?string}
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function getStatusStory(int $id): array
    {
        $story = ['state' => 'unresolved', 'active' => false, 'by' => null, 'resolvedAt' => null, 'reopenedAt' => null, 'note' => null];

        $row = (new Query())
            ->select(['status', 'snoozedUntil', 'firstSeen', 'lastSeen'])
            ->from(ErrorRecord::tableName())
            ->where(['id' => $id])
            ->one();

        if (!is_array($row)) {
            return $story;
        }

        $now = CarbonImmutable::now('UTC');
        $firstSeen = $this->_toDate((string)$row['firstSeen']);
        $snoozedUntil = $row['snoozedUntil'] === null ? null : $this->_toDate((string)$row['snoozedUntil']);
        $story['active'] = $this->_toDate((string)$row['lastSeen'])->greaterThanOrEqualTo($now->subHours(self::ACTIVE_HOURS));

        $rows = (new Query())
            ->select(['action', 'userId', 'note', 'dateCreated'])
            ->from(ActivityRecord::tableName())
            ->where(['errorId' => $id, 'action' => self::STATUS_ACTIONS])
            ->orderBy(['dateCreated' => SORT_ASC, 'id' => SORT_ASC])
            ->all();

        $resolve = null;
        $latest = null;

        foreach ($rows as $activity) {
            $latest = $activity;

            if ($activity['action'] === self::ACTION_RESOLVED) {
                $resolve = $activity;
            }
        }

        if ($resolve !== null) {
            $userId = $resolve['userId'] === null ? null : (int)$resolve['userId'];
            $user = $userId === null ? null : ($this->_usersById([$userId])[$userId] ?? null);
            $story['by'] = $user === null ? null : ($user->getFriendlyName() ?? (string)$user->username);
            $story['resolvedAt'] = $this->_toDate((string)$resolve['dateCreated']);
            $story['note'] = $resolve['note'] === null || $resolve['note'] === '' ? null : (string)$resolve['note'];
        }

        if ($row['status'] === Status::RESOLVED) {
            $story['state'] = 'resolved';

            return $story;
        }

        if ($row['status'] === Status::SNOOZED && $snoozedUntil !== null && $snoozedUntil->greaterThan($now)) {
            $story['state'] = 'snoozed';

            return $story;
        }

        if ($latest !== null && $latest['action'] === DbErrorStore::ACTION_REOPENED) {
            $story['state'] = 'reopened';
            $story['reopenedAt'] = $this->_toDate((string)$latest['dateCreated']);

            return $story;
        }

        if ($this->_isNew($firstSeen, $latest !== null, false, $now->subHours(self::NEW_HOURS))) {
            $story['state'] = 'new';
        }

        return $story;
    }

    /**
     * Returns the users an error hit, most recent first.
     *
     * Name, email, edit URL and thumbnail are read live from the user, so a
     * user who has been deleted or trashed yields no row, unless
     * `$includeDeleted` is set: such a user then yields a row with `deleted`
     * set and null `name`, `email`, `cpEditUrl` and `thumbHtml`. The
     * thumbnail is Craft's user photo, or its initials image. Stub rows,
     * whose details retention has let go, are left out.
     *
     * @param int $id The error ID.
     * @param int $limit The most users returned.
     * @param bool $includeDeleted Whether users who no longer exist get a row.
     * @return array<int, array<string, mixed>>
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function getUsers(int $id, int $limit = 100, bool $includeDeleted = false): array
    {
        $rows = (new Query())
            ->from(ErrorUserRecord::tableName())
            ->where(['errorId' => $id])
            ->andWhere(['not', ['lastSeen' => null]])
            ->orderBy(['lastSeen' => SORT_DESC, 'id' => SORT_DESC])
            ->limit($limit)
            ->all();

        return $this->_userRows($rows, $includeDeleted);
    }

    /**
     * Returns how many affected-user rows an error still keeps the details of.
     *
     * Retention strips the rows of users who last hit the error before the
     * cut-off down to stubs, which are not counted, while the error's
     * `userCount` keeps counting every signed-in user ever recorded, so this
     * can be the smaller of the two.
     *
     * @param int $id The error ID.
     * @return int
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public function getUserRowCount(int $id): int
    {
        return (int)(new Query())
            ->from(ErrorUserRecord::tableName())
            ->where(['errorId' => $id])
            ->andWhere(['not', ['lastSeen' => null]])
            ->count();
    }

    /**
     * Returns the users an error hit most often, most occurrences first.
     *
     * Ties go to the user who hit it most recently. Users who have been
     * deleted keep their row, with `deleted` set, as in [[getUsers()]] with
     * `$includeDeleted`, so the ranking matches the stored counts. Stub rows
     * are left out.
     *
     * @param int $id The error ID.
     * @param int $limit The most users returned.
     * @return array<int, array<string, mixed>>
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function getTopUsers(int $id, int $limit = 3): array
    {
        $rows = (new Query())
            ->from(ErrorUserRecord::tableName())
            ->where(['errorId' => $id])
            ->andWhere(['not', ['lastSeen' => null]])
            ->orderBy(['count' => SORT_DESC, 'lastSeen' => SORT_DESC, 'id' => SORT_DESC])
            ->limit($limit)
            ->all();

        return $this->_userRows($rows, true);
    }

    /**
     * Returns the errors a user hit, the one they hit most recently first, or with `$sort` `frequent` the one they hit most often first.
     *
     * Each error also carries `userTimes`, `userLastSeen` and `userLastPath`:
     * the user's own count, last occurrence and the path of their last
     * request, and `userDetailsKept`: whether any occurrence of theirs is
     * still stored, which the error page needs to show one. Errors the user
     * has only a stub row on are left out. [[countErrorsForUser()]] counts
     * the same errors for the same tab and window. Ties in the frequent
     * order go to the most recently hit.
     *
     * @param int $userId The user ID.
     * @param int $limit The most errors returned.
     * @param int $offset How many errors to skip, for paging.
     * @param string $tab One of [[TABS]]: the errors whose status that inbox tab shows.
     * @param int|null $days Only errors the user hit within this many days, or null for every one.
     * @param string $sort One of [[USER_SORTS]].
     * @return array<int, array<string, mixed>>
     * @throws InvalidArgumentException If the tab or the sort is unknown.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function getErrorsForUser(int $userId, int $limit = 10, int $offset = 0, string $tab = 'all', ?int $days = null, string $sort = 'recent'): array
    {
        $order = match ($sort) {
            'recent' => ['eu.lastSeen' => SORT_DESC, 'e.id' => SORT_DESC],
            'frequent' => ['eu.count' => SORT_DESC, 'eu.lastSeen' => SORT_DESC, 'e.id' => SORT_DESC],
            default => throw new InvalidArgumentException("Unknown sort: $sort"),
        };
        $columns = array_map(fn(string $column) => "e.$column", self::LIST_COLUMNS);

        $rows = $this->_userErrorsQuery($userId, $tab, $days)
            ->select([...$columns, 'userTimes' => 'eu.count', 'userLastSeen' => 'eu.lastSeen', 'userLastUrl' => 'eu.lastUrl'])
            ->orderBy($order)
            ->limit($limit)
            ->offset($offset)
            ->all();

        if ($rows === []) {
            return [];
        }

        $kept = $this->_userKeptErrorIds($userId, array_map(fn(array $row) => (int)$row['id'], $rows));
        $errors = [];

        foreach ($rows as $row) {
            $error = $this->_hydrate($row);
            $error['userTimes'] = (int)$row['userTimes'];
            $error['userLastSeen'] = $this->_toDate((string)$row['userLastSeen']);
            $error['userLastPath'] = Redactor::path($row['userLastUrl'] === null ? null : (string)$row['userLastUrl']);
            $error['userDetailsKept'] = in_array((int)$row['id'], $kept, true);
            $errors[] = $error;
        }

        return $this->_decorate($errors);
    }

    /**
     * Sums up the errors a user hit within the last few days, whatever their status.
     *
     * - `issues`: the distinct errors, as [[countErrorsForUser()]] counts them
     * - `occurrences`: the user's own count on each of those errors, added up,
     *   which is what the `userTimes` of [[getErrorsForUser()]] add up to
     * - `unresolved`: how many of those errors the unresolved tab shows
     * - `lastSeen`: when the user last hit any of them, or null when none
     * - `expired`: the errors the user has only a stub row on, whose details
     *   retention has let go; these are outside every window and counted
     *   nowhere else
     * - `held`: every error Hiccup links the user to, in any window, stubs
     *   included
     *
     * Three queries, however many errors the user hit.
     *
     * @param int $userId The user ID.
     * @param int|null $days The window, in days, or null for every error the user hit.
     * @return array{issues: int, occurrences: int, unresolved: int, lastSeen: ?CarbonImmutable, expired: int, held: int}
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public function getUserErrorSummary(int $userId, ?int $days): array
    {
        $totals = $this->_userErrorsQuery($userId, 'all', $days)
            ->select([
                'issues' => new Expression('COUNT(*)'),
                'occurrences' => new Expression('COALESCE(SUM([[eu.count]]), 0)'),
                'lastSeen' => new Expression('MAX([[eu.lastSeen]])'),
            ])
            ->one();

        $rows = (new Query())
            ->select([
                'held' => new Expression('COUNT(*)'),
                'expired' => new Expression('COALESCE(SUM(CASE WHEN [[eu.lastSeen]] IS NULL THEN 1 ELSE 0 END), 0)'),
            ])
            ->from(['eu' => ErrorUserRecord::tableName()])
            ->innerJoin(['e' => ErrorRecord::tableName()], '[[e.id]] = [[eu.errorId]]')
            ->where(['eu.userId' => $userId])
            ->one();

        return [
            'issues' => (int)($totals['issues'] ?? 0),
            'occurrences' => (int)($totals['occurrences'] ?? 0),
            'unresolved' => $this->countErrorsForUser($userId, $days, 'unresolved'),
            'lastSeen' => ($totals['lastSeen'] ?? null) === null ? null : $this->_toDate((string)$totals['lastSeen']),
            'expired' => (int)($rows['expired'] ?? 0),
            'held' => (int)($rows['held'] ?? 0),
        ];
    }

    /**
     * Counts the distinct errors a user hit within the last few days.
     *
     * Errors the user has only a stub row on are left out, as in
     * [[getErrorsForUser()]].
     *
     * @param int $userId The user ID.
     * @param int|null $days The window, in days, or null for every error the user hit.
     * @param string $tab One of [[TABS]]: the errors whose status that inbox tab shows.
     * @return int
     * @throws InvalidArgumentException If the tab is unknown.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function countErrorsForUser(int $userId, ?int $days = 90, string $tab = 'all'): int
    {
        return (int)$this->_userErrorsQuery($userId, $tab, $days)->count();
    }

    /**
     * Returns a resolve note trimmed, with every line break as `\n`.
     *
     * Browsers post a textarea's line breaks as `\r\n` but count each as one
     * character, so the note is measured after this.
     *
     * @param string $note The note as posted.
     * @return string
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public static function normaliseNote(string $note): string
    {
        return trim(str_replace(["\r\n", "\r"], "\n", $note));
    }

    /**
     * Marks an error resolved, with an optional plain-text note.
     *
     * Line breaks in the note are stored as `\n`, and each counts as one
     * character, as the browser's character count has it.
     *
     * @param int $id The error ID.
     * @param string|null $note A note for the activity log, at most [[MAX_NOTE_LENGTH]] characters.
     * @param string|null $via How the action was made other than in the control panel, one of the `VIA_*` values, or null.
     * @return bool Whether the error changed. False when it is missing or already resolved.
     * @throws InvalidArgumentException If the note is too long, or `$via` is unknown.
     * @throws DbException If a write fails.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function resolve(int $id, ?string $note = null, ?string $via = null): bool
    {
        $note = $note === null ? null : self::normaliseNote($note);

        if ($note !== null && mb_strlen($note) > self::MAX_NOTE_LENGTH) {
            throw new InvalidArgumentException('The note may be at most ' . self::MAX_NOTE_LENGTH . ' characters.');
        }

        return $this->_transition($id, Status::RESOLVED, null, self::ACTION_RESOLVED, $note === '' ? null : $note, $this->_joinDetail(null, $via));
    }

    /**
     * Moves an error back to unresolved.
     *
     * @param int $id The error ID.
     * @param string|null $via How the action was made other than in the control panel, one of the `VIA_*` values, or null.
     * @return bool Whether the error changed. False when it is missing or already unresolved.
     * @throws InvalidArgumentException If `$via` is unknown.
     * @throws DbException If a write fails.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function unresolve(int $id, ?string $via = null): bool
    {
        return $this->_transition($id, Status::UNRESOLVED, null, self::ACTION_UNRESOLVED, null, $this->_joinDetail(null, $via));
    }

    /**
     * Snoozes an error for one of the [[SNOOZE_HOURS]] lengths.
     *
     * Snoozing an error that is already snoozed restarts its snooze.
     *
     * @param int $id The error ID.
     * @param int $hours The snooze length, in hours.
     * @param string|null $via How the action was made other than in the control panel, one of the `VIA_*` values, or null.
     * @return bool Whether the error exists and was snoozed.
     * @throws InvalidArgumentException If the length is not on offer, or `$via` is unknown.
     * @throws DbException If a write fails.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function snooze(int $id, int $hours, ?string $via = null): bool
    {
        if (!in_array($hours, self::SNOOZE_HOURS, true)) {
            throw new InvalidArgumentException("Errors can be snoozed for 24 or 168 hours, not $hours.");
        }

        $until = CarbonImmutable::now('UTC')->addHours($hours);

        return $this->_transition($id, Status::SNOOZED, $until, self::ACTION_SNOOZED, null, $this->_joinDetail((string)$hours, $via));
    }

    /**
     * Snoozes an error until a set time, at most [[MAX_SNOOZE_DAYS]] days ahead.
     *
     * The activity log records the end, as an ISO 8601 UTC time, where
     * [[snooze()]] records the length in hours. Snoozing an error that is
     * already snoozed moves its end to the new time.
     *
     * @param int $id The error ID.
     * @param CarbonImmutable $until When the snooze ends.
     * @param string|null $via How the action was made other than in the control panel, one of the `VIA_*` values, or null.
     * @return bool Whether the error exists and was snoozed.
     * @throws InvalidArgumentException If the time is not in the future or is too far ahead, or `$via` is unknown.
     * @throws DbException If a write fails.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public function snoozeUntil(int $id, CarbonImmutable $until, ?string $via = null): bool
    {
        $now = CarbonImmutable::now('UTC');
        $until = $until->utc();

        if ($until->lessThanOrEqualTo($now)) {
            throw new InvalidArgumentException('A snooze has to end in the future.');
        }

        if ($until->greaterThan($now->addDays(self::MAX_SNOOZE_DAYS))) {
            throw new InvalidArgumentException('A snooze can end at most ' . self::MAX_SNOOZE_DAYS . ' days from now.');
        }

        return $this->_transition($id, Status::SNOOZED, $until, self::ACTION_SNOOZED, null, $this->_joinDetail($until->toIso8601ZuluString(), $via));
    }

    /**
     * Deletes an error with its counts, users, tags and activity.
     *
     * @param int $id The error ID.
     * @return bool Whether an error was deleted.
     * @throws DbException If the delete fails.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function delete(int $id): bool
    {
        $deleted = Db::delete(ErrorRecord::tableName(), ['id' => $id]) > 0;

        if ($deleted) {
            $this->_clearCounts();
            Craft::info(sprintf('Error %d deleted by user %s.', $id, $this->_currentUserId() ?? 'none'), 'hiccup');
        }

        return $deleted;
    }

    /**
     * Applies one triage action to each of the given errors.
     *
     * @param string $action One of [[BULK_ACTIONS]].
     * @param int[] $ids The error IDs.
     * @param int|null $hours The snooze length, for `snooze`.
     * @return int How many errors changed.
     * @throws InvalidArgumentException If the action is unknown, or a snooze has no length on offer.
     * @throws DbException If a write fails.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function bulk(string $action, array $ids, ?int $hours = null): int
    {
        if (!in_array($action, self::BULK_ACTIONS, true)) {
            throw new InvalidArgumentException("Unknown bulk action: $action");
        }

        if ($action === 'snooze' && !in_array($hours, self::SNOOZE_HOURS, true)) {
            throw new InvalidArgumentException('Errors can be snoozed for 24 or 168 hours.');
        }

        $changed = 0;

        foreach (array_unique(array_map('intval', $ids)) as $id) {
            $done = match ($action) {
                'resolve' => $this->resolve($id),
                'unresolve' => $this->unresolve($id),
                'snooze' => $this->snooze($id, (int)$hours),
                'delete' => $this->delete($id),
            };

            if ($done) {
                $changed++;
            }
        }

        return $changed;
    }

    /**
     * Applies one triage action to the errors matching an inbox filter, at most [[BULK_LIMIT]] of them.
     *
     * Errors the action would leave as they are are skipped, so a repeat
     * request carries on with the rest on any tab: already resolved errors
     * for a resolve, already unresolved ones for an unresolve, and for a
     * snooze those already snoozed to within an hour of the new end, which
     * covers the errors a previous request in the same run snoozed.
     *
     * @param string $action One of [[BULK_ACTIONS]].
     * @param string $tab One of [[TABS]].
     * @param string $search The search text.
     * @param string|null $plugin The plugin filter.
     * @param int|null $hours The snooze length, for `snooze`.
     * @param bool $hideBots Whether the matching list left out errors that only bots hit.
     * @param string|null $where The where filter the matching list used, one of [[WHERE_OPTIONS]] or null.
     * @param string|null $githubIssue The GitHub issue filter the matching list used, one of [[ISSUE_OPTIONS]] or null.
     * @param string[] $quick The quick filters the matching list used, any of [[QUICK_FILTERS]].
     * @param string|null $site The site handle the matching list was filtered to, as [[getPage()]] takes it, or null for every error.
     * @param int|null $user The user ID the matching list was filtered to, as [[getPage()]] takes it, or null for every error.
     * @param bool $maskPersonal Whether the matching list's search read masked messages, as [[getPage()]] takes it.
     * @return int How many errors changed.
     * @throws InvalidArgumentException If the action, tab or a quick filter is unknown, or a snooze has no length on offer.
     * @throws DbException If a write fails.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function bulkMatching(
        string $action,
        string $tab,
        string $search,
        ?string $plugin,
        ?int $hours = null,
        bool $hideBots = false,
        ?string $where = null,
        ?string $githubIssue = null,
        array $quick = [],
        ?string $site = null,
        ?int $user = null,
        bool $maskPersonal = false,
    ): int {
        if (!in_array($action, self::BULK_ACTIONS, true)) {
            throw new InvalidArgumentException("Unknown bulk action: $action");
        }

        if ($action === 'snooze' && !in_array($hours, self::SNOOZE_HOURS, true)) {
            throw new InvalidArgumentException('Errors can be snoozed for 24 or 168 hours.');
        }

        $query = $this->_filteredQuery($tab, $search, $plugin, [], $hideBots, $where, $githubIssue, $quick, site: $site, user: $user, maskPersonal: $maskPersonal);

        match ($action) {
            'resolve' => $query->andWhere(['not', $this->_statusIs(Status::RESOLVED)]),
            'unresolve' => $query->andWhere(['not', $this->_statusIs(Status::UNRESOLVED)]),
            'snooze' => $query->andWhere(['not', [
                'and',
                ['status' => Status::SNOOZED],
                ['>=', 'snoozedUntil', Db::prepareDateForDb(CarbonImmutable::now('UTC')->addHours((int)$hours - 1))],
            ]]),
            'delete' => null,
        };

        $ids = $query
            ->select(['id'])
            ->orderBy(['lastSeen' => SORT_DESC, 'id' => SORT_DESC])
            ->limit(self::BULK_LIMIT)
            ->column();

        return $this->bulk($action, array_map('intval', $ids), $hours);
    }

    /**
     * Returns how many errors are unresolved, for the nav badge.
     *
     * Cached for [[UNRESOLVED_COUNT_CACHE_DURATION]] seconds and cleared by every triage action.
     *
     * @return int
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function getUnresolvedCount(): int
    {
        return (int)Craft::$app->getCache()->getOrSet(
            self::UNRESOLVED_COUNT_CACHE_KEY,
            fn() => (int)$this->_filteredQuery('unresolved', '', null, [])->count(),
            self::UNRESOLVED_COUNT_CACHE_DURATION,
        );
    }

    /**
     * Returns everything the dashboard widget shows: its counts, the errors worth opening, and the chart.
     *
     * Only unresolved errors are read, including those whose snooze has run
     * out. The 7 and 30 day periods are whole UTC days ending today, as on
     * the error page's chart. The 24 hour period is the last 24 whole UTC
     * hours, read from the hour rows. `window` gives the span the counts,
     * list and chart all used: its start as an ISO 8601 UTC string, and its
     * unit.
     *
     * `newCount` and `unresolvedCount` count the errors the filters match,
     * and `occurrenceCount` adds up their occurrences in the period.
     * An error is new in the period by the inbox's rule with the period in
     * place of [[NEW_HOURS]]: first seen in the period, with no status change
     * ever logged. The list holds the errors seen in the period, none when
     * the limit is zero or less. Order `new`
     * puts errors new or reopened in the period first, `count` orders by
     * occurrences in the period, and `recent` by last seen; ties go to the
     * latest seen. An error is reopened when its latest resolve, unresolve or
     * reopen falls in the period and is a reopen, as the inbox and the error
     * page read it. Its `state` is `reopened` then, otherwise `new` when new
     * in the period. `periodCount` is its occurrences in the period. Each row
     * is described as [[_widgetRow()]] says.
     *
     * Chart buckets run oldest first, with empty buckets as zero. People,
     * bots and system (console, queue and log occurrences) are null in every
     * bucket for console and queue errors, which are counted only; what they
     * leave of the count was not classified.
     *
     * Source `web` also matches log errors that have a page or a signed-in
     * user, as the error page does. It reads in three queries, whatever the
     * period and the limit, and in two when the limit is zero or less.
     *
     * @param string $period One of [[WIDGET_PERIODS]].
     * @param string $order One of [[WIDGET_ORDERS]].
     * @param int $limit The most errors listed, up to [[WIDGET_MAX_LIMIT]]; zero or less lists none.
     * @param string $source One of [[WIDGET_SOURCES]].
     * @param string|null $where One of [[WHERE_OPTIONS]] to keep only errors seen there, or null for anywhere.
     * @param string|null $plugin A plugin handle, `module:<name>`, [[SITE_CODE]], or null for any. A handle no longer installed still filters.
     * @param bool $hideBots Whether to leave out errors that only bots hit.
     * @return array{window: array{start: string, unit: 'hour'|'day'}, newCount: int, unresolvedCount: int, occurrenceCount: int, errors: list<array{id: int, message: string, class: string, heading: string, classLabel: string, location: ?string, periodCount: int, lastSeen: CarbonImmutable, state: 'new'|'reopened'|null, url: string}>, chart: array{unit: 'hour'|'day', buckets: list<array{start: CarbonImmutable, count: int, people: ?int, bots: ?int, system: ?int}>}}
     * @throws InvalidArgumentException If the period, order or source is unknown.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function getWidgetData(
        string $period,
        string $order,
        int $limit,
        string $source = 'any',
        ?string $where = null,
        ?string $plugin = null,
        bool $hideBots = false,
    ): array {
        $window = $this->_widgetWindow($period);
        $sourceCondition = $this->_widgetSourceCondition($source);
        $start = Db::prepareDateForDb($window['start']);

        $first = match ($order) {
            'new' => new Expression('CASE WHEN [[n.newId]] IS NOT NULL OR [[r.errorId]] IS NOT NULL THEN 0 ELSE 1 END'),
            'count' => new Expression('COALESCE([[p.periodCount]], 0) DESC'),
            'recent' => null,
            default => throw new InvalidArgumentException("Unknown order: $order"),
        };

        $base = $this->_filteredQuery('unresolved', '', $plugin, [], $hideBots, $where);

        if ($sourceCondition !== null) {
            $base->andWhere($sourceCondition);
        }

        $errorsId = ErrorRecord::tableName() . '.[[id]]';
        // Aliased, since an `id` column from the join would make the base filters' `id` ambiguous.
        $newIds = (new Query())
            ->select(['newId' => 'id'])
            ->from(ErrorRecord::tableName())
            ->where($this->_newCondition($start));

        $periodCounts = (new Query())
            ->select(['errorId', 'periodCount' => 'SUM([[count]])'])
            ->from($window['table'])
            ->where(['errorId' => (clone $base)->select(['id'])])
            ->andWhere(['>=', $window['unit'], $window['from']])
            ->groupBy(['errorId']);

        $counts = (clone $base)
            ->select(['total' => 'COUNT(*)', 'new' => 'COUNT([[n.newId]])', 'occurrences' => 'SUM(COALESCE([[p.periodCount]], 0))'])
            ->leftJoin(['n' => $newIds], "[[n.newId]] = $errorsId")
            ->leftJoin(['p' => $periodCounts], "[[p.errorId]] = $errorsId")
            ->one();

        $rows = $limit < 1 ? [] : (clone $base)
            ->select(['id', 'message', 'class', 'file', 'line', 'lastSeen', 'periodCount' => 'COALESCE([[p.periodCount]], 0)', 'reopened' => '[[r.errorId]]', 'isNew' => '[[n.newId]]'])
            ->leftJoin(['p' => $periodCounts], "[[p.errorId]] = $errorsId")
            ->leftJoin(['r' => $this->_reopenedIds($start)], "[[r.errorId]] = $errorsId")
            ->leftJoin(['n' => $newIds], "[[n.newId]] = $errorsId")
            ->andWhere(['>=', 'lastSeen', $start])
            ->orderBy(array_merge($first === null ? [] : [$first], ['lastSeen' => SORT_DESC, 'id' => SORT_DESC]))
            ->limit(min(self::WIDGET_MAX_LIMIT, $limit))
            ->all();

        return [
            'window' => [
                'start' => $window['start']->toIso8601ZuluString(),
                'unit' => $window['unit'],
            ],
            'newCount' => is_array($counts) ? (int)$counts['new'] : 0,
            'unresolvedCount' => is_array($counts) ? (int)$counts['total'] : 0,
            'occurrenceCount' => is_array($counts) ? (int)$counts['occurrences'] : 0,
            'errors' => array_map(fn(array $row) => $this->_widgetRow($row), $rows),
            'chart' => $this->_widgetChart(
                (clone $base)->select(['id']),
                $window,
                !in_array($source, [Source::CONSOLE, Source::QUEUE], true),
            ),
        ];
    }

    // =========================================================================
    // Private Methods
    // =========================================================================

    /**
     * Builds the errors query for a tab, search, plugin and tag filter.
     *
     * @param string $tab One of [[TABS]].
     * @param string $search Text to find in the class, message or file.
     * @param string|null $plugin The plugin filter.
     * @param array<string, string> $tags Tag values the error must have, by key.
     * @param bool $hideBots Whether to leave out errors whose every recorded visitor was a bot.
     * @param string|null $where One of [[WHERE_OPTIONS]] to keep only errors seen there; anything else filters nothing.
     * @param string|null $githubIssue One of [[ISSUE_OPTIONS]] to keep only errors with or without an issue; anything else filters nothing.
     * @param string[] $quick Any of [[QUICK_FILTERS]], each narrowing the list further.
     * @param array{start: CarbonImmutable, previousStart: CarbonImmutable}|null $window The window from [[_recentWindow()]] that rising is judged over, or null for the current one.
     * @param bool $searchMessage Whether the search reads the message as well as the class and file.
     * @param string|null $site A site handle to keep only the errors tagged with it and seen on a web request, or null for every error.
     * @param int|null $user A user ID to keep only the errors with an affected-user row of theirs, stubs included, or null for every error.
     * @param bool $maskPersonal Whether the search reads each message as `PersonalData::text()` masks it.
     * @return Query
     * @throws InvalidArgumentException If the tab or a quick filter is unknown.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _filteredQuery(
        string $tab,
        string $search,
        ?string $plugin,
        array $tags,
        bool $hideBots = false,
        ?string $where = null,
        ?string $githubIssue = null,
        array $quick = [],
        ?array $window = null,
        bool $searchMessage = true,
        ?string $site = null,
        ?int $user = null,
        bool $maskPersonal = false,
    ): Query {
        $window ??= $this->_recentWindow();
        $query = (new Query())
            ->from(ErrorRecord::tableName())
            ->where($this->_tabCondition($tab));

        if ($user !== null) {
            $query->andWhere([
                'in',
                'id',
                (new Query())
                    ->select(['errorId'])
                    ->from(ErrorUserRecord::tableName())
                    ->where(['userId' => $user]),
            ]);
        }

        $search = trim($search);

        if ($search !== '') {
            // PostgreSQL's LIKE is case-sensitive; MySQL's collation already ignores case.
            $like = Craft::$app->getDb()->getIsPgsql() ? 'ilike' : 'like';
            $conditions = [[$like, 'class', $search], [$like, 'file', $search]];

            if ($searchMessage) {
                $conditions[] = $maskPersonal ? ['in', 'id', $this->_maskedMessageMatches($search, $like)] : [$like, 'message', $search];
            }

            $query->andWhere(['or', ...$conditions]);
        }

        if ($plugin !== null && $plugin !== '') {
            $query->andWhere($plugin === self::SITE_CODE ? ['plugin' => null] : ['plugin' => $plugin]);
        }

        $whereColumn = match ($where) {
            EnvironmentContext::AREA_SITE => 'siteCount',
            EnvironmentContext::AREA_CP => 'cpCount',
            default => null,
        };

        if ($whereColumn !== null) {
            $query->andWhere(['>', $whereColumn, 0]);
        }

        match ($githubIssue) {
            'has' => $query->andWhere(['not', ['issueNumber' => null]]),
            'none' => $query->andWhere(['issueNumber' => null]),
            default => null,
        };

        // Every capture carries the current site's tag, so the web counts are what keep out the
        // console, queue and log errors tagged with the site they happened to run under.
        if ($site !== null && $site !== '') {
            $tags[self::SITE_TAG] = $site;
            $query->andWhere(['or', ['>', 'siteCount', 0], ['>', 'cpCount', 0]]);
        }

        foreach ($tags as $key => $value) {
            $query->andWhere([
                'in',
                'id',
                (new Query())
                    ->select(['errorId'])
                    ->from(ErrorTagRecord::tableName())
                    ->where(['tagKey' => (string)$key, 'tagValue' => (string)$value]),
            ]);
        }

        // An error is bot-only when its bot verdicts cover its whole count, so occurrences that were never classified keep it in.
        if ($hideBots) {
            $botOnly = (new Query())
                ->select(['t.errorId'])
                ->from(['t' => ErrorTagRecord::tableName()])
                ->innerJoin(['b' => ErrorRecord::tableName()], '[[b.id]] = [[t.errorId]]')
                ->where(['t.tagKey' => 'visitor', 't.tagValue' => Visitor::BOTS])
                ->groupBy(['t.errorId', 'b.count'])
                ->having('SUM([[t.count]]) >= [[b.count]]');

            $query->andWhere(['not in', 'id', $botOnly]);
        }

        foreach (array_unique($quick) as $name) {
            $query->andWhere($this->_quickCondition((string)$name, $window));
        }

        return $query;
    }

    /**
     * Returns the IDs of the errors whose message, masked by `PersonalData::text()`, holds the search text.
     *
     * The database narrows the list to messages that hold it as stored, a
     * batch at a time, and each one is then masked and read again, so text
     * that masking removes never matches. The second read ignores case as
     * `mb_stripos()` does.
     *
     * @param string $search The search text.
     * @param string $like The LIKE operator for the database.
     * @return int[]
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _maskedMessageMatches(string $search, string $like): array
    {
        $ids = [];
        $after = 0;

        do {
            $rows = (new Query())
                ->select(['id', 'message'])
                ->from(ErrorRecord::tableName())
                ->where([$like, 'message', $search])
                ->andWhere(['>', 'id', $after])
                ->orderBy(['id' => SORT_ASC])
                ->limit(self::SEARCH_BATCH)
                ->all();

            foreach ($rows as $row) {
                $after = (int)$row['id'];

                if (mb_stripos(PersonalData::text((string)$row['message']), $search) !== false) {
                    $ids[] = $after;
                }
            }
        } while (count($rows) === self::SEARCH_BATCH);

        return $ids;
    }

    /**
     * Returns the condition for one quick filter, as [[getPage()]] describes them.
     *
     * @param string $name One of [[QUICK_FILTERS]].
     * @param array{start: CarbonImmutable, previousStart: CarbonImmutable} $window The window from [[_recentWindow()]] that rising is judged over.
     * @return array<int|string, mixed>
     * @throws InvalidArgumentException If the quick filter is unknown.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _quickCondition(string $name, array $window): array
    {
        $newSince = Db::prepareDateForDb(CarbonImmutable::now('UTC')->subHours(self::NEW_HOURS));

        return match ($name) {
            'attention' => [
                'and',
                $this->_tabCondition('unresolved'),
                [
                    'or',
                    $this->_reopenedCondition(),
                    ['in', 'id', $this->_risingIds($window)],
                    ['>', 'userCount', 0],
                    $this->_newCondition($newSince),
                ],
            ],
            'users' => ['>', 'userCount', 0],
            'new' => $this->_newCondition($newSince),
            'reopened' => $this->_reopenedCondition(),
            'rising' => ['in', 'id', $this->_risingIds($window)],
            'noIssue' => ['issueNumber' => null],
            default => throw new InvalidArgumentException("Unknown quick filter: $name"),
        };
    }

    /**
     * Returns whether an error counts as new: first seen at or after `$since`, with no status change ever logged, and not snoozed.
     *
     * The rule every surface reads New by; [[_newCondition()]] is the same rule in SQL.
     *
     * @param CarbonImmutable|null $firstSeen When the error was first seen.
     * @param bool $statusChanged Whether a resolve, unresolve or reopen was ever logged for it.
     * @param bool $snoozed Whether it is snoozed now.
     * @param CarbonImmutable $since The start of the window that counts as new.
     * @return bool
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _isNew(?CarbonImmutable $firstSeen, bool $statusChanged, bool $snoozed, CarbonImmutable $since): bool
    {
        return !$statusChanged && !$snoozed && $firstSeen !== null && $firstSeen->greaterThanOrEqualTo($since);
    }

    /**
     * Returns the condition for errors that count as new, by the rule of [[_isNew()]].
     *
     * @param string $since A database date: the start of the window that counts as new.
     * @return array<int|string, mixed>
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _newCondition(string $since): array
    {
        return [
            'and',
            ['>=', 'firstSeen', $since],
            ['not in', 'id', (new Query())->select(['errorId'])->from(ActivityRecord::tableName())->where(['action' => self::STATUS_ACTIONS])],
            $this->_notSnoozedCondition(),
        ];
    }

    /**
     * Returns the condition for errors whose latest status change is a reopening and that aren't snoozed.
     *
     * A snooze shows ahead of a reopening, as on the error page.
     *
     * @return array<int|string, mixed>
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _reopenedCondition(): array
    {
        return ['and', ['in', 'id', $this->_reopenedIds()], $this->_notSnoozedCondition()];
    }

    /**
     * Returns the condition for errors that aren't snoozed now, counting a run-out snooze as not snoozed.
     *
     * @return array<int|string, mixed>
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _notSnoozedCondition(): array
    {
        return [
            'or',
            ['not', ['status' => Status::SNOOZED]],
            ['snoozedUntil' => null],
            ['<', 'snoozedUntil', Db::prepareDateForDb(CarbonImmutable::now('UTC'))],
        ];
    }

    /**
     * Returns a query for the IDs of errors whose latest status change is a reopening.
     *
     * @param string|null $since A database date the reopening must fall on or after, or null for any time.
     * @return Query
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _reopenedIds(?string $since = null): Query
    {
        $activity = ActivityRecord::tableName();
        $later = (new Query())
            ->from(['b' => $activity])
            ->where('[[b.errorId]] = [[a.errorId]]')
            ->andWhere(['b.action' => self::STATUS_ACTIONS])
            ->andWhere([
                'or',
                '[[b.dateCreated]] > [[a.dateCreated]]',
                ['and', '[[b.dateCreated]] = [[a.dateCreated]]', '[[b.id]] > [[a.id]]'],
            ]);

        $query = (new Query())
            ->select(['errorId' => 'a.errorId'])
            ->distinct()
            ->from(['a' => $activity])
            ->where(['a.action' => DbErrorStore::ACTION_REOPENED]);

        if ($since !== null) {
            $query->andWhere(['>=', 'a.dateCreated', $since]);
        }

        return $query->andWhere(['not exists', $later]);
    }

    /**
     * Returns a grouped subquery of the IDs of the rising errors over a window, read from its 48 hours of hour rows.
     *
     * It runs inside the count and the rows queries, so the database never
     * hands back the full list of rising IDs.
     *
     * @param array{start: CarbonImmutable, previousStart: CarbonImmutable} $window The window from [[_recentWindow()]].
     * @return Query
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _risingIds(array $window): Query
    {
        $last = 'SUM(CASE WHEN [[hour]] >= :hcRisingStart THEN [[count]] ELSE 0 END)';
        $previous = 'SUM(CASE WHEN [[hour]] < :hcRisingStart THEN [[count]] ELSE 0 END)';

        return (new Query())
            ->select(['errorId'])
            ->from(DbErrorStore::HOURS_TABLE)
            ->where(['>=', 'hour', Db::prepareDateForDb($window['previousStart'])])
            ->groupBy(['errorId'])
            ->having(new Expression("$last >= :hcRisingMin AND $last > $previous", [
                ':hcRisingStart' => Db::prepareDateForDb($window['start']),
                ':hcRisingMin' => self::RISING_MIN,
            ]));
    }

    /**
     * Returns the starts of the 24 hours that count as the last 24, and of the 24 before them.
     *
     * The windows are whole UTC hours: the last 24 is the current hour so far
     * and the 23 before it, since the counts are kept by the hour.
     *
     * @return array{start: CarbonImmutable, previousStart: CarbonImmutable}
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _recentWindow(): array
    {
        $start = CarbonImmutable::now('UTC')->startOfHour()->subHours(self::ACTIVE_HOURS - 1);

        return ['start' => $start, 'previousStart' => $start->subHours(self::ACTIVE_HOURS)];
    }

    /**
     * Returns the query for the errors a user hit, by their affected-user rows, without stub rows.
     *
     * The rows are `eu` and their errors `e`.
     *
     * @param int $userId The user ID.
     * @param string $tab One of [[TABS]].
     * @param int|null $days Only rows the user hit within this many days, or null for all.
     * @return Query
     * @throws InvalidArgumentException If the tab is unknown.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _userErrorsQuery(int $userId, string $tab, ?int $days): Query
    {
        $query = (new Query())
            ->from(['eu' => ErrorUserRecord::tableName()])
            ->innerJoin(['e' => ErrorRecord::tableName()], '[[e.id]] = [[eu.errorId]]')
            ->where(['eu.userId' => $userId])
            ->andWhere(['not', ['eu.lastSeen' => null]]);

        if ($days !== null) {
            $query->andWhere(['>=', 'eu.lastSeen', Db::prepareDateForDb(CarbonImmutable::now('UTC')->subDays($days))]);
        }

        $condition = $this->_tabCondition($tab);

        if ($condition !== []) {
            $query->andWhere($condition);
        }

        return $query;
    }

    /**
     * Returns which of some errors still have a stored occurrence of a user's, in one query.
     *
     * @param int $userId The user ID.
     * @param int[] $errorIds The error IDs.
     * @return int[]
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _userKeptErrorIds(int $userId, array $errorIds): array
    {
        return array_map('intval', (new Query())
            ->select(['errorId'])
            ->distinct()
            ->from(OccurrenceRecord::tableName())
            ->where(['userId' => $userId, 'errorId' => $errorIds])
            ->column());
    }

    /**
     * Returns the condition that selects a tab's errors.
     *
     * @param string $tab One of [[TABS]].
     * @return array<int|string, mixed>
     * @throws InvalidArgumentException If the tab is unknown.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _tabCondition(string $tab): array
    {
        $now = Db::prepareDateForDb(CarbonImmutable::now('UTC'));

        return match ($tab) {
            'unresolved' => [
                'or',
                ['status' => Status::UNRESOLVED],
                ['and', ['status' => Status::SNOOZED], ['or', ['snoozedUntil' => null], ['<', 'snoozedUntil', $now]]],
            ],
            'snoozed' => ['and', ['status' => Status::SNOOZED], ['>=', 'snoozedUntil', $now]],
            'resolved' => ['status' => Status::RESOLVED],
            'all' => [],
            default => throw new InvalidArgumentException("Unknown tab: $tab"),
        };
    }

    /**
     * Returns the SQL condition for the parts of an occurrence filter the database can test.
     *
     * The `tag` and `path` parts are tested on the stored tags afterwards, in PHP.
     *
     * @param array{who?: ?string, userId?: ?int, tag?: ?array{0: string, 1: string}, path?: ?string} $filter The filter.
     * @return array<int|string, mixed>
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _occurrenceCondition(array $filter): array
    {
        $condition = ['and'];
        $who = match ($filter['who'] ?? null) {
            'signed-in' => ['not', ['userId' => null]],
            'anonymous' => ['userId' => null, 'source' => Source::WEB],
            'people' => ['visitor' => Visitor::PEOPLE],
            'bots' => ['visitor' => Visitor::BOTS],
            default => null,
        };

        if ($who !== null) {
            $condition[] = $who;
        }

        if (isset($filter['userId'])) {
            $condition[] = ['userId' => (int)$filter['userId']];
        }

        return $condition;
    }

    /**
     * Returns the tag an occurrence filter matches on, as a `[key, value]` pair, or null when it has none.
     *
     * A `path` part is the `path` tag. A `tag` part wins over it.
     *
     * @param array{who?: ?string, userId?: ?int, tag?: ?array{0: string, 1: string}, path?: ?string} $filter The filter.
     * @return array{0: string, 1: string}|null
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _filterTag(array $filter): ?array
    {
        $tag = $filter['tag'] ?? null;

        if ($tag !== null && $tag[0] !== '') {
            return [$tag[0], $tag[1]];
        }

        $path = $filter['path'] ?? null;

        return is_string($path) && $path !== '' ? ['path', $path] : null;
    }

    /**
     * Returns an occurrence row's stored values for one tag key.
     *
     * A row stored without a `path` tag falls back to its URL's path, cut to
     * the tag value length.
     *
     * @param array<string, mixed> $row The row, with `tags`, and `url` when the key is `path`.
     * @param string $key The tag key.
     * @return list<string>
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _occurrenceTagValues(array $row, string $key): array
    {
        return $this->_tagValuesFrom($this->_decodeTags($row), $row, $key);
    }

    /**
     * Returns an occurrence row's stored tags, or an empty array when they don't decode to one.
     *
     * @param array<string, mixed> $row The row, with `tags`.
     * @return array<string, mixed>
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _decodeTags(array $row): array
    {
        try {
            $tags = Json::decode((string)($row['tags'] ?? '{}'));
        } catch (Throwable) {
            return [];
        }

        return is_array($tags) ? $tags : [];
    }

    /**
     * Returns the values for one tag key from an occurrence row's decoded tags.
     *
     * A row stored without a `path` tag falls back to its URL's path, cut to
     * the tag value length.
     *
     * @param array<string, mixed> $tags The row's tags, as from [[_decodeTags()]].
     * @param array<string, mixed> $row The row, with `url` when the key is `path`.
     * @param string $key The tag key.
     * @return list<string>
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _tagValuesFrom(array $tags, array $row, string $key): array
    {
        $values = is_array($tags[$key] ?? null) ? $tags[$key] : null;

        if ($values === null) {
            if ($key === 'path' && ($row['url'] ?? null) !== null) {
                return [mb_substr((string)Redactor::path((string)$row['url']), 0, Occurrence::MAX_TAG_VALUE_LENGTH)];
            }

            return [];
        }

        $list = [];

        foreach ($values as $value) {
            if (is_scalar($value)) {
                $list[] = (string)$value;
            }
        }

        return $list;
    }

    /**
     * Builds display frames from a location and stored frames JSON.
     *
     * The location heads the list unless the stored frames already lead with
     * the throw site; see [[getFrames()]].
     *
     * Besides the fields [[getFrames()]] lists, each frame has:
     *
     * - `tag`: `thrown` for a separately stored throw site; for the error's
     *   location, `nearest` when it is site code, `template` for a Twig
     *   template, and `nearest-plugin` when it is under `vendor/` in the
     *   blamed plugin's own package; otherwise `template`, `entry` (an entry
     *   script), `app` or `vendor`. A location of none of the nearest kinds
     *   that heads the list is tagged `thrown`.
     * - `markers`: what the trace view marks on the frame, each with `kind`
     *   and `label`: `thrown` ("Thrown here") on the headline, and `first`
     *   ("First frame in your code", or "First frame in <Plugin>" when a
     *   plugin owns the file) on one frame at most; see [[_markFrames()]].
     * - `basename`: the file's name without its folders; a template's
     *   resolved file name, or the last part of its name when it did not
     *   resolve; "[internal]" for a frame with no file.
     * - `package`: the Composer package (`vendor/<org>/<pkg>`) the file is
     *   in, as `<org>/<pkg>`, or null.
     * - `packageLabel`: who the code belongs to: the plugin's name, a module,
     *   the package, "Site code" for other in-app files, or null for files
     *   outside the project.
     * - `path`: the real file relative to the project root (a template
     *   resolved to its file), or null when code could not be read from it;
     *   see [[_fileState()]].
     * - `modifiedAt`: the file's modification time now, or null when `path` is
     *   null or the file is not on this server.
     * - `missing`: true when a PHP file inside the project is not on this server.
     *
     * @param string $file The error's file.
     * @param int $line The error's line.
     * @param mixed $storedJson The stored frames, as JSON.
     * @param string|null $plugin The plugin or `module:` handle the error is blamed on.
     * @return array<int, array{file: string, line: int, class: ?string, function: ?string, headline: bool, inApp: bool, context: ?array<int, string>, tag: string, markers: array<int, array{kind: string, label: string}>, basename: string, package: ?string, packageLabel: ?string, path: ?string, modifiedAt: ?CarbonImmutable, missing: bool}>
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _buildFrames(string $file, int $line, mixed $storedJson, ?string $plugin = null): array
    {
        $stored = $this->_decodeFrames($storedJson);
        $thrownStored = ($stored[0]['thrown'] ?? false) === true;
        $frames = $this->_rawFrames($file, $line, $stored, $thrownStored);
        $nearest = $this->_nearestIndex($frames, $file, $line, $thrownStored);
        $root = realpath((string)Craft::getAlias('@root'));
        $storage = realpath(Craft::$app->getPath()->getStoragePath(false));
        $described = [];

        foreach ($frames as $i => $frame) {
            $described[] = $this->_describeFrame($frame, $i === $nearest, $i === 0 && ($thrownStored || $nearest === 0), $plugin, $root, $storage);
        }

        return $this->_markFrames($described, $nearest);
    }

    /**
     * Decodes stored frames JSON into a list of frames, dropping anything that is not one.
     *
     * @param mixed $storedJson The stored frames, as JSON.
     * @return array<int, array<mixed>>
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _decodeFrames(mixed $storedJson): array
    {
        try {
            $stored = Json::decode(is_string($storedJson) && $storedJson !== '' ? $storedJson : '[]');
        } catch (Throwable) {
            return [];
        }

        return array_values(array_filter(is_array($stored) ? $stored : [], 'is_array'));
    }

    /**
     * Lists the frames to show, before they are described.
     *
     * The error's location heads the list unless the stored frames already
     * lead with the throw site, whose class and function are dropped.
     *
     * @param string $file The error's file.
     * @param int $line The error's line.
     * @param array<int, array<mixed>> $stored The stored frames.
     * @param bool $thrownStored Whether the stored frames lead with the throw site.
     * @return array<int, array{file: string, line: int, class: ?string, function: ?string, headline: bool}>
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _rawFrames(string $file, int $line, array $stored, bool $thrownStored): array
    {
        $frames = [];

        if (!$thrownStored && $file !== '') {
            $frames[] = ['file' => $file, 'line' => $line, 'class' => null, 'function' => null, 'headline' => true];
        }

        foreach ($stored as $i => $frame) {
            $thrown = $i === 0 && $thrownStored;

            $frames[] = [
                'file' => (string)($frame['file'] ?? ''),
                'line' => (int)($frame['line'] ?? 0),
                'class' => !$thrown && isset($frame['class']) ? (string)$frame['class'] : null,
                'function' => !$thrown && isset($frame['function']) ? (string)$frame['function'] : null,
                'headline' => $thrown,
            ];
        }

        return $frames;
    }

    /**
     * Returns the position of the frame that is the error's location, or null when no frame is.
     *
     * The location heads the list unless the stored frames lead with the throw
     * site. Then it is the first later frame with the same file and line, if any.
     *
     * @param array<int, array{file: string, line: int, class: ?string, function: ?string, headline: bool}> $frames Frames from [[_rawFrames()]].
     * @param string $file The error's file.
     * @param int $line The error's line.
     * @param bool $thrownStored Whether the stored frames lead with the throw site.
     * @return int|null
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _nearestIndex(array $frames, string $file, int $line, bool $thrownStored): ?int
    {
        if (!$thrownStored) {
            return $file !== '' ? 0 : null;
        }

        foreach ($frames as $i => $frame) {
            if ($i > 0 && $frame['file'] === $file && $frame['line'] === $line) {
                return $i;
            }
        }

        return null;
    }

    /**
     * Describes one frame: where its file is, its code, its tag and who its code belongs to.
     *
     * Returns the frame with every field [[_buildFrames()]] lists apart from
     * `markers`, plus what [[_markFrames()]] needs to place them: `owner`,
     * the plugin or `module:` handle that owns the file, and `fallback`,
     * whether the frame is in-app code other than an entry script.
     *
     * @param array{file: string, line: int, class: ?string, function: ?string, headline: bool} $frame The frame.
     * @param bool $isNearest Whether the frame is the error's location.
     * @param bool $isThrown Whether the frame is where the exception was thrown.
     * @param string|null $plugin The plugin or `module:` handle the error is blamed on.
     * @param string|false $root The project root's real path, or false when it cannot be resolved.
     * @param string|false $storage The storage folder's real path, or false when it cannot be resolved.
     * @return array{frame: array<string, mixed>, owner: ?string, fallback: bool}
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _describeFrame(array $frame, bool $isNearest, bool $isThrown, ?string $plugin, string|false $root, string|false $storage): array
    {
        $path = $this->_normalisePath($frame['file'], $root);
        $inApp = $this->_isInApp($path);
        $state = $this->_fileState($path, $root, $storage);
        // A template is owned by the file it resolved to.
        $ownedPath = str_starts_with($path, 'templates:') ? ($state['path'] ?? '') : $path;
        $package = $this->_package($ownedPath);
        $owner = PluginAttribution::forFile($ownedPath);

        $frame['inApp'] = $inApp;
        $frame['context'] = $this->_frameContext($path, $frame['line'], $inApp, $root, $storage);
        $frame['tag'] = $this->_frameTag($path, $inApp, $isNearest, $isThrown, $plugin, $owner);
        $frame['basename'] = $this->_frameBasename($path, $state['path']);
        $frame['package'] = $package;
        $frame['packageLabel'] = $this->_ownerLabel($owner, $package, $inApp);
        $frame['path'] = $state['path'];
        $frame['modifiedAt'] = $state['modifiedAt'];
        $frame['missing'] = $state['missing'];

        return [
            'frame' => $frame,
            'owner' => $owner,
            'fallback' => $inApp && !in_array($path, Fingerprinter::ENTRY_SCRIPTS, true),
        ];
    }

    /**
     * Returns the code lines the trace view shows for a frame.
     *
     * Config files show no code, as they are where credentials get hard-coded.
     * Every other line has the string values given to credential names masked.
     *
     * @param string $path The frame's file, relative to the project root, or `templates:<name>`.
     * @param int $line The line number.
     * @param bool $inApp Whether the frame is in the project's own code.
     * @param string|false $root The project root's real path, or false when it cannot be resolved.
     * @param string|false $storage The storage folder's real path, or false when it cannot be resolved.
     * @return array<int, string>|null Masked lines keyed by number, or null when the frame shows no code.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _frameContext(string $path, int $line, bool $inApp, string|false $root, string|false $storage): ?array
    {
        if ($root === false || (!$inApp && !str_starts_with($path, 'vendor/')) || QuotedCode::isConfigFile($path)) {
            return null;
        }

        $context = $this->_readContext($path, $line, $root, $storage);

        return $context === null
            ? null
            : array_map(static fn(string $text): string => QuotedSource::maskLine($text), $context);
    }

    /**
     * Adds the markers the trace view shows on each frame.
     *
     * `thrown` goes on the headline. `first` goes on the error's location when
     * [[_firstMarker()]] gives it one. When it does not, or no frame is the
     * location, `first` goes on the first fallback frame that takes it, so the
     * frame the trace view opens on carries it whenever the trace has your
     * code in it.
     *
     * @param array<int, array{frame: array<string, mixed>, owner: ?string, fallback: bool}> $described Frames from [[_describeFrame()]].
     * @param int|null $nearest The position of the error's location, or null when no frame is.
     * @return array<int, array<string, mixed>>
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _markFrames(array $described, ?int $nearest): array
    {
        $first = null;
        $firstAt = null;

        if ($nearest !== null) {
            $first = $this->_firstMarker($described[$nearest]['frame']['tag'], $described[$nearest]['frame']['package'], $described[$nearest]['owner']);
            $firstAt = $nearest;
        }

        foreach ($described as $i => $entry) {
            if ($first !== null) {
                break;
            }

            if ($entry['fallback']) {
                $first = $this->_firstMarker('fallback', $entry['frame']['package'], $entry['owner']);
                $firstAt = $i;
            }
        }

        $frames = [];

        foreach ($described as $i => $entry) {
            $markers = $entry['frame']['headline'] ? [['kind' => 'thrown', 'label' => Craft::t('hiccup', 'Thrown here')]] : [];

            if ($first !== null && $i === $firstAt) {
                $markers[] = $first;
            }

            $frames[] = $entry['frame'] + ['markers' => $markers];
        }

        return $frames;
    }

    /**
     * Returns the `first` marker for a frame, or null when the frame does not take it.
     *
     * The error's location takes it when it is tagged `nearest`,
     * `nearest-plugin` or `template`. A fallback frame (in-app code other than
     * an entry script) takes it under the same rule as a template: only when
     * its file is not in someone else's Composer package, unless a plugin
     * owns it. The label names the plugin that owns the frame's file, if
     * any, and never the plugin the error is blamed on in its place. It says
     * where the frame is, not that the frame caused the error.
     *
     * @param string $kind The location's tag, or `fallback`.
     * @param string|null $package The Composer package the frame's file is in.
     * @param string|null $owner The plugin or `module:` handle that owns the frame's file.
     * @return array{kind: string, label: string}|null
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _firstMarker(string $kind, ?string $package, ?string $owner): ?array
    {
        $pluginOwner = $this->_isPluginHandle($owner) ? $owner : null;

        $codeOwner = match (true) {
            $kind === 'nearest-plugin' => $pluginOwner,
            $kind === 'nearest' => $pluginOwner ?? '',
            in_array($kind, ['template', 'fallback'], true) && ($package === null || $pluginOwner !== null) => $pluginOwner ?? '',
            default => null,
        };

        if ($codeOwner === null) {
            return null;
        }

        return [
            'kind' => 'first',
            'label' => $codeOwner === ''
                ? Craft::t('hiccup', 'First frame in your code')
                : Craft::t('hiccup', 'First frame in {plugin}', ['plugin' => $this->getPluginLabel($codeOwner)]),
        ];
    }

    /**
     * Returns the name a frame's file is listed by, without its folders, or "[internal]" when it has no file.
     *
     * @param string $path The frame's normalised file.
     * @param string|null $resolved The real file relative to the project root, when known.
     * @return string
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _frameBasename(string $path, ?string $resolved): string
    {
        if ($path === '') {
            return Craft::t('hiccup', '[internal]');
        }

        $name = str_starts_with($path, 'templates:') ? ($resolved ?? substr($path, strlen('templates:'))) : $path;
        $name = rtrim(str_replace('\\', '/', $name), '/');
        $slash = strrpos($name, '/');

        return $slash === false ? $name : substr($name, $slash + 1);
    }

    /**
     * Returns a frame's tag; see [[_buildFrames()]].
     *
     * @param string $path The frame's normalised file.
     * @param bool $inApp Whether the file is the site's own code.
     * @param bool $isNearest Whether the frame is the error's location.
     * @param bool $isThrown Whether the frame is where the exception was thrown.
     * @param string|null $plugin The plugin or `module:` handle the error is blamed on.
     * @param string|null $owner The plugin or `module:` handle that owns the frame's file. A vendor location is `nearest-plugin` only when it is the blamed plugin's own file.
     * @return string
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _frameTag(string $path, bool $inApp, bool $isNearest, bool $isThrown, ?string $plugin, ?string $owner): string
    {
        $isTemplate = str_starts_with($path, 'templates:');
        $isEntry = in_array($path, Fingerprinter::ENTRY_SCRIPTS, true);

        if ($isNearest && $isTemplate) {
            return 'template';
        }

        if ($isNearest && $inApp && !$isEntry) {
            return 'nearest';
        }

        if ($isNearest && str_starts_with($path, 'vendor/') && $this->_isPluginHandle($plugin) && $owner === $plugin) {
            return 'nearest-plugin';
        }

        if ($isThrown) {
            return 'thrown';
        }

        return match (true) {
            $isTemplate => 'template',
            $isEntry => 'entry',
            $inApp => 'app',
            default => 'vendor',
        };
    }

    /**
     * Returns whether a `templates:<name>` frame is the site's own template: no plugin's, and not under `vendor/`.
     *
     * A name that does not resolve counts as the site's, as any template
     * location is in-app until it is shown to be someone else's.
     *
     * @param string $file The frame's file, `templates:<name>`.
     * @return bool
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _isSiteTemplate(string $file): bool
    {
        if (PluginAttribution::forFile($file) !== null) {
            return false;
        }

        $resolved = PluginAttribution::resolveTemplate(substr($file, strlen('templates:')));

        if ($resolved === null) {
            return true;
        }

        foreach (array_unique([(string)Craft::getAlias('@root'), (string)realpath((string)Craft::getAlias('@root'))]) as $root) {
            $root = rtrim(str_replace('\\', '/', $root), '/');

            if ($root !== '' && str_starts_with($resolved, $root . '/vendor/')) {
                return false;
            }
        }

        return true;
    }

    /**
     * Returns whether an attribution value names a plugin, rather than a module or site code.
     *
     * @param string|null $plugin The attribution value.
     * @return bool
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _isPluginHandle(?string $plugin): bool
    {
        return $plugin !== null && $plugin !== '' && $plugin !== self::SITE_CODE && !str_starts_with($plugin, 'module:');
    }

    /**
     * Returns a plugin's recorded and installed versions when they differ, or null.
     *
     * Null as well for a module or site code, a plugin that is not installed
     * now, and an environment that recorded no version for it.
     *
     * @param string|null $plugin The plugin or `module:` handle that owns the code.
     * @param array<string, mixed>|null $context The recorded environment, as `lastContext` from [[getError()]].
     * @return array{plugin: string, recorded: string, installed: string}|null
     *
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _versionChange(?string $plugin, ?array $context): ?array
    {
        if (!$this->_isPluginHandle($plugin)) {
            return null;
        }

        $recorded = $this->pluginVersion($plugin, $context);
        $installed = Craft::$app->getPlugins()->getPlugin((string)$plugin)?->getVersion();

        if ($recorded === null || $installed === null || $installed === '' || $recorded === $installed) {
            return null;
        }

        return ['plugin' => $this->getPluginLabel($plugin), 'recorded' => $recorded, 'installed' => $installed];
    }

    /**
     * Returns the Composer package a file is in, as `<org>/<pkg>`, or null.
     *
     * @param string $path The file, relative to the project root.
     * @return string|null
     *
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _package(string $path): ?string
    {
        return preg_match('#^vendor/([^/]+/[^/]+)/#', $path, $matches) === 1 ? $matches[1] : null;
    }

    /**
     * Returns who a file's code belongs to: the owning plugin or module, its package, "Site code", or null.
     *
     * @param string|null $owner The plugin or `module:` handle that owns the file.
     * @param string|null $package The Composer package the file is in.
     * @param bool $inApp Whether the file is the site's own code.
     * @return string|null
     *
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _ownerLabel(?string $owner, ?string $package, bool $inApp): ?string
    {
        return match (true) {
            $owner !== null => $this->getPluginLabel($owner),
            $package !== null => $package,
            $inApp => $this->getPluginLabel(self::SITE_CODE),
            default => null,
        };
    }

    /**
     * Returns where a frame's file is in the project and whether it is on this server now.
     *
     * Only files that [[_readContext()]] could read are looked at: PHP files
     * and resolved templates whose real path sits inside the project root and
     * outside the storage folder. Anything else, including a template name
     * that does not resolve, is unknown rather than missing. A PHP file inside
     * the project that is not there at all is missing.
     *
     * @param string $path The frame's normalised file.
     * @param string|false $root The project root's real path, or false when it cannot be resolved.
     * @param string|false $storage The storage folder's real path, or false when it cannot be resolved.
     * @return array{path: ?string, modifiedAt: ?CarbonImmutable, missing: bool}
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _fileState(string $path, string|false $root, string|false $storage): array
    {
        $unknown = ['path' => null, 'modifiedAt' => null, 'missing' => false];

        if ($root === false || $path === '' || str_starts_with($path, 'storage/') || str_starts_with($path, '../') || str_starts_with($path, '/') || preg_match('#^[A-Za-z]:/#', $path) === 1) {
            return $unknown;
        }

        $codePath = $this->_codePath($path);

        if ($codePath === null) {
            return $unknown;
        }

        clearstatcache(true, $codePath);

        if (!str_starts_with($path, 'templates:') && !file_exists($codePath) && !is_link($codePath)) {
            return ['path' => $path, 'modifiedAt' => null, 'missing' => true];
        }

        $real = realpath($codePath);

        if ($real === false || !str_starts_with($real, $root . DIRECTORY_SEPARATOR) || !is_file($real)) {
            return $unknown;
        }

        if ($storage !== false && str_starts_with($real, $storage . DIRECTORY_SEPARATOR)) {
            return $unknown;
        }

        $modified = filemtime($real);

        return [
            'path' => str_replace('\\', '/', substr($real, strlen($root) + 1)),
            'modifiedAt' => $modified === false ? null : CarbonImmutable::createFromTimestamp($modified, 'UTC'),
            'missing' => false,
        ];
    }

    /**
     * Decodes a stored request snapshot and adds `bodyText` and `bodyHtml` for display.
     *
     * `bodyText` is the body as text to copy: pretty-printed JSON for
     * structured data, the stored text otherwise, or null when there is no
     * body. `bodyHtml` is the same body highlighted, already escaped, from
     * `RequestBody::format()`.
     *
     * @param mixed $value The column value.
     * @return array<string, mixed>|null
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _decodeRequest(mixed $value): ?array
    {
        if (!is_string($value) || $value === '') {
            return null;
        }

        try {
            $request = Json::decode($value);
        } catch (Throwable) {
            return null;
        }

        if (!is_array($request)) {
            return null;
        }

        $headers = [];

        foreach (is_array($request['headers'] ?? null) ? $request['headers'] : [] as $name => $headerValue) {
            $headers[(string)$name] = is_scalar($headerValue) ? (string)$headerValue : '';
        }

        $files = [];

        foreach (is_array($request['files'] ?? null) ? $request['files'] : [] as $file) {
            if (is_array($file)) {
                $files[] = [
                    'name' => (string)($file['name'] ?? ''),
                    'size' => (int)($file['size'] ?? 0),
                    'type' => (string)($file['type'] ?? ''),
                ];
            }
        }

        $body = $request['body'] ?? null;
        $withheld = ($request['bodyWithheld'] ?? false) === true;
        $formatted = RequestBody::format($body, $withheld);

        return [
            'method' => (string)($request['method'] ?? ''),
            'url' => (string)($request['url'] ?? ''),
            'headers' => $headers,
            'body' => $body,
            'bodyText' => $formatted['text'],
            'bodyHtml' => $formatted['html'],
            'bodyTruncated' => ($request['bodyTruncated'] ?? false) === true,
            'bodyWithheld' => $withheld,
            'bodySize' => (int)($request['bodySize'] ?? 0),
            'files' => $files,
            'userAgent' => is_string($request['userAgent'] ?? null) ? $request['userAgent'] : null,
        ];
    }

    /**
     * Casts an error row's columns to their PHP types.
     *
     * A snoozed error whose snooze has run out is given the status `unresolved`.
     * `issueState` comes back as `open`, `closed` or null. When the issue
     * columns were read, `issueLink` holds the issue's address if it is an
     * https URL for an issue number, or null, so no page links to anything else.
     * The class is cut as `Redactor::className()` cuts it, which cleans an
     * anonymous class name stored before capture cut it.
     *
     * @param array<string, mixed> $row The row.
     * @return array<string, mixed>
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _hydrate(array $row): array
    {
        if (array_key_exists('class', $row)) {
            $row['class'] = Redactor::className((string)$row['class']);
        }

        foreach (['id', 'line', 'count', 'userCount', 'anonymousCount', 'issueNumber', 'statusCode'] as $column) {
            if (array_key_exists($column, $row)) {
                $row[$column] = $row[$column] === null ? null : (int)$row[$column];
            }
        }

        foreach (['firstSeen', 'lastSeen', 'snoozedUntil', 'lastAlertedAt', 'slackAlertedAt', 'issueCheckedAt', 'dateCreated', 'dateUpdated'] as $column) {
            if (array_key_exists($column, $row)) {
                $row[$column] = $row[$column] === null ? null : $this->_toDate((string)$row[$column]);
            }
        }

        foreach (['alertPending', 'slackPending'] as $column) {
            if (array_key_exists($column, $row)) {
                $row[$column] = (bool)$row[$column];
            }
        }

        if (array_key_exists('issueState', $row)) {
            $row['issueState'] = in_array($row['issueState'], ['open', 'closed'], true) ? $row['issueState'] : null;
        }

        if (array_key_exists('issueUrl', $row)) {
            $url = $row['issueUrl'];
            $row['issueLink'] = ($row['issueNumber'] ?? null) !== null && is_string($url) && str_starts_with($url, 'https://') ? $url : null;
        }

        if ($row['status'] === Status::SNOOZED && ($row['snoozedUntil'] === null || $row['snoozedUntil']->isPast())) {
            $row['status'] = Status::UNRESOLVED;
        }

        return $row;
    }

    /**
     * Adds `isNew`, `reopened`, `reopenedAt`, `days`, `last30`, `trend` and `visitors` to hydrated error rows, and with `$triage`, `recent`, `rising` and `reasons`.
     *
     * A snoozed error is neither new nor reopened, as on the error page.
     * Given the window the page was filtered over, `recent` and `rising` are
     * read over that same window, so a row the rising filter kept reads as
     * rising.
     *
     * @param array<int, array<string, mixed>> $errors The rows.
     * @param bool $triage Whether to add the inbox's triage fields, which take one more query.
     * @param array{start: CarbonImmutable, previousStart: CarbonImmutable}|null $window The window from [[_recentWindow()]], or null for the current one.
     * @return array<int, array<string, mixed>>
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _decorate(array $errors, bool $triage = false, ?array $window = null): array
    {
        if ($errors === []) {
            return [];
        }

        $ids = array_map(fn(array $error) => (int)$error['id'], $errors);
        $changes = $this->_latestStatusChanges($ids);
        $days = $this->_dailyCountsFor($ids);
        $visitors = $this->_visitorMixes(array_combine($ids, array_map(fn(array $error) => (int)$error['count'], $errors)));
        $recent = $triage ? $this->_recentCountsFor($ids, $window) : [];
        $newSince = CarbonImmutable::now('UTC')->subHours(self::NEW_HOURS);

        foreach ($errors as $i => $error) {
            $id = (int)$error['id'];
            $change = $changes[$id] ?? null;
            $snoozed = $error['status'] === Status::SNOOZED;
            $reopened = !$snoozed && $change !== null && $change['action'] === DbErrorStore::ACTION_REOPENED;
            $errors[$i]['isNew'] = $this->_isNew($error['firstSeen'] ?? null, $change !== null, $snoozed, $newSince);
            $errors[$i]['reopened'] = $reopened;
            $errors[$i]['reopenedAt'] = $reopened ? $change['date'] : null;
            $errors[$i]['days'] = array_values($days[$id]);
            $errors[$i]['last30'] = array_sum($days[$id]);
            $trend = array_slice($days[$id], -self::TREND_DAYS, null, true);
            $errors[$i]['trend'] = array_map(
                fn(string $day, int $count) => ['day' => $this->_toDate($day . ' 00:00:00'), 'count' => $count],
                array_keys($trend),
                $trend,
            );
            $errors[$i]['visitors'] = $visitors[$id];

            if (!$triage) {
                continue;
            }

            $counts = $recent[$id];
            $errors[$i]['recent'] = $counts;
            $errors[$i]['rising'] = $counts['last24'] >= self::RISING_MIN && $counts['last24'] > $counts['previous24'];
            $errors[$i]['reasons'] = $this->_attentionReasons($errors[$i]);
        }

        return $errors;
    }

    /**
     * Returns why an error needs attention, in the order of [[ATTENTION_RULES]], or none when it isn't unresolved.
     *
     * @param array<string, mixed> $error A decorated row, with `reopened`, `rising` and `recent`.
     * @return list<array<string, mixed>>
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _attentionReasons(array $error): array
    {
        if ($error['status'] !== Status::UNRESOLVED) {
            return [];
        }

        $reasons = [];

        if ($error['reopened']) {
            $reasons[] = ['rule' => 'reopened', 'at' => $error['reopenedAt']];
        }

        if ($error['rising']) {
            $reasons[] = ['rule' => 'rising', 'previous' => $error['recent']['previous24'], 'last' => $error['recent']['last24']];
        }

        if ((int)$error['userCount'] > 0) {
            $reasons[] = ['rule' => 'users', 'count' => (int)$error['userCount']];
        }

        if ($error['isNew']) {
            $reasons[] = ['rule' => 'new', 'at' => $error['firstSeen']];
        }

        return $reasons;
    }

    /**
     * Returns each error's occurrences in the last 24 whole UTC hours and the 24 before, in one grouped read of its hour rows.
     *
     * @param int[] $ids The error IDs.
     * @param array{start: CarbonImmutable, previousStart: CarbonImmutable}|null $window The window from [[_recentWindow()]], or null for the current one.
     * @return array<int, array{last24: int, previous24: int}> Counts keyed by error ID.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _recentCountsFor(array $ids, ?array $window = null): array
    {
        ['start' => $start, 'previousStart' => $previousStart] = $window ?? $this->_recentWindow();
        $params = [':hcRecentStart' => Db::prepareDateForDb($start)];
        $counts = array_fill_keys($ids, ['last24' => 0, 'previous24' => 0]);

        $rows = (new Query())
            ->select([
                'errorId',
                'last24' => new Expression('SUM(CASE WHEN [[hour]] >= :hcRecentStart THEN [[count]] ELSE 0 END)', $params),
                'previous24' => new Expression('SUM(CASE WHEN [[hour]] < :hcRecentStart THEN [[count]] ELSE 0 END)', $params),
            ])
            ->from(DbErrorStore::HOURS_TABLE)
            ->where(['errorId' => $ids])
            ->andWhere(['>=', 'hour', Db::prepareDateForDb($previousStart)])
            ->groupBy(['errorId'])
            ->all();

        foreach ($rows as $row) {
            $counts[(int)$row['errorId']] = ['last24' => (int)$row['last24'], 'previous24' => (int)$row['previous24']];
        }

        return $counts;
    }

    /**
     * Returns each error's occurrences by visitor type, from its `visitor` and `source` tag counts, in one read.
     *
     * `user`, `likely-human`, `bot` and `possible-bot` are the verdict tag
     * counts. `people` is `user` plus `likely-human`, and `bots` is `bot` plus
     * `possible-bot`. `system` is the console, queue and log occurrences: the
     * larger of the `system` verdict count and the non-web occurrences in the
     * `source` tag counts, which also covers those recorded before visitors
     * were classified. `unclassified` is the rest of the count: web
     * occurrences with no verdict. The six parts add up to the count.
     * `recorded` is how many occurrences have a verdict stored at all.
     *
     * @param array<int, int> $counts Each error's occurrence count, keyed by error ID.
     * @return array<int, array{user: int, likely-human: int, bot: int, possible-bot: int, people: int, bots: int, system: int, unclassified: int, recorded: int}> Counts keyed by error ID.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _visitorMixes(array $counts): array
    {
        $tags = [];

        if ($counts !== []) {
            $rows = (new Query())
                ->select(['errorId', 'tagKey', 'tagValue', 'count'])
                ->from(ErrorTagRecord::tableName())
                ->where(['errorId' => array_keys($counts), 'tagKey' => ['visitor', 'source']])
                ->all();

            foreach ($rows as $row) {
                $tags[(int)$row['errorId']][(string)$row['tagKey']][(string)$row['tagValue']] = (int)$row['count'];
            }
        }

        $mixes = [];

        foreach ($counts as $id => $count) {
            $verdicts = $tags[$id]['visitor'] ?? [];
            $sources = $tags[$id]['source'] ?? [];
            $mix = [];

            foreach ([Visitor::USER, Visitor::LIKELY_HUMAN, Visitor::BOT, Visitor::POSSIBLE_BOT] as $verdict) {
                $mix[$verdict] = $verdicts[$verdict] ?? 0;
            }

            $mix['people'] = $mix[Visitor::USER] + $mix[Visitor::LIKELY_HUMAN];
            $mix['bots'] = $mix[Visitor::BOT] + $mix[Visitor::POSSIBLE_BOT];
            $mix['system'] = min(
                max($verdicts[Visitor::SYSTEM] ?? 0, array_sum($sources) - ($sources[Source::WEB] ?? 0)),
                max(0, $count - $mix['people'] - $mix['bots']),
            );
            $mix['unclassified'] = max(0, $count - $mix['people'] - $mix['bots'] - $mix['system']);
            $mix['recorded'] = array_sum($verdicts);
            $mixes[$id] = $mix;
        }

        return $mixes;
    }

    /**
     * Decodes a stored list of visitor reasons.
     *
     * @param mixed $value The stored JSON.
     * @return string[] The reasons, or none when the value is empty or unreadable.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _decodeReasons(mixed $value): array
    {
        if (!is_string($value) || $value === '') {
            return [];
        }

        try {
            $decoded = Json::decode($value);
        } catch (Throwable) {
            return [];
        }

        return is_array($decoded) ? array_values(array_map('strval', array_filter($decoded, 'is_scalar'))) : [];
    }

    /**
     * Returns the `plugin-basis` tag of an error's newest kept occurrence, when that occurrence names the plugin.
     *
     * @param int $id The error ID.
     * @param string $plugin The error's plugin or `module:` handle.
     * @return string|null
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _latestBasis(int $id, string $plugin): ?string
    {
        $tags = (new Query())
            ->select(['tags'])
            ->from(OccurrenceRecord::tableName())
            ->where(['errorId' => $id])
            ->orderBy(['occurredAt' => SORT_DESC, 'id' => SORT_DESC])
            ->limit(1)
            ->scalar();

        try {
            $tags = Json::decode(is_string($tags) && $tags !== '' ? $tags : '{}');
        } catch (Throwable) {
            return null;
        }

        if (!is_array($tags) || ($tags['plugin'][0] ?? null) !== $plugin) {
            return null;
        }

        $basis = $tags[TagKeys::PLUGIN_BASIS][0] ?? null;

        return is_string($basis) && $basis !== '' ? $basis : null;
    }

    /**
     * Returns each error's latest status change: resolved, unresolved or reopened, and when.
     *
     * Read the same way as the error page's status line and the reopened
     * filter, so the three agree.
     *
     * @param int[] $ids The error IDs.
     * @return array<int, array{action: string, date: CarbonImmutable}> Changes keyed by error ID.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _latestStatusChanges(array $ids): array
    {
        $rows = (new Query())
            ->select(['errorId', 'action', 'dateCreated'])
            ->from(ActivityRecord::tableName())
            ->where(['errorId' => $ids, 'action' => self::STATUS_ACTIONS])
            ->orderBy(['dateCreated' => SORT_ASC, 'id' => SORT_ASC])
            ->all();

        $latest = [];

        foreach ($rows as $row) {
            $latest[(int)$row['errorId']] = ['action' => (string)$row['action'], 'date' => $this->_toDate((string)$row['dateCreated'])];
        }

        return $latest;
    }

    /**
     * Returns 30 zero-filled UTC days of counts for each error.
     *
     * @param int[] $ids The error IDs.
     * @return array<int, array<string, int>> Counts keyed by `Y-m-d`, oldest first, keyed by error ID.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _dailyCountsFor(array $ids): array
    {
        $today = CarbonImmutable::now('UTC')->startOfDay();
        $empty = [];

        for ($i = self::CHART_DAYS - 1; $i >= 0; $i--) {
            $empty[$today->subDays($i)->format('Y-m-d')] = 0;
        }

        $counts = array_fill_keys($ids, $empty);

        $rows = (new Query())
            ->select(['errorId', 'day', 'count'])
            ->from(ErrorDayRecord::tableName())
            ->where(['errorId' => $ids])
            ->andWhere(['>=', 'day', array_key_first($empty)])
            ->all();

        foreach ($rows as $row) {
            $day = substr((string)$row['day'], 0, 10);

            if (isset($counts[(int)$row['errorId']][$day])) {
                $counts[(int)$row['errorId']][$day] = (int)$row['count'];
            }
        }

        return $counts;
    }

    /**
     * Returns an error's hourly timeline, or null when its hour rows do not add up to its total.
     *
     * @param int $id The error ID.
     * @param int $total The error's total occurrences.
     * @param CarbonImmutable $firstSeen The error's first occurrence.
     * @param CarbonImmutable $now The current time, in UTC.
     * @return array{unit: 'hour', sinceFirstSeen: true, buckets: list<array{start: CarbonImmutable, count: int, people: int, bots: int, system: int}>, max: int, clampedDays: null}|null
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _hourlyTimeline(int $id, int $total, CarbonImmutable $firstSeen, CarbonImmutable $now): ?array
    {
        $rows = (new Query())
            ->select(['hour', 'count', 'people', 'bots', 'system'])
            ->from(DbErrorStore::HOURS_TABLE)
            ->where(['errorId' => $id])
            ->all();

        if (array_sum(array_map('intval', array_column($rows, 'count'))) !== $total) {
            return null;
        }

        $byHour = [];
        $first = $firstSeen->startOfHour();
        $last = $now->startOfHour();

        foreach ($rows as $row) {
            $hour = $this->_toDate((string)$row['hour']);
            $byHour[$hour->format('Y-m-d H')] = $row;

            if ($hour->lessThan($first)) {
                $first = $hour;
            }

            if ($hour->greaterThan($last)) {
                $last = $hour;
            }
        }

        $buckets = [];
        $max = 0;

        for ($start = $first; $start->lessThanOrEqualTo($last); $start = $start->addHour()) {
            $row = $byHour[$start->format('Y-m-d H')] ?? null;
            $count = $row === null ? 0 : (int)$row['count'];
            $max = max($max, $count);

            $buckets[] = $this->_bucket($start, $row);
        }

        return ['unit' => 'hour', 'sinceFirstSeen' => true, 'buckets' => $buckets, 'max' => $max, 'clampedDays' => null];
    }

    /**
     * Returns an error's daily timeline, from the UTC day of its first occurrence or of an earlier day row, within the last 30 UTC days.
     *
     * The range runs to today and covers at least `CHART_MIN_DAYS` days.
     * When the error, or its first day row, is older than the 30 days, it
     * covers the last 30. `sinceFirstSeen` is true only when the range
     * starts on the first-seen day itself: not when it reaches back before
     * it, to fill `CHART_MIN_DAYS` or to an earlier day row, nor when it
     * starts after it.
     *
     * When `retentionDays` is under 30, day rows older than it are deleted,
     * so the range covers only the days kept and `clampedDays` says how many
     * that is; otherwise `clampedDays` is null.
     *
     * @param int $id The error ID.
     * @param CarbonImmutable|null $firstSeen The error's first occurrence, or null when unknown.
     * @param CarbonImmutable $now The current time, in UTC.
     * @return array{unit: 'day', sinceFirstSeen: bool, buckets: list<array{start: CarbonImmutable, count: int, people: int, bots: int, system: int}>, max: int, clampedDays: ?int}
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _dailyTimeline(int $id, ?CarbonImmutable $firstSeen, CarbonImmutable $now): array
    {
        $days = $this->_chartDays();
        $today = $now->startOfDay();
        $window = $today->subDays($days - 1);

        $rows = (new Query())
            ->select(['day', 'count', 'people', 'bots', 'system'])
            ->from(ErrorDayRecord::tableName())
            ->where(['errorId' => $id])
            ->andWhere(['>=', 'day', $window->format('Y-m-d')])
            ->all();

        $byDay = [];
        $earliest = $firstSeen?->startOfDay();

        foreach ($rows as $row) {
            $day = substr((string)$row['day'], 0, 10);
            $byDay[$day] = $row;

            if ((int)$row['count'] > 0 && ($earliest === null || $day < $earliest->format('Y-m-d'))) {
                $earliest = $this->_toDate($day . ' 00:00:00');
            }
        }

        $first = $earliest !== null && $earliest->greaterThanOrEqualTo($window) ? $earliest->min($today->subDays(min(self::CHART_MIN_DAYS, $days) - 1)) : $window;
        $sinceFirstSeen = $firstSeen !== null && $first->equalTo($firstSeen->startOfDay());
        $buckets = [];
        $max = 0;

        for ($start = $first; $start->lessThanOrEqualTo($today); $start = $start->addDay()) {
            $row = $byDay[$start->format('Y-m-d')] ?? null;
            $max = max($max, $row === null ? 0 : (int)$row['count']);
            $buckets[] = $this->_bucket($start, $row);
        }

        return [
            'unit' => 'day',
            'sinceFirstSeen' => $sinceFirstSeen,
            'buckets' => $buckets,
            'max' => $max,
            'clampedDays' => $days < self::CHART_DAYS ? $days : null,
        ];
    }

    /**
     * Returns how many days the daily chart can cover: 30, or fewer when `retentionDays` deletes day rows sooner.
     *
     * @return int
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _chartDays(): int
    {
        /** @var SettingsModel $settings */
        $settings = Hiccup::getInstance()->getSettings();
        $retention = $settings->retentionDays;

        return $retention >= 1 && $retention < self::CHART_DAYS ? $retention : self::CHART_DAYS;
    }

    /**
     * Shapes one chart bucket from its day or hour row, with empty counts when there is no row.
     *
     * @param CarbonImmutable $start The bucket's start.
     * @param array<string, mixed>|null $row The row, with `count`, `people`, `bots` and `system`, or null.
     * @return array{start: CarbonImmutable, count: int, people: int, bots: int, system: int}
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _bucket(CarbonImmutable $start, ?array $row): array
    {
        return [
            'start' => $start,
            'count' => $row === null ? 0 : (int)$row['count'],
            'people' => $row === null ? 0 : (int)$row['people'],
            'bots' => $row === null ? 0 : (int)$row['bots'],
            'system' => $row === null ? 0 : (int)$row['system'],
        ];
    }

    /**
     * Returns the span a dashboard widget period covers, and where its counts are read.
     *
     * `from` is the start as the count table's bucket column stores it. The
     * daily chart's buckets stop at the days `retentionDays` keeps, so a
     * short retention period does not draw deleted days as empty ones.
     *
     * @param string $period One of [[WIDGET_PERIODS]].
     * @return array{unit: 'hour'|'day', start: CarbonImmutable, from: string, table: string, buckets: list<CarbonImmutable>}
     * @throws InvalidArgumentException If the period is unknown.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _widgetWindow(string $period): array
    {
        $days = match ($period) {
            '24h' => 1,
            '7d' => 7,
            '30d' => 30,
            default => throw new InvalidArgumentException("Unknown period: $period"),
        };
        $now = CarbonImmutable::now('UTC');

        if ($period === '24h') {
            $hourStart = $now->startOfHour()->subHours(23);

            return [
                'unit' => 'hour',
                'start' => $hourStart,
                'from' => Db::prepareDateForDb($hourStart),
                'table' => DbErrorStore::HOURS_TABLE,
                'buckets' => array_map(fn(int $i) => $hourStart->addHours($i), range(0, 23)),
            ];
        }

        $dayStart = $now->startOfDay()->subDays($days - 1);
        $chartDays = min($days, $this->_chartDays());
        $chartStart = $now->startOfDay()->subDays($chartDays - 1);

        return [
            'unit' => 'day',
            'start' => $dayStart,
            'from' => $dayStart->format('Y-m-d'),
            'table' => ErrorDayRecord::tableName(),
            'buckets' => array_map(fn(int $i) => $chartStart->addDays($i), range(0, $chartDays - 1)),
        ];
    }

    /**
     * Returns the condition that keeps a dashboard widget's errors to one source, or null for any source.
     *
     * A log error counts as web when it has a page or a signed-in user.
     *
     * @param string $source One of [[WIDGET_SOURCES]].
     * @return array<int|string, mixed>|null
     * @throws InvalidArgumentException If the source is unknown.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _widgetSourceCondition(string $source): ?array
    {
        return match ($source) {
            'any' => null,
            Source::WEB => [
                'or',
                ['source' => Source::WEB],
                [
                    'and',
                    ['source' => Source::LOG],
                    [
                        'or',
                        ['>', 'userCount', 0],
                        ['in', 'id', (new Query())->select(['errorId'])->from(ErrorTagRecord::tableName())->where(['tagKey' => 'path'])],
                    ],
                ],
            ],
            Source::CONSOLE, Source::QUEUE => ['source' => $source],
            default => throw new InvalidArgumentException("Unknown source: $source"),
        };
    }

    /**
     * Shapes a dashboard widget list row.
     *
     * `message` is the stored message and `class` the class as
     * `Redactor::className()` cuts it. For the widget's glance, `heading` is
     * the error's heading from `ErrorHeading::errorHeading()`, as the inbox
     * and the error page head it; `classLabel` is the class without its
     * namespace, or "Log category {category}" for a log error, as the inbox
     * row reads it; and `location` is the file's name and line without its
     * folders, a template's name as it is, or null when there is no file.
     *
     * @param array<string, mixed> $row The row, with `periodCount`, `reopened` and `isNew` joined in.
     * @return array{id: int, message: string, class: string, heading: string, classLabel: string, location: ?string, periodCount: int, lastSeen: CarbonImmutable, state: 'new'|'reopened'|null, url: string}
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _widgetRow(array $row): array
    {
        $id = (int)$row['id'];
        $rawClass = (string)$row['class'];
        $class = Redactor::className($rawClass);
        $message = (string)$row['message'];
        $file = rtrim(str_replace('\\', '/', (string)$row['file']), '/');
        $line = (int)$row['line'];
        $file = str_starts_with($file, 'templates:')
            ? substr($file, strlen('templates:'))
            : substr($file, (int)strrpos('/' . $file, '/'));

        return [
            'id' => $id,
            'message' => $message,
            'class' => $class,
            'heading' => ErrorHeading::errorHeading(['class' => $rawClass, 'message' => $message]),
            'classLabel' => str_starts_with($rawClass, MessageSummary::LOG_CLASS_PREFIX)
                ? Craft::t('hiccup', 'Log category {category}', ['category' => substr($rawClass, strlen(MessageSummary::LOG_CLASS_PREFIX))])
                : substr($class, (int)strrpos('\\' . $class, '\\')),
            'location' => $file === '' ? null : $file . ($line > 0 ? ':' . $line : ''),
            'periodCount' => (int)$row['periodCount'],
            'lastSeen' => $this->_toDate((string)$row['lastSeen']),
            'state' => match (true) {
                $row['reopened'] !== null => 'reopened',
                $row['isNew'] !== null => 'new',
                default => null,
            },
            'url' => UrlHelper::cpUrl('hiccup/errors/' . $id),
        ];
    }

    /**
     * Returns a dashboard widget's chart: the occurrences of the matching errors in each bucket of the period.
     *
     * @param Query $ids The IDs of the matching errors.
     * @param array{unit: 'hour'|'day', start: CarbonImmutable, from: string, table: string, buckets: list<CarbonImmutable>} $window The period, from [[_widgetWindow()]].
     * @param bool $split Whether the people and bots split applies to these errors.
     * @return array{unit: 'hour'|'day', buckets: list<array{start: CarbonImmutable, count: int, people: ?int, bots: ?int, system: ?int}>}
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _widgetChart(Query $ids, array $window, bool $split): array
    {
        $unit = $window['unit'];
        $keyLength = $unit === 'hour' ? 13 : 10;

        $rows = (new Query())
            ->select([$unit, 'total' => 'SUM([[count]])', 'people' => 'SUM([[people]])', 'bots' => 'SUM([[bots]])', 'system' => 'SUM([[system]])'])
            ->from($window['table'])
            ->where(['errorId' => $ids])
            ->andWhere(['>=', $unit, $window['from']])
            ->groupBy([$unit])
            ->all();

        $byKey = [];

        foreach ($rows as $row) {
            $byKey[substr((string)$row[$unit], 0, $keyLength)] = $row;
        }

        $buckets = [];

        foreach ($window['buckets'] as $start) {
            $row = $byKey[substr($start->format('Y-m-d H:i:s'), 0, $keyLength)] ?? null;

            if ($row === null) {
                $buckets[] = ['start' => $start, 'count' => 0, 'people' => $split ? 0 : null, 'bots' => $split ? 0 : null, 'system' => $split ? 0 : null];

                continue;
            }

            $buckets[] = [
                'start' => $start,
                'count' => (int)$row['total'],
                'people' => $split ? (int)$row['people'] : null,
                'bots' => $split ? (int)$row['bots'] : null,
                'system' => $split ? (int)$row['system'] : null,
            ];
        }

        return ['unit' => $unit, 'buckets' => $buckets];
    }

    /**
     * Changes an error's status and logs the change.
     *
     * Resolve and unresolve do nothing to an error already in that status;
     * a snooze always applies, so it can be restarted.
     *
     * @param int $id The error ID.
     * @param string $status The new status.
     * @param CarbonImmutable|null $snoozedUntil The snooze end, for a snooze.
     * @param string $action The activity action.
     * @param string|null $note The activity note.
     * @param string|null $detail The activity detail.
     * @return bool Whether the error changed.
     * @throws DbException If a write fails.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _transition(int $id, string $status, ?CarbonImmutable $snoozedUntil, string $action, ?string $note, ?string $detail): bool
    {
        $columns = [
            'status' => $status,
            'snoozedUntil' => $snoozedUntil === null ? null : Db::prepareDateForDb($snoozedUntil),
        ];

        if ($status === Status::SNOOZED) {
            // MySQL counts only rows whose values change, so a snooze restarted
            // within the same second would report no rows. Existence is checked instead.
            if (!(new Query())->from(ErrorRecord::tableName())->where(['id' => $id])->exists()) {
                return false;
            }

            Db::update(ErrorRecord::tableName(), $columns, ['id' => $id]);
        } elseif (Db::update(ErrorRecord::tableName(), $columns, ['and', ['id' => $id], ['not', $this->_statusIs($status)]]) === 0) {
            return false;
        }

        Db::insert(ActivityRecord::tableName(), [
            'errorId' => $id,
            'action' => $action,
            'userId' => $this->_currentUserId(),
            'note' => $note,
            'detail' => $detail,
            'dateCreated' => Db::prepareDateForDb(CarbonImmutable::now('UTC')),
        ]);

        $this->_clearCounts();

        return true;
    }

    /**
     * Returns an activity detail with how the action was made in front of it, as `<via>:<detail>`.
     *
     * The activity table has one free-text column for the detail, so the way
     * in is stored there and [[_splitDetail()]] takes it off again.
     *
     * @param string|null $detail The detail, such as a snooze length.
     * @param string|null $via One of the `VIA_*` values, or null for the control panel.
     * @return string|null
     * @throws InvalidArgumentException If `$via` is unknown.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _joinDetail(?string $detail, ?string $via): ?string
    {
        if ($via === null) {
            return $detail;
        }

        if (!in_array($via, self::VIAS, true)) {
            throw new InvalidArgumentException("Unknown via: $via");
        }

        return $via . ':' . ($detail ?? '');
    }

    /**
     * Returns the end a snooze's activity detail records, or null when it records a length in hours.
     *
     * @param string|null $detail The detail, without its way in.
     * @return CarbonImmutable|null
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _snoozeEnd(?string $detail): ?CarbonImmutable
    {
        if ($detail === null || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $detail) !== 1) {
            return null;
        }

        return CarbonImmutable::createFromFormat('Y-m-d\TH:i:s\Z', $detail, 'UTC') ?: null;
    }

    /**
     * Splits a stored activity detail into the detail and how the action was made; see [[_joinDetail()]].
     *
     * @param string|null $stored The stored detail.
     * @return array{0: ?string, 1: ?string} The detail, or null when there is none, and the `VIA_*` value, or null.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _splitDetail(?string $stored): array
    {
        foreach (self::VIAS as $via) {
            if ($stored !== null && str_starts_with($stored, $via . ':')) {
                $detail = substr($stored, strlen($via) + 1);

                return [$detail === '' ? null : $detail, $via];
            }
        }

        return [$stored, null];
    }

    /**
     * Returns the condition for errors that already show a status, counting a run-out snooze as unresolved.
     *
     * @param string $status The status.
     * @return array<int|string, mixed>
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _statusIs(string $status): array
    {
        return match ($status) {
            Status::UNRESOLVED => $this->_tabCondition('unresolved'),
            default => ['status' => $status],
        };
    }

    /**
     * Returns whether a frame's file is the site's own code.
     *
     * @param string $file The frame's file, relative to the project root, or `templates:<name>`.
     * @return bool
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _isInApp(string $file): bool
    {
        if ($file === '' || str_starts_with($file, 'vendor/') || str_starts_with($file, 'storage/') || str_starts_with($file, '../')) {
            return false;
        }

        return !str_starts_with($file, '/') && preg_match('#^[A-Za-z]:[\\\\/]#', $file) !== 1;
    }

    /**
     * Normalises a frame's file so prefix checks see where it really points.
     *
     * `.` and `..` segments are collapsed, and when the file exists inside the
     * project root, its real path relative to the root is used, so a path that
     * steps into `vendor/` or `storage/`, or a link that points there, is
     * classed by its target. A path that climbs above the root keeps its
     * leading `../`. Template names and absolute paths are left alone.
     *
     * @param string $file The frame's file.
     * @param string|false $root The project root's real path, or false when it cannot be resolved.
     * @return string
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _normalisePath(string $file, string|false $root): string
    {
        if ($file === '' || str_starts_with($file, 'templates:')) {
            return $file;
        }

        $file = str_replace('\\', '/', $file);

        if (str_starts_with($file, '/') || preg_match('#^[A-Za-z]:/#', $file) === 1) {
            return $file;
        }

        $segments = [];

        foreach (explode('/', $file) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }

            if ($segment === '..' && $segments !== [] && end($segments) !== '..') {
                array_pop($segments);

                continue;
            }

            $segments[] = $segment;
        }

        $collapsed = implode('/', $segments);

        if ($root === false || str_starts_with($collapsed, '../')) {
            return $collapsed;
        }

        $real = realpath($root . DIRECTORY_SEPARATOR . $collapsed);

        if ($real === false || !str_starts_with($real, $root . DIRECTORY_SEPARATOR)) {
            return $collapsed;
        }

        return str_replace('\\', '/', substr($real, strlen($root) + 1));
    }

    /**
     * Reads the code lines around a line of a project file.
     *
     * @param string $file The frame's file, relative to the project root, or `templates:<name>`.
     * @param int $line The line number.
     * @param string $root The project root's real path.
     * @param string|false $storage The storage folder's real path, or false when it does not exist.
     * @return array<int, string>|null Lines keyed by number, or null when the file may not or cannot be read.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _readContext(string $file, int $line, string $root, string|false $storage): ?array
    {
        if ($line < 1 || str_starts_with($file, 'storage/')) {
            return null;
        }

        $path = $this->_codePath($file);

        if ($path === null) {
            return null;
        }

        $real = realpath($path);

        if ($real === false || !str_starts_with($real, $root . DIRECTORY_SEPARATOR) || !is_file($real) || !is_readable($real)) {
            return null;
        }

        if ($storage !== false && str_starts_with($real, $storage . DIRECTORY_SEPARATOR)) {
            return null;
        }

        try {
            $handle = new SplFileObject($real);
            $first = max(1, $line - self::CONTEXT_LINES);
            $handle->seek($first - 1);
            $lines = [];

            for ($number = $first; $number <= $line + self::CONTEXT_LINES && !$handle->eof(); $number++) {
                $lines[$number] = mb_substr(rtrim((string)$handle->current(), "\r\n"), 0, self::MAX_CONTEXT_LINE_LENGTH);
                $handle->next();
            }
        } catch (Throwable) {
            return null;
        }

        return isset($lines[$line]) ? $lines : null;
    }

    /**
     * Returns the path code may be read from for a frame's file, before the inside-the-root check.
     *
     * Template names are resolved as site templates first, then as control
     * panel templates (plugin and Craft templates). Other files must be PHP files.
     *
     * @param string $file The frame's file.
     * @return string|null
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _codePath(string $file): ?string
    {
        if (str_starts_with($file, 'templates:')) {
            return PluginAttribution::resolveTemplate(substr($file, strlen('templates:')));
        }

        if (strtolower(pathinfo($file, PATHINFO_EXTENSION)) !== 'php') {
            return null;
        }

        return (string)Craft::getAlias('@root') . '/' . $file;
    }

    /**
     * Turns error-user rows into the user rows [[getUsers()]] returns, in the same order.
     *
     * @param array<int, array<string, mixed>> $rows The error-user rows.
     * @param bool $includeDeleted Whether users who no longer exist get a row.
     * @return array<int, array<string, mixed>>
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _userRows(array $rows, bool $includeDeleted): array
    {
        $users = $this->_usersById(array_map(fn(array $row) => (int)$row['userId'], $rows));
        $result = [];

        foreach ($rows as $row) {
            $user = $users[(int)$row['userId']] ?? null;

            if ($user === null && !$includeDeleted) {
                continue;
            }

            try {
                $groups = Json::decode((string)($row['groupHandles'] ?? '[]'));
            } catch (Throwable) {
                $groups = [];
            }

            $result[] = [
                'userId' => (int)$row['userId'],
                'deleted' => $user === null,
                'name' => $user === null ? null : ($user->getFriendlyName() ?? (string)$user->username),
                'email' => $user === null ? null : (string)$user->email,
                'cpEditUrl' => $user?->getCpEditUrl(),
                'thumbHtml' => $user === null ? null : (string)$user->getThumbHtml(32),
                'count' => (int)$row['count'],
                'firstSeen' => $this->_toDate((string)$row['firstSeen']),
                'lastSeen' => $this->_toDate((string)$row['lastSeen']),
                'lastUrl' => $row['lastUrl'] === null ? null : (string)$row['lastUrl'],
                'lastPath' => $row['lastUrl'] === null ? null : (string)(parse_url((string)$row['lastUrl'], PHP_URL_PATH) ?: '/'),
                'lastMethod' => (string)$row['lastMethod'],
                'plan' => $row['plan'] === null ? null : (string)$row['plan'],
                'groups' => is_array($groups) ? array_values(array_map('strval', $groups)) : [],
            ];
        }

        return $result;
    }

    /**
     * Returns the live, non-trashed users with the given IDs.
     *
     * @param int[] $ids The user IDs.
     * @return array<int, User> Users keyed by ID.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _usersById(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $users = [];

        foreach (User::find()->id($ids)->status(null)->with(['photo'])->all() as $user) {
            $users[(int)$user->id] = $user;
        }

        return $users;
    }

    /**
     * Decodes a stored environment, keeping only the known keys with their types.
     *
     * `job` is set for queue occurrences and `command` for console ones; each
     * is null otherwise, and on occurrences recorded before they were captured.
     * `dbDriver` and `dbVersion` are null on occurrences recorded before the
     * database was part of the environment.
     *
     * @param mixed $value The column value.
     * @return array{craftVersion: ?string, craftEdition: ?string, phpVersion: ?string, requestType: ?string, isLivePreview: bool, plugins: array<string, string>, browser: ?string, os: ?string, dbDriver: ?string, dbVersion: ?string, job: array{class: string, description: ?string, attempt: int, id: ?string}|null, command: array{route: string, arguments: list<string>}|null}|null
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _decodeContext(mixed $value): ?array
    {
        if (!is_string($value) || $value === '') {
            return null;
        }

        try {
            $context = Json::decode($value);
        } catch (Throwable) {
            return null;
        }

        if (!is_array($context)) {
            return null;
        }

        $text = fn(string $key) => is_scalar($context[$key] ?? null) && (string)$context[$key] !== '' ? (string)$context[$key] : null;
        $plugins = [];

        foreach (is_array($context['plugins'] ?? null) ? $context['plugins'] : [] as $handle => $version) {
            if (is_scalar($version)) {
                $plugins[(string)$handle] = (string)$version;
            }
        }

        return [
            'craftVersion' => $text('craftVersion'),
            'craftEdition' => $text('craftEdition'),
            'phpVersion' => $text('phpVersion'),
            'requestType' => $text('requestType'),
            'isLivePreview' => ($context['isLivePreview'] ?? false) === true,
            'plugins' => $plugins,
            'browser' => $text('browser'),
            'os' => $text('os'),
            'dbDriver' => $text('dbDriver'),
            'dbVersion' => $text('dbVersion'),
            'job' => $this->_decodeJob($context['job'] ?? null),
            'command' => $this->_decodeCommand($context['command'] ?? null),
        ];
    }

    /**
     * Decodes a stored queue job, or returns null when there is none.
     *
     * @param mixed $job The decoded `job` value.
     * @return array{class: string, description: ?string, attempt: int, id: ?string}|null
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _decodeJob(mixed $job): ?array
    {
        if (!is_array($job) || !is_string($job['class'] ?? null) || $job['class'] === '') {
            return null;
        }

        return [
            'class' => $job['class'],
            'description' => is_scalar($job['description'] ?? null) && (string)$job['description'] !== '' ? (string)$job['description'] : null,
            'attempt' => is_numeric($job['attempt'] ?? null) ? (int)$job['attempt'] : 0,
            'id' => is_scalar($job['id'] ?? null) && (string)$job['id'] !== '' ? (string)$job['id'] : null,
        ];
    }

    /**
     * Decodes a stored console command, or returns null when there is none.
     *
     * @param mixed $command The decoded `command` value.
     * @return array{route: string, arguments: list<string>}|null
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _decodeCommand(mixed $command): ?array
    {
        if (!is_array($command) || !is_string($command['route'] ?? null)) {
            return null;
        }

        $arguments = [];

        foreach (is_array($command['arguments'] ?? null) ? $command['arguments'] : [] as $argument) {
            if (is_scalar($argument)) {
                $arguments[] = (string)$argument;
            }
        }

        return ['route' => $command['route'], 'arguments' => $arguments];
    }

    /**
     * Decodes a stored exception chain, keeping only well-formed links.
     *
     * @param mixed $value The column value.
     * @return list<array{class: string, message: string, file: string, line: int}> An empty list when there is no chain.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _decodeChain(mixed $value): array
    {
        if (!is_string($value) || $value === '') {
            return [];
        }

        try {
            $links = Json::decode($value);
        } catch (Throwable) {
            return [];
        }

        $chain = [];

        foreach (is_array($links) ? $links : [] as $link) {
            if (!is_array($link) || !is_string($link['class'] ?? null)) {
                continue;
            }

            $chain[] = [
                'class' => $link['class'],
                'message' => is_scalar($link['message'] ?? null) ? (string)$link['message'] : '',
                'file' => is_scalar($link['file'] ?? null) ? (string)$link['file'] : '',
                'line' => is_numeric($link['line'] ?? null) ? (int)$link['line'] : 0,
            ];
        }

        return $chain;
    }

    /**
     * Parses a naive UTC datetime from the database.
     *
     * @param string $value The column value.
     * @return CarbonImmutable
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _toDate(string $value): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('Y-m-d H:i:s', substr($value, 0, 19), 'UTC') ?: CarbonImmutable::now('UTC');
    }

    /**
     * Returns the signed-in user's ID, if there is one.
     *
     * @return int|null
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _currentUserId(): ?int
    {
        try {
            $id = Craft::$app->getUser()->getIdentity()?->id;
        } catch (Throwable) {
            return null;
        }

        return $id === null ? null : (int)$id;
    }

    /**
     * Drops the cached unresolved count and the plugin facets read in this request.
     *
     * @return void
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _clearCounts(): void
    {
        Craft::$app->getCache()->delete(self::UNRESOLVED_COUNT_CACHE_KEY);
        $this->_pluginFacets = [];
    }
}
