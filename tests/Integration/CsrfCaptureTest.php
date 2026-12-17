<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

use Carbon\CarbonImmutable;
use craft\db\Query;
use craft\elements\User;
use craft\events\ExceptionEvent;
use craft\helpers\App;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use craft\web\ErrorHandler as WebErrorHandler;
use craft\web\Request;
use johnhenry\hiccup\Hiccup;
use johnhenry\hiccup\events\DefineErrorPanelsEvent;
use johnhenry\hiccup\helpers\CsrfFailure;
use johnhenry\hiccup\panels\StaticCachePanel;
use johnhenry\hiccup\records\ErrorRecord;
use johnhenry\hiccup\records\ErrorTagRecord;
use johnhenry\hiccup\records\OccurrenceRecord;
use johnhenry\hiccupcore\RequestSnapshot;
use johnhenry\hiccupcore\Status;
use yii\base\Event;
use yii\base\InlineAction;
use yii\caching\ArrayCache;
use yii\web\BadRequestHttpException;
use yii\web\Controller;

beforeEach(function() {
    $cache = Craft::$app->getCache();
    expect($cache)->toBeInstanceOf(ArrayCache::class);
    $cache->flush();

    // Earlier tests can leave craft-pest's own request class in place, which
    // fixes its method, so these tests run against a plain web request.
    $this->server = $_SERVER;
    $this->originalRequest = Craft::$app->getRequest();
    $request = Craft::createObject(App::webRequestConfig());
    $request->setHostInfo('https://site.test');
    Craft::$app->set('request', $request);
});

afterEach(function() {
    $_SERVER = $this->server;
    Craft::$app->set('request', $this->originalRequest);
});

/**
 * Returns the request the app is serving, as a web request.
 *
 * @return Request
 *
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */
function csrfTestRequest(): Request
{
    $request = Craft::$app->getRequest();
    expect($request)->toBeInstanceOf(Request::class);

    return $request;
}

/**
 * Sets the method, referrer and body of the current request.
 *
 * @param string $method The HTTP method.
 * @param array<string, mixed> $body The body params.
 * @param string|null $referrer The Referer header, if any.
 * @return Request
 *
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */
function csrfTestPrepare(string $method, array $body = [], ?string $referrer = null): Request
{
    $request = csrfTestRequest();
    $_SERVER['REQUEST_METHOD'] = $method;
    $request->getHeaders()->remove('Referer');

    if ($referrer !== null) {
        $request->getHeaders()->set('Referer', $referrer);
    }

    $request->setBodyParams($body);

    return $request;
}

/**
 * Lets Yii's own CSRF check reject the current request, and returns what it throws.
 *
 * @return BadRequestHttpException
 *
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */
function csrfTestFailure(): BadRequestHttpException
{
    $request = csrfTestRequest();
    $request->enableCsrfValidation = true;
    $request->validateCsrfHeaderOnly = false;
    $controller = new Controller('csrf-test', Craft::$app);

    // Yii skips the check while the error handler is already handling an exception.
    $handler = Craft::$app->getErrorHandler();
    $handled = $handler->exception;
    $handler->exception = null;

    try {
        $controller->beforeAction(new InlineAction('submit', $controller, 'actionSubmit'));
    } catch (BadRequestHttpException $e) {
        return $e;
    } finally {
        $handler->exception = $handled;
    }

    throw new RuntimeException('The CSRF check let the request through.');
}

/**
 * Fires the web error handler's before-handle event for an exception.
 *
 * @param Throwable $e The exception.
 * @return void
 *
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */
function csrfTestHandle(Throwable $e): void
{
    Event::trigger(WebErrorHandler::class, WebErrorHandler::EVENT_BEFORE_HANDLE_EXCEPTION, new ExceptionEvent([
        'exception' => $e,
    ]));
}

/**
 * Inserts an error row and returns its id.
 *
 * @param array<string, mixed> $attributes Column overrides.
 * @return int The new error id.
 *
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */
function csrfTestRow(array $attributes = []): int
{
    $now = Db::prepareDateForDb(CarbonImmutable::now('UTC'));

    Db::insert(ErrorRecord::tableName(), array_merge([
        'fingerprint' => sha1(StringHelper::randomString(20)),
        'class' => BadRequestHttpException::class,
        'message' => Yii::t('yii', 'Unable to verify your data submission.'),
        'file' => 'vendor/yiisoft/yii2/web/Controller.php',
        'line' => 1,
        'source' => 'web',
        'environment' => 'test',
        'status' => Status::UNRESOLVED,
        'count' => 1,
        'firstSeen' => $now,
        'lastSeen' => $now,
        'lastFrames' => '[]',
        'dateCreated' => $now,
        'dateUpdated' => $now,
        'uid' => StringHelper::UUID(),
    ], $attributes));

    return (int)Craft::$app->getDb()->getLastInsertID(ErrorRecord::tableName());
}

