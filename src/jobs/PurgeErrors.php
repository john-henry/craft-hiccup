<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

namespace johnhenry\hiccup\jobs;

use Craft;
use craft\queue\BaseJob;
use johnhenry\hiccup\helpers\ExceptionLogText;
use johnhenry\hiccup\Hiccup;
use johnhenry\hiccup\services\Retention;
use Throwable;

/**
 * Deletes what is past the retention period, in batches.
 *
 * Craft can run garbage collection at the start of an ordinary web request, so
 * that request hands the work here instead of doing it while a visitor waits.
 * One run stops after [[BATCHES_PER_RUN]] batches and queues another, so a
 * large backlog never holds a worker for longer than a job is allowed.
 *
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */
class PurgeErrors extends BaseJob
{
    // =========================================================================
    // Const Properties
    // =========================================================================

    /**
     * @var int How many batches one run deletes before handing on to another.
     */
    public const BATCHES_PER_RUN = 50;

    // =========================================================================
    // Public Methods
    // =========================================================================

    /**
     * @inheritdoc
     *
     * Occurrences beyond the `occurrencesPerError` cap go first, once per run.
     * The run that finishes the backlog also erases expired pending erase
     * rows and the users in Craft's trash that still have data, and prunes
     * the erasure log by its own setting.
     *
     * @param mixed $queue The queue running the job.
     * @return void
     * @throws \yii\db\Exception If a write fails.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function execute($queue): void
    {
        $retention = Hiccup::getInstance()->getRetention();
        $retention->trimToCap();

        for ($batch = 0; $batch < self::BATCHES_PER_RUN; $batch++) {
            if (!Retention::isFullBatch($retention->purgeBatch())) {
                $retention->purgePending();
                $retention->eraseTrashedLeftovers();
                Hiccup::getInstance()->getErasureLog()->prune();
                $this->_pruneHours($retention);

                return;
            }
        }

        $this->_pruneHours($retention);

        // More left than one run clears: another job takes it from here.
        Craft::$app->getQueue()->push(new self());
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
        return Craft::t('hiccup', 'Deleting old errors');
    }

    // =========================================================================
    // Private Methods
    // =========================================================================

    /**
     * Deletes stale per-hour counts, logging a failure and leaving it for the next run.
     *
     * @param Retention $retention The retention service.
     * @return void
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _pruneHours(Retention $retention): void
    {
        try {
            $retention->pruneHours();
        } catch (Throwable $e) {
            Craft::warning('Could not delete stale hourly counts: ' . ExceptionLogText::describe($e), 'hiccup');
        }
    }
}
