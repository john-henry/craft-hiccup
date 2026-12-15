<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

namespace johnhenry\hiccup\services;

use Carbon\CarbonImmutable;
use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\helpers\App;
use craft\helpers\Db;
use craft\helpers\UrlHelper;
use InvalidArgumentException;
use johnhenry\hiccup\events\RegisterIssueTrackersEvent;
use johnhenry\hiccup\helpers\ErrorHeading;
use johnhenry\hiccup\helpers\ExceptionLogText;
use johnhenry\hiccup\helpers\Markdown;
use johnhenry\hiccup\helpers\QuotedCode;
use johnhenry\hiccup\helpers\SensitiveText;
use johnhenry\hiccup\Hiccup;
use johnhenry\hiccup\issues\GitHubIssueTracker;
use johnhenry\hiccup\issues\IssueDraft;
use johnhenry\hiccup\issues\IssueOutcomeUnknownException;
use johnhenry\hiccup\issues\IssueTracker;
use johnhenry\hiccup\issues\IssueTrackerException;
use johnhenry\hiccup\issues\PreviewMarkdown;
use johnhenry\hiccup\models\SettingsModel;
use johnhenry\hiccup\records\ActivityRecord;
use johnhenry\hiccup\records\ErrorRecord;
use johnhenry\hiccupcore\Redactor;
use Throwable;
use yii\base\InvalidConfigException;
use yii\db\Exception as DbException;

/**
 * Drafts, creates and follows issues filed for errors.
 *
 * This is the one place the plugin sends error data off the server. A draft
 * holds what alert emails hold, plus the blamed plugin's recorded version,
 * the previous exceptions by class and location, in-app frames as
 * `file:line`, and, only when asked, the code around them and the messages.
 * Every text taken from an error on its way out goes through
 * [[outboundText()]], and every path through [[outboundPath()]]. The body
 * is kept under GitHub's size limit by leaving out frames first, then
 * previous exceptions, then code. It never holds users, page addresses,
 * request details or vendor code. Each error gets at most one issue, whose
 * number, address and last known state are stored on the error row.
 *
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */
class Issues extends Component
{
    // =========================================================================
    // Const Properties
    // =========================================================================

    /**
     * @var int How long a repository's visibility and labels are kept once read, in seconds.
     */
    public const REPOSITORY_CACHE_SECONDS = 3600;

    /**
     * @var int How long a failed read of a repository is kept before GitHub is asked again, in seconds.
     */
    public const REPOSITORY_FAILURE_CACHE_SECONDS = 300;

    /**
     * @var int How long a create whose outcome is unknown is remembered, in seconds.
     */
    public const PENDING_CACHE_SECONDS = 86400;

    /**
     * @var string What stands in for a path outside the project, before its file name.
     */
    public const OUTSIDE_PATH = '[path]';

    /**
     * @event RegisterIssueTrackersEvent Raised when the trackers are gathered, so plugins can add their own.
     */
    public const EVENT_REGISTER_ISSUE_TRACKERS = 'registerIssueTrackers';

    /**
     * @var string The activity action logged when an issue is created.
     */
    public const ACTION_ISSUE_CREATED = 'issue-created';

    /**
     * @var string The activity action logged when an issue is reopened.
     */
    public const ACTION_ISSUE_REOPENED = 'issue-reopened';

    /**
     * @var int How long a stored issue state is trusted before it is read again, in seconds.
     */
    public const STATE_CACHE_SECONDS = 600;

    /**
     * @var int How long an unfinished create holds an error before another may take over, in seconds.
     */
    private const CLAIM_SECONDS = 60;

    /**
     * @var int The longest message, previous exception message or heading taken out, before blanking, in characters.
     */
    private const MAX_OUTBOUND_TEXT = 2000;

    // =========================================================================
    // Public Methods
    // =========================================================================

    /**
     * Returns whether issues can be created, which in this version means GitHub is enabled.
     *
     * @return bool
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function isEnabled(): bool
    {
        /** @var SettingsModel $settings */
        $settings = Hiccup::getInstance()->getSettings();

