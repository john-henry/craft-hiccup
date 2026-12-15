<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

use craft\db\Table;
use craft\errors\StaleResourceException;
use johnhenry\hiccup\Hiccup;
use markhuot\craftpest\factories\User as UserFactory;

// ---------------------------------------------------------------------------
// Every suite in the repo shares db_test. A process that saves a new project
// config version there makes every other running process's next project
// config save throw StaleResourceException, so the suite must not leave
// that behind on boot, and must pick up a version another process saved.
// ---------------------------------------------------------------------------

beforeEach(function() {
    Craft::$app->getProjectConfig()->writeYamlAutomatically = false;
    Craft::$app->getConfig()->getGeneral()->allowAdminChanges = true;
    Craft::$app->getProjectConfig()->readOnly = false;
});

it('saves the project config it applied from the YAML on boot, so the next boot of any suite has nothing to apply', function() {
    // A connection of its own reads what is committed, outside the test transaction.
    $committed = clone Craft::$app->getDb();

    try {
        $stored = $committed->createCommand()
            ->setSql('SELECT [[value]] FROM ' . Table::PROJECTCONFIG . ' WHERE [[path]] = :path')
            ->bindValue(':path', 'dateModified')
            ->queryScalar();
    } finally {
        $committed->close();
    }

    expect((int)$stored)->toBe((int)Craft::$app->getProjectConfig()->get('dateModified', true));
});

it('reloads the config version another process saved, so a settings save is not refused as out of date', function() {
    $projectConfig = Craft::$app->getProjectConfig();
    // Releases any lock an earlier change left held, so the version is checked again.
    $projectConfig->saveModifiedConfigData();
    $stored = Craft::$app->getInfo()->configVersion;

    // What this process last read, before another process saved the version now stored.
    Craft::$app->getInfo()->configVersion = 'stalestalest';

    expect(fn() => $projectConfig->set('plugins.hiccup.settings.pluginName', 'Before the reload'))->toThrow(StaleResourceException::class);

    hiccupTestSyncProjectConfig();

    expect(Craft::$app->getInfo()->configVersion)->toBe($stored);

    $this->actingAs(UserFactory::factory()->admin(true)->create());
    $this->post('actions/hiccup/settings/save', [
        'settings' => ['pluginName' => 'After the reload'],
        'redirect' => Craft::$app->getSecurity()->hashData('hiccup/settings'),
    ])->assertRedirect();

    expect(Craft::$app->getProjectConfig()->get('plugins.hiccup.settings.pluginName'))->toBe('After the reload')
        ->and(Hiccup::getInstance()->getSettings()->pluginName)->toBe('After the reload');
});

it('leaves the loaded project config alone when nothing else has saved a version', function() {
    $info = Craft::$app->getInfo();
    $before = $info->configVersion;

    hiccupTestSyncProjectConfig();

    expect(Craft::$app->getInfo())->toBe($info)
        ->and(Craft::$app->getInfo()->configVersion)->toBe($before);
});
