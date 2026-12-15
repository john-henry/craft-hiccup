<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

use Carbon\CarbonImmutable;
use craft\db\Query;
use craft\elements\User;
use craft\enums\CmsEdition;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use craft\services\UserPermissions;
use johnhenry\hiccup\controllers\ErrorsController;
use johnhenry\hiccup\Hiccup;
use johnhenry\hiccup\records\ActivityRecord;
use johnhenry\hiccup\records\ErrorRecord;
use johnhenry\hiccup\services\Alerts;
use johnhenry\hiccupcore\Status;
use yii\web\BadRequestHttpException;
use yii\web\MethodNotAllowedHttpException;
use yii\web\NotFoundHttpException;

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
 * Saves a non-admin user holding the given permissions.
 *
 * @param ArrayObject<int, string[]> $grants The stand-in permission store.
 * @param string[] $permissions The permission names.
 * @return User The saved user.
 */
function emailActionsTestUser(ArrayObject $grants, array $permissions): User
{
    $user = new User();
    $user->username = 'email-actions-' . StringHelper::randomString(10);
    $user->email = $user->username . '@example.test';

    expect(Craft::$app->getElements()->saveElement($user))->toBeTrue();

    $grants[$user->id] = array_merge(['accessCp', 'accessPlugin-hiccup'], $permissions);

    return $user;
}

/**
 * Inserts an error row and returns its id.
 *
 * @param array<string, mixed> $attributes Column overrides.
 * @return int The new error id.
 */
function emailActionsTestError(array $attributes = []): int
{
    $now = Db::prepareDateForDb(CarbonImmutable::now('UTC'));

    Db::insert(ErrorRecord::tableName(), array_merge([
        'fingerprint' => sha1(StringHelper::randomString(20)),
        'class' => 'App\\EmailActionsBoom',
        'message' => 'Email actions boom',
        'file' => 'modules/members/Foo.php',
        'line' => 12,
        'source' => 'web',
        'environment' => 'test',
        'status' => Status::UNRESOLVED,
        'count' => 1,
        'firstSeen' => $now,
        'lastSeen' => $now,
        'lastFrames' => '[]',
        'dateCreated' => $now,
        'dateUpdated' => $now,
        'uid' => StringHelper::UUID(),
    ], $attributes));

    return (int)Craft::$app->getDb()->getLastInsertID(ErrorRecord::tableName());
}

/**
 * Returns an error's stored status.
 *
 * @param int $id The error's ID.
 * @return string
 */
function emailActionsTestStatus(int $id): string
{
    return (string)Hiccup::getInstance()->getInbox()->getError($id)['status'];
}

/**
 * Acts as a user who may view and manage errors.
 *
 * @return void
 */
function emailActionsActAsManager(): void
{
    test()->actingAs(fn() => emailActionsTestUser(test()->grants, [
        ErrorsController::PERMISSION_VIEW,
        ErrorsController::PERMISSION_MANAGE,
    ]));
}

it('shows the resolve confirmation and changes nothing on GET', function() {
    $id = emailActionsTestError();
    emailActionsActAsManager();

    $this->get("admin/hiccup/errors/$id/confirm?do=resolve")
        ->assertOk()
        ->assertSee('App\\EmailActionsBoom')
        ->assertSee('modules/members/Foo.php')
        ->assertSee('Resolve this error?')
        ->assertSee('value="hiccup/errors/resolve"')
        ->assertSee('name="id" value="' . $id . '"');

    expect(emailActionsTestStatus($id))->toBe(Status::UNRESOLVED);
});

it('sets the confirmation straight in the content pane, with the question once as the page title', function() {
    $id = emailActionsTestError();
    emailActionsActAsManager();

    $html = $this->get("admin/hiccup/errors/$id/confirm?do=resolve")->assertOk()->content;
    $document = new DOMDocument();
    libxml_use_internal_errors(true);
    $document->loadHTML($html);
    libxml_clear_errors();
    $xpath = new DOMXPath($document);

    expect($xpath->query('//*[@id="content"]')->length)->toBe(1)
        ->and($xpath->query('//*[@id="content"]//*[contains(concat(" ", normalize-space(@class), " "), " pane ")]')->length)->toBe(0)
        ->and($xpath->query('//*[@id="content"]//h2')->length)->toBe(1)
        ->and($xpath->query('//h1[normalize-space() = "Resolve this error?"]')->length)->toBe(1)
        ->and($xpath->query('//*[@id="content"]//text()[contains(., "Resolve this error?")]')->length)->toBe(0);
});

