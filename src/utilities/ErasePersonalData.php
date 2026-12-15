<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

namespace johnhenry\hiccup\utilities;

use Craft;
use craft\base\Utility;
use craft\web\twig\variables\Paginate;
use craft\web\View;
use johnhenry\hiccup\controllers\ErrorsController;
use johnhenry\hiccup\helpers\ExceptionLogText;
use johnhenry\hiccup\Hiccup;
use johnhenry\hiccup\models\SettingsModel;
use johnhenry\hiccup\services\ErasureLog;
use Throwable;

/**
 * The Hiccup Personal Data utility: finds and removes the personal data Hiccup holds, and only that.
 *
 * Deleting a user erases what Hiccup linked to their account. This utility
 * lists deleted users with remaining data and erases it, and finds and
 * erases an email address in what was recorded while someone wasn't signed
 * in or before they had an account, including the data of a user who still
 * exists with that address, keeping the account. At the bottom, Recent
 * erasures lists the erasure log a page at a time. Admins who may also manage
 * errors get the page; anyone else who can open the utility gets a notice.
 * The class and id keep their original names so the `utility:` permission
 * stays put.
 *
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */
class ErasePersonalData extends Utility
{
    // =========================================================================
    // Const Properties
    // =========================================================================

    /**
     * @var string The docs section on the ways to erase a person's data, including when their user can't be deleted, linked from the account results and the console.
     */
    public const ERASURE_OPTIONS_URL = 'https://johnhenry.ie/plugins/hiccup/docs/guide/users-and-erasure#data-erasure-options';

    // =========================================================================
    // Public Methods
    // =========================================================================

    /**
     * @inheritdoc
     *
     * @return string
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public static function displayName(): string
    {
        return Craft::t('hiccup', 'Hiccup Personal Data');
    }

    /**
     * @inheritdoc
     *
     * @return string
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public static function id(): string
    {
        return 'hiccup-erase-personal-data';
    }

    /**
     * @inheritdoc
     *
     * @return string|null
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public static function icon(): ?string
    {
        return 'user-xmark';
    }

    /**
     * @inheritdoc
     *
     * @return string
     * @throws \Twig\Error\LoaderError If the template is missing.
     * @throws \Twig\Error\RuntimeError If rendering fails.
     * @throws \Twig\Error\SyntaxError If the template does not compile.
     * @throws \yii\base\Exception If the template mode cannot be set.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public static function contentHtml(): string
    {
        $user = Craft::$app->getUser();
        $allowed = $user->getIsAdmin() && $user->checkPermission(ErrorsController::PERMISSION_MANAGE);
        $leftovers = null;
        $erasures = null;
        $pageInfo = null;

        if ($allowed) {
            try {
                $leftovers = Hiccup::getInstance()->getRetention()->getLeftoverUsers();
            } catch (Throwable $e) {
                Craft::error('Could not list the deleted users with residual data: ' . ExceptionLogText::describe($e), 'hiccup');
            }

            try {
                $erasures = Hiccup::getInstance()->getErasureLog()->getPage(Craft::$app->getRequest()->getPageNum());
                $pageInfo = self::_pageInfo($erasures);
            } catch (Throwable $e) {
                Craft::error('Could not read the erasure log: ' . $e::class, 'hiccup');
            }
        }

        /** @var SettingsModel $settings */
        $settings = Hiccup::getInstance()->getSettings();

        return Craft::$app->getView()->renderTemplate('hiccup/_utilities/erase-personal-data', [
            'allowed' => $allowed,
            'leftovers' => $leftovers,
            'erasures' => $erasures,
            'erasuresPageInfo' => $pageInfo,
            'erasureLogDays' => $settings->erasureLogDays,
            'utilityId' => static::id(),
            'erasureOptionsUrl' => self::ERASURE_OPTIONS_URL,
        ], View::TEMPLATE_MODE_CP);
    }

    // =========================================================================
    // Private Methods
    // =========================================================================

    /**
     * Builds the pagination for one page of the erasure log, for Craft's pagination include.
     *
     * @param array{total: int, page: int, totalPages: int, entries: list<array<string, mixed>>} $erasures The page.
     * @return Paginate
     * @throws \yii\base\InvalidConfigException If the object cannot be created.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private static function _pageInfo(array $erasures): Paginate
    {
        $first = ($erasures['page'] - 1) * ErasureLog::PER_PAGE;

        /** @var Paginate $pageInfo */
        $pageInfo = Craft::createObject([
            'class' => Paginate::class,
            'first' => $first + 1,
            'last' => $first + count($erasures['entries']),
            'total' => $erasures['total'],
            'currentPage' => $erasures['page'],
            'totalPages' => $erasures['totalPages'],
        ]);

        return $pageInfo;
    }
}
