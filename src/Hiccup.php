<?php

/**
 * Hiccup plugin for Craft CMS 5.
 *
 * @copyright Copyright (c) John Henry Donovan
 */

namespace johnhenry\hiccup;

use Craft;
use craft\base\Plugin as BasePlugin;
use craft\console\Application as ConsoleApplication;
use johnhenry\hiccup\base\PluginTrait;
use johnhenry\hiccup\capture\Craft5Capture;
use johnhenry\hiccup\helpers\RequestContext;
use johnhenry\hiccup\models\SettingsModel;
use johnhenry\hiccup\services\ServicesTrait;
use johnhenry\hiccupcore\CapturePolicy;
use johnhenry\hiccupcore\Fingerprinter;
use johnhenry\hiccupcore\Source;
use Throwable;

/**
 * Hiccup plugin.
 *
 * Collects the errors a Craft site throws into one grouped, counted inbox, so
 * you can see what broke, how often and for whom.
 *
 * @property-read SettingsModel $settings
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */
class Hiccup extends BasePlugin
{
    // =========================================================================
    // Traits
    // =========================================================================

    use ServicesTrait;
    use PluginTrait;

    // =========================================================================
    // Static Properties
    // =========================================================================

    /**
     * @var Hiccup The plugin instance.
     */
    public static Hiccup $plugin;

    // =========================================================================
    // Public Properties
    // =========================================================================

    /**
     * @inheritdoc
     */
    public bool $hasCpSettings = true;

    /**
     * @inheritdoc
     *
     * Declared rather than left to Craft, which only works it out when the
     * default settings response is in use.
     */
    public bool $hasReadOnlyCpSettings = true;

    /**
     * @inheritdoc
     */
    public bool $hasCpSection = true;

    /**
     * @inheritdoc
     */
    public string $schemaVersion = '1.0.14';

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
        self::$plugin = $this;

        Craft::setAlias('@johnhenry/hiccup', __DIR__);

        $this->_registerCapture();
        $this->_registerLogTarget();
        $this->_registerPermissions();
        $this->_registerAlerts();
        $this->_registerGarbageCollection();
        $this->_registerUserErasure();
        $this->_registerUtilities();
        $this->_registerWidgets();
        $this->_registerTwigExtension();
        $this->_registerMcp();

        if (Craft::$app instanceof ConsoleApplication) {
            return;
        }

        $this->_registerCpUrlRules();
        $this->_registerUserScreen();
        $this->_registerStaticCachePanel();
    }

    /**
     * Records an exception another plugin caught, for the inbox to group and count.
     *
     * The soft-dependency entry point: callers check the class exists and
     * the plugin is installed first. The capture policy applies. The error is
     * tagged with the given plugin handle, or with the plugin its stack trace
     * points at. Never throws.
     *
     * @param Throwable $e The caught exception.
     * @param array<string, string|list<string>> $tags Extra tags, by key.
     * @param string|null $plugin The reporting plugin's handle.
     * @return int|null The error's ID, or null when nothing was stored.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function report(Throwable $e, array $tags = [], ?string $plugin = null): ?int
    {
        try {
            /** @var SettingsModel $settings */
            $settings = $this->getSettings();

            if (!$settings->enabled || Craft5Capture::skipsCpRequest($settings)) {
                return null;
            }

            $user = RequestContext::identity();
            $fingerprinter = new Fingerprinter((string)Craft::getAlias('@root'));
            $statusCode = Craft5Capture::statusCode($fingerprinter->unwrap($e));

            if (!(new CapturePolicy($fingerprinter))->shouldRecord($e, $statusCode, $user !== null, $settings->toPolicyConfig())) {
                return null;
            }

            if ($plugin !== null && $plugin !== '') {
                $tags['plugin'] = $plugin;
            }

            return $this->getRecorder()->capture(
                $e,
                Craft::$app instanceof ConsoleApplication ? Source::CONSOLE : Source::WEB,
                RequestContext::url(),
                $statusCode,
                $user !== null ? RequestContext::userContext($user) : null,
                $tags,
            );
        } catch (Throwable) {
            return null;
        }
    }
}
