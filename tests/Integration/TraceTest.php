<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

use Carbon\CarbonImmutable;
use craft\enums\CmsEdition;
use craft\helpers\Json;
use craft\helpers\StringHelper;
use craft\services\UserPermissions;
use craft\web\View;
use HeadlessChromium\Communication\Message;
use HeadlessChromium\Page;
use johnhenry\hiccup\assets\HiccupAsset;
use johnhenry\hiccup\Hiccup;
use johnhenry\hiccupcore\Source;
use yii\db\Exception as DbException;

// The error, occurrence and XPath helpers come from OccurrencesTest.php.

beforeEach(function() {
    $this->originalEdition = Craft::$app->edition;
    Craft::$app->edition = CmsEdition::Pro;

    $this->originalPermissions = Craft::$app->getUserPermissions();
    $this->grants = new ArrayObject();
    $grants = $this->grants;

    Craft::$app->set('userPermissions', new class($grants) extends UserPermissions {
        /**
         * @param ArrayObject<int, string[]> $grants Permission names by user id.
         */
        public function __construct(private ArrayObject $grants)
        {
            parent::__construct();
        }

        /**
         * @inheritdoc
         */
        public function getPermissionsByUserId(int $userId): array
        {
            return array_map('strtolower', $this->grants[$userId] ?? []);
        }

        /**
         * @inheritdoc
         */
        public function doesUserHavePermission(int $userId, string $checkPermission): bool
        {
            return in_array(strtolower($checkPermission), $this->getPermissionsByUserId($userId), true);
        }
    });
});

afterEach(function() {
    Craft::$app->set('userPermissions', $this->originalPermissions);
    Craft::$app->edition = $this->originalEdition;
});

/**
 * Returns this file's path relative to the project root.
 *
 * @return string
 */
function traceTestSelf(): string
{
    return 'plugins/craft-hiccup/tests/Integration/TraceTest.php';
}

/**
 * Returns the folder for files a test writes, relative to the project root, creating it when needed.
 *
 * Its own .gitignore ignores everything in it, and Pest, ECS and PHPStan never
 * load it, so a file a failed run leaves behind does no harm.
 *
 * @return string
 */
function traceTestRuntime(): string
{
    $relative = 'plugins/craft-hiccup/tests/_runtime';
    $absolute = CRAFT_BASE_PATH . '/' . $relative;

    if (!is_dir($absolute)) {
        mkdir($absolute, 0775, true);
    }

    return $relative;
}

/**
 * Writes a PHP file into the runtime folder.
 *
 * @param string $contents The file's contents.
 * @return string Its path relative to the project root.
 */
function traceTestFixture(string $contents): string
{
    $relative = traceTestRuntime() . '/fixture-' . strtolower(StringHelper::randomString(8)) . '.php';
    file_put_contents(CRAFT_BASE_PATH . '/' . $relative, $contents);

    return $relative;
}

/**
 * Renders an error's page as an inbox viewer.
 *
 * @param int $id The error id.
 * @return string
 */
function traceTestPage(int $id): string
{
    test()->actingAs(occurrencesTestViewer());

    return test()->get('admin/hiccup/errors/' . $id)->assertOk()->content;
}

/**
 * Inserts an error thrown in vendor code, whose nearest site frame is this file, with a missing file and the entry script further out.
 *
 * @param string $gone A path inside the project that is not on this server.
 * @return int The error id.
 */
function traceTestVendorThrown(string $gone = 'plugins/craft-hiccup/src/Gone.php'): int
{
    $self = traceTestSelf();

    return occurrencesTestError([
        'file' => $self,
        'line' => 20,
        'lastFrames' => Json::encode([
            ['file' => 'vendor/craftcms/cms/src/Craft.php', 'line' => 36, 'class' => null, 'function' => '', 'thrown' => true],
            ['file' => 'vendor/yiisoft/yii2/base/Application.php', 'line' => 50, 'class' => 'yii\\base\\Application', 'function' => 'run'],
            ['file' => $self, 'line' => 20, 'class' => 'App\\Shelf', 'function' => 'collapse'],
            ['file' => $gone, 'line' => 30, 'class' => 'App\\Shelf', 'function' => 'load'],
            ['file' => 'web/index.php', 'line' => 12, 'class' => null, 'function' => 'run'],
        ]),
    ]);
}

/**
 * Returns the marker labels of each frame.
 *
 * @param array<int, array<string, mixed>> $frames Frames from `Inbox::getFrames()`.
 * @return array<int, string[]>
 */
function traceTestMarkers(array $frames): array
{
    return array_map(fn(array $frame) => array_column($frame['markers'], 'label'), $frames);
}

it('marks where it was thrown and the first frame in your code, and names each frame by file, caller and package', function() {
    $self = traceTestSelf();
    $id = traceTestVendorThrown();

    $frames = Hiccup::getInstance()->getInbox()->getFrames($id);

    expect(array_column($frames, 'tag'))->toBe(['thrown', 'vendor', 'nearest', 'app', 'entry'])
        ->and(traceTestMarkers($frames))->toBe([['Thrown here'], [], ['First frame in your code'], [], []])
        ->and(array_column($frames, 'markers')[0][0]['kind'])->toBe('thrown')
        ->and(array_column($frames, 'markers')[2][0]['kind'])->toBe('first')
        ->and(array_column($frames, 'basename'))->toBe(['Craft.php', 'Application.php', 'TraceTest.php', 'Gone.php', 'index.php'])
        ->and(array_column($frames, 'package'))->toBe(['craftcms/cms', 'yiisoft/yii2', null, null, null])
        ->and(array_column($frames, 'packageLabel'))->toBe(['craftcms/cms', 'yiisoft/yii2', 'Site code', 'Hiccup', 'Site code'])
        ->and(array_key_exists('tagLabel', $frames[0]))->toBeFalse()
        ->and(array_column($frames, 'contextHtml'))->toBe([])
        ->and($frames[2]['path'])->toBe($self)
        ->and($frames[2]['missing'])->toBeFalse()
        ->and($frames[2]['modifiedAt'])->toBeInstanceOf(CarbonImmutable::class);

    $html = traceTestPage($id);

    expect(occurrencesTestXpath($html, '//*[@data-tag]'))->toBe([])
        ->and(occurrencesTestAttr($html, '//*[@data-hc-frame]', 'data-basename'))->toBe(['Craft.php', 'Application.php', 'TraceTest.php', 'Gone.php', 'index.php'])
        ->and(occurrencesTestAttr($html, '//*[@data-hc-frame]', 'data-caller'))->toBe(['', 'yii\\base\\Application->run()', 'App\\Shelf->collapse()', 'App\\Shelf->load()', 'Entry script'])
        ->and(occurrencesTestAttr($html, '//*[@data-hc-frame]', 'data-package-label'))->toBe(['craftcms/cms', 'yiisoft/yii2', 'Site code', 'Hiccup', 'Site code'])
        ->and(occurrencesTestXpath($html, '//*[@data-hc-frame="0"]//*[@data-hc-marker]'))->toBe(['Thrown here'])
        ->and(occurrencesTestAttr($html, '//*[@data-hc-frame="0"]//*[@data-hc-marker]', 'data-hc-marker'))->toBe(['thrown'])
        ->and(occurrencesTestXpath($html, '//*[@data-hc-frame="2"]//*[@data-hc-marker]'))->toBe(['First frame in your code'])
        ->and(occurrencesTestXpath($html, '//*[@data-hc-frame][not(@data-hc-frame="0") and not(@data-hc-frame="2")]//*[@data-hc-marker]'))->toBe([])
        ->and(occurrencesTestXpath($html, '//*[@data-hc-frame-group]/summary'))->toBe(['2 vendor frames Thrown here craftcms/cms, yiisoft/yii2'])
        ->and($html)->not->toContain('Your code, nearest')
        ->and($html)->not->toContain('hc-chip--frame-');
});

it('counts the frames and the vendor frames in the header, and offers to show all vendor frames', function() {
    $html = traceTestPage(traceTestVendorThrown());

    expect(occurrencesTestXpath($html, '//*[@data-hc-trace-count]'))->toBe(['5 frames, 2 in vendor code'])
        ->and(occurrencesTestXpath($html, '//*[@data-hc-trace-expand-all]'))->toBe(['Show all vendor frames'])
        ->and($html)->not->toContain('Expand vendor frames');
});

it('counts the frames alone when none is in vendor code', function() {
    $self = traceTestSelf();
    $html = traceTestPage(occurrencesTestError([
        'file' => $self,
        'line' => 20,
        'lastFrames' => Json::encode([['file' => $self, 'line' => 30, 'class' => 'App\\Shelf', 'function' => 'load']]),
    ]));

    expect(occurrencesTestXpath($html, '//*[@data-hc-trace-count]'))->toBe(['2 frames'])
        ->and(occurrencesTestXpath($html, '//*[@data-hc-trace-expand-all]'))->toBe([]);
});

it('names the plugin whose code the first frame is in, when the error is raised in a plugin in the project', function() {
    $file = 'plugins/craft-hiccup/src/Hiccup.php';
    $frames = Hiccup::getInstance()->getInbox()->getFrames(occurrencesTestError([
        'file' => $file,
        'line' => 20,
        'plugin' => 'hiccup',
        'lastFrames' => Json::encode([
            ['file' => 'vendor/craftcms/cms/src/Craft.php', 'line' => 36, 'class' => null, 'function' => '', 'thrown' => true],
            ['file' => $file, 'line' => 20, 'class' => 'johnhenry\\hiccup\\Hiccup', 'function' => 'init'],
        ]),
    ]));

    expect(traceTestMarkers($frames))->toBe([['Thrown here'], ['First frame in Hiccup']])
        ->and($frames[1]['packageLabel'])->toBe('Hiccup');
});