it('shows the snooze confirmation and changes nothing on GET', function(int $hours, string $words) {
    $id = emailActionsTestError();
    emailActionsActAsManager();

    $this->get("admin/hiccup/errors/$id/confirm?do=snooze&hours=$hours")
        ->assertOk()
        ->assertSee("Snooze this error for $words?")
        ->assertSee('value="hiccup/errors/snooze"')
        ->assertSee('name="hours" value="' . $hours . '"');

    expect(emailActionsTestStatus($id))->toBe(Status::UNRESOLVED);
})->with([
    [24, '24 hours'],
    [168, '7 days'],
]);

it('applies the action through the existing triage POST and redirects to the error page', function() {
    $id = emailActionsTestError();
    emailActionsActAsManager();

    $this->post('actions/hiccup/errors/resolve', ['id' => $id, 'redirect' => Craft::$app->getSecurity()->hashData('hiccup/errors/' . $id)])
        ->assertRedirect();

    expect(emailActionsTestStatus($id))->toBe(Status::RESOLVED);
});

it('says so when the error is already in the requested state', function() {
    $resolved = emailActionsTestError(['status' => Status::RESOLVED]);
    $snoozed = emailActionsTestError([
        'status' => Status::SNOOZED,
        'snoozedUntil' => Db::prepareDateForDb(CarbonImmutable::now('UTC')->addHours(200)),
    ]);
    emailActionsActAsManager();

    $this->get("admin/hiccup/errors/$resolved/confirm?do=resolve")
        ->assertOk()
        ->assertSee('already resolved')
        ->assertDontSee('value="hiccup/errors/resolve"')
        ->assertSee("hiccup/errors/$resolved");

    $this->get("admin/hiccup/errors/$snoozed/confirm?do=snooze&hours=168")
        ->assertOk()
        ->assertSee('already snoozed')
        ->assertDontSee('value="hiccup/errors/snooze"');
});

it('offers a longer snooze to an error that is snoozed for less', function() {
    $id = emailActionsTestError([
        'status' => Status::SNOOZED,
        'snoozedUntil' => Db::prepareDateForDb(CarbonImmutable::now('UTC')->addHours(5)),
    ]);
    emailActionsActAsManager();

    $this->get("admin/hiccup/errors/$id/confirm?do=snooze&hours=168")
        ->assertOk()
        ->assertSee('value="hiccup/errors/snooze"')
        ->assertSee('name="hours" value="168"');
});

it('does not offer to snooze a resolved error', function() {
    $id = emailActionsTestError(['status' => Status::RESOLVED]);
    emailActionsActAsManager();

    $this->get("admin/hiccup/errors/$id/confirm?do=snooze&hours=24")
        ->assertOk()
        ->assertSee('cannot be snoozed')
        ->assertDontSee('value="hiccup/errors/snooze"')
        ->assertSee("hiccup/errors/$id");
});

it('snoozes through the form on the confirm page', function() {
    $id = emailActionsTestError();
    emailActionsActAsManager();

    $page = $this->get("admin/hiccup/errors/$id/confirm?do=snooze&hours=168")->assertOk();
    preg_match_all('~<input type="hidden" name="([^"]+)" value="([^"]*)"~', $page->response->content, $matches, PREG_SET_ORDER);
    $fields = [];

    foreach ($matches as $match) {
        $fields[$match[1]] = html_entity_decode($match[2]);
    }

    $action = $fields['action'];
    unset($fields['action']);

    $this->post('actions/' . $action, $fields)->assertRedirect();

    expect(emailActionsTestStatus($id))->toBe(Status::SNOOZED);
});

it('shows the error without a button to a user who cannot manage', function() {
    $id = emailActionsTestError();
    $this->actingAs(fn() => emailActionsTestUser($this->grants, [ErrorsController::PERMISSION_VIEW]));

    $this->get("admin/hiccup/errors/$id/confirm?do=resolve")
        ->assertOk()
        ->assertSee('App\\EmailActionsBoom')
        ->assertSee("permission to change this error")
        ->assertDontSee('value="hiccup/errors/resolve"')
        ->assertSee("hiccup/errors/$id");

    expect(emailActionsTestStatus($id))->toBe(Status::UNRESOLVED);
});

