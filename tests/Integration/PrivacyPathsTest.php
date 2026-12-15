<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

use craft\console\Request as ConsoleRequest;
use craft\db\Query;
use craft\elements\User;
use craft\events\ExceptionEvent;
use craft\helpers\App;
use craft\helpers\Cp;
use craft\helpers\Db;
use craft\helpers\Json;
use craft\helpers\StringHelper;
use craft\mail\Mailer;
use craft\mail\Message;
use craft\mcp\McpActor;
use craft\web\Request;
use craft\web\UploadedFile;
use GuzzleHttp\Psr7\Response;
use johnhenry\hiccup\capture\Craft5Capture;
use johnhenry\hiccup\helpers\ErrorHeading;
use johnhenry\hiccup\Hiccup;
use johnhenry\hiccup\mcp\HiccupCapability;
use johnhenry\hiccup\records\ErrorRecord;
use johnhenry\hiccup\records\OccurrenceRecord;
use johnhenry\hiccup\services\AiPrompt;
use johnhenry\hiccup\services\Alerts;
use johnhenry\hiccup\widgets\HiccupWidget;
use johnhenry\hiccupcore\MessageSummary;
use johnhenry\hiccupcore\OccurrenceFactory;
use johnhenry\hiccupcore\Source;
use markhuot\craftpest\factories\User as UserFactory;
use Mcp\Capability\Formatter\ToolResultFormatter;
use Mcp\Schema\Content\TextContent;
use yii\base\Event;
use yii\caching\ArrayCache;
use yii\mail\MailEvent;

// Every path that copies, exports or sends a stored error is read here from one
// poisoned web capture and one poisoned console capture. The poisoned values
// live in these constants, away from any line a captured frame points at:
// Copy for AI and the GitHub issue quote the code around in-app frames, and a
// literal near a frame would show up there as code. The quoted code itself is
// covered in AiPromptTest and IssuesTest.
const PRIVACY_PATHS_TEST_URL = 'https://site.test/oauth/callback?code=abc&token=t&step=keepstate42';
const PRIVACY_PATHS_TEST_URI = '/oauth/callback?code=abc&token=t&step=keepstate42';
const PRIVACY_PATHS_TEST_RECIPIENT = 'alerts@example.test';
const PRIVACY_PATHS_TEST_REPLY_TO = 'replies@example.test';
const PRIVACY_PATHS_TEST_MESSAGE = 'Callback failed for https://site.test/oauth/callback?code=abc&token=t&step=keepstate42 with password=msgpoison55';
const PRIVACY_PATHS_TEST_AUTHORIZATION = 'Bearer authpoison1234567';
const PRIVACY_PATHS_TEST_COOKIE = 'CraftSessionId=cookiepoison99';
const PRIVACY_PATHS_TEST_PASSWORD = 'bodypoison77';
const PRIVACY_PATHS_TEST_ARGUMENT = '--password=secret';
const PRIVACY_PATHS_TEST_FIRST_NAME = 'Siobhán';
const PRIVACY_PATHS_TEST_LAST_NAME = 'Poison';
const PRIVACY_PATHS_TEST_EMAIL = 'siobhan.poison@example.test';
const PRIVACY_PATHS_TEST_UPLOAD = 'passport-siobhan.pdf';
const PRIVACY_PATHS_TEST_IP = '203.0.113.77';
const PRIVACY_PATHS_TEST_STATE = 'step=keepstate42';
const PRIVACY_PATHS_TEST_LEAKS = ['code=abc', 'token=t', 'authpoison', 'cookiepoison', 'bodypoison', 'msgpoison', '--password=secret'];
const PRIVACY_PATHS_TEST_MESSAGE_START = 'Callback failed';
const PRIVACY_PATHS_TEST_URL_PATH = 'oauth/callback';
const PRIVACY_PATHS_TEST_SQL_TOKEN = 'sqlP0isonTok3n9876543210';
const PRIVACY_PATHS_TEST_SQL_ACCESS_TOKEN = 'gqlP0isonAcc3ss1234567890';
const PRIVACY_PATHS_TEST_SQL_HASH = '$2y$13$sqlpoisonhashsqlpoisonhashsqlpoisonhashsqlpoisonhash1';
const PRIVACY_PATHS_TEST_SQL_HASH_PREFIX = '$2y$13$sqlpoison';
const PRIVACY_PATHS_TEST_SQL_DUPLICATE = "SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry '%s' for key '%s'";
const PRIVACY_PATHS_TEST_SQL_GONE_AWAY = 'SQLSTATE[HY000]: General error: 2006 MySQL server has gone away';
const PRIVACY_PATHS_TEST_CUT_EMAIL = 'siobhan.cutmarker@example.test';
const PRIVACY_PATHS_TEST_CUT_NAME = 'siobh';
const PRIVACY_PATHS_TEST_CUT_MARKER = 'cutmarker';
const PRIVACY_PATHS_TEST_CUT_WORDS = 'word word';

beforeEach(function() {
    $cache = Craft::$app->getCache();
    expect($cache)->toBeInstanceOf(ArrayCache::class);
    $cache->flush();

    Hiccup::getInstance()->getRecorder()->getStore()->db = Craft::$app->getDb();
    $this->storeRequestDetails = Hiccup::getInstance()->getSettings()->storeRequestDetails;
    Hiccup::getInstance()->getSettings()->storeRequestDetails = true;

    // No path may send mail: any attempt is recorded and stopped. Only the
    // alert email test expects one attempt.
    $this->mailAttempts = new ArrayObject();
    $this->expectedMailAttempts = 0;
    $attempts = $this->mailAttempts;
    $this->mailGuard = function(MailEvent $event) use ($attempts): void {
        $attempts[] = $event->message;
        $event->isValid = false;
    };
    Event::on(Mailer::class, Mailer::EVENT_BEFORE_SEND, $this->mailGuard);
});