it('highlights the code of a PHP frame on the server, and the text stays the file’s', function() {
    $id = traceTestVendorThrown();

    $inbox = Hiccup::getInstance()->getInbox();
    $frame = $inbox->highlightFrames($inbox->getFrames($id))[2];
    $html = traceTestPage($id);
    $texts = occurrencesTestXpath($html, '//*[@data-hc-frame="2"]//*[contains(@class, "hc-code-text")]');

    expect(array_keys($frame['contextHtml']))->toBe(array_keys($frame['context']))
        ->and(implode('', $frame['contextHtml']))->toContain('<span class="hc-hl-')
        ->and(array_map(fn(string $line) => html_entity_decode(strip_tags($line), ENT_QUOTES | ENT_HTML5, 'UTF-8'), $frame['contextHtml']))->toBe($frame['context'])
        ->and(occurrencesTestXpath($html, '//*[@data-hc-frame="2"]//*[contains(@class, "hc-code-text")]//*[contains(@class, "hc-hl-")]'))->not->toBe([])
        ->and($texts)->toBe(array_values(array_map(fn(string $line) => trim(preg_replace('/\s+/', ' ', $line)), $frame['context'])));
});

it('writes the code note and the changed-after warning as two lines', function() {
    $relative = traceTestFixture("<?php\n\n// line three\n");
    $absolute = CRAFT_BASE_PATH . '/' . $relative;
    touch($absolute, time() + 3 * 86400 + 600);

    try {
        $id = occurrencesTestError(['file' => $relative, 'line' => 3, 'lastFrames' => Json::encode([])]);
        occurrencesTestOccurrence($id, 10, ['frames' => Json::encode([])]);

        $html = traceTestPage($id);

        expect(occurrencesTestXpath($html, '//*[@data-hc-frame="0"]//*[contains(@class, "hc-code-note")]'))->toBe(['The current file on this server, not a copy from when the error happened.'])
            ->and(occurrencesTestXpath($html, '//*[@data-hc-frame="0"]//*[contains(@class, "hc-code-warning")]'))->toBe(['This file’s modification time is 3 days after the recorded occurrence. The displayed source may differ from the code that ran.']);
    } finally {
        unlink($absolute);
    }
});

it('tags a location that is the throw site as the nearest frame, and a template location as a template', function() {
    $self = traceTestSelf();
    $site = Hiccup::getInstance()->getInbox()->getFrames(occurrencesTestError([
        'file' => $self,
        'line' => 20,
        'lastFrames' => Json::encode([['file' => 'vendor/craftcms/cms/src/Craft.php', 'line' => 36, 'class' => 'Craft', 'function' => 'boot']]),
    ]));
    $template = Hiccup::getInstance()->getInbox()->getFrames(occurrencesTestError([
        'file' => 'templates:_trace-test-' . StringHelper::randomString(6),
        'line' => 4,
        'lastFrames' => Json::encode([]),
    ]));

    expect(array_column($site, 'tag'))->toBe(['nearest', 'vendor'])
        ->and(traceTestMarkers($site))->toBe([['Thrown here', 'First frame in your code'], []])
        ->and($template[0]['tag'])->toBe('template')
        ->and(traceTestMarkers($template))->toBe([['Thrown here', 'First frame in your code']])
        ->and($template[0]['basename'])->toStartWith('_trace-test-')
        ->and($template[0]['packageLabel'])->toBe('Site code');
});

it('calls a template name that does not resolve unknown, not missing', function() {
    $id = occurrencesTestError([
        'file' => 'templates:_trace-test-' . StringHelper::randomString(6),
        'line' => 4,
        'lastFrames' => Json::encode([]),
    ]);

    $frame = Hiccup::getInstance()->getInbox()->getFrames($id)[0];
    $html = traceTestPage($id);

    expect($frame['missing'])->toBeFalse()
        ->and($frame['path'])->toBeNull()
        ->and($frame['modifiedAt'])->toBeNull()
        ->and(occurrencesTestAttr($html, '//*[@data-hc-frame="0"]', 'data-missing'))->toBe(['false'])
        ->and(occurrencesTestXpath($html, '//*[@data-hc-frame="0"]//*[contains(@class, "hc-code-note")]'))
        ->toBe(['No code is shown for this frame. Code is read only from PHP files and templates inside the project.']);
});

it('resolves a control panel template name when no site template has it', function() {
    $inbox = Hiccup::getInstance()->getInbox();
    $frame = $inbox->highlightFrames($inbox->getFrames(occurrencesTestError([
        'file' => 'templates:_layouts/cp',
        'line' => 1,
        'lastFrames' => Json::encode([]),
    ])))[0];
    $lines = file(CRAFT_BASE_PATH . '/vendor/craftcms/cms/src/templates/_layouts/cp.twig', FILE_IGNORE_NEW_LINES);

    expect($frame['tag'])->toBe('template')
        ->and($frame['path'])->toBe('vendor/craftcms/cms/src/templates/_layouts/cp.twig')
        ->and($frame['missing'])->toBeFalse()
        ->and($frame['modifiedAt'])->toBeInstanceOf(CarbonImmutable::class)
        ->and($frame['context'][1])->toBe($lines[0])
        ->and($frame['basename'])->toBe('cp.twig')
        ->and($frame['package'])->toBe('craftcms/cms')
        ->and($frame['packageLabel'])->toBe('craftcms/cms')
        ->and(array_column($frame['markers'], 'label'))->toBe(['Thrown here'])
        ->and($frame['contextHtml'][1])->toBe('<span class="hc-hl-comment">{#</span>')
        ->and(implode('', $frame['contextHtml']))->not->toContain('hc-hl-keyword');
});

it('tags an entry script that heads the list as the throw site', function() {
    $frames = Hiccup::getInstance()->getInbox()->getFrames(occurrencesTestError([
        'file' => 'web/index.php',
        'line' => 12,
        'lastFrames' => Json::encode([['file' => 'vendor/craftcms/cms/src/Craft.php', 'line' => 36, 'class' => 'Craft', 'function' => 'boot']]),
    ]));

    expect(array_column($frames, 'tag'))->toBe(['thrown', 'vendor'])
        ->and(traceTestMarkers($frames))->toBe([['Thrown here'], []]);
});

it('marks the first in-app frame as first in your code when the location is not among the stored frames', function() {
    $self = traceTestSelf();
    $id = occurrencesTestError([
        'file' => $self,
        'line' => 999,
        'lastFrames' => Json::encode([
            ['file' => 'vendor/craftcms/cms/src/Craft.php', 'line' => 36, 'class' => null, 'function' => '', 'thrown' => true],
            ['file' => 'vendor/yiisoft/yii2/base/Application.php', 'line' => 50, 'class' => 'yii\\base\\Application', 'function' => 'run'],
            ['file' => $self, 'line' => 30, 'class' => 'App\\Shelf', 'function' => 'load'],
            ['file' => $self, 'line' => 40, 'class' => 'App\\Shelf', 'function' => 'open'],
        ]),
    ]);

    $frames = Hiccup::getInstance()->getInbox()->getFrames($id);
    $html = traceTestPage($id);

    expect(array_column($frames, 'tag'))->toBe(['thrown', 'vendor', 'app', 'app'])
        ->and(traceTestMarkers($frames))->toBe([['Thrown here'], [], ['First frame in your code'], []])
        ->and(occurrencesTestXpath($html, '//*[@data-hc-frame="2"]//*[@data-hc-marker="first"]'))->toBe(['First frame in your code']);
});

it('names the plugin on the fallback first frame, and passes over entry scripts and other people’s templates', function() {
    $plugin = 'plugins/craft-hiccup/src/Hiccup.php';
    $inbox = Hiccup::getInstance()->getInbox();
    $frames = fn(array $stored) => $inbox->getFrames(occurrencesTestError([
        'file' => traceTestSelf(),
        'line' => 999,
        'lastFrames' => Json::encode(array_merge([['file' => 'vendor/craftcms/cms/src/Craft.php', 'line' => 36, 'class' => null, 'function' => '', 'thrown' => true]], $stored)),
    ]));

    $owned = $frames([
        ['file' => 'web/index.php', 'line' => 12, 'class' => null, 'function' => 'run'],
        ['file' => 'templates:_layouts/cp', 'line' => 3, 'class' => null, 'function' => 'render'],
        ['file' => $plugin, 'line' => 20, 'class' => 'johnhenry\\hiccup\\Hiccup', 'function' => 'init'],
    ]);
    $none = $frames([
        ['file' => 'web/index.php', 'line' => 12, 'class' => null, 'function' => 'run'],
    ]);

    expect(traceTestMarkers($owned))->toBe([['Thrown here'], [], [], ['First frame in Hiccup']])
        ->and(traceTestMarkers($none))->toBe([['Thrown here'], []]);
});

