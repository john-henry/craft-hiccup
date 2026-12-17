<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

use craft\helpers\UrlHelper;
use craft\mail\Mailer;
use craft\services\UserPermissions;
use GuzzleHttp\Psr7\Response;
use johnhenry\hiccup\controllers\SettingsController;
use johnhenry\hiccup\Hiccup;
use johnhenry\hiccup\models\SettingsModel;
use markhuot\craftpest\factories\User as UserFactory;
use yii\base\Event;
use yii\web\BadRequestHttpException;
use yii\web\ForbiddenHttpException;
use yii\web\MethodNotAllowedHttpException;

// Helper names carry a `settingsTest` prefix: Pest loads every test file into one
// process, so a bare helper name can collide with another file's.

/**
 * The settings as the project config holds them.
 *
 * @return array<string, mixed> The stored settings.
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */
function settingsTestStored(): array
{
    return (array)Craft::$app->getProjectConfig()->get('plugins.hiccup.settings');
}

/**
 * A complete, valid settings post, with overrides.
 *
 * @param array<string, mixed> $overrides Fields to replace.
 * @return array<string, mixed> The post body.
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */
function settingsTestBody(array $overrides = []): array
{
    return [
        'settings' => array_merge([
            'enabled' => '1',
            'captureConsole' => '1',
            'captureQueue' => '1',
            'recordUser403s' => '1',
            'recordCsrfFailures' => '',
            'retentionDays' => '90',
            'alertRecipients' => '',
            'alertCooldownMinutes' => '60',
            'maxPerErrorPerMinute' => '30',
            'maxPerMinute' => '300',
            'captureLogCategories' => '',
            'githubEnabled' => '',
            'githubRepository' => '',
            'githubToken' => '',
            'githubLabels' => 'bug, hiccup',
        ], $overrides),
        'redirect' => Craft::$app->getSecurity()->hashData('hiccup/settings'),
    ];
}

/**
 * Runs a callback with an `hiccup.php` config file in place.
 *
 * The file goes in a temporary config folder rather than the project's, so a
 * run that dies half way leaves the project's own `config/` untouched.
 *
 * @param array<string, mixed> $values What the file returns.
 * @param callable $callback What to run while it is in place.
 * @return void
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */
function settingsTestWithConfigFile(array $values, callable $callback): void
{
    $config = Craft::$app->getConfig();
    $originalDir = $config->configDir;
    $dir = sys_get_temp_dir() . '/hiccup-settings-config-' . bin2hex(random_bytes(4));
    mkdir($dir);
    file_put_contents($dir . '/hiccup.php', "<?php\n\nreturn " . var_export($values, true) . ";\n");
    $config->configDir = $dir;

    try {
        $callback();
    } finally {
        $config->configDir = $originalDir;
        unlink($dir . '/hiccup.php');
        rmdir($dir);
    }
}

beforeEach(function() {
    Craft::$app->getProjectConfig()->writeYamlAutomatically = false;
    Craft::$app->getConfig()->getGeneral()->allowAdminChanges = true;
    Craft::$app->getProjectConfig()->readOnly = false;

    $this->actingAs(UserFactory::factory()->admin(true)->create());
});

describe('Validation', function() {
    it('refuses a retention of zero days and stores nothing', function() {
        $before = settingsTestStored();

        $this->post('actions/hiccup/settings/save', settingsTestBody(['retentionDays' => '0']))
            ->assertOk()
            ->assertSee('Retention');

        expect(Hiccup::getInstance()->getSettings()->getErrors('retentionDays'))->not->toBeEmpty()
            ->and(settingsTestStored())->toBe($before);
    });

    it('refuses an erasure log kept for zero days, or past ten years, and stores nothing', function(string $days) {
        $before = settingsTestStored();

        $this->post('actions/hiccup/settings/save', settingsTestBody(['erasureLogDays' => $days]))
            ->assertOk()
            ->assertSee('Erasure log');

        expect(Hiccup::getInstance()->getSettings()->getErrors('erasureLogDays'))->not->toBeEmpty()
            ->and(settingsTestStored())->toBe($before);
    })->with(['0', '3651']);

    it('requires a repository and token once GitHub is on', function() {
        $this->post('actions/hiccup/settings/save', settingsTestBody(['githubEnabled' => '1']))->assertOk();

        $settings = Hiccup::getInstance()->getSettings();

        expect($settings->getErrors('githubRepository'))->not->toBeEmpty()
            ->and($settings->getErrors('githubToken'))->not->toBeEmpty();
    });
});

describe('Saving', function() {
    it('persists every field', function() {
        $this->post('actions/hiccup/settings/save', settingsTestBody([
            'enabled' => '',
            'captureConsole' => '',
            'captureQueue' => '',
            'recordUser403s' => '',
            'recordCsrfFailures' => '1',
            'retentionDays' => '30',
            'erasureLogDays' => '45',
            'alertRecipients' => 'dev@example.test, ops@example.test',
            'slackWebhookUrl' => '$HICCUP_SLACK_UNSET_HERE',
            'alertCooldownMinutes' => '15',
            'maxPerErrorPerMinute' => '5',
            'maxPerMinute' => '50',
            'captureLogCategories' => 'payments, mailer*',
            'githubEnabled' => '1',
            'githubRepository' => 'acme/site',
            'githubToken' => '$GITHUB_TOKEN',
            'githubLabels' => 'bug,  triage ,',
            'mcpEnabled' => '',
            'mcpIncludeRequestDetails' => '1',
        ]))->assertRedirect();

        $stored = settingsTestStored();

        expect($stored['enabled'])->toBeFalse()
            ->and($stored['captureConsole'])->toBeFalse()
            ->and($stored['captureQueue'])->toBeFalse()
            ->and($stored['recordUser403s'])->toBeFalse()
            ->and($stored['recordCsrfFailures'])->toBeTrue()
            ->and($stored['retentionDays'])->toBe(30)
            ->and($stored['erasureLogDays'])->toBe(45)
            ->and($stored['alertRecipients'])->toBe('dev@example.test, ops@example.test')
            ->and($stored['slackWebhookUrl'])->toBe('$HICCUP_SLACK_UNSET_HERE')
            ->and($stored['alertCooldownMinutes'])->toBe(15)
            ->and($stored['maxPerErrorPerMinute'])->toBe(5)
            ->and($stored['maxPerMinute'])->toBe(50)
            ->and($stored['captureLogCategories'])->toBe(['payments', 'mailer*'])
            ->and($stored['githubEnabled'])->toBeTrue()
            ->and($stored['githubRepository'])->toBe('acme/site')
            ->and($stored['githubToken'])->toBe('$GITHUB_TOKEN')
            ->and($stored['githubLabels'])->toBe('bug, triage')
            ->and($stored['mcpEnabled'])->toBeFalse()
            ->and($stored['mcpIncludeRequestDetails'])->toBeTrue();
    });

    it('leaves logs from other plugins alone by default', function() {
        expect((new SettingsModel())->captureAllPluginLogs)->toBeFalse();
    });

    it('round-trips the all-plugin log switch', function(string $logs, bool $logsStored) {
        $this->post('actions/hiccup/settings/save', settingsTestBody([
            'captureAllPluginLogs' => $logs,
        ]))->assertRedirect();

        expect(settingsTestStored()['captureAllPluginLogs'])->toBe($logsStored)
            ->and(Hiccup::getInstance()->getSettings()->captureAllPluginLogs)->toBe($logsStored);
    })->with([
        'logs on' => ['1', true],
        'logs off' => ['', false],
    ]);

    it('renders the all-plugin log switch as a lightswitch directly above the log categories', function() {
        $html = $this->get('admin/hiccup/settings')->assertOk()->content;
        $dom = new DOMDocument();
        @$dom->loadHTML($html);
        $xpath = new DOMXPath($dom);

        $logsLabel = trim((string)$xpath->query('//label[@for="captureAllPluginLogs"]')->item(0)?->textContent);
        $next = $xpath->query('//div[@id="captureAllPluginLogs-field"]/following-sibling::div[contains(@class, "field")][1]//*[@name="settings[captureLogCategories]"]');

        expect($logsLabel)->toBe('Logged errors from all plugins')
            ->and($xpath->query('//button[@id="captureAllPluginLogs"][contains(@class, "lightswitch")]')->length)->toBe(1)
            ->and($html)->toContain('Records error-level log messages from every installed plugin, whether it logs under its handle or a class name.')
            ->and($next->length)->toBe(1);
    });

    it('never touches the config-file-only ignored exceptions', function() {
        $settings = Hiccup::getInstance()->getSettings();
        $settings->ignoredExceptions = ['App\\Quiet'];

        $this->post('actions/hiccup/settings/save', settingsTestBody([
            'ignoredExceptions' => 'App\\Other',
        ]))->assertRedirect();

        expect(Hiccup::getInstance()->getSettings()->ignoredExceptions)->toBe(['App\\Quiet']);
    });

    it('splits, trims and drops empties in the log categories', function(string $posted, array $expected) {
        $this->post('actions/hiccup/settings/save', settingsTestBody(['captureLogCategories' => $posted]))
            ->assertRedirect();

        expect(settingsTestStored()['captureLogCategories'] ?? [])->toBe($expected);
    })->with([
        ['a,b', ['a', 'b']],
        [' a , , b ,', ['a', 'b']],
        ['', []],
    ]);
});

