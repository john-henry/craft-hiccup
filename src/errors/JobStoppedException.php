<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

namespace johnhenry\hiccup\errors;

use ReflectionClass;
use Symfony\Component\Process\Exception\ProcessFailedException;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Throwable;
use yii\base\Exception;
use yii\queue\JobInterface;

/**
 * A queue job whose process stopped without reporting an error of its own.
 *
 * The queue's own exception for this comes from the same line for every job.
 * This one is placed at the job's class, so each kind of job is an error of
 * its own and is put down to the plugin the job belongs to.
 *
 * @author John Henry Donovan
 * @since 1.0.0
 */
class JobStoppedException extends Exception
{
    // =========================================================================
    // Public Methods
    // =========================================================================

    /**
     * Returns the exception for a job, placed at the job's class.
     *
     * @param JobInterface $job The job that was running.
     * @param Throwable $error The queue's exception for the failed process, kept as the cause.
     * @return self
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public static function forJob(JobInterface $job, Throwable $error): self
    {
        $e = new self(self::_reason($error), 0, $error);
        $class = new ReflectionClass($job);

        if ($class->getFileName() !== false) {
            $e->file = $class->getFileName();
            $e->line = (int)$class->getStartLine();
        }

        return $e;
    }

    /**
     * @inheritdoc
     *
     * @return string
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public function getName(): string
    {
        return 'Queue Job Stopped';
    }

    // =========================================================================
    // Private Methods
    // =========================================================================

    /**
     * Says how the job's process ended.
     *
     * @param Throwable $error The queue's exception for the failed process.
     * @return string
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private static function _reason(Throwable $error): string
    {
        return match (true) {
            $error instanceof ProcessTimedOutException => sprintf(
                'The queue job ran past its limit of %s seconds and was stopped.',
                $error->getExceededTimeout() ?? 0,
            ),
            $error instanceof ProcessSignaledException => sprintf(
                'The queue job was killed by signal %d before it finished.',
                $error->getSignal(),
            ),
            $error instanceof ProcessFailedException => sprintf(
                'The queue job stopped without finishing (exit code %d).',
                $error->getProcess()->getExitCode() ?? -1,
            ),
            default => 'The queue job stopped without finishing.',
        };
    }
}
