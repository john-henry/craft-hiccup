<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

namespace johnhenry\hiccup\helpers;

/**
 * Names the tag keys Hiccup writes for its own use rather than for people to read.
 *
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */
class TagKeys
{
    // =========================================================================
    // Const Properties
    // =========================================================================

    /**
     * @var string The key that marks what the test suite's seeder wrote, so the error page can leave it out of the breakdown when seeded data is on screen. The `_hc-` prefix keeps it clear of keys a site or plugin adds.
     */
    public const SEED = '_hc-seed';

    /**
     * @var string The key that says how an occurrence's `plugin` tag was decided, one of the `BASIS_*` values.
     */
    public const PLUGIN_BASIS = 'plugin-basis';

    /**
     * @var string The exception was thrown in the plugin's or module's code.
     */
    public const BASIS_THROWN = 'thrown';

    /**
     * @var string A frame further out in the stack trace is the plugin's or module's code.
     */
    public const BASIS_FRAME = 'frame';

    /**
     * @var string The error is located in a template the plugin ships.
     */
    public const BASIS_TEMPLATE = 'template';

    /**
     * @var string A previous exception in the chain was thrown in the plugin's or module's code.
     */
    public const BASIS_PREVIOUS = 'previous';

    /**
     * @var string The plugin was named when the error was reported, or a `plugin` tag was given.
     */
    public const BASIS_REPORTED = 'reported';

    /**
     * @var string The log category is the plugin's handle.
     */
    public const BASIS_LOG = 'log';

    /**
     * @var list<string> Built-in keys left out of the error page breakdown: `plugin`, its basis and `source` are shown elsewhere on the page, and the seed marker is for the seeder alone.
     */
    public const BREAKDOWN_HIDDEN = ['plugin', self::PLUGIN_BASIS, 'source', self::SEED];
}
