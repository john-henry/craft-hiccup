<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

namespace johnhenry\hiccup\controllers;

use Carbon\CarbonImmutable;
use Craft;
use craft\elements\User;
use craft\helpers\Cp;
use craft\helpers\UrlHelper;
use craft\models\Site;
use craft\web\Controller;
use craft\web\View;
use johnhenry\hiccup\events\DefineErrorPanelsEvent;
use johnhenry\hiccup\helpers\EnvironmentContext;
use johnhenry\hiccup\helpers\ErrorHeading;
use johnhenry\hiccup\helpers\ExceptionHeader;
use johnhenry\hiccup\helpers\ExceptionLogText;
use johnhenry\hiccup\helpers\RequestSummary;
use johnhenry\hiccup\helpers\TagKeys;
use johnhenry\hiccup\helpers\TimeLabel;
use johnhenry\hiccup\Hiccup;
use johnhenry\hiccup\issues\GitHubIssueTracker;
use johnhenry\hiccup\issues\IssueDraft;
use johnhenry\hiccup\models\SettingsModel;
use johnhenry\hiccup\services\Inbox;
use johnhenry\hiccupcore\MessageSummary;
use johnhenry\hiccupcore\Occurrence;
use johnhenry\hiccupcore\Redactor;
use johnhenry\hiccupcore\Source;
use johnhenry\hiccupcore\Status;
use johnhenry\hiccupcore\Visitor;
use Throwable;
use Twig\Error\LoaderError;
use Twig\Error\RuntimeError;
use Twig\Error\SyntaxError;
use yii\base\Exception as YiiException;
use yii\base\InvalidConfigException;
use yii\db\Exception as DbException;
use yii\web\BadRequestHttpException;
use yii\web\ForbiddenHttpException;
use yii\web\MethodNotAllowedHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * Shows the inbox and an error's page, and applies triage actions.
 *
 * Every action needs the view permission; the triage actions also need a POST
 * request and the manage permission. Triage actions answer in JSON when the
 * request accepts it, and otherwise redirect with a notice.
 *
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */
class ErrorsController extends Controller
{
    // =========================================================================
    // Const Properties
    // =========================================================================

    /**
     * @var string The permission to see the inbox and error pages.
     */
    public const PERMISSION_VIEW = 'hiccup:view';

    /**
     * @var string The permission to see which users an error hit.
     */
    public const PERMISSION_VIEW_USERS = 'hiccup:view-users';

    /**
     * @var string The permission to resolve, snooze and delete errors.
     */
    public const PERMISSION_MANAGE = 'hiccup:manage';

    /**
     * @var string The permission to see a stored occurrence's request: URL, headers, body, uploads and user agent.
     */
    public const PERMISSION_VIEW_REQUEST = 'hiccup:view-request';

    /**
     * @var string The query parameter that selects an occurrence on an error's page.
     */
    public const OCCURRENCE_PARAM = 'occurrence';

    /**
     * @var string The query parameter that filters the occurrences on an error's page.
     */
    public const OCCURRENCE_FILTER_PARAM = 'occurrences';

    /**
     * @var string The query parameter that shows the resolve-with-a-note form on an error's page, for browsers without JavaScript.
     */
    public const RESOLVE_NOTE_PARAM = 'resolveNote';

    /**
     * @var string The query and body parameter that filters the inbox to one site, by handle. Craft adds its own `site` parameter to every control panel URL on a multi-site install, so the filter can't use that name and still default to all sites.
     */
    public const SITE_PARAM = 'onSite';

    /**
     * @var string The query and body parameter that filters the inbox to the errors one user hit, by user ID. Honoured only for users with the view-users permission.
     */
    public const USER_PARAM = 'user';

    /**
     * @var string The activity action for the last alert email, read from the error's `lastAlertedAt` rather than the activity log.
     */
    public const ACTION_ALERT_SENT = 'alert-sent';

    /**
     * @var string The activity action for the last Slack alert, read from the error's `slackAlertedAt` rather than the activity log.
     */
    public const ACTION_SLACK_ALERT_SENT = 'slack-alert-sent';

    /**
     * @event DefineErrorPanelsEvent Raised as an error's page is built, so plugins can add panels after the stack trace.
     *
     * The panel title is escaped; the panel HTML is output raw, so the listener
     * must escape everything it puts in it.
     */
    public const EVENT_DEFINE_ERROR_PANELS = 'defineErrorPanels';

    /**
     * @var int The most values read per breakdown key: every counted value plus the `(other)` bucket.
     */
    private const BREAKDOWN_ROWS = Occurrence::MAX_TAG_VALUES + 1;

    /**
     * @var string[] The occurrence filters the pane's Show menu offers, in its order.
     */
    private const SHOW_FILTERS = ['all', 'signed-in', 'anonymous', 'people', 'bots'];

    /**
     * @var int The most affected users listed on an error's page, those with the most occurrences.
     */
    private const USER_ROWS = 20;

    /**
     * @var int The most affected users named in the Impact summary.
     */
    private const TOP_USERS = 3;

    /**
     * @var int The days an inbox row's Occurrences cell counts: a row first seen within them is `young` and says when it was first seen instead.
     */
    private const IMPACT_DAYS = 30;

    /**
     * @var int The height of an inbox row's trend strip, in pixels.
     */
    private const TREND_HEIGHT = 24;

    /**
     * @var int The width of each bar in an inbox row's trend strip, in pixels.
     */
    private const TREND_BAR_WIDTH = 4;

    /**
     * @var int The space between the bars in an inbox row's trend strip, in pixels.
     */
    private const TREND_BAR_GAP = 2;

    // =========================================================================
    // Protected Properties
    // =========================================================================

    /**
     * @inheritdoc
     */
    protected array|bool|int $allowAnonymous = false;

    // =========================================================================
    // Public Methods
    // =========================================================================