it('labels a plugin fallback frame as plugin code', function() {
    $id = occurrencesTestError([
        'file' => 'vendor/nystudio107/craft-seomatic/src/Seomatic.php',
        'line' => 5,
        'plugin' => 'seomatic',
        'lastFrames' => Json::encode([
            ['file' => 'vendor/craftcms/cms/src/web/Application.php', 'line' => 40, 'class' => 'craft\\web\\Application', 'function' => 'handleRequest'],
        ]),
    ]);

    $frames = Hiccup::getInstance()->getInbox()->getFrames($id);
    $html = traceTestPage($id);

    $label = Hiccup::getInstance()->getInbox()->getPluginLabel('seomatic');

    expect($frames[0]['tag'])->toBe('nearest-plugin')
        ->and(traceTestMarkers($frames))->toBe([['Thrown here', 'First frame in ' . $label], []])
        ->and($frames[0]['package'])->toBe('nystudio107/craft-seomatic')
        ->and($frames[0]['packageLabel'])->toBe($label)
        ->and($frames[1]['tag'])->toBe('vendor')
        ->and(occurrencesTestXpath($html, '//*[@data-hc-frame="0"]//*[@data-hc-marker="first"]'))->toBe(['First frame in ' . $label])
        ->and($html)->not->toContain('Plugin code, nearest');
});

it('does not call a module or site code location plugin code', function() {
    $file = 'vendor/acme/thing/src/Thing.php';

    foreach (['module:shop', null] as $plugin) {
        $frames = Hiccup::getInstance()->getInbox()->getFrames(occurrencesTestError([
            'file' => $file,
            'line' => 5,
            'plugin' => $plugin,
            'lastFrames' => Json::encode([]),
        ]));

        expect($frames[0]['tag'])->toBe('thrown')
            ->and(traceTestMarkers($frames))->toBe([['Thrown here']])
            ->and($frames[0]['packageLabel'])->toBe('acme/thing');
    }
});

/**
 * Records an exception through the recorder, or through `report()` when a plugin reports it, inside the test transaction.
 *
 * @param Throwable $e The exception, with its stack set by `recorderTestStack()`.
 * @param string|null $plugin The reporting plugin's handle, for `report()`.
 * @return int The error id.
 */
function traceTestRecord(Throwable $e, ?string $plugin = null): int
{
    Craft::$app->getCache()->flush();
    $store = Hiccup::getInstance()->getRecorder()->getStore();
    $store->db = Craft::$app->getDb();

    try {
        $id = $plugin !== null
            ? Hiccup::getInstance()->report($e, plugin: $plugin)
            : Hiccup::getInstance()->getRecorder()->capture($e, Source::WEB);
    } finally {
        $store->db = null;
    }

    expect($id)->toBeInt();

    return $id;
}

/**
 * Returns a Yii database exception as `Schema::convertException()` raises it, with its PDO error behind it.
 *
 * @param string $sqlState The SQLSTATE.
 * @param string $message The driver's message.
 * @param array<int, array{0: string, 1: int}> $callers The frames past Yii's command, innermost first.
 * @return DbException
 */
function traceTestDbError(string $sqlState, string $message, array $callers): DbException
{
    $pdo = new PDOException("SQLSTATE[$sqlState]: $message");
    $pdo->errorInfo = [$sqlState, 1213, $message];
    $e = new DbException("SQLSTATE[$sqlState]: $message", $pdo->errorInfo, 0, $pdo);

    return recorderTestStack($e, ['vendor/yiisoft/yii2/db/Schema.php', 677], [
        ['vendor/yiisoft/yii2/db/Command.php', 1325],
        ['vendor/yiisoft/yii2/db/Command.php', 1120],
        ...$callers,
    ]);
}

it('marks no Yii frame as plugin code for a DB error called from a symlinked plugin service', function() {
    $id = traceTestRecord(traceTestDbError('42S22', "Unknown column 'scanId' in 'field list'", [
        [recorderTestLinkAudit('services/ReportService.php'), 80],
        ['vendor/craftcms/cms/src/web/Application.php', 300],
        ['web/index.php', 12],
    ]));
    $frames = Hiccup::getInstance()->getInbox()->getFrames($id);

    expect(Hiccup::getInstance()->getInbox()->getError($id)['plugin'])->toBe('link-audit')
        ->and(array_column($frames, 'tag'))->toBe(['thrown', 'vendor', 'vendor', 'nearest', 'vendor', 'entry'])
        ->and(traceTestMarkers($frames))->toBe([['Thrown here'], [], [], ['First frame in Link Audit'], [], []])
        ->and(array_column($frames, 'packageLabel'))->toBe(['yiisoft/yii2', 'yiisoft/yii2', 'yiisoft/yii2', 'Link Audit', 'craftcms/cms', 'Site code']);
});

// SEOmatic stands in for any plugin installed under vendor/: it is the one the test database has installed.
it('marks only the plugin’s own frame as its code for a DB error a plugin under vendor calls', function() {
    $id = traceTestRecord(traceTestDbError('23000', "Duplicate entry '1-abc' for key 'seomatic_metabundles_unq_idx'", [
        ['vendor/nystudio107/craft-seomatic/src/services/MetaBundles.php', 412],
        ['vendor/nystudio107/craft-seomatic/src/services/MetaBundles.php', 260],
        ['vendor/craftcms/cms/src/web/Application.php', 300],
        ['web/index.php', 12],
    ]));
    $frames = Hiccup::getInstance()->getInbox()->getFrames($id);
    $label = Hiccup::getInstance()->getInbox()->getPluginLabel('seomatic');

    expect(Hiccup::getInstance()->getInbox()->getError($id)['plugin'])->toBe('seomatic')
        ->and(array_column($frames, 'tag'))->toBe(['thrown', 'vendor', 'vendor', 'nearest-plugin', 'vendor', 'vendor', 'entry'])
        ->and(traceTestMarkers($frames))->toBe([['Thrown here'], [], [], ['First frame in ' . $label], [], [], []]);
});

it('marks nothing as your code or plugin code for a deadlock in Craft’s own entry save', function() {
    $id = traceTestRecord(traceTestDbError('40001', 'Deadlock found when trying to get lock; try restarting transaction', [
        ['vendor/yiisoft/yii2/db/ActiveRecord.php', 604],
        ['vendor/yiisoft/yii2/db/BaseActiveRecord.php', 688],
        ['vendor/craftcms/cms/src/services/Elements.php', 3742],
        ['vendor/craftcms/cms/src/services/Elements.php', 1134],
        ['vendor/craftcms/cms/src/controllers/EntriesController.php', 312],
        ['vendor/yiisoft/yii2/base/InlineAction.php', 57],
        ['web/index.php', 12],
    ]));
    $frames = Hiccup::getInstance()->getInbox()->getFrames($id);
    $prompt = Hiccup::getInstance()->getAiPrompt()->forError($id);

    expect(Hiccup::getInstance()->getInbox()->getError($id)['plugin'])->toBeNull()
        ->and($frames[0]['tag'])->toBe('thrown')
        ->and(array_filter(array_column($frames, 'tag'), fn(string $tag) => in_array($tag, ['nearest', 'nearest-plugin'], true)))->toBe([])
        ->and(array_merge(...traceTestMarkers($frames)))->toBe(['Thrown here'])
        ->and($prompt)->not->toContain('## Nearest code');
});

it('leaves Guzzle frames unmarked when a plugin reports a Guzzle error with no frame of its own', function() {
    $request = new GuzzleHttp\Psr7\Request('GET', 'https://api.example.test/v1/check');
    $id = traceTestRecord(recorderTestStack(new GuzzleHttp\Exception\ConnectException('cURL error 28: Operation timed out', $request), ['vendor/guzzlehttp/guzzle/src/Handler/CurlFactory.php', 275], [
        ['vendor/guzzlehttp/guzzle/src/Handler/CurlFactory.php', 218],
        ['vendor/guzzlehttp/guzzle/src/Handler/CurlHandler.php', 47],
        ['vendor/guzzlehttp/guzzle/src/Client.php', 189],
    ]), 'link-audit');
    $inbox = Hiccup::getInstance()->getInbox();
    $frames = $inbox->getFrames($id);
    $prompt = Hiccup::getInstance()->getAiPrompt()->forError($id);

    expect($inbox->getError($id)['plugin'])->toBe('link-audit')
        ->and(array_column($frames, 'tag'))->not->toContain('nearest-plugin')
        ->and(array_merge(...traceTestMarkers($frames)))->toBe(['Thrown here'])
        ->and(array_column($frames, 'packageLabel'))->toBe(array_fill(0, count($frames), 'guzzlehttp/guzzle'))
        ->and($prompt)->not->toContain('## Nearest code')
        ->and($inbox->getRaisedAt([$id])[$id])->toBe(['file' => 'vendor/guzzlehttp/guzzle/src/Handler/CurlFactory.php', 'line' => 275, 'thrown' => true]);
});

/**
 * Returns a Twig runtime error, as Craft raises it, that wraps a Craft exception thrown while a template rendered.
 *
 * @param string $template The template name.
 * @param int $line The template line.
 * @return Twig\Error\RuntimeError
 */
function traceTestTwigWrapped(string $template, int $line): Twig\Error\RuntimeError
{
    $inner = recorderTestStack(new RuntimeException('Element query failed'), ['vendor/craftcms/cms/src/elements/db/ElementQuery.php', 1800], [
        ['storage/runtime/compiled_templates/ef/gh5678.php', 30],
        ['vendor/twig/twig/src/Template.php', 393],
        ['vendor/craftcms/cms/src/web/View.php', 476],
        ['web/index.php', 12],
    ]);

    return new Twig\Error\RuntimeError('An exception has been thrown during the rendering of a template.', $line, new Twig\Source('', $template), $inner);
}