afterEach(function() {
    Event::off(Mailer::class, Mailer::EVENT_BEFORE_SEND, $this->mailGuard);
    Hiccup::getInstance()->getSettings()->storeRequestDetails = $this->storeRequestDetails;
    Hiccup::getInstance()->getRecorder()->getStore()->db = null;

    // The admins these tests sign in as leave every site memoized as editable,
    // which would add `site=` to the control panel URLs of later test files.
    Craft::$app->getSites()->refreshSites();
    Cp::reset();

    expect($this->mailAttempts->count())->toBe($this->expectedMailAttempts);
});

/**
 * Saves the user the web capture is signed in as.
 *
 * @return User
 */
function privacyPathsTestUser(): User
{
    $user = new User();
    $user->username = 'privacy-' . bin2hex(random_bytes(5));
    $user->firstName = PRIVACY_PATHS_TEST_FIRST_NAME;
    $user->lastName = PRIVACY_PATHS_TEST_LAST_NAME;
    $user->email = PRIVACY_PATHS_TEST_EMAIL;
    expect(Craft::$app->getElements()->saveElement($user))->toBeTrue();

    return $user;
}

/**
 * Captures one web error during a POST that carries a credential in every place a request can.
 *
 * The URL and referrer carry `code` and `token` query parameters and an OAuth
 * `state`; the headers carry Authorization and Cookie; the body carries a
 * password and the signed-in user's email; one file is uploaded. The error
 * goes through the web error handler's listener, as a real one would.
 *
 * @param User $user The signed-in user.
 * @return array{error: int, occurrence: int}
 */
function privacyPathsTestWeb(User $user): array
{
    $server = $_SERVER;
    $files = $_FILES;
    $original = Craft::$app->getRequest();
    $users = Craft::$app->getUser();
    $identity = $users->getIdentity();

    /** @var Request $request */
    $request = Craft::createObject(App::webRequestConfig());
    $request->setHostInfo('https://site.test');
    $request->setUrl(PRIVACY_PATHS_TEST_URI);
    $request->setQueryParams(['code' => 'abc', 'token' => 't', 'step' => 'keepstate42']);
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_FILES = ['attachment' => [
        'name' => PRIVACY_PATHS_TEST_UPLOAD,
        'type' => 'application/pdf',
        'tmp_name' => '/tmp/privacy-paths-upload',
        'error' => UPLOAD_ERR_OK,
        'size' => 2048,
    ]];
    UploadedFile::reset();
    $headers = $request->getHeaders();
    $headers->set('Authorization', PRIVACY_PATHS_TEST_AUTHORIZATION);
    $headers->set('Cookie', PRIVACY_PATHS_TEST_COOKIE);
    $headers->set('Referer', PRIVACY_PATHS_TEST_URL);
    $headers->set('X-Forwarded-For', PRIVACY_PATHS_TEST_IP);
    $headers->set('Content-Type', 'application/x-www-form-urlencoded');
    $request->setBodyParams([
        'loginName' => PRIVACY_PATHS_TEST_EMAIL,
        'password' => PRIVACY_PATHS_TEST_PASSWORD,
    ]);
    Craft::$app->set('request', $request);
    $users->setIdentity($user);

    try {
        (new Craft5Capture())->handleWebException(new ExceptionEvent([
            'exception' => new RuntimeException(PRIVACY_PATHS_TEST_MESSAGE),
        ]));
    } finally {
        $users->setIdentity($identity);
        $_SERVER = $server;
        $_FILES = $files;
        UploadedFile::reset();
        Craft::$app->set('request', $original);
    }

    $id = privacyPathsTestNewestError(RuntimeException::class);

    return ['error' => $id, 'occurrence' => privacyPathsTestOccurrenceId($id)];
}

/**
 * Captures one console error whose command carries a password option and a URL with credentials.
 *
 * @return array{error: int, occurrence: int}
 */
function privacyPathsTestConsole(): array
{
    $original = Craft::$app->getRequest();
    Craft::$app->set('request', new ConsoleRequest([
        'params' => ['sync/run', PRIVACY_PATHS_TEST_ARGUMENT, PRIVACY_PATHS_TEST_URL],
    ]));

    try {
        (new Craft5Capture())->handleConsoleException(new ExceptionEvent([
            'exception' => new LogicException(PRIVACY_PATHS_TEST_MESSAGE),
        ]));
    } finally {
        Craft::$app->set('request', $original);
    }

    $id = privacyPathsTestNewestError(LogicException::class);

    return ['error' => $id, 'occurrence' => privacyPathsTestOccurrenceId($id)];
}

/**
 * Returns the ID of the newest error of a class.
 *
 * @param class-string<Throwable> $class The exception class.
 * @return int
 */
function privacyPathsTestNewestError(string $class): int
{
    $id = (int)(new Query())
        ->select(['id'])
        ->from(ErrorRecord::tableName())
        ->where(['class' => $class])
        ->orderBy(['id' => SORT_DESC])
        ->scalar();
    expect($id)->toBeGreaterThan(0);

    return $id;
}

/**
 * Returns the ID of an error's newest occurrence.
 *
 * @param int $errorId The error ID.
 * @return int
 */
function privacyPathsTestOccurrenceId(int $errorId): int
{
    $page = Hiccup::getInstance()->getInbox()->getOccurrences($errorId, []);
    expect($page)->not->toBeEmpty();

    return (int)$page[0]['id'];
}

/**
 * Asserts that a path's text holds none of the poisoned credentials.
 *
 * Entities are decoded first, so a leak can't hide behind HTML escaping.
 *
 * @param string $text The text the path produces.
 * @return void
 */
function privacyPathsTestClean(string $text): void
{
    $decoded = html_entity_decode($text, ENT_QUOTES | ENT_HTML5);

    foreach (PRIVACY_PATHS_TEST_LEAKS as $leak) {
        expect($decoded)->not->toContain($leak);
    }
}

/**
 * Asserts that an alert email's text holds none of the message, the URL, the signed-in user or the IP.
 *
 * Entities are decoded first, so a leak can't hide behind HTML escaping.
 *
 * @param string $text The subject and both bodies.
 * @return void
 */
