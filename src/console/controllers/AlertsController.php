<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

namespace johnhenry\hiccup\console\controllers;

use craft\console\Controller;
use johnhenry\hiccup\Hiccup;
use yii\console\ExitCode;

/**
 * Sends the error alerts that are waiting, by email and to Slack.
 *
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */
class AlertsController extends Controller
{
    // =========================================================================
    // Public Methods
    // =========================================================================

    /**
     * Sends the waiting alerts and prints how many emails and Slack messages went out.
     *
     * @return int The exit code.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function actionSend(): int
    {
        $sent = Hiccup::getInstance()->getAlerts()->sendPending();

        $this->stdout("Sent $sent alert" . ($sent === 1 ? '' : 's') . ".\n");

        return ExitCode::OK;
    }
}
