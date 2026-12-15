<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

namespace johnhenry\hiccup\controllers;

use Craft;
use craft\web\Controller;
use DateTimeInterface;
use johnhenry\hiccup\Hiccup;
use johnhenry\hiccup\services\Inbox;
use johnhenry\hiccupcore\Status;
use yii\base\InvalidConfigException;
use yii\web\BadRequestHttpException;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * Serves the confirmation page that the Resolve and Snooze links in an alert email open.
 *
 * The page only reads. The change is made by the form on it, which posts to
 * the existing triage actions, so a link scanner that opens an email's links
 * changes nothing, and a forwarded email grants nothing without a login.
 *
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */
class EmailActionsController extends Controller
{
    // =========================================================================
    // Const Properties
    // =========================================================================

    /**
     * @var string The action that resolves an error.
     */
    public const DO_RESOLVE = 'resolve';

    /**
     * @var string The action that snoozes an error.
     */
    public const DO_SNOOZE = 'snooze';

    // =========================================================================
    // Protected Properties
    // =========================================================================

    /**
     * @inheritdoc
     */
    protected array|bool|int $allowAnonymous = false;

    // =========================================================================
    // Public Methods
    // =========================================================================

    /**
     * Shows what an email button would do, and a form to do it.
     *
     * Without the manage permission the page shows the error and a link to it
     * instead of the form.
     *
     * @param int $id The error ID.
     * @return Response
     * @throws ForbiddenHttpException If the user may not view the inbox.
     * @throws NotFoundHttpException If there is no such error.
     * @throws BadRequestHttpException If the action or snooze length is not one the email offers.
     * @throws InvalidConfigException If the inbox service cannot be created.
     *
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function actionConfirm(int $id): Response
    {
        $this->requirePermission(ErrorsController::PERMISSION_VIEW);

        $error = Hiccup::getInstance()->getInbox()->getError($id);

        if ($error === null) {
            throw new NotFoundHttpException(Craft::t('hiccup', 'Error not found.'));
        }

        $do = $this->request->getQueryParam('do');
        $hours = $this->request->getQueryParam('hours');

        if ($do === self::DO_SNOOZE) {
            if (!is_string($hours) || !in_array($hours, array_map('strval', Inbox::SNOOZE_HOURS), true)) {
                throw new BadRequestHttpException(Craft::t('hiccup', 'Errors can be snoozed for 24 hours or 7 days.'));
            }
        } elseif ($do !== self::DO_RESOLVE) {
            throw new BadRequestHttpException(Craft::t('hiccup', 'Unknown action.'));
        }

        $hours = $do === self::DO_SNOOZE ? (int)$hours : null;

        return $this->renderTemplate('hiccup/_error/confirm', [
            'error' => $error,
            'do' => $do,
            'hours' => $hours,
            'resolved' => $error['status'] === Status::RESOLVED,
            'alreadyDone' => $this->_alreadyDone($error, $do, $hours),
            'canManage' => Craft::$app->getUser()->checkPermission(ErrorsController::PERMISSION_MANAGE),
        ]);
    }

    // =========================================================================
    // Private Methods
    // =========================================================================

    /**
     * Returns whether the error is already in the state the button asks for.
     *
     * A snooze counts as done only when it already lasts at least as long as
     * the requested one, so a longer snooze can replace a shorter one. A
     * snooze on a resolved error is never offered, because posting it would
     * reopen the error.
     *
     * @param array<string, mixed> $error The error.
     * @param string $do The action.
     * @param int|null $hours The requested snooze length, for a snooze.
     * @return bool
     *
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _alreadyDone(array $error, string $do, ?int $hours): bool
    {
        if ($do === self::DO_RESOLVE) {
            return $error['status'] === Status::RESOLVED;
        }

        if ($error['status'] === Status::RESOLVED) {
            return true;
        }

        $until = $error['snoozedUntil'] ?? null;

        return $error['status'] === Status::SNOOZED
            && $until instanceof DateTimeInterface
            && $until->getTimestamp() >= time() + (int)$hours * 3600;
    }
}
