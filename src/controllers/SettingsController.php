<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

namespace johnhenry\hiccup\controllers;

use Craft;
use craft\elements\User;
use craft\web\Controller;
use craft\web\View;
use johnhenry\hiccup\Hiccup;
use johnhenry\hiccup\issues\IssueDraft;
use johnhenry\hiccup\mcp\HiccupCapability;
use johnhenry\hiccup\models\EditorPreference;
use johnhenry\hiccup\models\SettingsModel;
use johnhenry\hiccup\services\EditorLinks;
use yii\base\InvalidConfigException;
use yii\db\Exception as DbException;
use yii\web\BadRequestHttpException;
use yii\web\ForbiddenHttpException;
use yii\web\MethodNotAllowedHttpException;
use yii\web\Response;

/**
 * The plugin's settings screen and its save action.
 *
 * Anyone who may view the inbox gets the screen, with a "Your editor link"
 * tab for their own editor link, which is kept on their account. Admins also
 * get the shared settings tabs, whatever `allowAdminChanges` says, so a
 * production admin can still see how the plugin is set up. The shared
 * settings save only for an admin while admin changes are allowed, checked on
 * the server as well as by the read-only form; the personal tab saves for
 * everyone, always.
 *
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */
class SettingsController extends Controller
{
    // =========================================================================
    // Const Properties
    // =========================================================================

    /**
     * @var array<string, string[]> The settings on each tab of the screen, by tab, in tab order.
     */
    public const TAB_SETTINGS = [
        'general' => ['pluginName'],
        'recording' => [
            'enabled',
            'captureConsole',
            'captureQueue',
            'recordCpErrors',
            'recordUser403s',
            'recordCsrfFailures',
            'storeRequestDetails',
            'occurrencesPerError',
            'captureAllPluginLogs',
            'captureLogCategories',
            'ignoredExceptions',
        ],
        'alerts' => ['alertRecipients', 'slackWebhookUrl', 'alertCooldownMinutes'],
        'github' => ['githubEnabled', 'githubRepository', 'githubToken', 'githubLabels'],
        'data' => ['retentionDays', 'erasureLogDays', 'maxPerErrorPerMinute', 'maxPerMinute', 'mcpEnabled', 'mcpIncludeRequestDetails'],
    ];

    /**
     * @var string The tab holding the user's own editor link, after the shared settings tabs.
     */
    public const PERSONAL_TAB = 'editor';

    /**
     * @var int The most addresses one test alert goes to.
     */
    public const TEST_ALERT_MAX_RECIPIENTS = 10;

    /**
     * @var int Seconds a user waits between test alerts.
     */
    public const TEST_ALERT_INTERVAL = 10;

    /**
     * @var string The cache key prefix for the test alert wait; the user ID follows it.
     */
    public const TEST_ALERT_THROTTLE_KEY = 'hiccup:test-alert:';

    /**
     * @var string The cache key prefix for the Slack test message wait; the user ID follows it.
     */
    public const TEST_SLACK_THROTTLE_KEY = 'hiccup:test-slack:';

    // =========================================================================
    // Protected Properties
    // =========================================================================

    /**
     * @inheritdoc
     */
    protected array|bool|int $allowAnonymous = false;

    // =========================================================================
    // Public Methods
    // =========================================================================

