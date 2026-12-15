<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

use Carbon\CarbonImmutable;
use craft\elements\User;
use craft\helpers\Db;
use craft\helpers\Json;
use craft\helpers\StringHelper;
use craft\helpers\UrlHelper;
use craft\services\UserPermissions;
use johnhenry\hiccup\controllers\ErrorsController;
use johnhenry\hiccup\controllers\SettingsController;
use johnhenry\hiccup\Hiccup;
use johnhenry\hiccup\models\EditorPreference;
use johnhenry\hiccup\records\ErrorRecord;
use johnhenry\hiccup\services\EditorLinks;
use johnhenry\hiccupcore\Status;
use markhuot\craftpest\factories\User as UserFactory;
use yii\web\BadRequestHttpException;
use yii\web\ForbiddenHttpException;
use yii\web\MethodNotAllowedHttpException;

// ---------------------------------------------------------------------------
// Each user's editor link: the model's rules, the save endpoint, the error
// page handing it to the scripts, the settings screen's personal tab, and
// the site default from config/hiccup.php with its reset endpoint.
// ---------------------------------------------------------------------------

beforeEach(function() {
    Craft::$app->getProjectConfig()->writeYamlAutomatically = false;
    Craft::$app->getConfig()->getGeneral()->allowAdminChanges = true;
    Craft::$app->getProjectConfig()->readOnly = false;

    // Granting through Craft's own service drops any handle missing from its
    // registered tree, so the grants come from a stand-in instead.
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
    Craft::$app->getConfig()->getGeneral()->allowAdminChanges = true;
});

/**
 * Saves a non-admin user holding the given permissions.
 *
 * @param ArrayObject<int, string[]> $grants The stand-in permission store.
 * @param string[] $permissions The permission names.
 * @return User The saved user.
 */
function editorPreferenceTestUser(ArrayObject $grants, array $permissions): User
{
    $user = new User();
    $user->username = 'editor-test-' . StringHelper::randomString(10);
    $user->email = $user->username . '@example.test';

    expect(Craft::$app->getElements()->saveElement($user))->toBeTrue();

    $grants[$user->id] = array_merge(['accessCp', 'accessPlugin-hiccup'], $permissions);

    return $user;
}

/**
 * A user's stored editor link, read fresh from the database.
 *
 * @param int $userId The user ID.
 * @return mixed What is stored under the editor link key.
 */
function editorPreferenceTestStored(int $userId): mixed
{
    return Craft::$app->getUsers()->getUserPreferences($userId)[EditorPreference::USER_PREFERENCE_KEY] ?? null;
}

/**
 * Inserts an error row and returns its id.
 *
 * @return int The new error id.
 */
function editorPreferenceTestError(): int
{
    $now = Db::prepareDateForDb(CarbonImmutable::now('UTC'));

    Db::insert(ErrorRecord::tableName(), [
        'fingerprint' => sha1(StringHelper::randomString(20)),
        'class' => 'App\\EditorTestException',
        'message' => 'Editor test',
        'file' => 'modules/Foo.php',
        'line' => 12,
        'source' => 'web',
        'url' => 'https://shop.example.org/',
        'environment' => 'production',
        'status' => Status::UNRESOLVED,
        'count' => 1,
        'userCount' => 0,
        'firstSeen' => $now,
        'lastSeen' => $now,
        'dateCreated' => $now,
        'dateUpdated' => $now,
        'uid' => StringHelper::UUID(),
    ]);

    return (int)Craft::$app->getDb()->getLastInsertID(ErrorRecord::tableName());
}

/**
 * The settings screen's post body for an editor link, with optional shared settings.
 *
 * @param array<string, string> $editor The editor link fields.
 * @param array<string, string>|null $settings Shared settings to post too.
 * @return array<string, mixed> The post body.
 */
function editorPreferenceTestBody(array $editor, ?array $settings = null): array
{
    return array_filter([
        'editor' => $editor,
        'settings' => $settings,
        'redirect' => Craft::$app->getSecurity()->hashData('hiccup/settings'),
    ], fn($value) => $value !== null);
}

/**
 * Writes `config/hiccup.php` with an `editorLink` into the test's own config folder, and sets environment variables for it.
 *
 * @param object $test The running test, holding `tempConfigDir` and `envNames`.
 * @param mixed $editorLink What the file sets `editorLink` to.
 * @param array<string, string> $env Environment variables to set until the test ends.
 * @return void
 */
function editorPreferenceTestConfigure(object $test, mixed $editorLink, array $env = []): void
{
    file_put_contents($test->tempConfigDir . '/hiccup.php', "<?php\n\nreturn " . var_export(['editorLink' => $editorLink], true) . ";\n");

    foreach ($env as $name => $value) {
        $_SERVER[$name] = $value;
        $test->envNames = array_merge($test->envNames, [$name]);
    }
}

/**
 * Collects the plugin's warnings that reach the log from here on, until the test ends.
 *
 * @param object $test The running test, which keeps the log target so it can be removed.
 * @return ArrayObject<int, string> The warning messages, filled as the logger flushes.
 */
function editorPreferenceTestCollectWarnings(object $test): ArrayObject
{
    $messages = new ArrayObject();
    Craft::getLogger()->flush();
    $test->logTarget = new class($messages) extends yii\log\Target {
        /**
         * @param ArrayObject<int, string> $collected Where the messages go.
         */
        public function __construct(private ArrayObject $collected)
        {
            parent::__construct(['categories' => ['hiccup'], 'levels' => yii\log\Logger::LEVEL_WARNING, 'logVars' => [], 'exportInterval' => 1]);
        }

        /**
         * @inheritdoc
         */
        public function export(): void
        {
            foreach ($this->messages as $message) {
                $this->collected[] = (string)$message[0];
            }
        }
    };
    Craft::$app->getLog()->targets['editorDefaultTest'] = $test->logTarget;

    return $messages;
}

