<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

namespace johnhenry\hiccup\services;

use Carbon\CarbonImmutable;
use Craft;
use craft\errors\DbConnectException;
use johnhenry\hiccup\events\BeforeRecordEvent;
use johnhenry\hiccup\events\RecordEvent;
use johnhenry\hiccup\helpers\EnvironmentContext;
use johnhenry\hiccup\helpers\ExceptionLogText;
use johnhenry\hiccup\helpers\PluginAttribution;
use johnhenry\hiccup\helpers\RequestContext;
use johnhenry\hiccup\helpers\TagKeys;
use johnhenry\hiccup\Hiccup;
use johnhenry\hiccup\models\SettingsModel;
use johnhenry\hiccup\storage\CacheCounterStore;
use johnhenry\hiccup\storage\DbErrorStore;
use johnhenry\hiccupcore\Fingerprinter;
use johnhenry\hiccupcore\Occurrence;
use johnhenry\hiccupcore\OccurrenceFactory;
use johnhenry\hiccupcore\RateLimiter;
use johnhenry\hiccupcore\Source;
use johnhenry\hiccupcore\UserContext;
use johnhenry\hiccupcore\VisitorClassifier;
use Throwable;
use WeakMap;
use yii\base\Component;

/**
 * Turns caught exceptions and log messages into stored, grouped errors.
 *
 * Capturing never throws: it runs from error handlers, where a second failure
 * would replace the error being reported.
 *
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */
class Recorder extends Component
{
    // =========================================================================
    // Const Properties
    // =========================================================================

    /**
     * @event BeforeRecordEvent Fired before a caught exception is stored. Listeners can add tags or skip it.
     */
    public const EVENT_BEFORE_RECORD = 'beforeRecord';

    /**
     * @event RecordEvent Fired after an occurrence has been stored.
     */
    public const EVENT_AFTER_RECORD = 'afterRecord';

    // =========================================================================
    // Static Properties
    // =========================================================================

    /**
     * @var bool Whether a capture is in progress, so an error raised while storing one is not captured in turn.
     */
    private static bool $_capturing = false;

    /**
     * @var WeakMap<Throwable, true>|null The exception objects passed to `capture()`, held weakly so each entry goes with its exception.
     */
    private static ?WeakMap $_captured = null;

    // =========================================================================
    // Private Properties
    // =========================================================================

    /**
     * @var DbErrorStore|null The store, created on first use.
     */
    private ?DbErrorStore $_store = null;

    // =========================================================================
    // Public Methods
    // =========================================================================

