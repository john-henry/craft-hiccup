<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

use Carbon\CarbonImmutable;
use craft\db\Query;
use craft\elements\User;
use craft\enums\CmsEdition;
use craft\events\ExceptionEvent;
use craft\helpers\Db;
use craft\helpers\Json;
use craft\helpers\StringHelper;
use craft\services\UserPermissions;
use craft\web\ErrorHandler as WebErrorHandler;
use johnhenry\hiccup\controllers\ErrorsController;
use johnhenry\hiccup\Hiccup;
use johnhenry\hiccup\models\SettingsModel;
use johnhenry\hiccup\records\ErrorRecord;
use johnhenry\hiccup\records\OccurrenceRecord;
use johnhenry\hiccupcore\Source;
use johnhenry\hiccupcore\Status;
use markhuot\craftpest\factories\User as UserFactory;
use yii\base\Event;
use yii\caching\ArrayCache;

// Each exception is constructed on its own line, because the fingerprint is
// the class, file and line: two tests sharing a line would share an error.

beforeEach(function() {
    $cache = Craft::$app->getCache();
    expect($cache)->toBeInstanceOf(ArrayCache::class);
    $cache->flush();

    Hiccup::getInstance()->getRecorder()->getStore()->db = Craft::$app->getDb();

    $request = Craft::$app->getRequest();
    $this->originalCp = $request->getIsCpRequest();
    $this->originalAction = $request->getIsActionRequest();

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
    $request = Craft::$app->getRequest();
    $request->setIsCpRequest($this->originalCp);
    $request->setIsActionRequest($this->originalAction);

    Craft::$app->set('userPermissions', $this->originalPermissions);
    Craft::$app->edition = $this->originalEdition;
    Hiccup::getInstance()->getRecorder()->getStore()->db = null;
});

/**
 * Makes the current request a site, control panel or action request.
 *
 * @param bool $cp Whether it is a control panel request.
 * @param bool $action Whether it is an action request.
 * @return void
 */
function cpErrorsTestRequest(bool $cp, bool $action = false): void
{
    $request = Craft::$app->getRequest();
    $request->setIsCpRequest($cp);
    $request->setIsActionRequest($action);
}

/**
 * Fires the web error handler's before-handle event for an exception.
 *
 * @param Throwable $e The exception.
 * @return void
 */
function cpErrorsTestWeb(Throwable $e): void
{
    Event::trigger(WebErrorHandler::class, WebErrorHandler::EVENT_BEFORE_HANDLE_EXCEPTION, new ExceptionEvent([
        'exception' => $e,
    ]));
}

/**
 * Returns the error row stored for a message, or null.
 *
 * @param string $message The exception message.
 * @return array<string, mixed>|null
 */
function cpErrorsTestRow(string $message): ?array
{
    $row = (new Query())->from(ErrorRecord::tableName())->where(['message' => $message])->one();

    return is_array($row) ? $row : null;
}

/**
 * Returns an error's site and control panel counters.
 *
 * @param int $id The error id.
 * @return array{site: int, cp: int}
 */
function cpErrorsTestCounters(int $id): array
{
    $row = (new Query())->select(['siteCount', 'cpCount'])->from(ErrorRecord::tableName())->where(['id' => $id])->one();

    return ['site' => (int)$row['siteCount'], 'cp' => (int)$row['cpCount']];
}

/**
 * Inserts an error row with the given counters.
 *
 * @param int $site The site counter.
 * @param int $cp The control panel counter.
 * @param array<string, mixed> $attributes Column overrides.
 * @return int The error id.
 */
function cpErrorsTestError(int $site, int $cp, array $attributes = []): int
{
    $now = CarbonImmutable::now('UTC');

    Db::insert(ErrorRecord::tableName(), array_merge([
        'fingerprint' => sha1(StringHelper::randomString(20)),
        'class' => 'App\\Where' . StringHelper::randomString(6) . 'Exception',
        'message' => 'The where test failed',
        'file' => 'plugins/craft-hiccup/tests/Integration/CpErrorsTest.php',
        'line' => 20,
        'source' => 'web',
        'statusCode' => 500,
        'environment' => 'production',
        'status' => Status::UNRESOLVED,
        'count' => max(1, $site + $cp),
        'userCount' => 0,
        'anonymousCount' => max(1, $site + $cp),
        'siteCount' => $site,
        'cpCount' => $cp,
        'firstSeen' => Db::prepareDateForDb($now->subDays(3)),
        'lastSeen' => Db::prepareDateForDb($now),
        'dateCreated' => Db::prepareDateForDb($now),
        'dateUpdated' => Db::prepareDateForDb($now),
        'uid' => StringHelper::UUID(),
    ], $attributes));

    return (int)Craft::$app->getDb()->getLastInsertID(ErrorRecord::tableName());
}

