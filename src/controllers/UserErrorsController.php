<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

namespace johnhenry\hiccup\controllers;

use Craft;
use craft\controllers\EditUserTrait;
use craft\helpers\UrlHelper;
use craft\web\Controller;
use craft\web\CpScreenResponseBehavior;
use craft\web\twig\variables\Paginate;
use InvalidArgumentException;
use johnhenry\hiccup\helpers\ErrorHeading;
use johnhenry\hiccup\Hiccup;
use johnhenry\hiccup\models\SettingsModel;
use johnhenry\hiccup\services\Inbox;
use yii\base\InvalidConfigException;
use yii\web\BadRequestHttpException;
use yii\web\ForbiddenHttpException;
use yii\web\Response;

/**
 * Shows the Error history screen on a user's edit page: the errors that user hit.
 *
 * The screen is one of the user's account screens, beside Profile and
 * Addresses, at `myaccount/hiccup` and `users/<userId>/hiccup`. It needs the
 * view and view-users permissions on top of Craft's own rules for viewing
 * the user.
 *
 * @author John Henry Donovan
 * @since 1.0.0
 */
class UserErrorsController extends Controller
{
    // =========================================================================
    // Traits
    // =========================================================================

    use EditUserTrait;

    // =========================================================================
    // Const Properties
    // =========================================================================

    /**
     * @var string The screen's key among the user edit screens, and the last segment of its URL.
     */
    public const SCREEN = 'hiccup';

    /**
     * @var int Errors per page.
     */
    public const PER_PAGE = 50;

    /**
     * @var string The query parameter holding the status filter.
     */
    public const STATUS_PARAM = 'status';

    /**
     * @var string[] The status filter's values, in the order the filter lists them. Each is an inbox tab.
     */
    public const STATUSES = ['all', 'unresolved', 'resolved', 'snoozed'];

    /**
     * @var string The query parameter holding the period, in days.
     */
    public const PERIOD_PARAM = 'period';

    /**
     * @var int[] The periods on offer, in days, before the retention period caps them.
     */
    public const PERIODS = [7, 30, 90];

    /**
     * @var string The query parameter holding the order, one of `Inbox::USER_SORTS`.
     */
    public const SORT_PARAM = 'sort';

    /**
     * The rows a page lists before the inbox link in the heading is repeated under the table.
     *
     * About five rows fill the first screen of a 1440 by 900 window, and four
     * at 1024, so on a longer page the heading link has scrolled away by the
     * time the reader reaches the end of the list.
     *
     * @var int
     */
    public const FOOTER_LINK_ROWS = 5;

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
     * Returns the periods the screen offers, shortest first, for a retention period.
     *
     * Rows last seen before the retention cut-off keep no details, so no
     * period reaches past it: a retention period shorter than the longest
     * period on offer becomes the longest. Retention switched off, below
     * one day, leaves the periods as they are.
     *
     * @param int $retentionDays The retention period, in days.
     * @return int[]
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public static function periods(int $retentionDays): array
    {
        $longest = max(self::PERIODS);
        $cap = $retentionDays >= 1 ? min($retentionDays, $longest) : $longest;
        $periods = array_values(array_filter(self::PERIODS, fn(int $days) => $days < $cap));
        $periods[] = $cap;

        return $periods;
    }

