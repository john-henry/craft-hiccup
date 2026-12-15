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
use craft\services\UserPermissions;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use johnhenry\hiccup\controllers\ErrorsController;
use johnhenry\hiccup\controllers\IssuesController;
use johnhenry\hiccup\Hiccup;
use johnhenry\hiccup\events\RegisterIssueTrackersEvent;
use johnhenry\hiccup\issues\GitHubIssueTracker;
use johnhenry\hiccup\issues\IssueDraft;
use johnhenry\hiccup\issues\IssueTracker;
use johnhenry\hiccup\issues\IssueTrackerException;
use johnhenry\hiccup\models\SettingsModel;
use johnhenry\hiccup\records\ErrorRecord;
use johnhenry\hiccup\records\ErrorUserRecord;
use johnhenry\hiccup\services\Issues;
use johnhenry\hiccupcore\Status;
use yii\base\Event;
use yii\web\ForbiddenHttpException;

const ISSUES_TEST_TOKEN = 'github_pat_issuesTestSecret0123456789';

beforeEach(function() {
    $this->originalEdition = Craft::$app->edition;
    Craft::$app->edition = CmsEdition::Pro;

    // Granting through Craft's own service drops any handle missing from its
    // registered tree, so the grants come from a stand-in instead.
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
    $this->originalSettings = $settings->getAttributes();
    $settings->githubEnabled = true;
    $settings->githubRepository = 'acme/site';
    $settings->githubToken = ISSUES_TEST_TOKEN;
});

afterEach(function() {
    // The settings model outlives the test, and an error page rendered later
    // with GitHub still on would send a real request.
    $settings = Hiccup::getInstance()->getSettings();

    foreach ($this->originalSettings as $name => $value) {
        $settings->$name = $value;
    }

    Event::off(Issues::class, Issues::EVENT_REGISTER_ISSUE_TRACKERS, $this->trackerListener);
    Craft::$app->set('userPermissions', $this->originalPermissions);
    Craft::$app->edition = $this->originalEdition;
});

/**
 * Saves a non-admin user holding the given permissions.
 *
 * @param ArrayObject<int, string[]> $grants The stand-in permission store.
 * @param string[] $permissions The permission names.
 * @return User The saved user.
 */
function issuesTestUser(ArrayObject $grants, array $permissions): User
{
    $user = new User();
    $user->username = 'issues-test-' . StringHelper::randomString(10);
    $user->email = $user->username . '@example.test';

    expect(Craft::$app->getElements()->saveElement($user))->toBeTrue();

    $grants[$user->id] = array_merge(['accessCp', 'accessPlugin-hiccup'], $permissions);

    return $user;
}

/**
 * Inserts an error row and returns its id.
 *
 * @param array<string, mixed> $attributes Column overrides.
 * @return int The new error id.
 */
function issuesTestError(array $attributes = []): int
{
    $now = Db::prepareDateForDb(CarbonImmutable::now('UTC'));

    Db::insert(ErrorRecord::tableName(), array_merge([
        'fingerprint' => sha1(StringHelper::randomString(20)),
        'class' => 'App\\Members\\MemberNotFoundException',
        'message' => 'User jane@example.com not found',
        'file' => 'modules/members/Foo.php',
        'line' => 12,
        'source' => 'web',
        'url' => 'https://shop.example.org/account/orders?id=5',
        'environment' => 'production',
        'status' => Status::UNRESOLVED,
        'count' => 7,
        'userCount' => 1,
        'firstSeen' => $now,
        'lastSeen' => $now,
        'lastFrames' => Json::encode([
            ['file' => 'modules/members/Bar.php', 'line' => 30, 'class' => 'App\\Members\\Bar', 'function' => 'find'],
            ['file' => 'vendor/acme/lib/src/Thing.php', 'line' => 99, 'class' => 'Acme\\Thing', 'function' => 'run'],
        ]),
        'dateCreated' => $now,
        'dateUpdated' => $now,
        'uid' => StringHelper::UUID(),
    ], $attributes));

    return (int)Craft::$app->getDb()->getLastInsertID(ErrorRecord::tableName());
}

/**
 * Returns an error's UID.
 *
 * @param int $id The error id.
 * @return string
 */
function issuesTestUid(int $id): string
{
    return (string)(new \craft\db\Query())->select('uid')->from(ErrorRecord::tableName())->where(['id' => $id])->scalar();
}

/**
 * Returns a JSON response for the mock handler.
 *
 * @param int $status The status code.
 * @param array<string, mixed> $body The JSON body.
 * @return Response
 */
function issuesTestResponse(int $status, array $body): Response
{
    return new Response($status, ['Content-Type' => 'application/json'], Json::encode($body));
}

it('declares the create-issues permission under view', function() {
    expect(IssuesController::PERMISSION_CREATE_ISSUES)->toBe('hiccup:create-issues');

    $nested = [];

    foreach ($this->originalPermissions->getAllPermissions() as $group) {
        if (isset($group['permissions'][ErrorsController::PERMISSION_VIEW])) {
            $nested = array_keys($group['permissions'][ErrorsController::PERMISSION_VIEW]['nested']);
        }
    }

    expect($nested)->toContain(IssuesController::PERMISSION_CREATE_ISSUES);
});

it('validates the GitHub settings only when GitHub is enabled', function() {
    $settings = new SettingsModel();
    $settings->githubRepository = 'not a repo';
    expect($settings->validate())->toBeTrue();

    $settings->githubEnabled = true;
    expect($settings->validate())->toBeFalse()
        ->and($settings->getErrors())->toHaveKeys(['githubRepository', 'githubToken']);

    $settings->githubRepository = 'acme/site.name_2';
    $settings->githubToken = '$GITHUB_TOKEN';
    expect($settings->validate())->toBeTrue();
});

it('drafts an issue without user details or URLs', function() {
    $id = issuesTestError();
    $member = new User();
    $member->username = 'member-' . StringHelper::randomString(8);
    $member->email = $member->username . '@example.test';
    expect(Craft::$app->getElements()->saveElement($member))->toBeTrue();

    $now = Db::prepareDateForDb(CarbonImmutable::now('UTC'));
    Db::insert(ErrorUserRecord::tableName(), [
        'errorId' => $id,
        'userId' => $member->id,
        'count' => 1,
        'firstSeen' => $now,
        'lastSeen' => $now,
        'lastMethod' => 'GET',
        'lastUrl' => 'https://shop.example.org/account/orders',
    ]);

    $issues = Hiccup::getInstance()->getIssues();
    $draft = $issues->draftFor($id);

    expect($draft)->toBeInstanceOf(IssueDraft::class)
        ->and($draft->title)->toContain('MemberNotFoundException')
        ->and($draft->body)->toContain('App\\Members\\MemberNotFoundException')
        ->and($draft->body)->toContain('modules/members/Foo.php:12')
        ->and($draft->body)->toContain('modules/members/Bar.php:30')
        ->and($draft->body)->toContain('production')
        ->and($draft->body)->toMatch('/- \*\*Occurrences:\*\* \d+ in all, \d+ today, \d+ in the last 7 days, \d+ in the last 30 days \(UTC days\)/')
        ->and($draft->body)->toMatch('/\n- \*\*Signed-in users:\*\* \d+\n/')
        ->and($draft->body)->not->toContain('Users affected')
        ->and($draft->body)->toContain('hiccup/errors/' . $id)
        ->and($draft->body)->not->toContain('vendor/acme/lib')
        ->and($draft->body)->not->toContain('jane@example.com')
        ->and($draft->body)->not->toContain($member->email)
        ->and($draft->body)->not->toContain($member->username)
        ->and($draft->body)->not->toContain('shop.example.org')
        ->and($draft->body)->not->toContain('/account/orders')
        ->and($draft->labels)->toBe(['bug', 'hiccup']);

    $withoutFrames = $issues->draftFor($id, includeFrames: false);
    expect($withoutFrames->body)->not->toContain('modules/members/Bar.php');

    $withMessage = $issues->draftFor($id, includeMessage: true);
    expect($withMessage->body)->toContain('User [email] not found')
        ->and($withMessage->body)->not->toContain('jane@example.com')
        ->and($withMessage->body)->not->toContain($member->email);
});

it('creates one issue per error', function() {
    $id = issuesTestError();
    $this->responses->append(issuesTestResponse(201, ['number' => 42, 'html_url' => 'https://github.com/acme/site/issues/42']));

    $issues = Hiccup::getInstance()->getIssues();
    $result = $issues->create($id, new IssueDraft('Title here', 'Body here', ['bug']));

    expect($result)->toBe(['number' => 42, 'url' => 'https://github.com/acme/site/issues/42']);

    $request = $this->history[0]['request'];
    expect($request->getMethod())->toBe('POST')
        ->and((string)$request->getUri())->toBe('https://api.github.com/repos/acme/site/issues')
        ->and($request->getHeaderLine('Authorization'))->toBe('Bearer ' . ISSUES_TEST_TOKEN)
        ->and($request->getHeaderLine('Accept'))->toBe('application/vnd.github+json')
        ->and(Json::decode((string)$request->getBody()))->toBe([
            'title' => 'Title here',
            'body' => "Body here\n\n" . Issues::marker(issuesTestUid($id)),
            'labels' => ['bug'],
        ]);

    $error = Hiccup::getInstance()->getInbox()->getError($id);
    expect($error['issueTracker'])->toBe('github')
        ->and($error['issueNumber'])->toBe(42)
        ->and($error['issueUrl'])->toBe('https://github.com/acme/site/issues/42')
        ->and($error['issueState'])->toBe('open');

    $actions = array_column(Hiccup::getInstance()->getInbox()->getActivity($id), 'action');
    expect($actions)->toContain(Issues::ACTION_ISSUE_CREATED);

    expect(fn() => $issues->create($id, new IssueDraft('Again', 'Again', [])))
        ->toThrow(IssueTrackerException::class);
    expect($this->history)->toHaveCount(1);
});