it('heads a Twig error that wraps a Craft exception in a site template with the template, its code and the first frame in your code', function() {
    $id = traceTestRecord(traceTestTwigWrapped('404', 1));
    $inbox = Hiccup::getInstance()->getInbox();
    $frames = $inbox->getFrames($id);
    $template = CRAFT_BASE_PATH . '/templates/404.twig';

    // The site's own 404 template stands in for any site template, so the test needs it to exist.
    expect(is_file($template))->toBeTrue("$template is missing");

    $lines = file($template, FILE_IGNORE_NEW_LINES);

    expect($lines)->toBeArray()
        ->and(array_column(array_slice($frames, 0, 2), 'file'))->toBe(['vendor/craftcms/cms/src/elements/db/ElementQuery.php', 'templates:404'])
        ->and(array_column(array_slice($frames, 0, 2), 'tag'))->toBe(['thrown', 'template'])
        ->and(array_slice(traceTestMarkers($frames), 0, 2))->toBe([['Thrown here'], ['First frame in your code']])
        ->and(array_merge(...array_slice(traceTestMarkers($frames), 2)))->toBe([])
        ->and($frames[1]['path'])->toBe('templates/404.twig')
        ->and($frames[1]['context'][1] ?? null)->toBe($lines[0])
        ->and($frames[1]['packageLabel'])->toBe('Site code')
        ->and($inbox->getRaisedAt([$id])[$id])->toBe(['file' => 'templates:404', 'line' => 1, 'thrown' => false]);
});

it('marks the template of a Twig error that wraps a Craft exception in a plugin template as the first frame in that plugin', function() {
    $id = traceTestRecord(traceTestTwigWrapped('link-audit/index', 7));
    $inbox = Hiccup::getInstance()->getInbox();
    $frames = $inbox->getFrames($id);

    expect($inbox->getError($id)['plugin'])->toBe('link-audit')
        ->and($frames[1]['file'])->toBe('templates:link-audit/index')
        ->and($frames[1]['tag'])->toBe('template')
        ->and($frames[1]['context'])->not->toBeNull()
        ->and(array_slice(traceTestMarkers($frames), 0, 2))->toBe([['Thrown here'], ['First frame in Link Audit']])
        ->and($inbox->getRaisedAt([$id])[$id])->toBe(['file' => 'templates:link-audit/index', 'line' => 7, 'thrown' => false]);
});

it('names a Twig error in site code by its first template, which is not the throw site, when no template is the site’s own', function() {
    $id = traceTestRecord(traceTestTwigWrapped('_layouts/cp', 3));

    expect(Hiccup::getInstance()->getInbox()->getError($id)['plugin'])->toBeNull()
        ->and(Hiccup::getInstance()->getInbox()->getRaisedAt([$id])[$id])->toBe(['file' => 'templates:_layouts/cp', 'line' => 3, 'thrown' => false]);
});

it('names a plugin-blamed error with no frame in that plugin by its throw site, not by a template that is not the plugin’s', function() {
    $id = traceTestRecord(traceTestTwigWrapped('_layouts/cp', 3), 'link-audit');

    expect(Hiccup::getInstance()->getInbox()->getError($id)['plugin'])->toBe('link-audit')
        ->and(Hiccup::getInstance()->getInbox()->getRaisedAt([$id])[$id])->toBe(['file' => 'vendor/craftcms/cms/src/elements/db/ElementQuery.php', 'line' => 1800, 'thrown' => true]);
});

it('marks each occurrence’s frames by the plugin that occurrence was blamed on, not the error’s latest', function() {
    $id = occurrencesTestError([
        'file' => 'vendor/nystudio107/craft-seomatic/src/Seomatic.php',
        'line' => 5,
        'plugin' => 'seomatic',
        'lastFrames' => Json::encode([]),
    ]);
    $frames = Json::encode([['file' => 'vendor/craftcms/cms/src/web/Application.php', 'line' => 40, 'class' => 'craft\\web\\Application', 'function' => 'handleRequest']]);
    $reported = occurrencesTestOccurrence($id, 30, ['frames' => $frames, 'tags' => Json::encode(['source' => ['web'], 'plugin' => ['blitz'], 'plugin-basis' => ['reported']])]);
    $own = occurrencesTestOccurrence($id, 5, ['frames' => $frames, 'tags' => Json::encode(['source' => ['web'], 'plugin' => ['seomatic'], 'plugin-basis' => ['thrown']])]);
    $inbox = Hiccup::getInstance()->getInbox();
    $label = $inbox->getPluginLabel('seomatic');

    expect($inbox->getOccurrence($id, $reported, false)['plugin'])->toBe('blitz')
        ->and(traceTestMarkers($inbox->getOccurrence($id, $reported, false)['frames']))->toBe([['Thrown here'], []])
        ->and($inbox->getOccurrence($id, $own, false)['plugin'])->toBe('seomatic')
        ->and(traceTestMarkers($inbox->getOccurrence($id, $own, false)['frames']))->toBe([['Thrown here', 'First frame in ' . $label], []])
        ->and(Hiccup::getInstance()->getAiPrompt()->build($id, $reported, null)['text'])->toContain('- Raised in: `' . $inbox->getPluginLabel('blitz'))
        ->and(Hiccup::getInstance()->getAiPrompt()->build($id, $own, null)['text'])->toContain('- Raised in: `' . $label);
});

it('notes when a file changed after the occurrence', function() {
    $relative = traceTestFixture("<?php\n\n// line three\n");
    $absolute = CRAFT_BASE_PATH . '/' . $relative;
    touch($absolute, time() + 3 * 86400 + 600);

    try {
        $id = occurrencesTestError(['file' => $relative, 'line' => 3, 'lastFrames' => Json::encode([])]);
        occurrencesTestOccurrence($id, 10, ['frames' => Json::encode([])]);

        $html = traceTestPage($id);

        expect(occurrencesTestAttr($html, '//*[@data-hc-frame="0"]', 'data-changed'))->toBe(['This file’s modification time is 3 days after the recorded occurrence. The displayed source may differ from the code that ran.'])
            ->and(occurrencesTestAttr($html, '//*[@data-hc-trace]', 'data-hc-root'))->toBe([(string)Craft::getAlias('@root')])
            ->and(occurrencesTestAttr($html, '//*[@data-hc-trace]', 'data-hc-occurred-at')[0])->toMatch('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\+00:00$/');
    } finally {
        unlink($absolute);
    }
});

it('says only that the code is the current file when the file has not changed since', function() {
    $id = occurrencesTestError(['file' => traceTestSelf(), 'line' => 3, 'lastFrames' => Json::encode([])]);
    occurrencesTestOccurrence($id, 0, ['occurredAt' => CarbonImmutable::now('UTC')->addDay()->format('Y-m-d H:i:s'), 'frames' => Json::encode([])]);

    $html = traceTestPage($id);

    expect(occurrencesTestXpath($html, '//*[@data-hc-frame="0"]//*[contains(@class, "hc-code-note")]'))->toBe(['The current file on this server, not a copy from when the error happened.'])
        ->and(occurrencesTestXpath($html, '//*[@data-hc-frame="0"]//*[contains(@class, "hc-code-warning")]'))->toBe([])
        ->and(occurrencesTestAttr($html, '//*[@data-hc-frame="0"]', 'data-changed'))->toBe(['']);
});

it('lists the trace frames without reading code, marking those in the site\'s own code', function() {
    $id = traceTestVendorThrown();

    $frames = Hiccup::getInstance()->getInbox()->getTraceFrames($id);

    expect(array_column($frames, 'file'))->toBe(array_column(Hiccup::getInstance()->getInbox()->getFrames($id), 'file'))
        ->and(array_column($frames, 'app'))->toBe([false, false, true, true, false])
        ->and(array_column($frames, 'function'))->toBe([null, 'run', 'collapse', 'load', 'run'])
        ->and(array_keys($frames[0]))->toBe(['file', 'line', 'class', 'function', 'headline', 'app'])
        ->and(Hiccup::getInstance()->getInbox()->getTraceFrames(999999999))->toBe([]);
});

// The exception panel links into the trace the page shows, which is the selected occurrence's, not the error's latest.
it('lists one occurrence\'s trace frames, and none for an occurrence of another error', function() {
    $self = traceTestSelf();
    $id = traceTestVendorThrown();
    $occurrenceId = occurrencesTestOccurrence($id, 5, ['frames' => Json::encode([
        ['file' => 'vendor/yiisoft/yii2/base/Module.php', 'line' => 552, 'class' => 'yii\\base\\Module', 'function' => 'runAction'],
        ['file' => $self, 'line' => 44, 'class' => 'App\\Shelf', 'function' => 'mend'],
    ])]);
    $otherOccurrence = occurrencesTestOccurrence(traceTestVendorThrown(), 5);
    $inbox = Hiccup::getInstance()->getInbox();
    $frames = $inbox->getTraceFrames($id, $occurrenceId);

    expect(array_column($frames, 'file'))->toBe(array_column($inbox->getOccurrence($id, $occurrenceId, false)['frames'], 'file'))
        ->and(array_column($frames, 'function'))->toBe([null, 'runAction', 'mend'])
        ->and(array_column($frames, 'app'))->toBe([true, false, true])
        ->and($inbox->getTraceFrames($id, $otherOccurrence))->toBe([]);
});

it('names the method and the frame it was called from in the trace the page opens on', function() {
    $self = traceTestSelf();
    $id = occurrencesTestError(['file' => $self, 'line' => 20, 'lastFrames' => Json::encode([
        ['file' => $self, 'line' => 44, 'class' => 'App\\Shelf', 'function' => 'mend'],
    ])]);
    occurrencesTestOccurrence($id, 5, ['frames' => Json::encode([
        ['file' => 'vendor/yiisoft/yii2/base/Module.php', 'line' => 552, 'class' => 'yii\\base\\Module', 'function' => 'runAction'],
        ['file' => $self, 'line' => 50, 'class' => 'App\\Shelf', 'function' => 'fix'],
    ])]);

    $html = traceTestPage($id);

    expect(occurrencesTestXpath($html, '//*[@data-hc-exception-fact="method"]/dd/code'))->toBe(['Shelf::fix()'])
        ->and(occurrencesTestAttr($html, '//*[@data-hc-exception-fact="method"]/dd/code', 'title'))->toBe(['App\\Shelf::fix()'])
        ->and(occurrencesTestXpath($html, '//*[@data-hc-exception-fact="called-from"]/dd/a[@href="#hc-trace-heading"]/code'))->toBe([$self . ':50'])
        ->and(occurrencesTestAttr($html, '//*[@data-hc-exception-fact="called-from"]/dd/a', 'data-line'))->toBe(['50'])
        ->and($html)->not->toContain('mend()');
});