function privacyPathsTestAlertClean(string $text): void
{
    $decoded = html_entity_decode($text, ENT_QUOTES | ENT_HTML5);

    foreach ([
        PRIVACY_PATHS_TEST_MESSAGE_START,
        PRIVACY_PATHS_TEST_URL_PATH,
        PRIVACY_PATHS_TEST_STATE,
        PRIVACY_PATHS_TEST_FIRST_NAME,
        PRIVACY_PATHS_TEST_LAST_NAME,
        PRIVACY_PATHS_TEST_EMAIL,
        PRIVACY_PATHS_TEST_IP,
        PRIVACY_PATHS_TEST_UPLOAD,
    ] as $leak) {
        expect($decoded)->not->toContain($leak);
    }
}

/**
 * Sends an error's alert through the alert service's real send path, where the test's mail guard stops it.
 *
 * @param int $errorId The error ID.
 * @return bool|int True when the mailer reported it sent, otherwise what the alert service makes of the failure.
 */
function privacyPathsTestSendAlert(int $errorId): bool|int
{
    $row = (new Query())->from(ErrorRecord::tableName())->where(['id' => $errorId])->one();

    return (new ReflectionMethod(Alerts::class, '_send'))->invoke(Hiccup::getInstance()->getAlerts(), $row, [PRIVACY_PATHS_TEST_RECIPIENT]);
}

/**
 * Posts an error's Slack alert through the alert service's real send path to a stubbed Slack.
 *
 * @param int $errorId The error ID.
 * @return array{sent: bool|int|null, body: string, text: string, payload: array<string, mixed>} The result, the raw request body, every string in the payload joined, and the payload.
 */
function privacyPathsTestSlack(int $errorId): array
{
    $row = (new Query())->from(ErrorRecord::tableName())->where(['id' => $errorId])->one();
    $requests = slackTestStub([new Response(200, [], 'ok')]);
    $sent = (new ReflectionMethod(Alerts::class, '_sendSlack'))->invoke(Hiccup::getInstance()->getAlerts(), $row, SLACK_TEST_WEBHOOK);

    expect($requests)->toHaveCount(1);

    $body = (string)$requests[0]->getBody();
    $payload = slackTestPayload($requests[0]);
    $strings = [];

    array_walk_recursive($payload, function($value) use (&$strings) {
        $strings[] = (string)$value;
    });

    return ['sent' => $sent, 'body' => $body, 'text' => implode("\n", $strings), 'payload' => $payload];
}

/**
 * Returns the subject, plain-text body and HTML body of a message the mail guard stopped.
 *
 * @param Message $message The message.
 * @return string
 */
function privacyPathsTestMailText(Message $message): string
{
    $email = $message->getSymfonyEmail();

    return $message->getSubject() . "\n" . $email->getTextBody() . "\n" . $email->getHtmlBody();
}

/**
 * Returns the copy text of the first button on the error page that matches an XPath predicate.
 *
 * @param string $html The page.
 * @param string $predicate The predicate on `button`.
 * @return string
 */
function privacyPathsTestCopyText(string $html, string $predicate): string
{
    $document = new DOMDocument();
    libxml_use_internal_errors(true);
    $document->loadHTML($html);
    libxml_clear_errors();

    $button = (new DOMXPath($document))->query('//button[' . $predicate . '][@data-hc-copy-text]')->item(0);
    expect($button)->toBeInstanceOf(DOMElement::class);

    /** @var DOMElement $button */
    return $button->getAttribute('data-hc-copy-text');
}

/**
 * Returns the text of the first element on a page that matches an XPath query.
 *
 * @param string $html The page.
 * @param string $query The query.
 * @return string
 */
function privacyPathsTestText(string $html, string $query): string
{
    $document = new DOMDocument();
    libxml_use_internal_errors(true);
    $document->loadHTML($html);
    libxml_clear_errors();

    $node = (new DOMXPath($document))->query($query)->item(0);
    expect($node)->not->toBeNull();

    return trim((string)$node?->textContent);
}

/**
 * Signs in as an admin and returns what Craft's MCP server would send for the summary, list, error and occurrence tools.
 *
 * Each result goes through the SDK's own result formatter, so the text is what a client receives.
 *
 * @param int $errorId The error ID.
 * @param int|null $occurrenceId An occurrence ID, or null to leave the occurrence tool out.
 * @return array<string, string> The text each tool sends, by tool name.
 */
function privacyPathsTestMcp(int $errorId, ?int $occurrenceId = null): array
{
    test()->actingAs(UserFactory::factory()->admin(true)->create());
    $tools = new HiccupCapability(new McpActor());
    $results = [
        HiccupCapability::TOOL_SUMMARY => $tools->summary('30d'),
        HiccupCapability::TOOL_ERRORS_LIST => $tools->errorsList(tab: 'all'),
        HiccupCapability::TOOL_ERRORS_GET => $tools->errorsGet($errorId),
    ];

    if ($occurrenceId !== null) {
        $results[HiccupCapability::TOOL_OCCURRENCES_GET] = $tools->occurrencesGet($occurrenceId);
    }

    $formatter = new ToolResultFormatter();
    $texts = [];

    foreach ($results as $name => $result) {
        $content = $formatter->format($result)[0];
        expect($content)->toBeInstanceOf(TextContent::class);

        /** @var TextContent $content */
        $texts[$name] = $content->text;
    }

    return $texts;
}

/**
 * Signs in as an admin and returns the error page.
 *
 * @param int $errorId The error ID.
 * @return string
 */
function privacyPathsTestPage(int $errorId): string
{
    test()->actingAs(UserFactory::factory()->admin(true)->create());

    return test()->get('admin/hiccup/errors/' . $errorId)->assertOk()->content;
}

