<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

use Carbon\CarbonImmutable;
use craft\helpers\Cp;
use craft\helpers\Db;
use craft\helpers\Json;
use craft\helpers\StringHelper;
use craft\services\Sites;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use johnhenry\hiccup\events\RegisterIssueTrackersEvent;
use johnhenry\hiccup\Hiccup;
use johnhenry\hiccup\issues\GitHubIssueTracker;
use johnhenry\hiccup\issues\IssueDraft;
use johnhenry\hiccup\issues\IssueOutcomeUnknownException;
use johnhenry\hiccup\issues\IssueTrackerException;
use johnhenry\hiccup\issues\PreviewMarkdown;
use johnhenry\hiccup\models\SettingsModel;
use johnhenry\hiccup\records\ErrorRecord;
use johnhenry\hiccup\services\Issues;
use johnhenry\hiccupcore\Status;
use markhuot\craftpest\factories\User as UserFactory;
use yii\base\Event;
use yii\web\ForbiddenHttpException;
use yii\web\MethodNotAllowedHttpException;

// ---------------------------------------------------------------------------
// What a GitHub issue can carry off the server, how GitHub's refusals read,
// the guard against filing an error's issue twice, the repository details
// the modal shows, and the preview. GitHub is a Guzzle mock handler: a test
// that sends a request it did not queue an answer for fails.
// ---------------------------------------------------------------------------

const ISSUE_SAFETY_TEST_TOKEN = 'github_pat_issueSafetyTest0123456789';

beforeEach(function() {
    // Craft memoizes the editable sites and the control panel's requested site
    // for the process. A request made here as an admin would otherwise add
    // `?site=` to every control panel URL in later tests.
    $this->editableSiteIds = new ReflectionProperty(Sites::class, '_editableSiteIds');
    $this->originalEditableSiteIds = $this->editableSiteIds->getValue(Craft::$app->getSites());
    $this->requestedSite = new ReflectionProperty(Cp::class, '_requestedSite');
    $this->originalRequestedSite = $this->requestedSite->getValue();
    $this->history = new ArrayObject();
    $this->responses = new MockHandler();
    $stack = HandlerStack::create($this->responses);
    $stack->push(Middleware::history($this->history));
    $tracker = new GitHubIssueTracker(fn() => new Client(['handler' => $stack]));
    $this->trackerListener = function(RegisterIssueTrackersEvent $event) use ($tracker) {
        $event->trackers[$tracker->handle()] = $tracker;
    };
    Event::on(Issues::class, Issues::EVENT_REGISTER_ISSUE_TRACKERS, $this->trackerListener);

    /** @var SettingsModel $settings */
    $settings = Hiccup::getInstance()->getSettings();
    $settings->githubEnabled = true;
    $settings->githubRepository = 'acme/site';
    $settings->githubToken = ISSUE_SAFETY_TEST_TOKEN;
    $settings->githubLabels = 'bug, hiccup';

    $this->issues = Hiccup::getInstance()->getIssues();
    $this->issues->forgetRepositoryInfo();
});

afterEach(function() {
    $this->editableSiteIds->setValue(Craft::$app->getSites(), $this->originalEditableSiteIds);
    $this->requestedSite->setValue(null, $this->originalRequestedSite);
    $this->issues->forgetRepositoryInfo();
    Craft::$app->getCache()->delete('hiccup:issue-pending:' . ($this->errorId ?? 0));
    Event::off(Issues::class, Issues::EVENT_REGISTER_ISSUE_TRACKERS, $this->trackerListener);
});

/**
 * Inserts an error row and returns its id.
 *
 * @param array<string, mixed> $attributes Column overrides.
 * @return int
 */
