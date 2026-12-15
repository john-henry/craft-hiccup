<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

namespace johnhenry\hiccup\issues;

/**
 * An issue tracker errors can be filed in.
 *
 * Register one with `Issues::EVENT_REGISTER_ISSUE_TRACKERS`. Every failure
 * must be thrown as an `IssueTrackerException` whose message is safe to show
 * in the control panel.
 *
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */
interface IssueTracker
{
    // =========================================================================
    // Public Methods
    // =========================================================================

    /**
     * Returns the tracker's handle, stored on the error row. At most 20 characters.
     *
     * @return string
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function handle(): string;

    /**
     * Creates an issue.
     *
     * @param IssueDraft $draft The issue to create.
     * @return array{number: int, url: string} The new issue's number and web address.
     * @throws IssueTrackerException If the issue cannot be created.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function createIssue(IssueDraft $draft): array;

    /**
     * Returns an issue's state.
     *
     * @param int $number The issue number.
     * @return string `open` or `closed`.
     * @throws IssueTrackerException If the state cannot be read.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function getIssueState(int $number): string;

    /**
     * Reopens a closed issue.
     *
     * @param int $number The issue number.
     * @return void
     * @throws IssueTrackerException If the issue cannot be reopened.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function reopenIssue(int $number): void;
}
