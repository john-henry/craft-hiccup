<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

use craft\db\Query;
use craft\elements\User;
use craft\events\ExceptionEvent;
use craft\queue\Queue;
use craft\web\ErrorHandler as WebErrorHandler;
use johnhenry\hiccup\capture\Craft5Capture;
use johnhenry\hiccup\Hiccup;
use johnhenry\hiccup\helpers\CraftVersion;
use johnhenry\hiccup\records\ErrorRecord;
use johnhenry\hiccup\records\ErrorTagRecord;
use johnhenry\hiccup\records\ErrorUserRecord;
use johnhenry\hiccupcore\Fingerprinter;
use johnhenry\hiccupcore\Source;
use yii\base\Event;
use yii\caching\ArrayCache;
use yii\log\Logger;
use yii\console\Exception as ConsoleException;
use yii\console\UnknownCommandException;
use yii\queue\ExecEvent;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;
use yii\web\ServerErrorHttpException;

// Each exception below is constructed on its own line, because the fingerprint
// is the class, file and line: two tests sharing a line would share an error.

beforeEach(function() {
    $cache = Craft::$app->getCache();
    expect($cache)->toBeInstanceOf(ArrayCache::class);
    $cache->flush();

    Hiccup::getInstance()->getRecorder()->getStore()->db = Craft::$app->getDb();
});

afterEach(function() {
    Hiccup::getInstance()->getRecorder()->getStore()->db = null;
    Craft::$app->getUser()->setIdentity(null);
});

/**
 * Fires the web error handler's before-handle event for an exception.
 *
 * @param Throwable $e The exception.
 * @return void
 */
function craft5CaptureWeb(Throwable $e): void
{
    Event::trigger(WebErrorHandler::class, WebErrorHandler::EVENT_BEFORE_HANDLE_EXCEPTION, new ExceptionEvent([
        'exception' => $e,
    ]));
}

/**
 * Fires the queue's after-error event.
 *
 * @param Throwable $e The exception.
 * @param bool $retry Whether the job will be retried.
 * @return void
 */
function craft5CaptureQueue(Throwable $e, bool $retry): void
{
    Event::trigger(Queue::class, Queue::EVENT_AFTER_ERROR, new ExecEvent([
        'error' => $e,
        'retry' => $retry,
    ]));
}

/**
 * Returns how many error rows exist.
 *
 * @return int
 */
function craft5CaptureCount(): int
{
    return (int)(new Query())->from(ErrorRecord::tableName())->count();
}

it('knows which Craft it is running on', function() {
    expect(CraftVersion::isCraft6())->toBeFalse();
});

it('reads the status code from an HTTP exception only', function() {
    expect(Craft5Capture::statusCode(new NotFoundHttpException()))->toBe(404)
        ->and(Craft5Capture::statusCode(new RuntimeException('x')))->toBeNull();
});

it('records nothing for a 404', function() {
    craft5CaptureWeb(new NotFoundHttpException('nope'));

    expect(craft5CaptureCount())->toBe(0);
});

it('records a 500 with its URL as a web error', function() {
    craft5CaptureWeb(new ServerErrorHttpException('boom'));

    $row = (new Query())->from(ErrorRecord::tableName())->one();

    expect(craft5CaptureCount())->toBe(1)
        ->and($row['source'])->toBe(Source::WEB);
});

it('records a 403 for a signed-in user with a user row', function() {
    $user = new User();
    $user->username = 'hc-cap-' . mt_rand();
    $user->email = $user->username . '@example.com';
    expect(Craft::$app->getElements()->saveElement($user, false))->toBeTrue();
    Craft::$app->getUser()->setIdentity($user);

    craft5CaptureWeb(new ForbiddenHttpException('no'));

    expect(craft5CaptureCount())->toBe(1)
        ->and((int)(new Query())->from(ErrorUserRecord::tableName())->where(['userId' => $user->id])->count())->toBe(1);
});

it('records nothing for a 403 when nobody is signed in', function() {
    craft5CaptureWeb(new ForbiddenHttpException('no'));

    expect(craft5CaptureCount())->toBe(0);
});

it('records nothing when capture is disabled', function() {
    Hiccup::getInstance()->getSettings()->enabled = false;

    craft5CaptureWeb(new ServerErrorHttpException('off'));

    expect(craft5CaptureCount())->toBe(0);
});