function issueSafetyTestError(array $attributes = []): int
{
    $now = Db::prepareDateForDb(CarbonImmutable::now('UTC'));

    Db::insert(ErrorRecord::tableName(), array_merge([
        'fingerprint' => sha1(StringHelper::randomString(20)),
        'class' => 'App\\Members\\MemberNotFoundException',
        'message' => 'Member 42 not found',
        'file' => 'modules/members/Foo.php',
        'line' => 12,
        'source' => 'web',
        'environment' => 'production',
        'status' => Status::UNRESOLVED,
        'count' => 3,
        'userCount' => 1,
        'firstSeen' => $now,
        'lastSeen' => $now,
        'lastFrames' => Json::encode([
            ['file' => 'modules/members/Bar.php', 'line' => 30, 'class' => 'App\\Members\\Bar', 'function' => 'find'],
        ]),
        'dateCreated' => $now,
        'dateUpdated' => $now,
        'uid' => StringHelper::UUID(),
    ], $attributes));

    $id = (int)Craft::$app->getDb()->getLastInsertID(ErrorRecord::tableName());
    test()->errorId = $id;

    return $id;
}

/**
 * Returns a JSON response for the mock handler.
 *
 * @param int $status The status code.
 * @param array<mixed> $body The JSON body.
 * @return Response
 */
function issueSafetyTestResponse(int $status, array $body): Response
{
    return new Response($status, ['Content-Type' => 'application/json'], Json::encode($body));
}

/**
 * Returns the message an issue create fails with, or null when it succeeds.
 *
 * @param int $id The error id.
 * @return array{class: string, message: string}|null
 */
function issueSafetyTestCreateFailure(int $id): ?array
{
    try {
        Hiccup::getInstance()->getIssues()->create($id, new IssueDraft('Title', 'Body', ['bug']));
    } catch (IssueTrackerException $e) {
        return ['class' => $e::class, 'message' => $e->getMessage()];
    }

    return null;
}

/**
 * Holds a hard-coded contact address and connection string for a quoted-code frame to point at.
 *
 * @return string[]
 */
function issueSafetyTestQuotedFixture(): array
{
    $contact = 'ops-team@example.org';
    $target = 'mysql://app:s3cretPassw0rd@db.example.org/shop?api_key=quotedKey123456';

    return [$contact, $target];
}

describe('The default title', function() {
    it('is the class and the message heading, with credentials and addresses masked', function() {
        $id = issueSafetyTestError([
            'message' => 'Login failed for jane.doe@example.com from https://shop.example.test/reset?token=abc123def456 with password=hunter2hunter2',
        ]);
        $title = $this->issues->draftFor($id)->title;

        expect($title)->toStartWith('MemberNotFoundException: Login failed for [email] from [url]')
            ->and($title)->not->toContain('@')
            ->and($title)->not->toContain('hunter2')
            ->and($title)->not->toContain('abc123def456')
            ->and($title)->not->toContain('example.test')
            ->and($title)->not->toContain("\n")
            ->and(mb_strlen($title))->toBeLessThanOrEqual(IssueDraft::MAX_TITLE_LENGTH);
    });

    it('is the class and location when the message cannot head the error', function() {
        $id = issueSafetyTestError(['message' => 'https://shop.example.test/account?email=jane@example.com']);

        expect($this->issues->draftFor($id)->title)->toBe('MemberNotFoundException in modules/members/Foo.php:12');
    });

    it('names a logged error by its category', function() {
        $id = issueSafetyTestError(['class' => 'log:payments', 'message' => 'Gateway timed out for jane@example.com', 'file' => '']);

        expect($this->issues->draftFor($id)->title)->toBe('Logged error in payments: Gateway timed out for [email]');
    });

    it('never quotes a path outside the project', function() {
        $id = issueSafetyTestError(['message' => '', 'file' => '/var/www/secret-client/lib/Thing.php', 'line' => 5]);

        expect($this->issues->draftFor($id)->title)->toBe('MemberNotFoundException in [path]/Thing.php:5');
    });
});

