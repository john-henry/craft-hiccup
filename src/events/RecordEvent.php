<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

namespace johnhenry\hiccup\events;

use johnhenry\hiccupcore\Occurrence;
use johnhenry\hiccupcore\RecordResult;
use yii\base\Event;

/**
 * Fired after an occurrence has been stored.
 *
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */
class RecordEvent extends Event
{
    // =========================================================================
    // Public Properties
    // =========================================================================

    /**
     * @var RecordResult What the store did with the occurrence.
     */
    public RecordResult $result;

    /**
     * @var Occurrence The occurrence that was stored.
     */
    public Occurrence $occurrence;
}
