<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

namespace johnhenry\hiccup\log;

use Craft;
use johnhenry\hiccup\capture\Craft5Capture;
use johnhenry\hiccup\helpers\ExceptionLogText;
use johnhenry\hiccup\helpers\PluginAttribution;
use johnhenry\hiccup\helpers\RequestContext;
use johnhenry\hiccup\Hiccup;
use johnhenry\hiccup\models\SettingsModel;
use johnhenry\hiccupcore\CapturePolicy;
use johnhenry\hiccupcore\Fingerprinter;
use Throwable;
use yii\log\Logger;
use yii\log\Target;

/**
 * Records error-level log messages from the categories the settings list, and from every enabled plugin when `captureAllPluginLogs` is on.
 *
 * A message holding an exception the capture adapter already recorded in this
 * request is skipped, because Craft logs the exceptions it handles. The
 * plugin's own category is never recorded, so a failure while storing an
 * error cannot feed itself.
 *
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */
class HiccupLogTarget extends Target
{
    // =========================================================================
    // Const Properties
    // =========================================================================

    /**
     * @var string The plugin's own log category, which is never recorded.
     */
    public const OWN_CATEGORY = 'hiccup';

    // =========================================================================
    // Public Properties
    // =========================================================================

    /**
     * @inheritdoc
     */
    public $exportInterval = 1;

    /**
     * @inheritdoc
     *
     * Yii appends a message holding the request variables to every export,
     * which would be recorded as an error of its own.
     */
    public $logVars = [];

    // =========================================================================
    // Public Methods
    // =========================================================================

    /**
     * @inheritdoc
     *
     * @return void
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function init(): void
    {
        parent::init();

        $this->setLevels(Logger::LEVEL_ERROR);
        $this->except = [self::OWN_CATEGORY, self::OWN_CATEGORY . '*'];
        $this->categories = $this->_categories();
    }

    /**
     * @inheritdoc
     *
     * The category list is read again on every collection, so a settings
     * change applies without a restart. An empty list collects nothing, where
     * Yii would treat it as every category.
     *
     * @param array $messages The log messages.
     * @param bool $final Whether this is the last collection of the request.
     * @return void
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function collect($messages, $final): void
    {
        $this->categories = $this->_categories();

        if ($this->categories === []) {
            $this->messages = [];

            return;
        }

        parent::collect($messages, $final);
    }

    /**
     * @inheritdoc
     *
     * @return void
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function export(): void
    {
        try {
            /** @var SettingsModel $settings */
            $settings = Hiccup::getInstance()->getSettings();

            if (!$settings->enabled) {
                return;
            }

            $recorder = Hiccup::getInstance()->getRecorder();
            $url = RequestContext::url();
            $user = RequestContext::identity();
            $userContext = $user !== null ? RequestContext::userContext($user) : null;

            foreach ($this->messages as $message) {
                [$text, , $category] = $message;
                $category = (string)$category;

                if (str_starts_with($category, self::OWN_CATEGORY)) {
                    continue;
                }

                if ($text instanceof Throwable) {
                    // Craft logs the exceptions it handles under their own class, failed attempts of a job it will retry included.
                    if ($category === $text::class && !$this->_isListed($category, $settings)) {
                        continue;
                    }

                    if ($recorder->hasCaptured($text) || !$this->_shouldRecord($text, $user !== null, $settings)) {
                        continue;
                    }

                    $text = $text::class . ': ' . $text->getMessage();
                }

                if (!is_string($text)) {
                    $text = print_r($text, true);
                }

                $recorder->captureLog($category, $text, $url, $userContext);
            }
        } catch (Throwable $e) {
            try {
                Craft::warning('Could not record log messages: ' . ExceptionLogText::describe($e), self::OWN_CATEGORY);
            } catch (Throwable) {
                // Logging failed as well, so there is nowhere left to report to.
            }
        }
    }

    // =========================================================================
    // Private Methods
    // =========================================================================

    /**
     * Returns the categories to record, from the current settings.
     *
     * That is the listed categories and, while `captureAllPluginLogs` is on,
     * the handle and the namespace of every enabled plugin, one still loading
     * included, with duplicates removed. The plugin's own are left out;
     * [[$except]] and [[export()]] skip its handle too.
     * When the plugin list can't be read, the listed categories still apply.
     *
     * @return string[]
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _categories(): array
    {
        try {
            /** @var SettingsModel $settings */
            $settings = Hiccup::getInstance()->getSettings();
            $categories = $settings->captureLogCategories;
        } catch (Throwable) {
            return [];
        }

        if ($settings->captureAllPluginLogs) {
            $namespaces = PluginAttribution::pluginNamespaces();
            unset($namespaces[self::OWN_CATEGORY]);

            $categories = [
                ...PluginAttribution::pluginHandles(),
                ...array_map(fn(string $namespace) => $namespace . '*', array_values($namespaces)),
                ...$categories,
            ];
        }

        return array_values(array_unique(array_filter(
            $categories,
            fn(string $category) => $category !== '' && $category !== self::OWN_CATEGORY,
        )));
    }

    /**
     * Returns whether a category matches one the settings list by name or prefix.
     *
     * @param string $category The log category.
     * @param SettingsModel $settings The plugin settings.
     * @return bool
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _isListed(string $category, SettingsModel $settings): bool
    {
        foreach ($settings->captureLogCategories as $listed) {
            if ($category === $listed || (str_ends_with($listed, '*') && str_starts_with($category, rtrim($listed, '*')))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Asks the capture policy whether a logged exception is worth recording.
     *
     * @param Throwable $e The exception.
     * @param bool $userLoggedIn Whether a user is signed in.
     * @param SettingsModel $settings The plugin settings.
     * @return bool
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _shouldRecord(Throwable $e, bool $userLoggedIn, SettingsModel $settings): bool
    {
        $fingerprinter = new Fingerprinter((string)Craft::getAlias('@root'));

        return (new CapturePolicy($fingerprinter))->shouldRecord(
            $e,
            Craft5Capture::statusCode($fingerprinter->unwrap($e)),
            $userLoggedIn,
            $settings->toPolicyConfig(),
        );
    }
}