describe('Every copy, export and send path', function() {
    it('masks credentials in Copy for AI, with the request, keeping the OAuth state', function() {
        $ids = privacyPathsTestWeb(privacyPathsTestUser());
        test()->actingAs(UserFactory::factory()->admin(true)->create());

        $json = Json::decode(test()->http('get', 'actions/hiccup/issues/ai-prompt?id=' . $ids['error'] . '&occurrence=' . $ids['occurrence'])
            ->addHeader('Accept', 'application/json')
            ->send()
            ->assertOk()
            ->content);
        $text = (string)$json['text'];

        privacyPathsTestClean($text);
        expect($json['included'])->toContain(AiPrompt::PART_REQUEST_HEADERS, AiPrompt::PART_REQUEST_BODY)
            ->and($text)->toContain('authorization: [masked]')
            ->and($text)->toMatch('/password\W+\[masked\]/')
            ->and($text)->toContain(PRIVACY_PATHS_TEST_STATE)
            ->and($text)->toContain(PRIVACY_PATHS_TEST_MESSAGE_START);
    });

    // The email and the IP reach a result only through the occurrence's stored
    // request, as the login field the visitor typed and the X-Forwarded-For
    // header, which Copy for AI also keeps as stored. So both are absent from
    // every other tool, and from that one too while request details are off.
    it('masks credentials in MCP results and names nobody, with request details on or off', function(bool $withRequest) {
        $ids = privacyPathsTestWeb(privacyPathsTestUser());
        Hiccup::getInstance()->getSettings()->mcpIncludeRequestDetails = $withRequest;

        $texts = privacyPathsTestMcp($ids['error'], $ids['occurrence']);
        $occurrence = $texts[HiccupCapability::TOOL_OCCURRENCES_GET];
        $text = implode("\n", $texts);

        privacyPathsTestClean($text);

        foreach ([PRIVACY_PATHS_TEST_FIRST_NAME, PRIVACY_PATHS_TEST_LAST_NAME, PRIVACY_PATHS_TEST_UPLOAD] as $leak) {
            expect($text)->not->toContain($leak);
        }

        unset($texts[HiccupCapability::TOOL_OCCURRENCES_GET]);
        $others = implode("\n", $texts);

        foreach ([PRIVACY_PATHS_TEST_EMAIL, PRIVACY_PATHS_TEST_IP] as $requestOnly) {
            expect($others)->not->toContain($requestOnly)
                ->and(str_contains($occurrence, $requestOnly))->toBe($withRequest);
        }

        expect($text)->toContain(PRIVACY_PATHS_TEST_MESSAGE_START)
            ->and(str_contains($occurrence, 'authorization: [masked]'))->toBe($withRequest);
    })->with(['request details on' => [true], 'request details off' => [false]]);

    it('says in the settings and the config file that Copy for AI adds the stored request for people who may view it', function() {
        $root = dirname(__DIR__, 2) . '/src';
        $settings = (string)file_get_contents($root . '/templates/_settings/index.twig');
        $config = (string)file_get_contents($root . '/config.php');

        expect($settings)->not->toContain('never goes out in alerts, GitHub issues or Copy for AI')
            ->and($settings)->toContain('Copy for AI adds the stored headers and body for people allowed to view request details')
            ->and($settings)->not->toContain('Counts and charts cover every occurrence either way')
            ->and($settings)->toContain('but not the ones the per-minute limits drop')
            ->and($config)->not->toContain('GitHub issues or Copy for AI.')
            ->and($config)->toContain('Copy for AI adds the stored headers and body');
    });

    it('masks credentials in Copy for AI for a console occurrence', function() {
        $ids = privacyPathsTestConsole();

        $text = Hiccup::getInstance()->getAiPrompt()->build($ids['error'], $ids['occurrence'], UserFactory::factory()->admin(true)->create())['text'];

        privacyPathsTestClean($text);
        expect($text)->toContain('sync/run')
            ->and($text)->toContain(PRIVACY_PATHS_TEST_MESSAGE_START);
    });

    it('masks credentials in the GitHub issue draft and the message sent beside it, with the message, frames and code all included', function() {
        $ids = privacyPathsTestWeb(privacyPathsTestUser());
        $settings = Hiccup::getInstance()->getSettings();
        $githubEnabled = $settings->githubEnabled;
        $settings->githubEnabled = true;
        test()->actingAs(UserFactory::factory()->admin(true)->create());

        try {
            $json = Json::decode(test()->http('get', 'actions/hiccup/issues/draft?id=' . $ids['error'] . '&includeFrames=1&includeMessage=1&includeCode=1')
                ->addHeader('Accept', 'application/json')
                ->send()
                ->assertOk()
                ->content);
        } finally {
            $settings->githubEnabled = $githubEnabled;
        }

        privacyPathsTestClean($json['title'] . "\n" . $json['body'] . "\n" . $json['message']);
        expect($json['body'])->toContain(PRIVACY_PATHS_TEST_MESSAGE_START)
            ->and($json['message'])->toStartWith(PRIVACY_PATHS_TEST_MESSAGE_START)
            ->and($json['body'])->not->toContain(PRIVACY_PATHS_TEST_EMAIL);
    });

    it('masks credentials in Copy as cURL and leaves the masked headers out, keeping the OAuth state', function() {
        $ids = privacyPathsTestWeb(privacyPathsTestUser());

        $text = privacyPathsTestCopyText(privacyPathsTestPage($ids['error']), 'contains(@class, "hc-request-curl")');

        privacyPathsTestClean($text);
        expect($text)->toContain('code=%5Bmasked%5D&token=%5Bmasked%5D&' . PRIVACY_PATHS_TEST_STATE)
            ->and(strtolower($text))->not->toContain('authorization')
            ->and(strtolower($text))->not->toContain('cookie');
    });

    it('masks the Authorization and Cookie values in Copy headers, keeping the referrer’s OAuth state and the IP as stored', function() {
        $ids = privacyPathsTestWeb(privacyPathsTestUser());

        $text = privacyPathsTestCopyText(privacyPathsTestPage($ids['error']), '@aria-label="Copy headers"');

        privacyPathsTestClean($text);
        expect($text)->toContain('authorization: [masked]')
            ->and($text)->toContain('cookie: [masked]')
            ->and($text)->toContain(PRIVACY_PATHS_TEST_STATE)
            ->and($text)->toContain(PRIVACY_PATHS_TEST_IP);
    });

    it('masks the password in Copy body and keeps the email as stored', function() {
        $ids = privacyPathsTestWeb(privacyPathsTestUser());

        $text = privacyPathsTestCopyText(privacyPathsTestPage($ids['error']), '@aria-label="Copy body"');

        privacyPathsTestClean($text);
        expect($text)->toContain('[masked]')
            ->and($text)->toContain(PRIVACY_PATHS_TEST_EMAIL);
    });

    it('lists the upload’s name, size and type in Copy uploads and nothing of the request', function() {
        $ids = privacyPathsTestWeb(privacyPathsTestUser());

        $text = privacyPathsTestCopyText(privacyPathsTestPage($ids['error']), '@aria-label="Copy uploads"');

        privacyPathsTestClean($text);
        expect($text)->toContain(PRIVACY_PATHS_TEST_UPLOAD)
            ->and($text)->not->toContain(PRIVACY_PATHS_TEST_URL_PATH);
    });

    it('leaves the database credentials and the request out of Copy environment', function() {
        $ids = privacyPathsTestWeb(privacyPathsTestUser());
        $db = Craft::$app->getDb();

        $text = privacyPathsTestCopyText(privacyPathsTestPage($ids['error']), '@aria-label="Copy environment"');

        privacyPathsTestClean($text);
        expect($text)->toContain('PHP: ' . PHP_VERSION)
            ->and($text)->not->toContain(PRIVACY_PATHS_TEST_URL_PATH)
            ->and($text)->not->toContain((string)$db->dsn);

        if ((string)$db->password !== '') {
            expect($text)->not->toContain((string)$db->password);
        }
    });

    it('carries only the error, the occurrence and the filter in Copy link', function() {
        $ids = privacyPathsTestWeb(privacyPathsTestUser());

        $text = privacyPathsTestCopyText(privacyPathsTestPage($ids['error']), 'contains(@class, "hc-occurrence-link")');
        $query = [];
        parse_str((string)parse_url($text, PHP_URL_QUERY), $query);

        privacyPathsTestClean($text);
        expect(array_diff(array_keys($query), ['occurrence', 'occurrences', 'site']))->toBe([])
            ->and((string)parse_url($text, PHP_URL_PATH))->toEndWith('/hiccup/errors/' . $ids['error']);
    });

    it('masks the password option and the URL credentials in the console command shown, keeping the OAuth state', function() {
        $ids = privacyPathsTestConsole();

        $text = privacyPathsTestText(privacyPathsTestPage($ids['error']), '//*[@data-hc-occurrence-command]');

        privacyPathsTestClean($text);
        expect($text)->toContain('sync/run --password=[masked]')
            ->and($text)->toContain(PRIVACY_PATHS_TEST_STATE);
    });

    it('hands the mailer an alert email without the message, the URL or the signed-in user, and the guard stops it', function() {
        $ids = privacyPathsTestWeb(privacyPathsTestUser());
        $row = (new Query())->from(ErrorRecord::tableName())->where(['id' => $ids['error']])->one();
        $send = new ReflectionMethod(Alerts::class, '_send');
        $mailer = Craft::$app->getMailer();
        $replyTo = $mailer->replyTo;
        $mailer->replyTo = PRIVACY_PATHS_TEST_REPLY_TO;
        $this->expectedMailAttempts = 1;

        try {
            $sent = $send->invoke(Hiccup::getInstance()->getAlerts(), $row, [PRIVACY_PATHS_TEST_RECIPIENT]);
        } finally {
            $mailer->replyTo = $replyTo;
        }

        expect($sent)->toBe(Alerts::RETRY_DELAY)
            ->and($this->mailAttempts)->toHaveCount(1);

        /** @var Message $message */
        $message = $this->mailAttempts[0];
        $email = $message->getSymfonyEmail();
        $subject = $message->getSubject();
        $textBody = (string)$email->getTextBody();
        $htmlBody = (string)$email->getHtmlBody();
        $text = $subject . "\n" . $textBody . "\n" . $htmlBody;

        privacyPathsTestClean($text);
        expect($message)->toBeInstanceOf(Message::class)
            ->and(array_keys((array)$message->getTo()))->toBe([PRIVACY_PATHS_TEST_RECIPIENT])
            ->and(array_keys((array)$message->getReplyTo()))->toBe([PRIVACY_PATHS_TEST_REPLY_TO])
            ->and($subject)->toContain('New error')
            ->and($subject)->toEndWith(': Runtime exception')
            ->and($textBody)->toContain(RuntimeException::class)
            ->and($htmlBody)->toContain(RuntimeException::class)
            ->and($htmlBody)->toContain('class="hc-preheader"')
            ->and($text)->toContain(RuntimeException::class);
        privacyPathsTestAlertClean($text);

        // Every link, in either part, is one of the control panel pages the
        // alert offers, so no address from the request can ride along in one.
        preg_match_all('~href="([^"]*)"~', $htmlBody, $hrefs);
        preg_match_all('~https?://\S+~', $textBody, $textUrls);
        $links = [...array_map(fn(string $href) => html_entity_decode($href, ENT_QUOTES | ENT_HTML5), $hrefs[1]), ...$textUrls[0]];
        $allowed = '~^https?://[^/\s]+/[^\s?#]*hiccup/(?:errors/' . $ids['error'] . '(?:/confirm\?do=(?:resolve|snooze&hours=(?:24|168)))?|settings#hc-settings-alerts)$~';

        expect($links)->toHaveCount(10);

        foreach ($links as $link) {
            expect($link)->toMatch($allowed);
        }
    });

    it('hands the mailer a console alert without the message, the command or its arguments', function() {
        $ids = privacyPathsTestConsole();
        $this->expectedMailAttempts = 1;

        $sent = privacyPathsTestSendAlert($ids['error']);
        $text = privacyPathsTestMailText($this->mailAttempts[0]);

        privacyPathsTestClean($text);
        expect($sent)->toBe(Alerts::RETRY_DELAY)
            ->and($text)->toContain(LogicException::class)
            ->and($text)->toContain('Console command')
            ->and($text)->not->toContain('sync/run');
        privacyPathsTestAlertClean($text);
    });

    it('hands the mailer a reopened alert without the message, the URL, the signed-in user or the resolver', function() {
        $user = privacyPathsTestUser();
        $ids = privacyPathsTestWeb($user);
        Craft::$app->getDb()->createCommand()
            ->update(ErrorRecord::tableName(), ['lastAlertedAt' => Db::prepareDateForDb(new DateTime('-2 hours'))], ['id' => $ids['error']])
            ->execute();
        $users = Craft::$app->getUser();
        $identity = $users->getIdentity();
        $users->setIdentity($user);

        try {
            expect(Hiccup::getInstance()->getInbox()->resolve($ids['error'], 'Resolved by ' . PRIVACY_PATHS_TEST_FIRST_NAME))->toBeTrue();
        } finally {
            $users->setIdentity($identity);
        }

        $again = privacyPathsTestWeb($user);
        $this->expectedMailAttempts = 1;

        $sent = privacyPathsTestSendAlert($again['error']);
        $text = privacyPathsTestMailText($this->mailAttempts[0]);

        privacyPathsTestClean($text);
        expect($again['error'])->toBe($ids['error'])
            ->and($sent)->toBe(Alerts::RETRY_DELAY)
            ->and($text)->toMatch('/Reopened: it was resolved (under a minute|1 minute) ago/')
            ->and($text)->not->toContain('Resolved by');
        privacyPathsTestAlertClean($text);
    });

    it('posts Slack an alert without the message, the URL, the request or the signed-in user, linking only to the control panel', function() {
        $user = privacyPathsTestUser();
        $ids = privacyPathsTestWeb($user);
        $slack = privacyPathsTestSlack($ids['error']);

        expect($slack['sent'])->toBeTrue()
            ->and($slack['payload']['text'])->toEndWith(': Runtime exception')
            ->and($slack['text'])->toContain(RuntimeException::class);

        foreach ([$slack['body'], $slack['text']] as $text) {
            privacyPathsTestClean($text);
            privacyPathsTestAlertClean($text);
            expect($text)->not->toContain(PRIVACY_PATHS_TEST_PASSWORD)
                ->not->toContain(PRIVACY_PATHS_TEST_AUTHORIZATION)
                ->not->toContain($user->username)
                ->not->toContain($user->uid);
        }

        // Every URL anywhere in the payload is one of the control panel pages
        // the alert offers, so no address from the request can ride along.
        preg_match_all('~https?://[^\s|>"]+~', $slack['text'], $urls);
        $allowed = '~^https?://[^/\s]+/[^\s?#]*hiccup/(?:errors/' . $ids['error'] . '(?:/confirm\?do=(?:resolve|snooze&(?:amp;)?hours=(?:24|168)))?|settings#hc-settings-alerts)$~';

        expect($urls[0])->toHaveCount(5);

        foreach ($urls[0] as $url) {
            expect($url)->toMatch($allowed);
        }
    });

    it('posts Slack a console alert without the message, the command or its arguments', function() {
        $ids = privacyPathsTestConsole();
        $slack = privacyPathsTestSlack($ids['error']);

        privacyPathsTestClean($slack['body']);
        privacyPathsTestAlertClean($slack['text']);
        expect($slack['text'])->toContain(LogicException::class)
            ->and($slack['text'])->toContain('Console command')
            ->and($slack['text'])->not->toContain('sync/run');
    });

    it('shows the masked message in the dashboard widget', function() {
        privacyPathsTestWeb(privacyPathsTestUser());
        test()->actingAs(UserFactory::factory()->admin(true)->create());

        $html = (string)(new HiccupWidget(['id' => 42]))->getBodyHtml();

        privacyPathsTestClean($html);
        expect(html_entity_decode($html, ENT_QUOTES | ENT_HTML5))->toContain(PRIVACY_PATHS_TEST_MESSAGE_START)
            ->and(html_entity_decode($html, ENT_QUOTES | ENT_HTML5))->toContain('code=[masked]');
    });
});

