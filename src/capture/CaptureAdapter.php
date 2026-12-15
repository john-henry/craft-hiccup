<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

namespace johnhenry\hiccup\capture;

/**
 * Connects one Craft version's error handling to the recorder.
 *
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */
interface CaptureAdapter
{
    // =========================================================================
    // Public Methods
    // =========================================================================

    /**
     * Attaches the listeners that feed caught exceptions to the recorder.
     *
     * @return void
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function register(): void;
}
