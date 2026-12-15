<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

namespace johnhenry\hiccup\events;

use johnhenry\hiccup\issues\IssueTracker;
use yii\base\Event;

/**
 * Lets plugins add issue trackers, or replace the built-in GitHub one.
 *
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */
class RegisterIssueTrackersEvent extends Event
{
    // =========================================================================
    // Public Properties
    // =========================================================================

    /**
     * @var array<string, IssueTracker> The trackers, keyed by handle. Holds `github` to begin with.
     */
    public array $trackers = [];
}