    /**
     * Shows the settings screen: the shared tabs for an admin, read-only when
     * admin changes are disallowed, and everyone's own editor link tab.
     *
     * @return Response The rendered page.
     * @throws ForbiddenHttpException If the user may not view the inbox.
     * @throws InvalidConfigException If the editor links service cannot be created.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function actionIndex(): Response
    {
        $this->requirePermission(ErrorsController::PERMISSION_VIEW);

        return $this->_render($this->_settings(), Hiccup::getInstance()->getEditorLinks()->getEffectivePreference($this->_user()));
    }

    /**
     * Saves the screen: the user's editor link, and the shared settings when
     * the user may change them.
     *
     * Both are validated before either is saved, so one Save never half
     * applies. Shared settings posted by someone who may not change them (a
     * non-admin, or an admin while admin changes are disallowed) are ignored;
     * the admin's notice says the shared settings are locked rather than
     * saved. Every shared field is read by name, and a field that was not posted (a
     * disabled one) keeps its current value. Values a config file overrides
     * are not written to project config, which keeps whatever it held for them.
     * An admin with no editor link of their own who saves the shared tabs
     * with the link in effect left as it was stores nothing, so they keep
     * following the site default, or one added later.
     *
     * @return Response A redirect back to the screen, or the screen again with the errors.
     * @throws BadRequestHttpException If a value is not a single value.
     * @throws ForbiddenHttpException If the user may not view the inbox.
     * @throws InvalidConfigException If the editor links service cannot be created.
     * @throws MethodNotAllowedHttpException If the request is not a POST.
     * @throws DbException If writing the editor link fails.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function actionSave(): Response
    {
        $this->requirePostRequest();
        $this->requirePermission(ErrorsController::PERMISSION_VIEW);

        $user = $this->_user();
        $editorLinks = Hiccup::getInstance()->getEditorLinks();
        $posted = $this->request->getBodyParam('editor');
        $editor = $posted !== null ? EditorPreference::fromPost($posted) : null;
        $canChangeShared = $user->admin && Craft::$app->getConfig()->getGeneral()->allowAdminChanges;
        $sharedLocked = $user->admin && !$canChangeShared && $this->request->getBodyParam('settings') !== null;
        $settings = $this->_settings();
        $data = [];

        if ($canChangeShared) {
            $data = $this->_sharedData($settings);
            // What savePluginSettings() applies and validates, so the result matches what it would decide.
            $settings->setAttributes($data, false);
        }

        $editorValid = $editor === null || $editor->validate();
        $sharedValid = !$canChangeShared || $settings->validate();

        if (
            !$editorValid
            || !$sharedValid
            || ($canChangeShared && !Craft::$app->getPlugins()->savePluginSettings(Hiccup::getInstance(), $data))
        ) {
            $this->setFailFlash(Craft::t('hiccup', 'Those settings could not be saved. Check the tabs and fields marked below and try again.'));

            return $this->_render($settings, $editor ?? $editorLinks->getEffectivePreference($user));
        }

        // The tab is filled with the link in effect for someone with no link
        // of their own, so an admin saving the shared tabs posts it back
        // unchanged. That is not taken as choosing it, or a default could
        // never reach them again. The tab on its own still saves it as theirs.
        $keepsDefault = $editor !== null
            && $this->request->getBodyParam('settings') !== null
            && $editorLinks->matchesUnsetPreference($user, $editor);
        $followsDefault = $keepsDefault && $editorLinks->getSiteDefault() !== null
            ? ' ' . Craft::t('hiccup', 'Your editor link still follows this site’s default.')
            : '';

        if ($editor !== null && !$keepsDefault) {
            $editorLinks->savePreference($user, $editor);
        }

        if (!$sharedLocked) {
            $this->setSuccessFlash(Craft::t('app', 'Settings saved.') . $followsDefault);
        } elseif ($editor !== null && !$keepsDefault) {
            $this->setSuccessFlash(Craft::t('hiccup', 'Your editor link was saved. The shared settings are locked while admin changes are off.'));
        } else {
            $this->setFailFlash(Craft::t('hiccup', 'The shared settings are locked while admin changes are off.') . $followsDefault);
        }

        return $this->redirectToPostedUrl();
    }

    /**
     * Sends a test alert to the recipients in the field, saved or not.
     *
     * The posted value is used, so unsaved edits can be tried before saving.
     * When a config file sets the recipients the field is disabled and the
     * configured value is used. It needs an admin but not admin changes, since
     * it changes nothing. One request goes to at most
     * [[TEST_ALERT_MAX_RECIPIENTS]] addresses, and each user can send one every
     * [[TEST_ALERT_INTERVAL]] seconds, so the endpoint can't be used to mail
     * from the site's sender in bulk. The throttle is the cache's `add()`,
     * which Craft's default file cache does not make atomic, so two requests
     * at the same instant can both get through.
     *
     * @return Response JSON: `success` and `sent`, or a 400 (429 while throttled) with `success` false and `error`.
     * @throws BadRequestHttpException If the request does not accept JSON.
     * @throws ForbiddenHttpException If the user is not an admin.
     * @throws MethodNotAllowedHttpException If the request is not a POST.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function actionSendTestAlert(): Response
    {
        $this->requireAdmin(requireAdminChanges: false);
        $this->requirePostRequest();
        $this->requireAcceptsJson();

        $settings = $this->_settings();
        $list = in_array('alertRecipients', SettingsModel::configuredKeys(), true)
            ? $settings->alertRecipients
            : $this->request->getBodyParam('alertRecipients', $settings->alertRecipients);
        $alerts = Hiccup::getInstance()->getAlerts();
        $recipients = $alerts->parseRecipients(is_string($list) ? $list : '');

        if ($recipients === []) {
            return $this->_fail(Craft::t('hiccup', 'Add at least one valid address first.'));
        }

        if (count($recipients) > self::TEST_ALERT_MAX_RECIPIENTS) {
            return $this->_fail(Craft::t('hiccup', 'Use {max} addresses or fewer for a test alert.', ['max' => self::TEST_ALERT_MAX_RECIPIENTS]));
        }

        $throttleKey = self::TEST_ALERT_THROTTLE_KEY . Craft::$app->getUser()->getId();

        if (!Craft::$app->getCache()->add($throttleKey, true, self::TEST_ALERT_INTERVAL)) {
            return $this->_fail(Craft::t('hiccup', 'Wait a few seconds before sending another test alert.'), 429);
        }

        if (!$alerts->sendTest($recipients)) {
            return $this->_fail(Craft::t('hiccup', 'Craft could not send the email. Check the email settings in Settings → Email.'));
        }

        return $this->asJson(['success' => true, 'sent' => count($recipients)]);
    }

    /**
     * Posts a test message to the Slack webhook in the field, saved or not.
     *
     * Gated like the test alert: it needs an admin but not admin changes,
     * since it changes nothing, and each user can send one every
     * [[TEST_ALERT_INTERVAL]] seconds. The posted value is checked as saving
     * would check it, so it has to be an environment variable reference; a
     * config file value is used as it is. Either way only a Slack incoming
     * webhook URL is ever requested. No answer repeats the URL, which is a secret.
     *
     * @return Response JSON: `success`, or a 400 (429 while throttled) with `success` false and `error`.
     * @throws BadRequestHttpException If the request does not accept JSON.
     * @throws ForbiddenHttpException If the user is not an admin.
     * @throws MethodNotAllowedHttpException If the request is not a POST.
     *
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public function actionSendTestSlack(): Response
    {
        $this->requireAdmin(requireAdminChanges: false);
        $this->requirePostRequest();
        $this->requireAcceptsJson();

        $settings = $this->_settings();
        $fromConfig = in_array('slackWebhookUrl', SettingsModel::configuredKeys(), true);
        $posted = $fromConfig ? $settings->slackWebhookUrl : $this->request->getBodyParam('slackWebhookUrl', $settings->slackWebhookUrl);
        $value = is_string($posted) ? trim($posted) : '';

        if ($value === '') {
            return $this->_fail(Craft::t('hiccup', 'Add a Slack webhook URL first.'));
        }

        if (!$fromConfig) {
            $check = new SettingsModel(['slackWebhookUrl' => $value]);

            if (!$check->validate(['slackWebhookUrl'])) {
                return $this->_fail((string)$check->getFirstError('slackWebhookUrl'));
            }
        }

        $alerts = Hiccup::getInstance()->getAlerts();
        $url = $alerts->resolveSlackWebhookUrl($value);

        if ($url === null) {
            return $this->_fail(Craft::t('hiccup', 'That setting doesn’t hold a Slack incoming webhook URL in this environment. Check the variable is set here.'));
        }

        $throttleKey = self::TEST_SLACK_THROTTLE_KEY . Craft::$app->getUser()->getId();

        if (!Craft::$app->getCache()->add($throttleKey, true, self::TEST_ALERT_INTERVAL)) {
            return $this->_fail(Craft::t('hiccup', 'Wait a few seconds before sending another test message.'), 429);
        }

        if (!$alerts->sendTestSlack($url)) {
            return $this->_fail(Craft::t('hiccup', 'Slack did not accept the test message. Check the webhook URL, and the log for what Slack said.'));
        }

        return $this->asJson(['success' => true]);
    }

    // =========================================================================
    // Private Methods
    // =========================================================================

    /**
     * A posted boolean.
     *
     * @param string $name The setting name.
     * @param bool $current The value used when the field was not posted.
     * @return bool The value.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _bool(string $name, bool $current): bool
    {
        return (bool)$this->_param($name, $current);
    }

    /**
     * A JSON failure.
     *
     * @param string $message The message to show.
     * @param int $status The HTTP status.
     * @return Response
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _fail(string $message, int $status = 400): Response
    {
        $this->response->setStatusCode($status);

        return $this->asJson(['success' => false, 'error' => $message]);
    }

    /**
     * A posted whole number.
     *
     * @param string $name The setting name.
     * @param int $current The value used when the field was not posted.
     * @return int The value.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _int(string $name, int $current): int
    {
        return (int)$this->_param($name, $current);
    }

    /**
     * The posted Labels setting, as the comma separated list it is stored as.
     *
     * The field posts one value per label, or a single empty value when every
     * label was removed. A single comma separated string is accepted too.
     * Anything else posted is dropped, as an issue's labels would be.
     *
     * @param string $current The value used when the field was not posted.
     * @return string The labels, joined with ", ".
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _labels(string $current): string
    {
        $posted = $this->request->getBodyParam('settings[githubLabels]');

        if ($posted === null) {
            return $current;
        }

        return implode(', ', IssueDraft::labelsFromPost($posted));
    }

    /**
     * A posted comma separated list, split, trimmed and stripped of empty items.
     *
     * @param string $name The setting name.
     * @param string[] $current The value used when the field was not posted.
     * @return string[] The items.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _list(string $name, array $current): array
    {
        $posted = $this->_param($name, null);

        if ($posted === null) {
            return $current;
        }

        return $this->_split((string)$posted);
    }

    /**
     * A posted settings value, which has to be a single value.
     *
     * @param string $name The setting name.
     * @param mixed $current The value used when the field was not posted.
     * @return mixed The posted value, or the current one.
     * @throws BadRequestHttpException If the value is an array.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _param(string $name, mixed $current): mixed
    {
        $value = $this->request->getBodyParam("settings[$name]", $current);

        if (is_array($value)) {
            throw new BadRequestHttpException("The setting $name must be a single value.");
        }

        return $value;
    }

    /**
     * Renders the settings screen.
     *
     * The template mode is named because a save that comes back with errors
     * renders from an action request, which is a site request whenever the
     * form posted somewhere other than under the control panel trigger.
     * `errorTabs` lists the tabs holding a setting with an error, in tab
     * order, so the screen can open the first and mark them all. The shared
     * tabs render only for an admin; `readOnly` applies to them alone.
     * `root` is the project root, which the editor link's server path hint shows.
     * `editorSource` says whether the link in effect is the user's own or the
     * site default, and `hasSiteDefault` whether there is a default to go back to.
     * After a refused save the form holds what was posted, so the site default
     * is named only while the form still shows it. `mcpAvailable` says whether
     * this Craft version can serve the MCP tools. `slackWebhookWarning` is set
     * when the Slack webhook variable's name would let Craft show its value.
     *
     * @param SettingsModel $settings The settings to show.
     * @param EditorPreference $editor The editor link to show.
     * @return Response The rendered page.
     * @throws InvalidConfigException If the editor links service cannot be created.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _render(SettingsModel $settings, EditorPreference $editor): Response
    {
        $user = $this->_user();
        $isAdmin = $user->admin;
        $editorLinks = Hiccup::getInstance()->getEditorLinks();
        $errorTabs = $isAdmin ? array_keys(array_filter(
            self::TAB_SETTINGS,
            static fn(array $names): bool => array_intersect($names, array_keys($settings->getErrors())) !== [],
        )) : [];

        if ($editor->hasErrors()) {
            $errorTabs[] = self::PERSONAL_TAB;
        }

        $editorSource = $editorLinks->getSource($user);

        if ($editorSource === EditorLinks::SOURCE_SITE && !$editorLinks->matchesUnsetPreference($user, $editor)) {
            $editorSource = null;
        }

        return $this->renderTemplate('hiccup/_settings/index', [
            'displayName' => Hiccup::getInstance()->getDisplayName(),
            'errorTabs' => $errorTabs,
            'settings' => $settings,
            'editor' => $editor,
            'editorSource' => $editorSource,
            'hasSiteDefault' => $editorLinks->getSiteDefault() !== null,
            'isAdmin' => $isAdmin,
            'root' => Craft::getAlias('@root'),
            'config' => array_fill_keys(SettingsModel::configuredKeys(), true),
            'readOnly' => !Craft::$app->getConfig()->getGeneral()->allowAdminChanges,
            'mcpAvailable' => HiccupCapability::isSupported(),
            'slackWebhookWarning' => $this->_slackWebhookWarning($settings->slackWebhookUrl),
        ], View::TEMPLATE_MODE_CP);
    }

    /**
     * The plugin's settings.
     *
     * @return SettingsModel The settings.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _settings(): SettingsModel
    {
        /** @var SettingsModel $settings */
        $settings = Hiccup::getInstance()->getSettings();