describe('The model', function() {
    it('accepts each choice with what it needs', function(array $values) {
        $preference = EditorPreference::fromValues($values);

        expect($preference->validate())->toBeTrue()
            ->and($preference->getErrors())->toBe([]);
    })->with([
        'none' => [['kind' => 'none']],
        'phpstorm' => [['kind' => 'phpstorm', 'from' => '/var/www/html', 'to' => 'C:\\Sites\\x']],
        'toolbox' => [['kind' => 'phpstorm-toolbox', 'project' => 'craft-5 boilerplate_1.0']],
        'vscode' => [['kind' => 'vscode', 'from' => '/var/www/html', 'to' => '\\\\wsl.localhost\\Ubuntu\\home\\you\\site']],
        'vscode wsl' => [['kind' => 'vscode-wsl', 'distro' => 'Ubuntu-24.04', 'from' => '/var/www/html', 'to' => '/home/you/site']],
        'vscode wsl without paths' => [['kind' => 'vscode-wsl', 'distro' => 'Ubuntu']],
        'cursor' => [['kind' => 'cursor']],
        'cursor wsl' => [['kind' => 'cursor-wsl', 'distro' => 'Debian', 'to' => '/home/you/site']],
        'custom' => [['kind' => 'custom', 'template' => 'myeditor://open?file={file}&line={line}']],
    ]);

    it('refuses what the dialog refuses, on the field it names', function(array $values, string $field, string $message) {
        $preference = EditorPreference::fromValues($values);

        expect($preference->validate())->toBeFalse()
            ->and($preference->getFirstError($field))->toBe($message);
    })->with([
        'unknown kind' => [['kind' => 'sublime'], 'kind', 'Kind is invalid.'],
        'web address' => [['kind' => 'custom', 'template' => 'https://example.com/?f={file}'], 'template', 'Enter a URL that starts with the editor’s scheme, such as myeditor://, and has {file} in it.'],
        'javascript' => [['kind' => 'custom', 'template' => 'javascript:alert(1)//{file}'], 'template', 'Enter a URL that starts with the editor’s scheme, such as myeditor://, and has {file} in it.'],
        'no file' => [['kind' => 'custom', 'template' => 'myeditor://open?line={line}'], 'template', 'Enter a URL that starts with the editor’s scheme, such as myeditor://, and has {file} in it.'],
        'empty template' => [['kind' => 'custom'], 'template', 'Enter a URL that starts with the editor’s scheme, such as myeditor://, and has {file} in it.'],
        'no project' => [['kind' => 'phpstorm-toolbox'], 'project', 'Enter the project’s name.'],
        'bad project' => [['kind' => 'phpstorm-toolbox', 'project' => 'my/site'], 'project', 'Use letters, digits, spaces, dots, dashes and underscores only.'],
        'no distro' => [['kind' => 'vscode-wsl'], 'distro', 'Enter the WSL distribution name.'],
        'bad distro' => [['kind' => 'cursor-wsl', 'distro' => 'Ubuntu 24'], 'distro', 'Use letters, digits, dots, dashes and underscores only.'],
        'windows path for wsl' => [['kind' => 'vscode-wsl', 'distro' => 'Ubuntu', 'to' => 'C:\\Sites\\x'], 'to', 'Use the path inside WSL, starting with /.'],
        'bytes that are not UTF-8' => [['kind' => 'vscode', 'from' => "/var/www/\xC3\x28"], 'from', 'Use text only: this has bytes that are not valid UTF-8.'],
    ]);

    it('refuses every blocked scheme in a custom URL, in any case', function(string $scheme) {
        $preference = EditorPreference::fromValues(['kind' => 'custom', 'template' => strtoupper($scheme) . '://open?file={file}']);

        expect($preference->validate())->toBeFalse()
            ->and($preference->hasErrors('template'))->toBeTrue();
    })->with(EditorPreference::BLOCKED_SCHEMES);

    it('caps paths at 500 characters and names at 100', function(string $field, int $length) {
        $values = ['kind' => 'custom', 'template' => 'myeditor://{file}', 'project' => '', 'distro' => ''];
        $values[$field] = $field === 'template' ? 'myeditor://{file}' . str_repeat('a', $length - 17) : str_repeat('a', $length);

        expect(EditorPreference::fromValues($values)->validate())->toBeTrue();

        $values[$field] .= 'a';
        $preference = EditorPreference::fromValues($values);

        expect($preference->validate())->toBeFalse()
            ->and($preference->hasErrors($field))->toBeTrue();
    })->with([
        ['template', 500],
        ['from', 500],
        ['to', 500],
        ['project', 100],
        ['distro', 100],
    ]);

    it('reads missing or invalid stored data as no editor, and an old one without project or distro as it was', function() {
        expect(EditorPreference::fromStored(null)->kind)->toBe('none')
            ->and(EditorPreference::fromStored('vscode')->kind)->toBe('none')
            ->and(EditorPreference::fromStored(['kind' => 'custom', 'template' => 'javascript:{file}'])->toArray())
            ->toBe((new EditorPreference())->toArray());

        $old = EditorPreference::fromStored(['kind' => 'vscode', 'template' => '', 'from' => '/var/www/html', 'to' => 'C:/Sites/x']);

        expect($old->toArray())->toBe([
            'kind' => 'vscode',
            'template' => '',
            'from' => '/var/www/html',
            'to' => 'C:/Sites/x',
            'project' => '',
            'distro' => '',
        ]);
    });
});

