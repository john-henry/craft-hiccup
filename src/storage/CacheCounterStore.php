<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

namespace johnhenry\hiccup\storage;

use Craft;
use johnhenry\hiccupcore\CounterStore;

/**
 * Keeps the rate limiter's counters in Craft's cache.
 *
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */
class CacheCounterStore implements CounterStore
{
    // =========================================================================
    // Public Methods
    // =========================================================================

    /**
     * @inheritdoc
     *
     * @param string $key The counter key.
     * @return int|null The stored count, or null when there is none.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function get(string $key): ?int
    {
        $value = Craft::$app->getCache()->get($key);

        return $value === false ? null : (int)$value;
    }

    /**
     * @inheritdoc
     *
     * @param string $key The counter key.
     * @param int $value The count.
     * @param int $ttlSeconds The time to live in seconds.
     * @return void
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function set(string $key, int $value, int $ttlSeconds): void
    {
        Craft::$app->getCache()->set($key, $value, $ttlSeconds);
    }
}