describe('The GitHub token', function() {
    it('refuses a plain token and stores nothing', function() {
        $this->post('actions/hiccup/settings/save', settingsTestBody([
            'githubEnabled' => '1',
            'githubRepository' => 'acme/site',
            'githubToken' => 'ghp_plainsecret123',
        ]))->assertOk()->assertSee('environment variable')->assertDontSee('ghp_plainsecret123');

        expect(Hiccup::getInstance()->getSettings()->getFirstError('githubToken'))->toContain('$GITHUB_HICCUP_TOKEN')
            ->and(settingsTestStored()['githubToken'] ?? '')->not->toBe('ghp_plainsecret123');
    });

    it('accepts an environment variable reference and shows it back', function() {
        $this->post('actions/hiccup/settings/save', settingsTestBody([
            'githubEnabled' => '1',
            'githubRepository' => 'acme/site',
            'githubToken' => '$GITHUB_TOKEN',
        ]))->assertRedirect();

        expect(settingsTestStored()['githubToken'])->toBe('$GITHUB_TOKEN');

        $this->get('admin/hiccup/settings')->assertOk()->assertSee('$GITHUB_TOKEN');
    });

    it('accepts an empty token while GitHub is off', function() {
        $this->post('actions/hiccup/settings/save', settingsTestBody(['githubToken' => '']))
            ->assertRedirect();

        expect(Hiccup::getInstance()->getSettings()->getErrors('githubToken'))->toBeEmpty();
    });
});

describe('The alert recipients', function() {
    it('accepts emails and environment variable references', function() {
        $this->post('actions/hiccup/settings/save', settingsTestBody([
            'alertRecipients' => 'dev@example.test, $OPS_EMAIL',
        ]))->assertRedirect();

        expect(settingsTestStored()['alertRecipients'])->toBe('dev@example.test, $OPS_EMAIL');
    });

    it('refuses a bad entry and names it', function() {
        $this->post('actions/hiccup/settings/save', settingsTestBody([
            'alertRecipients' => 'dev@example.test, not-an-email, $OK',
        ]))->assertOk();

        $error = Hiccup::getInstance()->getSettings()->getFirstError('alertRecipients');

        expect($error)->toContain('not-an-email')
            ->and($error)->not->toContain('dev@example.test')
            ->and(settingsTestStored()['alertRecipients'] ?? '')->not->toContain('not-an-email');
    });

    it('accepts an empty list', function() {
        $this->post('actions/hiccup/settings/save', settingsTestBody(['alertRecipients' => '']))
            ->assertRedirect();
    });
});

/**
 * Runs a callback with an environment variable set.
 *
 * @param string $name The variable.
 * @param string $value Its value.
 * @param callable $callback What to run while it is set.
 * @return void
 */
function settingsTestWithEnv(string $name, string $value, callable $callback): void
{
    putenv("$name=$value");
    $_SERVER[$name] = $value;

    try {
        $callback();
    } finally {
        putenv($name);
        unset($_SERVER[$name]);
    }
}

