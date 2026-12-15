<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

namespace johnhenry\hiccup\helpers;

use Craft;
use johnhenry\hiccupcore\RequestSnapshot;
use johnhenry\hiccupcore\UserAgentSummary;

/**
 * Builds the short summaries the occurrence pane's request and environment rows show beside their titles.
 *
 * Every summary is read from what was stored, which capture already masked
 * for credentials, and names what was masked without showing it: the
 * headers say "cookies hidden" for a masked Cookie header, and the body says
 * which fields were masked. Each summary is a list of parts the template
 * joins with a dot; an empty list means there is nothing to summarise.
 *
 * @author John Henry Donovan
 * @since 1.0.0
 */
class RequestSummary
{
    // =========================================================================
    // Public Methods
    // =========================================================================

    /**
     * Returns the path and query of a stored URL, without the scheme, host or fragment.
     *
     * @param string|null $url The stored URL, already masked for credentials.
     * @return string An empty string when there is no path.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public static function target(?string $url): string
    {
        if ($url === null || $url === '') {
            return '';
        }

        $parts = parse_url($url);

        if (!is_array($parts)) {
            return '';
        }

        $path = $parts['path'] ?? '';

        if ($path === '' && !isset($parts['query'])) {
            return '';
        }

        return ($path === '' ? '/' : $path) . (isset($parts['query']) ? '?' . $parts['query'] : '');
    }

    /**
     * Returns the summary of the stored headers: browser and OS, the first language, the referring host, and whether cookies were hidden.
     *
     * @param array<string, string> $headers The stored headers, by name.
     * @param string|null $userAgent The stored user agent, read when the headers have none.
     * @return string[]
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public static function headers(array $headers, ?string $userAgent): array
    {
        $byName = array_change_key_case($headers);
        $agent = UserAgentSummary::fromUserAgent($byName['user-agent'] ?? $userAgent);
        $parts = [];

        if ($agent['browser'] !== null && $agent['os'] !== null) {
            $parts[] = Craft::t('hiccup', '{browser} on {os}', ['browser' => $agent['browser'], 'os' => $agent['os']]);
        } elseif ($agent['browser'] !== null || $agent['os'] !== null) {
            $parts[] = (string)($agent['browser'] ?? $agent['os']);
        }

        $language = trim(explode(';', explode(',', (string)($byName['accept-language'] ?? ''))[0])[0]);

        if ($language !== '' && $language !== '*') {
            $parts[] = $language;
        }

        $host = parse_url((string)($byName['referer'] ?? ''), PHP_URL_HOST);

        if (is_string($host) && $host !== '') {
            $parts[] = Craft::t('hiccup', 'from {host}', ['host' => $host]);
        }

        if (($byName['cookie'] ?? null) === RequestSnapshot::MASK) {
            $parts[] = Craft::t('hiccup', 'cookies hidden');
        }

        return $parts;
    }

    /**
     * Returns the summary of the stored body: its content type, how many fields it has, and what was masked.
     *
     * A masked field reads as "password masked" when every masked field is a
     * password, and as a count of masked fields otherwise. A withheld body
     * names only its content type, and a body that isn't fields names its
     * content type alone.
     *
     * @param array<string, mixed> $request The stored request, as `Inbox::getOccurrence()` gives it.
     * @return string[]
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public static function body(array $request): array
    {
        $parts = [];
        $type = self::contentType(is_array($request['headers'] ?? null) ? $request['headers'] : []);

        if ($type !== null) {
            $parts[] = $type;
        }

        if (($request['bodyWithheld'] ?? false) === true) {
            return $parts;
        }

        $fields = self::_fields($request['body'] ?? null);

        if ($fields === null) {
            return $parts;
        }

        $parts[] = Craft::t('hiccup', '{count, plural, =1{# field} other{# fields}}', ['count' => count($fields)]);
        $masked = self::_masked($fields, []);

        if ($masked === []) {
            return $parts;
        }

        $passwords = array_filter($masked, fn(string $name) => preg_match('/pass|pwd/i', $name) === 1);
        $parts[] = count($passwords) === count($masked)
            ? Craft::t('hiccup', 'password masked')
            : Craft::t('hiccup', '{count, plural, =1{# field masked} other{# fields masked}}', ['count' => count($masked)]);

        return $parts;
    }

    /**
     * Returns the media type of the stored Content-Type header, without its parameters.
     *
     * @param array<string, string> $headers The stored headers, by name.
     * @return string|null Null when there is no Content-Type header.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public static function contentType(array $headers): ?string
    {
        $value = array_change_key_case($headers)['content-type'] ?? '';
        $type = strtolower(trim(explode(';', (string)$value)[0]));

        return $type === '' ? null : $type;
    }

    /**
     * Returns the summary of the uploads: how many files and their total size.
     *
     * @param array<int, array{name: string, size: int, type: string}> $files The stored uploads.
     * @return string[]
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public static function uploads(array $files): array
    {
        if ($files === []) {
            return [];
        }

        return [
            Craft::t('hiccup', '{count, plural, =1{# file} other{# files}}', ['count' => count($files)]),
            Craft::$app->getFormatter()->asShortSize(array_sum(array_column($files, 'size')), 1),
        ];
    }

    /**
     * Returns the summary of the environment: Craft version and edition, PHP, the environment name, and the database.
     *
     * @param array<string, mixed>|null $context The recorded environment.
     * @param string|null $environment The error's environment name, such as `production`.
     * @return string[]
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public static function environment(?array $context, ?string $environment): array
    {
        $craft = self::_text($context, 'craftVersion');
        $php = self::_text($context, 'phpVersion');
        $parts = [];

        if ($craft !== null) {
            $parts[] = trim('Craft ' . $craft . ' ' . (self::_text($context, 'craftEdition') ?? ''));
        }

        if ($php !== null) {
            $parts[] = 'PHP ' . $php;
        }

        if ($environment !== null && $environment !== '') {
            $parts[] = $environment;
        }

        $database = self::database($context);

        if ($database !== null) {
            $parts[] = $database;
        }

        return $parts;
    }

    /**
     * Returns the database driver and version from a recorded environment, such as "MySQL 8.0.36".
     *
     * @param array<string, mixed>|null $context The recorded environment.
     * @return string|null Null on environments recorded without the database.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public static function database(?array $context): ?string
    {
        $database = trim((self::_text($context, 'dbDriver') ?? '') . ' ' . (self::_text($context, 'dbVersion') ?? ''));

        return $database === '' ? null : $database;
    }

    // =========================================================================
    // Private Methods
    // =========================================================================

    /**
     * Returns the body's fields: the stored structure, or a stored JSON string read back.
     *
     * @param mixed $body The stored body.
     * @return array<array-key, mixed>|null Null for a body that is plain text.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private static function _fields(mixed $body): ?array
    {
        if (is_array($body)) {
            return $body;
        }

        if (!is_string($body) || $body === '') {
            return null;
        }

        $decoded = json_decode($body, true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * Returns the names of the fields whose stored value is the mask, at any depth.
     *
     * @param array<array-key, mixed> $fields The fields.
     * @param string[] $found The names found so far.
     * @return string[]
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private static function _masked(array $fields, array $found): array
    {
        foreach ($fields as $name => $value) {
            if ($value === RequestSnapshot::MASK) {
                $found[] = (string)$name;
                continue;
            }

            if (is_array($value)) {
                $found = self::_masked($value, $found);
            }
        }

        return $found;
    }

    /**
     * Returns a non-empty string value from a recorded environment, or null.
     *
     * @param array<string, mixed>|null $context The recorded environment.
     * @param string $key The key.
     * @return string|null
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private static function _text(?array $context, string $key): ?string
    {
        $value = $context[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }
}
