<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

use Carbon\CarbonImmutable;
use craft\db\Query;
use craft\elements\User;
use craft\enums\CmsEdition;
use craft\helpers\App;
use craft\helpers\Db;
use craft\helpers\Json;
use craft\helpers\StringHelper;
use craft\mail\Mailer;
use craft\services\UserPermissions;
use craft\web\Request;
use johnhenry\hiccup\controllers\ErrorsController;
use johnhenry\hiccup\Hiccup;
use johnhenry\hiccup\records\ActivityRecord;
use johnhenry\hiccup\records\ErrorDayRecord;
use johnhenry\hiccup\records\ErrorRecord;
use johnhenry\hiccup\records\ErrorTagRecord;
use johnhenry\hiccup\records\ErrorUserRecord;
use johnhenry\hiccup\records\OccurrenceRecord;
use johnhenry\hiccup\services\Alerts;
use johnhenry\hiccupcore\RequestSnapshot;
use johnhenry\hiccupcore\Source;
use johnhenry\hiccupcore\Status;
use johnhenry\hiccupcore\UserContext;
use yii\base\Event;
use yii\caching\ArrayCache;

// The personal values live here, away from any line a captured stack frame
// points at: Copy for AI quotes the code around in-app frames, and this file
// is in-app, so a literal near a frame would show up there as code.
const REQUEST_DETAILS_TEST_UA = 'Mozilla/5.0 (X11; Linux x86_64; rv:140.0) Gecko/20100101 Firefox/140.0 uadetailmarker';
const REQUEST_DETAILS_TEST_NAME = 'Jane Murphy';
const REQUEST_DETAILS_TEST_EMAIL = 'jane.murphy@example.com';
const REQUEST_DETAILS_TEST_PHONE = '+353 87 765 4321';
const REQUEST_DETAILS_TEST_MESSAGE = 'My parcel never came, can you check it?';
const REQUEST_DETAILS_TEST_LANGUAGE = 'en-IE,en;q=0.9';
const REQUEST_DETAILS_TEST_IP = '203.0.113.9';
const REQUEST_DETAILS_TEST_URL = 'https://site.test/contact?ref=urlmarker&token=querytokenmarker';