describe('The Slack webhook URL', function() {
    it('refuses the URL itself, never shows it back, and stores nothing', function() {
        $before = settingsTestStored()['slackWebhookUrl'] ?? null;

        $this->post('actions/hiccup/settings/save', settingsTestBody(['slackWebhookUrl' => SLACK_TEST_WEBHOOK]))
            ->assertOk()
            ->assertSee('environment variable')
            ->assertDontSee('slacktestsecret');

        expect(Hiccup::getInstance()->getSettings()->getFirstError('slackWebhookUrl'))->toContain('$HICCUP_SLACK_WEBHOOK_SECRET')
            ->and(settingsTestStored()['slackWebhookUrl'] ?? null)->toBe($before);
    });

    // A variable whose name Craft counts as sensitive, as the instructions
    // suggest, has its value masked in the field's suggestions.
    it('accepts an environment variable that holds a Slack webhook URL, and shows the name back but not the URL', function() {
        settingsTestWithEnv('HICCUP_SLACK_SETTINGS_SECRET', SLACK_TEST_WEBHOOK, function() {
            $this->post('actions/hiccup/settings/save', settingsTestBody(['slackWebhookUrl' => '$HICCUP_SLACK_SETTINGS_SECRET']))
                ->assertRedirect();

            expect(settingsTestStored()['slackWebhookUrl'])->toBe('$HICCUP_SLACK_SETTINGS_SECRET');

            $this->get('admin/hiccup/settings')->assertOk()->assertSee('$HICCUP_SLACK_SETTINGS_SECRET')->assertDontSee('slacktestsecret');
        });
    });

    it('refuses a variable that holds anything but a Slack webhook URL, naming the variable and never the value', function(string $value) {
        settingsTestWithEnv('HICCUP_SLACK_SETTINGS_SECRET', $value, function() use ($value) {
            $before = settingsTestStored()['slackWebhookUrl'] ?? null;
            $html = $this->post('actions/hiccup/settings/save', settingsTestBody(['slackWebhookUrl' => '$HICCUP_SLACK_SETTINGS_SECRET']))
                ->assertOk()
                ->content;

            expect(Hiccup::getInstance()->getSettings()->getFirstError('slackWebhookUrl'))
                ->toBe('$HICCUP_SLACK_SETTINGS_SECRET must hold a Slack incoming webhook URL, starting https://hooks.slack.com/services/.')
                ->and($html)->not->toContain($value)
                ->and(settingsTestStored()['slackWebhookUrl'] ?? null)->toBe($before);
        });
    })->with([
        'another host' => 'https://hooks.example.test/services/T0/B0/X0secret',
        'plain http' => 'http://hooks.slack.com/services/T0/B0/X0secret',
        'user info' => 'https://hooks.slack.com@10.0.0.1/services/T0/B0/X0secret',
    ]);

    it('accepts a variable that is not set here, or an empty field', function(string $value) {
        $this->post('actions/hiccup/settings/save', settingsTestBody(['slackWebhookUrl' => $value]))
            ->assertRedirect();

        expect(settingsTestStored()['slackWebhookUrl'])->toBe($value);
    })->with(['$HICCUP_SLACK_UNSET_HERE', '']);

    // The test changes nothing, so it stays usable while admin changes are off.
    it('renders the field on the Alerts tab, after the email test and before the cooldown, with its own test button, enabled even when read-only', function(bool $readOnly) {
        Craft::$app->getConfig()->getGeneral()->allowAdminChanges = !$readOnly;

        $html = $this->get('admin/hiccup/settings')->assertOk()->content;
        $field = strpos($html, 'id="slackWebhookUrl-field"');
        $button = strpos($html, 'data-hc-test-slack');

        expect($field)->toBeGreaterThan(strpos($html, 'data-hc-test-alert'))
            ->and($button)->toBeGreaterThan($field)
            ->and($button)->toBeLessThan(strpos($html, 'id="alertCooldownMinutes'))
            ->and($html)->toContain('Send a test message to Slack')
            ->and($html)->toContain('Slack webhook URL')
            ->and((bool)preg_match('/<button(?=[^>]*data-hc-test-slack)[^>]*\sdisabled[^>]*>/', $html))->toBeFalse()
            ->and(settingsTestXpath($html, '//button[@data-hc-test-slack]/ancestor::div[@role="tabpanel"]/@id'))->toBe(['hc-settings-alerts']);
    })->with(['editable' => false, 'read-only' => true]);

    it('warns, without refusing it, when Craft would show the variable\'s value in its suggestions', function() {
        settingsTestWithEnv('HICCUP_SLACK_HOOK_URL', SLACK_TEST_WEBHOOK, function() {
            $this->post('actions/hiccup/settings/save', settingsTestBody(['slackWebhookUrl' => '$HICCUP_SLACK_HOOK_URL']))
                ->assertRedirect();

            expect(settingsTestStored()['slackWebhookUrl'])->toBe('$HICCUP_SLACK_HOOK_URL');

            $html = $this->get('admin/hiccup/settings')->assertOk()->content;

            expect(settingsTestXpath($html, '//*[@id="slackWebhookUrl-field"]//p[contains(@class, "warning")]'))->toHaveCount(1)
                ->and(implode(' ', settingsTestXpath($html, '//*[@id="slackWebhookUrl-field"]//p[contains(@class, "warning")]')))
                ->toContain('$HICCUP_SLACK_HOOK_URL')
                ->toContain('SECRET');
        });
    });

    it('gives no such warning for a variable Craft keeps hidden, or an empty field', function(string $value) {
        Hiccup::getInstance()->getSettings()->slackWebhookUrl = $value;

        $html = $this->get('admin/hiccup/settings')->assertOk()->content;

        expect(settingsTestXpath($html, '//*[@id="slackWebhookUrl-field"]//p[contains(@class, "warning")]'))->toBe([]);
    })->with(['$HICCUP_SLACK_WEBHOOK_SECRET', '$HICCUP_SLACK_TOKEN', '']);
});

describe('The screen', function() {
    it('renders every setting for an admin', function() {
        $this->get('admin/hiccup/settings')
            ->assertOk()
            ->assertSee('settings[pluginName]')
            ->assertSee('settings[retentionDays]')
            ->assertSee('settings[captureLogCategories]')
            ->assertSee('settings[githubLabels]')
            ->assertSee('settings[mcpEnabled]')
            ->assertSee('settings[mcpIncludeRequestDetails]')
            ->assertSee('MCP tools')
            ->assertSee('Include request details in MCP results')
            ->assertDontSee('This Craft version has no MCP server')
            ->assertSee('config/hiccup.php')
            ->assertSee('None set');
    });

    it('lists the ignored exceptions read-only', function() {
        Hiccup::getInstance()->getSettings()->ignoredExceptions = ['App\\Quiet'];

        $this->get('admin/hiccup/settings')
            ->assertOk()
            ->assertSee('App\\Quiet')
            ->assertDontSee('settings[ignoredExceptions]');
    });

    it('renders read-only when admin changes are off', function() {
        Craft::$app->getConfig()->getGeneral()->allowAdminChanges = false;

        // The form still saves, for the personal editor link tab.
        $this->get('admin/hiccup/settings')
            ->assertOk()
            ->assertSee('settings[retentionDays]')
            ->assertSee('disabled')
            ->assertSee('hiccup/settings/save');
    });

    it('shows a setting a config file overrides as disabled with the Craft warning', function() {
        $path = Craft::getAlias('@config/hiccup.php');
        expect(file_exists($path))->toBeFalse();

        file_put_contents($path, "<?php\n\nreturn ['retentionDays' => 14];\n");

        try {
            $html = $this->get('admin/hiccup/settings')
                ->assertOk()
                ->assertSee('config setting')
                ->content;
        } finally {
            unlink($path);
        }

        expect($html)->toMatch('/<input[^>]*name="settings\[retentionDays\]"[^>]*disabled/s')
            ->and($html)->not->toMatch('/<input[^>]*name="settings\[maxPerMinute\]"[^>]*disabled/s');
    });

    it('keeps config-overridden values out of project config and saves the rest', function() {
        $path = Craft::getAlias('@config/hiccup.php');
        file_put_contents($path, "<?php\n\nreturn ['retentionDays' => 14, 'githubToken' => 'ghp_fromconfig'];\n");

        $settings = Hiccup::getInstance()->getSettings();
        $settings->retentionDays = 14;
        $settings->githubToken = 'ghp_fromconfig';

        try {
            $this->post('actions/hiccup/settings/save', settingsTestBody([
                'retentionDays' => '77',
                'githubToken' => 'ghp_posted',
                'alertCooldownMinutes' => '20',
            ]))->assertRedirect();
        } finally {
            unlink($path);
        }

        $stored = settingsTestStored();

        expect($stored['alertCooldownMinutes'])->toBe(20)
            ->and($stored['retentionDays'] ?? null)->not->toBeIn([14, 77])
            ->and($stored['githubToken'] ?? '')->not->toBeIn(['ghp_fromconfig', 'ghp_posted']);
    });

    it('points no label at an element that is not there', function() {
        Hiccup::getInstance()->getSettings()->ignoredExceptions = ['App\\Quiet'];

        $html = $this->get('admin/hiccup/settings')->assertOk()->content;

        $start = strrpos(substr($html, 0, strpos($html, 'Ignored exceptions')), '<div');
        $field = substr($html, $start, strpos($html, 'id="hc-settings-alerts"', $start) - $start);

        expect($field)->not->toContain(' for="')
            ->and($field)->toContain('<legend');
    });

    it('survives a config file that returns a callable', function() {
        $path = Craft::getAlias('@config/hiccup.php');
        file_put_contents($path, "<?php\n\nreturn fn() => ['retentionDays' => 14];\n");

        try {
            $this->get('admin/hiccup/settings')->assertOk();
            $this->post('actions/hiccup/settings/save', settingsTestBody(['alertCooldownMinutes' => '25']))
                ->assertRedirect();
        } finally {
            unlink($path);
        }

        expect(settingsTestStored()['alertCooldownMinutes'])->toBe(25);
    });

    it('answers 400 to an array posted for a single value', function() {
        expect(fn() => $this->post('actions/hiccup/settings/save', settingsTestBody(['retentionDays' => ['1']])))
            ->toThrow(BadRequestHttpException::class);
    });

    it('adds a settings subnav item for an admin', function() {
        $item = Hiccup::getInstance()->getCpNavItem();

        expect(array_keys($item['subnav'] ?? []))->toBe(['inbox', 'settings']);
    });

    it('ignores the shared settings in a save while admin changes are off', function() {
        Craft::$app->getConfig()->getGeneral()->allowAdminChanges = false;
        $before = settingsTestStored();

        $this->post('actions/hiccup/settings/save', settingsTestBody(['retentionDays' => '10']))->assertRedirect();

        expect(settingsTestStored())->toBe($before);
    });

    it('refuses someone who may not view the inbox', function() {
        $this->actingAs(UserFactory::factory()->create());

        expect(fn() => $this->get('admin/hiccup/settings'))->toThrow(ForbiddenHttpException::class);
    });

    it('refuses a save from someone who may not view the inbox and stores nothing', function() {
        $user = UserFactory::factory()->create();
        $before = settingsTestStored();
        $this->actingAs($user);

        expect(fn() => $this->post('actions/hiccup/settings/save', settingsTestBody(['retentionDays' => '5']) + ['editor' => ['kind' => 'phpstorm']]))
            ->toThrow(ForbiddenHttpException::class)
            ->and(settingsTestStored())->toBe($before)
            ->and(Craft::$app->getUsers()->getUserPreferences($user->id)['hiccupEditor'] ?? null)->toBeNull();
    });

    it('is where the plugin settings links go', function() {
        $plugin = Hiccup::getInstance();

        expect($plugin->getSettingsResponse()->getHeaders()->get('Location'))
            ->toBe(UrlHelper::cpUrl('hiccup/settings'))
            ->and($plugin->getReadOnlySettingsResponse()->getHeaders()->get('Location'))
            ->toBe(UrlHelper::cpUrl('hiccup/settings'))
            ->and($plugin->hasReadOnlyCpSettings)->toBeTrue();
    });
});