    /**
     * Records a caught exception.
     *
     * The environment is stored with it. For web errors that includes the
     * browser and OS names, which are also counted as `browser` and `os` tags.
     * A web error also keeps a snapshot of its request while
     * `storeRequestDetails` is on. `$context` is merged over the captured
     * environment, for details only the caller knows, such as the queue job
     * or console command.
     *
     * @param Throwable $e The caught exception.
     * @param string $source One of the `Source` constants.
     * @param string|null $url The request URL.
     * @param int|null $statusCode The HTTP status code.
     * @param UserContext|null $userContext The signed-in user's context.
     * @param array<string, string|list<string>> $tags Extra tags, by key.
     * @param array<string, mixed> $context Extra environment values, by key.
     * @return int|null The error's ID, or null when nothing was stored.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function capture(
        Throwable $e,
        string $source,
        ?string $url = null,
        ?int $statusCode = null,
        ?UserContext $userContext = null,
        array $tags = [],
        array $context = [],
    ): ?int {
        if (self::$_capturing || $this->_hasConnectFailure($e)) {
            return null;
        }

        self::$_capturing = true;

        try {
            $now = CarbonImmutable::now('UTC');
            $fingerprinter = $this->_fingerprinter();

            $fingerprint = $fingerprinter->fingerprint($e);
            // Craft logs the exception a Twig error wraps rather than the wrapper
            // the capture hook was given, so both count as captured.
            self::$_captured ??= new WeakMap();
            self::$_captured[$e] = true;
            self::$_captured[$fingerprinter->unwrap($e)] = true;

            if (!$this->_createRateLimiter()->allow($fingerprint, $now)) {
                return null;
            }

            $context = array_merge(
                EnvironmentContext::capture($source === Source::WEB ? RequestContext::userAgent() : null, $source),
                $context,
            );

            $occurrence = $this->_createFactory($fingerprinter)->fromThrowable(
                $e,
                $source,
                $url,
                $statusCode,
                $userContext,
                $now,
                $this->_withEnvironmentTags($this->_withSiteTag($tags), $context),
            );
            $occurrence = $this->_withAttribution($occurrence);

            $event = new BeforeRecordEvent([
                'exception' => $e,
                'tags' => $occurrence->tags,
            ]);

            try {
                $this->trigger(self::EVENT_BEFORE_RECORD, $event);
            } catch (Throwable $listenerError) {
                $this->_warn('A before-record listener failed for a ' . $e::class, $listenerError);
            }

            if (!$event->isValid) {
                return null;
            }

            // The occurrence's URL is already masked with the shared credential
            // names, so the snapshot never holds a less masked copy of it.
            $request = $source === Source::WEB && $this->_settings()->storeRequestDetails
                ? RequestContext::snapshot($occurrence->url)
                : null;

            return $this->_store(
                $occurrence->withTags($event->tags),
                $context,
                $request,
                $this->_classify($source, $occurrence->userContext !== null, $request),
                EnvironmentContext::area($source),
            );
        } catch (Throwable $captureError) {
            $this->_warn('Could not record a ' . $e::class . ' from ' . $source, $captureError);

            return null;
        } finally {
            self::$_capturing = false;
        }
    }

    /**
     * Records a log message as an error.
     *
     * @param string $category The log category.
     * @param string $message The log message.
     * @param string|null $url The request URL.
     * @param UserContext|null $userContext The signed-in user's context.
     * @return int|null The error's ID, or null when nothing was stored.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function captureLog(
        string $category,
        string $message,
        ?string $url = null,
        ?UserContext $userContext = null,
    ): ?int {
        if (self::$_capturing) {
            return null;
        }

        self::$_capturing = true;

        try {
            $now = CarbonImmutable::now('UTC');

            // The fingerprint is taken from the redacted message, so the
            // occurrence is built before the rate check.
            $occurrence = $this->_createFactory($this->_fingerprinter())->fromLogMessage(
                $category,
                $message,
                $url,
                $userContext,
                $now,
                $this->_withSiteTag($this->_pluginTag(PluginAttribution::forLogCategory($category), TagKeys::BASIS_LOG)),
            );

            if (!$this->_createRateLimiter()->allow($occurrence->fingerprint, $now)) {
                return null;
            }

            return $this->_store(
                $occurrence,
                EnvironmentContext::capture(null, Source::LOG),
                null,
                $this->_classify(Source::LOG, $occurrence->userContext !== null, null),
            );
        } catch (Throwable $captureError) {
            $this->_warn('Could not record a log message in category ' . $category, $captureError);

            return null;
        } finally {
            self::$_capturing = false;
        }
    }

    /**
     * Returns whether this exception object was passed to `capture()` already, or is the one a captured Twig error wraps.
     *
     * Craft also logs the exceptions it handles, passing the same object, or
     * the wrapped one for a Twig error, so the log target uses this to avoid a
     * second row for the same error. A
     * different exception with the same fingerprint, such as one in a later
     * queue job, is not matched.
     *
     * @param Throwable $e The exception.
     * @return bool
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function hasCaptured(Throwable $e): bool
    {
        return isset(self::$_captured[$e]);
    }

    /**
     * Returns the store occurrences are written to.
     *
     * @return DbErrorStore
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function getStore(): DbErrorStore
    {
        return $this->_store ??= new DbErrorStore();
    }

    // =========================================================================
    // Private Methods
    // =========================================================================

    /**
     * Stores an occurrence and announces it.
     *
     * @param Occurrence $occurrence The occurrence.
     * @param array<string, mixed> $context The environment it happened in, from `EnvironmentContext::capture()`.
     * @param array<string, mixed>|null $request The request snapshot, for a web occurrence.
     * @param array{verdict: string, reasons: list<string>}|null $visitor The visitor verdict, from `_classify()`.
     * @param string|null $area Where a web occurrence happened, from `EnvironmentContext::area()`.
     * @return int The error's ID.
     * @throws Throwable If the store fails.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _store(Occurrence $occurrence, array $context, ?array $request = null, ?array $visitor = null, ?string $area = null): int
    {
        $store = $this->getStore();
        $store->occurrencesPerError = max(1, min(500, $this->_settings()->occurrencesPerError));
        $store->alertChannels = Hiccup::getInstance()->getAlerts()->enabledChannels();
        $result = $store->record($occurrence, $context, $request, $visitor, $area);

        try {
            $this->trigger(self::EVENT_AFTER_RECORD, new RecordEvent([
                'result' => $result,
                'occurrence' => $occurrence,
            ]));
        } catch (Throwable $listenerError) {
            $this->_warn('An after-record listener failed for error ' . $result->errorId, $listenerError);
        }

        return $result->errorId;
    }

    /**
     * Classifies the visitor behind an occurrence.
     *
     * The headers come from the stored request snapshot, so they are unknown
     * (and the header rules skipped) while `storeRequestDetails` is off.
     *
     * @param string $source One of the `Source` constants.
     * @param bool $signedIn Whether a user was signed in.
     * @param array<string, mixed>|null $request The request snapshot, if one was taken.
     * @return array{verdict: string, reasons: list<string>}
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _classify(string $source, bool $signedIn, ?array $request): array
    {
        $headers = $request === null ? null : (is_array($request['headers'] ?? null) ? $request['headers'] : []);

        return VisitorClassifier::classify(
            $source,
            $signedIn,
            $source === Source::WEB ? RequestContext::userAgent() : null,
            $headers,
        );
    }

    /**
     * Adds the `plugin` tag, and the `plugin-basis` tag that says how it was decided.
     *
     * A `plugin` tag the caller gave is kept, with the basis `reported`.
     * Otherwise frames are read innermost first, starting from the file that
     * threw. A stack trace lists call sites only, so when the stored frames do
     * not already lead with the throw site, the location stands in for it.
     * The first frame in a plugin or module names it: the basis is `thrown`
     * for the throw site, `template` for a template (a Twig error that wraps
     * another exception stores its template straight after the throw site),
     * and `frame` for any frame further out. When no frame does, the previous
     * exceptions are tried, outermost first, with the basis `previous`.
     *
     * @param Occurrence $occurrence The occurrence.
     * @return Occurrence
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _withAttribution(Occurrence $occurrence): Occurrence
    {
        foreach ($occurrence->tags as $key => $values) {
            if (strtolower((string)$key) === 'plugin') {
                return $values === [] ? $occurrence : $occurrence->withTags([TagKeys::PLUGIN_BASIS => [TagKeys::BASIS_REPORTED]]);
            }
        }

        $frames = ($occurrence->frames[0]['thrown'] ?? false) === true
            ? $occurrence->frames
            : [['file' => $occurrence->file], ...$occurrence->frames];
        $found = PluginAttribution::firstOwned($frames);

        if ($found !== null) {
            $file = (string)($frames[$found['index']]['file'] ?? '');

            return $occurrence->withTags($this->_pluginTag($found['owner'], match (true) {
                str_starts_with($file, 'templates:') => TagKeys::BASIS_TEMPLATE,
                $found['index'] === 0 => TagKeys::BASIS_THROWN,
                default => TagKeys::BASIS_FRAME,
            }));
        }

        $owner = PluginAttribution::forFrames($occurrence->chain);

        return $owner === null ? $occurrence : $occurrence->withTags($this->_pluginTag($owner, TagKeys::BASIS_PREVIOUS));
    }

    /**
     * Builds the `plugin` and `plugin-basis` tags for a handle.
     *
     * @param string|null $handle The plugin handle, or `module:<id>`.
     * @param string $basis How it was decided, one of the `TagKeys::BASIS_*` values.
     * @return array<string, string|list<string>> The tags, or no tags for null.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _pluginTag(?string $handle, string $basis): array
    {
        return $handle === null ? [] : ['plugin' => [$handle], TagKeys::PLUGIN_BASIS => [$basis]];
    }

    /**
     * Returns whether an exception or one it wraps is a failure to connect to the database.
     *
     * With the database unreachable there is nowhere to store the occurrence,
     * and trying would hold up the error page.
     *
     * @param Throwable $e The exception.
     * @return bool
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _hasConnectFailure(Throwable $e): bool
    {
        for ($current = $e; $current !== null; $current = $current->getPrevious()) {
            if ($current instanceof DbConnectException) {
                return true;
            }
        }

        return false;
    }

    /**
     * Logs a failure under the plugin's category, with its class and location.
     *
     * The message is left out: a database failure's carries the SQL with the
     * occurrence's values bound in.
     *
     * @param string $context What was being done.
     * @param Throwable $e The failure.
     * @return void
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _warn(string $context, Throwable $e): void
    {
        Craft::warning(sprintf(
            'Hiccup: %s. %s in %s:%d',
            $context,
            ExceptionLogText::describe($e),
            $e->getFile(),
            $e->getLine(),
        ), 'hiccup');
    }

    /**
     * Builds the rate limiter from the current settings.
     *
     * @return RateLimiter
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _createRateLimiter(): RateLimiter
    {
        $settings = $this->_settings();

        // A config file bypasses validation, so a limit below one is raised to one rather than recording nothing.
        return new RateLimiter(
            new CacheCounterStore(),
            max(1, $settings->maxPerErrorPerMinute),
            max(1, $settings->maxPerMinute),
        );
    }

    /**
     * Returns the current plugin settings.
     *
     * @return SettingsModel
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _settings(): SettingsModel
    {
        /** @var SettingsModel $settings */
        $settings = Hiccup::getInstance()->getSettings();