describe('Credentials in the SQL of a database exception', function() {
    // A token insert, a GraphQL access token update and a password update, built
    // by the real query builder and wrapped as Yii wraps a failed statement, so
    // the stored message carries the raw SQL and the PDO exception follows it in
    // the chain. A duplicate names the index as Craft does, `<table>.idx_<random>`,
    // so only the value in the SQL can mask it.
    it('masks the token, the access token and the password hash in every stored and shown copy of the message', function(string $statement) {
        $db = Craft::$app->getDb();
        $duplicate = fn(string $table, string $value): string => sprintf(PRIVACY_PATHS_TEST_SQL_DUPLICATE, $value, $db->getSchema()->getRawTableName($table) . '.' . $db->getIndexName());
        [$rawSql, $poison, $pdoMessage, $shown] = match ($statement) {
            'token insert' => [
                $db->createCommand()->insert('{{%tokens}}', ['token' => PRIVACY_PATHS_TEST_SQL_TOKEN, 'route' => null, 'usageLimit' => 1])->getRawSql(),
                PRIVACY_PATHS_TEST_SQL_TOKEN,
                $duplicate('{{%tokens}}', PRIVACY_PATHS_TEST_SQL_TOKEN),
                "Duplicate entry '[masked]'",
            ],
            'access token update' => [
                $db->createCommand()->update('{{%gqltokens}}', ['accessToken' => PRIVACY_PATHS_TEST_SQL_ACCESS_TOKEN], ['id' => 1])->getRawSql(),
                PRIVACY_PATHS_TEST_SQL_ACCESS_TOKEN,
                $duplicate('{{%gqltokens}}', PRIVACY_PATHS_TEST_SQL_ACCESS_TOKEN),
                "Duplicate entry '[masked]'",
            ],
            default => [
                $db->createCommand()->update('{{%users}}', ['password' => PRIVACY_PATHS_TEST_SQL_HASH], ['id' => 1])->getRawSql(),
                PRIVACY_PATHS_TEST_SQL_HASH,
                PRIVACY_PATHS_TEST_SQL_GONE_AWAY,
                'MySQL server has gone away',
            ],
        };
        $e = $db->getSchema()->convertException(new PDOException($pdoMessage), $rawSql);

        expect($rawSql)->toContain($poison)
            ->and($e->getMessage())->toContain($poison)
            ->and($e->getPrevious())->toBeInstanceOf(PDOException::class)
            ->and($e->getPrevious()?->getMessage())->toBe($pdoMessage);

        $id = Hiccup::getInstance()->getRecorder()->capture($e, Source::WEB);
        expect($id)->toBeInt();

        $error = (new Query())
            ->select(['message', 'lastChain'])
            ->from(ErrorRecord::tableName())
            ->where(['id' => $id])
            ->one();
        $occurrences = (new Query())
            ->select(['id', 'message', 'chain'])
            ->from(OccurrenceRecord::tableName())
            ->where(['errorId' => $id])
            ->all();
        $page = privacyPathsTestPage((int)$id);
        $draft = Hiccup::getInstance()->getIssues()->draftFor((int)$id, true, true, true);
        $mcp = privacyPathsTestMcp((int)$id, (int)$occurrences[0]['id']);

        expect($occurrences)->not->toBeEmpty()
            ->and((string)$error['message'])->toContain('The SQL being executed was:')
            ->and((string)$error['message'])->toContain('[masked]')
            ->and((string)$error['lastChain'])->toContain('PDOException');

        // Each surface must show the message's first line, masked, so one that
        // stops rendering the message fails here instead of passing as clean.
        // Each MCP tool counts as its own surface.
        foreach ([
            (string)$error['message'],
            (string)$error['lastChain'],
            Json::encode($occurrences),
            $page,
            privacyPathsTestText($page, '//title'),
            privacyPathsTestText($page, '//*[@data-hc-exception-original]/pre'),
            Hiccup::getInstance()->getAiPrompt()->forError((int)$id),
            $draft->title . "\n" . $draft->body,
            (string)(new HiccupWidget(['id' => 42]))->getBodyHtml(),
            ...array_values($mcp),
        ] as $text) {
            $decoded = html_entity_decode($text, ENT_QUOTES | ENT_HTML5);

            expect($decoded)->not->toContain($poison)
                ->and($decoded)->not->toContain(PRIVACY_PATHS_TEST_SQL_HASH_PREFIX)
                ->and($decoded)->toContain($shown);
        }

        // The SQL statement block and its Copy SQL button carry the SQL alone,
        // so each must show the masked value where the credential was.
        foreach ([
            privacyPathsTestCopyText($page, '@data-hc-copy-sql'),
            privacyPathsTestText($page, '//*[@data-hc-exception-sql-code]'),
        ] as $sql) {
            expect($sql)->not->toContain($poison)
                ->and($sql)->not->toContain(PRIVACY_PATHS_TEST_SQL_HASH_PREFIX)
                ->and($sql)->toContain('[masked]');
        }

        // The PDO cause only repeats the message, so its row names it without
        // printing the message again. A row that starts printing it again must be
        // added to the surfaces above.
        expect(privacyPathsTestText($page, '//*[@data-hc-chain-link]'))->toContain('Same message as above')
            ->and(privacyPathsTestText($page, '//*[@data-hc-chain-link]'))->not->toContain($shown);

        expect($draft->body)->toContain('### Message');
    })->with(['token insert', 'access token update', 'password update']);

    it('keeps the token, the access token and the password hash out of the Slack alert, which carries no message at all', function(string $poison) {
        $db = Craft::$app->getDb();
        $rawSql = $db->createCommand()->update('{{%users}}', ['password' => $poison], ['id' => 1])->getRawSql();
        $id = Hiccup::getInstance()->getRecorder()->capture($db->getSchema()->convertException(new PDOException(PRIVACY_PATHS_TEST_SQL_GONE_AWAY), $rawSql), Source::WEB);
        $slack = privacyPathsTestSlack((int)$id);

        foreach ([$slack['body'], html_entity_decode($slack['text'], ENT_QUOTES | ENT_HTML5)] as $text) {
            expect($text)->not->toContain($poison)
                ->not->toContain(PRIVACY_PATHS_TEST_SQL_HASH_PREFIX)
                ->not->toContain('gone away')
                ->not->toContain('SQL');
        }

        expect($slack['sent'])->toBeTrue();
    })->with([PRIVACY_PATHS_TEST_SQL_TOKEN, PRIVACY_PATHS_TEST_SQL_ACCESS_TOKEN, PRIVACY_PATHS_TEST_SQL_HASH]);
});

