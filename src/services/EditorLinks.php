<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

namespace johnhenry\hiccup\services;

use Craft;
use craft\base\Component;
use craft\config\BaseConfig;
use craft\elements\User;
use craft\helpers\App;
use craft\helpers\Json;
use craft\helpers\UrlHelper;
use craft\web\View;
use johnhenry\hiccup\controllers\SettingsController;
use johnhenry\hiccup\models\EditorPreference;
use johnhenry\hiccup\models\SettingsModel;
use yii\db\Exception as DbException;

/**
 * Reads and saves each user's editor link, kept in their Craft user
 * preferences, and hands it to the control panel scripts.
 *
 * A site can set a default in `config/hiccup.php` under `editorLink`.
 * It applies to anyone who has not saved a link of their own, and is never
 * stored: not in project config, not in the plugin settings, not on accounts.
 *
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */
class EditorLinks extends Component
{
    // =========================================================================
    // Const Properties
    // =========================================================================

    /**
     * @var string The action the scripts post a preference to.
     */
    public const SAVE_ACTION = 'hiccup/editor/save';

    /**
     * @var string The action that removes the user's own link, so the site default applies.
     */
    public const RESET_ACTION = 'hiccup/editor/reset';

    /**
     * @var string The link in effect is the one the user saved.
     */
    public const SOURCE_USER = 'user';

    /**
     * @var string The link in effect is the site default from the config file.
     */
    public const SOURCE_SITE = 'site';

    // =========================================================================
    // Private Properties
    // =========================================================================

    /**
     * @var EditorPreference|false|null The site default: false until read, null when there is none or it is not valid.
     */
    private EditorPreference|false|null $_siteDefault = false;

    // =========================================================================
    // Public Methods
    // =========================================================================