describe('Labels', function() {
    it('stores labels posted as an array, as a comma separated list without blanks or repeats', function() {
        $this->post('actions/hiccup/settings/save', settingsTestBody([
            'githubLabels' => ['bug', ' triage ', 'bug', ''],
        ]))->assertRedirect();

        expect(settingsTestStored()['githubLabels'])->toBe('bug, triage');
    });

    it('stores no labels when every chip was removed', function() {
        $this->post('actions/hiccup/settings/save', settingsTestBody(['githubLabels' => '']))->assertRedirect();

        expect(settingsTestStored()['githubLabels'])->toBe('');
    });

    it('renders the labels as a selectize chip field', function() {
        Hiccup::getInstance()->getSettings()->githubLabels = 'bug, hiccup';

        $html = $this->get('admin/hiccup/settings')->assertOk()->content;
        $document = new DOMDocument();
        libxml_use_internal_errors(true);
        $document->loadHTML($html);
        libxml_clear_errors();
        $xpath = new DOMXPath($document);
        $text = fn(string $query) => array_map(fn(DOMNode $node) => trim($node->textContent), iterator_to_array($xpath->query($query)));

        expect($text('//select[@id="githubLabels"]/@name'))->toBe(['settings[githubLabels][]'])
            ->and($text('//select[@id="githubLabels"]/@multiple'))->toHaveCount(1)
            ->and($text('//select[@id="githubLabels"]/option[@selected]'))->toBe(['bug', 'hiccup'])
            ->and($text('//input[@type="hidden"][@name="settings[githubLabels]"]/@value'))->toBe([''])
            ->and($html)->toContain('Press Enter or type a comma to add a label. GitHub creates any label the repository doesn’t have yet.')
            ->and($html)->toContain('"create":true');
    });

    it('disables the labels field when admin changes are off', function() {
        Craft::$app->getConfig()->getGeneral()->allowAdminChanges = false;

        $html = $this->get('admin/hiccup/settings')->assertOk()->content;

        expect($html)->toMatch('/<select(?=[^>]*id="githubLabels")(?=[^>]*\sdisabled)[^>]*>/');
    });
});

