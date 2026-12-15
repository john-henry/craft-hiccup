<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

namespace johnhenry\hiccup\console\controllers;

use Craft;
use craft\console\Controller;
use johnhenry\hiccup\Hiccup;
use johnhenry\hiccup\services\CredentialRedaction;
use Throwable;
use yii\console\ExitCode;

/**
 * Masks the credentials in errors stored before the current masking rules.
 *
 * By default it only counts the rows and fields that would change. With
 * --apply it writes them, in batches. Nothing is deleted, and fingerprints
 * stay as stored.
 *
 * @author John Henry Donovan
 * @since 1.0.0
 */
class RedactController extends Controller
{
    // =========================================================================
    // Public Properties
    // =========================================================================

    /**
     * @var bool Whether to write the masked values. Without it, nothing is changed.
     */
    public bool $apply = false;

    // =========================================================================
    // Public Methods
    // =========================================================================

    /**
     * @inheritdoc
     *
     * @param string $actionID The action being run.
     * @return string[] The options the action accepts.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public function options($actionID): array
    {
        $options = parent::options($actionID);

        if ($actionID === 'credentials') {
            $options[] = 'apply';
        }

        return $options;
    }

    /**
     * Counts, or with --apply masks, the credentials stored before the current rules.
     *
     * Reads every stored error, occurrence, affected-user row and path tag
     * and masks its message, cause chain, addresses, request details, queue
     * job description, console arguments and page paths as they would be
     * masked if recorded now. Prints what changes by table and column.
     *
     * @return int The exit code.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public function actionCredentials(): int
    {
        try {
            $report = Hiccup::getInstance()->getCredentialRedaction()->run($this->apply);
        } catch (Throwable $e) {
            // The exception's message can quote what was being masked, so only its class is shown and logged.
            Craft::error('Could not mask stored credentials: ' . $e::class, 'hiccup');
            $this->stderr('Could not mask stored credentials: ' . $e::class . ". What was written before it stays masked; run the command again.\n");

            return ExitCode::UNSPECIFIED_ERROR;
        }

        $labels = [
            CredentialRedaction::ERRORS => 'errors',
            CredentialRedaction::OCCURRENCES => 'stored occurrences',
            CredentialRedaction::USERS => 'affected-user rows',
            CredentialRedaction::TAGS => 'path tag values',
        ];
        $total = 0;

        foreach ($report['tables'] as $key => $table) {
            $fields = array_filter($table['fields']);
            $total += $table['rows'];
            $this->stdout(sprintf(
                "%s: %d checked, %d %s%s\n",
                ucfirst($labels[$key] ?? $key),
                $table['checked'],
                $table['rows'],
                $this->apply ? 'changed' : 'would change',
                $fields === [] ? '' : ' (' . implode(', ', array_map(fn(string $column, int $count): string => "$column $count", array_keys($fields), $fields)) . ')',
            ));
        }

        if ($report['merged'] > 0) {
            $this->stdout(sprintf(
                "%d path tag value%s %s into one the error already has, keeping the total.\n",
                $report['merged'],
                $report['merged'] === 1 ? '' : 's',
                $this->apply ? 'merged' : 'would be merged',
            ));
        }

        if (!$this->apply) {
            $this->stdout($total === 0 ? "Nothing to mask.\n" : "Dry run: nothing was changed. Run it again with --apply to mask them.\n");

            return ExitCode::OK;
        }

        if ($report['skipped'] > 0) {
            $this->stdout(sprintf(
                "Skipped %d row%s that changed while this ran; run it again to finish %s.\n",
                $report['skipped'],
                $report['skipped'] === 1 ? '' : 's',
                $report['skipped'] === 1 ? 'it' : 'them',
            ));
        }

        $this->stdout("Done.\n");

        return ExitCode::OK;
    }
}
