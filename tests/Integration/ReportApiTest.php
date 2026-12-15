<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

use craft\db\Query;
use johnhenry\hiccup\Hiccup;
use johnhenry\hiccup\records\ErrorRecord;
use johnhenry\hiccup\records\ErrorTagRecord;
use johnhenry\hiccup\services\Recorder;
use johnhenry\hiccupcore\UserContext;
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

it('lets another plugin report a caught exception', function() {
    $id = Hiccup::getInstance()->report(new RuntimeException('Cache warm failed'), ['feature' => 'cache-warm'], 'blitz');

    expect($id)->toBeInt();

    $tags = (new Query())->select(['tagKey', 'tagValue'])->from(ErrorTagRecord::tableName())->where(['errorId' => $id])->all();
    $pairs = array_map(fn(array $row) => $row['tagKey'] . '=' . $row['tagValue'], $tags);

    expect($pairs)->toContain('plugin=blitz')
        ->and($pairs)->toContain('feature=cache-warm');
});

it('attributes a reported exception when no plugin is given', function() {
    $e = new RuntimeException('From a plugin');
    $root = (string)Craft::getAlias('@root');
    (new ReflectionProperty(Exception::class, 'trace'))->setValue($e, [[
        'file' => $root . '/plugins/craft-link-audit/src/LinkAudit.php',
        'line' => 5,
        'function' => 'run',
    ]]);

    $id = Hiccup::getInstance()->report($e);

    $values = (new Query())->select('tagValue')->from(ErrorTagRecord::tableName())
        ->where(['errorId' => $id, 'tagKey' => 'plugin'])->column();

    expect($values)->toBe(['link-audit']);
});

it('does nothing when the plugin is disabled', function() {
    Hiccup::getInstance()->getSettings()->enabled = false;

    $id = Hiccup::getInstance()->report(new RuntimeException('Disabled'), [], 'blitz');

    expect($id)->toBeNull()
        ->and((int)(new Query())->from(ErrorRecord::tableName())->count())->toBe(0);
});

it('applies the capture policy to a reported exception', function() {
    Hiccup::getInstance()->getSettings()->ignoredExceptions = [RuntimeException::class];

    expect(Hiccup::getInstance()->report(new RuntimeException('Ignored'), [], 'blitz'))->toBeNull();
});

it('never throws', function() {
    $plugin = Hiccup::getInstance();
    $original = $plugin->get('recorder');

    $plugin->set('recorder', new class() extends Recorder {
        public function capture(
            Throwable $e,
            string $source,
            ?string $url = null,
            ?int $statusCode = null,
            ?UserContext $userContext = null,
            array $tags = [],
            array $context = [],
        ): ?int {
            throw new LogicException('recorder broke');
        }
    });

    try {
        expect($plugin->report(new RuntimeException('Boom'), ['a' => 'b'], 'blitz'))->toBeNull();
    } finally {
        $plugin->set('recorder', $original);
    }
});