it('refuses an edited draft over the length limits', function() {
    $id = issuesTestError();
    $issues = Hiccup::getInstance()->getIssues();

    expect(fn() => $issues->create($id, new IssueDraft(str_repeat('t', 257), 'Body', [])))->toThrow(IssueTrackerException::class)
        ->and(fn() => $issues->create($id, new IssueDraft('Title', str_repeat('b', 65537), [])))->toThrow(IssueTrackerException::class)
        ->and(fn() => $issues->create($id, new IssueDraft('Title', 'Body', array_fill(0, 11, 'x'))))->toThrow(IssueTrackerException::class)
        ->and(fn() => $issues->create($id, new IssueDraft('Title', 'Body', [str_repeat('l', 51)])))->toThrow(IssueTrackerException::class)
        ->and(fn() => $issues->create($id, new IssueDraft('  ', 'Body', [])))->toThrow(IssueTrackerException::class);

    expect($this->history)->toHaveCount(0);
});

it('refreshes issue state at most every 10 minutes', function() {
    $stale = Db::prepareDateForDb(CarbonImmutable::now('UTC')->subMinutes(11));
    $id = issuesTestError([
        'issueTracker' => 'github',
        'issueNumber' => 42,
        'issueUrl' => 'https://github.com/acme/site/issues/42',
        'issueState' => 'open',
        'issueCheckedAt' => $stale,
    ]);
    $this->responses->append(
        issuesTestResponse(200, ['state' => 'closed']),
        issuesTestResponse(200, ['state' => 'open']),
    );

    $issues = Hiccup::getInstance()->getIssues();

    expect($issues->refreshState($id))->toBe('closed')
        ->and($issues->refreshState($id))->toBe('closed')
        ->and($this->history)->toHaveCount(1)
        ->and((string)$this->history[0]['request']->getUri())->toBe('https://api.github.com/repos/acme/site/issues/42');

    Db::update(ErrorRecord::tableName(), ['issueCheckedAt' => $stale], ['id' => $id]);

    expect($issues->refreshState($id))->toBe('open')
        ->and($this->history)->toHaveCount(2)
        ->and(Hiccup::getInstance()->getInbox()->getError($id)['issueState'])->toBe('open');

    expect($issues->refreshState(issuesTestError()))->toBeNull();
});

it('reopens a closed issue', function() {
    $id = issuesTestError([
        'issueTracker' => 'github',
        'issueNumber' => 42,
        'issueUrl' => 'https://github.com/acme/site/issues/42',
        'issueState' => 'closed',
        'issueCheckedAt' => Db::prepareDateForDb(CarbonImmutable::now('UTC')),
    ]);
    $this->responses->append(issuesTestResponse(200, ['state' => 'open']));

    Hiccup::getInstance()->getIssues()->reopen($id);

    $request = $this->history[0]['request'];
    expect($request->getMethod())->toBe('PATCH')
        ->and((string)$request->getUri())->toBe('https://api.github.com/repos/acme/site/issues/42')
        ->and(Json::decode((string)$request->getBody()))->toBe(['state' => 'open'])
        ->and(Hiccup::getInstance()->getInbox()->getError($id)['issueState'])->toBe('open');
});

it('never puts the token in an error message', function() {
    $id = issuesTestError();
    // A 403 is the refusal whose message GitHub's own words are added to.
    $this->responses->append(
        issuesTestResponse(403, ['message' => 'Bad credentials for ' . ISSUES_TEST_TOKEN, 'documentation_url' => 'https://docs.github.com/rest']),
        issuesTestResponse(403, ['message' => 'Bad credentials for ' . ISSUES_TEST_TOKEN]),
    );

    // Held unflushed so every message the failure logs can be read back.
    $logger = Craft::getLogger();
    $flushInterval = $logger->flushInterval;
    $logger->flushInterval = PHP_INT_MAX;
    $before = count($logger->messages);
    $message = null;

    try {
        Hiccup::getInstance()->getIssues()->create($id, new IssueDraft('Title', 'Body', []));
    } catch (IssueTrackerException $e) {
        $message = $e->getMessage();
    } finally {
        $logger->flushInterval = $flushInterval;
    }

    $logged = [];

    foreach (array_slice($logger->messages, $before) as $entry) {
        $logged[] = is_string($entry[0]) ? $entry[0] : print_r($entry[0], true);
    }

    expect($logged)->not->toBeEmpty();

    expect($message)->not->toBeNull()
        ->and($message)->toContain('403')
        ->and($message)->toContain('Bad credentials')
        ->and($message)->not->toContain(ISSUES_TEST_TOKEN)
        ->and(implode("\n", $logged))->not->toContain(ISSUES_TEST_TOKEN)
        ->and(Hiccup::getInstance()->getInbox()->getError($id)['issueTracker'])->toBeNull();

    $this->actingAs(fn() => issuesTestUser($this->grants, [ErrorsController::PERMISSION_VIEW, IssuesController::PERMISSION_CREATE_ISSUES]));

    $response = $this->postJson('actions/hiccup/issues/create', ['id' => $id, 'title' => 'Title', 'body' => 'Body', 'labels' => 'bug'])
        ->assertStatus(400)
        ->assertJson(['success' => false]);

    expect($response->content)->not->toContain(ISSUES_TEST_TOKEN);
});

it('refuses to draft when GitHub is disabled or the user lacks create-issues', function() {
    $id = issuesTestError();

    $this->actingAs(fn() => issuesTestUser($this->grants, [ErrorsController::PERMISSION_VIEW]));
    expect(fn() => $this->http('get', 'actions/hiccup/issues/draft?id=' . $id)->addHeader('Accept', 'application/json')->send())
        ->toThrow(ForbiddenHttpException::class);
    expect(fn() => $this->postJson('actions/hiccup/issues/create', ['id' => $id, 'title' => 'T', 'body' => 'B']))
        ->toThrow(ForbiddenHttpException::class);

    $this->actingAs(fn() => issuesTestUser($this->grants, [ErrorsController::PERMISSION_VIEW, IssuesController::PERMISSION_CREATE_ISSUES]));
    $this->http('get', 'actions/hiccup/issues/draft?id=' . $id . '&includeMessage=1')
        ->addHeader('Accept', 'application/json')
        ->send()
        ->assertOk()
        ->assertJson(['success' => true])
        ->assertSee('modules/members/Foo.php:12');

    Hiccup::getInstance()->getSettings()->githubEnabled = false;
    expect(fn() => $this->http('get', 'actions/hiccup/issues/draft?id=' . $id)->addHeader('Accept', 'application/json')->send())
        ->toThrow(ForbiddenHttpException::class);
    expect(fn() => $this->postJson('actions/hiccup/issues/create', ['id' => $id, 'title' => 'T', 'body' => 'B']))
        ->toThrow(ForbiddenHttpException::class);

    expect($this->history)->toHaveCount(0);
});

it('creates an issue through the controller', function() {
    $id = issuesTestError();
    $this->responses->append(issuesTestResponse(201, ['number' => 7, 'html_url' => 'https://github.com/acme/site/issues/7']));
    $this->actingAs(fn() => issuesTestUser($this->grants, [ErrorsController::PERMISSION_VIEW, IssuesController::PERMISSION_CREATE_ISSUES]));

    $this->postJson('actions/hiccup/issues/create', [
        'id' => $id,
        'title' => 'Edited title',
        'body' => 'Edited body',
        'labels' => 'bug, , triage',
    ])
        ->assertOk()
        ->assertJson(['success' => true, 'number' => 7, 'url' => 'https://github.com/acme/site/issues/7']);

    expect(Json::decode((string)$this->history[0]['request']->getBody()))
        ->toBe(['title' => 'Edited title', 'body' => "Edited body\n\n" . Issues::marker(issuesTestUid($id)), 'labels' => ['bug', 'triage']]);
});

it('shows the issue buttons only when GitHub is enabled and the user may create issues', function() {
    $id = issuesTestError();
    $url = 'admin/hiccup/errors/' . $id;

    $this->actingAs(fn() => issuesTestUser($this->grants, [ErrorsController::PERMISSION_VIEW, IssuesController::PERMISSION_CREATE_ISSUES]));
    $this->get($url)
        ->assertOk()
        ->assertSee('Create GitHub issue')
        ->assertSee('Copy for AI');

    Hiccup::getInstance()->getSettings()->githubEnabled = false;
    $this->get($url)
        ->assertOk()
        ->assertDontSee('Create GitHub issue')
        ->assertSee('Copy for AI');

    Hiccup::getInstance()->getSettings()->githubEnabled = true;
    $this->actingAs(fn() => issuesTestUser($this->grants, [ErrorsController::PERMISSION_VIEW]));
    $this->get($url)
        ->assertOk()
        ->assertDontSee('Create GitHub issue')
        ->assertSee('Copy for AI');

    expect($this->history)->toHaveCount(0);
});

it('links to an existing issue and offers to reopen a closed one', function() {
    $id = issuesTestError([
        'issueTracker' => 'github',
        'issueNumber' => 42,
        'issueUrl' => 'https://github.com/acme/site/issues/42',
        'issueState' => 'closed',
        'issueCheckedAt' => Db::prepareDateForDb(CarbonImmutable::now('UTC')),
    ]);

    $this->actingAs(fn() => issuesTestUser($this->grants, [ErrorsController::PERMISSION_VIEW, IssuesController::PERMISSION_CREATE_ISSUES]));
    $this->get('admin/hiccup/errors/' . $id)
        ->assertOk()
        ->assertSee('View issue #42')
        ->assertSee('https://github.com/acme/site/issues/42')
        ->assertSee('Reopen issue')
        ->assertDontSee('Create GitHub issue');

    expect($this->history)->toHaveCount(0);
});

