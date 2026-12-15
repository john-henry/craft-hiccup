<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

namespace johnhenry\hiccup\tests\fixtures\initplugin;

use craft\base\Plugin;
use RuntimeException;

/**
 * A plugin whose `init()` throws, for the attribution tests.
 *
 * It lives in its own folder, outside the Hiccup plugin's `src/`, so the
 * folder attributes to this plugin alone.
 *
 * @author John Henry Donovan
 * @since 1.0.0
 */
class InitPlugin extends Plugin
{
    // =========================================================================
    // Public Methods
    // =========================================================================

    /**
     * @inheritdoc
     *
     * @return void
     * @throws RuntimeException Always.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public function init(): void
    {
        parent::init();

        throw new RuntimeException('The init plugin could not start.');
    }
}