/**
 * Adds a tag row to an error.
 *
 * @param int $errorId The error id.
 * @param string $key The tag key.
 * @param string $value The tag value.
 * @return void
 *
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */
function csrfTestTag(int $errorId, string $key, string $value): void
{
    Db::insert(ErrorTagRecord::tableName(), [
        'errorId' => $errorId,
        'tagKey' => $key,
        'tagValue' => $value,
        'count' => 1,
    ]);
}

/**
 * Runs the panel for an error row and returns the panels it added.
 *
 * @param int $errorId The error id.
 * @param StaticCachePanel|null $panel The panel, when a test needs to inject the cache lookups.
 * @return array<int, array{title: string, html: string}>
 *
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */
function csrfTestPanels(int $errorId, ?StaticCachePanel $panel = null): array
{
    $error = Hiccup::getInstance()->getInbox()->getError($errorId);
    $event = new DefineErrorPanelsEvent(['error' => $error]);
    ($panel ?? new StaticCachePanel())->handle($event);

    return $event->panels;
}

describe('Detecting a failed form submission', function() {
    it('detects Yii\'s CSRF failure on a POST', function() {
        $request = csrfTestPrepare('POST');

        expect(CsrfFailure::detect(csrfTestFailure(), $request))->toBeTrue();
    });

    it('does not detect it on a GET', function() {
        csrfTestPrepare('POST');
        $e = csrfTestFailure();
        $request = csrfTestPrepare('GET');

        expect(CsrfFailure::detect($e, $request))->toBeFalse();
    });

    it('does not detect another 400', function() {
        $request = csrfTestPrepare('POST');

        expect(CsrfFailure::detect(new BadRequestHttpException('Missing required parameter'), $request))->toBeFalse();
    });

    it('does not detect the message thrown from somewhere else', function() {
        $request = csrfTestPrepare('POST');
        $e = new BadRequestHttpException(Yii::t('yii', 'Unable to verify your data submission.'));

        expect(CsrfFailure::detect($e, $request))->toBeFalse();
    });

    it('does not detect another exception type', function() {
        $request = csrfTestPrepare('POST');

        expect(CsrfFailure::detect(new RuntimeException(Yii::t('yii', 'Unable to verify your data submission.')), $request))->toBeFalse();
    });
});

