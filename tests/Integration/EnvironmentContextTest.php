<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

use craft\db\Connection;
use craft\helpers\App;
use johnhenry\hiccup\helpers\EnvironmentContext;
use johnhenry\hiccupcore\Source;
use yii\db\Exception as DbException;

const ENVIRONMENT_CONTEXT_TEST_UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/129.0.6668.58 Safari/537.36';

/**
 * A replica connection that counts each attempt to open it and never connects.
 */
class EnvironmentContextTestReplica extends Connection
{
    /**
     * @var int How many times a replica was opened.
     */
    public static int $opened = 0;

    /**
     * @inheritdoc
     */
    public function open(): void
    {
        self::$opened++;

        throw new DbException('A replica was opened.');
    }
}

it('builds the environment shape from Craft', function() {
    $context = EnvironmentContext::capture(ENVIRONMENT_CONTEXT_TEST_UA, Source::WEB);

    expect(array_keys($context))->toBe([
        'craftVersion',
        'craftEdition',
        'phpVersion',
        'requestType',
        'isLivePreview',
        'plugins',
        'browser',
        'os',
        'dbDriver',
        'dbVersion',
    ])
        ->and($context['craftVersion'])->toBe(Craft::$app->getVersion())
        ->and($context['craftEdition'])->toBe(Craft::$app->edition->name)
        ->and($context['phpVersion'])->toBe(PHP_VERSION)
        ->and($context['requestType'])->toBeIn(['site', 'cp', 'action'])
        ->and($context['isLivePreview'])->toBeFalse()
        ->and($context['browser'])->toBe('Chrome 129')
        ->and($context['os'])->toBe('Windows');
});

it('names the database driver and the server version from an open connection', function() {
    $db = Craft::$app->getDb();
    $db->open();

    $context = EnvironmentContext::capture(null, Source::CONSOLE);

    expect($context['dbDriver'])->toBe($db->getDriverLabel())
        ->and($context['dbVersion'])->toBe(App::normalizeVersion($db->getSchema()->getServerVersion()))
        ->and($context['dbVersion'])->toMatch('/^\d+\.\d+/');
});

it('leaves the database version out, and opens no connection, when the connection is closed', function() {
    $db = Craft::$app->getDb();
    $closed = new Connection(['dsn' => $db->dsn, 'username' => $db->username, 'password' => $db->password, 'driverName' => $db->getDriverName()]);
    $original = Craft::$app->get('db');
    Craft::$app->set('db', $closed);

    try {
        $context = EnvironmentContext::capture(null, Source::CONSOLE);
        $active = $closed->getIsActive();
    } finally {
        Craft::$app->set('db', $original);
    }

    expect($context['dbDriver'])->toBe($db->getIsPgsql() ? 'PostgreSQL' : 'MySQL')
        ->and($context['dbVersion'])->toBeNull()
        ->and($active)->toBeFalse();
});

it('reads the database version from the open primary connection and never opens a replica', function() {
    $db = Craft::$app->getDb();
    EnvironmentContextTestReplica::$opened = 0;
    $primary = new Connection([
        'dsn' => $db->dsn,
        'username' => $db->username,
        'password' => $db->password,
        'driverName' => $db->getDriverName(),
        'serverStatusCache' => false,
        'slaves' => [['class' => EnvironmentContextTestReplica::class, 'dsn' => 'mysql:host=replica.invalid;dbname=hiccup']],
    ]);
    $primary->open();
    $original = Craft::$app->get('db');
    Craft::$app->set('db', $primary);

    try {
        $context = EnvironmentContext::capture(null, Source::CONSOLE);
    } finally {
        Craft::$app->set('db', $original);
        $primary->close();
    }

    expect(EnvironmentContextTestReplica::$opened)->toBe(0)
        ->and($context['dbDriver'])->toBe($db->getDriverLabel())
        ->and($context['dbVersion'])->toBe(App::normalizeVersion($db->getSchema()->getServerVersion()));
});

it('lists only enabled plugins, with their versions', function() {
    $context = EnvironmentContext::capture(null, Source::WEB);
    $info = Craft::$app->getPlugins()->getAllPluginInfo();

    expect($context['plugins'])->toHaveKey('hiccup')
        ->and($context['plugins']['hiccup'])->toBe((string)$info['hiccup']['version']);

    foreach ($info as $handle => $plugin) {
        if (!$plugin['isEnabled']) {
            expect($context['plugins'])->not->toHaveKey($handle);
        }
    }
});

it('names the request type from the source, without browser or OS off the web', function(string $source) {
    $context = EnvironmentContext::capture(ENVIRONMENT_CONTEXT_TEST_UA, $source);

    expect($context['requestType'])->toBe($source)
        ->and($context['browser'])->toBeNull()
        ->and($context['os'])->toBeNull()
        ->and($context['isLivePreview'])->toBeFalse();
})->with([Source::CONSOLE, Source::QUEUE, Source::LOG]);

it('tells action, control panel and site requests apart', function() {
    $request = Craft::$app->getRequest();
    $originalCp = $request->getIsCpRequest();
    $originalAction = $request->getIsActionRequest();

    try {
        $request->setIsActionRequest(true);
        expect(EnvironmentContext::capture(null, Source::WEB)['requestType'])->toBe('action');

        $request->setIsActionRequest(false);
        $request->setIsCpRequest(true);
        expect(EnvironmentContext::capture(null, Source::WEB)['requestType'])->toBe('cp');

        $request->setIsCpRequest(false);
        expect(EnvironmentContext::capture(null, Source::WEB)['requestType'])->toBe('site');
    } finally {
        $request->setIsCpRequest($originalCp);
        $request->setIsActionRequest($originalAction);
    }
});
