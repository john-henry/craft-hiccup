<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

namespace johnhenry\hiccup\issues;

use Closure;
use Craft;
use craft\helpers\App;
use craft\helpers\Json;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use johnhenry\hiccup\Hiccup;
use johnhenry\hiccup\models\SettingsModel;
use Throwable;

/**
 * Files errors as issues in one GitHub repository.
 *
 * Requests go to `https://api.github.com` only, with the token from the
 * `githubToken` setting. The token never reaches a log line or an exception
 * message, and GitHub's error answers are cut down to the status code and
 * GitHub's own short message.
 *
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */
class GitHubIssueTracker implements IssueTracker
{
    // =========================================================================
    // Const Properties
    // =========================================================================

    /**
     * @var string The tracker's handle.
     */
    public const HANDLE = 'github';

    /**
     * @var string The pattern a repository setting must match: `owner/name`.
     *
     * Neither part may start with a dot, so `.` and `..` cannot steer the
     * request to another path on the API host. GitHub allows neither.
     */
    public const REPOSITORY_PATTERN = '/^[A-Za-z0-9_-][A-Za-z0-9_.-]*\/[A-Za-z0-9_-][A-Za-z0-9_.-]*$/';

    /**
     * @var string[] The repository visibilities GitHub reports.
     */
    public const VISIBILITIES = ['public', 'private', 'internal'];

    /**
     * @var int How many pages of 100 labels are read before the label list counts as unknown.
     */
    public const LABEL_PAGES = 3;

    /**
     * @var string The API every request goes to.
     */
    private const API_BASE = 'https://api.github.com';

    /**
     * @var string The site every repository and issue page is on.
     */
    private const WEB_BASE = 'https://github.com';

    /**
     * @var int The request timeout, in seconds.
     */
    private const TIMEOUT = 10;

    /**
     * @var int The most characters of GitHub's error message that are shown or logged.
     */
    private const MAX_REMOTE_MESSAGE_LENGTH = 200;

    /**
     * @var int How many items GitHub returns on a page of a list.
     */
    private const PER_PAGE = 100;

    // =========================================================================
    // Private Properties
    // =========================================================================

    /**
     * @var Closure(): ClientInterface Builds the HTTP client.
     */
    private Closure $_clientFactory;

    // =========================================================================
    // Public Methods
    // =========================================================================

    /**
     * Creates the tracker.
     *
     * @param (Closure(): ClientInterface)|null $clientFactory Builds the HTTP client; Craft's Guzzle client when null.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function __construct(?Closure $clientFactory = null)
    {
        $this->_clientFactory = $clientFactory ?? static fn(): ClientInterface => Craft::createGuzzleClient();
    }

    /**
     * @inheritdoc
     *
     * @return string
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function handle(): string
    {
        return self::HANDLE;
    }

    /**
     * Returns the repository setting when it is a valid `owner/name`, or null.
     *
     * @return string|null
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public function repository(): ?string
    {
        /** @var SettingsModel $settings */
        $settings = Hiccup::getInstance()->getSettings();
        $repository = trim($settings->githubRepository);