describe('What an issue body can hold', function() {
    it('keeps a path inside the project and cuts one outside it to its file name', function(string $stored, string $sent) {
        expect(Issues::outboundPath($stored))->toBe($sent);
    })->with([
        'project file' => ['modules/members/Foo.php', 'modules/members/Foo.php'],
        'template' => ['templates:_shop/cart.twig', 'templates:_shop/cart.twig'],
        'absolute' => ['/var/www/secret-client/lib/Thing.php', '[path]/Thing.php'],
        'climbs out' => ['../shared/lib/Thing.php', '[path]/Thing.php'],
        'climbs out midway' => ['modules/../../shared/Thing.php', '[path]/Thing.php'],
        'windows drive' => ['C:\\inetpub\\site\\Thing.php', '[path]/Thing.php'],
    ]);

    it('never names the server’s folders in the location, the frames or the previous exceptions', function() {
        $id = issueSafetyTestError([
            'file' => '/var/www/secret-client/lib/Thing.php',
            'lastFrames' => Json::encode([
                ['file' => 'modules/members/Bar.php', 'line' => 30, 'class' => 'App\\Members\\Bar', 'function' => 'find'],
            ]),
            'lastChain' => Json::encode([
                ['class' => 'PDOException', 'message' => 'Access denied for user deploy@10.0.0.4', 'file' => '/home/deploy/shared/Db.php', 'line' => 9],
            ]),
        ]);
        $body = $this->issues->draftFor($id, includeFrames: true, includeMessage: true)->body;

        expect($body)->toContain('`[path]/Thing.php:12`')
            ->and($body)->toContain('`[path]/Db.php:9`')
            ->and($body)->toContain('`modules/members/Bar.php:30`')
            ->and($body)->not->toContain('/var/www')
            ->and($body)->not->toContain('/home/deploy')
            ->and($body)->not->toContain('secret-client');
    });

    it('blanks addresses and masks credentials in quoted code', function() {
        $self = 'plugins/craft-hiccup/tests/Integration/IssueSafetyTest.php';
        $line = (new ReflectionFunction('issueSafetyTestQuotedFixture'))->getStartLine() + 2;
        $id = issueSafetyTestError([
            'file' => $self,
            'line' => $line,
            'lastFrames' => Json::encode([
                ['file' => $self, 'line' => $line, 'class' => null, 'function' => 'issueSafetyTestQuotedFixture'],
            ]),
        ]);
        $body = $this->issues->draftFor($id, includeCode: true)->body;

        expect($body)->toContain('### Code around the failing lines')
            ->and($body)->toContain('$contact = \'[email]\';')
            ->and($body)->not->toContain('ops-team@example.org')
            ->and($body)->not->toContain('s3cretPassw0rd')
            ->and($body)->not->toContain('quotedKey123456');
    });

    it('leaves the message, its addresses blanked, to the option that adds it', function() {
        $id = issueSafetyTestError(['message' => 'Member jane@example.com not found at https://shop.example.test/a?b=c']);
        $without = $this->issues->draftFor($id)->body;
        $with = $this->issues->draftFor($id, includeMessage: true)->body;

        expect($without)->not->toContain('Member [email]')
            ->and($with)->toContain('Member [email] not found at [url]')
            ->and($with)->not->toContain('jane@example.com')
            ->and($with)->not->toContain('shop.example.test');
    });
});