it('logs a failed state refresh without breaking the error page', function() {
    $id = issuesTestError([
        'issueTracker' => 'github',
        'issueNumber' => 42,
        'issueUrl' => 'https://github.com/acme/site/issues/42',
        'issueState' => 'open',
        'issueCheckedAt' => Db::prepareDateForDb(CarbonImmutable::now('UTC')->subMinutes(30)),
    ]);
    $this->responses->append(issuesTestResponse(500, ['message' => 'Server error']));

    $this->actingAs(fn() => issuesTestUser($this->grants, [ErrorsController::PERMISSION_VIEW]));
    $this->get('admin/hiccup/errors/' . $id)
        ->assertOk()
        ->assertSee('View issue #42');

    expect($this->history)->toHaveCount(1)
        ->and(Hiccup::getInstance()->getInbox()->getError($id)['issueState'])->toBe('open');
});

it('refuses a create while another request holds a fresh claim', function() {
    $id = issuesTestError([
        'issueTracker' => 'github',
        'issueCheckedAt' => Db::prepareDateForDb(CarbonImmutable::now('UTC')),
    ]);

    expect(fn() => Hiccup::getInstance()->getIssues()->create($id, new IssueDraft('Title', 'Body', [])))
        ->toThrow(IssueTrackerException::class, 'This error already has an issue.');
    expect($this->history)->toHaveCount(0);
});

it('takes over a claim abandoned for over a minute', function() {
    $id = issuesTestError([
        'issueTracker' => 'github',
        'issueCheckedAt' => Db::prepareDateForDb(CarbonImmutable::now('UTC')->subSeconds(61)),
    ]);
    // The abandoned create may have filed the issue, so GitHub is searched for it first.
    $this->responses->append(
        issuesTestResponse(200, []),
        issuesTestResponse(201, ['number' => 9, 'html_url' => 'https://github.com/acme/site/issues/9']),
    );

    $issue = Hiccup::getInstance()->getIssues()->create($id, new IssueDraft('Title', 'Body', []));

    expect($issue['number'])->toBe(9)
        ->and(Hiccup::getInstance()->getInbox()->getError($id)['issueNumber'])->toBe(9)
        ->and($this->history[0]['request']->getMethod())->toBe('GET')
        ->and($this->history[1]['request']->getMethod())->toBe('POST');
});

it('does not store an issue whose claim was taken over while it was being created', function() {
    $id = issuesTestError();
    $takenOverAt = Db::prepareDateForDb(CarbonImmutable::now('UTC')->addMinutes(2));

    // Stands in for a second request taking the claim over during the slow call.
    $this->responses->append(function() use ($id, $takenOverAt) {
        Db::update(ErrorRecord::tableName(), ['issueCheckedAt' => $takenOverAt], ['id' => $id]);

        return issuesTestResponse(201, ['number' => 11, 'html_url' => 'https://github.com/acme/site/issues/11']);
    });

    $issue = Hiccup::getInstance()->getIssues()->create($id, new IssueDraft('Title', 'Body', []));
    $error = Hiccup::getInstance()->getInbox()->getError($id);

    expect($issue)->toBe(['number' => 11, 'url' => 'https://github.com/acme/site/issues/11'])
        ->and($error['issueNumber'])->toBeNull()
        ->and($error['issueUrl'])->toBeNull()
        ->and($error['issueTracker'])->toBe('github')
        ->and($error['issueCheckedAt']->format('Y-m-d H:i:s'))->toBe($takenOverAt)
        ->and(array_column(Hiccup::getInstance()->getInbox()->getActivity($id), 'action'))->not->toContain(Issues::ACTION_ISSUE_CREATED);
});

it('leaves a claim that was taken over in place when its own create fails', function() {
    $id = issuesTestError();
    $takenOverAt = Db::prepareDateForDb(CarbonImmutable::now('UTC')->addMinutes(2));

    $this->responses->append(function() use ($id, $takenOverAt) {
        Db::update(ErrorRecord::tableName(), ['issueCheckedAt' => $takenOverAt], ['id' => $id]);

        return issuesTestResponse(502, ['message' => 'Bad gateway']);
    });

    expect(fn() => Hiccup::getInstance()->getIssues()->create($id, new IssueDraft('Title', 'Body', [])))
        ->toThrow(IssueTrackerException::class);

    $error = Hiccup::getInstance()->getInbox()->getError($id);
    expect($error['issueTracker'])->toBe('github')
        ->and($error['issueCheckedAt']->format('Y-m-d H:i:s'))->toBe($takenOverAt);
});

it('stores a tracker address only when it is https and fits the column', function(string $url, ?string $stored) {
    $id = issuesTestError();
    $fake = new class($url) implements IssueTracker {
        public function __construct(private string $url)
        {
        }

        public function handle(): string
        {
            return 'github';
        }

        public function createIssue(IssueDraft $draft): array
        {
            return ['number' => 5, 'url' => $this->url];
        }

        public function getIssueState(int $number): string
        {
            return 'open';
        }

        public function reopenIssue(int $number): void
        {
        }
    };
    $listener = function(RegisterIssueTrackersEvent $event) use ($fake) {
        $event->trackers['github'] = $fake;
    };
    Event::on(Issues::class, Issues::EVENT_REGISTER_ISSUE_TRACKERS, $listener);

    try {
        $issue = Hiccup::getInstance()->getIssues()->create($id, new IssueDraft('Title', 'Body', []));
    } finally {
        Event::off(Issues::class, Issues::EVENT_REGISTER_ISSUE_TRACKERS, $listener);
    }

    $error = Hiccup::getInstance()->getInbox()->getError($id);
    expect($issue['url'])->toBe($stored)
        ->and($error['issueNumber'])->toBe(5)
        ->and($error['issueUrl'])->toBe($stored);
})->with([
    'https' => ['https://tracker.example/issues/5', 'https://tracker.example/issues/5'],
    'javascript' => ['javascript:alert(1)', null],
    'http' => ['http://tracker.example/issues/5', null],
    'too long' => ['https://tracker.example/' . str_repeat('a', 500), null],
]);

it('rejects a repository that starts a part with a dot', function(string $repository) {
    $settings = new SettingsModel();
    $settings->githubEnabled = true;
    $settings->githubToken = '$GITHUB_TOKEN';
    $settings->githubRepository = $repository;

    expect($settings->validate())->toBeFalse()
        ->and($settings->getErrors())->toHaveKey('githubRepository');

    Hiccup::getInstance()->getSettings()->githubRepository = $repository;
    $tracker = Hiccup::getInstance()->getIssues()->getTracker('github');

    expect(fn() => $tracker->getIssueState(1))->toThrow(IssueTrackerException::class)
        ->and($this->history)->toHaveCount(0);
})->with(['../user', '../..', './site', '.acme/site', 'acme/..', 'acme/.', 'acme/.hidden']);

it('keeps mentions and Markdown in stored text inert', function() {
    $id = issuesTestError([
        'environment' => '@octocat',
        'message' => "# Heading\n@acme/team please look\n```\nbreakout",
    ]);

    $body = Hiccup::getInstance()->getIssues()->draftFor($id, includeMessage: true)->body;
    $lines = explode("\n", $body);
    $fences = array_values(array_keys(array_filter($lines, fn(string $line) => preg_match('/^`{4,}$/', $line) === 1)));
    $heading = array_search('# Heading', $lines, true);
    $mention = array_search('@acme/team please look', $lines, true);

    expect($body)->toContain('**Environment:** `@octocat`')
        ->and($fences)->toHaveCount(2)
        ->and($heading)->toBeGreaterThan($fences[0])->toBeLessThan($fences[1])
        ->and($mention)->toBeGreaterThan($fences[0])->toBeLessThan($fences[1]);
});

it('drafts over HTTP without the message unless asked', function() {
    $id = issuesTestError();
    $this->actingAs(fn() => issuesTestUser($this->grants, [ErrorsController::PERMISSION_VIEW, ErrorsController::PERMISSION_VIEW_USERS, IssuesController::PERMISSION_CREATE_ISSUES]));

    $response = $this->http('get', 'actions/hiccup/issues/draft?id=' . $id)
        ->addHeader('Accept', 'application/json')
        ->send()
        ->assertOk();
    $draft = Json::decode($response->content);

    expect($draft['body'])->not->toContain('jane@example.com')
        ->and($draft['message'])->toBe('User jane@example.com not found');
});

it('reopens an issue over HTTP for a user who may create issues', function() {
    $id = issuesTestError([
        'issueTracker' => 'github',
        'issueNumber' => 42,
        'issueUrl' => 'https://github.com/acme/site/issues/42',
        'issueState' => 'closed',
        'issueCheckedAt' => Db::prepareDateForDb(CarbonImmutable::now('UTC')),
    ]);
    $this->responses->append(issuesTestResponse(200, ['state' => 'open']));

    $this->actingAs(fn() => issuesTestUser($this->grants, [ErrorsController::PERMISSION_VIEW]));
    expect(fn() => $this->postJson('actions/hiccup/issues/reopen', ['id' => $id]))
        ->toThrow(ForbiddenHttpException::class);
    expect($this->history)->toHaveCount(0);

    $this->actingAs(fn() => issuesTestUser($this->grants, [ErrorsController::PERMISSION_VIEW, IssuesController::PERMISSION_CREATE_ISSUES]));
    $this->postJson('actions/hiccup/issues/reopen', ['id' => $id])
        ->assertOk()
        ->assertJson(['success' => true]);

    expect($this->history)->toHaveCount(1)
        ->and(Hiccup::getInstance()->getInbox()->getError($id)['issueState'])->toBe('open')
        ->and(array_column(Hiccup::getInstance()->getInbox()->getActivity($id), 'action'))->toContain(Issues::ACTION_ISSUE_REOPENED);
});