        return $settings;
    }

    /**
     * Builds the occurrence factory for this install.
     *
     * @param Fingerprinter $fingerprinter Groups and locates errors.
     * @return OccurrenceFactory
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _createFactory(Fingerprinter $fingerprinter): OccurrenceFactory
    {
        return new OccurrenceFactory($fingerprinter, $this->_basePath(), (string)Craft::$app->env);
    }

    /**
     * Adds the current site's handle as the `site` tag, in place of any given one.
     *
     * The site can be unavailable this early or this late in a request, in
     * which case the given tags are returned as they are.
     *
     * @param array<string, string|list<string>> $tags The given tags.
     * @return array<string, string|list<string>>
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _withSiteTag(array $tags): array
    {
        try {
            $handle = Craft::$app->getSites()->getCurrentSite()->handle;
        } catch (Throwable) {
            return $tags;
        }

        return ['site' => [(string)$handle]] + $tags;
    }

    /**
     * Adds the `browser` and `os` tags from the environment, in place of any given ones, when it names them.
     *
     * @param array<string, string|list<string>> $tags The given tags.
     * @param array<string, mixed> $context The environment, from `EnvironmentContext::capture()`.
     * @return array<string, string|list<string>>
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _withEnvironmentTags(array $tags, array $context): array
    {
        $added = [];

        foreach (['browser', 'os'] as $key) {
            if (is_string($context[$key] ?? null) && $context[$key] !== '') {
                $added[$key] = [$context[$key]];
            }
        }

        return $added + $tags;
    }

    /**
     * Returns a fingerprinter rooted at the project that knows the web root's entry script and the plugin folders.
     *
     * The web root is symlink-resolved when it can be, because Craft sets
     * `@webroot` from the script path while stack traces carry real paths.
     *
     * @return Fingerprinter
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _fingerprinter(): Fingerprinter
    {
        $webRoot = Craft::getAlias('@webroot', false);

        if (is_string($webRoot)) {
            $webRoot = realpath($webRoot) ?: $webRoot;
        }

        return new Fingerprinter(
            $this->_basePath(),
            is_string($webRoot) ? $webRoot : null,
            PluginAttribution::pluginPaths(),
        );
    }

    /**
     * Returns the project root that trace paths are made relative to.
     *
     * Craft sets `@root` from `CRAFT_BASE_PATH`.
     *
     * @return string
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _basePath(): string
    {
        return (string)Craft::getAlias('@root');
    }
}
