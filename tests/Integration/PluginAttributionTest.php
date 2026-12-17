<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

use craft\db\Query;
use johnhenry\hiccup\Hiccup;
use johnhenry\hiccup\helpers\PluginAttribution;
use johnhenry\hiccup\records\ErrorTagRecord;
use johnhenry\hiccupcore\Source;
use yii\caching\ArrayCache;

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
});

/**
 * Gives an exception a synthetic stack trace, one call per file.
 *
 * Nothing is written to the plugin whose path the frames name: attribution
 * only reads the paths.
 *
 * @param Throwable $e The exception.
 * @param string[] $files Project-relative file paths, innermost first.
 * @return Throwable The same exception.
 */
function attributionWithFrames(Throwable $e, array $files): Throwable
{
    $root = (string)Craft::getAlias('@root');
    $frames = array_map(fn(string $file) => [
        'file' => $root . '/' . $file,
        'line' => 10,
        'function' => 'run',
    ], $files);

    (new ReflectionProperty(Exception::class, 'trace'))->setValue($e, $frames);

    return $e;
}

/**
 * Returns the values of one tag on an error.
 *
 * @param int $id The error id.
 * @param string $key The tag key.
 * @return string[]
 */
function attributionTagValues(int $id, string $key): array
{
    return (new Query())
        ->select('tagValue')
        ->from(ErrorTagRecord::tableName())
        ->where(['errorId' => $id, 'tagKey' => $key])
        ->column();
}

it('attributes an error to the plugin whose folder threw it', function() {
    expect(Craft::$app->getPlugins()->getPlugin('link-audit'))->not->toBeNull();

    $e = attributionWithFrames(new RuntimeException('Bad link'), [
        'vendor/craftcms/cms/src/web/Application.php',
        'plugins/craft-link-audit/src/helpers/UrlSafety.php',
        'vendor/yiisoft/yii2/base/Module.php',
    ]);

    $id = Hiccup::getInstance()->getRecorder()->capture($e, Source::WEB);

    expect($id)->not->toBeNull()
        ->and(attributionTagValues($id, 'plugin'))->toBe(['link-audit']);
});

it('attributes a frame in the real folder of a symlinked plugin', function() {
    $real = realpath((string)Craft::getAlias('@root') . '/plugins/craft-link-audit/src');
    expect($real)->toBeString();

    $frames = [['file' => $real . '/helpers/UrlSafety.php', 'line' => 1, 'function' => 'run']];

    expect(PluginAttribution::forFrames($frames))->toBe('link-audit');
});

it('attributes module code by folder', function() {
    $e = attributionWithFrames(new RuntimeException('Bad module'), [
        'modules/site-logic/SiteModule.php',
    ]);

    $id = Hiccup::getInstance()->getRecorder()->capture($e, Source::WEB);

    expect(attributionTagValues($id, 'plugin'))->toBe(['module:site-logic']);
});

it('picks the first frame that belongs to a plugin or module', function() {
    $frames = [
        ['file' => 'vendor/craftcms/cms/src/Foo.php', 'line' => 1, 'function' => 'a'],
        ['file' => 'modules/site-logic/SiteModule.php', 'line' => 1, 'function' => 'b'],
        ['file' => 'plugins/craft-link-audit/src/LinkAudit.php', 'line' => 1, 'function' => 'c'],
    ];

    expect(PluginAttribution::forFrames($frames))->toBe('module:site-logic');
});

it('does not attribute Twig errors or core frames', function() {
    $frames = [
        ['file' => 'templates:index.twig', 'line' => 3, 'function' => 'display'],
        ['file' => 'vendor/craftcms/cms/src/web/View.php', 'line' => 1, 'function' => 'render'],
        ['file' => '', 'line' => 0, 'function' => 'internal'],
    ];

    expect(PluginAttribution::forFrames($frames))->toBeNull()
        ->and(PluginAttribution::forFrames([]))->toBeNull();
});