/**
 * Returns a database exception thrown in Yii's DB layer and called from a site module.
 *
 * @return Exception
 */
function issuesTestVendorException(): Exception
{
    $root = rtrim(str_replace('\\', '/', (string)Craft::getAlias('@root')), '/');
    $e = new yii\db\Exception('SQLSTATE[42S22]: Column not found');

    (new ReflectionProperty(Exception::class, 'file'))->setValue($e, $root . '/vendor/yiisoft/yii2/db/Schema.php');
    (new ReflectionProperty(Exception::class, 'line'))->setValue($e, 677);
    (new ReflectionProperty(Exception::class, 'trace'))->setValue($e, [
        ['file' => $root . '/vendor/yiisoft/yii2/db/Command.php', 'line' => 1320, 'class' => 'yii\db\Schema', 'function' => 'convertException'],
        ['file' => $root . '/modules/reports/ReportBuilder.php', 'line' => 88, 'class' => 'yii\db\Command', 'function' => 'queryAll'],
        ['file' => $root . '/vendor/craftcms/cms/src/web/Application.php', 'line' => 300, 'class' => 'reports\ReportBuilder', 'function' => 'build'],
    ]);

    return $e;
}

it('headlines a vendor throw by its in-app caller everywhere it is shown', function() {
    $id = Hiccup::getInstance()->getRecorder()->capture(issuesTestVendorException(), 'web');
    $plugin = Hiccup::getInstance();
    $error = $plugin->getInbox()->getError($id);
    $frames = $plugin->getInbox()->getFrames($id);
    $draft = $plugin->getIssues()->draftFor($id);
    $prompt = $plugin->getAiPrompt()->forError($id);

    expect($error['file'])->toBe('modules/reports/ReportBuilder.php')
        ->and((int)$error['line'])->toBe(88)
        ->and($draft->title)->toBe('Exception: SQLSTATE[42S22]: Column not found')
        ->and($draft->body)->toContain('- **Location:** `modules/reports/ReportBuilder.php:88`')
        ->and($draft->body)->not->toContain('Schema.php')
        ->and($prompt)->toContain('Location: `modules/reports/ReportBuilder.php:88`')
        ->and($frames)->toHaveCount(4)
        ->and($frames[0]['file'])->toBe('vendor/yiisoft/yii2/db/Schema.php')
        ->and($frames[0]['line'])->toBe(677)
        ->and($frames[0]['headline'])->toBeTrue()
        ->and($frames[0]['inApp'])->toBeFalse()
        ->and(array_column(array_slice($frames, 1), 'headline'))->toBe([false, false, false])
        ->and($frames[2]['file'])->toBe('modules/reports/ReportBuilder.php')
        ->and($frames[2]['inApp'])->toBeTrue();
});

it('renders the issue modal with a fixed header and footer around a scrolling body', function() {
    $id = issuesTestError();
    $this->actingAs(fn() => issuesTestUser($this->grants, [ErrorsController::PERMISSION_VIEW, IssuesController::PERMISSION_CREATE_ISSUES]));
    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;

    // libxml warns about HTML5 elements it does not know, such as <template>.
    $document = new DOMDocument();
    $previous = libxml_use_internal_errors(true);
    $document->loadHTML($html);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    $xpath = new DOMXPath($document);
    $modal = $xpath->query('//template[@id="hc-issue-template"]//form[contains(concat(" ", @class, " "), " hc-issue-modal ")]')->item(0);

    expect($modal)->not->toBeNull()
        ->and(str_contains(' ' . $modal->getAttribute('class') . ' ', ' modal '))->toBeTrue();

    $children = [];

    foreach ($modal->childNodes as $child) {
        if ($child instanceof DOMElement) {
            $children[] = $child->getAttribute('class');
        }
    }

    expect($children)->toBe(['header', 'body', 'footer'])
        ->and($xpath->query('./div[@class="footer"]//button[@type="submit"]', $modal)->length)->toBe(1)
        ->and($xpath->query('./div[@class="body"]//button[@type="submit"]', $modal)->length)->toBe(0)
        ->and($xpath->query('./div[@class="body"]//textarea[@name="body"]', $modal)->item(0)?->getAttribute('rows'))->toBe('12');

    $css = (string)file_get_contents(dirname(__DIR__, 2) . '/src/assets/dist/css/cp.css');
    $rule = function(string $selector) use ($css): string {
        preg_match('/(?:^|\})\s*' . preg_quote($selector, '/') . '\s*(?:,[^{]*)?\{([^}]*)\}/m', $css, $match);

        return preg_replace('/\s+/', ' ', $match[1] ?? '');
    };

    expect($rule('.modal.hc-issue-modal'))->toContain('display: flex')->toContain('flex-direction: column')
        ->and($rule('.hc-issue-modal > .body'))->toContain('overflow-y: auto')->toContain('min-height: 0')
        ->and($rule('.hc-issue-modal > .header'))->toContain('flex: none')
        ->and($rule('.hc-issue-modal textarea'))->toContain('resize: vertical');
});

it('locates a vendor-only error by its throw site, not the front controller', function() {
    $root = rtrim(str_replace('\\', '/', (string)Craft::getAlias('@root')), '/');
    // A web root outside the built-in entry script list, so only the
    // fingerprinter's @webroot wiring can exclude its index.php.
    $originalWebroot = Craft::getAlias('@webroot', false);
    $webroot = $root . '/html';
    Craft::setAlias('@webroot', $webroot);
    $e = new yii\base\InvalidConfigException('Bad config');

    (new ReflectionProperty(Exception::class, 'file'))->setValue($e, $root . '/vendor/craftcms/cms/src/services/Sites.php');
    (new ReflectionProperty(Exception::class, 'line'))->setValue($e, 300);
    (new ReflectionProperty(Exception::class, 'trace'))->setValue($e, [
        ['file' => $root . '/vendor/yiisoft/yii2/base/Application.php', 'line' => 384, 'class' => 'craft\services\Sites', 'function' => 'init'],
        ['file' => $webroot . '/index.php', 'line' => 12, 'class' => 'yii\base\Application', 'function' => 'run'],
    ]);

    try {
        $id = Hiccup::getInstance()->getRecorder()->capture($e, 'web');
    } finally {
        Craft::setAlias('@webroot', $originalWebroot === false ? null : $originalWebroot);
    }

    $inbox = Hiccup::getInstance()->getInbox();
    $error = $inbox->getError($id);
    $frames = $inbox->getFrames($id);

    expect($error['file'])->toBe('vendor/craftcms/cms/src/services/Sites.php')
        ->and((int)$error['line'])->toBe(300)
        ->and($frames[0]['headline'])->toBeTrue()
        ->and($frames[0]['file'])->toBe('vendor/craftcms/cms/src/services/Sites.php')
        ->and(end($frames)['file'])->toBe('html/index.php')
        ->and(end($frames)['inApp'])->toBeTrue();
});

it('locates a vendor throw with no site code by the vendor-installed plugin that called it', function() {
    $root = rtrim(str_replace('\\', '/', (string)Craft::getAlias('@root')), '/');
    $plugins = array_filter(
        Craft::$app->getPlugins()->getAllPlugins(),
        fn($plugin) => str_starts_with(str_replace('\\', '/', $plugin->getBasePath()), $root . '/vendor/'),
    );
    $plugin = $plugins['blitz'] ?? reset($plugins);

    if ($plugin === false) {
        $this->markTestSkipped('No plugin installed under vendor/ in the test install.');
    }

    // Synthetic frames under the plugin's real base path; nothing is written there.
    $base = rtrim(str_replace('\\', '/', $plugin->getBasePath()), '/');
    $relativeBase = substr($base, strlen($root) + 1);
    $e = new yii\db\Exception('SQLSTATE[42S22]: Column not found');

    (new ReflectionProperty(Exception::class, 'file'))->setValue($e, $root . '/vendor/yiisoft/yii2/db/Schema.php');
    (new ReflectionProperty(Exception::class, 'line'))->setValue($e, 677);
    (new ReflectionProperty(Exception::class, 'trace'))->setValue($e, [
        ['file' => $root . '/vendor/yiisoft/yii2/db/Command.php', 'line' => 1320, 'class' => 'yii\db\Schema', 'function' => 'convertException'],
        ['file' => $base . '/services/HiccupProbe.php', 'line' => 55, 'class' => 'yii\db\Command', 'function' => 'execute'],
        ['file' => $root . '/vendor/craftcms/cms/src/web/Application.php', 'line' => 300, 'class' => 'probe\Service', 'function' => 'run'],
        ['file' => $root . '/web/index.php', 'line' => 12, 'class' => 'yii\base\Application', 'function' => 'run'],
    ]);

    $id = Hiccup::getInstance()->getRecorder()->capture($e, 'web');
    $error = Hiccup::getInstance()->getInbox()->getError($id);

    expect($error['file'])->toBe($relativeBase . '/services/HiccupProbe.php')
        ->and((int)$error['line'])->toBe(55)
        ->and($error['plugin'])->toBe($plugin->handle)
        ->and(Hiccup::getInstance()->getIssues()->draftFor($id)->body)
        ->toContain('- **Location:** `' . $relativeBase . '/services/HiccupProbe.php:55`');
});

/**
 * Inserts an error whose in-app frames point at lines of this file, with a vendor frame between.
 *
 * @param int $line The in-app line the error is thrown on.
 * @return int The error id.
 */