    /**
     * Shows one tab of the inbox.
     *
     * Each row gains its `heading` from `ErrorHeading::errorHeading()`, the
     * muted `rowLine` under it, its `impact`, `young` when it was first seen
     * within the 30 days its Occurrences cell counts, and `seenOnce` when its
     * first and last seen times read the same, so the cell leaves the first
     * seen time to the Last seen column. The quick filters
     * come from their own query params, each `1` when on. The No GitHub issue
     * filter is offered when issues are set up, or when it is already on so
     * it can be turned off.
     *
     * On a multi-site install the `onSite` query param picks one site, and the
     * rows, tab counts and filter counts follow it; without it every error is
     * listed. Each row's `trend` is drawn from the day counts the page already
     * reads, so it costs no query of its own.
     *
     * The `user` query param keeps the errors one user hit, for a viewer who
     * may see affected users; for anyone else it is ignored. Like the site,
     * it scopes the tab counts and filter counts as well as the rows.
     *
     * For a viewer who may not see affected users, each row is masked with
     * `PersonalRedaction::error()` and the search reads masked messages, so
     * personal information they cannot see never makes a row match.
     *
     * A `page` past the last page shows the last page.
     *
     * @param string $tab One of `Inbox::TABS`.
     * @return Response
     * @throws ForbiddenHttpException If the user may not view the inbox.
     * @throws InvalidConfigException If the inbox service cannot be created.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function actionIndex(string $tab = 'unresolved'): Response
    {
        $this->requirePermission(self::PERMISSION_VIEW);

        $inbox = Hiccup::getInstance()->getInbox();
        $tab = in_array($tab, Inbox::TABS, true) ? $tab : 'unresolved';
        $sites = Craft::$app->getSites()->getAllSites();
        $site = $this->_siteParam($this->request->getQueryParam(self::SITE_PARAM), $sites);
        $siteHandle = $site?->handle;
        $search = mb_substr(trim((string)$this->request->getQueryParam('search', '')), 0, 255);
        $sort = (string)$this->request->getQueryParam('sort', 'lastSeen');
        $sort = in_array($sort, Inbox::SORTS, true) ? $sort : 'lastSeen';
        $plugin = $this->_pluginParam($this->request->getQueryParam('plugin'));
        $page = max(1, (int)$this->request->getQueryParam('page', 1));

        $hideBots = (bool)$this->request->getQueryParam('hideBots');
        $where = $this->_whereParam($this->request->getQueryParam('where'));
        $githubIssue = $this->_githubIssueParam($this->request->getQueryParam('githubIssue'));
        $quick = $this->_quickParams(fn(string $name) => $this->request->getQueryParam($name));
        $userId = $this->_userParam($this->request->getQueryParam(self::USER_PARAM));
        $user = $userId === null ? null : User::find()->id($userId)->status(null)->one();
        $issueFacets = $inbox->getIssueFacets($tab, $siteHandle, $userId);
        $issuesEnabled = Hiccup::getInstance()->getIssues()->isEnabled();
        $redaction = Hiccup::getInstance()->getPersonalRedaction();
        $mask = !$this->_can(self::PERMISSION_VIEW_USERS);

        $read = fn(int $page) => $inbox->getPage($tab, $search, $page, $sort, $plugin, hideBots: $hideBots, where: $where, githubIssue: $githubIssue, quick: $quick, site: $siteHandle, user: $userId, maskPersonal: $mask);
        $result = $read($page);
        $lastPage = max(1, (int)ceil($result['total'] / Inbox::PER_PAGE));

        // A bulk action that empties the last page sends the inbox back to it, as can an old link.
        if ($page > $lastPage) {
            $page = $lastPage;
            $result = $read($page);
        }

        $facets = $inbox->getSitePluginFacets($tab, $siteHandle, $userId);
        $pluginOptions = [];

        foreach ($facets as $handle => $count) {
            $pluginOptions[] = ['value' => $handle, 'label' => $inbox->getPluginLabel($handle), 'count' => $count];
        }

        $errors = [];
        $monthAgo = CarbonImmutable::now('UTC')->subDays(self::IMPACT_DAYS);
        $ids = array_map(fn(array $error) => (int)$error['id'], $result['errors']);
        $raisedAt = $inbox->getRaisedAt($ids);
        $sourceCounts = $inbox->getSourceCounts($ids);

        foreach ($result['errors'] as $error) {
            $error = $mask ? $redaction->error($error) : $error;
            $error['young'] = $error['firstSeen'] instanceof CarbonImmutable && $error['firstSeen']->greaterThan($monthAgo);
            $error['seenOnce'] = $error['firstSeen'] instanceof CarbonImmutable
                && $error['lastSeen'] instanceof CarbonImmutable
                && TimeLabel::relative($error['firstSeen']) === TimeLabel::relative($error['lastSeen']);
            $error['pluginLabel'] = $inbox->getPluginLabel($error['plugin']);
            $error['heading'] = ErrorHeading::errorHeading($error);
            $error['rowLine'] = $this->_rowLine($error, $raisedAt[(int)$error['id']] ?? null);
            $error['impact'] = $this->_impact($error, $inbox->sourceMixLabel($sourceCounts[(int)$error['id']] ?? []));
            $error['trend'] = $this->_trend($error['trend']);
            $errors[] = $error;
        }

        return $this->renderTemplate('hiccup/index', [
            'displayName' => Hiccup::getInstance()->getDisplayName(),
            'site' => $site,
            'siteParam' => self::SITE_PARAM,
            'siteMenuItems' => $this->_siteMenuItems($sites, $site),
            'trendDays' => Inbox::TREND_DAYS,
            'tab' => $tab,
            'search' => $search,
            'sort' => $sort,
            'plugin' => $plugin,
            'pluginLabel' => $plugin !== null ? $inbox->getPluginLabel($plugin) : null,
            'hideBots' => $hideBots,
            'where' => $where,
            'whereFacets' => $inbox->getWhereFacets($tab, $siteHandle, $userId),
            'githubIssue' => $githubIssue,
            'issueFacets' => $issueFacets,
            // A filter that is in use stays on screen so it can be cleared.
            'showIssueFilter' => $issuesEnabled || $issueFacets['has'] > 0 || $githubIssue !== null,
            'quick' => $quick,
            'showNoIssueChip' => $issuesEnabled || in_array('noIssue', $quick, true),
            'page' => $page,
            'errors' => $errors,
            'total' => $result['total'],
            'perPage' => Inbox::PER_PAGE,
            'tabCounts' => $inbox->getTabCounts($siteHandle, $userId),
            'pluginOptions' => $pluginOptions,
            'bulkLimit' => Inbox::BULK_LIMIT,
            'snoozeHours' => Inbox::SNOOZE_HOURS,
            'canManage' => $this->_can(self::PERMISSION_MANAGE),
            'userParam' => self::USER_PARAM,
            'filterUser' => $userId === null ? null : [
                'id' => $userId,
                'name' => $user?->getName() ?? Craft::t('hiccup', 'User #{id}', ['id' => $userId]),
            ],
        ]);
    }

    /**
     * Shows an error's page.
     *
     * When the error has an issue, its state is read from the tracker first,
     * at most every 10 minutes. A failed read leaves the stored state.
     *
     * The `occurrence` query parameter picks a stored occurrence, newest by
     * default, and `occurrences` filters the ones stepped through. The trace,
     * environment, request and user shown are that occurrence's; everything
     * else on the page covers the whole error. The occurrence pane is the same
     * partial [[actionOccurrence()]] returns.
     *
     * The comparison of the last 24 hours with the 24 before shows only for an
     * error older than a day whose hour rows cover both spans. The affected
     * users table leaves out its Plan and Group columns when no listed user has one.
     * The Impact summary names the users with the most occurrences, and only
     * for a viewer who may see affected users. The viewer's own editor link
     * goes to the page's scripts.
     *
     * The heading comes from `ErrorHeading::errorHeading()`, and the exception
     * panel under it from `ExceptionHeader::build()`, given the frames of the
     * trace the page opens on so its links land on a listed frame, with a notice when
     * `Inbox::getSourceChange()` says the code at the location may not be
     * the code that ran. The `resolveNote`
     * query parameter shows the resolve-with-a-note form on the page, for a
     * manager and an error that isn't resolved. The activity gains an entry
     * for the last alert email when one was sent.
     *
     * The `onSite` query param, which the inbox adds to its row links while
     * a site is picked, keeps that site on the links back to the inbox.
     *
     * For a viewer who may not see affected users, the error is masked with
     * `PersonalRedaction::error()` before anything reads it, and the
     * breakdown's tag values once its figures are worked out; a value that
     * masking changed offers no filter.
     *
     * @param int $id The error ID.
     * @return Response
     * @throws ForbiddenHttpException If the user may not view the inbox.
     * @throws NotFoundHttpException If there is no such error, or the selected occurrence belongs to another error.
     * @throws InvalidConfigException If the inbox service cannot be created.
     * @throws DbException If reading the occurrences fails.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function actionView(int $id): Response
    {
        $this->requirePermission(self::PERMISSION_VIEW);

        $inbox = Hiccup::getInstance()->getInbox();
        $error = $inbox->getError($id);

        if ($error === null) {
            throw new NotFoundHttpException(Craft::t('hiccup', 'Error not found.'));
        }

        $error['pluginLabel'] = $inbox->getPluginLabel($error['plugin']);
        $canViewUsers = $this->_can(self::PERMISSION_VIEW_USERS);
        $redaction = Hiccup::getInstance()->getPersonalRedaction();
        $error = $canViewUsers ? $error : $redaction->error($error);
        $issues = Hiccup::getInstance()->getIssues();

        if ($error['issueNumber'] !== null) {
            try {
                $error['issueState'] = $issues->refreshState($id);
            } catch (Throwable $e) {
                Craft::warning(sprintf('Could not refresh the issue state of error %d: %s', $id, $e::class), 'hiccup');
            }
        }

        /** @var SettingsModel $settings */
        $settings = Hiccup::getInstance()->getSettings();
        $pane = $this->_paneVariables($inbox, $error);
        $summary = $inbox->getSummary($id);
        $breakdown = array_diff_key($inbox->getBreakdown($id, self::BREAKDOWN_ROWS), $error['source'] === Source::WEB ? [] : ['visitor' => true]);
        $story = $inbox->getStatusStory($id);
        $users = $canViewUsers ? $inbox->getTopUsers($id, self::USER_ROWS) : [];
        $now = CarbonImmutable::now('UTC');
        $heading = ErrorHeading::errorHeading($error);
        $canManage = $this->_can(self::PERMISSION_MANAGE);
        /** @var User $viewer */
        $viewer = Craft::$app->getUser()->getIdentity();
        Hiccup::getInstance()->getEditorLinks()->registerJsConfig($this->getView(), $viewer);
        $where = $this->_where($error, $summary, $breakdown);
        $kept = $inbox->getKeptCounts($id);
        $maskedTags = [];

        // Tag values are masked once the figures that read them as stored are worked out.
        if (!$canViewUsers) {
            $where['topPage'] = $where['topPage'] === null ? null : $redaction->tagValue('path', $where['topPage']);
            $masked = $redaction->tagCounts($breakdown);
            $breakdown = $masked['counts'];
            $maskedTags = $masked['masked'];
            $kept['users'] = [];
            $kept['tags'] = $redaction->tagCounts($kept['tags'])['counts'];
        }

