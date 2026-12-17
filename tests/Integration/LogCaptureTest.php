<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

use craft\db\Query;
use craft\events\ExceptionEvent;
use craft\web\ErrorHandler as WebErrorHandler;
use johnhenry\hiccup\Hiccup;
use johnhenry\hiccup\log\HiccupLogTarget;
use johnhenry\hiccup\records\ErrorRecord;
use johnhenry\hiccupcore\Source;
use yii\base\Event;
use yii\caching\ArrayCache;

// Each exception below is constructed on its own line, because the fingerprint
// is the class, file and line: two tests sharing a line would share an error.

beforeEach(function() {
    $cache = Craft::$app->getCache();
    expect($cache)->toBeInstanceOf(ArrayCache::class);
    $cache->flush();

    Hiccup::getInstance()->getRecorder()->getStore()->db = Craft::$app->getDb();

    // Messages from earlier tests are still buffered, so drain them before
    // this test's target exists.
    Craft::getLogger()->flush(true);
    Craft::$app->getLog()->targets['hiccup-test'] = new HiccupLogTarget();
});

afterEach(function() {
    Hiccup::getInstance()->getSettings()->captureAllPluginLogs = false;
    unset(Craft::$app->getLog()->targets['hiccup-test']);
    unset(Craft::$app->getLog()->targets['hiccup']);
    Hiccup::getInstance()->getRecorder()->getStore()->db = null;
});

/**
 * Returns the stored errors.
 *
 * @return array<int, array<string, mixed>>
 */
function logCaptureRows(): array
{
    return (new Query())->from(ErrorRecord::tableName())->all();
}

it('records error logs from a listed category', function() {
    Hiccup::getInstance()->getSettings()->captureLogCategories = ['blitz'];

    Craft::error('Could not refresh "/a"', 'blitz');
    Craft::getLogger()->flush(true);

    $rows = logCaptureRows();

    expect($rows)->toHaveCount(1)
        ->and($rows[0]['source'])->toBe(Source::LOG);
});

it('ignores warnings and unlisted categories', function() {
    Hiccup::getInstance()->getSettings()->captureLogCategories = ['blitz'];

    Craft::warning('Slow refresh', 'blitz');
    Craft::error('Other plugin failed', 'seomatic');
    Craft::getLogger()->flush(true);

    expect(logCaptureRows())->toBe([]);
});

it('matches a category prefix ending in a wildcard', function() {
    Hiccup::getInstance()->getSettings()->captureLogCategories = ['putyourlightson\*'];

    Craft::error('Prefixed failure', 'putyourlightson\blitz\services\Cache');
    Craft::error('Unrelated failure', 'other\thing');
    Craft::getLogger()->flush(true);

    expect(logCaptureRows())->toHaveCount(1);
});

it('reads the category list when messages are exported', function() {
    $settings = Hiccup::getInstance()->getSettings();
    $settings->captureLogCategories = ['blitz'];
    Craft::error('First failure', 'blitz');
    Craft::getLogger()->flush(true);

    $settings->captureLogCategories = ['seomatic'];
    Craft::error('Second failure', 'blitz');
    Craft::getLogger()->flush(true);

    expect(logCaptureRows())->toHaveCount(1);
});

it('records nothing when no category is listed', function() {
    Craft::error('Unlisted failure', 'blitz');
    Craft::getLogger()->flush(true);

    expect(logCaptureRows())->toBe([]);
});

it('records nothing when the plugin is disabled', function() {
    $settings = Hiccup::getInstance()->getSettings();
    $settings->captureLogCategories = ['blitz'];
    $settings->enabled = false;

    Craft::error('Disabled failure', 'blitz');
    Craft::getLogger()->flush(true);

    expect(logCaptureRows())->toBe([]);
});

it('never records its own log category', function() {
    Hiccup::getInstance()->getSettings()->captureLogCategories = ['hiccup', 'hiccup*', 'blitz'];

    Craft::error('Hiccup failed', 'hiccup');
    Craft::error('Hiccup failed again', 'hiccup\sub');
    Craft::getLogger()->flush(true);

    expect(logCaptureRows())->toBe([]);
});