describe('Capturing a failed form submission', function() {
    it('records nothing while the setting is off', function() {
        Hiccup::getInstance()->getRecorder()->getStore()->db = Craft::$app->getDb();
        csrfTestPrepare('POST', ['action' => 'contact-form/send']);

        csrfTestHandle(csrfTestFailure());

        expect((int)(new Query())->from(ErrorRecord::tableName())->count())->toBe(0);
    });

    it('records it with the action and form page, and keeps the body in the stored request only, token masked', function() {
        Hiccup::getInstance()->getRecorder()->getStore()->db = Craft::$app->getDb();
        Hiccup::getInstance()->getSettings()->recordCsrfFailures = true;

        $host = csrfTestRequest()->getHostName();
        csrfTestPrepare('POST', [
            'action' => 'contact-form/send',
            'phone' => '+353 87 123 4567',
            'message' => 'secret-body-text',
            'CRAFT_CSRF_TOKEN' => 'tok-12345',
        ], 'https://' . $host . '/contact/us?ref=a-private-query');

        csrfTestHandle(csrfTestFailure());

        $tags = (new Query())->select(['tagKey', 'tagValue'])->from(ErrorTagRecord::tableName())->all();
        $byKey = [];
        foreach ($tags as $tag) {
            $byKey[$tag['tagKey']][] = $tag['tagValue'];
        }

        expect((int)(new Query())->from(ErrorRecord::tableName())->count())->toBe(1)
            ->and($byKey['action'])->toBe(['contact-form/send'])
            ->and($byKey['form-page'])->toBe(['/contact/us']);

        $dump = json_encode([
            (new Query())->from(ErrorRecord::tableName())->all(),
            $tags,
            (new Query())->from('{{%hiccup_error_days}}')->all(),
        ]);

        expect($dump)->not->toContain('4567')
            ->and($dump)->not->toContain('secret-body-text')
            ->and($dump)->not->toContain('tok-12345')
            ->and($dump)->not->toContain('a-private-query');

        $occurrence = (new Query())->from(OccurrenceRecord::tableName())->one();
        $request = json_decode((string)$occurrence['request'], true);
        unset($occurrence['request']);

        expect($request['body']['phone'])->toBe('+353 87 123 4567')
            ->and($request['body']['message'])->toBe('secret-body-text')
            ->and($request['body']['CRAFT_CSRF_TOKEN'])->toBe(RequestSnapshot::MASK)
            ->and(json_encode($request))->not->toContain('tok-12345')
            ->and(json_encode($occurrence))->not->toContain('4567')
            ->and(json_encode($occurrence))->not->toContain('secret-body-text');
    });

    it('keeps nothing from the body while request details are off', function() {
        Hiccup::getInstance()->getRecorder()->getStore()->db = Craft::$app->getDb();
        Hiccup::getInstance()->getSettings()->recordCsrfFailures = true;
        Hiccup::getInstance()->getSettings()->storeRequestDetails = false;

        csrfTestPrepare('POST', [
            'action' => 'contact-form/send',
            'phone' => '+353 87 123 4567',
            'message' => 'secret-body-text',
        ]);

        csrfTestHandle(csrfTestFailure());

        $dump = json_encode([
            (new Query())->from(ErrorRecord::tableName())->all(),
            (new Query())->from(ErrorTagRecord::tableName())->all(),
            (new Query())->from(OccurrenceRecord::tableName())->all(),
        ]);

        expect((int)(new Query())->from(OccurrenceRecord::tableName())->count())->toBe(1)
            ->and($dump)->not->toContain('4567')
            ->and($dump)->not->toContain('secret-body-text');
    });

    it('leaves out an action that does not look like one', function() {
        Hiccup::getInstance()->getRecorder()->getStore()->db = Craft::$app->getDb();
        Hiccup::getInstance()->getSettings()->recordCsrfFailures = true;
        csrfTestPrepare('POST', ['action' => 'Not An Action <b>']);

        csrfTestHandle(csrfTestFailure());

        $keys = (new Query())->select(['tagKey'])->from(ErrorTagRecord::tableName())->column();

        expect($keys)->not->toContain('action');
    });

    it('leaves out a referrer from another host', function() {
        Hiccup::getInstance()->getRecorder()->getStore()->db = Craft::$app->getDb();
        Hiccup::getInstance()->getSettings()->recordCsrfFailures = true;
        csrfTestPrepare('POST', ['action' => 'contact-form/send'], 'https://elsewhere.example/contact');

        csrfTestHandle(csrfTestFailure());

        $keys = (new Query())->select(['tagKey'])->from(ErrorTagRecord::tableName())->column();

        expect($keys)->not->toContain('form-page')
            ->and($keys)->toContain('action');
    });

    it('still drops a 400 that is not a failed form submission', function() {
        Hiccup::getInstance()->getRecorder()->getStore()->db = Craft::$app->getDb();
        Hiccup::getInstance()->getSettings()->recordCsrfFailures = true;
        csrfTestPrepare('POST');

        csrfTestHandle(new BadRequestHttpException('Missing required parameter'));

        expect((int)(new Query())->from(ErrorRecord::tableName())->count())->toBe(0);
    });
});