        return $this->renderTemplate('hiccup/error', [
            'displayName' => Hiccup::getInstance()->getDisplayName(),
            'site' => $this->_siteParam($this->request->getQueryParam(self::SITE_PARAM), Craft::$app->getSites()->getAllSites()),
            'siteParam' => self::SITE_PARAM,
            'error' => $error,
            'heading' => $heading,
            'exception' => ExceptionHeader::build($error, frames: $inbox->getTraceFrames($id, $pane['occurrence']['id'] ?? null)),
            'sourceChange' => $pane['sourceChanged'],
            'story' => $story,
            'storyGap' => $story['resolvedAt'] !== null && $story['reopenedAt'] !== null ? $this->_gap($story['resolvedAt'], $story['reopenedAt']) : null,
            'timeline' => $error['count'] > 1 ? $inbox->getTimeline($id) : null,
            'recentCounts' => $error['firstSeen']->lessThan($now->subHours(Inbox::ACTIVE_HOURS)) ? $inbox->getRecentCounts($id) : null,
            'where' => $where,
            'blamedVersion' => $inbox->pluginVersion($error['plugin'], $error['lastContext']),
            'blamed' => $this->_blamedNotes($inbox->getAttribution($id)),
            'sourceMix' => $inbox->sourceMixLabel($inbox->getSourceCounts([$id])[$id] ?? []),
            'breakdown' => $breakdown,
            'pane' => $pane,
            'occurrence' => $pane['occurrence'],
            'activity' => $this->_activity($inbox->getActivity($id), [
                self::ACTION_SLACK_ALERT_SENT => $error['slackAlertedAt'],
                self::ACTION_ALERT_SENT => $error['lastAlertedAt'],
            ]),
            'users' => $users,
            'userRows' => $canViewUsers ? $inbox->getUserRowCount($id) : 0,
            'kept' => $kept,
            'maskedTags' => $maskedTags,
            'topUsers' => array_slice($users, 0, self::TOP_USERS),
            'showPlan' => array_filter($users, fn(array $user) => $user['plan'] !== null) !== [],
            'showGroups' => array_filter($users, fn(array $user) => $user['groups'] !== []) !== [],
            'canViewUsers' => $canViewUsers,
            'canManage' => $canManage,
            'showResolveNote' => $canManage && $error['status'] !== Status::RESOLVED && (bool)$this->request->getQueryParam(self::RESOLVE_NOTE_PARAM),
            'resolveNoteParam' => self::RESOLVE_NOTE_PARAM,
            'canCreateIssues' => $issues->isEnabled() && $this->_can(IssuesController::PERMISSION_CREATE_ISSUES),
            'githubRepository' => $settings->githubRepository,
            'githubRepositoryUrl' => (new GitHubIssueTracker())->repositoryUrl(),
            'issueLabels' => $issues->defaultLabels(),
            'issueLimits' => [
                'title' => IssueDraft::MAX_TITLE_LENGTH,
                'body' => IssueDraft::MAX_BODY_LENGTH,
            ],
            'snoozeHours' => Inbox::SNOOZE_HOURS,
            'maxNoteLength' => Inbox::MAX_NOTE_LENGTH,
            'panels' => $this->_definePanels($error),
        ]);
    }

    /**
     * Returns an error's occurrence pane as JSON, for moving between occurrences without a reload.
     *
     * Takes the error ID as the `id` query parameter, plus the same
     * `occurrence` and `occurrences` query parameters as the error's page, and
     * renders the same partial, with the same permissions. Answers
     * `{success, html, position, kept, url, announce}`, where `url` is the page
     * URL for the occurrence shown and `announce` is the text for a live region:
     * the position, followed by the filter's scope line while a filter is on,
     * or the pane's own words when no kept occurrence matches.
     * An ID that is not a positive integer answers 400; an unknown error, or
     * an occurrence of another error, answers 404.
     *
     * @return Response
     * @throws BadRequestHttpException If the request does not accept JSON, or the ID is missing.
     * @throws ForbiddenHttpException If the user may not view the inbox.
     * @throws InvalidConfigException If the inbox service cannot be created.
     * @throws DbException If reading the occurrences fails.
     * @throws LoaderError If the partial cannot be found.
     * @throws RuntimeError If the partial fails while rendering.
     * @throws SyntaxError If the partial cannot be compiled.
     * @throws YiiException If the template mode is invalid.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function actionOccurrence(): Response
    {
        $this->requireAcceptsJson();
        $this->requirePermission(self::PERMISSION_VIEW);

        $param = $this->request->getRequiredQueryParam('id');

        if (!is_string($param) || !ctype_digit($param) || (int)$param < 1) {
            return $this->_respond(false, Craft::t('hiccup', 'Invalid error ID.'));
        }

        $id = (int)$param;
        $inbox = Hiccup::getInstance()->getInbox();
        $error = $inbox->getError($id);

        if ($error === null) {
            return $this->_respond(false, Craft::t('hiccup', 'Error not found.'), status: 404);
        }

        if (!$this->_can(self::PERMISSION_VIEW_USERS)) {
            $error = Hiccup::getInstance()->getPersonalRedaction()->error($error);
        }

        try {
            $pane = $this->_paneVariables($inbox, $error);
        } catch (NotFoundHttpException $e) {
            return $this->_respond(false, $e->getMessage(), status: 404);
        }

        $nav = $pane['nav'];
        $position = $nav['position'] ?? null;
        $kept = $nav['kept'] ?? 0;
        $html = Craft::$app->getView()->renderTemplate('hiccup/_error/occurrence', $pane, View::TEMPLATE_MODE_CP);
        $announce = match (true) {
            $position !== null => Craft::t('hiccup', 'Occurrence {position} of {kept}', ['position' => $position, 'kept' => $kept]),
            ($nav['empty'] ?? null) !== null => $nav['empty'],
            $pane['missingRequested'] => Craft::t('hiccup', 'That occurrence is no longer kept, and neither is any other occurrence of this error. The trace and environment below are the ones stored with its latest occurrence.'),
            default => Craft::t('hiccup', 'Occurrence details are no longer kept.'),
        };
        $scope = ($nav['filter'] ?? 'all') === 'all' ? null : ($nav['scope'] ?? null);

        // The position counts only the filtered occurrences, so the filter's scope is read out with it.
        if ($position !== null && $scope !== null) {
            $announce = Craft::t('hiccup', '{position}. {scope}', ['position' => $announce, 'scope' => $scope]);
        }

        return $this->asJson([
            'success' => true,
            'html' => $html,
            'position' => $position,
            'kept' => $kept,
            'url' => $nav['self'] ?? UrlHelper::cpUrl('hiccup/errors/' . $id),
            'announce' => $announce,
        ]);
    }

    /**
     * Resolves an error, with an optional note.
     *
     * @return Response
     * @throws BadRequestHttpException If the ID is missing.
     * @throws ForbiddenHttpException If the user may not manage errors.
     * @throws MethodNotAllowedHttpException If the request is not a POST.
     * @throws DbException If a write fails.
     * @throws InvalidConfigException If the inbox service cannot be created.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function actionResolve(): Response
    {
        $this->_requireManage();

        $id = $this->_idParam();
        $note = Inbox::normaliseNote((string)$this->request->getBodyParam('note', ''));

        if (mb_strlen($note) > Inbox::MAX_NOTE_LENGTH) {
            return $this->_respond(false, Craft::t('hiccup', 'The note can be at most {max} characters.', ['max' => Inbox::MAX_NOTE_LENGTH]));
        }

        Hiccup::getInstance()->getInbox()->resolve($id, $note === '' ? null : $note);

        return $this->_respond(true, Craft::t('hiccup', 'Error resolved.'));
    }

    /**
     * Moves an error back to unresolved.
     *
     * @return Response
     * @throws BadRequestHttpException If the ID is missing.
     * @throws ForbiddenHttpException If the user may not manage errors.
     * @throws MethodNotAllowedHttpException If the request is not a POST.
     * @throws DbException If a write fails.
     * @throws InvalidConfigException If the inbox service cannot be created.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function actionUnresolve(): Response
    {
        $this->_requireManage();

        Hiccup::getInstance()->getInbox()->unresolve($this->_idParam());

        return $this->_respond(true, Craft::t('hiccup', 'Error marked unresolved.'));
    }

    /**
     * Snoozes an error for 24 hours or 7 days.
     *
     * @return Response
     * @throws BadRequestHttpException If the ID is missing.
     * @throws ForbiddenHttpException If the user may not manage errors.
     * @throws MethodNotAllowedHttpException If the request is not a POST.
     * @throws DbException If a write fails.
     * @throws InvalidConfigException If the inbox service cannot be created.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function actionSnooze(): Response
    {
        $this->_requireManage();

        $id = $this->_idParam();
        $hours = (int)$this->request->getBodyParam('hours');

        if (!in_array($hours, Inbox::SNOOZE_HOURS, true)) {
            return $this->_respond(false, Craft::t('hiccup', 'Errors can be snoozed for 24 hours or 7 days.'));
        }

        Hiccup::getInstance()->getInbox()->snooze($id, $hours);

        return $this->_respond(true, $this->_snoozedMessage($hours, 1));
    }

    /**
     * Deletes an error.
     *
     * @return Response
     * @throws BadRequestHttpException If the ID is missing.
     * @throws ForbiddenHttpException If the user may not manage errors.
     * @throws MethodNotAllowedHttpException If the request is not a POST.
     * @throws DbException If the delete fails.
     * @throws InvalidConfigException If the inbox service cannot be created.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function actionDelete(): Response
    {
        $this->_requireManage();

        Hiccup::getInstance()->getInbox()->delete($this->_idParam());

        return $this->_respond(true, Craft::t('hiccup', 'Error deleted.'), UrlHelper::cpUrl('hiccup'));
    }

    /**
     * Applies a triage action to the ticked errors, or to every error that matches the inbox filter.
     *
     * With `all` set, the inbox's filter params select the errors, quick
     * filters and the site included, and at most `Inbox::BULK_LIMIT` change
     * per request. The search matches what the inbox showed the viewer, so
     * masked text selects nothing for a viewer who may not see affected users.
     *
     * @return Response
     * @throws ForbiddenHttpException If the user may not manage errors.
     * @throws MethodNotAllowedHttpException If the request is not a POST.
     * @throws DbException If a write fails.
     * @throws InvalidConfigException If the inbox service cannot be created.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function actionBulk(): Response
    {
        $this->_requireManage();

        $inbox = Hiccup::getInstance()->getInbox();
        $action = (string)$this->request->getBodyParam('bulkAction', '');
        $hours = $action === 'snooze' ? (int)$this->request->getBodyParam('hours') : null;

        if (!in_array($action, Inbox::BULK_ACTIONS, true)) {
            return $this->_respond(false, Craft::t('hiccup', 'Choose an action.'));
        }

        if ($action === 'snooze' && !in_array($hours, Inbox::SNOOZE_HOURS, true)) {
            return $this->_respond(false, Craft::t('hiccup', 'Errors can be snoozed for 24 hours or 7 days.'));
        }

        $capped = false;

        if ($this->request->getBodyParam('all')) {
            $tab = (string)$this->request->getBodyParam('tab', 'unresolved');
            $tab = in_array($tab, Inbox::TABS, true) ? $tab : 'unresolved';
            $search = mb_substr(trim((string)$this->request->getBodyParam('search', '')), 0, 255);
            $plugin = $this->_pluginParam($this->request->getBodyParam('plugin'));
            $hideBots = (bool)$this->request->getBodyParam('hideBots');
            $where = $this->_whereParam($this->request->getBodyParam('where'));
            $githubIssue = $this->_githubIssueParam($this->request->getBodyParam('githubIssue'));
            $quick = $this->_quickParams(fn(string $name) => $this->request->getBodyParam($name));
            $site = $this->_siteParam($this->request->getBodyParam(self::SITE_PARAM), Craft::$app->getSites()->getAllSites())?->handle;
            $user = $this->_userParam($this->request->getBodyParam(self::USER_PARAM));
            $mask = !$this->_can(self::PERMISSION_VIEW_USERS);
            $matching = $inbox->getMatchingCount($tab, $search, $plugin, $hideBots, $where, $githubIssue, $quick, $site, $user, $mask);
            $changed = $inbox->bulkMatching($action, $tab, $search, $plugin, $hours, $hideBots, $where, $githubIssue, $quick, $site, $user, $mask);
            $capped = $matching > Inbox::BULK_LIMIT;
        } else {
            $ids = array_filter(array_map('intval', (array)$this->request->getBodyParam('ids', [])), fn(int $id) => $id > 0);

            if ($ids === []) {
                return $this->_respond(false, Craft::t('hiccup', 'Select at least one error.'));
            }

            $changed = $inbox->bulk($action, $ids, $hours);
        }

        $message = match ($action) {
            'resolve' => Craft::t('hiccup', '{count, plural, =1{# error resolved.} other{# errors resolved.}}', ['count' => $changed]),
            'unresolve' => Craft::t('hiccup', '{count, plural, =1{# error marked unresolved.} other{# errors marked unresolved.}}', ['count' => $changed]),
            'snooze' => $this->_snoozedMessage((int)$hours, $changed),
            'delete' => Craft::t('hiccup', '{count, plural, =1{# error deleted.} other{# errors deleted.}}', ['count' => $changed]),
        };

        if ($capped) {
            $message .= ' ' . Craft::t('hiccup', 'Only {limit} are changed at a time, so run it again for the rest.', ['limit' => Inbox::BULK_LIMIT]);
        }

        return $this->_respond(true, $message, null, ['changed' => $changed, 'capped' => $capped]);
    }

    // =========================================================================
    // Private Methods
    // =========================================================================

    /**
     * Builds the variables for the occurrence pane partial, shared by the error's page and the JSON action.
     *
     * Each frame gains `changedAfter`: how long after the occurrence its file
     * was last changed, or null when it has not changed since. Without a kept
     * occurrence, the error's last occurrence time stands in. Each frame also
     * gains its highlighted code, from `Inbox::highlightFrames()`. `unmatched`
     * is set when a filter matches no kept occurrence; there are no frames
     * and no environment then. `sourceChanged` says whether the code at the
     * error's location may have changed since the occurrence shown, by
     * `Inbox::getSourceChange()` read against that occurrence's time and
     * recorded plugin versions, and `versionChange` is the plugin version
     * change behind it, if any, for the trace. `occurrenceException` is the
     * occurrence's own message laid out as the exception panel lays out the error's, from
     * `ExceptionHeader::build()`, when it has one and it differs from the
     * error's latest message, and null otherwise. For a viewer who may not
     * view affected users, the occurrence is masked with
     * `PersonalRedaction::occurrence()`, and the error is expected masked.
     *
     * @param Inbox $inbox The inbox service.
     * @param array<string, mixed> $error The error, from `Inbox::getError()`.
     * @return array<string, mixed>
     * @throws NotFoundHttpException If the `occurrence` parameter names an occurrence of another error, or is not an ID.
     * @throws InvalidConfigException If the alerts service cannot be created.
     * @throws DbException If reading the occurrences fails.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _paneVariables(Inbox $inbox, array $error): array
    {
        $errorId = (int)$error['id'];
        $canViewRequest = $this->_can(self::PERMISSION_VIEW_REQUEST);
        $canViewUsers = $this->_can(self::PERMISSION_VIEW_USERS);
        $selection = $this->_selectOccurrence($inbox, $errorId, (int)$error['count'], $canViewRequest, $canViewUsers);
        $occurrence = $selection['occurrence'];

        if ($occurrence !== null && !$canViewUsers) {
            $occurrence = Hiccup::getInstance()->getPersonalRedaction()->occurrence($occurrence);
        }

        // A filter that matches no kept occurrence shows no trace or environment, since the error's latest belongs to another occurrence.
        $unmatched = ($selection['nav']['empty'] ?? null) !== null;
        $occurredAt = $occurrence !== null ? $occurrence['occurredAt'] : $error['lastSeen'];
        $context = $occurrence !== null ? $occurrence['context'] : ($unmatched ? null : $error['lastContext']);
        $frames = match (true) {
            $occurrence !== null => $occurrence['frames'],
            $unmatched => [],
            default => $inbox->getFrames($errorId),
        };

        foreach ($frames as $i => $frame) {
            $changed = $frame['modifiedAt'] instanceof CarbonImmutable && $occurredAt instanceof CarbonImmutable && $frame['modifiedAt'] > $occurredAt;
            $frames[$i]['changedAfter'] = $changed ? $this->_gap($occurredAt, $frame['modifiedAt']) : null;
        }

        $sourceChange = $inbox->getSourceChange([
            'file' => $error['file'],
            'lastSeen' => $occurredAt,
            'lastContext' => $occurrence !== null ? $occurrence['context'] : $error['lastContext'],
        ]);

        return [
            'nav' => $selection['nav'],
            'missingRequested' => $selection['missingRequested'],
            'unmatched' => $unmatched,
            'occurrence' => $occurrence,
            'user' => $canViewUsers && $occurrence !== null ? $this->_occurrenceUser($occurrence['userId']) : null,
            'area' => $occurrence !== null ? $this->_occurrenceArea($occurrence) : null,
            'errorId' => $errorId,
            'errorCount' => (int)$error['count'],
            'occurrenceException' => $occurrence !== null && trim((string)$occurrence['message']) !== '' && $occurrence['message'] !== $error['message'] ? ExceptionHeader::build([
                'class' => $error['class'],
                'message' => $occurrence['message'],
                'file' => $error['file'],
                'line' => $error['line'],
                'lastContext' => $occurrence['context'],
            ], forOccurrence: true) : null,
            'errorSource' => $error['source'],
            'frameGroups' => $inbox->groupFrames($inbox->highlightFrames($frames)),
            'sourceChanged' => $sourceChange !== null,
            'versionChange' => $unmatched ? null : ($sourceChange['version'] ?? null),
            'occurredAt' => $occurredAt,
            'context' => $context,
            'environment' => $error['environment'],
            'canViewRequest' => $canViewRequest,
            'summaries' => $this->_summaries($canViewRequest && $occurrence !== null ? $occurrence['request'] : null, $context, $error['environment']),
        ];
    }

    /**
     * Returns the summaries the occurrence pane's request and environment rows show beside their titles.
     *
     * The request summaries are empty without a request, which is how a
     * viewer without the view-request permission gets the pane.
     *
     * @param array<string, mixed>|null $request The occurrence's stored request, or null.
     * @param array<string, mixed>|null $context The recorded environment.
     * @param string|null $environment The error's environment name.
     * @return array{target: string, headers: string[], body: string[], uploads: string[], environment: string[]}
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _summaries(?array $request, ?array $context, ?string $environment): array
    {
        $headers = is_array($request['headers'] ?? null) ? $request['headers'] : [];

        return [
            'target' => RequestSummary::target(is_string($request['url'] ?? null) ? $request['url'] : null),
            'headers' => $request === null ? [] : RequestSummary::headers($headers, is_string($request['userAgent'] ?? null) ? $request['userAgent'] : null),
            'body' => $request === null ? [] : RequestSummary::body($request),
            'uploads' => RequestSummary::uploads(is_array($request['files'] ?? null) ? $request['files'] : []),
            'environment' => RequestSummary::environment($context, $environment),
        ];
    }

    /**
     * Picks the occurrence an error's page shows and builds the navigation through the filtered list.
     *
     * With no `occurrence` parameter the newest occurrence in the filter is
     * shown. An occurrence that exists but falls outside the filter is still
     * shown, with the filter dropped so stepping works. A requested occurrence
     * that is no longer kept, such as one trimmed after an alert linked to it,
     * gives way to the newest, with `missingRequested` set. When the filter
     * then matches nothing kept, it is dropped, unless its all-time count says
     * occurrences matched once: the pane then says their details are no
     * longer kept. `missingRequested` sits outside `nav` because it still
     * applies when every occurrence was trimmed. `nav` is null when the error
     * has no stored occurrences.
     *
     * An error that has happened once is `only`: its one occurrence takes no
     * filter, so a filter in the URL is dropped. `chip` names the filter in
     * use and `scope` says how many occurrences it covers; each is null when
     * there is nothing to say. `empty` is what the pane says when the filter
     * matches no kept occurrence, and null otherwise; `scope` is null then,
     * so the pane states it once. `link` is the absolute URL of the
     * occurrence shown, with the filter.
     *
     * @param Inbox $inbox The inbox service.
     * @param int $errorId The error ID.
     * @param int $errorCount How many times the error has happened.
     * @param bool $withRequest Whether the occurrence's request may be read.
     * @param bool $withUsers Whether occurrences may be filtered by user.
     * @return array{occurrence: ?array<string, mixed>, nav: ?array<string, mixed>, missingRequested: bool}
     * @throws NotFoundHttpException If the `occurrence` parameter is not an ID, or names an occurrence of another error.
     * @throws InvalidConfigException If the alerts service cannot be created.
     * @throws DbException If reading the occurrences fails.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _selectOccurrence(Inbox $inbox, int $errorId, int $errorCount, bool $withRequest, bool $withUsers): array
    {
        $param = $this->request->getQueryParam(self::OCCURRENCE_PARAM);
        $requestedId = null;

        if ($param !== null) {
            if (!is_string($param) || !ctype_digit($param)) {
                throw new NotFoundHttpException(Craft::t('hiccup', 'Occurrence not found.'));
            }

            $requestedId = (int)$param;
        }

        $occurrence = null;
        $missing = false;

        if ($requestedId !== null) {
            $occurrence = $inbox->getOccurrence($errorId, $requestedId, $withRequest);

            if ($occurrence === null) {
                if ($inbox->getOccurrenceErrorId($requestedId) !== null) {
                    throw new NotFoundHttpException(Craft::t('hiccup', 'Occurrence not found.'));
                }

                $missing = true;
            }
        }

        $all = $inbox->getOccurrences($errorId, []);

        if ($all === []) {
            return ['occurrence' => null, 'nav' => null, 'missingRequested' => $missing];
        }

        $only = $errorCount <= 1 && count($all) === 1;
        $filter = $only ? 'all' : $this->_occurrenceFilterParam($withUsers);
        $list = $filter === 'all' ? $all : $inbox->getOccurrences($errorId, $this->_occurrenceFilter($filter));
        $ids = array_column($list, 'id');

        if ($occurrence !== null && !in_array($occurrence['id'], $ids, true)) {
            $filter = 'all';
            $ids = array_column($all, 'id');
        }

        $filterTotal = $ids === [] ? $inbox->getFilterTotal($errorId, $this->_occurrenceFilter($filter)) : null;

        if ($missing && $ids === [] && ($filterTotal === null || $filterTotal < 1)) {
            $filter = 'all';
            $ids = array_column($all, 'id');
        }

        if ($occurrence === null && $ids !== []) {
            $occurrence = $inbox->getOccurrence($errorId, $ids[0], $withRequest);
        }

        $index = $occurrence === null ? false : array_search($occurrence['id'], $ids, true);
        $last = count($ids) - 1;
        $url = fn(?int $occurrenceId, string $filter) => UrlHelper::cpUrl('hiccup/errors/' . $errorId, array_filter([
            self::OCCURRENCE_PARAM => $occurrenceId,
            self::OCCURRENCE_FILTER_PARAM => $filter === 'all' ? null : $filter,
        ]));
        $filterParts = $this->_occurrenceFilter($filter);
        $filterName = $this->_filterName($filterParts);
        $empty = $ids === [] ? $this->_emptyFilterText($filterTotal) : null;

        return [
            'occurrence' => $occurrence,
            'missingRequested' => $missing,
            'nav' => [
                'only' => $only,
                'kept' => count($ids),
                'allKept' => count($all),
                'position' => $index === false ? null : $index + 1,
                // The list is newest first, so position 1 is the newest occurrence.
                'newest' => $index === false || $index === 0 ? null : $url($ids[0], $filter),
                'newer' => $index === false || $index === 0 ? null : $url($ids[$index - 1], $filter),
                'older' => $index === false || $index === $last ? null : $url($ids[$index + 1], $filter),
                'oldest' => $index === false || $index === $last ? null : $url($ids[$last], $filter),
                'self' => $url($occurrence === null ? null : $occurrence['id'], $filter),
                'clear' => $url(null, 'all'),
                'filter' => $filter,
                'filterParam' => self::OCCURRENCE_FILTER_PARAM,
                'filterSelect' => in_array($filter, ['signed-in', 'anonymous', 'people', 'bots'], true) ? $filter : 'all',
                'filterUrls' => array_combine(self::SHOW_FILTERS, array_map(fn(string $show) => $url(null, $show), self::SHOW_FILTERS)),
                'chip' => $this->_filterChip($filterParts, $filterName),
                'empty' => $empty,
                'scope' => $only || $empty !== null ? null : $this->_scope($inbox, $errorId, $errorCount, $filterParts, $filterName, count($ids), count($all)),
                'link' => $occurrence === null ? null : Hiccup::getInstance()->getAlerts()->absolutise($url($occurrence['id'], $filter)),
            ],
        ];
    }

    /**
     * Returns the line under the occurrence pane heading that says what the occurrences shown cover, or null when it would say nothing.
     *
     * With a filter it reads "Showing 25 of 40 occurrences, on /shop": the
     * all-time count for the filter out of the error's count, as the Where and
     * who rows give them, and how many of those are kept when not all are.
     * When the filter has no all-time count, the kept occurrences stand in.
     * Without a filter it speaks only when older occurrences were let go.
     *
     * @param Inbox $inbox The inbox service.
     * @param int $errorId The error ID.
     * @param int $errorCount How many times the error has happened.
     * @param array{who?: string, userId?: int, tag?: array{0: string, 1: string}} $filter A filter from `_occurrenceFilter()`.
     * @param string $name The filter's name, from `_filterName()`.
     * @param int $kept How many kept occurrences the filter matches.
     * @param int $allKept How many occurrences are kept.
     * @return string|null
     * @throws DbException If reading the filter's total fails.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _scope(Inbox $inbox, int $errorId, int $errorCount, array $filter, string $name, int $kept, int $allKept): ?string
    {
        if ($filter === []) {
            return $allKept < $errorCount
                ? Craft::t('hiccup', 'The newest {kept, number} of {total, number} occurrences are kept.', ['kept' => $allKept, 'total' => $errorCount])
                : null;
        }

        $label = $this->_filterLabel($filter, $name);
        $filterTotal = $inbox->getFilterTotal($errorId, $filter);

        if ($filterTotal === null || $filterTotal < $kept) {
            return Craft::t('hiccup', 'Showing {shown, number} of the {total, number} kept occurrences, {filter}', ['shown' => $kept, 'total' => $allKept, 'filter' => $label]);
        }

        $scope = Craft::t('hiccup', 'Showing {shown, number} of {total, number} occurrences, {filter}', [
            'shown' => $filterTotal,
            'total' => max($errorCount, $filterTotal),
            'filter' => $label,
        ]);

        if ($kept >= $filterTotal) {
            return $scope;
        }

        return Craft::t('hiccup', '{scope}. {kept, plural, =0{None of them is kept.} =1{The newest is kept.} other{The newest # are kept.}}', ['scope' => $scope, 'kept' => $kept]);
    }

    /**
     * Returns what the occurrence pane says when a filter matches no kept occurrence.
     *
     * When the filter's all-time count says some occurrences match, they were
     * all let go, so the pane says so rather than that nothing matches.
     *
     * @param int|null $total The filter's all-time count, from `Inbox::getFilterTotal()`, or null when no counter covers it.
     * @return string
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _emptyFilterText(?int $total): string
    {
        if ($total === null || $total < 1) {
            return Craft::t('hiccup', 'No occurrences match this filter.');
        }

        return Craft::t('hiccup', '{count, plural, =1{# occurrence matches. Its details are no longer kept.} other{# occurrences match. Their details are no longer kept.}}', ['count' => $total]);
    }

    /**
     * Returns the words on the chip that shows and clears the occurrence filter, such as "On /shop" or "Bots", or null without a filter.
     *
     * @param array{who?: string, userId?: int, tag?: array{0: string, 1: string}} $filter A filter from `_occurrenceFilter()`.
     * @param string $name The filter's name, from `_filterName()`.
     * @return string|null
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _filterChip(array $filter, string $name): ?string
    {
        if (isset($filter['tag'])) {
            return Craft::t('hiccup', 'On {value}', ['value' => $name]);
        }

        if (isset($filter['userId'])) {
            return Craft::t('hiccup', 'Signed in as {name}', ['name' => $name]);
        }

        return match ($filter['who'] ?? null) {
            'signed-in' => Craft::t('hiccup', 'Signed in'),
            'anonymous' => Craft::t('hiccup', 'Anonymous'),
            'people' => Craft::t('hiccup', 'People'),
            'bots' => Craft::t('hiccup', 'Bots'),
            default => null,
        };
    }

    /**
     * Returns the occurrence filter from the query string, in its canonical form.
     *
     * The grammar is `all`, `signed-in`, `anonymous`, `people`, `bots`,
     * `user:<id>`, `tag:<key>=<value>` and `path:/…`. A tag splits on the
     * first `=`, so the value may hold more. `path:/x` reads as `tag:path=/x`,
     * cut to the tag value length as the stored tag is. An empty tag value is
     * a value of its own, since capture keeps it. A tag value longer than
     * `Occurrence::MAX_TAG_VALUE_LENGTH`, or the `(other)` bucket, reads as
     * `all`, as does a user filter without `$withUsers` and anything else.
     * Without `$withUsers`, so does a tag filter that
     * `PersonalRedaction::allowsTagFilter()` refuses, since its result would
     * say whether personal information the viewer cannot see was recorded.
     *
     * @param bool $withUsers Whether a user filter, and a tag filter on personal information, is allowed.
     * @return string
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _occurrenceFilterParam(bool $withUsers): string
    {
        $value = $this->request->getQueryParam(self::OCCURRENCE_FILTER_PARAM);

        if (!is_string($value)) {
            return 'all';
        }

        if (in_array($value, ['all', 'signed-in', 'anonymous', 'people', 'bots'], true)) {
            return $value;
        }

        if (str_starts_with($value, 'user:')) {
            $id = substr($value, 5);

            return $withUsers && ctype_digit($id) && (int)$id > 0 ? 'user:' . (int)$id : 'all';
        }

        if (str_starts_with($value, 'path:/')) {
            $value = 'tag:path=' . mb_substr(substr($value, 5), 0, Occurrence::MAX_TAG_VALUE_LENGTH);
        }

        if (!str_starts_with($value, 'tag:') || !str_contains($value, '=')) {
            return 'all';
        }

        [$key, $tagValue] = $this->_splitTag(substr($value, 4));

        if ($key === '' || mb_strlen($key) > Occurrence::MAX_TAG_VALUE_LENGTH) {
            return 'all';
        }

        if ($tagValue === Occurrence::OTHER_TAG_VALUE || mb_strlen($tagValue) > Occurrence::MAX_TAG_VALUE_LENGTH) {
            return 'all';
        }

        if (!$withUsers && !Hiccup::getInstance()->getPersonalRedaction()->allowsTagFilter($key, $tagValue)) {
            return 'all';
        }

        return 'tag:' . $key . '=' . $tagValue;
    }

    /**
     * Turns an occurrence filter value into the filter `Inbox::getOccurrences()` takes.
     *
     * @param string $value A value from `_occurrenceFilterParam()`.
     * @return array{who?: string, userId?: int, tag?: array{0: string, 1: string}}
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _occurrenceFilter(string $value): array
    {
        return match (true) {
            in_array($value, ['signed-in', 'anonymous', 'people', 'bots'], true) => ['who' => $value],
            str_starts_with($value, 'user:') => ['userId' => (int)substr($value, 5)],
            str_starts_with($value, 'tag:') => ['tag' => $this->_splitTag(substr($value, 4))],
            default => [],
        };
    }

    /**
     * Splits `<key>=<value>` on the first `=`.
     *
     * @param string $pair The pair.
     * @return array{0: string, 1: string}
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _splitTag(string $pair): array
    {
        $at = strpos($pair, '=');

        return $at === false ? [$pair, ''] : [substr($pair, 0, $at), substr($pair, $at + 1)];
    }

    /**
     * Returns the words that finish the occurrence pane's scope line for a filter, such as "on /shop" or "from people", or an empty string for no filter.
     *
     * @param array{who?: string, userId?: int, tag?: array{0: string, 1: string}} $filter A filter from `_occurrenceFilter()`.
     * @param string $name The filter's name, from `_filterName()`.
     * @return string
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _filterLabel(array $filter, string $name): string
    {
        if (isset($filter['tag'])) {
            return Craft::t('hiccup', 'on {value}', ['value' => $name]);
        }

        if (isset($filter['userId'])) {
            return Craft::t('hiccup', 'from {value}', ['value' => $name]);
        }

        return match ($filter['who'] ?? null) {
            'people' => Craft::t('hiccup', 'from people'),
            'bots' => Craft::t('hiccup', 'from bots'),
            'signed-in' => Craft::t('hiccup', 'from signed-in users'),
            'anonymous' => Craft::t('hiccup', 'from anonymous web visitors'),
            default => '',
        };
    }

    /**
     * Returns the value a user or tag filter picks, for its filter chip and scope line: the user's name or the tag value.
     *
     * An empty tag value is named "(empty)", as the Where and who row shows it.
     *
     * @param array{who?: string, userId?: int, tag?: array{0: string, 1: string}} $filter A filter from `_occurrenceFilter()`.
     * @return string An empty string for any other filter.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _filterName(array $filter): string
    {
        if (isset($filter['tag'])) {
            return $filter['tag'][1] === '' ? Craft::t('hiccup', '(empty)') : $filter['tag'][1];
        }

        if (!isset($filter['userId'])) {
            return '';
        }

        $user = User::find()->id($filter['userId'])->status(null)->one();

        if (!$user instanceof User) {
            return Craft::t('hiccup', 'Deleted user #{id}', ['id' => $filter['userId']]);
        }

        return $user->getFullName() ?? $user->getFriendlyName() ?? (string)$user->username;
    }

    /**
     * Returns whether a web occurrence happened on the front end or in the control panel.
     *
     * Read from the request type stored with the occurrence. An action
     * request counts as the control panel when its path sits under the
     * control panel trigger.
     *
     * @param array<string, mixed> $occurrence The occurrence, from `Inbox::getOccurrence()`.
     * @return string|null `EnvironmentContext::AREA_SITE`, `EnvironmentContext::AREA_CP`, or null when it cannot be told.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _occurrenceArea(array $occurrence): ?string
    {
        if ($occurrence['source'] !== Source::WEB) {
            return null;
        }

        $type = $occurrence['context']['requestType'] ?? null;

        if ($type === 'action') {
            $trigger = '/' . trim((string)Craft::$app->getConfig()->getGeneral()->cpTrigger, '/');
            $path = (string)($occurrence['path'] ?? '');

            return $trigger !== '/' && ($path === $trigger || str_starts_with($path, $trigger . '/'))
                ? EnvironmentContext::AREA_CP
                : EnvironmentContext::AREA_SITE;
        }

        return match ($type) {
            'cp' => EnvironmentContext::AREA_CP,
            'site' => EnvironmentContext::AREA_SITE,
            default => null,
        };
    }

    /**
     * Returns the name and edit URL of an occurrence's user, or null for an anonymous occurrence.
     *
     * A user who no longer exists gets `deleted` set and null `name`, `email`
     * and `cpEditUrl`, as in `Inbox::getUsers()`, so the occurrence and the
     * affected users table name them the same way.
     *
     * @param int|null $userId The occurrence's user ID.
     * @return array{deleted: bool, name: ?string, email: ?string, cpEditUrl: ?string}|null
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _occurrenceUser(?int $userId): ?array
    {
        if ($userId === null) {
            return null;
        }

        $user = User::find()->id($userId)->status(null)->one();

        if (!$user instanceof User) {
            return ['deleted' => true, 'name' => null, 'email' => null, 'cpEditUrl' => null];
        }

        return [
            'deleted' => false,
            'name' => $user->getFriendlyName() ?? (string)$user->username,
            'email' => (string)$user->email,
            'cpEditUrl' => $user->getCpEditUrl(),
        ];
    }

    /**
     * Returns the muted line under an inbox row's heading, in parts so the row can show the short form and keep the whole one.
     *
     * The line shows `{short class} · {owner} · {file name}:{line}`, where
     * the owner is the plugin or module the error is raised in, or Site
     * code, and the file is the frame that owner names, from
     * `Inbox::getRaisedAt()`. When no frame is in that code, the file is the
     * trace's throw site, as `thrown at {file name}:{line}`, so a vendor file
     * never reads as the owner's own. A template reads
     * `in template {name}:{line}` with its whole name, whose folder (`dir`)
     * can give way first. A PHP file shows only its name; `text` is the
     * whole line, `{short class} · Raised in {owner} · {path}:{line}`, with
     * the path from the project root, for the line's tooltip. Backslashes in
     * the file are read as folder separators, so a path recorded on Windows
     * splits the same way. A log error, or a trace with no file, has no
     * file: `Log category {category} · {owner}`.
     *
     * @param array<string, mixed> $error The row, with its `pluginLabel`.
     * @param array{file: string, line: int, thrown: bool}|null $raisedAt The frame from `Inbox::getRaisedAt()`, or null when the trace has no file.
     * @return array{class: string, owner: string, thrown: ?string, dir: ?string, base: ?string, text: string} `dir` is set for a template only; `text` is the whole line.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _rowLine(array $error, ?array $raisedAt): array
    {
        $stored = (string)$error['class'];
        $isLog = str_starts_with($stored, MessageSummary::LOG_CLASS_PREFIX);
        $name = Redactor::className($stored);
        $class = $isLog
            ? Craft::t('hiccup', 'Log category {category}', ['category' => substr($stored, strlen(MessageSummary::LOG_CLASS_PREFIX))])
            : substr($name, (int)strrpos('\\' . $name, '\\'));
        $owner = $error['plugin'] !== null ? (string)$error['pluginLabel'] : Craft::t('hiccup', 'Site code');
        $lead = Craft::t('hiccup', 'Raised in {plugin}', ['plugin' => $owner]);
        $line = ['class' => $class, 'owner' => $owner, 'thrown' => null, 'dir' => null, 'base' => null, 'text' => $class . ' · ' . $lead];

        if ($isLog || $raisedAt === null) {
            return $line;
        }

        $file = str_replace('\\', '/', $raisedAt['file']);
        $isTemplate = str_starts_with($file, 'templates:');

        if ($isTemplate) {
            $file = substr($file, strlen('templates:'));
        }

        $slash = strrpos($file, '/');
        $line['dir'] = $isTemplate && $slash !== false ? substr($file, 0, $slash + 1) : null;
        $line['base'] = substr($file, $slash !== false ? $slash + 1 : 0) . ':' . $raisedAt['line'];
        $line['thrown'] = match (true) {
            $isTemplate => Craft::t('hiccup', 'in template'),
            $raisedAt['thrown'] => Craft::t('hiccup', 'thrown at'),
            default => null,
        };
        $line['text'] .= ' · ' . ($line['thrown'] !== null ? $line['thrown'] . ' ' : '') . $file . ':' . $raisedAt['line'];

        return $line;
    }

    /**
     * Returns the notes under the error page's "Raised in": how the plugin was decided, and who else was blamed.
     *
     * `basis` says where the plugin's code sits in the latest occurrence, in
     * plain words; it never says the plugin caused the error. `also` is
     * "Also attributed to {list}", each item "{name} in {n} of {total}
     * occurrences", or null when every occurrence named the same code.
     *
     * @param array{basis: ?string, others: list<array{plugin: ?string, label: string, count: int}>, total: int} $attribution From `Inbox::getAttribution()`.
     * @return array{basis: ?string, also: ?string}
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _blamedNotes(array $attribution): array
    {
        $basis = match ($attribution['basis']) {
            TagKeys::BASIS_THROWN => Craft::t('hiccup', 'Thrown in its code'),
            TagKeys::BASIS_FRAME => Craft::t('hiccup', 'Called from its code'),
            TagKeys::BASIS_TEMPLATE => Craft::t('hiccup', 'In one of its templates'),
            TagKeys::BASIS_PREVIOUS => Craft::t('hiccup', 'An earlier exception was thrown in its code'),
            TagKeys::BASIS_REPORTED => Craft::t('hiccup', 'Reported by it'),
            TagKeys::BASIS_LOG => Craft::t('hiccup', 'From its log category'),
            default => null,
        };

        if ($attribution['others'] === []) {
            return ['basis' => $basis, 'also' => null];
        }

        $items = array_map(fn(array $other) => Craft::t('hiccup', '{name} in {count, number} of {total, plural, =1{# occurrence} other{# occurrences}}', [
            'name' => $other['label'],
            'count' => $other['count'],
            'total' => $attribution['total'],
        ]), $attribution['others']);

        return ['basis' => $basis, 'also' => Craft::t('hiccup', 'Also attributed to {list}', ['list' => implode(', ', $items)])];
    }

    /**
     * Returns what an inbox row's Impact cell says.
     *
     * `lead` is "n signed-in users" (unique users, over the error's life)
     * for an error that hit signed-in users, "No signed-in users" for any
     * other web error, and the source for the rest, or the mix of sources
     * when it was caught in more than one. `mix` follows it for web errors:
     * a part for people (signed in or likely human), one for bots and one
     * for occurrences that were not classified, each left out at zero, so
     * the parts add up to the web occurrences. They read as one phrase that
     * the last part's `noun` ends: "32 human · 9 bot · 4 not classified
     * occurrences", so no count reads as a head count. The bots part is
     * "possible bot" when every bot verdict was a possible bot; otherwise
     * its `note` gives how many were possible bots, if any. Screen readers
     * hear every part with its own noun; the note is also the part's tooltip.
     *
     * @param array<string, mixed> $error The row, with its `visitors` mix.
     * @param string|null $sourceMix The mix of sources, from `Inbox::sourceMixLabel()`, or null for one source.
     * @return array{lead: string, users: bool, mix: list<array{kind: string, count: int, noun: string, label: string, note: ?string}>}
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _impact(array $error, ?string $sourceMix): array
    {
        if ($error['source'] !== Source::WEB) {
            $lead = $sourceMix ?? match ($error['source']) {
                Source::CONSOLE => Craft::t('hiccup', 'Console command'),
                Source::QUEUE => Craft::t('hiccup', 'Queue job'),
                Source::LOG => Craft::t('hiccup', 'Log message'),
                default => (string)$error['source'],
            };

            return ['lead' => $lead, 'users' => false, 'mix' => []];
        }

        $users = (int)$error['userCount'];
        $possibleBots = (int)($error['visitors'][Visitor::POSSIBLE_BOT] ?? 0);
        $onlyPossible = $possibleBots > 0 && (int)($error['visitors'][Visitor::BOT] ?? 0) === 0;
        $mix = [];

        foreach (['people', 'bots', 'unclassified'] as $kind) {
            $count = (int)($error['visitors'][$kind] ?? 0);

            if ($count === 0) {
                continue;
            }

            $mix[] = [
                'kind' => $kind,
                'count' => $count,
                'noun' => Craft::t('hiccup', '{count, plural, =1{occurrence} other{occurrences}}', ['count' => $count]),
                'label' => match (true) {
                    $kind === 'people' => Craft::t('hiccup', 'human'),
                    $kind === 'bots' && $onlyPossible => Craft::t('hiccup', 'possible bot'),
                    $kind === 'bots' => Craft::t('hiccup', 'bot'),
                    default => Craft::t('hiccup', 'not classified'),
                },
                'note' => match (true) {
                    $kind === 'people' => Craft::t('hiccup', 'signed in or likely human'),
                    $kind === 'bots' && !$onlyPossible && $possibleBots > 0 => Craft::t('hiccup', '{count, number} of them from possible bots', ['count' => $possibleBots]),
                    $kind === 'unclassified' => Craft::t('hiccup', 'no visitor type recorded'),
                    default => null,
                },
            ];
        }

        if ($users > 0) {
            return ['lead' => Craft::t('hiccup', '{count, plural, =1{# signed-in user} other{# signed-in users}}', ['count' => $users]), 'users' => true, 'mix' => $mix];
        }

        return ['lead' => Craft::t('hiccup', 'No signed-in users'), 'users' => false, 'mix' => $mix];
    }

    /**
     * Lays out an inbox row's trend strip: one bar per UTC day, scaled to the row's busiest day.
     *
     * A day with occurrences is at least 2px tall so it never reads as empty;
     * an empty day is a 1px baseline. `label` names the strip for screen
     * readers: the days, the busiest day and its count, and the total. On a
     * tie the latest busiest day is named.
     *
     * @param list<array{day: CarbonImmutable, count: int}> $days The row's `trend`, from `Inbox::getPage()`, oldest first.
     * @return array{width: int, height: int, label: string, bars: list<array{x: int, y: float, width: int, height: float, empty: bool}>}
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _trend(array $days): array
    {
        $counts = array_column($days, 'count');
        $peak = $counts === [] ? 0 : max($counts);
        $bars = [];

        foreach ($counts as $i => $count) {
            $height = $count === 0 ? 1.0 : max(2.0, round($count / $peak * self::TREND_HEIGHT, 1));
            $bars[] = [
                'x' => $i * (self::TREND_BAR_WIDTH + self::TREND_BAR_GAP),
                'y' => self::TREND_HEIGHT - $height,
                'width' => self::TREND_BAR_WIDTH,
                'height' => $height,
                'empty' => $count === 0,
            ];
        }

        $label = Craft::t('hiccup', '{days, number} days, no occurrences', ['days' => count($days)]);

        if ($peak > 0) {
            $label = Craft::t('hiccup', '{days, number} days, peak {peak, number} on {day}, {total, number} in total', [
                'days' => count($days),
                'peak' => $peak,
                'day' => TimeLabel::compactDay($days[max(array_keys($counts, $peak, true))]['day'], 'UTC'),
                'total' => array_sum($counts),
            ]);
        }

        return [
            'width' => max(0, count($days) * (self::TREND_BAR_WIDTH + self::TREND_BAR_GAP) - self::TREND_BAR_GAP),
            'height' => self::TREND_HEIGHT,
            'label' => $label,
            'bars' => $bars,
        ];
    }

    /**
     * Adds the last alert on each channel to an error's activity, newest first.
     *
     * Only the time of each channel's last alert is stored, so at most one
     * entry per channel is added. On a tie an alert sorts as the newer entry,
     * since an alert always follows the occurrence that raised it, and the
     * later-listed channel sorts above the earlier one.
     *
     * @param array<int, array<string, mixed>> $activity The activity, from `Inbox::getActivity()`.
     * @param array<string, CarbonImmutable|null> $alerts When each channel's last alert was sent, or null for none, by activity action, in the order a run sends them.
     * @return array<int, array<string, mixed>>
     *
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _activity(array $activity, array $alerts): array
    {
        $alerts = array_filter($alerts, fn(?CarbonImmutable $date) => $date !== null);

        if ($alerts === []) {
            return $activity;
        }

        foreach ($alerts as $action => $date) {
            array_unshift($activity, [
                'action' => $action,
                'userId' => null,
                'userName' => null,
                'note' => null,
                'detail' => null,
                'date' => $date,
            ]);
        }

        usort($activity, fn(array $a, array $b) => $b['date'] <=> $a['date']);

        return $activity;
    }

    /**
     * Returns the time between two moments in its largest whole unit, such as "3 days".
     *
     * @param CarbonImmutable $from The earlier moment.
     * @param CarbonImmutable $to The later moment.
     * @return string
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _gap(CarbonImmutable $from, CarbonImmutable $to): string
    {
        $seconds = max(0, $to->getTimestamp() - $from->getTimestamp());

        return match (true) {
            $seconds >= 86400 => Craft::t('hiccup', '{count, plural, =1{# day} other{# days}}', ['count' => intdiv($seconds, 86400)]),
            $seconds >= 3600 => Craft::t('hiccup', '{count, plural, =1{# hour} other{# hours}}', ['count' => intdiv($seconds, 3600)]),
            $seconds >= 60 => Craft::t('hiccup', '{count, plural, =1{# minute} other{# minutes}}', ['count' => intdiv($seconds, 60)]),
            default => Craft::t('hiccup', 'less than a minute'),
        };
    }

    /**
     * Returns the figures for the Where cell of an error's impact pane.
     *
     * `pages` and `capped` come from the summary, `sites` counts the distinct
     * site tag values, `sitesCapped` is true when an `(other)` site value
     * stands for more sites, and `topShare` is the top page's share of all
     * occurrences in whole percent, or null when no page was recorded.
     *
     * @param array<string, mixed> $error The error, from `Inbox::getError()`.
     * @param array<string, mixed> $summary The summary, from `Inbox::getSummary()`.
     * @param array<string, array<string, int>> $breakdown The breakdown, from `Inbox::getBreakdown()`.
     * @return array{pages: int, capped: bool, sites: int, sitesCapped: bool, topPage: ?string, topShare: ?int}
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _where(array $error, array $summary, array $breakdown): array
    {
        $total = (int)$error['count'];
        $topPage = $summary['urls']['top'] ?? null;
        $topCount = $topPage === null ? 0 : ($breakdown['path'][$topPage] ?? 0);
        $share = $total > 0 ? (int)round($topCount * 100 / $total) : 0;

        return [
            'pages' => (int)($summary['urls']['count'] ?? 0),
            'capped' => (bool)($summary['urls']['capped'] ?? false),
            'sites' => count(array_diff(array_map('strval', array_keys($breakdown['site'] ?? [])), [Occurrence::OTHER_TAG_VALUE])),
            'sitesCapped' => isset($breakdown['site'][Occurrence::OTHER_TAG_VALUE]),
            'topPage' => $topPage,
            'topShare' => $topCount > 0 ? $share : null,
        ];
    }

    /**
     * Requires a POST request from a user who may manage errors.
     *
     * @return void
     * @throws ForbiddenHttpException If the user may not manage errors.
     * @throws MethodNotAllowedHttpException If the request is not a POST.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _requireManage(): void
    {
        $this->requirePostRequest();
        $this->requirePermission(self::PERMISSION_VIEW);
        $this->requirePermission(self::PERMISSION_MANAGE);
    }

    /**
     * Returns whether the current user holds a permission.
     *
     * @param string $permission The permission name.
     * @return bool
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _can(string $permission): bool
    {
        return Craft::$app->getUser()->checkPermission($permission);
    }

    /**
     * Returns the posted error ID.
     *
     * @return int
     * @throws BadRequestHttpException If it is missing or not a positive integer.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _idParam(): int
    {
        $id = (int)$this->request->getRequiredBodyParam('id');

        if ($id < 1) {
            throw new BadRequestHttpException('Invalid error ID.');
        }

        return $id;
    }

    /**
     * Normalises a plugin filter param.
     *
     * @param mixed $value The raw param.
     * @return string|null
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _pluginParam(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : mb_substr($value, 0, 100);
    }

    /**
     * Normalises a where filter param.
     *
     * @param mixed $value The raw param.
     * @return string|null One of `Inbox::WHERE_OPTIONS`, or null for anywhere.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _whereParam(mixed $value): ?string
    {
        return is_string($value) && in_array($value, Inbox::WHERE_OPTIONS, true) ? $value : null;
    }

    /**
     * Returns the GitHub issue filter from a request value, or null for either.
     *
     * @param mixed $value The posted or query value.
     * @return string|null One of [[Inbox::ISSUE_OPTIONS]], or null.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _githubIssueParam(mixed $value): ?string
    {
        return is_string($value) && in_array($value, Inbox::ISSUE_OPTIONS, true) ? $value : null;
    }

    /**
     * Returns the site the inbox is filtered to from a request value, or null for all sites.
     *
     * A single-site install has no site filter, so the value is ignored there.
     *
     * @param mixed $value The posted or query value, a site handle.
     * @param Site[] $sites Every site, disabled ones included.
     * @return Site|null
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _siteParam(mixed $value, array $sites): ?Site
    {
        if (count($sites) < 2 || !is_string($value) || $value === '') {
            return null;
        }

        foreach ($sites as $site) {
            if ($site->handle === $value) {
                return $site;
            }
        }

        return null;
    }

    /**
     * Returns the user ID the inbox is filtered to from a request value, or null for no user filter.
     *
     * Only a viewer who may see affected users can filter by one, since the
     * list then says which errors that user hit. The user need not exist:
     * Hiccup keeps nothing for a deleted user, so the filter matches nothing
     * rather than falling back to every error.
     *
     * @param mixed $value The posted or query value, a user ID.
     * @return int|null
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _userParam(mixed $value): ?int
    {
        if (!is_string($value) || !ctype_digit($value) || (int)$value < 1) {
            return null;
        }

        return $this->_can(self::PERMISSION_VIEW_USERS) ? (int)$value : null;
    }

    /**
     * Returns the items of the inbox's site menu: All sites, then Craft's own site items, grouped as Craft groups them.
     *
     * Each item links to the page as it is, with the site swapped and the
     * paging reset, as Craft's own site menus keep the query. Empty on a
     * single-site install, so no site crumb shows.
     *
     * @param Site[] $sites Every site, disabled ones included.
     * @param Site|null $selected The site the inbox is filtered to, or null for all sites.
     * @return array<int, array<string, mixed>>
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _siteMenuItems(array $sites, ?Site $selected): array
    {
        if (count($sites) < 2) {
            return [];
        }

        $path = $this->request->getPathInfo();
        $params = $this->request->getQueryParamsWithoutPath();
        unset($params['fresh'], $params['page'], $params[self::SITE_PARAM]);
        $handles = [];

        foreach ($sites as $site) {
            $handles[$site->id] = $site->handle;
        }

        $relink = function(array $item) use (&$relink, $path, $params, $handles): array {
            if (isset($item['items'])) {
                $item['items'] = array_map($relink, $item['items']);

                return $item;
            }

            $handle = $handles[$item['attributes']['data']['site-id'] ?? 0] ?? null;

            if ($handle !== null) {
                $item['url'] = UrlHelper::cpUrl($path, [self::SITE_PARAM => $handle] + $params);
            }

            return $item;
        };

        return [
            [
                'label' => Craft::t('hiccup', 'All sites'),
                'url' => UrlHelper::cpUrl($path, $params),
                'selected' => $selected === null,
            ],
            ...array_map($relink, Cp::siteMenuItems($sites, $selected)),
        ];
    }

    /**
     * Returns the quick filters that are on, each read from its own param.
     *
     * @param callable(string): mixed $read Reads a query or body param by name.
     * @return string[] Names from [[Inbox::QUICK_FILTERS]], in that order.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _quickParams(callable $read): array
    {
        return array_values(array_filter(Inbox::QUICK_FILTERS, function(string $name) use ($read) {
            $value = $read($name);

            return is_scalar($value) && (bool)$value;
        }));
    }

    /**
     * Returns the notice for a snooze.
     *
     * @param int $hours The snooze length, in hours.
     * @param int $count How many errors were snoozed.
     * @return string
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _snoozedMessage(int $hours, int $count): string
    {
        return $hours === 24
            ? Craft::t('hiccup', '{count, plural, =1{# error snoozed for 24 hours.} other{# errors snoozed for 24 hours.}}', ['count' => $count])
            : Craft::t('hiccup', '{count, plural, =1{# error snoozed for 7 days.} other{# errors snoozed for 7 days.}}', ['count' => $count]);
    }

    /**
     * Collects the third-party panels for an error's page.
     *
     * A listener that throws is logged, and the page carries on with the
     * panels added before it. Panels without a string title and HTML are dropped.
     *
     * @param array<string, mixed> $error The error.
     * @return array<int, array{title: string, html: string}>
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _definePanels(array $error): array
    {
        $event = new DefineErrorPanelsEvent(['error' => $error]);

        try {
            $this->trigger(self::EVENT_DEFINE_ERROR_PANELS, $event);
        } catch (Throwable $e) {
            Craft::warning(sprintf(
                'An error page panel listener failed for error %d: %s',
                (int)$error['id'],
                ExceptionLogText::describe($e),
            ), 'hiccup');
        }

        $panels = [];
        /** @var array<int, mixed> $candidates Listeners may add anything, so each panel is checked. */
        $candidates = $event->panels;

        foreach ($candidates as $panel) {
            if (is_array($panel) && is_string($panel['title'] ?? null) && is_string($panel['html'] ?? null)) {
                $panels[] = ['title' => $panel['title'], 'html' => $panel['html']];
            }
        }

        return $panels;
    }

    /**
     * Answers a triage action: JSON when the request accepts it, otherwise a notice and a redirect.
     *
     * @param bool $success Whether the action succeeded.
     * @param string $message The message for the user.
     * @param string|null $redirect Where to go after a success, when the form posted no redirect.
     * @param array<string, mixed> $data Extra JSON fields.
     * @param int $status The HTTP status for a failed JSON answer.
     * @return Response
     * @throws BadRequestHttpException If the posted redirect is tampered with.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _respond(bool $success, string $message, ?string $redirect = null, array $data = [], int $status = 400): Response
    {
        if ($this->request->getAcceptsJson()) {
            if (!$success) {
                $this->response->setStatusCode($status);

                return $this->asJson(['success' => false, 'error' => $message]);
            }

            return $this->asJson(['success' => true, 'message' => $message, ...$data]);
        }

        if (!$success) {
            Craft::$app->getSession()->setError($message);

            return $this->redirectToPostedUrl(null, UrlHelper::cpUrl('hiccup'));
        }

        Craft::$app->getSession()->setNotice($message);

        return $this->redirectToPostedUrl(null, $redirect);
    }
}