it('attributes an error thrown from the project to no plugin', function() {
    $id = Hiccup::getInstance()->getRecorder()->capture(new RuntimeException('Plain'), Source::WEB);

    expect(attributionTagValues($id, 'plugin'))->toBe([]);
});

it('keeps a plugin tag it was given', function() {
    $e = attributionWithFrames(new RuntimeException('Tagged'), [
        'plugins/craft-link-audit/src/helpers/UrlSafety.php',
    ]);

    $id = Hiccup::getInstance()->getRecorder()->capture($e, Source::WEB, tags: ['plugin' => 'blitz']);

    expect(attributionTagValues($id, 'plugin'))->toBe(['blitz']);
});

it('matches a file to a plugin only inside the plugin’s own folder, not one that shares its name as a prefix', function() {
    $vendor = array_values(array_filter(PluginAttribution::pluginPaths(), fn(string $path) => str_starts_with($path, 'vendor/')));
    $plugins = array_values(array_filter(PluginAttribution::pluginPaths(), fn(string $path) => str_starts_with($path, 'plugins/')));

    expect($vendor)->not->toBe([])
        ->and($plugins)->not->toBe([]);

    foreach ([$vendor[0], $plugins[0]] as $folder) {
        expect(PluginAttribution::forFile($folder . '/Thing.php'))->not->toBeNull()
            ->and(PluginAttribution::forFile($folder . '-evil/Thing.php'))->toBeNull()
            ->and(PluginAttribution::forFile(dirname($folder) . '-evil/' . basename($folder) . '/Thing.php'))->toBeNull();
    }

    expect(PluginAttribution::forFile('vendor/foo-craft-plugin-evil/src/Thing.php'))->toBeNull()
        ->and(PluginAttribution::forFile('plugins/x-evil/src/Thing.php'))->toBeNull();
});

it('collapses dot segments before matching, and attributes nothing to a path that climbs out of its start', function() {
    expect(PluginAttribution::forFile('plugins/craft-link-audit/src/../../craft-hiccup/src/Hiccup.php'))->toBe('hiccup')
        ->and(PluginAttribution::forFile('plugins/./craft-link-audit/./src/LinkAudit.php'))->toBe('link-audit')
        ->and(PluginAttribution::forFile('vendor/acme/../../plugins/craft-link-audit/src/LinkAudit.php'))->toBe('link-audit')
        ->and(PluginAttribution::forFile('plugins/craft-link-audit/src/../../../vendor/acme/thing/src/Thing.php'))->toBeNull()
        ->and(PluginAttribution::forFile('plugins/craft-link-audit/src/../../../../../etc/passwd'))->toBeNull()
        ->and(PluginAttribution::forFile('../plugins/craft-link-audit/src/LinkAudit.php'))->toBeNull()
        ->and(PluginAttribution::forFrames([['file' => 'plugins/craft-link-audit/src/../../../x.php'], ['file' => 'modules/site-logic/SiteModule.php']]))->toBe('module:site-logic');
});

it('attributes an absolute path under the project root', function() {
    $root = (string)Craft::getAlias('@root');

    expect(PluginAttribution::forFile($root . '/plugins/craft-link-audit/src/LinkAudit.php'))->toBe('link-audit')
        ->and(PluginAttribution::forFile($root . '/vendor/../plugins/craft-link-audit/src/LinkAudit.php'))->toBe('link-audit')
        ->and(PluginAttribution::forFile($root . '/modules/site-logic/SiteModule.php'))->toBe('module:site-logic')
        ->and(PluginAttribution::forFile($root . '/plugins/craft-link-audit/src/../../../x.php'))->toBeNull()
        ->and(PluginAttribution::forFile('/tmp/plugins/craft-link-audit/src/LinkAudit.php'))->toBeNull();
});