beforeEach(function() {
    $cache = Craft::$app->getCache();
    expect($cache)->toBeInstanceOf(ArrayCache::class);
    $cache->flush();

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
 * Saves a throwaway user and returns it.
 *
 * @return User
 */
function requestDetailsTestUser(): User
{
    $user = new User();
    $user->username = 'request-details-' . StringHelper::randomString(10);
    $user->email = $user->username . '@example.test';
    expect(Craft::$app->getElements()->saveElement($user))->toBeTrue();

    return $user;
}

/**
 * Runs a callback while the app serves a POST contact-form request, restoring the request after.
 *
 * @param callable $callback The callback.
 * @param array<string, mixed> $body The body params.
 * @return mixed What the callback returned.
 */
function requestDetailsTestDuringPost(callable $callback, array $body = []): mixed
{
    $server = $_SERVER;
    $original = Craft::$app->getRequest();

    /** @var Request $request */
    $request = Craft::createObject(App::webRequestConfig());
    $request->setHostInfo('https://site.test');
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $headers = $request->getHeaders();
    $headers->set('User-Agent', REQUEST_DETAILS_TEST_UA);
    $headers->set('Cookie', 'CraftSessionId=cookiemarker123');
    $headers->set('Authorization', 'Bearer authmarker456');
    $headers->set('Accept-Language', REQUEST_DETAILS_TEST_LANGUAGE);
    $headers->set('X-Forwarded-For', REQUEST_DETAILS_TEST_IP);
    $request->setBodyParams($body ?: [
        'action' => 'contact-form/send',
        'fromName' => REQUEST_DETAILS_TEST_NAME,
        'fromEmail' => REQUEST_DETAILS_TEST_EMAIL,
        'phone' => REQUEST_DETAILS_TEST_PHONE,
        'message' => REQUEST_DETAILS_TEST_MESSAGE,
        'password' => 'hunter2secret',
        'CRAFT_CSRF_TOKEN' => 'csrfmarker789',
    ]);
    Craft::$app->set('request', $request);

    try {
        return $callback();
    } finally {
        $_SERVER = $server;
        Craft::$app->set('request', $original);
    }
}

/**
 * Captures one web error during the contact-form POST.
 *
 * @param UserContext|null $userContext The signed-in user's context.
 * @return int The error id.
 */
function requestDetailsTestCapture(?UserContext $userContext = null): int
{
    $id = requestDetailsTestDuringPost(fn() => Hiccup::getInstance()->getRecorder()->capture(
        new RuntimeException('Mailer refused the contact form'),
        Source::WEB,
        REQUEST_DETAILS_TEST_URL,
        500,
        $userContext,
    ));

    expect($id)->toBeInt();

    return $id;
}

/**
 * Returns the newest stored occurrence of an error.
 *
 * @param int $errorId The error id.
 * @return array<string, mixed>
 */
function requestDetailsTestOccurrence(int $errorId): array
{
    $row = (new Query())
        ->from(OccurrenceRecord::tableName())
        ->where(['errorId' => $errorId])
        ->orderBy(['id' => SORT_DESC])
        ->one();
    expect($row)->toBeArray();

    return $row;
}

/**
 * Inserts an error and one occurrence whose request is given.
 *
 * @param array<string, mixed> $request The stored request.
 * @param int|null $userId The occurrence's user.
 * @return array{error: int, occurrence: int}
 */
function requestDetailsTestStored(array $request, ?int $userId = null): array
{
    $now = CarbonImmutable::now('UTC');

    Db::insert(ErrorRecord::tableName(), [
        'fingerprint' => sha1(StringHelper::randomString(20)),
        'class' => 'RuntimeException',
        'message' => 'Mailer refused the contact form',
        'file' => 'modules/Contact.php',
        'line' => 10,
        'source' => 'web',
        'statusCode' => 500,
        'environment' => 'production',
        'status' => Status::UNRESOLVED,
        'count' => 1,
        'userCount' => $userId === null ? 0 : 1,
        'anonymousCount' => $userId === null ? 1 : 0,
        'firstSeen' => Db::prepareDateForDb($now),
        'lastSeen' => Db::prepareDateForDb($now),
        'dateCreated' => Db::prepareDateForDb($now),
        'dateUpdated' => Db::prepareDateForDb($now),
        'uid' => StringHelper::UUID(),
    ]);
    $errorId = (int)Craft::$app->getDb()->getLastInsertID(ErrorRecord::tableName());

    Db::insert(OccurrenceRecord::tableName(), [
        'errorId' => $errorId,
        'occurredAt' => Db::prepareDateForDb($now),
        'source' => 'web',
        'message' => 'Mailer refused the contact form',
        'url' => $request['url'] ?? null,
        'statusCode' => 500,
        'userId' => $userId,
        'frames' => '[]',
        'request' => Json::encode($request),
        'tags' => '{}',
    ]);

    return ['error' => $errorId, 'occurrence' => (int)Craft::$app->getDb()->getLastInsertID(OccurrenceRecord::tableName())];
}

/**
 * Returns a stored request with many headers, a JSON body and an upload.
 *
 * @param array<string, mixed> $overrides Keys to replace.
 * @return array<string, mixed>
 */
function requestDetailsTestRequest(array $overrides = []): array
{
    return array_merge([
        'method' => 'POST',
        'url' => 'https://site.test/contact?ref=a',
        'headers' => [
            'accept' => 'text/html',
            'accept-language' => 'en-IE',
            'cookie' => RequestSnapshot::MASK,
            'host' => 'site.test',
            'origin' => 'https://site.test',
            'referer' => 'https://site.test/contact',
            'x-forwarded-for' => '203.0.113.9',
            'x-seventh-header' => 'seventhvalue',
        ],
        'body' => ['fromEmail' => 'jane.murphy@example.com', 'message' => 'Hello <script>alert(1)</script>', 'items' => ['a' => 1]],
        'bodyTruncated' => false,
        'bodySize' => 120,
        'files' => [['name' => 'invoice.pdf', 'size' => 2048, 'type' => 'application/pdf']],
        'userAgent' => REQUEST_DETAILS_TEST_UA,
    ], $overrides);
}

/**
 * Saves a control panel user who may view the inbox, plus any extra permissions.
 *
 * @param string[] $extra Extra permission names.
 * @return User
 */
function requestDetailsTestViewer(array $extra = []): User
{
    $viewer = requestDetailsTestUser();
    test()->grants[$viewer->id] = ['accessCp', 'accessPlugin-hiccup', ErrorsController::PERMISSION_VIEW, ...$extra];

    return $viewer;
}

/**
 * Parses a page for XPath queries.
 *
 * @param string $html The page.
 * @return DOMXPath
 */
function requestDetailsTestXpath(string $html): DOMXPath
{
    $document = new DOMDocument();
    libxml_use_internal_errors(true);
    $document->loadHTML($html);
    libxml_clear_errors();

    return new DOMXPath($document);
}

describe('Storing request details', function() {
    it('stores the request with only credentials masked', function() {
        $request = Json::decode(requestDetailsTestOccurrence(requestDetailsTestCapture())['request']);

        expect($request['method'])->toBe('POST')
            ->and($request['url'])->toBe('https://site.test/contact?ref=urlmarker&token=%5Bmasked%5D')
            ->and($request['headers']['cookie'])->toBe(RequestSnapshot::MASK)
            ->and($request['headers']['authorization'])->toBe(RequestSnapshot::MASK)
            ->and($request['headers']['accept-language'])->toBe('en-IE,en;q=0.9')
            ->and($request['body']['fromEmail'])->toBe('jane.murphy@example.com')
            ->and($request['body']['phone'])->toBe('+353 87 765 4321')
            ->and($request['body']['message'])->toBe('My parcel never came, can you check it?')
            ->and($request['body']['password'])->toBe(RequestSnapshot::MASK)
            ->and($request['body']['CRAFT_CSRF_TOKEN'])->toBe(RequestSnapshot::MASK)
            ->and($request['userAgent'])->toBe(REQUEST_DETAILS_TEST_UA);

        expect(json_encode($request))->not->toContain('hunter2secret')
            ->not->toContain('csrfmarker789')
            ->not->toContain('cookiemarker123')
            ->not->toContain('authmarker456')
            ->not->toContain('querytokenmarker');
    });

    it('keeps the user agent in the stored request only', function() {
        $id = requestDetailsTestCapture();
        $occurrence = requestDetailsTestOccurrence($id);

        foreach ([ErrorRecord::class, ErrorDayRecord::class, ErrorUserRecord::class, ErrorTagRecord::class, ActivityRecord::class] as $record) {
            foreach ((new Query())->from($record::tableName())->all() as $row) {
                expect(json_encode($row))->not->toContain('uadetailmarker');
            }
        }

        unset($occurrence['request']);
        expect(json_encode($occurrence))->not->toContain('uadetailmarker');
    });

    it('stores no request while the setting is off', function() {
        Hiccup::getInstance()->getSettings()->storeRequestDetails = false;

        $occurrence = requestDetailsTestOccurrence(requestDetailsTestCapture());

        expect($occurrence['request'])->toBeNull()
            ->and(json_encode($occurrence))->not->toContain('jane.murphy@example.com')
            ->not->toContain('uadetailmarker');
    });
});

describe('Masking the same names everywhere', function() {
    it('masks a Commerce card number posted under paymentForm, keeping the card holder name', function() {
        $id = requestDetailsTestDuringPost(fn() => Hiccup::getInstance()->getRecorder()->capture(
            new RuntimeException('Gateway refused the card'),
            Source::WEB,
            'https://site.test/checkout/pay',
            500,
        ), [
            'action' => 'commerce/payments/pay',
            'gatewayId' => '1',
            'paymentForm' => ['dummy' => [
                'firstName' => 'Card',
                'lastName' => 'Holder',
                'number' => '4111111111111111',
                'month' => '12',
                'year' => '2030',
                'cvv' => '737',
            ]],
        ]);

        $occurrence = requestDetailsTestOccurrence($id);
        $card = Json::decode($occurrence['request'])['body']['paymentForm']['dummy'];

        expect($card)->toBe([
            'firstName' => 'Card',
            'lastName' => 'Holder',
            'number' => RequestSnapshot::MASK,
            'month' => RequestSnapshot::MASK,
            'year' => RequestSnapshot::MASK,
            'cvv' => RequestSnapshot::MASK,
        ])->and(json_encode($occurrence))->not->toContain('4111111111111111');
    });

    it('masks jwt, session and signature in the occurrence URL, the stored request URL and the Referer', function(bool $storeRequest) {
        Hiccup::getInstance()->getSettings()->storeRequestDetails = $storeRequest;

        $id = requestDetailsTestDuringPost(function() {
            Craft::$app->getRequest()->getHeaders()->set('Referer', 'https://site.test/from?session=refsessionmarker&step=2');

            return Hiccup::getInstance()->getRecorder()->capture(
                new RuntimeException('Signed link failed'),
                Source::WEB,
                'https://site.test/download?jwt=jwtmarker&signature=sigmarker&resetToken=resetmarker&file=a.pdf',
                500,
            );
        });

        $occurrence = requestDetailsTestOccurrence($id);
        $error = (new Query())->from(ErrorRecord::tableName())->where(['id' => $id])->one();

        expect($occurrence['url'])->toBe('https://site.test/download?jwt=%5Bmasked%5D&signature=%5Bmasked%5D&resetToken=%5Bmasked%5D&file=a.pdf')
            ->and($error['url'])->toBe($occurrence['url']);

        foreach (['jwtmarker', 'sigmarker', 'resetmarker', 'refsessionmarker'] as $marker) {
            expect(json_encode([$occurrence, $error]))->not->toContain($marker);
        }

        if ($storeRequest) {
            $request = Json::decode($occurrence['request']);

            // The same parameters are masked, with the same placeholder.
            expect($request['url'])->toBe($occurrence['url'])
                ->and($request['headers']['referer'])->toBe('https://site.test/from?session=%5Bmasked%5D&step=2');
        }
    })->with([true, false]);
});

describe('Who sees request details', function() {
    it('uses the hiccup:view-request permission handle', function() {
        expect(ErrorsController::PERMISSION_VIEW_REQUEST)->toBe('hiccup:view-request');
    });

    it('returns request data from the inbox only when asked for it', function() {
        $ids = requestDetailsTestStored(requestDetailsTestRequest());
        $inbox = Hiccup::getInstance()->getInbox();

        expect($inbox->getOccurrence($ids['error'], $ids['occurrence'], false)['request'])->toBeNull()
            ->and($inbox->getOccurrence($ids['error'], $ids['occurrence'], true)['request']['userAgent'])->toBe(REQUEST_DETAILS_TEST_UA);
    });

    it('renders the request section with the permission', function() {
        $ids = requestDetailsTestStored(requestDetailsTestRequest());
        $this->actingAs(requestDetailsTestViewer([ErrorsController::PERMISSION_VIEW_REQUEST, ErrorsController::PERMISSION_VIEW_USERS]));

        $html = $this->get('admin/hiccup/errors/' . $ids['error'])->assertOk()->content;
        expect($html)->toContain('id="hc-request-heading"')
            ->and($html)->toContain('https://site.test/contact?ref=a')
            ->and($html)->toContain('>POST<')
            ->and(requestDetailsTestXpath($html)->query('//*[@id="hc-request-headers-heading"]//*[normalize-space(.)="Headers (8)"]')->length)->toBe(1)
            ->and($html)->toContain('seventhvalue')
            ->and($html)->toContain('jane.murphy@example.com')
            ->and($html)->toContain('Hello &lt;script&gt;alert(1)&lt;/script&gt;')
            ->and($html)->not->toContain('<script>alert(1)</script>')
            ->and($html)->toContain('invoice.pdf')
            ->and($html)->toContain('uadetailmarker');
    });

    it('lists every header in the closed Headers section, with no fold inside it', function() {
        $ids = requestDetailsTestStored(requestDetailsTestRequest());
        $this->actingAs(requestDetailsTestViewer([ErrorsController::PERMISSION_VIEW_REQUEST]));

        $html = $this->get('admin/hiccup/errors/' . $ids['error'])->assertOk()->content;
        $xpath = requestDetailsTestXpath($html);

        expect($xpath->query('//details[@id="hc-request-headers"]//*[@data-hc-rows-toggle]')->length)->toBe(0)
            ->and($xpath->query('//details[@id="hc-request-headers"]//table[contains(@class, "hc-kv-table")]//tr')->length)->toBe(8)
            ->and($xpath->query('//details[@id="hc-request-headers"][not(@open)]')->length)->toBe(1)
            ->and($html)->toContain('seventhvalue');
    });

    it('gives each section of the right column a labelled copy button', function() {
        $ids = requestDetailsTestStored(requestDetailsTestRequest());
        $this->actingAs(requestDetailsTestViewer([ErrorsController::PERMISSION_VIEW_REQUEST]));

        $html = $this->get('admin/hiccup/errors/' . $ids['error'])->assertOk()->content;
        $xpath = requestDetailsTestXpath($html);
        $labels = [];

        /** @var DOMElement $button */
        foreach ($xpath->query('//button[@data-hc-copy-text]') as $button) {
            $labels[] = $button->getAttribute('aria-label');
        }

        expect($labels)->toContain('Copy headers', 'Copy body')
            ->and($labels)->not->toContain('Copy request')
            ->and($xpath->query('//button[normalize-space(.)="Copy as cURL"]')->length)->toBe(1)
            ->and($xpath->query('//button[@aria-label="Copy headers"]')->item(0)->getAttribute('data-hc-copy-text'))->toContain('x-seventh-header: seventhvalue');
    });

    it('pretty-prints the body with highlighted keys and values, escaping what was stored', function() {
        $ids = requestDetailsTestStored(requestDetailsTestRequest(['body' => '{"customer":{"name":"<script>alert(1)</script>","age":42,"vip":true,"note":null},"token":"[masked]"}']));
        $this->actingAs(requestDetailsTestViewer([ErrorsController::PERMISSION_VIEW_REQUEST, ErrorsController::PERMISSION_VIEW_USERS]));

        $html = $this->get('admin/hiccup/errors/' . $ids['error'])->assertOk()->content;

        expect($html)->toContain('<span class="hc-code-key">"customer"</span>')
            ->and($html)->toContain('<span class="hc-code-key">"name"</span>')
            ->and($html)->toContain('<span class="hc-code-string">"&lt;script&gt;alert(1)&lt;/script&gt;"</span>')
            ->and($html)->toContain('<span class="hc-code-number">42</span>')
            ->and($html)->toContain('<span class="hc-code-bool">true</span>')
            ->and($html)->toContain('<span class="hc-code-null">null</span>')
            ->and($html)->toContain('<span class="hc-code-key">"token"</span>: <span class="hc-code-muted">[masked]</span>')
            ->and($html)->not->toContain('<script>alert(1)</script>')
            ->and($html)->toContain("\n  <span class=\"hc-code-key\">\"customer\"</span>");
    });

    it('renders a form-encoded body as the same key and value structure', function() {
        $ids = requestDetailsTestStored(requestDetailsTestRequest(['body' => 'fromEmail=jane%40example.com&message=Hi+there']));
        $this->actingAs(requestDetailsTestViewer([ErrorsController::PERMISSION_VIEW_REQUEST, ErrorsController::PERMISSION_VIEW_USERS]));

        $html = $this->get('admin/hiccup/errors/' . $ids['error'])->assertOk()->content;

        expect($html)->toContain('<span class="hc-code-key">"fromEmail"</span>')
            ->and($html)->toContain('<span class="hc-code-string">"jane@example.com"</span>')
            ->and($html)->toContain('<span class="hc-code-string">"Hi there"</span>');
    });

    it('renders parsed form fields as the same key and value structure', function() {
        $ids = requestDetailsTestStored(requestDetailsTestRequest(['body' => ['fromEmail' => 'flat@example.com', 'subject' => 'Order 12']]));
        $this->actingAs(requestDetailsTestViewer([ErrorsController::PERMISSION_VIEW_REQUEST, ErrorsController::PERMISSION_VIEW_USERS]));

        $html = $this->get('admin/hiccup/errors/' . $ids['error'])->assertOk()->content;

        expect($html)->toContain('<span class="hc-code-key">"fromEmail"</span>: <span class="hc-code-string">"flat@example.com"</span>')
            ->and($html)->toContain('<span class="hc-code-key">"subject"</span>: <span class="hc-code-string">"Order 12"</span>');
    });

    it('shows a raw body that is neither JSON nor a form as plain text', function() {
        $ids = requestDetailsTestStored(requestDetailsTestRequest(['body' => 'Just <b>some</b> text, no structure']));
        $this->actingAs(requestDetailsTestViewer([ErrorsController::PERMISSION_VIEW_REQUEST]));

        $html = $this->get('admin/hiccup/errors/' . $ids['error'])->assertOk()->content;

        expect($html)->toContain('Just &lt;b&gt;some&lt;/b&gt; text, no structure')
            ->and($html)->not->toContain('<b>some</b>');
    });

    it('notes a truncated body', function() {
        $ids = requestDetailsTestStored(requestDetailsTestRequest(['body' => str_repeat('a', 100), 'bodyTruncated' => true, 'bodySize' => 200000]));
        $this->actingAs(requestDetailsTestViewer([ErrorsController::PERMISSION_VIEW_REQUEST]));

        $html = $this->get('admin/hiccup/errors/' . $ids['error'])->assertOk()->content;

        expect($html)->toContain('data-hc-request-truncated');
    });

    it('shows a withheld body without the truncation note', function() {
        $ids = requestDetailsTestStored(requestDetailsTestRequest(['body' => RequestSnapshot::UNSTORED_BODY, 'bodyTruncated' => true, 'bodyWithheld' => true, 'bodySize' => 300]));
        $this->actingAs(requestDetailsTestViewer([ErrorsController::PERMISSION_VIEW_REQUEST]));

        $html = $this->get('admin/hiccup/errors/' . $ids['error'])->assertOk()->content;

        expect($html)->toContain('<span class="hc-code-muted">[Body not stored: it could not be parsed and may contain credentials]</span>')
            ->and($html)->not->toContain('data-hc-request-truncated');
    });

    it('leaves the request section out without the permission', function() {
        $ids = requestDetailsTestStored(requestDetailsTestRequest());
        $this->actingAs(requestDetailsTestViewer([ErrorsController::PERMISSION_VIEW_USERS]));

        $html = $this->get('admin/hiccup/errors/' . $ids['error'])->assertOk()->content;

        expect($html)->not->toContain('id="hc-request-heading"')
            ->and($html)->not->toContain('seventhvalue')
            ->and($html)->not->toContain('jane.murphy@example.com')
            ->and($html)->not->toContain('uadetailmarker')
            ->and($html)->not->toContain('invoice.pdf')
            ->and($html)->not->toContain('https://site.test/contact?ref=a');
    });
});

describe('Nothing goes out', function() {
    beforeEach(function() {
        $this->sent = [];
        $mailer = Craft::$app->getMailer();
        $mailer->useFileTransport = true;
        $mailer->fileTransportPath = sys_get_temp_dir() . '/hiccup-request-details-test';
        $sent = &$this->sent;
        Event::on(Mailer::class, Mailer::EVENT_BEFORE_SEND, $this->mailHandler = function($event) use (&$sent) {
            $sent[] = $event->message->toString();
        });

        Hiccup::getInstance()->getSettings()->alertRecipients = 'ops@example.test';
    });

    afterEach(function() {
        Event::off(Mailer::class, Mailer::EVENT_BEFORE_SEND, $this->mailHandler);
        Craft::$app->getMailer()->useFileTransport = false;
        (new ReflectionProperty(Alerts::class, '_queuedJobId'))->setValue(null, null);
    });

    it('keeps the stored request, user and occurrence URL out of alerts, GitHub drafts and Copy for AI', function() {
        $user = requestDetailsTestUser();
        $id = requestDetailsTestCapture(new UserContext((int)$user->id));
        $plugin = Hiccup::getInstance();

        expect(requestDetailsTestOccurrence($id)['request'])->toContain(REQUEST_DETAILS_TEST_EMAIL);

        expect($plugin->getAlerts()->sendPending())->toBe(1);

        $outbound = [
            'alert' => implode("\n", $this->sent),
            'github' => (function() use ($plugin, $id) {
                $draft = $plugin->getIssues()->draftFor($id, includeFrames: true, includeMessage: true, includeCode: true);

                return $draft->title . "\n" . $draft->body;
            })(),
            'ai' => $plugin->getAiPrompt()->forError($id),
        ];

        foreach ($outbound as $where => $text) {
            expect($text)->not->toBe('', $where);

            foreach ([
                REQUEST_DETAILS_TEST_EMAIL,
                REQUEST_DETAILS_TEST_PHONE,
                REQUEST_DETAILS_TEST_MESSAGE,
                REQUEST_DETAILS_TEST_NAME,
                REQUEST_DETAILS_TEST_LANGUAGE,
                REQUEST_DETAILS_TEST_IP,
                REQUEST_DETAILS_TEST_UA,
                explode('&', (string)parse_url(REQUEST_DETAILS_TEST_URL, PHP_URL_QUERY))[0],
                $user->email,
                $user->username,
            ] as $needle) {
                expect(str_contains($text, $needle))->toBeFalse("$where contains $needle");
            }
        }
    });
});
