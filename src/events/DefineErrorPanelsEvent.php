<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

namespace johnhenry\hiccup\events;

use yii\base\Event;

/**
 * Lets other plugins add panels to an error's page.
 *
 * Panels are shown after the stack trace, in the order they were added. Each
 * panel's title is escaped when it is shown, but its HTML is output exactly as
 * given: the listener must escape every value it puts in it. A listener that
 * throws is logged and the page is shown without the panels still to come.
 *
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */
class DefineErrorPanelsEvent extends Event
{
    // =========================================================================
    // Public Properties
    // =========================================================================

    /**
     * @var array<string, mixed> The error the page shows, as returned by `Inbox::getError()`.
     */
    public array $error;

    /**
     * @var array<int, array{title: string, html: string}> The panels to show. The title is plain text; the HTML is output raw.
     */
    public array $panels = [];
}