it('attributes the module class file and the folders beside it to the module whose root holds them', function() {
    // config/app.php loads `spoke` from modules/Module.php and `site-logic` from modules/site-logic/.
    expect(Craft::$app->getModule('spoke', false))->not->toBeNull()
        ->and(Craft::$app->getModule('site-logic', false))->not->toBeNull();

    $root = (string)Craft::getAlias('@root');
    $thrownInModule = attributionWithFrames(new RuntimeException('Module boot failed'), [
        'vendor/yiisoft/yii2/base/Module.php',
        'vendor/craftcms/cms/src/web/Application.php',
    ]);
    (new ReflectionProperty(Exception::class, 'file'))->setValue($thrownInModule, $root . '/modules/Module.php');
    (new ReflectionProperty(Exception::class, 'line'))->setValue($thrownInModule, 48);

    $thrownInService = attributionWithFrames(new RuntimeException('Review sync failed'), [
        'vendor/craftcms/cms/src/services/Elements.php',
        'vendor/craftcms/cms/src/web/Application.php',
    ]);
    (new ReflectionProperty(Exception::class, 'file'))->setValue($thrownInService, $root . '/modules/services/Reviews.php');
    (new ReflectionProperty(Exception::class, 'line'))->setValue($thrownInService, 30);

    $recorder = Hiccup::getInstance()->getRecorder();

    expect(PluginAttribution::forFile('modules/Module.php'))->toBe('module:spoke')
        ->and(PluginAttribution::forFile('modules/services/Reviews.php'))->toBe('module:spoke')
        ->and(PluginAttribution::forFile('modules/console/controllers/Anything.php'))->toBe('module:spoke')
        ->and(PluginAttribution::forFile('modules/site-logic/SiteModule.php'))->toBe('module:site-logic')
        ->and(PluginAttribution::forFile($root . '/modules/services/Reviews.php'))->toBe('module:spoke')
        ->and(attributionTagValues($recorder->capture($thrownInModule, Source::WEB), 'plugin'))->toBe(['module:spoke'])
        ->and(attributionTagValues($recorder->capture($thrownInService, Source::WEB), 'plugin'))->toBe(['module:spoke']);
});

/**
 * Runs a callback with module entries swapped out, then puts the loaded modules back.
 *
 * config/app.php loads both `spoke` and `site-logic` in every test, so a
 * console request, where neither may be loaded, is shown by swapping them.
 *
 * @param array<string, array<string, mixed>|null> $entries The entry for each module id: a config array (configured, not loaded) or null (not configured).
 * @param callable $callback The code to run.
 * @return mixed What the callback returns.
 */
function attributionWithModules(array $entries, callable $callback): mixed
{
    $loaded = [];

    foreach (array_keys($entries) as $id) {
        $loaded[$id] = Craft::$app->getModule($id, false);
        expect($loaded[$id])->toBeInstanceOf(yii\base\Module::class);
    }

    foreach ($entries as $id => $entry) {
        Craft::$app->setModule($id, $entry);
    }

    PluginAttribution::reset();

    try {
        return $callback();
    } finally {
        foreach ($loaded as $id => $module) {
            Craft::$app->setModule($id, $module);
        }

        PluginAttribution::reset();
    }
}

/**
 * Runs a callback with the `site-logic` module entry swapped out, then puts the loaded module back.
 *
 * @param array<string, mixed>|null $entry The entry to use: a config array (configured, not loaded) or null (not configured).
 * @param callable $callback The code to run.
 * @return mixed What the callback returns.
 */
function attributionWithSiteLogic(?array $entry, callable $callback): mixed
{
    return attributionWithModules(['site-logic' => $entry], $callback);
}

