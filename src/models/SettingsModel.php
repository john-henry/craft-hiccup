<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

namespace johnhenry\hiccup\models;

use Craft;
use craft\base\Model;
use craft\config\BaseConfig;
use craft\helpers\App;
use johnhenry\hiccup\issues\GitHubIssueTracker;
use johnhenry\hiccup\issues\IssueDraft;
use johnhenry\hiccupcore\PolicyConfig;
use johnhenry\hiccupcore\SlackMessage;
use yii\validators\EmailValidator;

/**
 * Stores the plugin's settings.
 *
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */
class SettingsModel extends Model
{
    // =========================================================================
    // Const Properties
    // =========================================================================

    /**
     * @var int The longest plugin name, in characters.
     */
    public const MAX_PLUGIN_NAME_LENGTH = 64;

    /**
     * @var string The key in `config/hiccup.php` that holds the site's default editor link. It is not a setting.
     */
    public const EDITOR_LINK_CONFIG_KEY = 'editorLink';

    // =========================================================================
    // Public Properties
    // =========================================================================

    /**
     * @var string The name shown in the control panel navigation and on the inbox pages. Empty means "Hiccup".
     */
    public string $pluginName = '';

    /**
     * @var bool Whether errors are captured at all.
     */
    public bool $enabled = true;

    /**
     * @var bool Whether errors from console commands are captured.
     */
    public bool $captureConsole = true;

    /**
     * @var bool Whether errors from queue jobs are captured.
     */
    public bool $captureQueue = true;

    /**
     * @var bool Whether errors in control panel requests, including control panel action requests, are captured.
     */
    public bool $recordCpErrors = true;

    /**
     * @var bool Whether 403 errors for signed-in users are recorded.
     */
    public bool $recordUser403s = true;

    /**
     * @var bool Whether form submissions rejected by the CSRF check are recorded.
     */
    public bool $recordCsrfFailures = false;

    /**
     * @var bool Whether a web occurrence keeps its request: URL, headers, body, upload names and user agent, with credentials masked.
     */
    public bool $storeRequestDetails = true;

    /**
     * @var int How many of an error's newest occurrences are kept for stepping through.
     */
    public int $occurrencesPerError = 50;

    /**
     * @var int How many days an error is kept after it was last seen.
     */
    public int $retentionDays = 90;

    /**
     * @var int How many days an entry in the erasure log is kept.
     */
    public int $erasureLogDays = 90;

    /**
     * @var string The alert recipients, as a comma separated list of email addresses.
     */
    public string $alertRecipients = '';

    /**
     * @var string The Slack incoming webhook alerts are posted to, as an environment variable reference such as `$HICCUP_SLACK_WEBHOOK_SECRET`. Empty posts nothing.
     */
    public string $slackWebhookUrl = '';

    /**
     * @var int The minimum number of minutes between two alerts for the same error.
     */
    public int $alertCooldownMinutes = 60;

    /**
     * @var int The most occurrences of one error recorded in a minute.
     */
    public int $maxPerErrorPerMinute = 30;

    /**
     * @var int The most occurrences of all errors recorded in a minute.
     */
    public int $maxPerMinute = 300;

    /**
     * @var string[] The exception class names to skip, including their subclasses.
     */
    public array $ignoredExceptions = [];

    /**
     * @var string[] The log categories whose error messages are recorded, as exact names or `prefix*`.
     */
    public array $captureLogCategories = [];

    /**
     * @var bool Whether error logs are recorded from every installed plugin, under its handle or a class in its namespace, as well as the listed categories.
     */
    public bool $captureAllPluginLogs = false;

    /**
     * @var bool Whether errors can be filed as GitHub issues.
     */
    public bool $githubEnabled = false;

    /**
     * @var string The repository issues are filed in, as `owner/name`.
     */
    public string $githubRepository = '';

    /**
     * @var string The GitHub token, as an environment variable reference such as `$GITHUB_TOKEN`.
     */
    public string $githubToken = '';

    /**
     * @var string The labels a new issue gets, as a comma separated list.
     */
    public string $githubLabels = 'bug, hiccup';