describe('The save endpoint', function() {
    it('saves the signed-in user’s editor link, and no one else’s', function() {
        $other = editorPreferenceTestUser($this->grants, [ErrorsController::PERMISSION_VIEW]);
        $viewer = editorPreferenceTestUser($this->grants, [ErrorsController::PERMISSION_VIEW]);
        $this->actingAs($viewer);

        $this->postJson('actions/hiccup/editor/save', [
            'userId' => $other->id,
            'editor' => ['kind' => 'vscode-wsl', 'distro' => 'Ubuntu', 'from' => '/var/www/html', 'to' => '/home/you/site'],
        ])
            ->assertOk()
            ->assertJson([
                'success' => true,
                'preference' => ['kind' => 'vscode-wsl', 'template' => '', 'from' => '/var/www/html', 'to' => '/home/you/site', 'project' => '', 'distro' => 'Ubuntu'],
            ]);

        expect(editorPreferenceTestStored($viewer->id))->toBe([
            'kind' => 'vscode-wsl',
            'template' => '',
            'from' => '/var/www/html',
            'to' => '/home/you/site',
            'project' => '',
            'distro' => 'Ubuntu',
        ])->and(editorPreferenceTestStored($other->id))->toBeNull();
    });

    it('keeps the user’s other preferences', function() {
        $viewer = editorPreferenceTestUser($this->grants, [ErrorsController::PERMISSION_VIEW]);
        Craft::$app->getUsers()->saveUserPreferences($viewer, ['language' => 'en-GB']);
        $this->actingAs($viewer);

        $this->postJson('actions/hiccup/editor/save', ['editor' => ['kind' => 'phpstorm']])->assertOk();

        expect(Craft::$app->getUsers()->getUserPreferences($viewer->id)['language'] ?? null)->toBe('en-GB');
    });

    it('answers 400 with the field errors and stores nothing for a bad value', function() {
        $viewer = editorPreferenceTestUser($this->grants, [ErrorsController::PERMISSION_VIEW]);
        $this->actingAs($viewer);

        $this->postJson('actions/hiccup/editor/save', ['editor' => ['kind' => 'custom', 'template' => 'javascript:alert(1)//{file}']])
            ->assertStatus(400)
            ->assertJson([
                'success' => false,
                'error' => 'Enter a URL that starts with the editor’s scheme, such as myeditor://, and has {file} in it.',
                'errors' => ['template' => 'Enter a URL that starts with the editor’s scheme, such as myeditor://, and has {file} in it.'],
            ]);

        expect(editorPreferenceTestStored($viewer->id))->toBeNull();
    });

    it('needs the view permission, not admin', function() {
        $this->actingAs(editorPreferenceTestUser($this->grants, []));

        expect(fn() => $this->postJson('actions/hiccup/editor/save', ['editor' => ['kind' => 'phpstorm']]))
            ->toThrow(ForbiddenHttpException::class);
    });

    it('needs a POST that accepts JSON', function() {
        $this->actingAs(editorPreferenceTestUser($this->grants, [ErrorsController::PERMISSION_VIEW]));

        expect(fn() => $this->http('get', 'actions/hiccup/editor/save')->addHeader('Accept', 'application/json')->send())
            ->toThrow(MethodNotAllowedHttpException::class)
            ->and(fn() => $this->post('actions/hiccup/editor/save', ['editor' => ['kind' => 'phpstorm']]))
            ->toThrow(BadRequestHttpException::class);
    });

    it('answers 400 to a field posted as an array', function() {
        $this->actingAs(editorPreferenceTestUser($this->grants, [ErrorsController::PERMISSION_VIEW]));

        expect(fn() => $this->postJson('actions/hiccup/editor/save', ['editor' => ['kind' => ['phpstorm']]]))
            ->toThrow(BadRequestHttpException::class);
    });

    it('saves while admin changes are disallowed', function() {
        Craft::$app->getConfig()->getGeneral()->allowAdminChanges = false;
        $viewer = editorPreferenceTestUser($this->grants, [ErrorsController::PERMISSION_VIEW]);
        $this->actingAs($viewer);

        $this->postJson('actions/hiccup/editor/save', ['editor' => ['kind' => 'phpstorm-toolbox', 'project' => 'site']])->assertOk();

        expect(editorPreferenceTestStored($viewer->id)['project'] ?? null)->toBe('site');
    });
});

describe('The error page', function() {
    it('hands the viewer’s editor link to the scripts, safe inside the script tag', function() {
        $id = editorPreferenceTestError();
        $viewer = editorPreferenceTestUser($this->grants, [ErrorsController::PERMISSION_VIEW]);
        Craft::$app->getUsers()->saveUserPreferences($viewer, [
            EditorPreference::USER_PREFERENCE_KEY => ['kind' => 'vscode', 'template' => '', 'from' => '/var/www/html', 'to' => '/x</script><b>', 'project' => '', 'distro' => ''],
        ]);
        $this->actingAs($viewer);

        $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;

        expect($html)->toContain('window.Hiccup.editorConfig = {"preference":{"kind":"vscode","template":"","from":"\/var\/www\/html","to":"\/x\u003C\/script\u003E\u003Cb\u003E","project":"","distro":""},"source":"user","saveAction":"hiccup\/editor\/save","settingsUrl":' . Json::encode(UrlHelper::cpUrl('hiccup/settings') . '#hc-settings-editor') . '};')
            ->and($html)->not->toContain('/x</script>');
    });

    it('hands over null when the account has no editor link, so one kept in the browser can move over', function() {
        $id = editorPreferenceTestError();
        $this->actingAs(editorPreferenceTestUser($this->grants, [ErrorsController::PERMISSION_VIEW]));

        expect($this->get('admin/hiccup/errors/' . $id)->assertOk()->content)
            ->toContain('window.Hiccup.editorConfig = {"preference":null,"source":null,"saveAction":"hiccup\/editor\/save","settingsUrl":' . Json::encode(UrlHelper::cpUrl('hiccup/settings') . '#hc-settings-editor') . '};');
    });
});

