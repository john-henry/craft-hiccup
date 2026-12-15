<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

use craft\base\PluginInterface;
use craft\db\Query;
use craft\helpers\FileHelper;
use craft\services\Plugins;
use johnhenry\hiccup\Hiccup;
use johnhenry\hiccup\helpers\PluginAttribution;
use johnhenry\hiccup\helpers\TagKeys;
use johnhenry\hiccup\log\HiccupLogTarget;
use johnhenry\hiccup\records\ErrorRecord;
use johnhenry\hiccup\records\ErrorTagRecord;
use johnhenry\hiccup\tests\fixtures\initplugin\InitPlugin;
use johnhenry\hiccupcore\Source;
use yii\base\UnknownMethodException;

require_once dirname(__DIR__) . '/fixtures/init-plugin/src/InitPlugin.php';

// Craft lists a plugin only once its init() returns, and an init() that throws
// leaves the load unfinished. These tests put Craft's plugins service in that
// state, with the plugins whose handles sort before the one being loaded
// listed, as Craft loads them in handle order.

const PLUGIN_INIT_ATTRIBUTION_FIXTURE = 'hiccup-init-fixture';

/**
 * Returns the fixture plugin's Composer info, with its base path given through the path repository's symlink under `vendor/` and resolved as Craft resolves it.
 *
 * @return array<string, mixed>
 */
function pluginInitAttributionFixtureInfo(): array
{
    $declared = Craft::getAlias('@vendor') . '/johnhenry/craft-hiccup/tests/fixtures/init-plugin/src';
    $real = realpath($declared);

    expect(is_link(Craft::getAlias('@vendor') . '/johnhenry/craft-hiccup'))->toBeTrue()
        ->and($real)->toBeString()
        ->and($real)->not->toBe($declared);

    return [
        'class' => InitPlugin::class,
        'basePath' => FileHelper::normalizePath((string)$real),
        'name' => 'Init fixture',
        'version' => '1.0.0',
        'packageName' => 'johnhenry/hiccup-init-fixture',
    ];
}

/**
 * Runs a callback while Craft is part way through loading plugins, then puts the loaded plugins back.
 *
 * A fresh plugins service is swapped in, listing only the loaded plugins
 * whose handles sort before `$loading`. `$fixtures` adds Composer-installed
 * plugins, each enabled or not.
 *
 * @param string $loading The handle of the plugin whose `init()` is running.
 * @param array<string, array{info: array<string, mixed>, enabled: bool}> $fixtures Extra Composer-installed plugins, by handle.
 * @param callable $callback Given the loading service and the loaded one.
 * @return mixed What the callback returns.
 */
function pluginInitAttributionWhileLoading(string $loading, array $fixtures, callable $callback): mixed
{
    $loaded = Craft::$app->getPlugins();
    $service = new Plugins();
    $property = fn(string $name) => new ReflectionProperty(Plugins::class, $name);

    $composer = $service->getComposerPluginInfo() ?? [];
    $stored = $property('_storedPluginInfo')->getValue($loaded);

    foreach ($fixtures as $handle => $fixture) {
        $composer[$handle] = $fixture['info'];
        $stored[$handle] = ['enabled' => $fixture['enabled'], 'settings' => [], 'licenseKey' => null, 'edition' => null];
    }

    $property('_composerPluginInfo')->setValue($service, $composer);
    $property('_storedPluginInfo')->setValue($service, $stored);
    $property('_plugins')->setValue($service, array_filter(
        $loaded->getAllPlugins(),
        fn(string $handle) => strcmp($handle, $loading) < 0,
        ARRAY_FILTER_USE_KEY,
    ));
    $property('_loadingPlugins')->setValue($service, true);

    Craft::$app->set('plugins', $service);
    PluginAttribution::reset();

    try {
        expect($service->arePluginsLoaded())->toBeFalse()
            ->and($service->getPlugin($loading))->toBeNull();

        return $callback($service, $loaded);
    } finally {
        Craft::$app->set('plugins', $loaded);
        PluginAttribution::reset();
    }
}

/**
 * Places an exception at a file and line with the given trace, as if it had been thrown there.
 *
 * @param Throwable $e The exception.
 * @param string $file The file, relative to the project root.
 * @param int $line The line.
 * @param array<int, array<string, mixed>> $trace The frames, innermost first, with files relative to the project root.
 * @return Throwable
 */
function pluginInitAttributionAt(Throwable $e, string $file, int $line, array $trace): Throwable
{
    $root = rtrim(str_replace('\\', '/', (string)Craft::getAlias('@root')), '/');
    $trace = array_map(fn(array $frame) => ['file' => $root . '/' . $frame['file']] + $frame, $trace);

    foreach (['file' => $root . '/' . $file, 'line' => $line, 'trace' => $trace] as $name => $value) {
        (new ReflectionProperty(Exception::class, $name))->setValue($e, $value);
    }

    return $e;
}