it('does not record an exception the capture adapter already recorded', function() {
    Hiccup::getInstance()->getSettings()->captureLogCategories = ['yii\*'];

    $e = new RuntimeException('Uncaught on the way to the handler');
    Event::trigger(WebErrorHandler::class, WebErrorHandler::EVENT_BEFORE_HANDLE_EXCEPTION, new ExceptionEvent([
        'exception' => $e,
    ]));
    Craft::error($e, 'yii\base\ErrorException');
    Craft::getLogger()->flush(true);

    $rows = logCaptureRows();

    expect($rows)->toHaveCount(1)
        ->and($rows[0]['source'])->toBe(Source::WEB);
});

it('does not record the inner exception of a captured Twig error when it is logged', function() {
    // Craft hands the Twig wrapper to the capture hook, then logs the exception
    // it wraps, under that exception's class name.
    Hiccup::getInstance()->getSettings()->captureLogCategories = ['yii\*'];

    $inner = new yii\base\InvalidArgumentException('Thrown inside a template');
    $wrapper = new Twig\Error\RuntimeError('An exception has been thrown during the rendering of a template', -1, null, $inner);
    Event::trigger(WebErrorHandler::class, WebErrorHandler::EVENT_BEFORE_HANDLE_EXCEPTION, new ExceptionEvent([
        'exception' => $wrapper,
    ]));
    Craft::error($inner, yii\base\InvalidArgumentException::class);
    Craft::getLogger()->flush(true);

    $rows = logCaptureRows();

    expect($rows)->toHaveCount(1)
        ->and($rows[0]['source'])->toBe(Source::WEB);
});

it('records a logged exception nothing else recorded', function() {
    Hiccup::getInstance()->getSettings()->captureLogCategories = ['blitz'];

    Craft::error(new RuntimeException('Logged but caught'), 'blitz');
    Craft::getLogger()->flush(true);

    $rows = logCaptureRows();

    expect($rows)->toHaveCount(1)
        ->and($rows[0]['source'])->toBe(Source::LOG);
});

it('records a logged exception that only shares its fingerprint with one captured earlier in the process', function() {
    Hiccup::getInstance()->getSettings()->captureLogCategories = ['blitz'];

    // Both exceptions are built on the same line, so they share a fingerprint,
    // as the same failure in two queue jobs of one worker would.
    $make = static fn() => new RuntimeException('Same failure, later job');
    Hiccup::getInstance()->getRecorder()->capture($make(), Source::QUEUE);

    Craft::error($make(), 'blitz');
    Craft::getLogger()->flush(true);

    expect(array_column(logCaptureRows(), 'source'))->toEqualCanonicalizing([Source::QUEUE, Source::LOG]);
});

it('tags a logged error with the plugin its category names', function() {
    Hiccup::getInstance()->getSettings()->captureLogCategories = ['link-audit'];

    Craft::error('Link audit failed', 'link-audit');
    Craft::getLogger()->flush(true);

    $tags = (new Query())->select('tagValue')->from(\johnhenry\hiccup\records\ErrorTagRecord::tableName())
        ->where(['tagKey' => 'plugin'])->column();

    expect($tags)->toBe(['link-audit']);
});

