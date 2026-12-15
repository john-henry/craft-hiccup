<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

namespace johnhenry\hiccup\assets;

use craft\web\AssetBundle;
use craft\web\assets\cp\CpAsset;
use craft\web\View;

/**
 * The settings screen's tab selection, its "Send a test alert" and "Send a
 * test message to Slack" buttons, and
 * the fields of the "Your editor link" tab, which share editor.js with the
 * error page's editor links.
 *
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */
class SettingsAsset extends AssetBundle
{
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
        $this->sourcePath = '@johnhenry/hiccup/assets/dist';
        $this->depends = [CpAsset::class];
        $this->css = ['css/cp.css'];
        $this->js = ['js/editor.js', 'js/settings.js'];

        parent::init();
    }

    /**
     * @inheritdoc
     *
     * @param \yii\web\View $view The view the bundle is registered with.
     * @return void
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function registerAssetFiles($view): void
    {
        parent::registerAssetFiles($view);

        if ($view instanceof View) {
            $view->registerTranslations('hiccup', array_merge(HiccupAsset::EDITOR_TRANSLATIONS, [
                'Something went wrong. Try again.',
                '{count, plural, =1{Test alert sent to # address.} other{Test alert sent to # addresses.}}',
                'Test message sent to Slack.',
            ]));
        }
    }
}