describe('The static cache panel', function() {
    it('adds nothing to an error that is not a failed form submission', function() {
        $id = csrfTestRow(['class' => RuntimeException::class, 'message' => 'Something else']);

        expect(csrfTestPanels($id))->toBe([]);
    });

    it('explains the stale token and the generic fix for a failed form submission', function() {
        $id = csrfTestRow();
        $panel = new StaticCachePanel(blitzEnabled: false);

        $panels = csrfTestPanels($id, $panel);

        expect($panels)->toHaveCount(1)
            ->and($panels[0]['title'])->toBe('Static cache')
            ->and($panels[0]['html'])->toContain('static cache')
            ->and($panels[0]['html'])->toContain('exclude')
            ->and($panels[0]['html'])->not->toContain('craft.blitz.csrfInput()');
    });

    it('names Blitz and its CSRF helper when Blitz is enabled', function() {
        $id = csrfTestRow();

        $panels = csrfTestPanels($id, new StaticCachePanel(blitzEnabled: true, cachedLookup: fn() => []));

        expect($panels[0]['html'])->toContain('Blitz')
            ->and($panels[0]['html'])->toContain('craft.blitz.csrfInput()');
    });

    it('says spam bots cause it too, and does not claim an enquiry was lost', function() {
        $html = csrfTestPanels(csrfTestRow(), new StaticCachePanel(blitzEnabled: false))[0]['html'];

        expect($html)->toContain('Spam bots')
            ->and($html)->not->toContain('enquiry is lost');
    });

    it('does not blame the cache when Formie fetches its own fresh token', function() {
        $id = csrfTestRow();
        csrfTestTag($id, 'action', 'formie/submissions/submit');
        csrfTestTag($id, 'form-page', '/contact');

        $panel = new StaticCachePanel(blitzEnabled: true, cachedLookup: fn(array $paths) => $paths, formieRefreshes: true);
        $html = csrfTestPanels($id, $panel)[0]['html'];

        expect($html)->toContain('went to Formie')
            ->and($html)->not->toContain('craft.blitz.csrfInput()')
            ->and($html)->not->toContain('in the Blitz cache right now')
            ->and($html)->not->toContain('exclude the form pages');
    });

    it('keeps the Blitz fix when Formie does not refresh, or another form failed too', function(bool $refreshes, array $actions) {
        $id = csrfTestRow();

        foreach ($actions as $action) {
            csrfTestTag($id, 'action', $action);
        }

        $panel = new StaticCachePanel(blitzEnabled: true, cachedLookup: fn() => [], formieRefreshes: $refreshes);
        $html = csrfTestPanels($id, $panel)[0]['html'];

        expect($html)->toContain('craft.blitz.csrfInput()')
            ->and($html)->not->toContain('went to Formie');
    })->with([
        'Formie does not refresh' => [false, ['formie/submissions/submit']],
        'another form failed too' => [true, ['formie/submissions/submit', 'contact-form/send']],
        'no action recorded' => [true, []],
    ]);

    it('lists the form pages Blitz has cached right now', function() {
        $id = csrfTestRow();
        csrfTestTag($id, 'form-page', '/contact');
        csrfTestTag($id, 'form-page', '/newsletter');

        $panel = new StaticCachePanel(
            blitzEnabled: true,
            cachedLookup: fn(array $paths) => array_values(array_intersect($paths, ['/contact'])),
        );
        $html = csrfTestPanels($id, $panel)[0]['html'];

        expect($html)->toContain('/contact')
            ->and($html)->toContain('in the Blitz cache right now')
            ->and($html)->not->toContain('/newsletter');
    });

    it('looks up only the sites the error happened on', function() {
        $id = csrfTestRow();
        csrfTestTag($id, 'form-page', '/contact');
        csrfTestTag($id, 'site', 'shop');
        $seen = [];

        $panel = new StaticCachePanel(
            blitzEnabled: true,
            cachedLookup: function(array $paths, array $siteHandles) use (&$seen) {
                $seen = $siteHandles;

                return [];
            },
        );
        csrfTestPanels($id, $panel);

        expect($seen)->toBe(['shop']);
    });

    it('does not talk about Blitz caching when its caching is turned off', function() {
        $id = csrfTestRow();
        $lookups = 0;

        $panel = new StaticCachePanel(
            blitzEnabled: false,
            cachedLookup: function() use (&$lookups) {
                $lookups++;

                return [];
            },
            blitzCachingOff: true,
        );
        $html = csrfTestPanels($id, $panel)[0]['html'];

        expect($html)->toContain('caching is turned off')
            ->and($html)->not->toContain('craft.blitz.csrfInput()')
            ->and($lookups)->toBe(0);
    });

    it('escapes what it prints', function() {
        $id = csrfTestRow();
        csrfTestTag($id, 'form-page', '/<script>x</script>');

        $panel = new StaticCachePanel(blitzEnabled: true, cachedLookup: fn(array $paths) => $paths);
        $html = csrfTestPanels($id, $panel)[0]['html'];

        expect($html)->not->toContain('<script>x')
            ->and($html)->toContain('&lt;script&gt;');
    });

    it('does not throw when the cache lookup does', function() {
        $id = csrfTestRow();
        csrfTestTag($id, 'form-page', '/contact');

        $panel = new StaticCachePanel(
            blitzEnabled: true,
            cachedLookup: function() {
                throw new RuntimeException('storage offline');
            },
        );

        expect(csrfTestPanels($id, $panel)[0]['html'])->toContain('craft.blitz.csrfInput()');
    });

    it('is registered on the public panel event and shows on the error page', function() {
        $id = csrfTestRow();
        $admin = new User();
        $admin->username = 'csrf-admin-' . StringHelper::randomString(8);
        $admin->email = $admin->username . '@example.test';
        $admin->admin = true;
        expect(Craft::$app->getElements()->saveElement($admin))->toBeTrue();

        $this->actingAs($admin);

        $this->get('admin/hiccup/errors/' . $id)
            ->assertOk()
            ->assertSee('Static cache');
    });

    it('reads real Blitz cache when Blitz is enabled', function() {
        if (!Craft::$app->getPlugins()->isPluginEnabled('blitz')) {
            $this->markTestSkipped('Blitz is not enabled in this database.');
        }

        $id = csrfTestRow();
        csrfTestTag($id, 'form-page', '/definitely-not-cached-' . StringHelper::randomString(6));

        $html = csrfTestPanels($id)[0]['html'];

        expect($html)->toContain('Blitz');
    });
});

it('keeps the setting off by default', function() {
    expect(Hiccup::getInstance()->getSettings()->recordCsrfFailures)->toBeFalse()
        ->and(Hiccup::getInstance()->getSettings()->toPolicyConfig()->recordCsrfFailures)->toBeFalse();
});