describe('Logged errors from all plugins', function() {
    it('records an error logged under an installed plugin’s handle with no category listed, and not one under a class that is no plugin’s', function() {
        $settings = Hiccup::getInstance()->getSettings();
        $settings->captureLogCategories = [];
        $settings->captureAllPluginLogs = true;
        expect(Craft::$app->getPlugins()->getPlugin('link-audit'))->not->toBeNull();

        Craft::error('Link audit could not reach a page', 'link-audit');
        Craft::error('Command failed', 'yii\db\Command');
        Craft::getLogger()->flush(true);

        expect(array_column(logCaptureRows(), 'class'))->toBe(['log:link-audit']);
    });

    it('records an error logged under a class in a plugin’s namespace, and names the plugin', function() {
        $settings = Hiccup::getInstance()->getSettings();
        $settings->captureLogCategories = [];
        $settings->captureAllPluginLogs = true;

        Craft::error('Could not reach a page', 'johnhenry\linkaudit\services\Checker::check');
        Craft::error('Own failure', 'johnhenry\hiccup\services\Recorder::capture');
        Craft::error('Lookalike failure', 'johnhenry\linkauditor\services\Checker::check');
        Craft::getLogger()->flush(true);

        $tags = (new Query())->select('tagValue')->from(\johnhenry\hiccup\records\ErrorTagRecord::tableName())
            ->where(['tagKey' => 'plugin'])->column();

        expect(array_column(logCaptureRows(), 'class'))->toBe(['log:johnhenry\linkaudit\services\Checker::check'])
            ->and($tags)->toBe(['link-audit']);
    });

    it('skips an exception Craft logs under its own class, unless that class is listed', function() {
        $settings = Hiccup::getInstance()->getSettings();
        $settings->captureLogCategories = [];
        $settings->captureAllPluginLogs = true;
        $e = new \craft\commerce\errors\CurrencyException('Attempt failed');

        // A queue job's failed attempt reaches the log this way while Craft can still retry it.
        Craft::error($e, $e::class);
        Craft::getLogger()->flush(true);
        $skipped = logCaptureRows();

        Craft::error($e, 'craft\commerce\services\Payments::processPayment');
        Craft::getLogger()->flush(true);
        $logged = array_column(logCaptureRows(), 'class');

        $settings->captureLogCategories = ['craft\commerce\errors\*'];
        Craft::error($e, $e::class);
        Craft::getLogger()->flush(true);

        expect($skipped)->toBe([])
            ->and($logged)->toBe(['log:craft\commerce\services\Payments::processPayment'])
            ->and(array_column(logCaptureRows(), 'class'))->toContain('log:craft\commerce\errors\CurrencyException');
    });

    it('never records its own category, though Hiccup is an installed plugin too', function() {
        $settings = Hiccup::getInstance()->getSettings();
        $settings->captureLogCategories = [];
        $settings->captureAllPluginLogs = true;

        Craft::error('Hiccup failed', 'hiccup');
        Craft::getLogger()->flush(true);

        expect(logCaptureRows())->toBe([]);
    });

    it('records the plugins and the listed prefixes together', function() {
        $settings = Hiccup::getInstance()->getSettings();
        $settings->captureLogCategories = ['putyourlightson*', 'link-audit'];
        $settings->captureAllPluginLogs = true;

        Craft::error('Link audit failed', 'link-audit');
        Craft::error('Prefixed failure', 'putyourlightson\blitz\services\Cache');
        Craft::getLogger()->flush(true);

        expect(array_column(logCaptureRows(), 'class'))->toEqualCanonicalizing(['log:link-audit', 'log:putyourlightson\blitz\services\Cache']);
    });

    it('keeps the listed categories when the plugin list cannot be read', function() {
        $settings = Hiccup::getInstance()->getSettings();
        $settings->captureLogCategories = ['blitz', 'putyourlightson*'];
        $settings->captureAllPluginLogs = true;
        $plugins = Craft::$app->getPlugins();
        Craft::$app->set('plugins', new class() extends craft\services\Plugins {
            public function getAllPlugins(): array
            {
                throw new RuntimeException('The plugin list could not be read');
            }
        });

        try {
            $categories = (new HiccupLogTarget())->categories;
        } finally {
            Craft::$app->set('plugins', $plugins);
        }

        expect($categories)->toBe(['blitz', 'putyourlightson*']);
    });

    it('registers the log target with the switch on and no category listed', function() {
        $plugin = Hiccup::getInstance();
        $register = new ReflectionMethod($plugin, '_registerLogTarget');
        $targets = &Craft::$app->getLog()->targets;
        unset($targets['hiccup']);
        $plugin->getSettings()->captureLogCategories = [];
        $plugin->getSettings()->captureAllPluginLogs = true;

        $register->invoke($plugin);

        expect($targets['hiccup'] ?? null)->toBeInstanceOf(HiccupLogTarget::class);

        unset($targets['hiccup']);
    });
});

it('is registered only when categories are listed', function() {
    $plugin = Hiccup::getInstance();
    $register = new ReflectionMethod($plugin, '_registerLogTarget');
    $targets = &Craft::$app->getLog()->targets;
    unset($targets['hiccup']);

    $register->invoke($plugin);
    expect(array_key_exists('hiccup', $targets))->toBeFalse();

    $plugin->getSettings()->captureLogCategories = ['blitz'];
    $register->invoke($plugin);
    $register->invoke($plugin);

    expect($targets['hiccup'])->toBeInstanceOf(HiccupLogTarget::class);

    unset($targets['hiccup']);
});