        return $settings;
    }

    /**
     * The posted shared settings, as the data to save.
     *
     * Values a config file overrides are swapped for what project config
     * holds, or left out when it holds nothing, so they are never written.
     *
     * @param SettingsModel $settings The current settings, which take the posted values.
     * @return array<string, mixed> The settings to save.
     * @throws BadRequestHttpException If a value is not a single value.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _sharedData(SettingsModel $settings): array
    {
        $settings->pluginName = $this->_string('pluginName', $settings->pluginName);
        $settings->enabled = $this->_bool('enabled', $settings->enabled);
        $settings->captureConsole = $this->_bool('captureConsole', $settings->captureConsole);
        $settings->captureQueue = $this->_bool('captureQueue', $settings->captureQueue);
        $settings->recordCpErrors = $this->_bool('recordCpErrors', $settings->recordCpErrors);
        $settings->recordUser403s = $this->_bool('recordUser403s', $settings->recordUser403s);
        $settings->recordCsrfFailures = $this->_bool('recordCsrfFailures', $settings->recordCsrfFailures);
        $settings->retentionDays = $this->_int('retentionDays', $settings->retentionDays);
        $settings->erasureLogDays = $this->_int('erasureLogDays', $settings->erasureLogDays);
        $settings->alertRecipients = $this->_string('alertRecipients', $settings->alertRecipients);
        $settings->slackWebhookUrl = $this->_string('slackWebhookUrl', $settings->slackWebhookUrl);
        $settings->alertCooldownMinutes = $this->_int('alertCooldownMinutes', $settings->alertCooldownMinutes);
        $settings->maxPerErrorPerMinute = $this->_int('maxPerErrorPerMinute', $settings->maxPerErrorPerMinute);
        $settings->maxPerMinute = $this->_int('maxPerMinute', $settings->maxPerMinute);
        $settings->storeRequestDetails = $this->_bool('storeRequestDetails', $settings->storeRequestDetails);
        $settings->occurrencesPerError = $this->_int('occurrencesPerError', $settings->occurrencesPerError);
        $settings->captureAllPluginLogs = $this->_bool('captureAllPluginLogs', $settings->captureAllPluginLogs);
        $settings->captureLogCategories = $this->_list('captureLogCategories', $settings->captureLogCategories);
        $settings->githubEnabled = $this->_bool('githubEnabled', $settings->githubEnabled);
        $settings->githubRepository = $this->_string('githubRepository', $settings->githubRepository);
        $settings->githubToken = $this->_string('githubToken', $settings->githubToken);
        $settings->githubLabels = $this->_labels($settings->githubLabels);
        $settings->mcpEnabled = $this->_bool('mcpEnabled', $settings->mcpEnabled);
        $settings->mcpIncludeRequestDetails = $this->_bool('mcpIncludeRequestDetails', $settings->mcpIncludeRequestDetails);

        $data = $settings->toArray();
        $stored = Craft::$app->getProjectConfig()->get('plugins.hiccup.settings') ?? [];

        foreach (SettingsModel::configuredKeys() as $key) {
            if (!array_key_exists($key, $data)) {
                continue;
            }

            if (is_array($stored) && array_key_exists($key, $stored)) {
                $data[$key] = $stored[$key];
            } else {
                unset($data[$key]);
            }
        }

        return $data;
    }

    /**
     * Returns the warning for a Slack webhook variable whose name Craft doesn't count as sensitive.
     *
     * Craft shows the value of any such variable in the environment variable
     * suggestions of the control panel's settings fields, so the webhook URL
     * would be on show there. It is a warning, not an error, so the setting
     * still saves.
     *
     * @param string $value The setting's value.
     * @return string|null The warning, or null when the value names no variable or one Craft keeps hidden.
     *
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _slackWebhookWarning(string $value): ?string
    {
        if (preg_match('/^\$(\w+)$/', trim($value), $match) !== 1) {
            return null;
        }

        if (Craft::$app->getSecurity()->isSensitive($match[1])) {
            return null;
        }

        return Craft::t('hiccup', 'Craft shows the value of `{name}` in its environment variable suggestions, so the webhook URL can be read there. Rename the variable so its name includes `SECRET`, such as `$HICCUP_SLACK_WEBHOOK_SECRET`.', [
            'name' => '$' . $match[1],
        ]);
    }

    /**
     * Splits a comma separated string into trimmed, non-empty items.
     *
     * @param string $value The string.
     * @return string[] The items.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _split(string $value): array
    {
        return array_values(array_filter(
            array_map('trim', explode(',', $value)),
            static fn(string $item): bool => $item !== '',
        ));
    }

    /**
     * A posted string, trimmed.
     *
     * @param string $name The setting name.
     * @param string $current The value used when the field was not posted.
     * @return string The value.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _string(string $name, string $current): string
    {
        return trim((string)$this->_param($name, $current));
    }

    /**
     * The signed-in user.
     *
     * @return User The user.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _user(): User
    {
        /** @var User $user */
        $user = Craft::$app->getUser()->getIdentity();

        return $user;
    }
}