describe('Send a test alert', function() {
    beforeEach(function() {
        $this->sent = [];
        $mailer = Craft::$app->getMailer();
        $mailer->useFileTransport = true;
        $mailer->fileTransportPath = sys_get_temp_dir() . '/hiccup-settings-test';
        $this->capture = function($event) {
            $this->sent[] = $event->message;
        };
        Event::on(Mailer::class, Mailer::EVENT_BEFORE_SEND, $this->capture);
        Hiccup::getInstance()->getSettings()->alertRecipients = 'saved@example.test';
        Craft::$app->getCache()->delete(SettingsController::TEST_ALERT_THROTTLE_KEY . Craft::$app->getUser()->getId());
    });

    afterEach(function() {
        Event::off(Mailer::class, Mailer::EVENT_BEFORE_SEND, $this->capture);
        Craft::$app->getMailer()->useFileTransport = false;
    });

    it('sends to the addresses in the field, saved or not, and saves nothing', function() {
        $stored = settingsTestStored();

        $this->postJson('actions/hiccup/settings/send-test-alert', ['alertRecipients' => 'new@example.test, other@example.test, new@example.test, nope'])
            ->assertOk()
            ->assertJson(['success' => true, 'sent' => 2]);

        $email = $this->sent[0]->getSymfonyEmail();

        expect($this->sent)->toHaveCount(1)
            ->and(array_map(fn($a) => $a->getAddress(), $email->getTo()))->toBe(['new@example.test', 'other@example.test'])
            ->and($email->getSubject())->toBe('[' . Craft::$app->getSystemName() . ' · ' . Craft::$app->env . '] Hiccup test alert')
            ->and(array_slice(explode("\n", (string)$email->getTextBody()), 2, 3))->toBe([
                'Test alert',
                'Alerts are reaching this address',
                'This test was sent from the Hiccup settings. No error happened, and nothing in the inbox changed.',
            ])
            ->and(explode("\n", (string)$email->getTextBody()))->toContain('Recipients: 2 addresses')
            ->and((string)$email->getHtmlBody())->not->toContain('confirm')
            ->and(settingsTestStored())->toBe($stored)
            ->and(Hiccup::getInstance()->getSettings()->alertRecipients)->toBe('saved@example.test');
    });

    it('falls back to the saved recipients when the field was not posted', function() {
        $this->postJson('actions/hiccup/settings/send-test-alert', [])
            ->assertOk()
            ->assertJson(['success' => true, 'sent' => 1]);

        expect(array_map(fn($a) => $a->getAddress(), $this->sent[0]->getSymfonyEmail()->getTo()))->toBe(['saved@example.test']);
    });

    it('asks for an address when there is no valid one', function(string $posted) {
        $this->postJson('actions/hiccup/settings/send-test-alert', ['alertRecipients' => $posted])
            ->assertStatus(400)
            ->assertJson(['success' => false, 'error' => 'Add at least one valid address first.']);

        expect($this->sent)->toBe([]);
    })->with(['', 'not-an-email', ' , ']);

    it('points at the email settings when Craft cannot send, without exception text', function() {
        $fail = function() {
            throw new RuntimeException('SMTP said no to secret-host:2525');
        };
        Event::on(Mailer::class, Mailer::EVENT_BEFORE_SEND, $fail);

        try {
            $response = $this->postJson('actions/hiccup/settings/send-test-alert', ['alertRecipients' => 'ops@example.test'])
                ->assertStatus(400)
                ->assertJson(['success' => false, 'error' => 'Craft could not send the email. Check the email settings in Settings → Email.']);
        } finally {
            Event::off(Mailer::class, Mailer::EVENT_BEFORE_SEND, $fail);
        }

        expect($response->content)->not->toContain('secret-host')
            ->and($response->content)->not->toContain('ops@example.test');
    });

    it('uses the config file value when a config file sets the recipients', function() {
        Hiccup::getInstance()->getSettings()->alertRecipients = 'config@example.test';

        settingsTestWithConfigFile(['alertRecipients' => 'config@example.test'], function() {
            $this->postJson('actions/hiccup/settings/send-test-alert', ['alertRecipients' => 'posted@example.test'])
                ->assertOk()
                ->assertJson(['success' => true, 'sent' => 1]);
        });

        expect(array_map(fn($a) => $a->getAddress(), $this->sent[0]->getSymfonyEmail()->getTo()))->toBe(['config@example.test']);
    });

    it('sends to 10 addresses and refuses 11, counting each address once', function() {
        $addresses = fn(int $count) => implode(', ', array_map(fn(int $i) => "ops$i@example.test", range(1, $count)));

        $this->postJson('actions/hiccup/settings/send-test-alert', ['alertRecipients' => $addresses(11)])
            ->assertStatus(400)
            ->assertJson(['success' => false, 'error' => 'Use 10 addresses or fewer for a test alert.']);

        expect($this->sent)->toBe([]);

        $this->postJson('actions/hiccup/settings/send-test-alert', ['alertRecipients' => $addresses(10) . ', OPS1@example.test, nope'])
            ->assertOk()
            ->assertJson(['success' => true, 'sent' => 10]);
    });

    it('lets each user send one test alert every 10 seconds', function() {
        $this->postJson('actions/hiccup/settings/send-test-alert', ['alertRecipients' => 'ops@example.test'])
            ->assertOk();

        expect(Craft::$app->getCache()->exists(SettingsController::TEST_ALERT_THROTTLE_KEY . Craft::$app->getUser()->getId()))->toBeTrue();

        $this->postJson('actions/hiccup/settings/send-test-alert', ['alertRecipients' => 'ops@example.test'])
            ->assertStatus(429)
            ->assertJson(['success' => false, 'error' => 'Wait a few seconds before sending another test alert.']);

        expect($this->sent)->toHaveCount(1);

        $this->actingAs(UserFactory::factory()->admin(true)->create());

        $this->postJson('actions/hiccup/settings/send-test-alert', ['alertRecipients' => 'ops@example.test'])
            ->assertOk();

        expect($this->sent)->toHaveCount(2);
    });

    it('does not use up the wait on a refused list', function() {
        $this->postJson('actions/hiccup/settings/send-test-alert', ['alertRecipients' => 'nope'])
            ->assertStatus(400);

        $this->postJson('actions/hiccup/settings/send-test-alert', ['alertRecipients' => 'ops@example.test'])
            ->assertOk();
    });

    it('refuses a guest', function() {
        Craft::$app->getUser()->logout(false);

        expect(fn() => $this->postJson('actions/hiccup/settings/send-test-alert', ['alertRecipients' => 'ops@example.test']))
            ->toThrow(ForbiddenHttpException::class)
            ->and($this->sent)->toBe([]);
    });

    it('works with admin changes off, since it changes nothing', function() {
        Craft::$app->getConfig()->getGeneral()->allowAdminChanges = false;

        $this->postJson('actions/hiccup/settings/send-test-alert', ['alertRecipients' => 'ops@example.test'])
            ->assertOk()
            ->assertJson(['success' => true, 'sent' => 1]);
    });

    it('refuses a non-admin, a GET and a request that does not accept JSON', function() {
        expect(fn() => $this->http('get', 'actions/hiccup/settings/send-test-alert')->addHeader('Accept', 'application/json')->send())
            ->toThrow(MethodNotAllowedHttpException::class)
            ->and(fn() => $this->post('actions/hiccup/settings/send-test-alert', ['alertRecipients' => 'ops@example.test']))
            ->toThrow(BadRequestHttpException::class);

        $this->actingAs(UserFactory::factory()->create());

        expect(fn() => $this->postJson('actions/hiccup/settings/send-test-alert', ['alertRecipients' => 'ops@example.test']))
            ->toThrow(ForbiddenHttpException::class)
            ->and($this->sent)->toBe([]);
    });

    it('renders the button under Recipients, enabled even when read-only, since it changes nothing', function(bool $readOnly) {
        Craft::$app->getConfig()->getGeneral()->allowAdminChanges = !$readOnly;

        $html = $this->get('admin/hiccup/settings')->assertOk()->content;
        $button = '/<button(?=[^>]*data-hc-test-alert)(?=[^>]*class="btn[^"]*")[^>]*>/';

        expect($html)->toMatch($button)
            ->and((bool)preg_match('/<button(?=[^>]*data-hc-test-alert)[^>]*\sdisabled[^>]*>/', $html))->toBeFalse()
            ->and(strpos($html, 'data-hc-test-alert'))->toBeGreaterThan(strpos($html, 'id="alertRecipients'))
            ->and(strpos($html, 'data-hc-test-alert'))->toBeLessThan(strpos($html, 'id="alertCooldownMinutes'))
            ->and($html)->toContain('Send a test alert');
    })->with(['editable' => false, 'read-only' => true]);
});