describe('Fitting a body under GitHub’s limit', function() {
    it('leaves a body that fits as it is', function() {
        expect(IssueDraft::fitBody("Short\nbody", 100))->toBe("Short\nbody");
    });

    it('cuts at a line end, closes an open fence and says so', function() {
        $body = "Intro\n\n````php\n" . str_repeat("echo 'line';\n", 50) . "````\n";
        $cut = IssueDraft::fitBody($body, 300);
        $fences = array_values(array_filter(explode("\n", $cut), fn(string $line) => str_starts_with($line, '````')));

        expect(mb_strlen($cut))->toBeLessThanOrEqual(300)
            ->and($cut)->toEndWith("\n\n" . IssueDraft::CUT_NOTE)
            ->and($fences)->toBe(['````php', '````'])
            ->and($cut)->toContain("echo 'line';\n````\n\n");
    });

    it('drafts a long body within the limit, with room for the marker', function() {
        $frames = [];

        for ($i = 0; $i < 100; $i++) {
            $frames[] = ['file' => 'modules/members/' . str_repeat('Deep', 60) . $i . '.php', 'line' => $i + 1, 'class' => 'App\\X', 'function' => 'f'];
        }

        $id = issueSafetyTestError([
            'message' => str_repeat('A very long message. ', 95),
            'lastFrames' => Json::encode($frames),
            'lastChain' => Json::encode(array_fill(0, 40, ['class' => 'RuntimeException', 'message' => str_repeat('Wrapped. ', 50), 'file' => 'modules/members/Foo.php', 'line' => 1])),
        ]);
        $draft = $this->issues->draftFor($id, includeFrames: true, includeMessage: true);

        expect(mb_strlen($draft->body))->toBeLessThanOrEqual(IssueDraft::MAX_BODY_LENGTH)
            ->and(mb_strlen($draft->body . "\n\n" . Issues::marker(StringHelper::UUID())))->toBeLessThanOrEqual(IssueDraft::GITHUB_MAX_BODY_LENGTH);
    });

    it('sends a body at the most a person can type under GitHub’s limit, marker included', function() {
        $id = issueSafetyTestError();
        $this->responses->append(issueSafetyTestResponse(201, ['number' => 3, 'html_url' => 'https://github.com/acme/site/issues/3']));

        $this->issues->create($id, new IssueDraft('Title', str_repeat('b', IssueDraft::MAX_BODY_LENGTH), []));
        $sent = Json::decode((string)$this->history[0]['request']->getBody())['body'];

        expect(mb_strlen($sent))->toBeLessThanOrEqual(IssueDraft::GITHUB_MAX_BODY_LENGTH)
            ->and(fn() => $this->issues->create($id, new IssueDraft('Title', str_repeat('b', IssueDraft::MAX_BODY_LENGTH + 1), [])))
            ->toThrow(IssueTrackerException::class);
    });
});