/**
 * Records an exception as a web error and returns what was stored for it.
 *
 * @param Throwable $e The exception.
 * @return array{id: int, fingerprint: string, plugin: ?string, tags: array<string, string>}
 */
function pluginInitAttributionCapture(Throwable $e): array
{
    $id = Hiccup::getInstance()->getRecorder()->capture($e, Source::WEB);
    expect($id)->toBeInt();

    $row = (new Query())->select(['fingerprint', 'plugin'])->from(ErrorRecord::tableName())->where(['id' => $id])->one();
    $tags = (new Query())
        ->select(['tagValue', 'tagKey'])
        ->from(ErrorTagRecord::tableName())
        ->where(['errorId' => $id, 'tagKey' => ['plugin', TagKeys::PLUGIN_BASIS]])
        ->indexBy('tagKey')
        ->column();

    return [
        'id' => (int)$id,
        'fingerprint' => (string)$row['fingerprint'],
        'plugin' => $row['plugin'],
        'tags' => $tags,
    ];
}

/**
 * Returns a loaded plugin installed under `vendor/` as a package of its own, not linked in from `plugins/`.
 *
 * @return array{handle: string, folder: string}
 */
function pluginInitAttributionVendorPlugin(): array
{
    $realRoot = rtrim(str_replace('\\', '/', (string)realpath((string)Craft::getAlias('@root'))), '/');

    foreach (Craft::$app->getPlugins()->getAllPlugins() as $handle => $plugin) {
        /** @var PluginInterface $plugin */
        $real = str_replace('\\', '/', (string)realpath($plugin->getBasePath()));

        if (str_starts_with($real, $realRoot . '/vendor/')) {
            return ['handle' => (string)$handle, 'folder' => substr($real, strlen($realRoot) + 1)];
        }
    }

    throw new RuntimeException('db_test has no plugin installed under vendor/.');
}

it('attributes an error thrown in a plugin’s own init() to that plugin, for a plugin linked in through a path repository', function() {
    $fixture = [PLUGIN_INIT_ATTRIBUTION_FIXTURE => ['info' => pluginInitAttributionFixtureInfo(), 'enabled' => true]];

    $stored = pluginInitAttributionWhileLoading(PLUGIN_INIT_ATTRIBUTION_FIXTURE, $fixture, function(Plugins $plugins) {
        try {
            $plugins->createPlugin(PLUGIN_INIT_ATTRIBUTION_FIXTURE);
        } catch (RuntimeException $e) {
            expect($e->getMessage())->toBe('The init plugin could not start.')
                ->and($plugins->getAllPlugins())->not->toHaveKey(PLUGIN_INIT_ATTRIBUTION_FIXTURE);

            return pluginInitAttributionCapture($e);
        }

        throw new RuntimeException('The fixture plugin’s init() did not throw.');
    });

    expect($stored['plugin'])->toBe(PLUGIN_INIT_ATTRIBUTION_FIXTURE)
        ->and($stored['tags'])->toBe(['plugin' => PLUGIN_INIT_ATTRIBUTION_FIXTURE, TagKeys::PLUGIN_BASIS => TagKeys::BASIS_THROWN])
        ->and($stored['fingerprint'])->toBe(sha1(RuntimeException::class . '|plugins/craft-hiccup/tests/fixtures/init-plugin/src/InitPlugin.php|39'));
});

it('attributes Hiccup’s own init-time error, as recorded on the development site, to Hiccup and keeps its group', function() {
    $error = fn() => pluginInitAttributionAt(
        new UnknownMethodException('Calling unknown method: johnhenry\\hiccup\\Hiccup::_registerUserSidebar()'),
        'vendor/yiisoft/yii2/base/Component.php',
        315,
        [
            ['file' => 'plugins/craft-hiccup/src/Hiccup.php', 'line' => 113, 'class' => 'yii\\base\\Component', 'type' => '->', 'function' => '__call'],
            ['file' => 'vendor/yiisoft/yii2/base/BaseObject.php', 'line' => 109, 'class' => 'johnhenry\\hiccup\\Hiccup', 'type' => '->', 'function' => 'init'],
            ['file' => 'vendor/craftcms/cms/src/services/Plugins.php', 'line' => 949, 'class' => 'Craft', 'type' => '::', 'function' => 'createObject'],
            ['file' => 'web/index.php', 'line' => 12, 'class' => 'yii\\base\\Application', 'type' => '->', 'function' => 'run'],
        ],
    );

    $whileLoading = pluginInitAttributionWhileLoading('hiccup', [], fn() => pluginInitAttributionCapture($error()));
    $afterLoading = pluginInitAttributionCapture($error());

    // The development site stored this error with no plugin under this fingerprint.
    expect($whileLoading['plugin'])->toBe('hiccup')
        ->and($whileLoading['tags'])->toBe(['plugin' => 'hiccup', TagKeys::PLUGIN_BASIS => TagKeys::BASIS_FRAME])
        ->and($whileLoading['fingerprint'])->toBe('8ecf7f90726759313ac37c6fccd847051a781425')
        ->and($afterLoading['id'])->toBe($whileLoading['id']);
});