describe('Send a test message to Slack', function() {
    beforeEach(function() {
        putenv('HICCUP_SLACK_SETTINGS_TEST=' . SLACK_TEST_WEBHOOK);
        $_SERVER['HICCUP_SLACK_SETTINGS_TEST'] = SLACK_TEST_WEBHOOK;
        Craft::$app->getCache()->delete(SettingsController::TEST_SLACK_THROTTLE_KEY . Craft::$app->getUser()->getId());
    });

    afterEach(function() {
        putenv('HICCUP_SLACK_SETTINGS_TEST');
        unset($_SERVER['HICCUP_SLACK_SETTINGS_TEST']);
    });

    it('posts to the webhook the field names, saved or not, and saves nothing', function() {
        $stored = settingsTestStored();
        $requests = slackTestStub([new Response(200, [], 'ok')]);

        $this->postJson('actions/hiccup/settings/send-test-slack', ['slackWebhookUrl' => '$HICCUP_SLACK_SETTINGS_TEST'])
            ->assertOk()
            ->assertJson(['success' => true]);

        expect($requests)->toHaveCount(1)
            ->and((string)$requests[0]->getUri())->toBe(SLACK_TEST_WEBHOOK)
            ->and(slackTestPayload($requests[0])['text'])->toEndWith('] Hiccup test alert')
            ->and(settingsTestStored())->toBe($stored)
            ->and(Hiccup::getInstance()->getSettings()->slackWebhookUrl)->toBe('');
    });

    it('falls back to the saved webhook when the field was not posted', function() {
        Hiccup::getInstance()->getSettings()->slackWebhookUrl = '$HICCUP_SLACK_SETTINGS_TEST';
        $requests = slackTestStub([new Response(200, [], 'ok')]);

        $this->postJson('actions/hiccup/settings/send-test-slack', [])->assertOk();

        expect($requests)->toHaveCount(1);
    });

    it('explains what is wrong with the field, without posting or repeating a URL', function(string $posted, string $error) {
        $requests = slackTestStub([new Response(200, [], 'ok')]);
        putenv('HICCUP_SLACK_SETTINGS_BAD=https://evil.example.test/services/T0/B0/X0secret');
        $_SERVER['HICCUP_SLACK_SETTINGS_BAD'] = 'https://evil.example.test/services/T0/B0/X0secret';

        try {
            $response = $this->postJson('actions/hiccup/settings/send-test-slack', ['slackWebhookUrl' => $posted])
                ->assertStatus(400)
                ->assertJson(['success' => false, 'error' => $error]);
        } finally {
            putenv('HICCUP_SLACK_SETTINGS_BAD');
            unset($_SERVER['HICCUP_SLACK_SETTINGS_BAD']);
        }

        expect($requests)->toHaveCount(0)
            ->and($response->content)->not->toContain('X0secret')
            ->not->toContain('slacktestsecret');
    })->with([
        'empty' => ['', 'Add a Slack webhook URL first.'],
        'the URL itself' => [SLACK_TEST_WEBHOOK, 'Put the webhook URL in an environment variable and enter its name here, for example $HICCUP_SLACK_WEBHOOK_SECRET.'],
        'another host' => ['$HICCUP_SLACK_SETTINGS_BAD', '$HICCUP_SLACK_SETTINGS_BAD must hold a Slack incoming webhook URL, starting https://hooks.slack.com/services/.'],
        'not set here' => ['$HICCUP_SLACK_UNSET_HERE', 'That setting doesn’t hold a Slack incoming webhook URL in this environment. Check the variable is set here.'],
    ]);

    it('says when Slack refuses, without Slack\'s answer or the URL', function() {
        slackTestStub([new Response(404, [], 'no_service')]);

        $response = $this->postJson('actions/hiccup/settings/send-test-slack', ['slackWebhookUrl' => '$HICCUP_SLACK_SETTINGS_TEST'])
            ->assertStatus(400)
            ->assertJson(['success' => false, 'error' => 'Slack did not accept the test message. Check the webhook URL, and the log for what Slack said.']);

        expect($response->content)->not->toContain('slacktestsecret')
            ->not->toContain('hooks.slack.com');
    });

    it('uses the config file value when a config file sets the webhook', function() {
        Hiccup::getInstance()->getSettings()->slackWebhookUrl = '$HICCUP_SLACK_SETTINGS_TEST';
        $requests = slackTestStub([new Response(200, [], 'ok')]);

        settingsTestWithConfigFile(['slackWebhookUrl' => '$HICCUP_SLACK_SETTINGS_TEST'], function() {
            $this->postJson('actions/hiccup/settings/send-test-slack', ['slackWebhookUrl' => '$SOMETHING_ELSE'])
                ->assertOk();
        });

        expect($requests)->toHaveCount(1)
            ->and((string)$requests[0]->getUri())->toBe(SLACK_TEST_WEBHOOK);
    });

    it('lets each user send one test message every 10 seconds', function() {
        $requests = slackTestStub([new Response(200, [], 'ok'), new Response(200, [], 'ok')]);

        $this->postJson('actions/hiccup/settings/send-test-slack', ['slackWebhookUrl' => '$HICCUP_SLACK_SETTINGS_TEST'])->assertOk();
        $this->postJson('actions/hiccup/settings/send-test-slack', ['slackWebhookUrl' => '$HICCUP_SLACK_SETTINGS_TEST'])
            ->assertStatus(429)
            ->assertJson(['success' => false, 'error' => 'Wait a few seconds before sending another test message.']);

        expect($requests)->toHaveCount(1);
    });

    it('works with admin changes off, since it changes nothing', function() {
        Craft::$app->getConfig()->getGeneral()->allowAdminChanges = false;
        $requests = slackTestStub([new Response(200, [], 'ok')]);

        $this->postJson('actions/hiccup/settings/send-test-slack', ['slackWebhookUrl' => '$HICCUP_SLACK_SETTINGS_TEST'])->assertOk();

        expect($requests)->toHaveCount(1);
    });

    it('refuses a guest, a non-admin, a GET and a request that does not accept JSON, as the email test does', function() {
        $requests = slackTestStub([new Response(200, [], 'ok')]);

        expect(fn() => $this->http('get', 'actions/hiccup/settings/send-test-slack')->addHeader('Accept', 'application/json')->send())
            ->toThrow(MethodNotAllowedHttpException::class)
            ->and(fn() => $this->post('actions/hiccup/settings/send-test-slack', ['slackWebhookUrl' => '$HICCUP_SLACK_SETTINGS_TEST']))
            ->toThrow(BadRequestHttpException::class);

        $this->actingAs(UserFactory::factory()->create());

        expect(fn() => $this->postJson('actions/hiccup/settings/send-test-slack', ['slackWebhookUrl' => '$HICCUP_SLACK_SETTINGS_TEST']))
            ->toThrow(ForbiddenHttpException::class);

        Craft::$app->getUser()->logout(false);

        expect(fn() => $this->postJson('actions/hiccup/settings/send-test-slack', ['slackWebhookUrl' => '$HICCUP_SLACK_SETTINGS_TEST']))
            ->toThrow(ForbiddenHttpException::class)
            ->and($requests)->toHaveCount(0);
    });
});