    /**
     * Shows the errors a user hit within a period, a page at a time.
     *
     * Another user's screen also needs Craft's `viewUsers` permission, which
     * `EditUserTrait` checks, and the user must pass `Elements::canView()`.
     * The `period` query parameter picks one of [[periods()]], the longest by
     * default; `status` filters by status, all by default; `sort` lists the
     * most recently hit or the most often hit first, the most recent by
     * default. An unknown value of any of them falls back to its default.
     * The figures above the list cover the period whatever the status
     * filter. Each row links to the error's page filtered to this user's
     * occurrences.
     *
     * @param int|null $userId The user's ID, or null for the current user's own account.
     * @return Response
     * @throws BadRequestHttpException If there is no such user, or this is not a control panel request.
     * @throws ForbiddenHttpException If the current user may not view the user or their errors.
     * @throws InvalidConfigException If the inbox service cannot be created.
     * @throws InvalidArgumentException If the status filter is not an inbox tab, or the order is unknown.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public function actionIndex(?int $userId = null): Response
    {
        $this->requireCpRequest();
        $this->requirePermission(ErrorsController::PERMISSION_VIEW);
        $this->requirePermission(ErrorsController::PERMISSION_VIEW_USERS);

        $user = $this->editedUser($userId);

        if (!Craft::$app->getElements()->canView($user)) {
            throw new ForbiddenHttpException('User not authorized to view this user.');
        }

        /** @var SettingsModel $settings */
        $settings = Hiccup::getInstance()->getSettings();
        $periods = self::periods($settings->retentionDays);
        $period = (int)$this->request->getQueryParam(self::PERIOD_PARAM, max($periods));
        $period = in_array($period, $periods, true) ? $period : max($periods);
        $status = (string)$this->request->getQueryParam(self::STATUS_PARAM, 'all');
        $status = in_array($status, self::STATUSES, true) ? $status : 'all';
        $sort = (string)$this->request->getQueryParam(self::SORT_PARAM, 'recent');
        $sort = in_array($sort, Inbox::USER_SORTS, true) ? $sort : 'recent';

        $inbox = Hiccup::getInstance()->getInbox();
        $userId = (int)$user->id;
        $summary = $inbox->getUserErrorSummary($userId, $period);
        $total = match ($status) {
            'all' => $summary['issues'],
            'unresolved' => $summary['unresolved'],
            default => $summary['issues'] > 0 ? $inbox->countErrorsForUser($userId, $period, $status) : 0,
        };
        $totalPages = max(1, (int)ceil($total / self::PER_PAGE));
        $page = min(max(1, $this->request->getPageNum()), $totalPages);
        $offset = ($page - 1) * self::PER_PAGE;
        $errors = [];

        if ($total > 0) {
            foreach ($inbox->getErrorsForUser($userId, self::PER_PAGE, $offset, $status, $period, $sort) as $error) {
                $error['heading'] = ErrorHeading::errorHeading($error);
                $error['url'] = UrlHelper::cpUrl('hiccup/errors/' . $error['id'], [
                    ErrorsController::OCCURRENCE_FILTER_PARAM => 'user:' . $userId,
                ]);
                $errors[] = $error;
            }
        }

        /** @var Paginate $pageInfo */
        $pageInfo = Craft::createObject([
            'class' => Paginate::class,
            'first' => $offset + 1,
            'last' => $offset + count($errors),
            'total' => $total,
            'currentPage' => $page,
            'totalPages' => $totalPages,
        ]);

        $response = $this->asEditUserScreen($user, self::SCREEN);
        /** @var CpScreenResponseBehavior $screen */
        $screen = $response->getBehavior(CpScreenResponseBehavior::NAME);

        return $screen->contentTemplate('hiccup/users/_errors', [
            'displayName' => Hiccup::getInstance()->getDisplayName(),
            'name' => $user->getName(),
            'errors' => $errors,
            'summary' => $summary,
            'period' => $period,
            'periods' => $periods,
            'periodParam' => self::PERIOD_PARAM,
            'status' => $status,
            'statusParam' => self::STATUS_PARAM,
            'statuses' => self::STATUSES,
            'sort' => $sort,
            'sortParam' => self::SORT_PARAM,
            'sorts' => Inbox::USER_SORTS,
            'pageInfo' => $pageInfo,
            'inboxUrl' => UrlHelper::cpUrl('hiccup/all', [ErrorsController::USER_PARAM => $userId]),
            'footerLink' => count($errors) > self::FOOTER_LINK_ROWS,
        ]);
    }
}
