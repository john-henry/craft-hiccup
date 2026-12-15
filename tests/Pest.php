<?php

/**
 * Integration tests require a running Craft context.
 * Run from the parent Craft project:
 *
 *   ddev exec composer test:hc
 */

use johnhenry\hiccup\Hiccup;
use johnhenry\hiccup\models\SettingsModel;
use markhuot\craftpest\test\RefreshesDatabase;
use markhuot\craftpest\test\TestCase;

// Helpers more than one test file calls, so each file also runs on its own.
foreach (glob(__DIR__ . '/helpers/*.php') ?: [] as $helpers) {
    require_once $helpers;
}

// Test support classes, such as the seeder, under johnhenry\hiccup\tests\support.
// They live outside src/ so they never ship with the plugin.
foreach (glob(__DIR__ . '/support/*.php') ?: [] as $support) {
    require_once $support;
}

// craft-pest applies the project config YAML on boot, outside any transaction,
// which stores a new config version, but leaves the changes themselves to the
// first request's flush, inside a test transaction that rolls back. db_test
// would then never catch up, and every boot of any suite sharing it would
// store a new version under the processes already running, whose next project
// config save then throws StaleResourceException. Saving once, before the
// first test's transaction, lets it catch up. Only once: anything unsaved
// later came from a test and must not be committed. Only on db_test: the
// check further down that refuses any other database runs after this.
uses()->beforeAll(function() {
    if ($GLOBALS['hiccupBootConfigSaved'] ?? false) {
        return;
    }

    $GLOBALS['hiccupBootConfigSaved'] = true;

    if (Craft::$app->getDb()->createCommand('SELECT DATABASE()')->queryScalar() === 'db_test') {
        Craft::$app->getProjectConfig()->saveModifiedConfigData();
    }
})->in('Integration');

// RefreshesDatabase wraps each test in a transaction that rolls back on teardown.
uses(
    TestCase::class,
    RefreshesDatabase::class,
)->in('Integration');

// Without an open transaction every test would commit to the dev database, so
// fail before one can write. That happens when the suite is run without
// --test-directory, which skips the RefreshesDatabase binding above.
uses()->beforeEach(function() {
    if (Craft::$app->getDb()->getTransaction() === null) {
        throw new RuntimeException(
            'No open database transaction: RefreshesDatabase did not bind, so tests would '
            . 'commit to the dev database. Run the suite via `composer test:hc`.'
        );
    }

    // MySQL commits implicitly on ALTER TABLE, so the transaction alone is not
    // enough: the connection itself has to be the test database. phpunit.xml.dist
    // pins it, and craft-pest only reads that file from the working directory.
    $database = Craft::$app->getDb()->createCommand('SELECT DATABASE()')->queryScalar();

    if ($database !== 'db_test') {
        throw new RuntimeException(sprintf(
            'Refusing to run: connected to database "%s", expected "db_test". Run the suite '
            . 'from the repo root via `composer test:hc`.',
            $database,
        ));
    }
})->in(__DIR__);

// Another process can still store a new config version in db_test while this one
// runs: another plugin's suite booting after a YAML change, or a migration run
// against db_test. Picking it up keeps the next project config save from being
// refused as out of date, and RefreshesDatabase restores the version picked up
// rather than the one it read before.
uses()->beforeEach(function() {
    hiccupTestSyncProjectConfig();
    $this->oldConfigVersion = Craft::$app->getInfo()->configVersion;
})->in('Integration');

// Plugin settings are a process-level singleton that RefreshesDatabase does not
// roll back and that load from project config, so each test starts from the
// model's own defaults.
uses()->beforeEach(function() {
    $settings = Hiccup::getInstance()->getSettings();

    foreach ((new SettingsModel())->getAttributes() as $name => $value) {
        $settings->$name = $value;
    }
})->in('Integration');

// The Recorder's store writes through its own dedicated connection by default,
// which commits outside the test transaction. Real error events fired during a
// test (a failing queue job, a logged error) would otherwise leave committed rows
// behind, so every test starts with the store on the app connection. Tests that
// exercise the dedicated connection set `db` themselves.
uses()->beforeEach(function() {
    Hiccup::getInstance()->getRecorder()->getStore()->db = Craft::$app->getDb();

    // The table must be empty when a test starts; leftovers mean an earlier run
    // committed outside the transaction.
    $classes = (new \craft\db\Query())
        ->select('class')
        ->distinct()
        ->from(\johnhenry\hiccup\records\ErrorRecord::tableName())
        ->column();

    if ($classes !== []) {
        throw new RuntimeException(
            'hiccup_errors already holds committed rows (' . implode(', ', $classes) . '). '
            . 'Something wrote outside the test transaction; clear the table in db_test.'
        );
    }
})->in('Integration');

// No test may reach Slack. Tests that post set their own stubbed client. Any
// other post gets a client factory that throws before a request is built; the
// alert service catches that, so the factory also sets a flag and the test
// fails after it runs. Posts aren't paced in tests, so a full batch is quick.
uses()->beforeEach(function() {
    $GLOBALS['hiccupUnstubbedSlackPost'] = false;
    $alerts = Hiccup::getInstance()->getAlerts();
    $alerts->setSlackClientFactory(static function(): never {
        $GLOBALS['hiccupUnstubbedSlackPost'] = true;

        throw new RuntimeException('A test tried to post to Slack without a stubbed HTTP client.');
    });
    $alerts->setSlackPause(static function(float $seconds): void {
    });
})->afterEach(function() {
    if ($GLOBALS['hiccupUnstubbedSlackPost'] ?? false) {
        $GLOBALS['hiccupUnstubbedSlackPost'] = false;

        throw new RuntimeException('A test tried to post to Slack without a stubbed HTTP client.');
    }
})->in('Integration');

// craft-pest exports the debug toolbar's log target after every test, and that
// target holds every message since the process started, so each export
// re-serialises the whole run.
uses()->beforeEach(function() {
    if (\craft\debug\Module::getInstance() !== null) {
        unset(\Craft::$app->getLog()->targets['debug']);
        \craft\debug\Module::setInstance(null);
    }
})->in('Integration');

// Craft keeps the control panel's requested site for the whole process, and
// with a second site in db_test that adds `site=` to every CP URL once any
// test has built one as an admin. Clearing it makes each test's URLs its own.
uses()->beforeEach(function() {
    \craft\helpers\Cp::reset();
})->in('Integration');