it('refuses a user without the view permission', function() {
    $id = emailActionsTestError();
    $this->actingAs(fn() => emailActionsTestUser($this->grants, []));

    expect(fn() => $this->get("admin/hiccup/errors/$id/confirm?do=resolve"))
        ->toThrow(yii\web\ForbiddenHttpException::class);
});

it('answers 400 for an unknown action or snooze length', function(string $query) {
    $id = emailActionsTestError();
    emailActionsActAsManager();

    expect(fn() => $this->get("admin/hiccup/errors/$id/confirm?$query"))
        ->toThrow(BadRequestHttpException::class);
})->with([
    'no action' => [''],
    'unknown action' => ['do=delete'],
    'snooze without hours' => ['do=snooze'],
    'snooze with odd hours' => ['do=snooze&hours=5'],
    'snooze with text hours' => ['do=snooze&hours=abc'],
    'array action' => ['do[]=resolve'],
]);

it('answers 404 for an unknown error', function() {
    emailActionsActAsManager();

    expect(fn() => $this->get('admin/hiccup/errors/999999/confirm?do=resolve'))
        ->toThrow(NotFoundHttpException::class);
});

/**
 * Returns an error's status, snooze end and activity count, which a scanned link must leave alone.
 *
 * @param int $id The error's ID.
 * @return array{status: string, snoozedUntil: mixed, activity: int}
 */
function emailActionsTestState(int $id): array
{
    $row = (new Query())->from(ErrorRecord::tableName())->where(['id' => $id])->one();

    return [
        'status' => (string)$row['status'],
        'snoozedUntil' => $row['snoozedUntil'],
        'activity' => (int)(new Query())->from(ActivityRecord::tableName())->where(['errorId' => $id])->count(),
    ];
}

it('changes nothing when a link scanner opens the alert links, signed out or signed in', function() {
    $id = emailActionsTestError();
    $row = (new Query())->from(ErrorRecord::tableName())->where(['id' => $id])->one();
    $html = (new ReflectionMethod(Alerts::class, '_compose'))->invoke(Hiccup::getInstance()->getAlerts(), $row)['html'];
    preg_match_all('~href="([^"]+)"~', $html, $matches);
    $links = array_map(fn(string $href) => html_entity_decode($href, ENT_QUOTES | ENT_HTML5), $matches[1]);
    $paths = [];

    foreach ($links as $link) {
        expect($link)->not->toContain('actions/')
            ->not->toContain('action=');

        if (str_contains($link, '/hiccup/errors/')) {
            $query = parse_url($link, PHP_URL_QUERY);
            $paths[] = ltrim((string)parse_url($link, PHP_URL_PATH), '/') . ($query !== null ? "?$query" : '');
        }
    }

    expect($paths)->toHaveCount(4);
    $before = emailActionsTestState($id);

    foreach ($paths as $path) {
        $response = $this->get($path);
        $response->assertRedirect();
        expect($response->response->getHeaders()->get('Location'))->toContain('login');
    }

    emailActionsActAsManager();

    foreach ($paths as $path) {
        $this->get($path)->assertOk();
    }

    expect(emailActionsTestState($id))->toBe($before);
});

it('refuses a GET to the actions the confirm form posts to, even from a user who may manage errors', function(string $action, string $query) {
    $id = emailActionsTestError();
    emailActionsActAsManager();
    $before = emailActionsTestState($id);

    expect(fn() => $this->get("actions/hiccup/errors/$action?id=$id$query"))
        ->toThrow(MethodNotAllowedHttpException::class)
        ->and(emailActionsTestState($id))->toBe($before);
})->with([
    'resolve' => ['resolve', ''],
    'snooze' => ['snooze', '&hours=24'],
]);

it('redirects a signed-out request to the login page', function() {
    $id = emailActionsTestError();

    $response = $this->get("admin/hiccup/errors/$id/confirm?do=resolve");

    $response->assertRedirect();
    expect($response->response->getHeaders()->get('Location'))->toContain('login')
        ->and(Craft::$app->getUser()->getReturnUrl())
        ->toContain("hiccup/errors/$id/confirm?do=resolve");
    expect(emailActionsTestStatus($id))->toBe(Status::UNRESOLVED);
});
