<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

namespace johnhenry\hiccup\capture;

use Craft;
use craft\console\Application as ConsoleApplication;
use craft\console\ErrorHandler as ConsoleErrorHandler;
use craft\console\Request as ConsoleRequest;
use craft\events\ExceptionEvent;
use craft\i18n\Translation;
use craft\queue\BaseJob;
use craft\web\Application as WebApplication;
use craft\web\ErrorHandler as WebErrorHandler;
use johnhenry\hiccup\helpers\CsrfFailure;
use johnhenry\hiccup\helpers\EnvironmentContext;
use johnhenry\hiccup\helpers\ExceptionLogText;
use johnhenry\hiccup\helpers\RequestContext;
use johnhenry\hiccup\helpers\SensitiveText;
use johnhenry\hiccup\Hiccup;
use johnhenry\hiccup\models\SettingsModel;
use johnhenry\hiccupcore\CapturePolicy;
use johnhenry\hiccupcore\CredentialNames;
use johnhenry\hiccupcore\Fingerprinter;
use johnhenry\hiccupcore\Redactor;
use johnhenry\hiccupcore\Source;
use Throwable;
use yii\base\Event;
use yii\console\Exception as ConsoleException;
use yii\console\UnknownCommandException;
use yii\queue\ExecEvent;
use yii\queue\Queue;
use yii\web\HttpException;

/**
 * Captures errors from Craft 5's web and console error handlers and its queue.
 *
 * Listeners read the settings when an event fires, so a settings change
 * applies without a restart. Nothing here may throw: the listeners run inside
 * Craft's error handling, where a second failure would hide the first.
 *
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */
class Craft5Capture implements CaptureAdapter
{
    // =========================================================================
    // Const Properties
    // =========================================================================

    /**
     * @var int The most console command arguments kept, after the route.
     */
    public const MAX_COMMAND_ARGUMENTS = 20;

    /**
     * @var int The longest a console command argument or the route may be, in characters.
     */
    public const MAX_COMMAND_ARGUMENT_LENGTH = 200;

    /**
     * @var int The longest a queue job description may be, in characters.
     */
    public const MAX_JOB_DESCRIPTION_LENGTH = 200;

    // =========================================================================
    // Public Methods
    // =========================================================================