describe('GitHub refusing a create', function() {
    it('explains each refusal, and frees the error for another try', function(int $status, array $answer, string $message) {
        $id = issueSafetyTestError();
        $this->responses->append(issueSafetyTestResponse($status, $answer));

        $failure = issueSafetyTestCreateFailure($id);

        expect($failure)->toBe(['class' => IssueTrackerException::class, 'message' => $message])
            ->and($failure['message'])->not->toContain(ISSUE_SAFETY_TEST_TOKEN)
            ->and(Hiccup::getInstance()->getInbox()->getError($id)['issueTracker'])->toBeNull()
            ->and(Craft::$app->getCache()->get('hiccup:issue-pending:' . $id))->toBeFalse();
    })->with([
        '401' => [401, ['message' => 'Bad credentials ' . ISSUE_SAFETY_TEST_TOKEN], 'GitHub didn’t accept the token (401). It may have expired or been revoked. Check the GitHub token in Hiccup’s settings.'],
        '403' => [403, ['message' => 'Resource not accessible by personal access token'], 'GitHub refused access to acme/site (403). The token needs read and write access to Issues on it. GitHub said: Resource not accessible by personal access token'],
        '404' => [404, ['message' => 'Not Found'], 'GitHub couldn’t find acme/site (404). Check the repository name, and that the token can reach it.'],
        '410' => [410, ['message' => 'Issues are disabled for this repo'], 'Issues are turned off for acme/site on GitHub (410).'],
    ]);

    it('says a server error or a timeout may have filed the issue, and remembers to look for it', function(Closure $answer, string $message) {
        $id = issueSafetyTestError();
        $this->responses->append($answer());

        expect(issueSafetyTestCreateFailure($id))->toBe(['class' => IssueOutcomeUnknownException::class, 'message' => $message])
            ->and(Hiccup::getInstance()->getInbox()->getError($id)['issueTracker'])->toBeNull()
            ->and(Craft::$app->getCache()->get('hiccup:issue-pending:' . $id))->toBeInt();
    })->with([
        '502' => [fn() => issueSafetyTestResponse(502, ['message' => 'Bad gateway']), 'GitHub had a problem (502), so the issue may or may not have been created. Hiccup checks for it before filing another, so it’s safe to try again.'],
        'timeout' => [fn() => new ConnectException('Operation timed out after 10001 milliseconds', new Request('POST', 'https://api.github.com/repos/acme/site/issues')), 'GitHub didn’t answer in time, so the issue may or may not have been created. Hiccup checks for it before filing another, so it’s safe to try again.'],
    ]);

    it('links the issue a timed-out create filed instead of filing another', function() {
        $id = issueSafetyTestError();
        $uid = (string)(new \craft\db\Query())->select('uid')->from(ErrorRecord::tableName())->where(['id' => $id])->scalar();
        $this->responses->append(
            issueSafetyTestResponse(503, ['message' => 'Unavailable']),
            issueSafetyTestResponse(200, [
                ['number' => 40, 'html_url' => 'https://github.com/acme/site/pull/40', 'body' => Issues::marker($uid), 'pull_request' => ['url' => 'x']],
                ['number' => 39, 'html_url' => 'https://github.com/acme/site/issues/39', 'body' => 'Another error'],
                ['number' => 38, 'html_url' => 'https://github.com/acme/site/issues/38', 'body' => "Body\n\n" . Issues::marker($uid)],
            ]),
        );

        $first = issueSafetyTestCreateFailure($id);
        $issue = $this->issues->create($id, new IssueDraft('Title', 'Body', ['bug']));
        $search = $this->history[1]['request'];
        parse_str($search->getUri()->getQuery(), $query);

        expect($first['class'])->toBe(IssueOutcomeUnknownException::class)
            ->and($issue)->toBe(['number' => 38, 'url' => 'https://github.com/acme/site/issues/38'])
            ->and($this->history)->toHaveCount(2)
            ->and($search->getMethod())->toBe('GET')
            ->and($search->getUri()->getPath())->toBe('/repos/acme/site/issues')
            ->and($query)->toMatchArray(['state' => 'all', 'sort' => 'created', 'direction' => 'desc'])
            ->and((string)$search->getBody())->toBe('')
            ->and(Hiccup::getInstance()->getInbox()->getError($id)['issueNumber'])->toBe(38)
            ->and(Craft::$app->getCache()->get('hiccup:issue-pending:' . $id))->toBeFalse();
    });

    it('files the issue when the search finds none, with the marker in its body', function() {
        $id = issueSafetyTestError();
        $uid = (string)(new \craft\db\Query())->select('uid')->from(ErrorRecord::tableName())->where(['id' => $id])->scalar();
        $this->responses->append(
            new ConnectException('timed out', new Request('POST', 'https://api.github.com/repos/acme/site/issues')),
            issueSafetyTestResponse(200, []),
            issueSafetyTestResponse(201, ['number' => 41, 'html_url' => 'https://github.com/acme/site/issues/41']),
        );

        issueSafetyTestCreateFailure($id);
        $issue = $this->issues->create($id, new IssueDraft('Title', 'Body', ['bug']));

        expect($issue['number'])->toBe(41)
            ->and(array_map(fn(array $entry) => $entry['request']->getMethod(), $this->history->getArrayCopy()))->toBe(['POST', 'GET', 'POST'])
            ->and(Json::decode((string)$this->history[2]['request']->getBody())['body'])->toBe("Body\n\n" . Issues::marker($uid));
    });

    it('answers a create for an error that already has an issue with that issue, and asks GitHub nothing', function() {
        $id = issueSafetyTestError(['issueTracker' => 'github', 'issueNumber' => 5, 'issueUrl' => 'https://github.com/acme/site/issues/5', 'issueState' => 'open']);
        test()->actingAs(UserFactory::factory()->admin(true)->create());

        $this->postJson('actions/hiccup/issues/create', ['id' => $id, 'title' => 'T', 'body' => 'B', 'labels' => 'bug'])
            ->assertStatus(409)
            ->assertJson(['success' => false, 'number' => 5, 'url' => 'https://github.com/acme/site/issues/5', 'error' => 'This error already has issue #5.']);

        expect($this->history)->toHaveCount(0);
    });
});