        return $settings->githubEnabled;
    }

    /**
     * Returns the registered issue trackers.
     *
     * @return array<string, IssueTracker> Trackers keyed by handle.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function getTrackers(): array
    {
        $event = new RegisterIssueTrackersEvent([
            'trackers' => [GitHubIssueTracker::HANDLE => new GitHubIssueTracker()],
        ]);

        if ($this->hasEventHandlers(self::EVENT_REGISTER_ISSUE_TRACKERS)) {
            $this->trigger(self::EVENT_REGISTER_ISSUE_TRACKERS, $event);
        }

        $trackers = [];
        /** @var array<mixed> $candidates Listeners may add anything, so each tracker is checked. */
        $candidates = $event->trackers;

        foreach ($candidates as $tracker) {
            if ($tracker instanceof IssueTracker) {
                $trackers[$tracker->handle()] = $tracker;
            }
        }

        return $trackers;
    }

    /**
     * Returns the tracker with a handle, or null when none is registered.
     *
     * @param string $handle The tracker handle.
     * @return IssueTracker|null
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function getTracker(string $handle): ?IssueTracker
    {
        return $this->getTrackers()[$handle] ?? null;
    }

    /**
     * Builds the issue draft for an error from its stored fields.
     *
     * The title is the short class name and the message heading, from
     * [[title()]]. The body is cut to fit with `IssueDraft::fitBody()` as a
     * last resort, after frames, previous exceptions and code have been
     * left out to fit.
     *
     * @param int $errorId The error ID.
     * @param bool $includeFrames Whether to list the in-app frames as `file:line`.
     * @param bool $includeMessage Whether to include the error message and the previous exceptions' messages.
     * @param bool $includeCode Whether to quote the code around each in-app frame's line, as read from disk now.
     * @param bool $maskPersonal Whether to mask personal information with `PersonalRedaction` first, for a person who may not view affected users.
     * @return IssueDraft
     * @throws InvalidArgumentException If there is no such error.
     * @throws InvalidConfigException If a service cannot be created.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function draftFor(int $errorId, bool $includeFrames = true, bool $includeMessage = false, bool $includeCode = false, bool $maskPersonal = false): IssueDraft
    {
        $plugin = Hiccup::getInstance();
        $inbox = $plugin->getInbox();
        $error = $inbox->getError($errorId);

        if ($error === null) {
            throw new InvalidArgumentException("Error $errorId does not exist.");
        }

        $error = $maskPersonal ? $plugin->getPersonalRedaction()->error($error) : $error;

        $class = (string)$error['class'];
        $location = (string)$error['file'] === '' ? null : self::outboundPath((string)$error['file']) . ':' . $error['line'];
        $windows = $inbox->getWindowCounts($errorId);

        $lines = [
            sprintf('Hiccup recorded this error on %s.', Markdown::inlineCode(Craft::$app->getSites()->getPrimarySite()->getName())),
            '',
            '- **Class:** ' . Markdown::inlineCode($class),
        ];

        if ($location !== null) {
            $lines[] = '- **Location:** ' . Markdown::inlineCode($location);
        }

        $lines[] = sprintf(
            '- **Occurrences:** %d in all, %d today, %d in the last 7 days, %d in the last %d days (UTC days)',
            (int)$error['count'],
            $windows['day']['count'],
            $windows['week']['count'],
            $windows['month']['count'],
            $windows['month']['days'],
        );
        $lines[] = '- **Signed-in users:** ' . (int)$error['userCount'];
        $lines[] = '- **First seen:** ' . $this->_formatDate($error['firstSeen']);
        $lines[] = '- **Last seen:** ' . $this->_formatDate($error['lastSeen']);
        $lines[] = '- **Environment:** ' . Markdown::inlineCode((string)$error['environment']);

        if ($error['plugin'] !== null) {
            $version = $inbox->pluginVersion((string)$error['plugin'], $error['lastContext'] ?? null);
            $lines[] = '- **Raised in:** ' . Markdown::inlineCode($inbox->getPluginLabel($error['plugin']) . ($version !== null ? ' ' . $version : ''));
        }

        $lines[] = '- **In Hiccup:** ' . $plugin->getAlerts()->absolutise(UrlHelper::cpUrl('hiccup/errors/' . $errorId));

        /** @var list<array{class: string, message: string, file: string, line: int}> $chain */
        $chain = $error['lastChain'] ?? [];
        $chainLines = $this->_chainLines($chain, $includeMessage);

        $inAppFrames = $includeFrames || $includeCode
            ? array_values(array_filter($inbox->getFrames($errorId), fn(array $frame) => $frame['inApp']))
            : [];
        $frameLines = [];

        if ($includeFrames) {
            foreach ($inAppFrames as $frame) {
                $frameLines[] = '- ' . Markdown::inlineCode(self::outboundPath($frame['file']) . ':' . $frame['line']);
            }
        }

        $messageLines = [];
        $message = self::outboundText((string)$error['message']);

        if ($includeMessage && $message !== '') {
            $messageLines = ['', '### Message', '', Markdown::fence($message)];
        }

        // Frames are dropped from the end first, then previous exceptions, until the body fits.
        $limit = IssueDraft::MAX_BODY_LENGTH - 200;
        $size = fn(array $chainLines, array $frameLines) => mb_strlen(implode("\n", [
            ...$lines,
            ...$this->_section('Caused by', $chainLines, count($chain)),
            ...$this->_section('In-app stack frames', $frameLines, $includeFrames ? count($inAppFrames) : 0),
            ...$messageLines,
        ]));

        while ($frameLines !== [] && $size($chainLines, $frameLines) > $limit) {
            array_pop($frameLines);
        }

        while ($chainLines !== [] && $size($chainLines, $frameLines) > $limit) {
            array_pop($chainLines);
        }

        $lines = [
            ...$lines,
            ...$this->_section('Caused by', $chainLines, count($chain)),
            ...$this->_section('In-app stack frames', $frameLines, $includeFrames ? count($inAppFrames) : 0),
        ];

        if ($includeCode) {
            $budget = IssueDraft::MAX_BODY_LENGTH - mb_strlen(implode("\n", [...$lines, ...$messageLines])) - 100;
            $lines = [...$lines, ...$this->_codeSection(QuotedCode::frames($inAppFrames), $budget)];
        }

        $lines = [...$lines, ...$messageLines];

        return new IssueDraft(
            $this->title($error),
            IssueDraft::fitBody(implode("\n", $lines)),
            $this->defaultLabels(),
        );
    }

    /**
     * Returns the default issue title for an error: its class and what went wrong.
     *
     * With a message that can head the error, as `ErrorHeading` decides, the
     * title is the short class name, a colon and that heading, as in
     * "PDOException: Column not found". The heading is built from the
     * message masked as in [[outboundText()]], so it carries no credentials,
     * web addresses or email addresses. Without one, it is the short class name
     * and the location, as in "RuntimeException in modules/Foo.php:12". A
     * log error reads "Logged error in {category}" in place of the class.
     * The title is one line of at most `IssueDraft::MAX_TITLE_LENGTH`
     * characters.
     *
     * @param array<string, mixed> $error The error, as `Inbox::getError()` returns it.
     * @return string
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public function title(array $error): string
    {
        $class = (string)($error['class'] ?? '');
        $category = str_starts_with($class, 'log:') ? substr($class, 4) : null;
        $name = match (true) {
            $category === null => $this->_shortClass($class),
            $category === '' => 'Logged error',
            default => 'Logged error in ' . $category,
        };
        $message = (string)($error['message'] ?? '');
        // Whether the message can head the error is decided on it as stored, as on the error page.
        $headed = ErrorHeading::errorHeading(['class' => $class, 'message' => $message]) !== ErrorHeading::classHeading($class);
        $masked = (string)Redactor::message($message, self::MAX_OUTBOUND_TEXT);

        if ($headed && $masked !== Redactor::UNMASKABLE_MESSAGE) {
            $title = $name . ': ' . ErrorHeading::errorHeading(['class' => $class, 'message' => $masked], true);
        } elseif ($category === null && (string)($error['file'] ?? '') !== '') {
            $title = $name . ' in ' . self::outboundPath((string)$error['file']) . ':' . (int)($error['line'] ?? 0);
        } else {
            $title = $name;
        }

        return mb_substr(trim((string)preg_replace('/\s+/u', ' ', $title)), 0, IssueDraft::MAX_TITLE_LENGTH);
    }

    /**
     * Makes text taken from an error safe to send off the server.
     *
     * The text is cut to 2,000 characters, its credentials are masked again
     * with `Redactor::message()`, the masking it had when it was recorded,
     * so a row recorded before a newer rule still meets it, and then its web
     * and email addresses are blanked with `SensitiveText::blank()`.
     *
     * @param string $text The text.
     * @return string The text, or `Redactor::UNMASKABLE_MESSAGE` when it cannot be checked.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public static function outboundText(string $text): string
    {
        $masked = (string)Redactor::message($text, self::MAX_OUTBOUND_TEXT);

        return $masked === Redactor::UNMASKABLE_MESSAGE ? $masked : SensitiveText::blank($masked);
    }

    /**
     * Returns a stored path fit to send off the server: as it is when it is inside the project, otherwise only its file name.
     *
     * Stored paths are relative to the project root, or `templates:<name>`
     * for a template. A path outside the root stays absolute, or climbs out
     * with `../`, and would name the server's folders, so it becomes
     * `[path]/` and its file name.
     *
     * @param string $file The stored path.
     * @return string
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public static function outboundPath(string $file): string
    {
        $file = str_replace('\\', '/', $file);

        if (str_starts_with($file, 'templates:')) {
            return $file;
        }

        if (!str_starts_with($file, '/') && !str_starts_with($file, '../') && preg_match('#^[A-Za-z]:/#', $file) !== 1 && !str_contains($file, '/../')) {
            return $file;
        }

        return self::OUTSIDE_PATH . '/' . basename($file);
    }

    /**
     * Returns the marker line Hiccup adds to a GitHub issue body so a retry can find an issue already filed.
     *
     * It is an HTML comment, which GitHub does not show, holding the error's UID.
     *
     * @param string $uid The error's UID.
     * @return string
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public static function marker(string $uid): string
    {
        return '<!-- hiccup:error:' . $uid . ' -->';
    }

    /**
     * Renders an issue body for the preview.
     *
     * @param string $body The body, as `IssueDraft::fromPost()` reads it.
     * @return string HTML that is safe to put in the page, as `PreviewMarkdown` describes.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public function previewHtml(string $body): string
    {
        return (new PreviewMarkdown())->parse($body);
    }

    /**
     * Returns the repository issues are created in, with its visibility and labels when GitHub can tell.
     *
     * The visibility and labels are read with two GET requests carrying the
     * token and the repository name, nothing about any error, and kept for
     * an hour per repository and token. A failed read is kept for five
     * minutes and reads as unknown. Nothing is read while issues are off or
     * the repository setting is not valid.
     *
     * @return array{repository: ?string, url: ?string, visibility: ?string, labels: ?list<string>} `visibility` is `public`, `private`, `internal` or null when unknown; `labels` is null when unknown.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public function repositoryInfo(): array
    {
        $info = ['repository' => null, 'url' => null, 'visibility' => null, 'labels' => null];
        $tracker = $this->isEnabled() ? $this->getTracker(GitHubIssueTracker::HANDLE) : null;

        if (!$tracker instanceof GitHubIssueTracker) {
            return $info;
        }

        $repository = $tracker->repository();

        if ($repository === null) {
            return $info;
        }

        $info['repository'] = $repository;
        $info['url'] = $tracker->repositoryUrl();

        $cache = Craft::$app->getCache();
        $key = $this->_repositoryCacheKey($repository);
        $cached = $cache->get($key);

        if (is_array($cached)) {
            return array_merge($info, array_intersect_key($cached, ['visibility' => true, 'labels' => true]));
        }

        try {
            $read = $tracker->getRepository();
            $ttl = self::REPOSITORY_CACHE_SECONDS;
        } catch (Throwable $e) {
            Craft::warning(sprintf('Could not read the GitHub repository %s: %s', $repository, $e instanceof IssueTrackerException ? $e->getMessage() : $e::class), 'hiccup');
            $read = ['visibility' => null, 'labels' => null];
            $ttl = self::REPOSITORY_FAILURE_CACHE_SECONDS;
        }

        $cache->set($key, $read, $ttl);

        return array_merge($info, $read);
    }

    /**
     * Forgets the repository details [[repositoryInfo()]] keeps, so the next call reads them again.
     *
     * @return void
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public function forgetRepositoryInfo(): void
    {
        $tracker = $this->getTracker(GitHubIssueTracker::HANDLE);
        $repository = $tracker instanceof GitHubIssueTracker ? $tracker->repository() : null;

        if ($repository !== null) {
            Craft::$app->getCache()->delete($this->_repositoryCacheKey($repository));
        }
    }

    /**
     * Returns the labels a new issue starts with, from the Labels setting.
     *
     * The setting is cut to the most labels an issue can have, and each label
     * to the longest allowed, so a draft built from it always validates.
     *
     * @return string[]
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function defaultLabels(): array
    {
        /** @var SettingsModel $settings */
        $settings = Hiccup::getInstance()->getSettings();
        $labels = array_slice(IssueDraft::parseLabels($settings->githubLabels), 0, IssueDraft::MAX_LABELS);

        return array_map(fn(string $label) => mb_substr($label, 0, IssueDraft::MAX_LABEL_LENGTH), $labels);
    }

    /**
     * Creates the issue for an error and stores it on the error row.
     *
     * The error is claimed first by stamping `issueTracker` and the claim time
     * in `issueCheckedAt`, so two requests cannot each create an issue for it.
     * A claim older than a minute counts as abandoned and can be taken over.
     * The release after a failure and the final store both match the claim
     * time, so a request whose claim was taken over changes nothing: its
     * issue is logged and still returned, so the person can find it.
     *
     * A tracker's address is stored only when it is `https://` and fits the
     * column; otherwise the issue is stored by number alone.
     *
     * For GitHub, the body gets a hidden [[marker()]] line holding the
     * error's UID. A create that may have filed the issue all the same (an
     * `IssueOutcomeUnknownException`), or a claim that was abandoned, makes
     * the next create look for an issue with that marker first, and link it
     * rather than file a second one.
     *
     * @param int $errorId The error ID.
     * @param IssueDraft $edited The draft as the person edited it.
     * @return array{number: int, url: ?string}
     * @throws IssueTrackerException If issues are off, the draft is invalid, the error already has an issue, or the tracker fails.
     * @throws DbException If a write fails.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function create(int $errorId, IssueDraft $edited): array
    {
        $problem = $edited->validate();

        if ($problem !== null) {
            throw new IssueTrackerException($problem);
        }

        $tracker = $this->_activeTracker(GitHubIssueTracker::HANDLE);
        $now = CarbonImmutable::now('UTC');
        $claimedAt = Db::prepareDateForDb($now);
        $ourClaim = [
            'id' => $errorId,
            'issueNumber' => null,
            'issueTracker' => $tracker->handle(),
            'issueCheckedAt' => $claimedAt,
        ];
        $before = (new Query())
            ->select(['uid', 'issueTracker', 'issueCheckedAt'])
            ->from(ErrorRecord::tableName())
            ->where(['id' => $errorId])
            ->one();

        $claimed = Db::update(ErrorRecord::tableName(), [
            'issueTracker' => $tracker->handle(),
            'issueCheckedAt' => $claimedAt,
        ], [
            'and',
            ['id' => $errorId],
            ['issueNumber' => null],
            [
                'or',
                ['issueTracker' => null],
                ['<', 'issueCheckedAt', Db::prepareDateForDb($now->subSeconds(self::CLAIM_SECONDS))],
            ],
        ]);

        if ($claimed !== 1 || !is_array($before)) {
            throw new IssueTrackerException($this->_errorExists($errorId)
                ? Craft::t('hiccup', 'This error already has an issue.')
                : Craft::t('hiccup', 'Error not found.'));
        }

        $pendingKey = 'hiccup:issue-pending:' . $errorId;
        $pendingSince = $this->_pendingSince($pendingKey, $before);

        try {
            if ($tracker instanceof GitHubIssueTracker) {
                $marker = self::marker((string)$before['uid']);
                $issue = $pendingSince === null ? null : $tracker->findIssueByMarker($marker, $pendingSince);
                $issue ??= $tracker->createIssue(new IssueDraft($edited->title, rtrim($edited->body) . "\n\n" . $marker, $edited->labels));
            } else {
                $issue = $tracker->createIssue($edited);
            }
        } catch (Throwable $e) {
            Db::update(ErrorRecord::tableName(), [
                'issueTracker' => null,
                'issueCheckedAt' => null,
            ], $ourClaim);

            // Until a create gets an answer, an issue it may have filed is still looked for.
            if ($e instanceof IssueOutcomeUnknownException || $pendingSince !== null) {
                Craft::$app->getCache()->set($pendingKey, ($pendingSince ?? $now->subSeconds(self::CLAIM_SECONDS))->getTimestamp(), self::PENDING_CACHE_SECONDS);
            }

            if ($e instanceof IssueTrackerException) {
                throw $e;
            }

            Craft::warning(sprintf('The %s tracker failed to create an issue: %s', $tracker->handle(), $e::class), 'hiccup');

            throw new IssueTrackerException(Craft::t('hiccup', 'The issue could not be created.'));
        }

        Craft::$app->getCache()->delete($pendingKey);
        // The issue may have added labels to the repository.
        $this->forgetRepositoryInfo();

        $number = (int)$issue['number'];
        $url = (string)$issue['url'];

        if ($number < 1) {
            Db::update(ErrorRecord::tableName(), ['issueTracker' => null, 'issueCheckedAt' => null], $ourClaim);
            Craft::warning(sprintf('The %s tracker answered a create with no usable issue number.', $tracker->handle()), 'hiccup');

            throw new IssueTrackerException(Craft::t('hiccup', 'The issue tracker sent back an answer the plugin could not read.'));
        }

        if (!str_starts_with($url, 'https://') || strlen($url) > 500) {
            Craft::warning(sprintf('The %s tracker gave issue #%d an address that cannot be stored; it is kept by number only.', $tracker->handle(), $number), 'hiccup');
            $url = null;
        }

        $stored = Db::update(ErrorRecord::tableName(), [
            'issueNumber' => $number,
            'issueUrl' => $url,
            'issueState' => 'open',
            'issueCheckedAt' => Db::prepareDateForDb(CarbonImmutable::now('UTC')),
        ], $ourClaim);

        if ($stored !== 1) {
            Craft::warning(sprintf(
                'Created %s issue #%d for error %d, but another request had taken the error over, so it was not stored. Close the duplicate by hand.',
                $tracker->handle(),
                $number,
                $errorId,
            ), 'hiccup');

            return ['number' => $number, 'url' => $url];
        }

        $this->_logActivity($errorId, self::ACTION_ISSUE_CREATED, '#' . $number);

        return ['number' => $number, 'url' => $url];
    }

    /**
     * Returns an error's issue state, reading it from the tracker when the stored one is over 10 minutes old.
     *
     * A failed read is logged, keeps the stored state and still counts as a
     * check, so a tracker that is down is not asked again on every page view.
     * While issues are off, the stored state is returned as it is.
     *
     * @param int $errorId The error ID.
     * @return string|null `open` or `closed`, or null when the error has no issue.
     * @throws DbException If a write fails.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function refreshState(int $errorId): ?string
    {
        $row = $this->_issueRow($errorId);

        if ($row === null) {
            return null;
        }

        $state = $row['issueState'];
        $checkedAt = $row['issueCheckedAt'];

        if ($checkedAt !== null && $checkedAt->greaterThan(CarbonImmutable::now('UTC')->subSeconds(self::STATE_CACHE_SECONDS))) {
            return $state;
        }

        if (!$this->isEnabled()) {
            return $state;
        }

        $tracker = $this->getTracker($row['issueTracker']);

        if ($tracker === null) {
            return $state;
        }

        try {
            $state = $tracker->getIssueState($row['issueNumber']);
        } catch (IssueTrackerException $e) {
            Craft::warning(sprintf('Could not refresh the issue state of error %d: %s', $errorId, ExceptionLogText::describe($e)), 'hiccup');
        } catch (Throwable $e) {
            Craft::warning(sprintf('Could not refresh the issue state of error %d: %s', $errorId, $e::class), 'hiccup');
        }

        Db::update(ErrorRecord::tableName(), [
            'issueState' => $state,
            'issueCheckedAt' => Db::prepareDateForDb(CarbonImmutable::now('UTC')),
        ], ['id' => $errorId]);

        return $state;
    }

    /**
     * Reopens an error's closed issue.
     *
     * @param int $errorId The error ID.
     * @return void
     * @throws IssueTrackerException If issues are off, the error has no issue, or the tracker fails.
     * @throws DbException If a write fails.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function reopen(int $errorId): void
    {
        $row = $this->_issueRow($errorId);

        if ($row === null) {
            throw new IssueTrackerException(Craft::t('hiccup', 'This error has no issue.'));
        }

        $tracker = $this->_activeTracker($row['issueTracker']);

        try {
            $tracker->reopenIssue($row['issueNumber']);
        } catch (IssueTrackerException $e) {
            throw $e;
        } catch (Throwable $e) {
            Craft::warning(sprintf('The %s tracker failed to reopen an issue: %s', $tracker->handle(), $e::class), 'hiccup');

            throw new IssueTrackerException(Craft::t('hiccup', 'The issue could not be reopened.'));
        }

        Db::update(ErrorRecord::tableName(), [
            'issueState' => 'open',
            'issueCheckedAt' => Db::prepareDateForDb(CarbonImmutable::now('UTC')),
        ], ['id' => $errorId]);

        $this->_logActivity($errorId, self::ACTION_ISSUE_REOPENED, '#' . $row['issueNumber']);
    }

    // =========================================================================
    // Private Methods
    // =========================================================================

    /**
     * Returns the tracker to act with, refusing while issues are off.
     *
     * @param string $handle The tracker handle.
     * @return IssueTracker
     * @throws IssueTrackerException If issues are off or no such tracker is registered.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _activeTracker(string $handle): IssueTracker
    {
        if (!$this->isEnabled()) {
            throw new IssueTrackerException(Craft::t('hiccup', 'GitHub issues are turned off.'));
        }

        $tracker = $this->getTracker($handle);

        if ($tracker === null) {
            throw new IssueTrackerException(Craft::t('hiccup', 'No issue tracker is set up.'));
        }

        return $tracker;
    }

    /**
     * Returns the issue columns of an error that has an issue.
     *
     * @param int $errorId The error ID.
     * @return array{issueTracker: string, issueNumber: int, issueState: ?string, issueCheckedAt: ?CarbonImmutable}|null Null when the error or its issue does not exist.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _issueRow(int $errorId): ?array
    {
        $row = (new Query())
            ->select(['issueTracker', 'issueNumber', 'issueState', 'issueCheckedAt'])
            ->from(ErrorRecord::tableName())
            ->where(['id' => $errorId])
            ->one();

        if (!is_array($row) || $row['issueNumber'] === null || $row['issueTracker'] === null) {
            return null;
        }

        $checkedAt = $row['issueCheckedAt'] === null
            ? null
            : CarbonImmutable::createFromFormat('Y-m-d H:i:s', substr((string)$row['issueCheckedAt'], 0, 19), 'UTC');

        return [
            'issueTracker' => (string)$row['issueTracker'],
            'issueNumber' => (int)$row['issueNumber'],
            'issueState' => $row['issueState'] === null ? null : (string)$row['issueState'],
            'issueCheckedAt' => $checkedAt ?: null,
        ];
    }

    /**
     * Returns since when an earlier create for an error may have filed an issue, or null when none may have.
     *
     * One may have when a create's outcome was left unknown, as remembered
     * under `$key`, or when the claim just taken over had been abandoned. The
     * time is the earlier of the two, the claim's less a minute.
     *
     * @param string $key The cache key a create with an unknown outcome is remembered under.
     * @param array<string, mixed> $before The error's `issueTracker` and `issueCheckedAt` before the claim.
     * @return CarbonImmutable|null
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _pendingSince(string $key, array $before): ?CarbonImmutable
    {
        $since = [];
        $remembered = Craft::$app->getCache()->get($key);

        if (is_int($remembered)) {
            $since[] = CarbonImmutable::createFromTimestamp($remembered, 'UTC');
        }

        if ($before['issueTracker'] !== null && $before['issueCheckedAt'] !== null) {
            $claimedAt = CarbonImmutable::createFromFormat('Y-m-d H:i:s', substr((string)$before['issueCheckedAt'], 0, 19), 'UTC');

            if ($claimedAt instanceof CarbonImmutable) {
                $since[] = $claimedAt->subSeconds(self::CLAIM_SECONDS);
            }
        }

        return $since === [] ? null : min($since);
    }

    /**
     * Returns the cache key a repository's details are kept under, for the token in use.
     *
     * @param string $repository The repository, as `owner/name`.
     * @return string
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _repositoryCacheKey(string $repository): string
    {
        /** @var SettingsModel $settings */
        $settings = Hiccup::getInstance()->getSettings();

        return 'hiccup:github-repository:' . sha1($repository . "\0" . trim((string)App::parseEnv($settings->githubToken)));
    }

    /**
     * Returns whether an error exists.
     *
     * @param int $errorId The error ID.
     * @return bool
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _errorExists(int $errorId): bool
    {
        return (new Query())->from(ErrorRecord::tableName())->where(['id' => $errorId])->exists();
    }

    /**
     * Adds an entry to an error's activity, by the signed-in user.
     *
     * @param int $errorId The error ID.
     * @param string $action The action.
     * @param string|null $detail The detail.
     * @return void
     * @throws DbException If the insert fails.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _logActivity(int $errorId, string $action, ?string $detail): void
    {
        try {
            $userId = Craft::$app->getUser()->getIdentity()?->id;
        } catch (Throwable) {
            $userId = null;
        }

        Db::insert(ActivityRecord::tableName(), [
            'errorId' => $errorId,
            'action' => $action,
            'userId' => $userId === null ? null : (int)$userId,
            'note' => null,
            'detail' => $detail,
            'dateCreated' => Db::prepareDateForDb(CarbonImmutable::now('UTC')),
        ]);
    }

    /**
     * Builds the "Code around the failing lines" section from in-app frames that have code.
     *
     * Each frame gets its `file:line` and a fence, in the file's language,
     * holding the lines read around it with the frame's own line marked by a
     * trailing comment. A frame in `config/` gets its `file:line` only. On
     * top of the credential masking `QuotedCode` does, email addresses are
     * blanked, and so are the password in a URL's user info and the values
     * of credential-named query parameters. Frames are added in order while
     * they fit the budget, so the body stays under GitHub's limit, and a
     * line at the end says how many were left out.
     *
     * @param array<int, array{file: string, line: int, inApp: bool, context: ?array<int, string>, fromConfig: bool}> $frames In-app frames from `QuotedCode::frames()`.
     * @param int $budget The most characters the section may take.
     * @return string[] The section's lines, or none when no frame has code.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _codeSection(array $frames, int $budget): array
    {
        $blocks = [];
        $used = 0;
        $left = 0;
        $cut = false;

        foreach ($frames as $frame) {
            if (!$frame['inApp']) {
                continue;
            }

            $location = Markdown::inlineCode(self::outboundPath($frame['file']) . ':' . $frame['line']);

            if ($frame['fromConfig']) {
                $block = "\n" . $location . ' (code from config files is not quoted)';
            } elseif ($frame['context'] === null || $frame['context'] === []) {
                continue;
            } else {
                $language = Markdown::languageFor($frame['file']);
                $marker = $language === 'twig' ? '{# <- failing line #}' : '// <- failing line';
                $code = [];

                foreach ($frame['context'] as $number => $text) {
                    $text = $this->_outboundCodeLine((string)$text);
                    $code[] = $number === $frame['line'] ? rtrim($text) . '  ' . $marker : $text;
                }

                $block = implode("\n", ['', $location, '', Markdown::fence(implode("\n", $code), $language)]);
            }

            if ($cut || $used + mb_strlen($block) > $budget - 120) {
                $cut = true;
                $left++;
                continue;
            }

            $blocks[] = $block;
            $used += mb_strlen($block) + 1;
        }

        if ($blocks === [] && $left === 0) {
            return [];
        }

        if ($left > 0) {
            $blocks[] = sprintf("\n(Code for %d more %s not quoted, to keep the issue under GitHub's size limit.)", $left, $left === 1 ? 'frame' : 'frames');
        }

        return ['', '### Code around the failing lines', ...$blocks];
    }

    /**
     * Returns a body section: its heading, its list lines and a note of how many were left out to fit.
     *
     * @param string $heading The section heading.
     * @param string[] $lines The list lines that fit.
     * @param int $total How many items there were before any were left out.
     * @return string[] None when there were no items.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _section(string $heading, array $lines, int $total): array
    {
        if ($total === 0) {
            return [];
        }

        $section = ['', '### ' . $heading, '', ...$lines];

        if (count($lines) < $total) {
            $section[] = sprintf('- (%d more not listed, to keep the issue under GitHub\'s size limit)', $total - count($lines));
        }

        return $section;
    }

    /**
     * Returns a line per previous exception: class, location and, when asked, its message.
     *
     * The message goes through [[outboundText()]], and in a code span on one
     * line, so mentions and Markdown in it stay inert. The location goes
     * through [[outboundPath()]].
     *
     * @param list<array{class: string, message: string, file: string, line: int}> $chain The previous exceptions, outermost first.
     * @param bool $includeMessage Whether to add each message.
     * @return string[]
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _chainLines(array $chain, bool $includeMessage): array
    {
        $lines = [];

        foreach ($chain as $link) {
            $line = '- ' . Markdown::inlineCode($link['class']);
            $message = mb_substr(trim((string)preg_replace('/\s+/u', ' ', self::outboundText($link['message']))), 0, 500);

            if ($includeMessage && $message !== '') {
                $line .= ': ' . Markdown::inlineCode($message);
            }

            if ($link['file'] !== '') {
                $line .= ' (' . Markdown::inlineCode(self::outboundPath($link['file']) . ':' . $link['line']) . ')';
            }

            $lines[] = $line;
        }

        return $lines;
    }

    /**
     * Blanks email addresses in a quoted code line, and masks the password in a URL's user info and credential query parameters.
     *
     * @param string $line The line, already masked by `QuotedCode`.
     * @return string
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _outboundCodeLine(string $line): string
    {
        $line = (string)preg_replace('~\b([a-z][a-z0-9+.\-]*://[^\s/?#@:\'"]*):[^\s/?#\'"]+@~i', '$1:' . Redactor::MASK . '@', $line);

        return SensitiveText::blankEmails(Redactor::queryParams($line));
    }

    /**
     * Returns a class name without its namespace.
     *
     * @param string $class The class name.
     * @return string
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _shortClass(string $class): string
    {
        $pos = strrpos($class, '\\');

        return $pos === false ? $class : substr($class, $pos + 1);
    }

    /**
     * Formats a stored date as UTC.
     *
     * @param mixed $date The hydrated date.
     * @return string
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _formatDate(mixed $date): string
    {
        return $date instanceof CarbonImmutable ? $date->format('Y-m-d H:i') . ' UTC' : '';
    }
}