// Only a signal that is exact about the file counts: a newer file, or a plugin at another version. Code at the line that looks unrelated never does.
it('says the source may have changed when the file is newer than the last occurrence', function() {
    $relative = traceTestFixture("<?php\n\n// line three\n");
    $absolute = CRAFT_BASE_PATH . '/' . $relative;
    touch($absolute, time() + 3 * 86400 + 600);

    try {
        $id = occurrencesTestError(['file' => $relative, 'line' => 3, 'lastFrames' => Json::encode([])]);
        $inbox = Hiccup::getInstance()->getInbox();
        $change = $inbox->getSourceChange($inbox->getError($id));
        $html = traceTestPage($id);

        expect($change['version'])->toBeNull()
            ->and($change['modifiedAt'])->toBeInstanceOf(CarbonImmutable::class)
            ->and(occurrencesTestXpath($html, '//*[@data-hc-exception-location]//*[@data-hc-source-change]'))->toBe(['Source may have changed since this occurrence.'])
            ->and(occurrencesTestXpath($html, '//*[@data-hc-frame="0"]//*[contains(@class, "hc-code-warning")]'))->toBe(['This file’s modification time is 3 days after the recorded occurrence. The displayed source may differ from the code that ran.'])
            ->and(occurrencesTestXpath($html, '//*[@data-hc-trace-version]'))->toBe([]);
    } finally {
        unlink($absolute);
    }
});

it('says the source may have changed when the plugin that owns the file has been updated since', function() {
    $inbox = Hiccup::getInstance()->getInbox();
    $installed = Hiccup::getInstance()->getVersion();
    $file = 'plugins/craft-hiccup/src/Hiccup.php';
    $older = occurrencesTestError(['file' => $file, 'line' => 20, 'lastContext' => Json::encode(['plugins' => ['hiccup' => '0.0.1']])]);
    $same = occurrencesTestError(['file' => $file, 'line' => 20, 'lastContext' => Json::encode(['plugins' => ['hiccup' => $installed]])]);
    $unrecorded = occurrencesTestError(['file' => $file, 'line' => 20, 'lastContext' => Json::encode([])]);
    $site = occurrencesTestError(['file' => traceTestSelf(), 'line' => 3, 'lastContext' => Json::encode(['plugins' => ['hiccup' => '0.0.1']])]);

    expect($inbox->getSourceChange($inbox->getError($older)))->toBe(['modifiedAt' => null, 'version' => ['plugin' => $inbox->getPluginLabel('hiccup'), 'recorded' => '0.0.1', 'installed' => $installed]])
        ->and($inbox->getSourceChange($inbox->getError($same)))->toBeNull()
        ->and($inbox->getSourceChange($inbox->getError($unrecorded)))->toBeNull()
        ->and($inbox->getSourceChange($inbox->getError($site)))->toBeNull()
        ->and(occurrencesTestXpath(traceTestPage($older), '//*[@data-hc-source-change]'))->toBe(['Source may have changed since this occurrence.'])
        ->and(occurrencesTestXpath(traceTestPage($older), '//*[@data-hc-trace]/*[@data-hc-trace-version]'))->toBe([$inbox->getPluginLabel('hiccup') . ' was 0.0.1 when this occurrence was recorded and is ' . $installed . ' now, so its displayed source may differ from the code that ran.'])
        ->and(occurrencesTestXpath(traceTestPage($same), '//*[@data-hc-source-change] | //*[@data-hc-trace-version]'))->toBe([]);
});

// The notice is read against the occurrence on show, so an older occurrence from before an update says so while the latest does not.
it('reads the source notice against the occurrence shown, not the error\'s latest', function() {
    $inbox = Hiccup::getInstance()->getInbox();
    $installed = Hiccup::getInstance()->getVersion();
    $file = 'plugins/craft-hiccup/src/Hiccup.php';
    $id = occurrencesTestError(['file' => $file, 'line' => 20, 'lastContext' => Json::encode(['plugins' => ['hiccup' => $installed]])]);
    $old = occurrencesTestOccurrence($id, 60, ['context' => Json::encode(['plugins' => ['hiccup' => '0.0.1']])]);
    occurrencesTestOccurrence($id, 5, ['context' => Json::encode(['plugins' => ['hiccup' => $installed]])]);
    $this->actingAs(occurrencesTestViewer());

    $latest = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;
    $older = $this->get('admin/hiccup/errors/' . $id . '?occurrence=' . $old)->assertOk()->content;
    $pane = Json::decode($this->http('get', 'actions/hiccup/errors/occurrence?id=' . $id . '&occurrence=' . $old)
        ->addHeader('Accept', 'application/json')
        ->send()
        ->assertOk()
        ->content)['html'];

    expect(occurrencesTestXpath($latest, '//*[@data-hc-source-change] | //*[@data-hc-trace-version]'))->toBe([])
        ->and(occurrencesTestXpath($older, '//*[@data-hc-source-change]'))->toBe(['Source may have changed since this occurrence.'])
        ->and(occurrencesTestXpath($older, '//*[@data-hc-trace-version]'))->toHaveCount(1)
        ->and(occurrencesTestXpath($pane, '//*[@data-hc-trace-version]'))->toBe([$inbox->getPluginLabel('hiccup') . ' was 0.0.1 when this occurrence was recorded and is ' . $installed . ' now, so its displayed source may differ from the code that ran.']);
});

it('says when a file is not on this server, and why that may be', function() {
    $gone = 'plugins/craft-hiccup/src/Gone' . StringHelper::randomString(6) . '.php';
    $id = occurrencesTestError(['file' => $gone, 'line' => 3, 'lastFrames' => Json::encode([])]);

    $frames = Hiccup::getInstance()->getInbox()->getFrames($id);
    $html = traceTestPage($id);

    expect($frames[0]['missing'])->toBeTrue()
        ->and($frames[0]['modifiedAt'])->toBeNull()
        ->and($frames[0]['context'])->toBeNull()
        ->and(Hiccup::getInstance()->getInbox()->highlightFrames($frames)[0]['contextHtml'])->toBeNull()
        ->and(occurrencesTestXpath($html, '//*[@data-hc-frame="0"]//*[contains(@class, "hc-code-note")]'))
        ->toBe([$gone . ' is not on this server. It may have been removed or renamed since, or the error came from another server.'])
        ->and(occurrencesTestAttr($html, '//*[@data-hc-frame="0"]', 'data-missing'))->toBe(['true']);
});

it('does not look at files outside the project', function() {
    $frames = Hiccup::getInstance()->getInbox()->getFrames(occurrencesTestError([
        'file' => '/etc/hostname',
        'line' => 1,
        'lastFrames' => Json::encode([['file' => '../outside.php', 'line' => 1, 'class' => null, 'function' => 'a']]),
    ]));

    foreach ($frames as $frame) {
        expect($frame['path'])->toBeNull()
            ->and($frame['modifiedAt'])->toBeNull()
            ->and($frame['missing'])->toBeFalse();
    }
});

it('does not follow a link out of the project', function() {
    $target = sys_get_temp_dir() . '/hc-trace-target-' . strtolower(StringHelper::randomString(8)) . '.php';
    file_put_contents($target, "<?php\n// outside\n");
    $relative = traceTestRuntime() . '/link-' . strtolower(StringHelper::randomString(8)) . '.php';
    $link = CRAFT_BASE_PATH . '/' . $relative;

    try {
        $linked = !str_starts_with((string)realpath($target), (string)realpath(CRAFT_BASE_PATH) . '/') && symlink($target, $link);
    } catch (Throwable) {
        $linked = false;
    }

    if (!$linked) {
        unlink($target);
        $this->markTestSkipped('Needs a temp folder outside the project and symlink support.');
    }

    try {
        $frame = Hiccup::getInstance()->getInbox()->getFrames(occurrencesTestError([
            'file' => $relative,
            'line' => 2,
            'lastFrames' => Json::encode([]),
        ]))[0];

        expect($frame['inApp'])->toBeTrue()
            ->and($frame['path'])->toBeNull()
            ->and($frame['modifiedAt'])->toBeNull()
            ->and($frame['missing'])->toBeFalse()
            ->and($frame['context'])->toBeNull();
    } finally {
        unlink($link);
        unlink($target);
    }
});

