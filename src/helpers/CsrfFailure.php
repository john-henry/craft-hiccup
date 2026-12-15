<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

namespace johnhenry\hiccup\helpers;

use craft\web\Request;
use johnhenry\hiccupcore\Redactor;
use Throwable;
use Yii;
use yii\web\BadRequestHttpException;
use yii\web\Controller;

/**
 * Recognises a form submission rejected by Yii's CSRF check, and describes it without its body.
 *
 * A visitor failing that check usually holds a token baked into a statically
 * cached page. Nothing here throws, and nothing from the request body or the
 * token is read except the `action` route, which is checked against a strict pattern.
 *
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */
class CsrfFailure
{
    // =========================================================================
    // Const Properties
    // =========================================================================

    /**
     * @var string The untranslated message Yii throws when the check fails.
     */
    public const MESSAGE = 'Unable to verify your data submission.';

    /**
     * @var string What an `action` body param has to look like to be kept as a tag.
     */
    public const ACTION_PATTERN = '/^[a-z0-9][a-z0-9\-\/]{0,99}$/';

    // =========================================================================
    // Public Methods
    // =========================================================================

    /**
     * Returns whether the exception is a POST rejected by the controller's CSRF check.
     *
     * The message alone is not enough, so the trace has to pass through
     * `yii\web\Controller::beforeAction()`, where the check runs.
     *
     * @param Throwable $e The exception.
     * @param Request $request The current request.
     * @return bool
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public static function detect(Throwable $e, Request $request): bool
    {
        try {
            if (!$e instanceof BadRequestHttpException || !$request->getIsPost()) {
                return false;
            }

            if ($e->getMessage() !== Yii::t('yii', self::MESSAGE) && $e->getMessage() !== self::MESSAGE) {
                return false;
            }

            foreach ($e->getTrace() as $frame) {
                if (($frame['class'] ?? null) === Controller::class && $frame['function'] === 'beforeAction') {
                    return true;
                }
            }

            return false;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Returns the tags that describe a rejected submission.
     *
     * `action` is the posted `action` route when it looks like one. `form-page`
     * is the path, with no query, of a same-host referrer.
     *
     * @param Request $request The current request.
     * @return array<string, list<string>> The tags, by key.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public static function tags(Request $request): array
    {
        $tags = [];

        try {
            $action = $request->getBodyParam('action');

            if (is_string($action) && preg_match(self::ACTION_PATTERN, $action) === 1) {
                $tags['action'] = [$action];
            }

            $referrer = $request->getReferrer();
            $host = is_string($referrer) ? parse_url($referrer, PHP_URL_HOST) : null;

            if (is_string($host) && strcasecmp($host, (string)$request->getHostName()) === 0) {
                $tags['form-page'] = [(string)Redactor::path($referrer)];
            }
        } catch (Throwable) {
            // A tag that cannot be read is left out; the error is still recorded.
        }

        return $tags;
    }
}