function issuesTestCodeError(int $line): int
{
    $self = 'plugins/craft-hiccup/tests/Integration/IssuesTest.php';

    return issuesTestError([
        'file' => $self,
        'line' => $line,
        'lastFrames' => Json::encode([
            ['file' => 'vendor/craftcms/cms/src/Craft.php', 'line' => 36, 'class' => 'Craft', 'function' => 'boot'],
            ['file' => $self, 'line' => $line + 1, 'class' => null, 'function' => 'issuesTestCodeError'],
        ]),
    ]);
}

it('adds the code around each in-app line in a fenced block when asked, and never vendor code', function() {
    $fenceInSource = "```\n# Breakout heading"; $line = __LINE__;
    $id = issuesTestCodeError($line);
    $vendorLine = trim(file(CRAFT_BASE_PATH . '/vendor/craftcms/cms/src/Craft.php', FILE_IGNORE_NEW_LINES)[35]);

    $body = Hiccup::getInstance()->getIssues()->draftFor($id, includeCode: true)->body;
    $lines = explode("\n", $body);
    $marked = array_values(array_filter($lines, fn(string $text) => str_ends_with($text, '// <- failing line')));

    expect($body)->toContain('### Code around the failing lines')
        ->and($body)->toContain('`plugins/craft-hiccup/tests/Integration/IssuesTest.php:' . $line . '`')
        ->and($body)->toContain('````php')
        ->and($marked)->toHaveCount(2)
        ->and($marked[0])->toContain('$fenceInSource')
        ->and($body)->not->toContain($vendorLine);

    // The quoted source holds a run of three backticks, so its block opens with
    // four and the marked line sits between that opening and its closing.
    $open = array_search('````php', $lines, true);
    $close = array_search('````', array_slice($lines, $open + 1, null, true), true);
    $markedAt = array_search($marked[0], $lines, true);

    expect($open)->toBeInt()
        ->and($close)->toBeInt()
        ->and($markedAt)->toBeGreaterThan($open)->toBeLessThan($close);
});

it('leaves the code out when unticked, including over HTTP', function() {
    $line = __LINE__;
    $id = issuesTestCodeError($line);

    expect(Hiccup::getInstance()->getIssues()->draftFor($id, includeCode: false)->body)
        ->not->toContain('### Code around the failing lines')
        ->not->toContain('failing line');

    $this->actingAs(fn() => issuesTestUser($this->grants, [ErrorsController::PERMISSION_VIEW, IssuesController::PERMISSION_CREATE_ISSUES]));

    $off = Json::decode($this->http('get', 'actions/hiccup/issues/draft?id=' . $id . '&includeCode=0')
        ->addHeader('Accept', 'application/json')
        ->send()
        ->assertOk()
        ->content);
    $default = Json::decode($this->http('get', 'actions/hiccup/issues/draft?id=' . $id)
        ->addHeader('Accept', 'application/json')
        ->send()
        ->assertOk()
        ->content);
    $on = Json::decode($this->http('get', 'actions/hiccup/issues/draft?id=' . $id . '&includeCode=1')
        ->addHeader('Accept', 'application/json')
        ->send()
        ->assertOk()
        ->content);

    expect($off['body'])->not->toContain('### Code around the failing lines')
        ->and($default['body'])->not->toContain('### Code around the failing lines')
        ->and($on['body'])->toContain('### Code around the failing lines');
});

it('groups the diagnostic options with source code and the message unticked', function() {
    $html = Craft::$app->getView()->renderTemplate('hiccup/_issues/create-modal', [
        'repository' => 'acme/site',
        'limits' => ['title' => 256, 'body' => 65536],
    ], \craft\web\View::TEMPLATE_MODE_CP);
    $group = '//template[@id="hc-issue-template"]//*[@data-hc-issue-diagnostics][@role="group"]';

    expect(issuesTestXpath($html, $group . '/div[@class="heading"]/legend'))->toBe(['Diagnostic information'])
        ->and(issuesTestXpath($html, $group . '//input[@type="checkbox"]/@id'))->toBe(['hc-issue-frames', 'hc-issue-code', 'hc-issue-message'])
        ->and(issuesTestXpath($html, $group . '//input[@type="checkbox"][@checked]/@id'))->toBe(['hc-issue-frames'])
        ->and(issuesTestXpath($html, $group . '//label'))->toBe([
            'Include application stack frames',
            'Include surrounding source code',
            'Include original exception message',
        ])
        ->and(issuesTestXpath($html, '//*[@id="hc-issue-code-instructions"]'))->toBe(['Five lines either side of recorded application frames, read from the current files.'])
        ->and(issuesTestXpath($html, '//*[@id="hc-issue-message-instructions"]'))->toBe(['May contain personal or sensitive information.']);
});

/**
 * Holds hard-coded credentials for a quoted-code frame to point at.
 *
 * @return array<string, string>
 */
function issuesTestHardCodedSecrets(): array
{
    $apiKey = 'sk_live_quotedmarker1';

    return [
        'password' => 'quotedmarker2',
        'title' => 'Shown as written',
    ];
}



/**
 * Inserts an error whose in-app frames are the secrets fixture above and a line of config/general.php.
 *
 * @return int The error id.
 */
function issuesTestQuotedError(): int
{
    $self = 'plugins/craft-hiccup/tests/Integration/IssuesTest.php';
    $line = (new ReflectionFunction('issuesTestHardCodedSecrets'))->getStartLine() + 4;

    return issuesTestError([
        'file' => $self,
        'line' => $line,
        'lastFrames' => Json::encode([
            ['file' => 'config/general.php', 'line' => 16, 'class' => null, 'function' => '{closure}'],
        ]),
    ]);
}

it('masks hard-coded credentials in quoted code and never quotes a config file', function() {
    $configLine = trim(file(CRAFT_BASE_PATH . '/config/general.php', FILE_IGNORE_NEW_LINES)[15]);
    $body = Hiccup::getInstance()->getIssues()->draftFor(issuesTestQuotedError(), includeCode: true)->body;

    expect($body)->toContain("\$apiKey = '[masked]';")
        ->and($body)->toContain("'password' => '[masked]',")
        ->and($body)->toContain("'title' => 'Shown as written',")
        ->and($body)->not->toContain('quotedmarker')
        ->and($body)->toContain('`config/general.php:16` (code from config files is not quoted)')
        ->and($body)->not->toContain($configLine);
});

it('puts the chain and plugin version in the issue body', function() {
    $id = issuesTestError([
        'plugin' => 'hiccup',
        'lastContext' => Json::encode(['plugins' => ['hiccup' => '9.8.7']]),
        'lastChain' => Json::encode([
            ['class' => 'PDOException', 'message' => "@octocat issuechainmarker\n# Heading", 'file' => 'vendor/yiisoft/yii2/db/Connection.php', 'line' => 642],
        ]),
    ]);
    $issues = Hiccup::getInstance()->getIssues();

    $without = $issues->draftFor($id)->body;
    $with = $issues->draftFor($id, includeMessage: true)->body;

    expect($without)->toContain('- **Raised in:** `' . Hiccup::getInstance()->name . ' 9.8.7`')
        ->and($without)->not->toContain('**From:**')
        ->and($without)->toContain('### Caused by')
        ->and($without)->toContain('- `PDOException` (`vendor/yiisoft/yii2/db/Connection.php:642`)')
        ->and($without)->not->toContain('issuechainmarker')
        ->and($with)->toContain('- `PDOException`: `@octocat issuechainmarker # Heading` (`vendor/yiisoft/yii2/db/Connection.php:642`)')
        ->and(explode("\n", $with))->not->toContain('# Heading');
});

it('blanks emails and URLs in the messages it adds to the issue body', function() {
    $id = issuesTestError([
        'message' => 'Could not reach mysql://admin:hunter2@db.internal/craft for ops@example.com',
        'lastChain' => Json::encode([
            ['class' => 'PDOException', 'message' => 'SQLSTATE[HY000] mysql://user:pw@host/db for jane@example.com, see ``code``', 'file' => 'vendor/yiisoft/yii2/db/Connection.php', 'line' => 642],
        ]),
    ]);

    $body = Hiccup::getInstance()->getIssues()->draftFor($id, includeMessage: true)->body;

    expect($body)->toContain('Could not reach [url] for [email]')
        ->and($body)->toContain('- `PDOException`: ``` SQLSTATE[HY000] [url] for [email], see ``code`` ``` (`vendor/yiisoft/yii2/db/Connection.php:642`)')
        ->and($body)->not->toContain('user:pw')
        ->and($body)->not->toContain('hunter2')
        ->and($body)->not->toContain('db.internal')
        ->and($body)->not->toContain('ops@example.com')
        ->and($body)->not->toContain('jane@example.com');
});

it('keeps the issue body under the size limit by leaving out frames, then previous exceptions', function() {
    $frames = [];

    for ($i = 0; $i < 400; $i++) {
        $frames[] = ['file' => 'modules/' . str_repeat('deep/', 40) . 'Frame' . $i . '.php', 'line' => $i + 1, 'class' => null, 'function' => 'f'];
    }

    $chain = [];

    for ($i = 0; $i < 5; $i++) {
        $chain[] = ['class' => 'RuntimeException', 'message' => str_repeat('m', 400), 'file' => 'modules/Chain' . $i . '.php', 'line' => 1];
    }

    $id = issuesTestError(['lastFrames' => Json::encode($frames), 'lastChain' => Json::encode($chain)]);

    $draft = Hiccup::getInstance()->getIssues()->draftFor($id, includeMessage: true, includeCode: false);

    expect(mb_strlen($draft->body))->toBeLessThanOrEqual(IssueDraft::MAX_BODY_LENGTH)
        ->and($draft->validate())->toBeNull()
        ->and($draft->body)->toContain('more not listed')
        ->and(substr_count($draft->body, 'modules/Chain'))->toBe(5)
        ->and($draft->body)->toContain('Frame0.php')
        ->and($draft->body)->not->toContain('Frame399.php');
});

