<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

namespace johnhenry\hiccup\assets;

use craft\web\AssetBundle;
use craft\web\assets\cp\CpAsset;
use craft\web\View;

/**
 * The error page's "Create GitHub issue" and "Copy for AI" buttons.
 *
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */
class IssuesAsset extends AssetBundle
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
        $this->js = ['js/issues.js'];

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
            $view->registerTranslations('hiccup', [
                '(opens in a new tab)',
                'Body updated.',
                'Characters left: {count}',
                'Close',
                'Copied',
                'Copied: {parts}',
                'Copy for AI',
                'Creating the issue adds the new labels to the repository.',
                'Creating the issue…',
                'Internal repository',
                'Labels the repository doesn’t have will be created.',
                'Loading preview…',
                'new label',
                'Nothing to preview.',
                'Open issue #{number} on GitHub',
                'Private repository',
                'Public repository',
                'Visibility unknown',
                'You’ve edited the body, so it wasn’t rebuilt for the options you changed.',
                // The part names below are the values of AiPrompt::PART_*; add one here whenever a part is added there.
                'cause chain',
                'environment',
                'impact',
                'message',
                'request body',
                'request headers',
                'request line',
                'stack trace',
                'Prompt for an AI tool',
                'Something went wrong. Try again.',
                'View issue #{number}',
                'Your browser would not copy it for you. Select the text below and copy it.',
            ]);
        }
    }
}
