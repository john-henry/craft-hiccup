<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

namespace johnhenry\hiccup\events;

use craft\elements\User;
use johnhenry\hiccupcore\UserContext;
use yii\base\Event;

/**
 * Fired once a user's context has been built, so a listener can adjust it.
 *
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */
class DefineUserContextEvent extends Event
{
    // =========================================================================
    // Public Properties
    // =========================================================================

    /**
     * @var User The user the context describes.
     */
    public User $user;

    /**
     * @var UserContext The context. Listeners replace it, for example via `withPlan()`.
     */
    public UserContext $context;
}