describe('Label limits and posted shapes', function() {
    it('splits an item with a comma and drops nested arrays from the post', function() {
        $this->post('actions/hiccup/settings/save', settingsTestBody([
            'githubLabels' => ['a,b', ['nested'], 'triage'],
        ]))->assertRedirect();

        expect(settingsTestStored()['githubLabels'])->toBe('a, b, triage');
    });

    it('stores a comma string as it is posted', function() {
        $this->post('actions/hiccup/settings/save', settingsTestBody(['githubLabels' => 'bug ,triage,bug']))
            ->assertRedirect();

        expect(settingsTestStored()['githubLabels'])->toBe('bug, triage');
    });

    it('refuses more labels or longer labels than an issue takes, with the issue messages', function(array $labels, string $message) {
        $before = settingsTestStored()['githubLabels'] ?? null;

        $this->post('actions/hiccup/settings/save', settingsTestBody(['githubLabels' => $labels]))->assertOk();

        expect(Hiccup::getInstance()->getSettings()->getFirstError('githubLabels'))->toBe($message)
            ->and(settingsTestStored()['githubLabels'] ?? null)->toBe($before);
    })->with([
        '11 labels' => [array_map(fn(int $i) => "label-$i", range(1, 11)), 'An issue can have at most 10 labels.'],
        'a 51 character label' => [[str_repeat('x', 51)], 'Each label must be 1 to 50 characters.'],
    ]);

    it('accepts exactly 10 labels of 50 characters', function() {
        $labels = array_map(fn(int $i) => str_pad((string)$i, 50, 'x'), range(1, 10));

        $this->post('actions/hiccup/settings/save', settingsTestBody(['githubLabels' => $labels]))->assertRedirect();

        expect(settingsTestStored()['githubLabels'])->toBe(implode(', ', $labels));
    });

    it('says under the config notice when config file labels go past the limits', function(string $labels, bool $warned) {
        Hiccup::getInstance()->getSettings()->githubLabels = $labels;
        $html = '';

        settingsTestWithConfigFile(['githubLabels' => $labels], function() use (&$html) {
            $html = $this->get('admin/hiccup/settings')->assertOk()->content;
        });

        $warning = '/<p id="githubLabels-warning"[^>]*>.*?config setting\.<br>Only the first 10 labels are used, each up to 50 characters\.<\/span><\/p>/s';

        expect($html)->toMatch('/<p id="githubLabels-warning"[^>]*>.*?<code>githubLabels<\/code> config setting\./s')
            ->and((bool)preg_match($warning, $html))->toBe($warned);
    })->with([
        '11 labels' => [implode(', ', array_map(fn(int $i) => "label-$i", range(1, 11))), true],
        'a 51 character label' => ['bug, ' . str_repeat('x', 51), true],
        'within the limits' => ['bug, triage', false],
    ]);

    it('keeps Craft\'s inline selectize set-up for the settings field', function() {
        expect($this->get('admin/hiccup/settings')->assertOk()->content)->toContain('const id = "githubLabels"');
    });
});

/**
 * Returns the text, or the attribute value, of the nodes an XPath query matches in an HTML page.
 *
 * @param string $html The page.
 * @param string $query The XPath query.
 * @return string[]
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */
function settingsTestXpath(string $html, string $query): array
{
    $document = new DOMDocument();
    libxml_use_internal_errors(true);
    $document->loadHTML($html);
    libxml_clear_errors();

    return array_map(
        fn(DOMNode $node) => trim((string)preg_replace('/\s+/', ' ', $node->textContent)),
        iterator_to_array((new DOMXPath($document))->query($query)),
    );
}

describe('Tabs', function() {
    it('puts the settings on five Craft tabs in order and the editor link last, one pane each, in one form with one Save', function() {
        $html = $this->get('admin/hiccup/settings')->assertOk()->content;
        $handles = ['general', 'recording', 'alerts', 'github', 'data', SettingsController::PERSONAL_TAB];

        expect(settingsTestXpath($html, '//div[@id="tabs"]//a[@role="tab"]'))->toBe(['General', 'Recording', 'Alerts', 'GitHub', 'Data and limits', 'Your editor link'])
            ->and(settingsTestXpath($html, '//div[@id="tabs"]//a[@role="tab"]/@href'))->toBe(array_map(fn($h) => "#hc-settings-$h", $handles))
            ->and(settingsTestXpath($html, '//div[@id="tabs"]//a[@role="tab"]/@aria-controls'))->toBe(array_map(fn($h) => "hc-settings-$h", $handles))
            ->and(settingsTestXpath($html, '//div[@role="tabpanel"]/@id'))->toBe(array_map(fn($h) => "hc-settings-$h", $handles))
            ->and(settingsTestXpath($html, '//div[@role="tabpanel"]/@aria-labelledby'))->toBe(array_map(fn($h) => "tab-hc-settings-$h", $handles))
            ->and(settingsTestXpath($html, '//div[@role="tabpanel"][not(contains(@class, "hidden"))]/@id'))->toBe(['hc-settings-general'])
            ->and(settingsTestXpath($html, '//div[@id="tabs"]//a[@aria-selected="true"]/@href'))->toBe(['#hc-settings-general'])
            ->and(settingsTestXpath($html, '//form[.//div[@role="tabpanel"]]'))->toHaveCount(1)
            ->and(settingsTestXpath($html, '//form[.//div[@role="tabpanel"]]//input[@name="action"]/@value'))->toBe(['hiccup/settings/save'])
            ->and(settingsTestXpath($html, '//*[@id="main-form"]//button[@type="submit"]'))->toBe(['Save'])
            ->and(settingsTestXpath($html, '//div[@role="tabpanel"]//h2 | //div[@role="tabpanel"]//hr'))->toBe([]);
    });

    it('renders each setting in the pane its tab mapping names, so errors mark the right tab', function() {
        $html = $this->get('admin/hiccup/settings')->assertOk()->content;
        $expected = [];
        $actual = [];

        foreach (SettingsController::TAB_SETTINGS as $handle => $names) {
            foreach ($names as $name) {
                // The read-only list has no input, so it is found by its legend.
                $field = $name === 'ignoredExceptions'
                    ? '//legend[normalize-space() = "Ignored exceptions"]'
                    : '//*[@id="' . $name . '-field"]';

                $expected[$name] = ["hc-settings-$handle"];
                $actual[$name] = settingsTestXpath($html, $field . '/ancestor::div[@role="tabpanel"]/@id');
            }
        }

        // Keyed by setting, so a failure names the setting in the wrong pane.
        expect($actual)->toBe($expected);

        expect(settingsTestXpath($html, '//button[@data-hc-test-alert]/ancestor::div[@role="tabpanel"]/@id'))->toBe(['hc-settings-alerts']);
    });

    it('keeps the editor link out of the shared settings and in its own pane', function() {
        $html = $this->get('admin/hiccup/settings')->assertOk()->content;

        expect(SettingsController::TAB_SETTINGS)->not->toHaveKey(SettingsController::PERSONAL_TAB)
            ->and(settingsTestXpath($html, '//*[starts-with(@name, "editor[")]/ancestor::div[@role="tabpanel"]/@id'))
            ->each->toBe('hc-settings-' . SettingsController::PERSONAL_TAB)
            ->and(settingsTestXpath($html, '//div[@id="hc-settings-' . SettingsController::PERSONAL_TAB . '"]//*[starts-with(@name, "settings[")]'))->toBe([]);
    });

    it('uses the same pane prefix in the template and in settings.js', function() {
        $script = (string)file_get_contents(dirname(__DIR__, 2) . '/src/assets/dist/js/settings.js');
        $html = $this->get('admin/hiccup/settings')->assertOk()->content;

        expect(preg_match("/var TAB_PREFIX = '([^']+)';/", $script, $match))->toBe(1)
            ->and(settingsTestXpath($html, '//div[@role="tabpanel"]/@id'))
            ->each->toStartWith($match[1]);
    });

    it('maps every setting to exactly one tab', function() {
        $mapped = array_merge(...array_values(SettingsController::TAB_SETTINGS));

        expect($mapped)->toEqualCanonicalizing(array_keys((new SettingsModel())->getAttributes()))
            ->and(array_unique($mapped))->toHaveCount(count($mapped));
    });

    it('opens the first tab with an error after a failed save, and marks each tab that has one the way Craft does', function() {
        $html = $this->post('actions/hiccup/settings/save', settingsTestBody([
            'alertCooldownMinutes' => '0',
            'retentionDays' => '0',
        ]))->assertOk()->content;

        expect(settingsTestXpath($html, '//div[@id="tabs"]//a[@role="tab"][contains(concat(" ", @class, " "), " error ")]/@href'))->toBe(['#hc-settings-alerts', '#hc-settings-data'])
            ->and(settingsTestXpath($html, '//div[@id="tabs"]//a[@role="tab"][contains(concat(" ", @class, " "), " error ")]//span[@class="visually-hidden"]'))->toBe(['This tab contains errors', 'This tab contains errors'])
            ->and(settingsTestXpath($html, '//div[@id="tabs"]//a[@aria-selected="true"]/@href'))->toBe(['#hc-settings-alerts'])
            ->and(settingsTestXpath($html, '//div[@role="tabpanel"][not(contains(@class, "hidden"))]/@id'))->toBe(['hc-settings-alerts']);
    });
});