it('labels vendor listboxes by their frame range', function() {
    $self = traceTestSelf();
    $id = occurrencesTestError([
        'file' => $self,
        'line' => 20,
        'lastFrames' => Json::encode([
            ['file' => $self, 'line' => 30, 'class' => 'App\\Shelf', 'function' => 'collapse'],
            ['file' => 'vendor/craftcms/cms/src/Craft.php', 'line' => 36, 'class' => 'Craft', 'function' => 'boot'],
            ['file' => 'vendor/yiisoft/yii2/base/Application.php', 'line' => 50, 'class' => 'yii\\base\\Application', 'function' => 'run'],
            ['file' => 'vendor/yiisoft/yii2/base/Module.php', 'line' => 60, 'class' => 'yii\\base\\Module', 'function' => 'runAction'],
            ['file' => $self, 'line' => 60, 'class' => null, 'function' => 'traceTestSelf'],
            ['file' => 'vendor/craftcms/cms/src/web/Application.php', 'line' => 40, 'class' => 'craft\\web\\Application', 'function' => 'handleRequest'],
        ]),
    ]);

    $html = traceTestPage($id);
    $groups = Hiccup::getInstance()->getInbox()->groupFrames(Hiccup::getInstance()->getInbox()->getFrames($id));

    expect(occurrencesTestAttr($html, '//*[@data-hc-frame-group]', 'aria-label'))->toBe(['Vendor frames 3 to 5', 'Vendor frame 7'])
        ->and(occurrencesTestAttr($html, '//*[@data-hc-frame-run]', 'aria-label'))->toBe(['Your code', 'Your code'])
        ->and(array_column($groups, 'packages'))->toBe([[], ['craftcms/cms', 'yiisoft/yii2'], [], ['craftcms/cms']])
        ->and(occurrencesTestXpath($html, '//*[@data-hc-frame-group]/summary'))->toBe(['3 vendor frames craftcms/cms, yiisoft/yii2', '1 vendor frame craftcms/cms'])
        ->and(occurrencesTestXpath($html, '//*[@data-hc-frame-group]/summary//*[@data-hc-packages]'))->toBe(['craftcms/cms, yiisoft/yii2', 'craftcms/cms']);
});

it('lists a frame with no file as [internal]', function() {
    $self = traceTestSelf();
    $id = occurrencesTestError([
        'file' => $self,
        'line' => 20,
        'lastFrames' => Json::encode([
            ['file' => '', 'line' => 0, 'class' => 'App\\Shelf', 'function' => '{closure}'],
            ['file' => $self, 'line' => 30, 'class' => 'App\\Shelf', 'function' => 'load'],
        ]),
    ]);

    $frames = Hiccup::getInstance()->getInbox()->getFrames($id);
    $html = traceTestPage($id);

    expect(array_column($frames, 'basename'))->toBe(['TraceTest.php', '[internal]', 'TraceTest.php'])
        ->and(occurrencesTestAttr($html, '//*[@data-hc-frame="1"]', 'data-basename'))->toBe(['[internal]'])
        ->and(occurrencesTestXpath($html, '//*[@data-hc-frame="1"]/*[contains(@class, "hc-frame-head")]/*[1]'))->toBe(['[internal]']);
});

it('leaves the code unhighlighted in the frames other callers read, and highlights it for the page', function() {
    $id = traceTestVendorThrown();
    $occurrenceId = occurrencesTestOccurrence($id, 5, ['frames' => Json::encode([['file' => traceTestSelf(), 'line' => 20, 'class' => 'App\\Shelf', 'function' => 'collapse']])]);
    $inbox = Hiccup::getInstance()->getInbox();
    $frames = $inbox->getFrames($id);
    $occurrence = $inbox->getOccurrence($id, $occurrenceId, false);

    expect(array_column($frames, 'contextHtml'))->toBe([])
        ->and(array_column($occurrence['frames'], 'contextHtml'))->toBe([])
        ->and($inbox->highlightFrames($frames)[2]['contextHtml'])->toBeArray()
        ->and($inbox->highlightFrames($frames)[3]['contextHtml'])->toBeNull()
        ->and(array_column($inbox->highlightFrames($occurrence['frames']), 'contextHtml')[0])->toBeArray();
});

