<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

namespace johnhenry\hiccup\issues;

use Exception;

/**
 * A failure talking to an issue tracker, or a refused issue action.
 *
 * The message is shown in the control panel as is, so it must never carry a
 * token, a request header or a whole response body.
 *
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */
class IssueTrackerException extends Exception
{
}