/**
 * Returns text in which the cut-marker address starts `$into` characters before character `$cut`.
 *
 * Without spaces nothing gives a word boundary to cut at, so a cut there
 * falls inside the address. With spaces the address follows words, as in a
 * stored message or job description.
 *
 * @param int $cut The length the text is cut to.
 * @param int $into How much of the address comes before the cut.
 * @param bool $spaced Whether to put words before the address.
 * @return string
 */
function privacyPathsTestAcross(int $cut, int $into, bool $spaced = false): string
{
    $before = $cut - $into;

    if (!$spaced) {
        return str_repeat('x', $before - 1) . '"' . PRIVACY_PATHS_TEST_CUT_EMAIL . '"}';
    }

    $words = rtrim(str_repeat('word ', intdiv($before, 5)));

    return $words . str_repeat('x', $before - strlen($words) - 1) . ' ' . PRIVACY_PATHS_TEST_CUT_EMAIL . ' about the order';
}

/**
 * Returns every text that takes an error out of the site: the MCP results, Copy for AI and the GitHub issue draft.
 *
 * @param int $errorId The error ID.
 * @param int|null $occurrenceId An occurrence for the MCP occurrence tool, or null.
 * @return array<string, string> The texts, by surface.
 */
function privacyPathsTestOutbound(int $errorId, ?int $occurrenceId = null): array
{
    $draft = Hiccup::getInstance()->getIssues()->draftFor($errorId, true, true, true);

    return [
        ...privacyPathsTestMcp($errorId, $occurrenceId),
        'Copy for AI' => Hiccup::getInstance()->getAiPrompt()->forError($errorId),
        'GitHub issue' => $draft->title . "\n" . $draft->body,
    ];
}

