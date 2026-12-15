<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

namespace johnhenry\hiccup\helpers;

use CraftCms\Cms\Cp\Icons;

/**
 * Tells which Craft generation the plugin is running on.
 *
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */
class CraftVersion
{
    // =========================================================================
    // Public Methods
    // =========================================================================

    /**
     * Returns whether this is Craft 6, which ships the `CraftCms\Cms` namespace.
     *
     * @return bool
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public static function isCraft6(): bool
    {
        return class_exists(Icons::class);
    }
}
