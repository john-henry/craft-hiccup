<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

namespace johnhenry\hiccup\helpers;

use Craft;
use craft\elements\User;
use craft\web\Request as WebRequest;
use johnhenry\hiccup\Hiccup;
use johnhenry\hiccupcore\RequestSnapshot;
use johnhenry\hiccupcore\UserContext;
use Throwable;
use yii\web\UploadedFile;

/**
 * Reads the current request's URL, user agent, stored snapshot and signed-in user for the capture paths.
 *
 * Every lookup runs from error handling, so none of them throws: an
 * unreadable request or user comes back as null.
 *
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */
class RequestContext
{
    // =========================================================================
    // Public Methods
    // =========================================================================

    /**
     * Returns the signed-in user, or null when there is none or it can't be read.
     *
     * @return User|null
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public static function identity(): ?User
    {
        try {
            $identity = Craft::$app->getUser()->getIdentity();
        } catch (Throwable) {
            return null;
        }

        return $identity instanceof User ? $identity : null;
    }

    /**
     * Returns the current request's absolute URL, or null when it can't be read.
     *
     * @return string|null
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public static function url(): ?string
    {
        try {
            return Craft::$app->getRequest()->getAbsoluteUrl();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Returns the current web request's user agent, or null off the web or when it can't be read.
     *
     * The environment keeps only the browser and OS names derived from it;
     * the full string is stored with the request snapshot alone.
     *
     * @return string|null
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public static function userAgent(): ?string
    {
        try {
            $request = Craft::$app->getRequest();

            return $request instanceof WebRequest ? $request->getUserAgent() : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Returns the stored copy of the current web request, or null off the web or when it can't be read.
     *
     * The URL is the one the occurrence is recorded with, when given. A body
     * the request cannot parse, such as malformed JSON, is kept as raw text
     * only when no credential name appears in it; otherwise a placeholder is
     * stored in its place. Uploads contribute their name, size and type only.
     *
     * @param string|null $url The occurrence's URL; null reads it from the request.
     * @return array<string, mixed>|null
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public static function snapshot(?string $url): ?array
    {
        try {
            $request = Craft::$app->getRequest();

            if (!$request instanceof WebRequest) {
                return null;
            }

            try {
                $parsed = $request->getBodyParams();
            } catch (Throwable) {
                $parsed = [];
            }

            try {
                $raw = $request->getRawBody();
            } catch (Throwable) {
                $raw = null;
            }

            return RequestSnapshot::build(
                $request->getMethod(),
                $url ?? $request->getAbsoluteUrl(),
                $request->getHeaders()->toArray(),
                $raw,
                $parsed,
                self::_uploads(),
                $request->getUserAgent(),
            );
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Builds the user context for the current request.
     *
     * Falls back to a bare context when the request can't be read, so the user
     * is still counted.
     *
     * @param User $user The signed-in user.
     * @return UserContext
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public static function userContext(User $user): UserContext
    {
        try {
            $request = Craft::$app->getRequest();

            return Hiccup::getInstance()->getUserContexts()->forUser(
                $user,
                $request->getMethod(),
                $request->getReferrer(),
                array_merge($request->getQueryParams(), $request->getBodyParams()),
            );
        } catch (Throwable $e) {
            try {
                Craft::warning('Could not build the user context: ' . ExceptionLogText::describe($e), 'hiccup');
            } catch (Throwable) {
                // Logging failed as well, so there is nowhere left to report to.
            }

            return new UserContext((int)$user->id);
        }
    }

    // =========================================================================
    // Private Methods
    // =========================================================================

    /**
     * Returns the name, size and type of every file uploaded with the request.
     *
     * @return array<int, array{name: string, size: int, type: string}>
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private static function _uploads(): array
    {
        $uploads = [];

        // Yii has no accessor for every upload, only lookups by field name, so
        // the field names come from the upload superglobal; values are read through UploadedFile.
        foreach (array_keys($_FILES) as $field) {
            foreach (UploadedFile::getInstancesByName((string)$field) as $file) {
                $uploads[] = ['name' => (string)$file->name, 'size' => (int)$file->size, 'type' => (string)$file->type];
            }
        }

        return $uploads;
    }
}