/**
 * Returns the text, or the attribute value, of the nodes an XPath query matches in an HTML page.
 *
 * @param string $html The page.
 * @param string $query The XPath query.
 * @return string[]
 */
function issuesTestXpath(string $html, string $query): array
{
    $document = new DOMDocument();
    libxml_use_internal_errors(true);
    $document->loadHTML($html);
    libxml_clear_errors();

    return array_map(
        fn(DOMNode $node) => trim(preg_replace('/\s+/', ' ', $node->textContent)),
        iterator_to_array((new DOMXPath($document))->query($query)),
    );
}

it('puts decorative Craft icons on the header buttons and keeps their names', function() {
    $id = issuesTestError();
    $this->actingAs(fn() => issuesTestUser($this->grants, [ErrorsController::PERMISSION_VIEW, ErrorsController::PERMISSION_MANAGE, IssuesController::PERMISSION_CREATE_ISSUES]));

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;
    $copy = '//button[@data-hc-copy-ai]';
    $create = '//button[@data-hc-create-issue]';
    $snooze = '//button[@aria-controls="hc-snooze-menu"]';

    expect(issuesTestXpath($html, $copy))->toBe(['Copy for AI'])
        ->and(issuesTestXpath($html, $copy . '//*[contains(@class, "cp-icon")]/*[local-name()="svg"]/@aria-hidden'))->toBe(['true'])
        ->and(issuesTestXpath($html, $copy . '/@data-error-id'))->toBe([(string)$id])
        ->and(issuesTestXpath($html, $create))->toBe(['Create GitHub issue'])
        ->and(issuesTestXpath($html, $create . '/@aria-haspopup'))->toBe(['dialog'])
        ->and(issuesTestXpath($html, $create . '//*[contains(@class, "cp-icon")]/*[local-name()="svg"]/@aria-hidden'))->toBe(['true'])
        // The brand icon's own viewBox, so the brands set, not a fallback, was read.
        ->and($html)->toMatch('/data-hc-create-issue[^>]*>.*?viewBox="0 0 496 512".*?<\/button>/s')
        ->and(issuesTestXpath($html, $snooze))->toBe(['Snooze'])
        ->and(issuesTestXpath($html, $snooze . '//*[contains(@class, "cp-icon")]/*[local-name()="svg"]/@aria-hidden'))->toBe(['true'])
        // Craft.ui.createButton's icon markup, so Craft's own CSS spaces icon and label.
        ->and(issuesTestXpath($html, $copy . '/div[@class="inline-flex gap-xs"]/div[@class="cp-icon"]/following-sibling::div[@class="label"]'))->toBe(['Copy for AI'])
        ->and(issuesTestXpath($html, $create . '/div[@class="inline-flex gap-xs"]/div[@class="cp-icon"]/following-sibling::div[@class="label"]'))->toBe(['Create GitHub issue'])
        ->and(issuesTestXpath($html, $snooze . '/div[@class="label"]/span[@class="inline-flex gap-xs"]/span[@class="cp-icon"]'))->toHaveCount(1);
});

it('puts the GitHub icon on View issue and keeps its name', function() {
    $id = issuesTestError([
        'issueTracker' => 'github',
        'issueNumber' => 42,
        'issueUrl' => 'https://github.com/acme/site/issues/42',
        'issueState' => 'open',
        'issueCheckedAt' => Db::prepareDateForDb(CarbonImmutable::now('UTC')),
    ]);
    $this->actingAs(fn() => issuesTestUser($this->grants, [ErrorsController::PERMISSION_VIEW]));

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;
    $link = '//a[@href="https://github.com/acme/site/issues/42"][contains(@class, "btn")]';

    expect(issuesTestXpath($html, $link))->toBe(['View issue #42 (opens in a new tab)'])
        ->and(issuesTestXpath($html, $link . '//*[contains(@class, "cp-icon")]/*[local-name()="svg"]/@aria-hidden'))->toBe(['true'])
        ->and(issuesTestXpath($html, $link . '/div[@class="inline-flex gap-xs"]/div[@class="cp-icon"]'))->toHaveCount(1);
});

it('renders the modal labels as a selectize chip field starting from the settings labels', function() {
    $id = issuesTestError();
    Hiccup::getInstance()->getSettings()->githubLabels = 'bug, hiccup, <b>triage</b>';
    $this->actingAs(fn() => issuesTestUser($this->grants, [ErrorsController::PERMISSION_VIEW, IssuesController::PERMISSION_CREATE_ISSUES]));

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;
    // The modal lives in a <template>, whose content DOMDocument still parses as ordinary markup.
    $select = '//template[@id="hc-issue-template"]//select[@id="hc-issue-labels"]';

    expect(issuesTestXpath($html, $select . '/@multiple'))->toHaveCount(1)
        ->and(issuesTestXpath($html, $select . '/@name'))->toBe(['labels[]'])
        ->and(issuesTestXpath($html, $select . '/option[@selected]'))->toBe(['bug', 'hiccup', '<b>triage</b>'])
        ->and(Json::decode(issuesTestXpath($html, $select . '/@data-hc-selectize')[0] ?? '{}'))->toBe(['create' => true, 'createOnBlur' => true])
        ->and($html)->not->toContain('<b>triage</b>')
        ->and(issuesTestXpath($html, '//template[@id="hc-issue-template"]//*[@id="hc-issue-labels-instructions"]'))
        ->toBe(['Press Enter or type a comma to add a label.'])
        ->and(issuesTestXpath($html, '//template[@id="hc-issue-template"]//p[@data-hc-issue-labels-note][@hidden]'))->toHaveCount(1);
});

it('creates an issue from labels posted as an array, dropping blanks and repeats', function() {
    $id = issuesTestError();
    $this->responses->append(issuesTestResponse(201, ['number' => 8, 'html_url' => 'https://github.com/acme/site/issues/8']));
    $this->actingAs(fn() => issuesTestUser($this->grants, [ErrorsController::PERMISSION_VIEW, IssuesController::PERMISSION_CREATE_ISSUES]));

    $this->postJson('actions/hiccup/issues/create', [
        'id' => $id,
        'title' => 'Title',
        'body' => 'Body',
        'labels' => ['bug', ' triage ', 'bug', ''],
    ])
        ->assertOk()
        ->assertJson(['success' => true, 'number' => 8]);

    expect(Json::decode((string)$this->history[0]['request']->getBody())['labels'])->toBe(['bug', 'triage']);
});

it('refuses more than ten labels, or a label over fifty characters, with the existing message', function(array $labels, string $message) {
    $id = issuesTestError();
    $this->actingAs(fn() => issuesTestUser($this->grants, [ErrorsController::PERMISSION_VIEW, IssuesController::PERMISSION_CREATE_ISSUES]));

    $response = $this->postJson('actions/hiccup/issues/create', ['id' => $id, 'title' => 'Title', 'body' => 'Body', 'labels' => $labels]);

    expect($response->json()['success'] ?? null)->toBeFalse()
        ->and($response->json()['error'] ?? '')->toBe($message)
        ->and($this->history)->toHaveCount(0);
})->with([
    'eleven labels' => [array_map(fn(int $n) => 'label-' . $n, range(1, 11)), 'An issue can have at most 10 labels.'],
    'a long label' => [[str_repeat('x', 51)], 'Each label must be 1 to 50 characters.'],
]);

it('reads posted labels as strings only, splitting on commas', function(mixed $posted, array $expected) {
    expect(IssueDraft::labelsFromPost($posted))->toBe($expected);
})->with([
    // A comma always ends a label: the setting is stored comma separated and the chip fields use it as the delimiter.
    'an item with a comma' => [['a,b'], ['a', 'b']],
    'a comma string' => ['bug, triage , bug', ['bug', 'triage']],
    'a nested array' => [['bug', ['x', 'y'], 'triage'], ['bug', 'triage']],
    'a boolean item' => [['bug', true, false], ['bug']],
    'a number item' => [['bug', 7], ['bug']],
    'a boolean' => [true, []],
    'null' => [null, []],
]);

it('creates an issue with only the string labels from a nested array post', function() {
    $id = issuesTestError();
    $this->responses->append(issuesTestResponse(201, ['number' => 9, 'html_url' => 'https://github.com/acme/site/issues/9']));
    $this->actingAs(fn() => issuesTestUser($this->grants, [ErrorsController::PERMISSION_VIEW, IssuesController::PERMISSION_CREATE_ISSUES]));

    $this->postJson('actions/hiccup/issues/create', [
        'id' => $id,
        'title' => 'Title',
        'body' => 'Body',
        'labels' => ['bug', ['nested' => 'x'], 'a,b'],
    ])
        ->assertOk()
        ->assertJson(['success' => true, 'number' => 9]);

    expect(Json::decode((string)$this->history[0]['request']->getBody())['labels'])->toBe(['bug', 'a', 'b']);
});

it('leaves Craft\'s inline selectize set-up out of the modal template, which the page script sets up itself', function() {
    $id = issuesTestError();
    $this->actingAs(fn() => issuesTestUser($this->grants, [ErrorsController::PERMISSION_VIEW, IssuesController::PERMISSION_CREATE_ISSUES]));

    $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;

    expect(issuesTestXpath($html, '//template[@id="hc-issue-template"]//select[@id="hc-issue-labels"]/@name'))->toBe(['labels[]'])
        ->and($html)->not->toContain('const id = "hc-issue-labels"');
});