it('groups an init-time error from a plugin installed under vendor/ by its own frame, as it is grouped after loading', function() {
    ['handle' => $handle, 'folder' => $folder] = pluginInitAttributionVendorPlugin();
    $error = fn() => pluginInitAttributionAt(
        new LogicException('Vendor plugin could not start'),
        $folder . '/InitFailure.php',
        42,
        [
            ['file' => 'vendor/yiisoft/yii2/base/BaseObject.php', 'line' => 109, 'function' => 'init'],
            ['file' => 'vendor/craftcms/cms/src/services/Plugins.php', 'line' => 949, 'class' => 'Craft', 'type' => '::', 'function' => 'createObject'],
            ['file' => 'web/index.php', 'line' => 12, 'class' => 'yii\\base\\Application', 'type' => '->', 'function' => 'run'],
        ],
    );

    $whileLoading = pluginInitAttributionWhileLoading($handle, [], fn() => pluginInitAttributionCapture($error()));
    $afterLoading = pluginInitAttributionCapture($error());

    expect($whileLoading['plugin'])->toBe($handle)
        ->and($whileLoading['tags'])->toBe(['plugin' => $handle, TagKeys::PLUGIN_BASIS => TagKeys::BASIS_THROWN])
        ->and($whileLoading['fingerprint'])->toBe(sha1(LogicException::class . '|' . $folder . '/InitFailure.php|42'))
        ->and($afterLoading['id'])->toBe($whileLoading['id'])
        ->and($afterLoading['plugin'])->toBe($handle);
});

it('attributes nothing to a Composer-installed plugin that is not enabled, while plugins load or after', function() {
    $fixture = [PLUGIN_INIT_ATTRIBUTION_FIXTURE => ['info' => pluginInitAttributionFixtureInfo(), 'enabled' => false]];
    $file = 'plugins/craft-hiccup/tests/fixtures/init-plugin/src/InitPlugin.php';

    $whileLoading = pluginInitAttributionWhileLoading('hiccup', $fixture, fn() => [
        PluginAttribution::forFile($file),
        PluginAttribution::forLogCategory(PLUGIN_INIT_ATTRIBUTION_FIXTURE),
        PluginAttribution::forFile('plugins/craft-link-audit/src/LinkAudit.php'),
    ]);

    expect($whileLoading)->toBe([null, null, 'link-audit'])
        ->and(PluginAttribution::forFile($file))->toBeNull();
});

it('keeps every plugin once loading finishes, after a lookup made while it was under way', function() {
    $owners = pluginInitAttributionWhileLoading('hiccup', [], function(Plugins $loading, Plugins $loaded) {
        $owners = [
            PluginAttribution::forFile('plugins/craft-hiccup/src/Hiccup.php'),
            PluginAttribution::forFile('plugins/craft-link-audit/src/LinkAudit.php'),
            in_array('plugins/craft-link-audit/src', PluginAttribution::pluginPaths(), true),
        ];

        // Loading finishes: the full list is read and kept from here on.
        Craft::$app->set('plugins', $loaded);
        $owners[] = PluginAttribution::forFile('plugins/craft-link-audit/src/LinkAudit.php');
        Craft::$app->set('plugins', $loading);
        $owners[] = PluginAttribution::forFile('plugins/craft-link-audit/src/LinkAudit.php');

        return $owners;
    });

    expect($owners)->toBe(['hiccup', 'link-audit', true, 'link-audit', 'link-audit']);
});

it('maps the log category of a plugin still loading to that plugin, and records its log errors when every plugin’s logs are captured', function() {
    $settings = Hiccup::getInstance()->getSettings();
    $settings->captureAllPluginLogs = true;
    $settings->captureLogCategories = [];
    $categories = new ReflectionMethod(HiccupLogTarget::class, '_categories');

    $read = pluginInitAttributionWhileLoading('hiccup', [], fn() => [
        PluginAttribution::forLogCategory('link-audit'),
        PluginAttribution::forLogCategory('not-a-plugin'),
        $categories->invoke(new HiccupLogTarget()),
    ]);

    expect($read[0])->toBe('link-audit')
        ->and($read[1])->toBeNull()
        ->and($read[2])->toContain('link-audit')
        ->and($read[2])->not->toContain('hiccup')
        ->and($read[2])->toEqualCanonicalizing($categories->invoke(new HiccupLogTarget()));
});