describe('The frame list and code pane', function() {
    // trace.js builds both panes in Chromium from the rendered trace, with
    // editor.js for the editor link; the helpers come from PageScriptsTest.php.
    // Craft.t fills in parameters and the one-or-many plural form, as Craft's does.
    $translate = 'window.Craft.t = function(category, message, params) {'
        . ' message = message.replace(/\{(\w+), plural, =1\{([^}]*)\} other\{([^}]*)\}\}/g, function(match, key, one, other) { return (params[key] === 1 ? one : other).replace("#", String(params[key])); });'
        . ' return message.replace(/\{(\w+)\}/g, function(match, key) { return params && key in params ? String(params[key]) : match; }); };';
    // $change, when given, edits the frames before they are rendered; $styled
    // adds the control panel's and the plugin's CSS.
    $open = function(int $id, string $kind, ?Closure $change = null, bool $styled = false) use ($translate): Page {
        $inbox = Hiccup::getInstance()->getInbox();
        $frames = $inbox->highlightFrames($inbox->getFrames($id));
        $html = Craft::$app->getView()->renderTemplate('hiccup/_error/trace', [
            'frameGroups' => $inbox->groupFrames($change === null ? $frames : $change($frames)),
            'forOccurrence' => true,
            'occurredAt' => null,
        ], View::TEMPLATE_MODE_CP);
        $preference = ['kind' => $kind, 'template' => '', 'from' => '', 'to' => '', 'project' => '', 'distro' => ''];

        return pageScriptsTestOpen(test()->browser, pageScriptsTestDocument(
            ($styled ? pageScriptsTestCpStyles() : '') . '<script>window.addEventListener("error", function(e) { (window.pageErrors = window.pageErrors || []).push(e.message); });</script>' . $html,
            [
                $translate . 'window.Hiccup = { editorConfig: { preference: ' . Json::encode($preference) . ', source: "user", saveAction: "x", settingsUrl: "/admin/hiccup/settings#hc-settings-editor" } };',
                pageScriptsTestScript('editor.js'),
                pageScriptsTestScript('trace.js'),
            ],
        ));
    };
    $state = '(function() {'
        . ' function text(node, selector) { var found = node.querySelector(selector); return found ? found.textContent : null; }'
        . ' var viewer = document.querySelector(".hc-trace-viewer");'
        . ' var path = viewer.querySelector(".hc-trace-viewer-path");'
        . ' return {'
        . ' options: Array.prototype.map.call(document.querySelectorAll(".hc-trace-frame"), function(option) {'
        . '   var file = option.querySelector(".hc-trace-frame-file");'
        . '   return { index: option.getAttribute("data-hc-index"), lines: Array.prototype.map.call(option.children, function(child) { return child.className; }),'
        . '     file: file.textContent, bold: file.tagName === "STRONG", caller: text(option, ".hc-trace-frame-caller"), package: text(option, ".hc-trace-frame-package"),'
        . '     markers: Array.prototype.map.call(option.querySelectorAll("[data-hc-marker]"), function(marker) { return marker.getAttribute("data-hc-marker") + ": " + marker.textContent; }),'
        . '     selected: option.getAttribute("aria-selected"), fullPath: option.textContent.indexOf("vendor/") !== -1 || option.textContent.indexOf("tests/Integration") !== -1 }; }),'
        . ' toggles: Array.prototype.map.call(document.querySelectorAll(".hc-trace-toggle"), function(toggle) { var packages = toggle.querySelector(".hc-trace-toggle-packages");'
        . '   return { text: toggle.textContent, label: text(toggle, ".hc-trace-toggle-label"), chip: text(toggle, ".hc-chip"), packages: packages ? packages.textContent : null, title: packages ? packages.title : null }; }),'
        . ' expandAll: document.querySelector("[data-hc-trace-expand-all]") ? [text(document, "[data-hc-trace-expand-all]"), document.querySelector("[data-hc-trace-expand-all]").getAttribute("aria-expanded")] : null,'
        . ' path: path ? [path.textContent, path.getAttribute("title")] : null,'
        . ' actions: Array.prototype.map.call(viewer.querySelectorAll(".hc-trace-viewer-actions a, .hc-trace-viewer-actions button"), function(action) {'
        . '   return [action.tagName, action.textContent, action.getAttribute("data-icon"), action.getAttribute("aria-label"), action.getAttribute("title")]; }),'
        . ' href: (viewer.querySelector(".hc-trace-viewer-actions a") || { href: null }).href,'
        . ' empty: text(viewer, ".hc-trace-viewer-empty"), note: text(viewer, ".hc-code-note"), warning: text(viewer, ".hc-code-warning"),'
        . ' highlighted: viewer.querySelectorAll(".hc-code-text [class^=\"hc-hl-\"]").length, current: text(viewer, ".hc-code-line--current .hc-code-lineno"),'
        . ' region: (function(pre) { return pre ? [pre.tabIndex, pre.getAttribute("role"), pre.getAttribute("aria-labelledby") === path.id ? "path" : pre.getAttribute("aria-labelledby")] : null; })(viewer.querySelector("pre.hc-code")),'
        . ' errors: window.pageErrors || [] }; })()';

    beforeEach(function() {
        $this->browser = pageScriptsTestBrowser();
    });

    afterEach(function() {
        $this->browser->close();
    });

    it('lists each frame by file and line, then caller, then package, with no full path, and selects the first frame in your code', function() use ($open, $state) {
        $page = $open(traceTestVendorThrown(), 'phpstorm');
        $result = pageScriptsTestEval($page, $state);

        expect($result['errors'])->toBe([])
            ->and($result['region'])->toBe([0, 'region', 'path'])
            ->and($result['options'][2]['lines'])->toBe(['hc-trace-frame-head', 'hc-trace-frame-caller', 'hc-trace-frame-package'])
            ->and($result['options'][0]['lines'])->toBe(['hc-trace-frame-head', 'hc-trace-frame-package'])
            ->and(array_column($result['options'], 'file'))->toBe(['Craft.php:36', 'Application.php:50', 'TraceTest.php:20', 'Gone.php:30', 'index.php:12'])
            ->and(array_column($result['options'], 'bold'))->toBe([false, false, true, true, true])
            ->and(array_column($result['options'], 'caller'))->toBe([null, 'yii\\base\\Application->run()', 'App\\Shelf->collapse()', 'App\\Shelf->load()', 'Entry script'])
            ->and(array_column($result['options'], 'package'))->toBe(['craftcms/cms', 'yiisoft/yii2', 'Site code', 'Hiccup', 'Site code'])
            ->and(array_column($result['options'], 'markers'))->toBe([['thrown: Thrown here'], [], ['first: First frame in your code'], [], []])
            ->and(array_column($result['options'], 'fullPath'))->each->toBeFalse()
            ->and(array_column($result['options'], 'selected'))->toBe(['false', 'false', 'true', 'false', 'false'])
            ->and($result['toggles'])->toBe([[
                'text' => '2 vendor frames Thrown here craftcms/cms, yiisoft/yii2',
                'label' => '2 vendor frames',
                'chip' => 'Thrown here',
                'packages' => 'craftcms/cms, yiisoft/yii2',
                'title' => 'craftcms/cms, yiisoft/yii2',
            ]])
            ->and($result['expandAll'])->toBe(['Show all vendor frames', 'false']);

        pageScriptsTestEval($page, 'document.querySelector("[data-hc-trace-expand-all]").click()');
        $expanded = pageScriptsTestEval($page, $state);

        expect($expanded['expandAll'])->toBe(['Show all vendor frames', 'true'])
            ->and($expanded['toggles'][0]['chip'])->toBe('Thrown here')
            ->and($expanded['options'][0]['markers'])->toBe(['thrown: Thrown here']);

        pageScriptsTestEval($page, 'document.querySelector("[data-hc-trace-expand-all]").click()');
        expect(pageScriptsTestEval($page, $state)['expandAll'])->toBe(['Show all vendor frames', 'false']);
    });

    it('names a vendor toggle with spaces between its parts, and puts no chip on a run without the throw site', function() use ($open, $state) {
        $self = traceTestSelf();
        $result = pageScriptsTestEval($open(occurrencesTestError([
            'file' => $self,
            'line' => 20,
            'lastFrames' => Json::encode([
                ['file' => 'vendor/craftcms/cms/src/Craft.php', 'line' => 36, 'class' => 'Craft', 'function' => 'boot'],
                ['file' => 'vendor/yiisoft/yii2/base/Application.php', 'line' => 50, 'class' => 'yii\\base\\Application', 'function' => 'run'],
            ]),
        ]), 'phpstorm'), $state);

        expect($result['errors'])->toBe([])
            ->and($result['toggles'])->toBe([[
                'text' => '2 vendor frames craftcms/cms, yiisoft/yii2',
                'label' => '2 vendor frames',
                'chip' => null,
                'packages' => 'craftcms/cms, yiisoft/yii2',
                'title' => 'craftcms/cms, yiisoft/yii2',
            ]]);
    });

    it('lists a frame with no file as [internal], from the server or when the name is missing', function(bool $blank) use ($open, $state) {
        $self = traceTestSelf();
        $id = occurrencesTestError([
            'file' => $self,
            'line' => 20,
            'lastFrames' => Json::encode([
                ['file' => '', 'line' => 0, 'class' => 'App\\Shelf', 'function' => '{closure}'],
                ['file' => $self, 'line' => 30, 'class' => 'App\\Shelf', 'function' => 'load'],
            ]),
        ]);
        $change = function(array $frames) use ($blank): array {
            if ($blank) {
                $frames[1]['basename'] = '';
            }

            return $frames;
        };

        $result = pageScriptsTestEval($open($id, 'phpstorm', $change), $state);

        expect($result['errors'])->toBe([])
            ->and(array_column($result['options'], 'file'))->toBe(['TraceTest.php:20', '[internal]', 'TraceTest.php:30']);
    })->with(['from the server' => [false], 'name missing' => [true]]);

    it('opens on the fallback first frame, which carries the marker, when the location is not among the stored frames', function() use ($open, $state) {
        $self = traceTestSelf();
        $result = pageScriptsTestEval($open(occurrencesTestError([
            'file' => $self,
            'line' => 999,
            'lastFrames' => Json::encode([
                ['file' => 'vendor/craftcms/cms/src/Craft.php', 'line' => 36, 'class' => null, 'function' => '', 'thrown' => true],
                ['file' => 'vendor/yiisoft/yii2/base/Application.php', 'line' => 50, 'class' => 'yii\\base\\Application', 'function' => 'run'],
                ['file' => $self, 'line' => 30, 'class' => 'App\\Shelf', 'function' => 'load'],
                ['file' => $self, 'line' => 40, 'class' => 'App\\Shelf', 'function' => 'open'],
            ]),
        ]), 'phpstorm'), $state);

        expect($result['errors'])->toBe([])
            ->and(array_column($result['options'], 'selected'))->toBe(['false', 'false', 'true', 'false'])
            ->and($result['options'][2]['markers'])->toBe(['first: First frame in your code']);
    });

    it('opens on the throw site when no frame is your code', function() use ($open, $state) {
        $result = pageScriptsTestEval($open(occurrencesTestError([
            'file' => traceTestSelf(),
            'line' => 999,
            'lastFrames' => Json::encode([
                ['file' => 'vendor/craftcms/cms/src/Craft.php', 'line' => 36, 'class' => null, 'function' => '', 'thrown' => true],
                ['file' => 'web/index.php', 'line' => 12, 'class' => null, 'function' => 'run'],
            ]),
        ]), 'phpstorm'), $state);

        expect($result['errors'])->toBe([])
            ->and(array_column($result['options'], 'selected'))->toBe(['true', 'false'])
            ->and(array_column($result['options'], 'markers'))->toBe([['thrown: Thrown here'], []]);
    });

    it('keeps the chevron on the first line of a vendor toggle with a long package list, cutting the list instead', function() use ($open) {
        $stored = [['file' => 'vendor/craftcms/cms/src/Craft.php', 'line' => 36, 'class' => null, 'function' => '', 'thrown' => true]];

        foreach (range(1, 8) as $n) {
            $stored[] = ['file' => 'vendor/some-long-vendor-name-' . $n . '/some-long-package-name-' . $n . '/src/Thing.php', 'line' => 5, 'class' => 'Thing', 'function' => 'run'];
        }

        $page = $open(occurrencesTestError(['file' => traceTestSelf(), 'line' => 999, 'lastFrames' => Json::encode($stored)]), 'phpstorm', null, true);
        pageScriptsTestEval($page, '(function() { var list = document.querySelector(".hc-trace-list"); list.style.flex = "none"; list.style.width = "260px"; return true; })()');
        $result = pageScriptsTestEval($page, '(function() { var toggle = document.querySelector(".hc-trace-toggle"); var packages = toggle.querySelector(".hc-trace-toggle-packages");'
            . ' var label = toggle.querySelector(".hc-trace-toggle-label"); var line = parseFloat(getComputedStyle(toggle).lineHeight) || 18;'
            . ' return { cut: packages.scrollWidth > packages.clientWidth, overflow: getComputedStyle(packages).textOverflow,'
            . '   oneLine: toggle.clientHeight - parseFloat(getComputedStyle(toggle).paddingTop) - parseFloat(getComputedStyle(toggle).paddingBottom) < line * 1.6,'
            . '   sameRow: Math.abs(label.getBoundingClientRect().top - packages.getBoundingClientRect().top) < 4,'
            . '   withinToggle: packages.getBoundingClientRect().right <= toggle.getBoundingClientRect().right - 12,'
            . '   title: packages.title }; })()');

        expect($result['cut'])->toBeTrue()
            ->and($result['overflow'])->toBe('ellipsis')
            ->and($result['oneLine'])->toBeTrue()
            ->and($result['sameRow'])->toBeTrue()
            ->and($result['withinToggle'])->toBeTrue()
            ->and($result['title'])->toStartWith('craftcms/cms, some-long-vendor-name-1/some-long-package-name-1');
    });

    it('rings the focused selected frame more heavily than the selected one in forced colours', function() use ($open) {
        $page = $open(traceTestVendorThrown(), 'phpstorm', null, true);
        $page->getSession()->sendMessageSync(new Message('Emulation.setEmulatedMedia', ['features' => [['name' => 'forced-colors', 'value' => 'active']]]), 5000);
        $ring = 'function ring(node) { var style = getComputedStyle(node); return [node.matches(":focus-visible"), style.outlineStyle, style.outlineWidth, style.outlineOffset]; }';

        $selected = pageScriptsTestEval($page, '(function() { ' . $ring . ' return [matchMedia("(forced-colors: active)").matches, ring(document.querySelector(".hc-trace-frame[aria-selected=true]"))]; })()');
        $focused = pageScriptsTestEval($page, '(function() { ' . $ring . ' var option = document.querySelector(".hc-trace-frame[aria-selected=true]"); option.focus(); return ring(option); })()');
        $other = pageScriptsTestEval($page, '(function() { ' . $ring . ' var option = document.querySelector(".hc-trace-frame[data-hc-index=\"3\"]"); option.focus(); return ring(option); })()');

        expect($selected)->toBe([true, [false, 'solid', '2px', '-2px']])
            ->and($focused)->toBe([true, 'solid', '4px', '-4px'])
            ->and($other)->toBe([true, 'solid', '2px', '-2px']);
    });

    it('heads the code with the full path, one Open in the editor and an icon button to copy the path, and nothing that sets the editor', function() use ($open, $state) {
        $result = pageScriptsTestEval($open(traceTestVendorThrown(), 'phpstorm'), $state);
        $location = traceTestSelf() . ':20';

        expect($result['path'])->toBe([$location, $location])
            ->and($result['actions'])->toBe([
                ['A', 'Open in PhpStorm', null, null, null],
                ['BUTTON', '', 'clipboard', 'Copy path', 'Copy path'],
            ])
            ->and($result['href'])->toStartWith('phpstorm://open?file=')
            ->and($result['highlighted'])->toBeGreaterThan(0)
            ->and($result['current'])->toBe('20')
            ->and($result['note'])->toBe('The current file on this server, not a copy from when the error happened.')
            ->and($result['warning'])->toBeNull();
    });

    it('heads a template frame with the file the template resolved to, the path Copy copies', function() use ($open, $state) {
        $id = occurrencesTestError([
            'file' => 'templates:_layouts/cp',
            'line' => 3,
            'lastFrames' => Json::encode([]),
        ]);
        $result = pageScriptsTestEval($open($id, 'phpstorm'), $state);
        $location = 'vendor/craftcms/cms/src/templates/_layouts/cp.twig:3';

        expect($result['errors'])->toBe([])
            ->and($result['path'])->toBe([$location, $location])
            ->and($result['options'][0]['file'])->toBe('cp.twig:3');
    });

    it('links to the Your editor link tab when no editor is set', function() use ($open, $state) {
        $page = $open(traceTestVendorThrown(), 'none');
        $result = pageScriptsTestEval($page, $state);

        expect($result['actions'])->toBe([
            ['A', 'Choose your editor in Settings', null, null, null],
            ['BUTTON', '', 'clipboard', 'Copy path', 'Copy path'],
        ])
            ->and(pageScriptsTestEval($page, 'document.querySelector(".hc-trace-viewer-actions a").getAttribute("href")'))->toBe('/admin/hiccup/settings#hc-settings-editor');
    });

    it('offers no editor link and no Choose link when the page gives no settings URL', function() use ($state, $translate) {
        $inbox = Hiccup::getInstance()->getInbox();
        $html = Craft::$app->getView()->renderTemplate('hiccup/_error/trace', [
            'frameGroups' => $inbox->groupFrames($inbox->getFrames(traceTestVendorThrown())),
            'forOccurrence' => true,
            'occurredAt' => null,
        ], View::TEMPLATE_MODE_CP);
        $page = pageScriptsTestOpen($this->browser, pageScriptsTestDocument($html, [
            $translate . 'window.Hiccup = { editorConfig: { preference: null, source: null } };',
            pageScriptsTestScript('editor.js'),
            pageScriptsTestScript('trace.js'),
        ]));

        expect(pageScriptsTestEval($page, $state)['actions'])->toBe([
            ['BUTTON', '', 'clipboard', 'Copy path', 'Copy path'],
        ]);
    });

    it('names the editor in Open for each kind, and says editor for a custom link', function(string $kind, array $preference, string $expected) use ($state, $translate) {
        $inbox = Hiccup::getInstance()->getInbox();
        $html = Craft::$app->getView()->renderTemplate('hiccup/_error/trace', [
            'frameGroups' => $inbox->groupFrames($inbox->getFrames(traceTestVendorThrown())),
            'forOccurrence' => true,
            'occurredAt' => null,
        ], View::TEMPLATE_MODE_CP);
        $page = pageScriptsTestOpen($this->browser, pageScriptsTestDocument($html, [
            $translate . 'window.Hiccup = { editorConfig: { preference: ' . Json::encode(array_merge(['kind' => $kind, 'template' => '', 'from' => '', 'to' => '', 'project' => '', 'distro' => ''], $preference)) . ', source: "user" } };',
            pageScriptsTestScript('editor.js'),
            pageScriptsTestScript('trace.js'),
        ]));

        expect(pageScriptsTestEval($page, $state)['actions'][0])->toBe(['A', $expected, null, null, null]);
    })->with([
        ['phpstorm-toolbox', ['project' => 'site'], 'Open in PhpStorm'],
        ['vscode', [], 'Open in VS Code'],
        ['vscode-wsl', ['distro' => 'Ubuntu'], 'Open in VS Code'],
        ['cursor', [], 'Open in Cursor'],
        ['custom', ['template' => 'myeditor://open?file={file}&line={line}'], 'Open in editor'],
    ]);

    it('drops Open for a file that is not on this server, keeps Copy, and says why it may be gone', function() use ($open, $state) {
        $page = $open(traceTestVendorThrown(), 'phpstorm');
        pageScriptsTestEval($page, 'document.querySelector("[data-hc-index=\"3\"]").click()');
        $result = pageScriptsTestEval($page, $state);

        expect($result['actions'])->toBe([
            ['BUTTON', '', 'clipboard', 'Copy path', 'Copy path'],
        ])
            ->and($result['empty'])->toBe('plugins/craft-hiccup/src/Gone.php is not on this server. It may have been removed or renamed since, or the error came from another server.')
            ->and($result['note'])->toBeNull();
    });

    it('drops Open and the Choose link for a file whose code cannot be read', function(string $kind) use ($open, $state) {
        $result = pageScriptsTestEval($open(occurrencesTestError(['file' => '/etc/hostname', 'line' => 1, 'lastFrames' => Json::encode([])]), $kind), $state);

        expect($result['actions'])->toBe([
            ['BUTTON', '', 'clipboard', 'Copy path', 'Copy path'],
        ])
            ->and($result['empty'])->toBe('No code is shown for this frame. Code is read only from PHP files and templates inside the project.');
    })->with(['phpstorm', 'none']);

    it('keeps every syntax colour and line number at 4.5:1 or more on the code background and on the implicated line', function() {
        $kinds = ['keyword', 'tag', 'string', 'variable', 'comment', 'function'];
        $text = '<span class="hc-code-text">' . implode(' ', array_map(fn(string $kind) => '<span class="hc-hl-' . $kind . '">x</span>', $kinds)) . '</span>';
        $html = pageScriptsTestCpStyles() . '<pre class="hc-code"><code>'
            . '<span class="hc-code-line"><span class="hc-code-lineno">1</span>' . $text . '</span>'
            . '<span class="hc-code-line hc-code-line--current"><span class="hc-code-lineno">2</span>' . $text . '</span>'
            . '</code></pre><p class="hc-code-warning">Changed</p>';
        $ratios = '(function() {'
            . ' function rgb(value) { return value.match(/[\d.]+/g).slice(0, 3).map(Number); }'
            . ' function lum(c) { c = c.map(function(v) { v /= 255; return v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4); }); return 0.2126 * c[0] + 0.7152 * c[1] + 0.0722 * c[2]; }'
            . ' function ratio(a, b) { var x = lum(rgb(a)), y = lum(rgb(b)); return Math.round((Math.max(x, y) + 0.05) / (Math.min(x, y) + 0.05) * 100) / 100; }'
            . ' var pre = getComputedStyle(document.querySelector(".hc-code")).backgroundColor;'
            . ' var result = {};'
            . ' document.querySelectorAll(".hc-code-line").forEach(function(line, index) {'
            . '   var bg = getComputedStyle(line).backgroundColor; if (/rgba\(.*, 0\)$/.test(bg)) { bg = pre; }'
            . '   line.querySelectorAll(".hc-code-lineno, [class^=\"hc-hl-\"]").forEach(function(span) { result[(index ? "current " : "") + span.className] = ratio(getComputedStyle(span).color, bg); });'
            . '   if (index) { var edge = getComputedStyle(line); result.edge = [edge.borderInlineStartWidth, edge.borderInlineStartStyle]; }'
            . ' });'
            . ' result.warning = ratio(getComputedStyle(document.querySelector(".hc-code-warning")).color, "rgb(255, 255, 255)");'
            . ' return result; })()';

        $result = pageScriptsTestEval(pageScriptsTestOpen($this->browser, pageScriptsTestDocument($html, [])), $ratios);
        $edge = $result['edge'];
        unset($result['edge']);

        expect($result)->toHaveCount(15)
            ->and(min($result))->toBeGreaterThanOrEqual(4.5)
            ->and($edge)->toBe(['3px', 'solid']);
    });

    it('shows the changed-after warning on its own line under the note', function() use ($open, $state) {
        $relative = traceTestFixture("<?php\n\n// line three\n");
        $absolute = CRAFT_BASE_PATH . '/' . $relative;
        touch($absolute, time() + 3 * 86400 + 600);

        try {
            $id = occurrencesTestError(['file' => $relative, 'line' => 3, 'lastFrames' => Json::encode([])]);
            $inbox = Hiccup::getInstance()->getInbox();
            $frames = $inbox->getFrames($id);
            $frames[0]['changedAfter'] = '3 days';
            $html = Craft::$app->getView()->renderTemplate('hiccup/_error/trace', ['frameGroups' => $inbox->groupFrames($frames), 'forOccurrence' => true, 'occurredAt' => null], View::TEMPLATE_MODE_CP);
            $result = pageScriptsTestEval(pageScriptsTestOpen($this->browser, pageScriptsTestDocument($html, [pageScriptsTestScript('editor.js'), pageScriptsTestScript('trace.js')])), $state);
        } finally {
            unlink($absolute);
        }

        expect($result['note'])->toBe('The current file on this server, not a copy from when the error happened.')
            ->and($result['warning'])->toBe('This file’s modification time is 3 days after the recorded occurrence. The displayed source may differ from the code that ran.');
    });
});

it('ships the editor link and occurrence scripts after the trace script, then the inbox script', function() {
    expect((new HiccupAsset())->js)->toBe(['js/editor.js', 'js/trace.js', 'js/occurrence.js', 'js/inbox.js']);
});