    /**
     * Returns the site default editor link from `config/hiccup.php`, or null when there is none.
     *
     * Each value goes through `App::parseEnv()`, so it can be an environment
     * variable such as `$HICCUP_EDITOR` or plain text. A default whose
     * editor is empty or `none`, such as one whose variable is not set on this
     * environment, means no default. A default that fails the rules a saved
     * link must pass is ignored, with a warning in the log. The file is read
     * once per request, so the warning is logged once per request too.
     *
     * @return EditorPreference|null The default.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function getSiteDefault(): ?EditorPreference
    {
        if ($this->_siteDefault === false) {
            $this->_siteDefault = $this->_readSiteDefault();
        }

        return $this->_siteDefault;
    }

    /**
     * Where the editor link in effect for a user comes from.
     *
     * A link the user saved wins, even one set to no editor; otherwise the
     * site default applies when there is one.
     *
     * @param User $user The user.
     * @return string|null [[SOURCE_USER]], [[SOURCE_SITE]], or null when neither applies.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function getSource(User $user): ?string
    {
        if ($this->hasPreference($user)) {
            return self::SOURCE_USER;
        }

        return $this->getSiteDefault() !== null ? self::SOURCE_SITE : null;
    }

    /**
     * Returns the editor link in effect for a user: their own, else the site default, else no editor.
     *
     * @param User $user The user.
     * @return EditorPreference The preference.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function getEffectivePreference(User $user): EditorPreference
    {
        if ($this->hasPreference($user)) {
            return $this->getPreference($user);
        }

        return $this->getSiteDefault() ?? new EditorPreference();
    }

    /**
     * Returns a user's editor link, or no editor when they have none or what is stored is not valid.
     *
     * @param User $user The user.
     * @return EditorPreference The preference.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function getPreference(User $user): EditorPreference
    {
        return EditorPreference::fromStored($user->getPreference(EditorPreference::USER_PREFERENCE_KEY));
    }

    /**
     * Whether a user has saved an editor link at all.
     *
     * @param User $user The user.
     * @return bool
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function hasPreference(User $user): bool
    {
        return is_array($user->getPreference(EditorPreference::USER_PREFERENCE_KEY));
    }

    /**
     * Saves a user's editor link, when it passes validation.
     *
     * The user's other preferences are kept.
     *
     * @param User $user The user.
     * @param EditorPreference $preference The preference, which carries its errors when it fails.
     * @return bool Whether it was saved.
     * @throws DbException If writing the preferences fails.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function savePreference(User $user, EditorPreference $preference): bool
    {
        if (!$preference->validate()) {
            return false;
        }

        Craft::$app->getUsers()->saveUserPreferences($user, [
            EditorPreference::USER_PREFERENCE_KEY => $preference->toArray(),
        ]);

        return true;
    }

    /**
     * Removes a user's own editor link, so the site default, if any, applies to them.
     *
     * The user's other preferences are kept.
     *
     * @param User $user The user.
     * @return void
     * @throws DbException If writing the preferences fails.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function resetPreference(User $user): void
    {
        Craft::$app->getUsers()->saveUserPreferences($user, [
            EditorPreference::USER_PREFERENCE_KEY => null,
        ]);
    }

    /**
     * Whether a preference is what a user with no link of their own already gets: the site default, or no editor when there is none.
     *
     * @param User $user The user.
     * @param EditorPreference $preference The preference.
     * @return bool False when the user has saved a link of their own.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function matchesUnsetPreference(User $user, EditorPreference $preference): bool
    {
        return !$this->hasPreference($user)
            && $this->getEffectivePreference($user)->toArray() === $preference->toArray();
    }

    /**
     * Gives the page's scripts the editor link in effect, as
     * `window.Hiccup.editorConfig`: `preference` (null when neither the
     * account nor the site has one), `source` ([[SOURCE_USER]],
     * [[SOURCE_SITE]] or null, so a link kept in the browser is moved over
     * unless the account has its own), `saveAction`, and `settingsUrl`, the
     * "Your editor link" tab, where the trace sends someone with no editor
     * link. The values are resolved, never environment variable names. The
     * paths are people's own text, so the JSON is encoded to be safe inside a
     * script tag.
     *
     * @param View $view The view to register it with.
     * @param User $user The user.
     * @return void
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function registerJsConfig(View $view, User $user): void
    {
        $source = $this->getSource($user);
        $config = [
            'preference' => $source !== null ? $this->getEffectivePreference($user)->toArray() : null,
            'source' => $source,
            'saveAction' => self::SAVE_ACTION,
            'settingsUrl' => UrlHelper::cpUrl('hiccup/settings') . '#hc-settings-' . SettingsController::PERSONAL_TAB,
        ];

        $view->registerJs(
            'window.Hiccup = window.Hiccup || {}; window.Hiccup.editorConfig = ' . Json::htmlEncode($config) . ';',
            View::POS_HEAD,
        );
    }

    // =========================================================================
    // Private Methods
    // =========================================================================

    /**
     * Reads and checks the site default, logging a warning when one is set but not valid.
     *
     * @return EditorPreference|null The default, or null when there is none or it is not valid.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _readSiteDefault(): ?EditorPreference
    {
        $values = $this->_siteDefaultValues();

        if ($values === null) {
            return null;
        }

        if ($values === false) {
            Craft::warning('The editorLink default in config/hiccup.php is ignored: it must be an array.', 'hiccup');

            return null;
        }

        $preference = EditorPreference::fromValues($values);

        if ($preference->kind === '' || $preference->kind === EditorPreference::KIND_NONE) {
            return null;
        }

        if (!$preference->validate()) {
            $errors = [];

            foreach ($preference->getFirstErrors() as $attribute => $error) {
                $errors[] = "$attribute: $error";
            }

            Craft::warning('The editorLink default in config/hiccup.php is ignored: ' . implode(' ', $errors), 'hiccup');

            return null;
        }

        return $preference;
    }

    /**
     * Reads the `editorLink` values from `config/hiccup.php`, each resolved through `App::parseEnv()`.
     *
     * Values that are not strings, and variables that are not set, read as
     * empty. A file that returns a callable or a config object has no default.
     *
     * @return array<string, string>|false|null The values by name, null when there is no default, or false when `editorLink` is not an array.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _siteDefaultValues(): array|false|null
    {
        $config = Craft::$app->getConfig()->getConfigFromFile('hiccup');

        if ($config instanceof BaseConfig || !is_array($config) || !array_key_exists(SettingsModel::EDITOR_LINK_CONFIG_KEY, $config)) {
            return null;
        }

        $raw = $config[SettingsModel::EDITOR_LINK_CONFIG_KEY];

        if ($raw === null) {
            return null;
        }

        if (!is_array($raw)) {
            return false;
        }

        $values = [];

        foreach (['kind', 'template', 'from', 'to', 'project', 'distro'] as $name) {
            $value = $raw[$name] ?? '';
            $resolved = is_string($value) ? App::parseEnv($value) : null;
            $values[$name] = is_string($resolved) ? $resolved : '';
        }

        return $values;
    }
}
