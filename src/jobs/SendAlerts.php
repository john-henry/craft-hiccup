<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

namespace johnhenry\hiccup\jobs;

use Craft;
use craft\queue\BaseJob;
use johnhenry\hiccup\Hiccup;
use yii\queue\RetryableJobInterface;

/**
 * Sends the error alerts that are waiting.
 *
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */
class SendAlerts extends BaseJob implements RetryableJobInterface
{
    // =========================================================================
    // Const Properties
    // =========================================================================

    /**
     * @var int Seconds a run may take before the queue gives up on it.
     *
     * A full Slack batch takes about a minute at one post a second, and up to
     * the post timeout per post when Slack is slow; a full email batch takes
     * as long as the mail transport does. 15 minutes covers both.
     */
    public const TTR = 900;

    // =========================================================================
    // Public Methods
    // =========================================================================

    /**
     * @inheritdoc
     *
     * @param mixed $queue The queue running the job.
     * @return void
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function execute($queue): void
    {
        Hiccup::getInstance()->getAlerts()->sendPending();
    }

    /**
     * Returns how long a run may take.
     *
     * @return int Seconds.
     *
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public function getTtr(): int
    {
        return self::TTR;
    }

    /**
     * Returns whether a failed run is tried again: never, since the alerts it didn't send stay pending for the next run.
     *
     * @param int $attempt The attempt that failed.
     * @param mixed $error The failure.
     * @return bool
     *
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public function canRetry($attempt, $error): bool
    {
        return false;
    }

    // =========================================================================
    // Protected Methods
    // =========================================================================

    /**
     * @inheritdoc
     *
     * @return string|null The description shown in the queue.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    protected function defaultDescription(): ?string
    {
        return Craft::t('hiccup', 'Sending error alerts');
    }
}