    /**
     * @var bool Whether the Hiccup tools are offered through Craft's own MCP server. On by default. Craft's MCP server needs Craft 5.12.1 or later and is off until an admin turns it on, so nothing is offered until then.
     */
    public bool $mcpEnabled = true;

    /**
     * @var bool Whether MCP results include an occurrence's stored request method, headers and body, for people allowed to view request details.
     */
    public bool $mcpIncludeRequestDetails = false;

    // =========================================================================
    // Public Methods
    // =========================================================================

    /**
     * @inheritdoc
     *
     * @return array The validation rules.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function defineRules(): array
    {
        return [
            [['enabled', 'captureConsole', 'captureQueue', 'recordCpErrors', 'recordUser403s', 'recordCsrfFailures', 'storeRequestDetails', 'captureAllPluginLogs', 'githubEnabled', 'mcpEnabled', 'mcpIncludeRequestDetails'], 'boolean'],
            [['alertRecipients', 'slackWebhookUrl', 'githubRepository', 'githubToken', 'githubLabels'], 'string'],
            [['pluginName'], 'trim'],
            [['pluginName'], 'string', 'max' => self::MAX_PLUGIN_NAME_LENGTH],
            // Craft strips tags from the browser title, which would cut a name at the first `<`.
            [['pluginName'], 'match', 'pattern' => '/^[^<>]*$/', 'message' => Craft::t('hiccup', 'Use plain text, without < or >.')],
            [
                ['githubRepository', 'githubToken'],
                'required',
                'when' => static fn(self $model): bool => $model->githubEnabled,
            ],
            [
                ['githubRepository'],
                'match',
                'pattern' => GitHubIssueTracker::REPOSITORY_PATTERN,
                'when' => static fn(self $model): bool => $model->githubEnabled,
            ],
            [
                ['retentionDays', 'erasureLogDays', 'alertCooldownMinutes', 'maxPerErrorPerMinute', 'maxPerMinute'],
                'integer',
                'min' => 1,
            ],
            [['retentionDays', 'erasureLogDays'], 'integer', 'max' => 3650],
            [['occurrencesPerError'], 'integer', 'min' => 1, 'max' => 500],
            [['alertRecipients'], 'validateAlertRecipients'],
            [['slackWebhookUrl'], 'validateSlackWebhookUrl'],
            [['githubToken'], 'validateGithubToken'],
            [['githubLabels'], 'validateGithubLabels'],
            [['captureLogCategories'], 'each', 'rule' => ['string']],
        ];
    }

    /**
     * @inheritdoc
     *
     * Attributes a config file sets are left out of validation: the file owns
     * them, they are not written to project config, and the form cannot edit
     * them, so a value it supplies must not block saving the rest.
     *
     * @return string[] The attributes to validate.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function activeAttributes(): array
    {
        return array_values(array_diff(parent::activeAttributes(), self::configuredKeys()));
    }

    /**
     * Validates that every alert recipient is an email address or an environment variable reference.
     *
     * @param string $attribute The attribute being validated.
     * @return void
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function validateAlertRecipients(string $attribute): void
    {
        $validator = new EmailValidator();

        foreach (explode(',', $this->$attribute) as $entry) {
            $entry = trim($entry);

            if ($entry === '' || $this->_isEnvReference($entry) || $validator->validate($entry)) {
                continue;
            }

            $this->addError($attribute, Craft::t(
                'hiccup',
                '"{entry}" is neither an email address nor an environment variable such as $ALERT_EMAILS.',
                ['entry' => $entry],
            ));
        }
    }

    /**
     * Validates that the Slack webhook is empty or an environment variable reference that holds a Slack incoming webhook URL.
     *
     * A variable that isn't set here passes, since it may be set only on
     * the environments that post to Slack; sending checks it again. The URL
     * is a secret, so no message repeats it.
     *
     * @param string $attribute The attribute being validated.
     * @return void
     *
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public function validateSlackWebhookUrl(string $attribute): void
    {
        $value = $this->$attribute;

        if ($value === '') {
            return;
        }

        if (!$this->_isEnvReference($value)) {
            $this->addError($attribute, Craft::t(
                'hiccup',
                'Put the webhook URL in an environment variable and enter its name here, for example $HICCUP_SLACK_WEBHOOK_SECRET.',
            ));

            return;
        }

        $resolved = App::parseEnv($value);

        if ($resolved === null || (is_string($resolved) && SlackMessage::isWebhookUrl(trim($resolved)))) {
            return;
        }

        $this->addError($attribute, Craft::t(
            'hiccup',
            '{name} must hold a Slack incoming webhook URL, starting https://hooks.slack.com/services/.',
            ['name' => $value],
        ));
    }

    /**
     * Validates the labels against the limits a new issue has, with the same messages.
     *
     * @param string $attribute The attribute being validated.
     * @return void
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function validateGithubLabels(string $attribute): void
    {
        $labels = IssueDraft::parseLabels($this->$attribute);

        if (count($labels) > IssueDraft::MAX_LABELS) {
            $this->addError($attribute, Craft::t('hiccup', 'An issue can have at most {max} labels.', ['max' => IssueDraft::MAX_LABELS]));
        }

        foreach ($labels as $label) {
            if (mb_strlen($label) > IssueDraft::MAX_LABEL_LENGTH) {
                $this->addError($attribute, Craft::t('hiccup', 'Each label must be 1 to {max} characters.', ['max' => IssueDraft::MAX_LABEL_LENGTH]));

                return;
            }
        }
    }

    /**
     * Whether the labels go past the limits a new issue has.
     *
     * The settings screen refuses such a list, but a config file can still set
     * one, and then only the first labels, cut to length, are used.
     *
     * @return bool
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function githubLabelsOverLimits(): bool
    {
        $labels = IssueDraft::parseLabels($this->githubLabels);

        if (count($labels) > IssueDraft::MAX_LABELS) {
            return true;
        }

        foreach ($labels as $label) {
            if (mb_strlen($label) > IssueDraft::MAX_LABEL_LENGTH) {
                return true;
            }
        }

        return false;
    }

    /**
     * Validates that the GitHub token is empty or an environment variable reference.
     *
     * @param string $attribute The attribute being validated.
     * @return void
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function validateGithubToken(string $attribute): void
    {
        $value = $this->$attribute;

        if ($value === '' || $this->_isEnvReference($value)) {
            return;
        }

        $this->addError($attribute, Craft::t(
            'hiccup',
            'Put the token in an environment variable and enter its name here, for example $GITHUB_HICCUP_TOKEN.',
        ));
    }

    /**
     * The setting names `config/hiccup.php` defines.
     *
     * The file may return an array, a `BaseConfig` object or a callable. A
     * callable is only resolved against a live settings model, so it
     * contributes no keys here. `editorLink`, the site's default editor link,
     * is not a setting and is left out.
     *
     * @return string[] The setting names.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public static function configuredKeys(): array
    {
        $config = Craft::$app->getConfig()->getConfigFromFile('hiccup');

        if ($config instanceof BaseConfig) {
            $config = $config->toArray();
        }

        if (!is_array($config)) {
            return [];
        }

        return array_values(array_diff(array_map('strval', array_keys($config)), [self::EDITOR_LINK_CONFIG_KEY]));
    }

    /**
     * Builds the capture policy the core library decides with.
     *
     * @return PolicyConfig The policy for the current settings.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function toPolicyConfig(): PolicyConfig
    {
        return new PolicyConfig(
            enabled: $this->enabled,
            recordUser403s: $this->recordUser403s,
            ignoredExceptions: $this->ignoredExceptions,
            recordCsrfFailures: $this->recordCsrfFailures,
        );
    }

    // =========================================================================
    // Private Methods
    // =========================================================================

    /**
     * Whether a value is an environment variable reference such as `$NAME`.
     *
     * @param string $value The value.
     * @return bool Whether it is a reference.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _isEnvReference(string $value): bool
    {
        return preg_match('/^\$[A-Za-z_][A-Za-z0-9_]*$/', $value) === 1;
    }
}