        return preg_match(self::REPOSITORY_PATTERN, $repository) === 1 ? $repository : null;
    }

    /**
     * Returns the repository's page on GitHub, or null when the repository setting is not valid.
     *
     * @return string|null
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public function repositoryUrl(): ?string
    {
        $repository = $this->repository();

        if ($repository === null) {
            return null;
        }

        [$owner, $name] = explode('/', $repository);

        return self::WEB_BASE . '/' . rawurlencode($owner) . '/' . rawurlencode($name);
    }

    /**
     * @inheritdoc
     *
     * A transport failure or a server error leaves open whether GitHub filed
     * the issue, so it is thrown as an `IssueOutcomeUnknownException`.
     *
     * @param IssueDraft $draft The issue to create.
     * @return array{number: int, url: string}
     * @throws IssueTrackerException If the issue cannot be created.
     * @throws IssueOutcomeUnknownException If the issue may have been created all the same.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function createIssue(IssueDraft $draft): array
    {
        $data = $this->_request('POST', '/issues', [
            'title' => $draft->title,
            'body' => $draft->body,
            'labels' => array_values($draft->labels),
        ]);

        $issue = $this->_issue($data);

        if ($issue === null) {
            Craft::warning('GitHub created an issue but its answer had no usable number or address.', 'hiccup');

            throw new IssueTrackerException(Craft::t('hiccup', 'GitHub sent back an answer the plugin could not read.'));
        }

        return $issue;
    }

    /**
     * @inheritdoc
     *
     * @param int $number The issue number.
     * @return string
     * @throws IssueTrackerException If the state cannot be read.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function getIssueState(int $number): string
    {
        $state = $this->_request('GET', '/issues/' . $number)['state'] ?? null;

        if ($state !== 'open' && $state !== 'closed') {
            throw new IssueTrackerException(Craft::t('hiccup', 'GitHub sent back an answer the plugin could not read.'));
        }

        return $state;
    }

    /**
     * @inheritdoc
     *
     * @param int $number The issue number.
     * @return void
     * @throws IssueTrackerException If the issue cannot be reopened.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function reopenIssue(int $number): void
    {
        $this->_request('PATCH', '/issues/' . $number, ['state' => 'open']);
    }

    /**
     * Reads the repository's visibility and the names of its labels.
     *
     * Both are GET requests that carry the token and the repository name and
     * nothing else. `visibility` is `public`, `private` or `internal` as
     * GitHub reports it, or null when GitHub's answer does not say. `labels`
     * is null when they could not all be read: a failed request, or more
     * than [[LABEL_PAGES]] pages of them.
     *
     * @return array{visibility: ?string, labels: ?list<string>}
     * @throws IssueTrackerException If the repository cannot be read.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public function getRepository(): array
    {
        $repository = $this->_request('GET', '');
        $visibility = $repository['visibility'] ?? null;
        $private = $repository['private'] ?? null;

        $visibility = match (true) {
            in_array($visibility, self::VISIBILITIES, true) => $visibility,
            is_bool($private) => $private ? 'private' : 'public',
            default => null,
        };

        try {
            $labels = $this->_labels();
        } catch (IssueTrackerException) {
            $labels = null;
        }

        return ['visibility' => $visibility, 'labels' => $labels];
    }

    /**
     * Returns the issue whose body holds a marker, among the issues updated since a moment.
     *
     * Reads one page of the repository's most recently created issues and
     * pull requests, open or closed, updated at or after `$since`. Pull
     * requests are skipped.
     *
     * @param string $marker The text to look for in an issue's body.
     * @param DateTimeInterface $since The earliest update time to read.
     * @return array{number: int, url: string}|null Null when no such issue is found.
     * @throws IssueTrackerException If the issues cannot be read.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public function findIssueByMarker(string $marker, DateTimeInterface $since): ?array
    {
        $at = DateTimeImmutable::createFromInterface($since)->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
        $list = $this->_request('GET', '/issues?' . http_build_query([
            'state' => 'all',
            'sort' => 'created',
            'direction' => 'desc',
            'per_page' => self::PER_PAGE,
            'since' => $at,
        ]));

        foreach ($list as $item) {
            if (!is_array($item) || isset($item['pull_request']) || !is_string($item['body'] ?? null)) {
                continue;
            }

            if (str_contains($item['body'], $marker)) {
                return $this->_issue($item);
            }
        }

        return null;
    }

    // =========================================================================
    // Private Methods
    // =========================================================================

    /**
     * Reads every label name of the repository, up to [[LABEL_PAGES]] pages.
     *
     * @return list<string>|null Null when there are more labels than that.
     * @throws IssueTrackerException If a page cannot be read.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _labels(): ?array
    {
        $labels = [];

        for ($page = 1; $page <= self::LABEL_PAGES; $page++) {
            $items = $this->_request('GET', '/labels?per_page=' . self::PER_PAGE . '&page=' . $page);

            foreach ($items as $item) {
                if (is_array($item) && is_string($item['name'] ?? null)) {
                    $labels[] = $item['name'];
                }
            }

            if (count($items) < self::PER_PAGE) {
                return $labels;
            }
        }

        return null;
    }

    /**
     * Returns an issue's number and web address from GitHub's answer, or null when either is unusable.
     *
     * @param array<mixed> $data The issue as GitHub sent it.
     * @return array{number: int, url: string}|null
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _issue(array $data): ?array
    {
        $number = $data['number'] ?? null;
        $url = $data['html_url'] ?? null;

        if (!is_int($number) || $number < 1 || !is_string($url) || !str_starts_with($url, 'https://') || strlen($url) > 500) {
            return null;
        }

        return ['number' => $number, 'url' => $url];
    }

    /**
     * Sends a request about the repository and returns the decoded answer.
     *
     * A POST that fails in transport, or that GitHub answers with a server
     * error, may still have created what it posted, so it is thrown as an
     * `IssueOutcomeUnknownException`.
     *
     * @param string $method The HTTP method.
     * @param string $path The path after `/repos/{owner}/{name}`, with any query string; empty for the repository itself.
     * @param array<string, mixed>|null $json The JSON body.
     * @return array<mixed>
     * @throws IssueTrackerException If the settings are incomplete, GitHub cannot be reached, or it refuses.
     * @throws IssueOutcomeUnknownException If a POST failed in a way that leaves its outcome open.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _request(string $method, string $path, ?array $json = null): array
    {
        /** @var SettingsModel $settings */
        $settings = Hiccup::getInstance()->getSettings();
        $repository = $this->repository();

        if ($repository === null) {
            throw new IssueTrackerException(Craft::t('hiccup', 'Set the GitHub repository as owner/name.'));
        }

        $token = trim((string)App::parseEnv($settings->githubToken));

        if ($token === '') {
            throw new IssueTrackerException(Craft::t('hiccup', 'No GitHub token is set.'));
        }

        [$owner, $name] = explode('/', $repository);
        $url = self::API_BASE . '/repos/' . rawurlencode($owner) . '/' . rawurlencode($name) . $path;
        $logPath = $repository . (string)strtok($path, '?');
        $isPost = $method === 'POST';

        $options = [
            'headers' => [
                'Authorization' => 'Bearer ' . $token,
                'Accept' => 'application/vnd.github+json',
                'X-GitHub-Api-Version' => '2022-11-28',
            ],
            'timeout' => self::TIMEOUT,
            'connect_timeout' => self::TIMEOUT,
            'http_errors' => false,
            'allow_redirects' => false,
        ];

        if ($json !== null) {
            $options['json'] = $json;
        }

        try {
            $response = ($this->_clientFactory)()->request($method, $url, $options);
        } catch (GuzzleException $e) {
            // Guzzle's own message can quote the request, so only the class is logged.
            Craft::warning(sprintf('GitHub request %s %s failed: %s.', $method, $logPath, $e::class), 'hiccup');

            if ($isPost) {
                throw new IssueOutcomeUnknownException(Craft::t('hiccup', 'GitHub didn’t answer in time, so the issue may or may not have been created. Hiccup checks for it before filing another, so it’s safe to try again.'));
            }

            throw new IssueTrackerException(Craft::t('hiccup', 'Could not reach GitHub. Try again in a while.'));
        }

        $status = $response->getStatusCode();

        try {
            $data = Json::decode((string)$response->getBody());
        } catch (Throwable) {
            $data = null;
        }

        $data = is_array($data) ? $data : [];

        if ($status >= 200 && $status < 300) {
            return $data;
        }

        $remote = is_string($data['message'] ?? null) ? $this->_scrub($data['message'], $token) : '';

        Craft::warning(sprintf('GitHub request %s %s answered %d: %s', $method, $logPath, $status, $remote), 'hiccup');

        if ($isPost && $status >= 500) {
            throw new IssueOutcomeUnknownException(Craft::t('hiccup', 'GitHub had a problem ({status}), so the issue may or may not have been created. Hiccup checks for it before filing another, so it’s safe to try again.', ['status' => $status]));
        }

        throw new IssueTrackerException($this->_refusal($status, $remote, $repository));
    }

    /**
     * Returns the message for a request GitHub refused, by its status.
     *
     * @param int $status The HTTP status.
     * @param string $remote GitHub's own message, already scrubbed, or empty.
     * @param string $repository The repository, as `owner/name`.
     * @return string
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _refusal(int $status, string $remote, string $repository): string
    {
        return match (true) {
            $status === 401 => Craft::t('hiccup', 'GitHub didn’t accept the token (401). It may have expired or been revoked. Check the GitHub token in Hiccup’s settings.'),
            $status === 403 => Craft::t('hiccup', 'GitHub refused access to {repository} (403). The token needs read and write access to Issues on it.', ['repository' => $repository])
                . ($remote === '' ? '' : ' ' . Craft::t('hiccup', 'GitHub said: {message}', ['message' => $remote])),
            $status === 404 => Craft::t('hiccup', 'GitHub couldn’t find {repository} (404). Check the repository name, and that the token can reach it.', ['repository' => $repository]),
            $status === 410 => Craft::t('hiccup', 'Issues are turned off for {repository} on GitHub (410).', ['repository' => $repository]),
            $status >= 500 => Craft::t('hiccup', 'GitHub had a problem ({status}). Try again in a while.', ['status' => $status]),
            $remote === '' => Craft::t('hiccup', 'GitHub refused the request ({status}).', ['status' => $status]),
            default => Craft::t('hiccup', 'GitHub refused the request ({status}): {message}', ['status' => $status, 'message' => $remote]),
        };
    }

    /**
     * Makes GitHub's error message safe to log and show.
     *
     * Keeps one line of at most 200 characters and blanks out the token and
     * anything shaped like a GitHub token.
     *
     * @param string $message GitHub's message.
     * @param string $token The token sent with the request.
     * @return string
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _scrub(string $message, string $token): string
    {
        $message = str_replace($token, '[token]', $message);
        $message = (string)preg_replace('/\b(?:gh[pousr]_|github_pat_)[A-Za-z0-9_]+/', '[token]', $message);
        $message = trim((string)preg_replace('/\s+/', ' ', $message));

        return mb_substr($message, 0, self::MAX_REMOTE_MESSAGE_LENGTH);
    }
}