describe('The plugin name', function() {
    it('defaults to empty and shows Hiccup', function() {
        expect((new SettingsModel())->pluginName)->toBe('')
            ->and(Hiccup::getInstance()->getDisplayName())->toBe('Hiccup')
            ->and(Hiccup::getInstance()->getCpNavItem()['label'] ?? null)->toBe('Hiccup');
    });

    it('falls back to Hiccup when only spaces are set', function() {
        Hiccup::getInstance()->getSettings()->pluginName = '   ';

        expect(Hiccup::getInstance()->getDisplayName())->toBe('Hiccup');
    });

    it('renders the field on the General tab with its placeholder and limit', function() {
        $html = $this->get('admin/hiccup/settings')->assertOk()->content;

        expect(settingsTestXpath($html, '//label[@for="pluginName"]'))->toBe(['Plugin name'])
            ->and(settingsTestXpath($html, '//*[@id="pluginName-instructions"]'))->toBe(['The name shown in the control panel navigation and on the inbox pages.'])
            ->and(settingsTestXpath($html, '//input[@id="pluginName"]/@placeholder'))->toBe(['Hiccup'])
            ->and(settingsTestXpath($html, '//input[@id="pluginName"]/@maxlength'))->toBe(['64']);
    });

    it('saves a name of up to 64 characters, trimmed', function() {
        $name = str_repeat('n', 64);

        $this->post('actions/hiccup/settings/save', settingsTestBody(['pluginName' => "  $name  "]))->assertRedirect();

        expect(settingsTestStored()['pluginName'])->toBe($name);
    });

    it('refuses 65 characters on the General tab and stores nothing', function() {
        $before = settingsTestStored()['pluginName'] ?? null;

        $html = $this->post('actions/hiccup/settings/save', settingsTestBody(['pluginName' => str_repeat('n', 65)]))->assertOk()->content;

        expect(Hiccup::getInstance()->getSettings()->getErrors('pluginName'))->not->toBeEmpty()
            ->and(settingsTestStored()['pluginName'] ?? null)->toBe($before)
            ->and(settingsTestXpath($html, '//div[@id="tabs"]//a[@aria-selected="true"]/@href'))->toBe(['#hc-settings-general'])
            ->and(settingsTestXpath($html, '//div[@id="tabs"]//a[@role="tab"][contains(concat(" ", @class, " "), " error ")]/@href'))->toBe(['#hc-settings-general']);
    });

    it('names the navigation, the breadcrumb and the permissions heading, while the inbox keeps its own title', function() {
        $name = 'Site & "Problems"';
        Hiccup::getInstance()->getSettings()->pluginName = $name;

        $inbox = $this->get('admin/hiccup')->assertOk()->content;
        $settings = $this->get('admin/hiccup/settings')->assertOk()->content;
        // Craft keeps the permission list for the life of the service, so a fresh one is asked.
        $headings = array_column((new UserPermissions())->getAllPermissions(), 'heading');

        expect(Hiccup::getInstance()->getCpNavItem()['label'] ?? null)->toBe($name)
            ->and(settingsTestXpath($inbox, '//h1'))->toContain('Inbox')
            ->and(settingsTestXpath($inbox, '//h1'))->not->toContain($name)
            ->and(settingsTestXpath($inbox, '(//title)[1]'))->toBe(['Inbox - Craft 5'])
            ->and($inbox)->not->toContain('& "Problems"')
            ->and(settingsTestXpath($settings, '//ul[@id="crumb-list"]/li[1]'))->toBe([$name])
            // Craft adds `site=` to CP URLs on a multi-site install, so only the path is compared.
            ->and((string)parse_url(settingsTestXpath($settings, '//ul[@id="crumb-list"]/li[1]//a/@href')[0] ?? '', PHP_URL_PATH))->toEndWith('/hiccup')
            ->and($headings)->toContain($name)
            ->and($headings)->not->toContain('Hiccup');
    });

    it('disables the field with the config warning when a config file sets the name', function() {
        $html = '';

        settingsTestWithConfigFile(['pluginName' => 'From Config'], function() use (&$html) {
            $html = $this->get('admin/hiccup/settings')->assertOk()->content;
        });

        expect(settingsTestXpath($html, '//input[@id="pluginName"]/@disabled'))->toHaveCount(1)
            ->and(settingsTestXpath($html, '//*[@id="pluginName-warning"]//code'))->toBe(['pluginName']);
    });

    it('cuts a config value to 64 characters and drops < and >, since a config value skips validation', function() {
        Hiccup::getInstance()->getSettings()->pluginName = '  <b>' . str_repeat('n', 300) . '  ';

        expect(Hiccup::getInstance()->getDisplayName())->toBe('b' . str_repeat('n', 63))
            ->and(mb_strlen(Hiccup::getInstance()->getDisplayName()))->toBe(SettingsModel::MAX_PLUGIN_NAME_LENGTH)
            ->and(Hiccup::getInstance()->getCpNavItem()['label'] ?? null)->toBe('b' . str_repeat('n', 63));
    });

    it('refuses < and > in the name', function(string $name) {
        $before = settingsTestStored()['pluginName'] ?? null;

        $this->post('actions/hiccup/settings/save', settingsTestBody(['pluginName' => $name]))->assertOk();

        expect(Hiccup::getInstance()->getSettings()->getErrors('pluginName'))->toBe(['Use plain text, without < or >.'])
            ->and(settingsTestStored()['pluginName'] ?? null)->toBe($before);
    })->with(['Site <Problems>', 'a > b', '<script>']);

    it('keeps the tabs and leaves no input enabled in any shared pane but the two test buttons when admin changes are off, while the editor link stays editable', function() {
        Craft::$app->getConfig()->getGeneral()->allowAdminChanges = false;

        $html = $this->get('admin/hiccup/settings')->assertOk()->content;
        $shared = '//div[@role="tabpanel"][@id != "hc-settings-' . SettingsController::PERSONAL_TAB . '"]';
        $controls = $shared . '//*[self::input or self::select or self::textarea or self::button]';
        $enabled = $controls . '[not(@disabled)][not(@type="hidden")]';

        expect(settingsTestXpath($html, '//div[@id="tabs"]//a[@role="tab"]'))->toHaveCount(6)
            ->and(settingsTestXpath($html, $controls))->not->toBe([])
            ->and(settingsTestXpath($html, $enabled . '[not(@data-hc-test-alert)][not(@data-hc-test-slack)]'))->toHaveCount(0)
            ->and(settingsTestXpath($html, $enabled))->toHaveCount(2)
            ->and(settingsTestXpath($html, '//*[@id="hc-settings-' . SettingsController::PERSONAL_TAB . '"]//*[self::input or self::select][@disabled]'))->toBe([]);
    });
});
