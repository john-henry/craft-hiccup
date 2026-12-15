<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

namespace johnhenry\hiccup\helpers;

use Craft;
use craft\helpers\App;
use craft\web\Request as WebRequest;
use johnhenry\hiccupcore\Source;
use johnhenry\hiccupcore\UserAgentSummary;
use PDO;
use Throwable;

/**
 * Describes the environment an occurrence happened in, for the error page and the AI prompt.
 *
 * The shape is `craftVersion`, `craftEdition`, `phpVersion`, `requestType`
 * (one of [[REQUEST_TYPES]]), `isLivePreview`, `plugins` (enabled plugins'
 * versions by handle), `browser`, `os`, `dbDriver` and `dbVersion`. Browser
 * and OS are derived names, only filled in for web requests. The environment
 * never holds the user agent itself; that is kept only in an occurrence's
 * stored request, while `storeRequestDetails` is on.
 *
 * The database version is read only from a connection that is already open,
 * so recording an error never opens one; without it the driver is named from
 * the configuration alone, which can't tell MariaDB from MySQL.
 *
 * Every lookup runs from error handling, so each one is caught on its own and
 * leaves its value null (or empty) when it fails.
 *
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */
class EnvironmentContext
{
    // =========================================================================
    // Const Properties
    // =========================================================================

    /**
     * @var string[] The request types, in the order the error page lists them.
     */
    public const REQUEST_TYPES = ['site', 'cp', 'action', 'console', 'queue', 'log'];

    /**
     * @var string The area of a site request or a front-end action request.
     */
    public const AREA_SITE = 'site';

    /**
     * @var string The area of a control panel request, including a control panel action request.
     */
    public const AREA_CP = 'cp';

    // =========================================================================
    // Public Methods
    // =========================================================================

    /**
     * Builds the environment for the current request.
     *
     * @param string|null $userAgent The user agent, for a web request.
     * @param string|null $source One of the `Source` constants. Console, queue and log sources are their own request type and never get a browser or OS.
     * @return array{craftVersion: ?string, craftEdition: ?string, phpVersion: string, requestType: ?string, isLivePreview: bool, plugins: array<string, string>, browser: ?string, os: ?string, dbDriver: ?string, dbVersion: ?string}
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public static function capture(?string $userAgent, ?string $source = null): array
    {
        $requestType = self::_requestType($source);
        $isWeb = in_array($requestType, ['site', 'cp', 'action'], true);
        $agent = $isWeb ? UserAgentSummary::fromUserAgent($userAgent) : ['browser' => null, 'os' => null];

        return [
            'craftVersion' => self::_try(fn() => Craft::$app->getVersion()),
            'craftEdition' => self::_try(fn() => Craft::$app->edition->name),
            'phpVersion' => PHP_VERSION,
            'requestType' => $requestType,
            'isLivePreview' => $isWeb && self::_isPreview(),
            'plugins' => self::_plugins(),
            'browser' => $agent['browser'],
            'os' => $agent['os'],
            'dbDriver' => self::_try(fn() => self::_dbDriver()),
            'dbVersion' => self::_try(fn() => self::_dbVersion()),
        ];
    }

    /**
     * Returns whether the current request is on the front end or in the control panel.
     *
     * Unlike the request type, this tells a control panel action request from
     * a front-end one.
     *
     * @param string|null $source One of the `Source` constants. Only web errors have an area.
     * @return string|null [[AREA_SITE]], [[AREA_CP]], or null for console, queue and log errors or when the request cannot be read.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public static function area(?string $source): ?string
    {
        if ($source !== Source::WEB) {
            return null;
        }

        try {
            $request = Craft::$app->getRequest();
        } catch (Throwable) {
            return null;
        }

        if (!$request instanceof WebRequest) {
            return null;
        }

        return $request->getIsCpRequest() ? self::AREA_CP : self::AREA_SITE;
    }

    // =========================================================================
    // Private Methods
    // =========================================================================

    /**
     * Works out the request type from the source, or from the request for web errors.
     *
     * @param string|null $source One of the `Source` constants.
     * @return string|null
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private static function _requestType(?string $source): ?string
    {
        if (in_array($source, [Source::CONSOLE, Source::QUEUE, Source::LOG], true)) {
            return $source;
        }

        try {
            $request = Craft::$app->getRequest();

            if (!$request instanceof WebRequest) {
                return Source::CONSOLE;
            }

            if ($request->getIsActionRequest()) {
                return 'action';
            }

            return $request->getIsCpRequest() ? 'cp' : 'site';
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Returns whether the current web request is a preview, such as live preview.
     *
     * @return bool
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private static function _isPreview(): bool
    {
        try {
            $request = Craft::$app->getRequest();

            return $request instanceof WebRequest && $request->getIsPreview();
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Returns the database driver's name: MySQL, MariaDB or PostgreSQL.
     *
     * MariaDB is told from MySQL by the server version, so a connection that
     * isn't open yet is named from its driver alone.
     *
     * @return string
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private static function _dbDriver(): string
    {
        $db = Craft::$app->getDb();

        if ($db->getIsPgsql()) {
            return 'PostgreSQL';
        }

        return str_contains(strtolower((string)self::_dbServerVersion()), 'mariadb') ? 'MariaDB' : 'MySQL';
    }

    /**
     * Returns the database server's version, or null when the connection isn't open.
     *
     * @return string|null
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private static function _dbVersion(): ?string
    {
        $version = self::_dbServerVersion();

        return $version === null ? null : App::normalizeVersion($version);
    }

    /**
     * Returns the version string the primary database server reports, or null when its connection isn't open.
     *
     * It is read from the primary connection's own PDO. Yii's schema reads the
     * version through a replica when replicas are set up, which would open a
     * replica connection while an error is being handled.
     *
     * @return string|null
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private static function _dbServerVersion(): ?string
    {
        $db = Craft::$app->getDb();

        if (!$db->getIsActive()) {
            return null;
        }

        return (string)$db->getMasterPdo()->getAttribute(PDO::ATTR_SERVER_VERSION);
    }

    /**
     * Returns the version of every enabled plugin, by handle.
     *
     * @return array<string, string>
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private static function _plugins(): array
    {
        try {
            $info = Craft::$app->getPlugins()->getAllPluginInfo();
        } catch (Throwable) {
            return [];
        }

        $plugins = [];

        foreach ($info as $handle => $plugin) {
            if (($plugin['isEnabled'] ?? false) !== true) {
                continue;
            }

            $plugins[(string)$handle] = (string)($plugin['version'] ?? '');
        }

        ksort($plugins);

        return $plugins;
    }

    /**
     * Runs a lookup, returning null when it fails.
     *
     * @param callable(): mixed $lookup The lookup.
     * @return string|null
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private static function _try(callable $lookup): ?string
    {
        try {
            $value = $lookup();
        } catch (Throwable) {
            return null;
        }

        return $value === null ? null : (string)$value;
    }
}