describe('Module attribution', function() {
    $files = [
        'modules/Module.php',
        'modules/services/Reviews.php',
        'modules/console/controllers/Anything.php',
        'modules/site-logic/SiteModule.php',
        'modules/site-logic/services/Sync.php',
    ];
    $expected = ['module:spoke', 'module:spoke', 'module:spoke', 'module:site-logic', 'module:site-logic'];

    it('gives a configured module that is not loaded its own folder, not the folder of the loaded module around it', function() use ($files, $expected) {
        $owners = attributionWithSiteLogic(['class' => modules\sitelogic\SiteModule::class], fn() => array_map(PluginAttribution::forFile(...), $files));

        expect(Craft::$app->getModule('site-logic', false))->toBeInstanceOf(yii\base\Module::class)
            ->and($owners)->toBe($expected);
    });

    it('gives a modules/<name>/ folder that holds its own module class that name, when no module is configured for it', function() use ($files, $expected) {
        $owners = attributionWithSiteLogic(null, fn() => array_map(PluginAttribution::forFile(...), $files));

        expect($owners)->toBe($expected);
    });

    it('never makes up a module from a folder under a module root that holds no module class', function() {
        $owners = attributionWithModules(['spoke' => ['class' => modules\Module::class], 'site-logic' => null], fn() => [
            PluginAttribution::forFile('modules/services/Reviews.php'),
            PluginAttribution::forFile('modules/no-such-module/Thing.php'),
        ]);

        expect($owners)->toBe(['module:spoke', 'module:spoke']);
    });

    it('gives the module class file and the folders beside it to a module that is configured but not loaded', function() {
        $owners = attributionWithModules(['spoke' => ['class' => modules\Module::class]], fn() => [
            PluginAttribution::forFile('modules/Module.php'),
            PluginAttribution::forFile('modules/services/Reviews.php'),
            PluginAttribution::forFile('modules/console/controllers/Anything.php'),
            PluginAttribution::forFile('modules/site-logic/SiteModule.php'),
        ]);

        expect(Craft::$app->getModule('spoke', false))->toBeInstanceOf(modules\Module::class)
            ->and($owners)->toBe(['module:spoke', 'module:spoke', 'module:spoke', 'module:site-logic']);
    });

    it('gives a folder under modules/ that holds no module class no owner when no module is configured around it, while a folder with its own module class keeps its name', function() {
        $owners = attributionWithModules(['spoke' => null, 'site-logic' => null], fn() => [
            PluginAttribution::forFile('modules/Module.php'),
            PluginAttribution::forFile('modules/services/Reviews.php'),
            PluginAttribution::forFile('modules/no-such-module/Thing.php'),
            PluginAttribution::forFile('modules/site-logic/SiteModule.php'),
            PluginAttribution::forFile('modules/site-logic/services/Sync.php'),
        ]);

        expect($owners)->toBe([null, null, null, 'module:site-logic', 'module:site-logic']);
    });

    it('attributes the same file the same way whether the modules are loaded, as in a control panel request, or only configured, as in a console one', function() use ($files) {
        $spoke = ['class' => modules\Module::class];
        $siteLogic = ['class' => modules\sitelogic\SiteModule::class];
        $loaded = array_map(PluginAttribution::forFile(...), $files);
        $read = fn(array $entries) => attributionWithModules($entries, fn() => array_map(PluginAttribution::forFile(...), $files));

        expect($read(['site-logic' => $siteLogic]))->toBe($loaded)
            ->and($read(['site-logic' => null]))->toBe($loaded)
            ->and($read(['spoke' => $spoke]))->toBe($loaded)
            ->and($read(['spoke' => $spoke, 'site-logic' => $siteLogic]))->toBe($loaded)
            ->and($read(['spoke' => $spoke, 'site-logic' => null]))->toBe($loaded);
    });

    it('reads a folder name with glob characters in it as written, not as a pattern', function() {
        PluginAttribution::reset();

        expect(PluginAttribution::forFile('modules/[s]ite-logic/Thing.php'))->toBe('module:spoke')
            ->and(PluginAttribution::forFile('modules/*/Thing.php'))->toBe('module:spoke')
            ->and(PluginAttribution::forFile('modules/site-logi?/Thing.php'))->toBe('module:spoke');
    });

    it('reads a configured module folder from the basePath its config gives', function() {
        $owner = attributionWithSiteLogic(
            ['class' => modules\sitelogic\SiteModule::class, 'basePath' => '@root/modules/site-logic/services'],
            fn() => [PluginAttribution::forFile('modules/site-logic/services/Sync.php'), PluginAttribution::forFile('modules/site-logic/SiteModule.php')],
        );

        // The folder above the configured basePath still holds a module class, so it keeps its name.
        expect($owner)->toBe(['module:site-logic', 'module:site-logic']);
    });

    // An inbox page asks for every frame of every row, so the module list is read once, not per file.
    it('reads the module list once, until it is reset', function() {
        $file = 'modules/console/controllers/Anything.php';
        PluginAttribution::reset();
        $first = PluginAttribution::forFile($file);
        $owners = attributionWithSiteLogic(['class' => modules\sitelogic\SiteModule::class, 'basePath' => '@root/modules/console'], function() use ($file) {
            $owners = [];
            // attributionWithSiteLogic() has just reset, so this lookup reads the new list and keeps it.
            $owners[] = PluginAttribution::forFile($file);
            Craft::$app->setModule('site-logic', null);
            $owners[] = PluginAttribution::forFile($file);
            PluginAttribution::reset();
            $owners[] = PluginAttribution::forFile($file);

            return $owners;
        });

        expect([$first, ...$owners])->toBe(['module:spoke', 'module:site-logic', 'module:site-logic', 'module:spoke']);
    });
});