/**
 * Inserts a stored occurrence for an error with a request type in its context.
 *
 * @param int $errorId The error id.
 * @param string|null $requestType The context's request type, or null for no context.
 * @param string|null $url The occurrence URL.
 * @return void
 */
function cpErrorsTestOccurrence(int $errorId, ?string $requestType, ?string $url = 'https://site.test/page'): void
{
    Db::insert(OccurrenceRecord::tableName(), [
        'errorId' => $errorId,
        'occurredAt' => Db::prepareDateForDb(CarbonImmutable::now('UTC')),
        'source' => in_array($requestType, ['console', 'queue', 'log'], true) ? $requestType : 'web',
        'message' => 'The where test failed',
        'url' => $url,
        'statusCode' => 500,
        'userId' => null,
        'frames' => '[]',
        'context' => $requestType === null ? null : Json::encode(['requestType' => $requestType]),
    ]);
}

/**
 * Saves a throwaway user who may view and manage the inbox and returns it.
 *
 * @return User
 */
function cpErrorsTestViewer(): User
{
    $user = new User();
    $user->username = 'where-' . StringHelper::randomString(10);
    $user->email = $user->username . '@example.test';
    expect(Craft::$app->getElements()->saveElement($user))->toBeTrue();
    test()->grants[$user->id] = ['accessCp', 'accessPlugin-hiccup', ErrorsController::PERMISSION_VIEW, ErrorsController::PERMISSION_MANAGE];

    return $user;
}

describe('The record control panel errors setting', function() {
    it('is on by default', function() {
        expect((new SettingsModel())->recordCpErrors)->toBeTrue();
    });

    it('skips a control panel request when off and still records a site one', function() {
        Hiccup::getInstance()->getSettings()->recordCpErrors = false;

        cpErrorsTestRequest(true);
        cpErrorsTestWeb(new RuntimeException('Where test: cp while off'));

        cpErrorsTestRequest(true, true);
        cpErrorsTestWeb(new RuntimeException('Where test: cp action while off'));

        cpErrorsTestRequest(false);
        cpErrorsTestWeb(new RuntimeException('Where test: site while off'));

        cpErrorsTestRequest(false, true);
        cpErrorsTestWeb(new RuntimeException('Where test: site action while off'));

        expect(cpErrorsTestRow('Where test: cp while off'))->toBeNull()
            ->and(cpErrorsTestRow('Where test: cp action while off'))->toBeNull()
            ->and((int)(new Query())->from(OccurrenceRecord::tableName())->where(['like', 'message', 'Where test: cp'])->count())->toBe(0)
            ->and(cpErrorsTestRow('Where test: site while off'))->toBeArray()
            ->and(cpErrorsTestRow('Where test: site action while off'))->toBeArray();
    });

    it('records a control panel request when on', function() {
        cpErrorsTestRequest(true);
        cpErrorsTestWeb(new RuntimeException('Where test: cp while on'));

        expect(cpErrorsTestRow('Where test: cp while on'))->toBeArray();
    });

    it('records nothing from report() in a control panel request when off', function() {
        Hiccup::getInstance()->getSettings()->recordCpErrors = false;
        cpErrorsTestRequest(true, true);

        expect(Hiccup::getInstance()->report(new RuntimeException('Where test: reported from cp')))->toBeNull()
            ->and(cpErrorsTestRow('Where test: reported from cp'))->toBeNull();
    });

    it('still records report() in a site request when off', function() {
        Hiccup::getInstance()->getSettings()->recordCpErrors = false;
        cpErrorsTestRequest(false);

        expect(Hiccup::getInstance()->report(new RuntimeException('Where test: reported from site')))->toBeInt()
            ->and(cpErrorsTestRow('Where test: reported from site'))->toBeArray();
    });

    it('is saved from the settings screen', function() {
        Craft::$app->getProjectConfig()->writeYamlAutomatically = false;
        Craft::$app->getConfig()->getGeneral()->allowAdminChanges = true;
        Craft::$app->getProjectConfig()->readOnly = false;
        $this->actingAs(UserFactory::factory()->admin(true)->create());

        $this->get('admin/hiccup/settings')
            ->assertOk()
            ->assertSee('Record control panel errors')
            ->assertSee('settings[recordCpErrors]');

        $this->post('actions/hiccup/settings/save', [
            'settings' => ['recordCpErrors' => ''],
            'redirect' => Craft::$app->getSecurity()->hashData('hiccup/settings'),
        ])->assertRedirect();

        expect(Craft::$app->getProjectConfig()->get('plugins.hiccup.settings.recordCpErrors'))->toBeFalse();
    });
});

