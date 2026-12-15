<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

namespace johnhenry\hiccup\twig;

use johnhenry\hiccup\helpers\TimeLabel;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Gives the plugin's templates `hiccupExactTime(date)`, the exact time in the viewer's zone, named by place.
 *
 * `hiccupShortTime(date)` writes the same time to the minute without the
 * zone, `hiccupCompactTime(date)` writes it as day, month and minute,
 * `hiccupCompactDay(date, zone)` as day and month only,
 * `hiccupRelativeTime(date)` as how long ago it was, and
 * `hiccupZoneLabel()` names the viewer's zone once for a list.
 *
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */
class TimeExtension extends AbstractExtension
{
    // =========================================================================
    // Public Methods
    // =========================================================================

    /**
     * @inheritdoc
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('hiccupExactTime', [TimeLabel::class, 'exact']),
            new TwigFunction('hiccupShortTime', [TimeLabel::class, 'short']),
            new TwigFunction('hiccupCompactTime', [TimeLabel::class, 'compact']),
            new TwigFunction('hiccupCompactDay', [TimeLabel::class, 'compactDay']),
            new TwigFunction('hiccupRelativeTime', [TimeLabel::class, 'relative']),
            new TwigFunction('hiccupZoneLabel', [TimeLabel::class, 'viewerZoneLabel']),
        ];
    }
}