describe('The settings screen', function() {
    it('puts Settings in the nav for anyone who may view the inbox', function() {
        $this->actingAs(editorPreferenceTestUser($this->grants, [ErrorsController::PERMISSION_VIEW]));

        expect(array_keys(Hiccup::getInstance()->getCpNavItem()['subnav'] ?? []))->toBe(['inbox', 'settings']);
    });

    it('shows a non-admin only their editor link, filled in from their account', function() {
        $viewer = editorPreferenceTestUser($this->grants, [ErrorsController::PERMISSION_VIEW]);
        Craft::$app->getUsers()->saveUserPreferences($viewer, [
            EditorPreference::USER_PREFERENCE_KEY => ['kind' => 'cursor-wsl', 'template' => '', 'from' => '/var/www/html', 'to' => '/home/me/site', 'project' => '', 'distro' => 'Debian'],
        ]);
        $this->actingAs($viewer);

        $html = $this->get('admin/hiccup/settings')
            ->assertOk()
            ->assertSee('Your editor link')
            ->assertSee('hiccup/settings/save')
            ->assertDontSee('settings[retentionDays]')
            ->assertDontSee('settings[pluginName]')
            ->content;

        expect($html)->toMatch('/<option value="cursor-wsl" selected>/')
            ->and($html)->toMatch('/name="editor\[to\]"[^>]*value="\/home\/me\/site"|value="\/home\/me\/site"[^>]*name="editor\[to\]"/')
            ->and($html)->toMatch('/value="Debian"/')
            ->and($html)->toContain('id="hc-settings-editor"')
            ->and($html)->not->toContain('id="hc-settings-general"');
    });

    it('gives a non-admin’s single pane no tab panel role pointing at a tab that is not shown', function() {
        $this->actingAs(editorPreferenceTestUser($this->grants, [ErrorsController::PERMISSION_VIEW]));

        $html = $this->get('admin/hiccup/settings')->assertOk()->content;

        expect($html)->toMatch('/<div id="hc-settings-editor" data-hc-editor-fields/')
            ->and($html)->not->toContain('role="tabpanel"')
            ->and($html)->not->toContain('aria-labelledby="tab-hc-settings-editor"')
            ->and($html)->toMatch('/<div id="hc-settings-editor"[^>]*>\s*<h2>Your editor link<\/h2>/');
    });

    it('tells an admin the shared settings are locked, not saved, while admin changes are off', function(bool $withEditor, string $message) {
        Craft::$app->getConfig()->getGeneral()->allowAdminChanges = false;
        $admin = UserFactory::factory()->admin(true)->create();
        $this->actingAs($admin);
        Craft::$app->getSession()->getAllFlashes(true);

        $this->post('actions/hiccup/settings/save', $withEditor
            ? editorPreferenceTestBody(['kind' => 'cursor'], ['retentionDays' => '3'])
            : array_diff_key(editorPreferenceTestBody([], ['retentionDays' => '3']), ['editor' => true]))
            ->assertRedirect();

        $flashes = json_encode(Craft::$app->getSession()->getAllFlashes(), JSON_UNESCAPED_UNICODE);

        expect($flashes)->toContain($message)
            ->and($flashes)->not->toContain('Settings saved.')
            ->and(editorPreferenceTestStored($admin->id)['kind'] ?? null)->toBe($withEditor ? 'cursor' : null);
    })->with([
        'with an editor link' => [true, 'Your editor link was saved. The shared settings are locked while admin changes are off.'],
        'shared settings only' => [false, 'The shared settings are locked while admin changes are off.'],
    ]);

    it('refuses someone who may not view the inbox', function() {
        $this->actingAs(editorPreferenceTestUser($this->grants, []));

        expect(fn() => $this->get('admin/hiccup/settings'))->toThrow(ForbiddenHttpException::class);
    });

    it('saves a non-admin’s editor link and ignores any shared settings they post', function() {
        $before = (array)Craft::$app->getProjectConfig()->get('plugins.hiccup.settings');
        $viewer = editorPreferenceTestUser($this->grants, [ErrorsController::PERMISSION_VIEW]);
        $this->actingAs($viewer);

        $this->post('actions/hiccup/settings/save', editorPreferenceTestBody(
            ['kind' => 'phpstorm', 'from' => '/var/www/html', 'to' => 'C:\\Sites\\x'],
            ['retentionDays' => '7', 'pluginName' => 'Taken over'],
        ))->assertRedirect();

        expect((array)Craft::$app->getProjectConfig()->get('plugins.hiccup.settings'))->toBe($before)
            ->and(editorPreferenceTestStored($viewer->id)['to'] ?? null)->toBe('C:\\Sites\\x');
    });

    it('shows the errors on the personal tab and stores nothing', function() {
        $viewer = editorPreferenceTestUser($this->grants, [ErrorsController::PERMISSION_VIEW]);
        $this->actingAs($viewer);

        $html = $this->post('actions/hiccup/settings/save', editorPreferenceTestBody(['kind' => 'phpstorm-toolbox', 'project' => '']))
            ->assertOk()
            ->assertSee('Enter the project’s name.')
            ->content;

        expect($html)->toContain('id="hc-settings-editor"')
            ->and(editorPreferenceTestStored($viewer->id))->toBeNull();
    });

    it('gives an admin every shared tab and the personal tab last', function() {
        $this->actingAs(UserFactory::factory()->admin(true)->create());

        $html = $this->get('admin/hiccup/settings')->assertOk()->content;
        // Craft lists each tab twice: in the tab bar and in its overflow menu.
        preg_match_all('/href="#hc-settings-([a-z]+)"/', $html, $tabs);

        expect(array_values(array_unique($tabs[1])))->toBe([...array_keys(SettingsController::TAB_SETTINGS), SettingsController::PERSONAL_TAB]);
    });

    it('saves an admin’s shared settings and editor link with one Save', function() {
        $admin = UserFactory::factory()->admin(true)->create();
        $this->actingAs($admin);
        $settings = Hiccup::getInstance()->getSettings();
        $original = $settings->alertCooldownMinutes;

        try {
            $this->post('actions/hiccup/settings/save', editorPreferenceTestBody(
                ['kind' => 'vscode'],
                ['alertCooldownMinutes' => '45'],
            ))->assertRedirect();

            expect(Craft::$app->getProjectConfig()->get('plugins.hiccup.settings.alertCooldownMinutes'))->toBe(45)
                ->and(editorPreferenceTestStored($admin->id)['kind'] ?? null)->toBe('vscode');
        } finally {
            $settings->alertCooldownMinutes = $original;
        }
    });

    it('saves neither when the editor link is refused', function() {
        $admin = UserFactory::factory()->admin(true)->create();
        $this->actingAs($admin);
        $before = Craft::$app->getProjectConfig()->get('plugins.hiccup.settings.alertCooldownMinutes');

        $this->post('actions/hiccup/settings/save', editorPreferenceTestBody(
            ['kind' => 'vscode-wsl', 'distro' => ''],
            ['alertCooldownMinutes' => '46'],
        ))->assertOk()->assertSee('Enter the WSL distribution name.');

        expect(Craft::$app->getProjectConfig()->get('plugins.hiccup.settings.alertCooldownMinutes'))->toBe($before)
            ->and(editorPreferenceTestStored($admin->id))->toBeNull();
    });

    it('keeps the personal tab editable and saveable while admin changes are disallowed', function() {
        Craft::$app->getConfig()->getGeneral()->allowAdminChanges = false;
        $admin = UserFactory::factory()->admin(true)->create();
        $this->actingAs($admin);
        $before = (array)Craft::$app->getProjectConfig()->get('plugins.hiccup.settings');

        $html = $this->get('admin/hiccup/settings')->assertOk()->content;

        expect($html)->toMatch('/<select[^>]*name="editor\[kind\]"(?![^>]*disabled)[^>]*>/')
            ->and($html)->toMatch('/<input[^>]*name="settings\[retentionDays\]"[^>]*disabled/s');

        $this->post('actions/hiccup/settings/save', editorPreferenceTestBody(
            ['kind' => 'cursor'],
            ['retentionDays' => '3'],
        ))->assertRedirect();

        expect((array)Craft::$app->getProjectConfig()->get('plugins.hiccup.settings'))->toBe($before)
            ->and(editorPreferenceTestStored($admin->id)['kind'] ?? null)->toBe('cursor');
    });
});