describe('The repository details', function() {
    it('reads the visibility and labels with GET requests carrying only the token, and keeps them for an hour', function() {
        $this->responses->append(
            issueSafetyTestResponse(200, ['full_name' => 'acme/site', 'private' => true]),
            issueSafetyTestResponse(200, [['name' => 'bug'], ['name' => 'needs triage']]),
        );

        $first = $this->issues->repositoryInfo();
        $second = $this->issues->repositoryInfo();

        expect($first)->toBe(['repository' => 'acme/site', 'url' => 'https://github.com/acme/site', 'visibility' => 'private', 'labels' => ['bug', 'needs triage']])
            ->and($second)->toBe($first)
            ->and($this->history)->toHaveCount(2);

        foreach ($this->history as $entry) {
            expect($entry['request']->getMethod())->toBe('GET')
                ->and((string)$entry['request']->getBody())->toBe('')
                ->and($entry['request']->getHeaderLine('Authorization'))->toBe('Bearer ' . ISSUE_SAFETY_TEST_TOKEN);
        }

        expect((string)$this->history[0]['request']->getUri())->toBe('https://api.github.com/repos/acme/site')
            ->and((string)$this->history[1]['request']->getUri())->toBe('https://api.github.com/repos/acme/site/labels?per_page=100&page=1');
    });

    it('prefers GitHub’s visibility field, and reads public only from a repository GitHub says is not private', function(array $repository, ?string $visibility) {
        $this->responses->append(issueSafetyTestResponse(200, $repository), issueSafetyTestResponse(200, []));

        expect($this->issues->repositoryInfo()['visibility'])->toBe($visibility);
    })->with([
        'internal' => [['visibility' => 'internal', 'private' => true], 'internal'],
        'public' => [['private' => false], 'public'],
        'not said' => [['full_name' => 'acme/site'], null],
        'not a boolean' => [['private' => 'no'], null],
    ]);

    it('leaves the visibility and labels unknown when GitHub refuses, and asks again only after a while', function() {
        $this->responses->append(issueSafetyTestResponse(404, ['message' => 'Not Found']));

        $first = $this->issues->repositoryInfo();
        $second = $this->issues->repositoryInfo();

        expect($first)->toBe(['repository' => 'acme/site', 'url' => 'https://github.com/acme/site', 'visibility' => null, 'labels' => null])
            ->and($second)->toBe($first)
            ->and($this->history)->toHaveCount(1);
    });

    it('leaves the labels unknown when they can’t all be read', function() {
        $this->responses->append(issueSafetyTestResponse(200, ['private' => false]), issueSafetyTestResponse(403, ['message' => 'Forbidden']));

        expect($this->issues->repositoryInfo())->toMatchArray(['visibility' => 'public', 'labels' => null]);
    });

    it('serves them to someone who may create issues, and to no one else', function() {
        $this->responses->append(issueSafetyTestResponse(200, ['visibility' => 'public']), issueSafetyTestResponse(200, [['name' => 'bug']]));
        test()->actingAs(UserFactory::factory()->admin(true)->create());

        $this->http('get', 'actions/hiccup/issues/repository')
            ->addHeader('Accept', 'application/json')
            ->send()
            ->assertOk()
            ->assertJson(['success' => true, 'repository' => 'acme/site', 'visibility' => 'public', 'labels' => ['bug']]);

        Hiccup::getInstance()->getSettings()->githubEnabled = false;

        expect(fn() => $this->http('get', 'actions/hiccup/issues/repository')->addHeader('Accept', 'application/json')->send())
            ->toThrow(ForbiddenHttpException::class);
    });
});

