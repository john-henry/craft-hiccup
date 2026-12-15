<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

namespace johnhenry\hiccup\issues;

/**
 * A create that failed in a way that leaves open whether the tracker filed the issue.
 *
 * A request that timed out after it was sent, or a server error, can still
 * have created the issue. Before the next create for the same error, the
 * issues service looks for that issue rather than filing a second one.
 *
 * @author John Henry Donovan
 * @since 1.0.0
 */
class IssueOutcomeUnknownException extends IssueTrackerException
{
}