    /**
     * @inheritdoc
     *
     * @return void
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function register(): void
    {
        if (Craft::$app instanceof WebApplication) {
            Event::on(
                WebErrorHandler::class,
                WebErrorHandler::EVENT_BEFORE_HANDLE_EXCEPTION,
                [$this, 'handleWebException'],
            );
        }

        if (Craft::$app instanceof ConsoleApplication) {
            Event::on(
                ConsoleErrorHandler::class,
                ConsoleErrorHandler::EVENT_BEFORE_HANDLE_EXCEPTION,
                [$this, 'handleConsoleException'],
            );
        }

        Event::on(Queue::class, Queue::EVENT_AFTER_ERROR, [$this, 'handleQueueError']);
    }

    /**
     * Returns the HTTP status code an exception carries.
     *
     * @param Throwable $e The exception.
     * @return int|null The status code, or null when the exception is not an HTTP one.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public static function statusCode(Throwable $e): ?int
    {
        return $e instanceof HttpException ? $e->statusCode : null;
    }

    /**
     * Returns a console argument with its credentials masked, cut to `MAX_COMMAND_ARGUMENT_LENGTH`.
     *
     * An option written as `name=value` whose name marks a credential keeps
     * its name and loses its value. Any other value is masked as an address
     * when it holds one, and as free text otherwise. Email addresses in free
     * text are blanked to `[email]`, in an option's value and in any other argument.
     *
     * @param string $argument The argument, as given.
     * @return string
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public static function maskArgument(string $argument): string
    {
        if (preg_match('/^(-{0,2}[\w.\[\]-]+)=(.*)$/s', $argument, $m) === 1) {
            $value = CredentialNames::matches(ltrim($m[1], '-')) ? Redactor::MASK : self::_commandValue($m[2]);

            return (string)Redactor::text($m[1] . '=' . $value, self::MAX_COMMAND_ARGUMENT_LENGTH);
        }

        return (string)Redactor::text(self::_commandValue($argument), self::MAX_COMMAND_ARGUMENT_LENGTH);
    }

    /**
     * Returns a queue job's description with its credentials masked as free text, cut to `MAX_JOB_DESCRIPTION_LENGTH`.
     *
     * @param string $description The description, translated.
     * @return string
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public static function maskJobDescription(string $description): string
    {
        return (string)Redactor::text(Redactor::freeText($description), self::MAX_JOB_DESCRIPTION_LENGTH);
    }

    /**
     * Returns whether the current request is a control panel request that the settings say not to record.
     *
     * Craft counts a control panel action request as a control panel request
     * too. Console requests are never skipped here.
     *
     * @param SettingsModel $settings The plugin settings.
     * @return bool
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public static function skipsCpRequest(SettingsModel $settings): bool
    {
        return !$settings->recordCpErrors && EnvironmentContext::area(Source::WEB) === EnvironmentContext::AREA_CP;
    }

    /**
     * Records an exception the web error handler is about to render.
     *
     * @param ExceptionEvent $event The event.
     * @return void
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function handleWebException(ExceptionEvent $event): void
    {
        try {
            $settings = $this->_settings();

            if (!$settings->enabled) {
                return;
            }

            if (self::skipsCpRequest($settings)) {
                return;
            }

            $request = Craft::$app->getRequest();
            $e = $event->exception;
            $user = RequestContext::identity();
            $statusCode = self::statusCode($this->_fingerprinter()->unwrap($e));

            $isCsrfFailure = CsrfFailure::detect($e, $request);

            if (!$this->_shouldRecord($e, $statusCode, $user !== null, $isCsrfFailure)) {
                return;
            }

            Hiccup::getInstance()->getRecorder()->capture(
                $e,
                Source::WEB,
                RequestContext::url(),
                $statusCode,
                $user !== null ? RequestContext::userContext($user) : null,
                $isCsrfFailure ? CsrfFailure::tags($request) : [],
            );
        } catch (Throwable $captureError) {
            $this->_warn('Could not capture a web exception', $captureError);
        }
    }

    /**
     * Records an exception the console error handler is about to print.
     *
     * @param ExceptionEvent $event The event.
     * @return void
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function handleConsoleException(ExceptionEvent $event): void
    {
        try {
            $settings = $this->_settings();

            if (!$settings->enabled || !$settings->captureConsole) {
                return;
            }

            $e = $event->exception;

            // Bad command-line input is the operator's mistake, not a fault in the site.
            if ($e instanceof UnknownCommandException || $e instanceof ConsoleException) {
                return;
            }

            if (!$this->_shouldRecord($e, null, false)) {
                return;
            }

            $command = $this->_commandContext();

            Hiccup::getInstance()->getRecorder()->capture(
                $e,
                Source::CONSOLE,
                context: $command === null ? [] : ['command' => $command],
            );
        } catch (Throwable $captureError) {
            $this->_warn('Could not capture a console exception', $captureError);
        }
    }

    /**
     * Records a queue job's exception once the job will not be retried.
     *
     * @param ExecEvent $event The event.
     * @return void
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function handleQueueError(ExecEvent $event): void
    {
        try {
            $settings = $this->_settings();

            if (!$settings->enabled || !$settings->captureQueue || $event->retry) {
                return;
            }

            $e = $event->error;

            if (!$e instanceof Throwable || !$this->_shouldRecord($e, null, false)) {
                return;
            }

            $job = $this->_jobContext($event);

            Hiccup::getInstance()->getRecorder()->capture(
                $e,
                Source::QUEUE,
                context: $job === null ? [] : ['job' => $job],
            );
        } catch (Throwable $captureError) {
            $this->_warn('Could not capture a queue error', $captureError);
        }
    }

    // =========================================================================
    // Private Methods
    // =========================================================================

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
     * Returns a fingerprinter rooted at the project.
     *
     * @return Fingerprinter
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _fingerprinter(): Fingerprinter
    {
        return new Fingerprinter((string)Craft::getAlias('@root'));
    }

    /**
     * Returns the failed queue job's class, description, attempt and ID.
     *
     * A failure reading the job leaves it out rather than stopping the capture.
     *
     * @param ExecEvent $event The queue error event.
     * @return array{class: string, description: ?string, attempt: int, id: ?string}|null Null when there is no job.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _jobContext(ExecEvent $event): ?array
    {
        try {
            $job = $event->job;

            if ($job === null) {
                return null;
            }

            $description = null;

            if ($job instanceof BaseJob) {
                try {
                    $raw = $job->getDescription();
                    $description = $raw === null ? null : self::maskJobDescription(Translation::translate($raw));
                } catch (Throwable $descriptionError) {
                    $this->_warn('Could not read the failed queue job description', $descriptionError);
                }
            }

            return [
                'class' => $job::class,
                'description' => $description,
                'attempt' => (int)$event->attempt,
                'id' => $event->id === null ? null : (string)$event->id,
            ];
        } catch (Throwable $jobError) {
            $this->_warn('Could not read the failed queue job', $jobError);

            return null;
        }
    }

    /**
     * Returns the console command's route and arguments, with credential values masked.
     *
     * The route is the first parameter that is not an option. A long option
     * whose name marks a credential keeps its name and loses its value,
     * whether the value follows an `=` or comes as the next argument. When the
     * action's own name marks a credential (`set-password`, `generate-token`),
     * every argument that is not an option is masked, since its positional
     * values are the secret. Short options such as `-p` are kept as given,
     * because their meaning depends on the command. Every other argument is
     * masked by [[maskArgument()]]. Arguments past `MAX_COMMAND_ARGUMENTS` are
     * dropped and counted in a final `(N more)` entry. A failure reading the
     * request leaves the command out rather than stopping the capture.
     *
     * @return array{route: string, arguments: list<string>}|null Null outside a console request.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _commandContext(): ?array
    {
        try {
            $request = Craft::$app->getRequest();

            if (!$request instanceof ConsoleRequest) {
                return null;
            }

            $params = [];

            foreach ($request->getParams() as $param) {
                if (is_scalar($param)) {
                    $params[] = (string)$param;
                }
            }

            $route = '';

            foreach ($params as $i => $param) {
                if (!str_starts_with($param, '-')) {
                    $route = $param;
                    array_splice($params, $i, 1);
                    break;
                }
            }

            $segments = explode('/', $route);
            $secretAction = $route !== '' && CredentialNames::matches((string)end($segments));
            $arguments = [];
            $maskNext = false;

            foreach (array_slice($params, 0, self::MAX_COMMAND_ARGUMENTS) as $param) {
                if ($maskNext) {
                    $maskNext = false;
                    $arguments[] = Redactor::MASK;
                    continue;
                }

                if ($secretAction && !str_starts_with($param, '-')) {
                    $arguments[] = Redactor::MASK;
                    continue;
                }

                if (preg_match('/^--([\w-]+)$/', $param, $m) === 1 && CredentialNames::matches($m[1])) {
                    $maskNext = true;
                }

                $arguments[] = self::maskArgument($param);
            }

            $dropped = count($params) - self::MAX_COMMAND_ARGUMENTS;

            if ($dropped > 0) {
                $arguments[] = "($dropped more)";
            }

            return [
                'route' => (string)Redactor::text($route, self::MAX_COMMAND_ARGUMENT_LENGTH),
                'arguments' => $arguments,
            ];
        } catch (Throwable $requestError) {
            $this->_warn('Could not read the console command', $requestError);

            return null;
        }
    }

    /**
     * Masks the credentials in a console argument or option value: as an address when it holds one, and as free text otherwise, with email addresses in the free text blanked.
     *
     * @param string $value The value.
     * @return string
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private static function _commandValue(string $value): string
    {
        return str_contains($value, '://') ? Redactor::url($value) : SensitiveText::blankEmails(Redactor::freeText($value));
    }

    /**
     * Asks the capture policy whether an exception is worth recording.
     *
     * @param Throwable $e The exception.
     * @param int|null $statusCode The HTTP status code, if any.
     * @param bool $userLoggedIn Whether a user is signed in.
     * @param bool $isCsrfFailure Whether the exception is a form submission rejected by the CSRF check.
     * @return bool
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _shouldRecord(Throwable $e, ?int $statusCode, bool $userLoggedIn, bool $isCsrfFailure = false): bool
    {
        $policy = new CapturePolicy($this->_fingerprinter());

        return $policy->shouldRecord($e, $statusCode, $userLoggedIn, $this->_settings()->toPolicyConfig(), $isCsrfFailure);
    }

    /**
     * Logs a capture failure.
     *
     * @param string $context What was being done.
     * @param Throwable $e The failure.
     * @return void
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _warn(string $context, Throwable $e): void
    {
        try {
            Craft::warning($context . ': ' . ExceptionLogText::describe($e), 'hiccup');
        } catch (Throwable) {
            // Logging failed as well, so there is nowhere left to report to.
        }
    }
}