it('restores the view template mode and templates path after resolving a template name', function() {
    $view = Craft::$app->getView();
    $mode = $view->getTemplateMode();
    $path = $view->getTemplatesPath();
    $custom = (string)Craft::getAlias('@root') . '/plugins/craft-hiccup/src/templates';

    $view->setTemplateMode(craft\web\View::TEMPLATE_MODE_SITE);
    $view->setTemplatesPath($custom);

    try {
        $owner = PluginAttribution::forFile('templates:link-audit/index');
        $after = [$view->getTemplateMode(), $view->getTemplatesPath()];
    } finally {
        $view->setTemplateMode($mode);
        $view->setTemplatesPath($path);
    }

    expect($owner)->toBe('link-audit')
        ->and($after)->toBe([craft\web\View::TEMPLATE_MODE_SITE, $custom]);
});

it('gives a vendor package that is not a plugin no owner', function() {
    expect(PluginAttribution::forFile('vendor/verbb/base/src/Base.php'))->toBeNull()
        ->and(PluginAttribution::forFile('vendor/yiisoft/yii2/base/Module.php'))->toBeNull()
        ->and(PluginAttribution::forFrames([
            ['file' => 'vendor/verbb/base/src/Base.php', 'line' => 20, 'function' => 'registerLogTarget'],
            ['file' => 'vendor/craftcms/cms/src/services/Plugins.php', 'line' => 300, 'function' => 'loadPlugins'],
        ]))->toBeNull();
});

it('maps a control panel template to the plugin that ships it, and site and core templates to nobody', function() {
    expect(PluginAttribution::forFile('templates:link-audit/index'))->toBe('link-audit')
        ->and(PluginAttribution::forFrames([
            ['file' => 'templates:link-audit/index', 'line' => 12, 'function' => ''],
            ['file' => 'vendor/craftcms/cms/src/web/View.php', 'line' => 476, 'function' => 'renderTemplate'],
        ]))->toBe('link-audit')
        ->and(PluginAttribution::forFile('templates:_layouts/cp'))->toBeNull()
        ->and(PluginAttribution::forFile('templates:_no-such-template-' . uniqid()))->toBeNull()
        ->and(PluginAttribution::forFile('templates:link-audit/../../../etc/passwd'))->toBeNull();
});

it('maps a log category to an installed plugin handle', function() {
    expect(PluginAttribution::forLogCategory('link-audit'))->toBe('link-audit')
        ->and(PluginAttribution::forLogCategory('not-a-plugin'))->toBeNull()
        ->and(PluginAttribution::forLogCategory('johnhenry\linkaudit\services\Checker::check'))->toBe('link-audit')
        ->and(PluginAttribution::forLogCategory('craft\commerce\stripe\gateways\PaymentIntents::refund'))->toBe('commerce-stripe')
        ->and(PluginAttribution::forLogCategory('craft\commerce\services\Payments::processPayment'))->toBe('commerce')
        ->and(PluginAttribution::forLogCategory('yii\web\HttpException'))->toBeNull();
});