it('records a queue error only once the job will not be retried', function() {
    $e = new RuntimeException('job failed');

    craft5CaptureQueue($e, true);
    expect(craft5CaptureCount())->toBe(0);

    craft5CaptureQueue($e, false);
    $row = (new Query())->from(ErrorRecord::tableName())->one();

    expect(craft5CaptureCount())->toBe(1)
        ->and($row['source'])->toBe(Source::QUEUE);
});

it('skips queue errors when queue capture is off', function() {
    Hiccup::getInstance()->getSettings()->captureQueue = false;

    craft5CaptureQueue(new RuntimeException('job failed'), false);

    expect(craft5CaptureCount())->toBe(0);
});

it('skips command-line usage errors on the console but records other exceptions', function() {
    $handler = new Craft5Capture();

    $handler->handleConsoleException(new ExceptionEvent([
        'exception' => new UnknownCommandException('no-such-command', Craft::$app),
    ]));
    $handler->handleConsoleException(new ExceptionEvent([
        'exception' => new ConsoleException('Missing required option.'),
    ]));
    expect(craft5CaptureCount())->toBe(0);

    $handler->handleConsoleException(new ExceptionEvent(['exception' => new RuntimeException('console boom')]));
    $row = (new Query())->from(ErrorRecord::tableName())->one();

    expect(craft5CaptureCount())->toBe(1)
        ->and($row['source'])->toBe(Source::CONSOLE);
});

it('records the error without a user when the identity lookup throws', function() {
    $original = Craft::$app->getUser();
    Craft::$app->set('user', new class(['identityClass' => User::class]) extends \craft\web\User {
        /**
         * @inheritdoc
         */
        public function getIdentity($autoRenew = true)
        {
            throw new RuntimeException('identity lookup failed');
        }
    });

    try {
        craft5CaptureWeb(new ServerErrorHttpException('identity broken'));
    } finally {
        Craft::$app->set('user', $original);
    }

    expect(craft5CaptureCount())->toBe(1)
        ->and((int)(new Query())->from(ErrorUserRecord::tableName())->count())->toBe(0);
});

it('records the error without a URL when the request throws', function() {
    $original = Craft::$app->getRequest();
    Craft::$app->set('request', new class() extends \craft\web\Request {
        /**
         * @inheritdoc
         */
        public function getAbsoluteUrl(): string
        {
            throw new RuntimeException('request is broken');
        }
    });

    try {
        craft5CaptureWeb(new ServerErrorHttpException('request broken'));
    } finally {
        Craft::$app->set('request', $original);
    }

    $row = (new Query())->from(ErrorRecord::tableName())->one();

    expect(craft5CaptureCount())->toBe(1)
        ->and($row['url'])->toBeNull();
});

it('records a Twig error that wraps a Link Audit variable’s exception by the variable’s frames, under the template’s fingerprint', function() {
    $root = (string)Craft::getAlias('@root');
    $pluginSrc = realpath($root . '/plugins/craft-link-audit/src');
    expect($pluginSrc)->toBeString();

    $inner = new RuntimeException('Report service is not ready');
    (new ReflectionProperty(Exception::class, 'file'))->setValue($inner, $pluginSrc . '/variables/LinkAuditVariable.php');
    (new ReflectionProperty(Exception::class, 'line'))->setValue($inner, 41);
    (new ReflectionProperty(Exception::class, 'trace'))->setValue($inner, [
        ['file' => $root . '/storage/runtime/compiled_templates/ab/cd1234.php', 'line' => 55, 'class' => 'johnhenry\\linkaudit\\variables\\LinkAuditVariable', 'function' => 'brokenLinks'],
        ['file' => $root . '/vendor/twig/twig/src/Template.php', 'line' => 393, 'class' => '__TwigTemplate_cd1234', 'function' => 'doDisplay'],
        ['file' => $root . '/vendor/craftcms/cms/src/web/View.php', 'line' => 476, 'class' => 'Twig\\Template', 'function' => 'render'],
    ]);
    $wrapper = new Twig\Error\RuntimeError('An exception has been thrown during the rendering of a template ("Report service is not ready").', 12, new Twig\Source('', 'link-audit/index'), $inner);
    $fingerprint = (new Fingerprinter($root))->fingerprint($wrapper);

    craft5CaptureWeb($wrapper);

    $row = (new Query())->from(ErrorRecord::tableName())->one();
    $frames = json_decode((string)$row['lastFrames'], true);
    $basis = (new Query())->select(['tagValue'])->from(ErrorTagRecord::tableName())->where(['errorId' => $row['id'], 'tagKey' => 'plugin-basis'])->column();

    expect($row['class'])->toBe(RuntimeException::class)
        ->and($row['message'])->toBe('Report service is not ready')
        ->and([$row['file'], (int)$row['line']])->toBe(['templates:link-audit/index', 12])
        ->and($row['fingerprint'])->toBe($fingerprint)
        ->and($row['fingerprint'])->toBe(sha1(RuntimeException::class . '|templates:link-audit/index|12'))
        ->and($frames[0])->toMatchArray(['file' => 'plugins/craft-link-audit/src/variables/LinkAuditVariable.php', 'line' => 41, 'thrown' => true])
        ->and($frames[1])->toBe(['file' => 'templates:link-audit/index', 'line' => 12, 'class' => null, 'function' => ''])
        ->and($frames[2]['file'])->toBe('storage/runtime/compiled_templates/ab/cd1234.php')
        ->and($row['plugin'])->toBe('link-audit')
        ->and($basis)->toBe(['thrown']);
});