/**
 * Inserts an error with the given message and last environment.
 *
 * @param string $message The stored message.
 * @param array<string, mixed>|null $context The stored environment.
 * @return int The error ID.
 */
function privacyPathsTestStoredError(string $message, ?array $context = null): int
{
    $now = Db::prepareDateForDb(new DateTime('now', new DateTimeZone('UTC')));

    Db::insert(ErrorRecord::tableName(), [
        'fingerprint' => sha1(random_bytes(20)),
        'class' => 'RuntimeException',
        'message' => $message,
        'file' => 'modules/Orders.php',
        'line' => 1,
        'source' => 'queue',
        'environment' => 'production',
        'status' => 'unresolved',
        'count' => 1,
        'firstSeen' => $now,
        'lastSeen' => $now,
        'lastContext' => $context === null ? null : Json::encode($context),
        'dateCreated' => $now,
        'dateUpdated' => $now,
        'uid' => StringHelper::UUID(),
    ]);

    return (int)Craft::$app->getDb()->getLastInsertID(ErrorRecord::tableName());
}

/**
 * Returns an exception whose message runs past 2000 characters and whose previous exception's runs past 500, each with the cut-marker address across the cut.
 *
 * @param int $into How much of each address comes before its cut.
 * @return RuntimeException
 */
