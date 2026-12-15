<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

namespace johnhenry\hiccup\events;

use craft\events\CancelableEvent;
use Throwable;

/**
 * Fired before a caught exception is stored.
 *
 * Listeners can add tags, or set `isValid` to false to skip the exception.
 *
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */
class BeforeRecordEvent extends CancelableEvent
{
    // =========================================================================
    // Public Properties
    // =========================================================================

    /**
     * @var Throwable The exception about to be stored.
     */
    public Throwable $exception;

    /**
     * @var array<string, string|list<string>> The occurrence's tags, by key. Values added here are stored with it.
     */
    public array $tags = [];
}