describe('Counting where an error happens', function() {
    it('counts site and front-end action requests as front end, and control panel requests as control panel', function() {
        $recorder = Hiccup::getInstance()->getRecorder();
        $e = new RuntimeException('Where test: counted');

        cpErrorsTestRequest(false);
        $id = $recorder->capture($e, Source::WEB, 'https://site.test/a', 500);
        cpErrorsTestRequest(false, true);
        $recorder->capture($e, Source::WEB, 'https://site.test/actions/a', 500);
        cpErrorsTestRequest(true);
        $recorder->capture($e, Source::WEB, 'https://site.test/admin/a', 500);
        cpErrorsTestRequest(true, true);
        $recorder->capture($e, Source::WEB, 'https://site.test/admin/actions/a', 500);
        $recorder->capture($e, Source::WEB, 'https://site.test/admin/actions/b', 500);

        expect($id)->toBeInt()
            ->and(cpErrorsTestCounters($id))->toBe(['site' => 2, 'cp' => 3]);
    });

    it('counts console, queue and log errors as neither', function() {
        $recorder = Hiccup::getInstance()->getRecorder();
        cpErrorsTestRequest(true);

        $console = $recorder->capture(new RuntimeException('Where test: console'), Source::CONSOLE);
        $queue = $recorder->capture(new RuntimeException('Where test: queue'), Source::QUEUE);
        $log = $recorder->captureLog('where-test', 'Where test: log');

        expect(cpErrorsTestCounters($console))->toBe(['site' => 0, 'cp' => 0])
            ->and(cpErrorsTestCounters($queue))->toBe(['site' => 0, 'cp' => 0])
            ->and(cpErrorsTestCounters($log))->toBe(['site' => 0, 'cp' => 0]);
    });
});

describe('The where filter', function() {
    it('lists front end or control panel errors, and counts both', function() {
        $site = cpErrorsTestError(2, 0);
        $cp = cpErrorsTestError(0, 3);
        $both = cpErrorsTestError(1, 1);
        $console = cpErrorsTestError(0, 0, ['source' => 'console']);
        $inbox = Hiccup::getInstance()->getInbox();

        $ids = fn(?string $where) => array_map(
            fn(array $error) => (int)$error['id'],
            $inbox->getPage('all', '', 1, where: $where)['errors'],
        );

        expect($ids('site'))->toEqualCanonicalizing([$site, $both])
            ->and($ids('cp'))->toEqualCanonicalizing([$cp, $both])
            ->and($ids(null))->toEqualCanonicalizing([$site, $cp, $both, $console])
            ->and($inbox->getWhereFacets('all'))->toBe(['site' => 2, 'cp' => 2]);
    });

    it('keeps the filter in the select, the tabs and the pagination', function() {
        $this->actingAs(cpErrorsTestViewer());
        cpErrorsTestError(0, 1, ['class' => 'App\\OnlyCpException']);
        cpErrorsTestError(1, 0, ['class' => 'App\\OnlySiteException']);

        for ($i = 0; $i < 25; $i++) {
            cpErrorsTestError(0, 1);
        }

        $html = $this->get('admin/hiccup/all?where=cp')->assertOk()->content;

        expect($html)->toContain('Where')
            ->and($html)->toContain('Anywhere (27)')
            ->and($html)->toContain('Front end (1)')
            ->and($html)->toContain('Control panel (26)')
            ->and($html)->not->toContain('OnlySiteException')
            ->and($html)->toMatch('/<option value="cp" selected>/')
            ->and($html)->toMatch('#hiccup/unresolved\?where=cp#')
            ->and($html)->toMatch('#hiccup/all\?where=cp(&amp;|&)page=2#')
            ->and($html)->toMatch('/name="where" value="cp"/');
    });

    it('ignores an unknown value', function() {
        $this->actingAs(cpErrorsTestViewer());
        cpErrorsTestError(1, 0, ['class' => 'App\\UnknownWhereSiteException']);

        $this->get('admin/hiccup/all?where=nowhere')
            ->assertOk()
            ->assertSee('UnknownWhereSiteException');
    });

    it('limits select-all bulk actions to the filtered errors', function() {
        $this->actingAs(cpErrorsTestViewer());
        $site = cpErrorsTestError(1, 0);
        $cp = cpErrorsTestError(0, 1);
        $inbox = Hiccup::getInstance()->getInbox();

        $this->postJson('actions/hiccup/errors/bulk', ['bulkAction' => 'resolve', 'all' => 1, 'tab' => 'all', 'where' => 'cp'])
            ->assertOk()
            ->assertJson(['success' => true, 'changed' => 1]);

        expect($inbox->getError($cp)['status'])->toBe(Status::RESOLVED)
            ->and($inbox->getError($site)['status'])->toBe(Status::UNRESOLVED);
    });
});
