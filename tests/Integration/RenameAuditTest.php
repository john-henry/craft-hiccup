<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

use Carbon\CarbonImmutable;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use craft\web\View;
use johnhenry\hiccup\base\PluginTrait;
use johnhenry\hiccup\controllers\ErrorsController;
use johnhenry\hiccup\Hiccup;
use johnhenry\hiccup\mcp\HiccupCapability;
use johnhenry\hiccup\records\ErrorRecord;
use johnhenry\hiccup\records\ErrorTagRecord;
use johnhenry\hiccup\widgets\HiccupWidget;
use johnhenry\hiccupcore\Source;
use johnhenry\hiccupcore\Status;
use markhuot\craftpest\factories\User as UserFactory;

// Pins the plugin's names after the move from "Error Inbox" to "Hiccup": every class loads
// from its own file under the new namespaces, nothing answers to the old handle, and the
// screens that failed while the rename was in progress render.

/**
 * Returns the class each PHP file under a source folder declares, by path, leaving out files that declare none.
 *
 * @param string $root The source folder.
 * @param string $namespace The namespace the folder maps to.
 * @return array<string, string> Fully qualified class names, by path relative to the folder.
 */
function renameAuditTestClasses(string $root, string $namespace): array
{
    $classes = [];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));

    foreach ($files as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }

        $source = (string)file_get_contents($file->getPathname());

        if (preg_match('/^(?:final\s+|abstract\s+|readonly\s+)*(?:class|interface|trait|enum)\s+(\w+)/m', $source, $declared) !== 1) {
            continue;
        }

        $relative = substr($file->getPathname(), strlen($root) + 1);
        $folder = str_replace('/', '\\', dirname($relative));
        $expected = $namespace . ($folder === '.' ? '' : '\\' . $folder) . '\\' . $declared[1];
        $classes[$relative] = $expected;

        expect(preg_match('/^namespace\s+([^;]+);/m', $source, $space))->toBe(1, $relative)
            ->and($space[1] . '\\' . $declared[1])->toBe($expected, $relative)
            ->and(basename($relative, '.php'))->toBe($declared[1], $relative);
    }

    return $classes;
}

it('loads every class from its own file under the Hiccup namespaces', function(string $root, string $namespace) {
    $classes = renameAuditTestClasses($root, $namespace);
    $missing = array_filter($classes, fn(string $class) => !class_exists($class) && !interface_exists($class) && !trait_exists($class) && !enum_exists($class));

    expect(count($classes))->toBeGreaterThan(10)
        ->and($missing)->toBe([]);
})->with([
    'plugin' => [dirname(__DIR__, 2) . '/src', 'johnhenry\\hiccup'],
    'core' => [Craft::getAlias('@vendor') . '/johnhenry/hiccup-core/src', 'johnhenry\\hiccupcore'],
]);

it('answers only to the Hiccup handle', function() {
    $view = Craft::$app->getView();
    $prefix = Craft::$app->getDb()->tablePrefix;
    $tables = array_filter(
        Craft::$app->getDb()->getSchema()->getTableNames(),
        fn(string $table) => str_starts_with($table, $prefix . 'errorinbox_') || str_starts_with($table, 'errorinbox_'),
    );

    expect(Craft::$app->getPlugins()->getPlugin('hiccup'))->toBeInstanceOf(Hiccup::class)
        ->and(Craft::$app->getPlugins()->getPlugin('error-inbox'))->toBeNull()
        ->and(class_exists('johnhenry\\errorinbox\\ErrorInbox'))->toBeFalse()
        ->and(Craft::$app->getProjectConfig()->get('plugins.error-inbox'))->toBeNull()
        ->and(Craft::$app->getProjectConfig()->get('plugins.hiccup.enabled'))->toBeTrue()
        ->and($view->doesTemplateExist('hiccup/index', View::TEMPLATE_MODE_CP))->toBeTrue()
        ->and($view->doesTemplateExist('error-inbox/index', View::TEMPLATE_MODE_CP))->toBeFalse()
        ->and(Craft::$app->getDashboard()->getAllWidgetTypes())->toContain(HiccupWidget::class)
        ->and(array_filter(Craft::$app->getDashboard()->getAllWidgetTypes(), fn(string $type) => stripos($type, 'errorinbox') !== false))->toBe([])
        ->and(ErrorsController::PERMISSION_VIEW)->toBe('hiccup:view')
        ->and(ErrorRecord::tableName())->toBe('{{%hiccup_errors}}')
        ->and($tables)->toBe([])
        ->and(Craft::t('hiccup', 'Hiccup'))->toBe('Hiccup')
        ->and(HiccupCapability::TOOL_SUMMARY)->toStartWith('hiccup_');
});

it('registers the user Errors screen and no longer has the sidebar it replaced', function() {
    expect(method_exists(PluginTrait::class, '_registerUserScreen'))->toBeTrue()
        ->and(method_exists(PluginTrait::class, '_registerUserSidebar'))->toBeFalse()
        ->and(method_exists(ErrorsController::class, '_siteParam'))->toBeTrue();
});

it('renders the screens that failed while the rename was in progress', function() {
    $now = Db::prepareDateForDb(CarbonImmutable::now('UTC'));
    Db::insert(ErrorRecord::tableName(), [
        'fingerprint' => sha1(StringHelper::randomString(20)),
        'class' => 'yii\\base\\UnknownMethodException',
        'message' => 'Rename audit row',
        'file' => 'plugins/craft-hiccup/src/controllers/ErrorsController.php',
        'line' => 202,
        'source' => Source::WEB,
        'environment' => 'test',
        'status' => Status::UNRESOLVED,
        'count' => 1,
        'siteCount' => 1,
        'firstSeen' => $now,
        'lastSeen' => $now,
        'lastFrames' => '[]',
        'dateCreated' => $now,
        'dateUpdated' => $now,
        'uid' => StringHelper::UUID(),
    ]);
    $site = Craft::$app->getSites()->getPrimarySite()->handle;
    Db::insert(ErrorTagRecord::tableName(), [
        'errorId' => (int)Craft::$app->getDb()->getLastInsertID(ErrorRecord::tableName()),
        'tagKey' => 'site',
        'tagValue' => $site,
        'count' => 1,
    ]);
    $this->actingAs(UserFactory::factory()->admin(true)->create());

    // The inbox with a site picked reads every facet with the site filter, the call that once named a parameter the query builder lacked.
    $this->get('admin/hiccup')->assertOk()->assertSee('Rename audit row');
    $this->get('admin/hiccup/unresolved?onSite=' . $site)->assertOk()->assertSee('Rename audit row');
    $this->get('admin/hiccup/settings')->assertOk();
    $this->get('admin/myaccount/hiccup')->assertOk();
});
