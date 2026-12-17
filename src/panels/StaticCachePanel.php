<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

namespace johnhenry\hiccup\panels;

use Closure;
use Craft;
use craft\db\Query;
use craft\web\View;
use johnhenry\hiccup\controllers\ErrorsController;
use johnhenry\hiccup\events\DefineErrorPanelsEvent;
use johnhenry\hiccup\helpers\CsrfFailure;
use johnhenry\hiccup\helpers\ExceptionLogText;
use johnhenry\hiccup\records\ErrorTagRecord;
use putyourlightson\blitz\Blitz;
use putyourlightson\blitz\models\SiteUriModel;
use Throwable;
use Yii;
use yii\base\Event;
use yii\web\BadRequestHttpException;

/**
 * Explains a failed form submission as a probable stale token from a static cache, and how to fix it.
 *
 * It listens to the same `ErrorsController::EVENT_DEFINE_ERROR_PANELS` event as
 * a third-party plugin would. It adds a panel only for errors that are a
 * rejected CSRF check, and nothing it does can throw.
 *
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */
class StaticCachePanel
{
    // =========================================================================
    // Const Properties
    // =========================================================================

    /**
     * @var string The tag key the form's page path is stored under.
     */
    public const TAG_FORM_PAGE = 'form-page';

    /**
     * @var string The tag key the form's action route is stored under.
     */
    public const TAG_ACTION = 'action';

    // =========================================================================
    // Private Properties
    // =========================================================================

    /**
     * @var bool|null Whether Blitz is on, or null to ask Craft.
     */
    private ?bool $_blitzEnabled;

    /**
     * @var Closure|null Returns the form page paths that are cached, given all of them and the handles of the sites the error happened on; null to ask Blitz.
     */
    private ?Closure $_cachedLookup;

    /**
     * @var bool|null Whether Blitz is installed with its caching turned off, or null to ask Craft.
     */
    private ?bool $_blitzCachingOff;

    /**
     * @var bool|null Whether Formie fetches a fresh token when a page loads, or null to ask Formie.
     */
    private ?bool $_formieRefreshes;

    // =========================================================================
    // Public Methods
    // =========================================================================