it('puts a Twig error wrapping a Craft exception down to the plugin whose template it is in', function() {
    $root = (string)Craft::getAlias('@root');
    $inner = new RuntimeException('Element query failed');
    (new ReflectionProperty(Exception::class, 'file'))->setValue($inner, $root . '/vendor/craftcms/cms/src/elements/db/ElementQuery.php');
    (new ReflectionProperty(Exception::class, 'line'))->setValue($inner, 1800);
    (new ReflectionProperty(Exception::class, 'trace'))->setValue($inner, [
        ['file' => $root . '/storage/runtime/compiled_templates/ef/gh5678.php', 'line' => 30, 'class' => 'craft\\elements\\db\\ElementQuery', 'function' => 'all'],
        ['file' => $root . '/vendor/twig/twig/src/Template.php', 'line' => 393, 'class' => '__TwigTemplate_gh5678', 'function' => 'doDisplay'],
    ]);

    craft5CaptureWeb(new Twig\Error\RuntimeError('An exception has been thrown during the rendering of a template.', 7, new Twig\Source('', 'link-audit/index'), $inner));

    $row = (new Query())->from(ErrorRecord::tableName())->one();
    $frames = json_decode((string)$row['lastFrames'], true);
    $basis = (new Query())->select(['tagValue'])->from(ErrorTagRecord::tableName())->where(['errorId' => $row['id'], 'tagKey' => 'plugin-basis'])->column();

    expect([$row['file'], (int)$row['line']])->toBe(['templates:link-audit/index', 7])
        ->and(array_column($frames, 'file'))->toBe([
            'vendor/craftcms/cms/src/elements/db/ElementQuery.php',
            'templates:link-audit/index',
            'storage/runtime/compiled_templates/ef/gh5678.php',
            'vendor/twig/twig/src/Template.php',
        ])
        ->and($row['plugin'])->toBe('link-audit')
        ->and($basis)->toBe(['template']);
});

it('returns quietly and logs a warning when the store is broken', function() {
    $broken = clone Craft::$app->getDb();
    $broken->tablePrefix = 'missing_';

    $recorder = Hiccup::getInstance()->getRecorder();
    $recorder->getStore()->db = $broken;
    Craft::getLogger()->flush();

    try {
        craft5CaptureWeb(new ServerErrorHttpException('store broken'));
        craft5CaptureQueue(new RuntimeException('store broken'), false);
    } finally {
        $broken->close();
        $recorder->getStore()->db = Craft::$app->getDb();
    }

    $warnings = [];

    foreach (Craft::getLogger()->messages as $message) {
        if ($message[1] === Logger::LEVEL_WARNING && $message[2] === 'hiccup') {
            $warnings[] = (string)$message[0];
        }
    }

    expect($warnings)->not->toBeEmpty()
        ->and(craft5CaptureCount())->toBe(0);
});