describe('The site default', function() {
    beforeEach(function() {
        $this->configDir = Craft::$app->getConfig()->configDir;
        $this->tempConfigDir = sys_get_temp_dir() . '/hiccup-editor-config-' . bin2hex(random_bytes(4));
        mkdir($this->tempConfigDir);
        Craft::$app->getConfig()->configDir = $this->tempConfigDir;
        $this->envNames = [];
        $this->logTarget = null;
        // The service reads the default once and keeps it, and the plugin's services outlive a test.
        Hiccup::getInstance()->set('editorLinks', new EditorLinks());
    });

    afterEach(function() {
        Craft::$app->getConfig()->configDir = $this->configDir;
        Hiccup::getInstance()->set('editorLinks', new EditorLinks());

        if (is_file($this->tempConfigDir . '/hiccup.php')) {
            unlink($this->tempConfigDir . '/hiccup.php');
        }

        rmdir($this->tempConfigDir);

        foreach ($this->envNames as $name) {
            unset($_SERVER[$name]);
        }

        if ($this->logTarget !== null) {
            unset(Craft::$app->getLog()->targets['editorDefaultTest']);
        }
    });

    $default = ['kind' => 'phpstorm-toolbox', 'template' => '', 'from' => '', 'to' => '', 'project' => 'craft-5-boilerplate', 'distro' => ''];
    // Bound to the running test, so they can reach its config folder and log target.
    $configure = function(mixed $editorLink, array $env = []): void {
        editorPreferenceTestConfigure(test(), $editorLink, $env);
    };
    $collectWarnings = fn(): ArrayObject => editorPreferenceTestCollectWarnings(test());

    it('applies to someone with no link of their own, and theirs wins once they save one, even one set to no editor', function() use ($configure, $default) {
        $configure(['kind' => 'phpstorm-toolbox', 'project' => 'craft-5-boilerplate']);
        $viewer = editorPreferenceTestUser($this->grants, [ErrorsController::PERMISSION_VIEW]);
        $editorLinks = Hiccup::getInstance()->getEditorLinks();
        $resolved = fn() => [$editorLinks->getSource($viewer), $editorLinks->getEffectivePreference($viewer)->toArray()];

        $fromSite = $resolved();
        Craft::$app->getUsers()->saveUserPreferences($viewer, [EditorPreference::USER_PREFERENCE_KEY => ['kind' => 'cursor']]);
        $fromUser = $resolved();
        Craft::$app->getUsers()->saveUserPreferences($viewer, [EditorPreference::USER_PREFERENCE_KEY => ['kind' => 'none']]);
        $noneFromUser = $resolved();

        expect($fromSite)->toBe(['site', $default])
            ->and($fromUser[0])->toBe('user')
            ->and($fromUser[1]['kind'])->toBe('cursor')
            ->and($noneFromUser[0])->toBe('user')
            ->and($noneFromUser[1]['kind'])->toBe('none');
    });

    it('is none when the file sets no editorLink, or one with no editor', function(mixed $editorLink) use ($configure) {
        $configure($editorLink);
        $viewer = editorPreferenceTestUser($this->grants, [ErrorsController::PERMISSION_VIEW]);
        $editorLinks = Hiccup::getInstance()->getEditorLinks();

        expect($editorLinks->getSiteDefault())->toBeNull()
            ->and($editorLinks->getSource($viewer))->toBeNull()
            ->and($editorLinks->getEffectivePreference($viewer)->kind)->toBe('none');
    })->with([
        'null' => [null],
        'empty' => [[]],
        'none' => [['kind' => 'none']],
    ]);

    it('reads each value through parseEnv: a variable, plain text, and an unset variable as empty', function() use ($configure, $collectWarnings) {
        $warnings = $collectWarnings();
        $configure([
            'kind' => '$HC_TEST_EDITOR',
            'distro' => 'Ubuntu',
            'from' => '$HC_TEST_EDITOR_FROM',
            'to' => '$HC_TEST_EDITOR_PATH',
            'template' => '$HC_TEST_EDITOR_UNSET',
        ], ['HC_TEST_EDITOR' => 'vscode-wsl', 'HC_TEST_EDITOR_FROM' => '/var/www/html', 'HC_TEST_EDITOR_PATH' => '/home/you/site']);

        $siteDefault = Hiccup::getInstance()->getEditorLinks()->getSiteDefault();
        Craft::getLogger()->flush(true);

        expect($siteDefault?->toArray())->toBe([
            'kind' => 'vscode-wsl',
            'template' => '',
            'from' => '/var/www/html',
            'to' => '/home/you/site',
            'project' => '',
            'distro' => 'Ubuntu',
        ])->and($warnings->getArrayCopy())->toBe([]);
    });

    it('is none, quietly, when the editor variable is not set on this environment', function() use ($configure, $collectWarnings) {
        $warnings = $collectWarnings();
        $configure(['kind' => '$HC_TEST_EDITOR_NOT_SET', 'project' => 'site']);

        $siteDefault = Hiccup::getInstance()->getEditorLinks()->getSiteDefault();
        Craft::getLogger()->flush(true);

        expect($siteDefault)->toBeNull()
            ->and($warnings->getArrayCopy())->toBe([]);
    });

    it('ignores a default that breaks the rules, with one warning however often it is read, and shows viewers nothing', function(mixed $editorLink, string $warning) use ($configure, $collectWarnings) {
        $warnings = $collectWarnings();
        $configure($editorLink, ['HC_TEST_EDITOR' => 'phpstorm-toolbox']);
        $viewer = editorPreferenceTestUser($this->grants, [ErrorsController::PERMISSION_VIEW]);
        $id = editorPreferenceTestError();
        $editorLinks = Hiccup::getInstance()->getEditorLinks();
        $this->actingAs($viewer);

        $reads = [$editorLinks->getSiteDefault(), $editorLinks->getSiteDefault(), $editorLinks->getSource($viewer)];
        $page = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;
        $settings = $this->get('admin/hiccup/settings')->assertOk()->content;
        Craft::getLogger()->flush(true);

        expect($reads)->toBe([null, null, null])
            ->and($warnings->getArrayCopy())->toBe([$warning])
            ->and($page)->toContain('"preference":null,"source":null,')
            ->and($settings)->not->toContain('data-hc-editor-default')
            ->and($settings)->not->toContain('editorLink');
    })->with([
        'missing project' => [['kind' => '$HC_TEST_EDITOR'], 'The editorLink default in config/hiccup.php is ignored: project: Enter the project’s name.'],
        'blocked scheme' => [['kind' => 'custom', 'template' => 'javascript:alert(1)//{file}'], 'The editorLink default in config/hiccup.php is ignored: template: Enter a URL that starts with the editor’s scheme, such as myeditor://, and has {file} in it.'],
        'unknown kind' => [['kind' => 'sublime'], 'The editorLink default in config/hiccup.php is ignored: kind: Kind is invalid.'],
        'not an array' => ['phpstorm', 'The editorLink default in config/hiccup.php is ignored: it must be an array.'],
        'not UTF-8' => [['kind' => 'cursor', 'from' => "/var/www/\xC3\x28"], 'The editorLink default in config/hiccup.php is ignored: from: Use text only: this has bytes that are not valid UTF-8.'],
    ]);

    it('hands the error page the default, marked as the site’s, with resolved values and no variable names', function() use ($configure) {
        $configure(['kind' => '$HC_TEST_EDITOR', 'project' => '$HC_TEST_EDITOR_PROJECT'], ['HC_TEST_EDITOR' => 'phpstorm-toolbox', 'HC_TEST_EDITOR_PROJECT' => 'craft-5-boilerplate']);
        $id = editorPreferenceTestError();
        $this->actingAs(editorPreferenceTestUser($this->grants, [ErrorsController::PERMISSION_VIEW]));

        $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;

        expect($html)->toContain('window.Hiccup.editorConfig = {"preference":{"kind":"phpstorm-toolbox","template":"","from":"","to":"","project":"craft-5-boilerplate","distro":""},"source":"site",')
            ->and($html)->not->toContain('HC_TEST_EDITOR');
    });

    it('fills the tab with the default and says so to someone with no link of their own', function() use ($configure) {
        $configure(['kind' => '$HC_TEST_EDITOR', 'project' => '$HC_TEST_EDITOR_PROJECT'], ['HC_TEST_EDITOR' => 'phpstorm-toolbox', 'HC_TEST_EDITOR_PROJECT' => 'craft-5-boilerplate']);
        $this->actingAs(editorPreferenceTestUser($this->grants, [ErrorsController::PERMISSION_VIEW]));

        $html = $this->get('admin/hiccup/settings')->assertOk()->content;

        expect($html)->toMatch('/<option value="phpstorm-toolbox" selected>/')
            ->and($html)->toMatch('/name="editor\[project\]"[^>]*value="craft-5-boilerplate"|value="craft-5-boilerplate"[^>]*name="editor\[project\]"/')
            ->and($html)->toMatch('/<p class="notice has-icon" data-hc-editor-default>\s*<span class="icon" aria-hidden="true"><\/span>\s*<span class="visually-hidden">Note: <\/span>\s*<span>Using this site’s default from config\/hiccup.php. Save to use your own.<\/span>/')
            ->and($html)->not->toContain('Use the site default')
            ->and($html)->not->toContain('HC_TEST_EDITOR');
    });

    it('offers the site default to someone with their own link, and nothing when there is no default', function(bool $withDefault) use ($configure) {
        $configure($withDefault ? ['kind' => 'cursor'] : null);
        $viewer = editorPreferenceTestUser($this->grants, [ErrorsController::PERMISSION_VIEW]);
        Craft::$app->getUsers()->saveUserPreferences($viewer, [EditorPreference::USER_PREFERENCE_KEY => ['kind' => 'phpstorm']]);
        $this->actingAs($viewer);

        $html = $this->get('admin/hiccup/settings')->assertOk()->content;

        expect($html)->toMatch('/<option value="phpstorm" selected>/')
            ->and($html)->not->toContain('Using this site’s default');

        if ($withDefault) {
            expect($html)->toContain('<button type="button" class="btn formsubmit" data-action="hiccup/editor/reset">Use the site default</button>');
        } else {
            expect($html)->not->toContain('data-hc-editor-default');
        }
    })->with([
        'with a default' => [true],
        'without one' => [false],
    ]);

    it('saves the default as a non-admin’s own when they save the tab', function() use ($configure, $default) {
        $configure(['kind' => 'phpstorm-toolbox', 'project' => 'craft-5-boilerplate']);
        $viewer = editorPreferenceTestUser($this->grants, [ErrorsController::PERMISSION_VIEW]);
        $this->actingAs($viewer);

        $this->post('actions/hiccup/settings/save', editorPreferenceTestBody($default))->assertRedirect();

        expect(editorPreferenceTestStored($viewer->id))->toBe($default);
    });

    it('leaves an admin on the default when they save the shared tabs without touching it, says so, and saves a change', function() use ($configure, $default) {
        $configure(['kind' => 'phpstorm-toolbox', 'project' => 'craft-5-boilerplate']);
        $admin = UserFactory::factory()->admin(true)->create();
        $this->actingAs($admin);
        Craft::$app->getSession()->getAllFlashes(true);

        $this->post('actions/hiccup/settings/save', editorPreferenceTestBody($default, ['retentionDays' => '30']))->assertRedirect();
        $untouched = editorPreferenceTestStored($admin->id);
        $untouchedFlashes = json_encode(Craft::$app->getSession()->getAllFlashes(true), JSON_UNESCAPED_UNICODE);
        $this->post('actions/hiccup/settings/save', editorPreferenceTestBody(['project' => 'other'] + $default, ['retentionDays' => '30']))->assertRedirect();
        $changedFlashes = json_encode(Craft::$app->getSession()->getAllFlashes(true), JSON_UNESCAPED_UNICODE);

        expect($untouched)->toBeNull()
            ->and($untouchedFlashes)->toContain('Settings saved. Your editor link still follows this site’s default.')
            ->and(editorPreferenceTestStored($admin->id)['project'] ?? null)->toBe('other')
            ->and($changedFlashes)->toContain('Settings saved.')
            ->and($changedFlashes)->not->toContain('still follows');
    });

    it('stores nothing for an admin with no default and no link of their own who saves the shared tabs, so a default added later reaches them', function() use ($configure, $default) {
        $admin = UserFactory::factory()->admin(true)->create();
        $this->actingAs($admin);
        Craft::$app->getSession()->getAllFlashes(true);

        $this->post('actions/hiccup/settings/save', editorPreferenceTestBody((new EditorPreference())->toArray(), ['retentionDays' => '30']))->assertRedirect();
        $stored = editorPreferenceTestStored($admin->id);
        $flashes = json_encode(Craft::$app->getSession()->getAllFlashes(true), JSON_UNESCAPED_UNICODE);

        $configure(['kind' => 'phpstorm-toolbox', 'project' => 'craft-5-boilerplate']);
        Hiccup::getInstance()->set('editorLinks', new EditorLinks());
        $editorLinks = Hiccup::getInstance()->getEditorLinks();

        expect($stored)->toBeNull()
            ->and($flashes)->toContain('Settings saved.')
            ->and($flashes)->not->toContain('still follows')
            ->and($editorLinks->getSource($admin))->toBe('site')
            ->and($editorLinks->getEffectivePreference($admin)->toArray())->toBe($default);
    });

    it('tells an admin to change a field to use their own, since their tab saves with the shared settings', function() use ($configure) {
        $configure(['kind' => 'cursor']);
        $this->actingAs(UserFactory::factory()->admin(true)->create());

        $html = $this->get('admin/hiccup/settings')->assertOk()->content;

        expect($html)->toContain('<span>Using this site’s default from config/hiccup.php. Change a field and save to use your own.</span>')
            ->and($html)->not->toContain('Save to use your own.');
    });

    it('drops the default notice when a refused save brings back a link that is not the default', function() use ($configure) {
        $configure(['kind' => 'cursor']);
        $viewer = editorPreferenceTestUser($this->grants, [ErrorsController::PERMISSION_VIEW]);
        $this->actingAs($viewer);

        $html = $this->post('actions/hiccup/settings/save', editorPreferenceTestBody(['kind' => 'vscode-wsl', 'distro' => '']))
            ->assertOk()
            ->assertSee('Enter the WSL distribution name.')
            ->content;

        expect($html)->toMatch('/<option value="vscode-wsl" selected>/')
            ->and($html)->not->toContain('data-hc-editor-default')
            ->and(editorPreferenceTestStored($viewer->id))->toBeNull();
    });

    it('resets: removes the signed-in user’s own link, keeps their other preferences and touches no one else', function() use ($configure, $default) {
        $configure(['kind' => 'phpstorm-toolbox', 'project' => 'craft-5-boilerplate']);
        $other = editorPreferenceTestUser($this->grants, [ErrorsController::PERMISSION_VIEW]);
        $viewer = editorPreferenceTestUser($this->grants, [ErrorsController::PERMISSION_VIEW]);
        Craft::$app->getUsers()->saveUserPreferences($other, [EditorPreference::USER_PREFERENCE_KEY => ['kind' => 'cursor']]);
        Craft::$app->getUsers()->saveUserPreferences($viewer, [EditorPreference::USER_PREFERENCE_KEY => ['kind' => 'cursor'], 'language' => 'en-GB']);
        $this->actingAs($viewer);

        $this->postJson('actions/hiccup/editor/reset', ['userId' => $other->id])
            ->assertOk()
            ->assertJson(['success' => true, 'preference' => $default, 'source' => 'site']);

        expect(editorPreferenceTestStored($viewer->id))->toBeNull()
            ->and(Craft::$app->getUsers()->getUserPreferences($viewer->id)['language'] ?? null)->toBe('en-GB')
            ->and(editorPreferenceTestStored($other->id)['kind'] ?? null)->toBe('cursor');
    });

    it('resets: answers with no preference when there is no site default', function() {
        $viewer = editorPreferenceTestUser($this->grants, [ErrorsController::PERMISSION_VIEW]);
        Craft::$app->getUsers()->saveUserPreferences($viewer, [EditorPreference::USER_PREFERENCE_KEY => ['kind' => 'cursor']]);
        $this->actingAs($viewer);

        $this->postJson('actions/hiccup/editor/reset')
            ->assertOk()
            ->assertJson(['success' => true, 'preference' => null, 'source' => null]);

        expect(editorPreferenceTestStored($viewer->id))->toBeNull();
    });

    it('resets: redirects a form post with a notice', function() use ($configure) {
        $configure(['kind' => 'cursor']);
        $viewer = editorPreferenceTestUser($this->grants, [ErrorsController::PERMISSION_VIEW]);
        Craft::$app->getUsers()->saveUserPreferences($viewer, [EditorPreference::USER_PREFERENCE_KEY => ['kind' => 'phpstorm']]);
        $this->actingAs($viewer);
        Craft::$app->getSession()->getAllFlashes(true);

        $this->post('actions/hiccup/editor/reset', ['redirect' => Craft::$app->getSecurity()->hashData('hiccup/settings')])->assertRedirect();

        expect(json_encode(Craft::$app->getSession()->getAllFlashes(), JSON_UNESCAPED_UNICODE))->toContain('Now using this site’s default editor link.')
            ->and(editorPreferenceTestStored($viewer->id))->toBeNull();
    });

    it('resets: needs the view permission and a POST', function() {
        $this->actingAs(editorPreferenceTestUser($this->grants, []));

        expect(fn() => $this->postJson('actions/hiccup/editor/reset'))->toThrow(ForbiddenHttpException::class);

        $this->actingAs(editorPreferenceTestUser($this->grants, [ErrorsController::PERMISSION_VIEW]));

        expect(fn() => $this->http('get', 'actions/hiccup/editor/reset')->addHeader('Accept', 'application/json')->send())
            ->toThrow(MethodNotAllowedHttpException::class);
    });

    it('is not a setting: the settings screen does not count it as pinned', function() use ($configure) {
        $configure(['kind' => 'cursor']);

        expect(johnhenry\hiccup\models\SettingsModel::configuredKeys())->toBe([]);
    });
});