    /**
     * @param bool|null $blitzEnabled Whether Blitz is installed, enabled and caching, or null to ask Craft.
     * @param Closure|null $cachedLookup Returns the form page paths that are cached, given all of them and the handles of the sites the error happened on; null to ask Blitz.
     * @param bool|null $blitzCachingOff Whether Blitz is installed with its caching turned off, or null to ask Craft.
     * @param bool|null $formieRefreshes Whether Formie fetches a fresh token when a page loads, or null to ask Formie.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function __construct(
        ?bool $blitzEnabled = null,
        ?Closure $cachedLookup = null,
        ?bool $blitzCachingOff = null,
        ?bool $formieRefreshes = null,
    ) {
        $this->_blitzEnabled = $blitzEnabled;
        $this->_cachedLookup = $cachedLookup;
        $this->_blitzCachingOff = $blitzCachingOff;
        $this->_formieRefreshes = $formieRefreshes;
    }

    /**
     * Registers the panel on the public error panel event.
     *
     * @return void
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public static function register(): void
    {
        Event::on(
            ErrorsController::class,
            ErrorsController::EVENT_DEFINE_ERROR_PANELS,
            static function(DefineErrorPanelsEvent $event): void {
                (new self())->handle($event);
            },
        );
    }

    /**
     * Adds the panel to the event when the error is a failed form submission.
     *
     * @param DefineErrorPanelsEvent $event The event.
     * @return void
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function handle(DefineErrorPanelsEvent $event): void
    {
        try {
            if (!$this->_isCsrfFailure($event->error)) {
                return;
            }

            $blitz = $this->_isBlitzEnabled();
            $errorId = (int)($event->error['id'] ?? 0);
            $pages = $this->_tagValues($errorId, self::TAG_FORM_PAGE);
            $cached = $blitz ? $this->_cachedPages($pages, $this->_tagValues($errorId, 'site')) : null;

            $event->panels[] = [
                'title' => Craft::t('hiccup', 'Static cache'),
                'html' => Craft::$app->getView()->renderTemplate(
                    'hiccup/_panels/static-cache',
                    [
                        'blitz' => $blitz,
                        'blitzOff' => !$blitz && $this->_isBlitzCachingOff(),
                        'pages' => $pages,
                        'cached' => $cached,
                        'formieRefreshes' => $this->_isFormieRefreshing($this->_tagValues($errorId, self::TAG_ACTION)),
                    ],
                    View::TEMPLATE_MODE_CP,
                ),
            ];
        } catch (Throwable $e) {
            Craft::warning('Could not build the static cache panel: ' . ExceptionLogText::describe($e), 'hiccup');
        }
    }

    // =========================================================================
    // Private Methods
    // =========================================================================

    /**
     * Returns whether the error is a rejected CSRF check.
     *
     * @param array<string, mixed> $error The error, as returned by `Inbox::getError()`.
     * @return bool
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _isCsrfFailure(array $error): bool
    {
        if (ltrim((string)($error['class'] ?? ''), '\\') !== BadRequestHttpException::class) {
            return false;
        }

        $message = (string)($error['message'] ?? '');

        return $message === CsrfFailure::MESSAGE || $message === Yii::t('yii', CsrfFailure::MESSAGE);
    }

    /**
     * Returns whether Blitz is installed, enabled and has caching turned on.
     *
     * @return bool
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _isBlitzEnabled(): bool
    {
        if ($this->_blitzEnabled !== null) {
            return $this->_blitzEnabled;
        }

        return $this->_isBlitzInstalled() && Blitz::$plugin->settings->cachingEnabled;
    }

    /**
     * Returns whether Blitz is installed and enabled but has caching turned off.
     *
     * @return bool
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _isBlitzCachingOff(): bool
    {
        if ($this->_blitzCachingOff !== null) {
            return $this->_blitzCachingOff;
        }

        return $this->_isBlitzInstalled() && !Blitz::$plugin->settings->cachingEnabled;
    }

    /**
     * Returns whether the Blitz plugin is loaded and enabled.
     *
     * @return bool
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _isBlitzInstalled(): bool
    {
        return class_exists(Blitz::class)
            && Craft::$app->getPlugins()->isPluginEnabled('blitz');
    }

    /**
     * Returns whether every form posted to Formie, and Formie fetches a fresh token when a page loads.
     *
     * Formie versions without `hasStaticCache()` need the token refreshed by hand, so they count as not refreshing.
     *
     * @param string[] $actions The action routes the forms posted to.
     * @return bool
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _isFormieRefreshing(array $actions): bool
    {
        if ($actions === []) {
            return false;
        }

        foreach ($actions as $action) {
            if (!str_starts_with($action, 'formie/')) {
                return false;
            }
        }

        if ($this->_formieRefreshes !== null) {
            return $this->_formieRefreshes;
        }

        $settings = Craft::$app->getPlugins()->getPlugin('formie')?->getSettings();

        return $settings !== null && method_exists($settings, 'hasStaticCache') && $settings->hasStaticCache();
    }

    /**
     * Returns an error's values for a tag key.
     *
     * @param int $errorId The error ID.
     * @param string $key The tag key.
     * @return string[] Values, most frequent first.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _tagValues(int $errorId, string $key): array
    {
        $values = (new Query())
            ->select(['tagValue'])
            ->from(ErrorTagRecord::tableName())
            ->where(['errorId' => $errorId, 'tagKey' => $key])
            ->orderBy(['count' => SORT_DESC, 'tagValue' => SORT_ASC])
            ->column();

        return array_values(array_map('strval', $values));
    }

    /**
     * Returns the form pages Blitz holds a cached copy of right now.
     *
     * @param string[] $pages The form page paths.
     * @param string[] $siteHandles The handles of the sites the error happened on.
     * @return string[]|null The cached ones, or null when the lookup is unavailable.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _cachedPages(array $pages, array $siteHandles): ?array
    {
        if ($pages === []) {
            return [];
        }

        try {
            if ($this->_cachedLookup !== null) {
                return array_values(($this->_cachedLookup)($pages, $siteHandles));
            }

            return $this->_blitzCachedPages($pages, $siteHandles);
        } catch (Throwable $e) {
            Craft::warning('Could not read Blitz\'s cache for the static cache panel: ' . ExceptionLogText::describe($e), 'hiccup');

            return null;
        }
    }

    /**
     * Asks Blitz's cache storage which of the paths it holds on the sites the error happened on.
     *
     * @param string[] $pages The form page paths.
     * @param string[] $siteHandles The handles of the sites the error happened on.
     * @return string[]|null The cached ones, or null when Blitz's storage is not reachable or no site is known.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _blitzCachedPages(array $pages, array $siteHandles): ?array
    {
        $storage = Blitz::$plugin->cacheStorage ?? null;
        $sites = [];

        foreach ($siteHandles as $handle) {
            $site = Craft::$app->getSites()->getSiteByHandle($handle);

            if ($site !== null) {
                $sites[] = $site;
            }
        }

        if ($storage === null || $sites === []) {
            return null;
        }

        $cached = [];

        foreach ($pages as $page) {
            foreach ($sites as $site) {
                $uri = $this->_siteUri($page, (string)parse_url($site->getBaseUrl(), PHP_URL_PATH));

                if ($uri === null) {
                    continue;
                }

                $siteUri = new SiteUriModel(['siteId' => $site->id, 'uri' => $uri]);

                if ($storage->get($siteUri) !== null) {
                    $cached[] = $page;
                    break;
                }
            }
        }

        return $cached;
    }

    /**
     * Returns a path relative to a site's base path, as Blitz keys its cache.
     *
     * @param string $path The page path.
     * @param string $basePath The site's base URL path.
     * @return string|null The site URI, or null when the path is outside the site.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _siteUri(string $path, string $basePath): ?string
    {
        $basePath = '/' . trim($basePath, '/');

        if ($basePath !== '/') {
            if ($path !== $basePath && !str_starts_with($path, $basePath . '/')) {
                return null;
            }

            $path = substr($path, strlen($basePath));
        }

        return trim($path, '/');
    }
}