function privacyPathsTestCutException(int $into): RuntimeException
{
    $previous = new LogicException(privacyPathsTestAcross(OccurrenceFactory::MAX_CHAIN_MESSAGE_LENGTH, $into, true));

    return new RuntimeException(privacyPathsTestAcross(2000, $into, true), 0, $previous);
}

describe('An email address across a cut', function() {
    // Headings are cut at 120 characters and summaries at 140, so each surface
    // has to blank the text before it cuts it. A cut inside the name would
    // otherwise leave `siobha…`, and one inside the domain `siobhan@exa…`.
    it('blanks the address in every heading and summary that leaves the site', function(int $cut, int $into) {
        $id = privacyPathsTestStoredError(privacyPathsTestAcross($cut, $into));

        $texts = privacyPathsTestOutbound($id);
        $leaks = array_keys(array_filter($texts, fn(string $text): bool => str_contains($text, PRIVACY_PATHS_TEST_CUT_NAME)));

        expect($leaks)->toBe([]);

        foreach ($texts as $surface => $text) {
            expect(str_contains($text, 'xxxxx'))->toBeTrue("$surface lost the message");
        }
    })->with([
        'heading, cut inside the name' => [ErrorHeading::MAX_LENGTH, 6],
        'heading, cut inside the domain' => [ErrorHeading::MAX_LENGTH, 23],
        'summary, cut inside the name' => [MessageSummary::MAX_LENGTH, 6],
        'summary, cut inside the domain' => [MessageSummary::MAX_LENGTH, 23],
    ]);

    // Capture keeps 200 characters of a job description or console argument,
    // 500 of a previous exception's message and 2000 of the message, so the
    // stored text can already end partway through an address.
    it('blanks an address that capture cut after its @', function(int $into) {
        $stored = fn(int $length): string => mb_substr(privacyPathsTestAcross($length, $into, true), 0, $length);
        $ending = '@' . substr('example.test', 0, $into - 18);
        $id = privacyPathsTestStoredError('Sync failed', [
            'job' => ['class' => 'modules\\jobs\\Sync', 'description' => $stored(Craft5Capture::MAX_JOB_DESCRIPTION_LENGTH)],
            'command' => ['route' => 'sync/run', 'arguments' => ['--notify=' . $stored(Craft5Capture::MAX_COMMAND_ARGUMENT_LENGTH - 9)]],
        ]);
        $captured = Hiccup::getInstance()->getRecorder()->capture(privacyPathsTestCutException($into), Source::WEB);
        $occurrence = (new Query())->select(['id', 'message', 'chain'])->from(OccurrenceRecord::tableName())->where(['errorId' => $captured])->one();

        expect($captured)->toBeInt()
            ->and(mb_strlen((string)$occurrence['message']))->toBe(2000)
            ->and((string)$occurrence['message'])->toEndWith($ending)
            ->and(Json::decode((string)$occurrence['chain'])[0]['message'])->toEndWith($ending);

        $texts = [
            'job and command' => privacyPathsTestOutbound($id),
            'message and chain' => privacyPathsTestOutbound((int)$captured, (int)$occurrence['id']),
        ];

        $leaks = [];

        foreach ($texts as $case => $surfaces) {
            foreach ($surfaces as $surface => $text) {
                if (str_contains($text, PRIVACY_PATHS_TEST_CUT_MARKER)) {
                    $leaks[] = "$case: $surface";
                }
            }
        }

        expect($leaks)->toBe([])
            ->and($texts['job and command']['Copy for AI'])->toContain(PRIVACY_PATHS_TEST_CUT_WORDS)
            ->and($texts['job and command'][HiccupCapability::TOOL_ERRORS_GET])->toContain(PRIVACY_PATHS_TEST_CUT_WORDS);

        foreach ($texts['message and chain'] as $surface => $text) {
            expect(str_contains($text, PRIVACY_PATHS_TEST_CUT_WORDS))->toBeTrue("$surface lost the message");
        }
    })->with([
        'nothing after the @' => [18],
        'part of the domain' => [21],
    ]);
});