it('keeps the modals a flex column over the inline display Garnish writes on fade-in', function() {
    $css = (string)file_get_contents(dirname(__DIR__, 2) . '/src/assets/dist/css/cp.css');

    // The flex column keeps the footer on screen, and only !important beats the inline display Garnish writes.
    expect($css)->toMatch('/\.modal\.hc-issue-modal,\s*\.modal\.hc-copy-modal,\s*\.modal\.hc-resolve-modal \{\s*display: flex !important;/');
});

it('keeps Hiccup in the issue body when the plugin is renamed', function() {
    Hiccup::getInstance()->getSettings()->pluginName = 'Site Problems';
    $id = issuesTestError();

    $draft = Hiccup::getInstance()->getIssues()->draftFor($id);

    expect($draft->body)->toContain('Hiccup recorded this error on')
        ->and($draft->body)->toContain('**In Hiccup:**')
        ->and($draft->title . $draft->body)->not->toContain('Site Problems');
});

describe('The inbox issue chip and filter', function() {
    it('reads the issue columns for each row, with the state as open, closed or null', function() {
        $open = issuesTestError(['issueTracker' => 'github', 'issueNumber' => 12, 'issueUrl' => 'https://github.com/acme/site/issues/12', 'issueState' => 'open']);
        $closed = issuesTestError(['issueTracker' => 'github', 'issueNumber' => 13, 'issueUrl' => 'https://github.com/acme/site/issues/13', 'issueState' => 'closed']);
        $odd = issuesTestError(['issueTracker' => 'github', 'issueNumber' => 14, 'issueUrl' => 'javascript:alert(1)', 'issueState' => 'merged']);
        $none = issuesTestError();

        $rows = array_column(Hiccup::getInstance()->getInbox()->getPage('all', '', 1)['errors'], null, 'id');

        expect($rows[$open])->toMatchArray(['issueNumber' => 12, 'issueState' => 'open', 'issueLink' => 'https://github.com/acme/site/issues/12'])
            ->and($rows[$closed])->toMatchArray(['issueNumber' => 13, 'issueState' => 'closed'])
            ->and($rows[$odd])->toMatchArray(['issueNumber' => 14, 'issueState' => null, 'issueLink' => null])
            ->and($rows[$none])->toMatchArray(['issueNumber' => null, 'issueState' => null, 'issueLink' => null]);
    });

    it('shows a chip linking to an open issue, outside the error link, with its full name', function() {
        issuesTestError(['issueTracker' => 'github', 'issueNumber' => 12, 'issueUrl' => 'https://github.com/acme/site/issues/12', 'issueState' => 'open']);
        $this->actingAs(fn() => issuesTestUser($this->grants, [ErrorsController::PERMISSION_VIEW]));

        $html = $this->get('admin/hiccup/all')->assertOk()->content;
        $chip = '//a[contains(@class, "hc-chip--issue")]';

        expect(issuesTestXpath($html, $chip . '/@href'))->toBe(['https://github.com/acme/site/issues/12'])
            ->and(issuesTestXpath($html, $chip . '/@target'))->toBe(['_blank'])
            ->and(issuesTestXpath($html, $chip . '/@rel'))->toBe(['noopener noreferrer'])
            ->and(issuesTestXpath($html, $chip . '/@class'))->toBe(['hc-chip hc-chip--issue'])
            ->and(issuesTestXpath($html, $chip . '/span[@aria-hidden="true"][not(@class)]'))->toBe(['#12'])
            ->and(issuesTestXpath($html, $chip . '/span[@class="visually-hidden"]'))->toBe(['GitHub issue #12 (open) (opens in a new tab)'])
            ->and(issuesTestXpath($html, $chip . '/span[@class="hc-chip-icon"][*[local-name()="svg"]]/@aria-hidden'))->toBe(['true'])
            ->and(issuesTestXpath($html, $chip . '/ancestor::a'))->toBe([])
            ->and(issuesTestXpath($html, $chip . '/preceding-sibling::a/@href')[0])->toContain('hiccup/errors/');
    });

    it('mutes the chip of a closed issue and says so', function() {
        issuesTestError(['issueTracker' => 'github', 'issueNumber' => 13, 'issueUrl' => 'https://github.com/acme/site/issues/13', 'issueState' => 'closed']);
        $this->actingAs(fn() => issuesTestUser($this->grants, [ErrorsController::PERMISSION_VIEW]));

        $html = $this->get('admin/hiccup/all')->assertOk()->content;
        $chip = '//a[contains(@class, "hc-chip--issue")]';

        expect(issuesTestXpath($html, $chip . '/@class'))->toBe(['hc-chip hc-chip--issue hc-chip--issue-closed'])
            ->and(issuesTestXpath($html, $chip . '/span[@aria-hidden="true"][not(@class)]'))->toBe(['#13 closed'])
            ->and(issuesTestXpath($html, $chip . '/span[@class="visually-hidden"]'))->toBe(['GitHub issue #13 (closed) (opens in a new tab)']);
    });

    it('names the plugin in the muted line rather than a chip, and keeps the status code chip', function() {
        issuesTestError(['plugin' => 'module:members', 'statusCode' => 404]);
        $this->actingAs(fn() => issuesTestUser($this->grants, [ErrorsController::PERMISSION_VIEW]));

        $html = $this->get('admin/hiccup/all')->assertOk()->content;

        expect(issuesTestXpath($html, '//span[contains(@class, "hc-chip--plugin")]'))->toBe([])
            ->and(issuesTestXpath($html, '//*[@data-hc-row-line]')[0] ?? '')->toContain(' · Raised in Module: members · ')
            ->and(issuesTestXpath($html, '//span[@class="hc-chip"]'))->toBe(['404']);
    });

    it('escapes the issue address in the chip', function() {
        $url = 'https://github.com/acme/site/issues/12?x="><script>alert(1)</script>';
        issuesTestError(['issueTracker' => 'github', 'issueNumber' => 12, 'issueUrl' => $url, 'issueState' => 'open']);
        $this->actingAs(fn() => issuesTestUser($this->grants, [ErrorsController::PERMISSION_VIEW]));

        $html = $this->get('admin/hiccup/all')->assertOk()->content;

        expect(issuesTestXpath($html, '//a[contains(@class, "hc-chip--issue")]/@href'))->toBe([$url])
            ->and($html)->not->toContain('<script>alert(1)</script>');
    });

    it('shows no chip without an issue number', function() {
        issuesTestError();
        issuesTestError(['issueTracker' => 'github', 'issueNumber' => null, 'issueUrl' => 'https://github.com/acme/site/issues/15']);
        $this->actingAs(fn() => issuesTestUser($this->grants, [ErrorsController::PERMISSION_VIEW]));

        $html = $this->get('admin/hiccup/all')->assertOk()->content;

        expect(issuesTestXpath($html, '//*[contains(@class, "hc-chip--issue")]'))->toBe([]);
    });

    it('shows a plain chip, not a link, when the issue address is not https', function(?string $state, string $visible, string $name) {
        issuesTestError(['issueTracker' => 'github', 'issueNumber' => 14, 'issueUrl' => 'javascript:alert(1)', 'issueState' => $state]);
        $this->actingAs(fn() => issuesTestUser($this->grants, [ErrorsController::PERMISSION_VIEW]));

        $html = $this->get('admin/hiccup/all')->assertOk()->content;
        $chip = '//span[contains(@class, "hc-chip--issue")]';

        expect(issuesTestXpath($html, '//a[contains(@class, "hc-chip--issue")]'))->toBe([])
            ->and(issuesTestXpath($html, $chip . '/@href | ' . $chip . '/@target | ' . $chip . '/@rel'))->toBe([])
            ->and(issuesTestXpath($html, $chip . '/span[@aria-hidden="true"][not(@class)]'))->toBe([$visible])
            ->and(issuesTestXpath($html, $chip . '/span[@class="visually-hidden"]'))->toBe([$name])
            ->and($html)->not->toContain('javascript:alert(1)');
    })->with([
        'open' => ['open', '#14', 'GitHub issue #14 (open)'],
        'closed' => ['closed', '#14 closed', 'GitHub issue #14 (closed)'],
        'unknown state' => [null, '#14', 'GitHub issue #14'],
    ]);

    it('names a chip without a state just by its number', function() {
        issuesTestError(['issueTracker' => 'github', 'issueNumber' => 16, 'issueUrl' => 'https://github.com/acme/site/issues/16', 'issueState' => null]);
        $this->actingAs(fn() => issuesTestUser($this->grants, [ErrorsController::PERMISSION_VIEW]));

        $html = $this->get('admin/hiccup/all')->assertOk()->content;
        $chip = '//a[contains(@class, "hc-chip--issue")]';

        expect(issuesTestXpath($html, $chip . '/@class'))->toBe(['hc-chip hc-chip--issue'])
            ->and(issuesTestXpath($html, $chip . '/span[@aria-hidden="true"][not(@class)]'))->toBe(['#16'])
            ->and(issuesTestXpath($html, $chip . '/span[@class="visually-hidden"]'))->toBe(['GitHub issue #16 (opens in a new tab)']);
    });

    it('filters by whether an error has an issue and counts both on the tab', function() {
        $with = issuesTestError(['issueTracker' => 'github', 'issueNumber' => 12, 'issueUrl' => 'https://github.com/acme/site/issues/12', 'issueState' => 'open']);
        $without = issuesTestError();
        $resolvedWith = issuesTestError(['issueTracker' => 'github', 'issueNumber' => 13, 'issueUrl' => 'https://github.com/acme/site/issues/13', 'issueState' => 'closed', 'status' => Status::RESOLVED]);
        $inbox = Hiccup::getInstance()->getInbox();

        $ids = fn(string $tab, ?string $filter) => array_map(
            fn(array $error) => (int)$error['id'],
            $inbox->getPage($tab, '', 1, githubIssue: $filter)['errors'],
        );

        expect($ids('all', 'has'))->toEqualCanonicalizing([$with, $resolvedWith])
            ->and($ids('all', 'none'))->toBe([$without])
            ->and($ids('all', null))->toEqualCanonicalizing([$with, $without, $resolvedWith])
            ->and($ids('unresolved', 'has'))->toBe([$with])
            ->and($inbox->getIssueFacets('all'))->toBe(['has' => 2, 'none' => 1])
            ->and($inbox->getIssueFacets('unresolved'))->toBe(['has' => 1, 'none' => 1])
            ->and($inbox->getIssueFacets('resolved'))->toBe(['has' => 1, 'none' => 0]);
    });

    it('counts the snoozed tab on its own, and an empty tab as nothing', function() {
        $snoozedUntil = Db::prepareDateForDb(CarbonImmutable::now('UTC')->addDay());
        issuesTestError(['issueTracker' => 'github', 'issueNumber' => 12, 'issueUrl' => 'https://github.com/acme/site/issues/12', 'issueState' => 'open', 'status' => Status::SNOOZED, 'snoozedUntil' => $snoozedUntil]);
        issuesTestError(['status' => Status::SNOOZED, 'snoozedUntil' => $snoozedUntil]);
        issuesTestError(['status' => Status::SNOOZED, 'snoozedUntil' => $snoozedUntil]);
        issuesTestError(['issueTracker' => 'github', 'issueNumber' => 13, 'issueUrl' => 'https://github.com/acme/site/issues/13', 'issueState' => 'open']);
        $inbox = Hiccup::getInstance()->getInbox();

        expect($inbox->getIssueFacets('snoozed'))->toBe(['has' => 1, 'none' => 2])
            ->and($inbox->getIssueFacets('unresolved'))->toBe(['has' => 1, 'none' => 0])
            ->and($inbox->getIssueFacets('resolved'))->toBe(['has' => 0, 'none' => 0]);
    });

    it('ignores the filter sent as a list instead of failing', function() {
        issuesTestError(['class' => 'App\\ListHasIssueException', 'issueTracker' => 'github', 'issueNumber' => 12, 'issueUrl' => 'https://github.com/acme/site/issues/12', 'issueState' => 'open']);
        issuesTestError(['class' => 'App\\ListNoIssueException']);
        $this->actingAs(fn() => issuesTestUser($this->grants, [ErrorsController::PERMISSION_VIEW]));

        $html = $this->get('admin/hiccup/all?githubIssue[]=has')->assertOk()->content;

        expect($html)->toContain('ListHasIssueException')
            ->and($html)->toContain('ListNoIssueException')
            ->and(issuesTestXpath($html, '//select[@id="hc-github-issue"]/option[@selected]/@value'))->toBe(['']);
    });

    it('labels the filter options with the tab\'s counts', function() {
        issuesTestError(['issueTracker' => 'github', 'issueNumber' => 12, 'issueUrl' => 'https://github.com/acme/site/issues/12', 'issueState' => 'open']);
        issuesTestError();
        issuesTestError(['status' => Status::RESOLVED]);
        $this->actingAs(fn() => issuesTestUser($this->grants, [ErrorsController::PERMISSION_VIEW]));

        $html = $this->get('admin/hiccup/unresolved')->assertOk()->content;

        expect(issuesTestXpath($html, '//label[@for="hc-github-issue"]'))->toBe(['GitHub issue'])
            ->and(issuesTestXpath($html, '//select[@id="hc-github-issue"]/@name'))->toBe(['githubIssue'])
            ->and(issuesTestXpath($html, '//select[@id="hc-github-issue"]/option'))->toBe(['Any (2)', 'Has an issue (1)', 'No issue (1)'])
            ->and(issuesTestXpath($html, '//label[@for="hc-where"]/following-sibling::label[1]/@for'))->toBe(['hc-github-issue']);
    });

    it('keeps the filter in the select, the tabs, the sort, the pagination and the bulk form', function() {
        for ($i = 0; $i < 26; $i++) {
            issuesTestError(['line' => 100 + $i]);
        }

        issuesTestError(['class' => 'App\\HasIssueException', 'issueTracker' => 'github', 'issueNumber' => 12, 'issueUrl' => 'https://github.com/acme/site/issues/12', 'issueState' => 'open']);
        $this->actingAs(fn() => issuesTestUser($this->grants, [ErrorsController::PERMISSION_VIEW, ErrorsController::PERMISSION_MANAGE]));

        $html = $this->get('admin/hiccup/all?githubIssue=none&sort=count')->assertOk()->content;

        expect($html)->not->toContain('HasIssueException')
            ->and(issuesTestXpath($html, '//select[@id="hc-github-issue"]/option[@selected]/@value'))->toBe(['none'])
            ->and($html)->toMatch('#hiccup/unresolved\?sort=count(&amp;|&)githubIssue=none"#')
            ->and($html)->toMatch('#hiccup/all\?sort=count(&amp;|&)githubIssue=none(&amp;|&)page=2"#')
            ->and(issuesTestXpath($html, '//form[@id="hc-bulk-form"]//input[@name="githubIssue"]/@value'))->toBe(['none']);
    });

    it('ignores an unknown filter value', function() {
        issuesTestError(['class' => 'App\\UnknownIssueFilterException']);
        $this->actingAs(fn() => issuesTestUser($this->grants, [ErrorsController::PERMISSION_VIEW]));

        $html = $this->get('admin/hiccup/all?githubIssue=maybe')->assertOk()->content;

        expect($html)->toContain('UnknownIssueFilterException')
            ->and(issuesTestXpath($html, '//select[@id="hc-github-issue"]/option[@selected]/@value'))->toBe(['']);
    });

    it('limits select-all bulk actions to the filtered errors', function() {
        $with = issuesTestError(['issueTracker' => 'github', 'issueNumber' => 12, 'issueUrl' => 'https://github.com/acme/site/issues/12', 'issueState' => 'open']);
        $without = issuesTestError();
        $inbox = Hiccup::getInstance()->getInbox();
        $this->actingAs(fn() => issuesTestUser($this->grants, [ErrorsController::PERMISSION_VIEW, ErrorsController::PERMISSION_MANAGE]));

        $this->postJson('actions/hiccup/errors/bulk', ['bulkAction' => 'resolve', 'all' => 1, 'tab' => 'all', 'githubIssue' => 'has'])
            ->assertOk()
            ->assertJson(['success' => true, 'changed' => 1]);

        expect($inbox->getError($with)['status'])->toBe(Status::RESOLVED)
            ->and($inbox->getError($without)['status'])->toBe(Status::UNRESOLVED);
    });

    it('applies a select-all bulk action to every error when the filter value is unknown', function() {
        $with = issuesTestError(['issueTracker' => 'github', 'issueNumber' => 12, 'issueUrl' => 'https://github.com/acme/site/issues/12', 'issueState' => 'open']);
        $without = issuesTestError();
        $inbox = Hiccup::getInstance()->getInbox();
        $this->actingAs(fn() => issuesTestUser($this->grants, [ErrorsController::PERMISSION_VIEW, ErrorsController::PERMISSION_MANAGE]));

        $this->postJson('actions/hiccup/errors/bulk', ['bulkAction' => 'resolve', 'all' => 1, 'tab' => 'all', 'githubIssue' => 'maybe'])
            ->assertOk()
            ->assertJson(['success' => true, 'changed' => 2]);

        expect($inbox->getError($with)['status'])->toBe(Status::RESOLVED)
            ->and($inbox->getError($without)['status'])->toBe(Status::RESOLVED);
    });

    it('hides the filter with GitHub issues off and no issues on the tab', function() {
        Hiccup::getInstance()->getSettings()->githubEnabled = false;
        issuesTestError();
        issuesTestError(['issueTracker' => 'github', 'issueNumber' => 12, 'issueUrl' => 'https://github.com/acme/site/issues/12', 'issueState' => 'closed', 'status' => Status::RESOLVED]);
        $this->actingAs(fn() => issuesTestUser($this->grants, [ErrorsController::PERMISSION_VIEW]));

        expect(issuesTestXpath($this->get('admin/hiccup/unresolved')->assertOk()->content, '//select[@id="hc-github-issue"]'))->toBe([])
            ->and(issuesTestXpath($this->get('admin/hiccup/resolved')->assertOk()->content, '//select[@id="hc-github-issue"]'))->toHaveCount(1)
            ->and(issuesTestXpath($this->get('admin/hiccup/unresolved?githubIssue=has')->assertOk()->content, '//select[@id="hc-github-issue"]'))->toHaveCount(1);
    });

    it('shows the filter with GitHub issues on even before any issue exists', function() {
        issuesTestError();
        $this->actingAs(fn() => issuesTestUser($this->grants, [ErrorsController::PERMISSION_VIEW]));

        expect(issuesTestXpath($this->get('admin/hiccup/unresolved')->assertOk()->content, '//select[@id="hc-github-issue"]/option'))
            ->toBe(['Any (1)', 'Has an issue (0)', 'No issue (1)']);
    });

    it('hides the filter when a repository is set but GitHub issues are off', function() {
        Hiccup::getInstance()->getSettings()->githubEnabled = false;
        issuesTestError();
        $this->actingAs(fn() => issuesTestUser($this->grants, [ErrorsController::PERMISSION_VIEW]));

        expect(Hiccup::getInstance()->getSettings()->githubRepository)->toBe('acme/site')
            ->and(issuesTestXpath($this->get('admin/hiccup/unresolved')->assertOk()->content, '//select[@id="hc-github-issue"]'))->toBe([]);
    });
});
