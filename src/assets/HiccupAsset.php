<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

namespace johnhenry\hiccup\assets;

use craft\web\AssetBundle;
use craft\web\assets\cp\CpAsset;
use craft\web\View;

/**
 * Control panel styles for the inbox, the error page and the user sidebar panel, and the error page's trace viewer, editor links, copy buttons, in-place occurrence switching and keyboard shortcuts.
 *
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */
class HiccupAsset extends AssetBundle
{
    // =========================================================================
    // Const Properties
    // =========================================================================

    /**
     * @var string[] The messages editor.js shows, for the error page and the settings screen alike.
     */
    public const EDITOR_TRANSLATIONS = [
        'Choose an editor.',
        'Enter a URL that starts with the editor’s scheme, such as myeditor://, and has {file} in it.',
        'Enter the project’s name.',
        'Enter the WSL distribution name.',
        'The project’s path inside WSL, such as /home/you/Code/project.',
        'This is too long.',
        'Use letters, digits, dots, dashes and underscores only.',
        'Use letters, digits, spaces, dots, dashes and underscores only.',
        'Use the path inside WSL, starting with /.',
        'Where the same folder sits on your computer, such as \\\\wsl.localhost\\Ubuntu\\home\\you\\site or C:\\Sites\\site. Leave both paths blank to keep paths as they are.',
    ];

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
        $this->js = ['js/editor.js', 'js/trace.js', 'js/occurrence.js', 'js/inbox.js'];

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
            $view->registerTranslations('hiccup', array_merge(self::EDITOR_TRANSLATIONS, [
                'Choose your editor in Settings',
                'Close',
                'Copied',
                'Copy path',
                'Keyboard shortcuts',
                'Newer occurrence',
                'Newest occurrence',
                'Next error',
                'Next stack frame',
                'No code is shown for this frame. Code is read only from PHP files and templates inside the project.',
                'Older occurrence',
                'Oldest occurrence',
                'Open in editor',
                'Open in {editor}',
                'Open the error',
                'Previous error',
                'Previous stack frame',
                'Resolve the error',
                'Search',
                'Select or deselect the error',
                'Show all vendor frames',
                'Show these shortcuts',
                'Snooze the error',
                'Single-key shortcuts',
                'Single-key shortcuts are off.',
                'Single-key shortcuts are on.',
                'Stack frames',
                'The current file on this server, not a copy from when the error happened.',
                'Turn these off if they get in the way of a screen reader or speech input. The setting is kept in this browser.',
                'Your browser would not copy it for you. Select the text below and copy it.',
                '[internal]',
                '{count, plural, =1{# vendor frame} other{# vendor frames}}',
                '{path} is not on this server. It may have been removed or renamed since, or the error came from another server.',
            ]));
        }
    }
}