describe('The preview', function() {
    it('renders Markdown with nothing in it able to run or load', function(string $markdown, array $contains, array $lacks) {
        $html = (new PreviewMarkdown())->parse($markdown);

        foreach ($contains as $text) {
            expect($html)->toContain($text);
        }

        foreach ($lacks as $text) {
            expect($html)->not->toContain($text);
        }
    })->with([
        'script block' => ["<script>alert(1)</script>", ['&lt;script&gt;alert(1)&lt;/script&gt;'], ['<script']],
        'html block' => ["<div onclick=\"x()\">hi</div>", ['&lt;div onclick=&quot;x()&quot;&gt;hi&lt;/div&gt;'], ['<div']],
        'inline html' => ['Text <img src=x onerror=alert(1)> more', ['&lt;img src=x onerror=alert(1)&gt;'], ['<img']],
        'image' => ['![logo](https://tracker.example.test/p.png)', ['Image: logo (https://tracker.example.test/p.png)'], ['<img', 'src=']],
        'script link' => ['[click](javascript:alert(1))', ['click'], ['javascript:', 'href']],
        'data link' => ['[click](data:text/html;base64,PHNjcmlwdD4=)', ['click'], ['data:', 'href']],
        'web link' => ['[docs](https://example.com/a?b=1&c=2)', ['<a href="https://example.com/a?b=1&amp;c=2" rel="noopener noreferrer" target="_blank">docs</a>'], []],
        'bare address' => ['See https://example.com/x', ['<a href="https://example.com/x" rel="noopener noreferrer" target="_blank">https://example.com/x</a>'], []],
        'code fence' => ["```php\n\$a = '<b>';\n```", ['<pre><code class="language-php">', '&lt;b&gt;'], ['<b>']],
        'code fence with a symbol language' => ["```c++\nx\n```", ['<pre><code class="language-c++">'], []],
        'code fence with a hostile language' => ["```\" onmouseover=\"alert(1)\nx\n```", ['<pre><code>x'], ['onmouseover', 'alert(1)']],
        'code fence with a tag as language' => ["```<img src=x onerror=alert(1)>\nx\n```", ['<pre><code>x'], ['<img', 'onerror']],
        'code fence with a long language' => ['```' . str_repeat('a', 31) . "\nx\n```", ['<pre><code>x'], ['language-']],
        'entity' => ['&copy; Acme', ['&copy; Acme'], ['&amp;copy;']],
        'marker' => [Issues::marker('abc'), ['&lt;!-- hiccup:error:abc --&gt;'], ['<!--']],
    ]);

    it('renders the posted body as a create would read it, and asks GitHub nothing', function() {
        $id = issueSafetyTestError();
        test()->actingAs(UserFactory::factory()->admin(true)->create());

        $response = $this->postJson('actions/hiccup/issues/preview', ['body' => "**Bold**\r\nline <b>x</b>"])
            ->assertOk()
            ->assertJson(['success' => true]);
        $this->http('get', 'actions/hiccup/issues/draft?id=' . $id . '&includeFrames=1&includeMessage=1&includeCode=1')
            ->addHeader('Accept', 'application/json')
            ->send()
            ->assertOk();

        expect(Json::decode($response->content)['html'])->toBe((new PreviewMarkdown())->parse(IssueDraft::fromPost('', "**Bold**\r\nline <b>x</b>", [])->body))
            ->and(Json::decode($response->content)['html'])->toContain('<strong>Bold</strong><br>')
            ->and($this->history)->toHaveCount(0)
            ->and(fn() => $this->http('get', 'actions/hiccup/issues/preview?body=x')->addHeader('Accept', 'application/json')->send())
            ->toThrow(MethodNotAllowedHttpException::class);
    });
});
