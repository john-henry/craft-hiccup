<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

namespace johnhenry\hiccup\helpers;

use johnhenry\hiccupcore\Redactor;

/**
 * Blanks out URLs and email addresses in text that leaves the site.
 *
 * Used for messages and headings in MCP results and the GitHub issue body,
 * where a URL can carry a host, a token or a DSN password and an email address
 * identifies a person. The Copy for AI prompt keeps web addresses, through
 * [[maskUrls()]], because the person copying it reads it first. Text is
 * blanked before it is cut to a length, never after.
 *
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */
class SensitiveText
{
    // =========================================================================
    // Const Properties
    // =========================================================================

    /**
     * @var string What stands in for a URL.
     */
    public const URL = '[url]';

    /**
     * @var string What stands in for an email address.
     */
    public const EMAIL = '[email]';

    // =========================================================================
    // Private Const Properties
    // =========================================================================

    /**
     * @var string Matches a URL with any scheme.
     */
    private const URL_PATTERN = '/(\b[A-Za-z][A-Za-z0-9+.-]*:\/\/[^\s<>"\'`]+)/u';

    // =========================================================================
    // Public Methods
    // =========================================================================

    /**
     * Blanks out URLs and email addresses.
     *
     * URLs go first, so an address with credentials in it, such as
     * `mysql://user:pw@host`, is blanked whole.
     *
     * @param string $text The text.
     * @return string
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public static function blank(string $text): string
    {
        return self::blankEmails((string)preg_replace(self::URL_PATTERN, self::URL, $text));
    }

    /**
     * Keeps web addresses with the credentials in them masked, and blanks out other URLs and email addresses.
     *
     * A URL is blanked whole when it isn't `http` or `https`, such as a DSN,
     * or when it has a user name or password in it.
     *
     * @param string $text The text.
     * @return string
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public static function maskUrls(string $text): string
    {
        // The email pattern would read a whole address up to an `@` in it as one email, so each kind of text is masked on its own.
        $parts = preg_split(self::URL_PATTERN, $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];

        foreach ($parts as $index => $part) {
            $parts[$index] = $index % 2 === 1 ? self::_maskUrl($part) : self::blankEmails($part);
        }

        return implode('', $parts);
    }

    /**
     * Blanks out email addresses only.
     *
     * Stored text is cut to a length when it is captured, so it can end
     * partway through an address, after the `@` but before the domain's
     * ending. Text that ends, or stops at an ellipsis, with a word holding an
     * `@` is blanked as an address too, except for PHP's `@anonymous` class
     * marker. A cut before the `@` leaves nothing that can be told from an
     * ordinary word, which is why callers that cut text themselves blank it
     * first.
     *
     * @param string $text The text.
     * @return string
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public static function blankEmails(string $text): string
    {
        $text = (string)preg_replace('/[^\s@<>()"\'`,;:]+@[^\s@<>()"\'`,;:]+\.[A-Za-z]{2,}/u', self::EMAIL, $text);

        return (string)preg_replace('/[^\s@<>()"\'`,;:]+@(?!anonymous(?:…|$))[^\s@<>()"\'`,;:…]*(?=…|$)/u', self::EMAIL, $text);
    }

    // =========================================================================
    // Private Methods
    // =========================================================================

    /**
     * Returns a web address with its credentials masked, or [[URL]] when it can't be kept.
     *
     * `Redactor::url()` masks by parameter name and knows reset and login
     * paths. A webhook or bot address holds its secret in an ordinary path
     * segment, so long random-looking runs after the host are masked as well.
     *
     * @param string $url The URL.
     * @return string
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private static function _maskUrl(string $url): string
    {
        if (preg_match('/^https?:\/\/[^\/?#@]+(?=[\/?#]|$)/i', $url) !== 1) {
            return self::URL;
        }

        $masked = Redactor::url($url);

        if (preg_match('/^(https?:\/\/[^\/?#]+)(.*)$/is', $masked, $parts) !== 1) {
            return self::URL;
        }

        $rest = preg_replace([
            '/[^\/?&=#]+%40[^\/?&=#]+/i',
            '/[^\/?&=#@]+@[^\/?&=#@]*(?:\.[a-z]{2,}|…|$)/iu',
            '/\bbot\d+(?::|%3A)[^\/?#]+/i',
            '/(?<![A-Za-z0-9])(?=[A-Za-z]*\d|[a-z]*[A-Z]+[a-z]|[A-Z]*[a-z]+[A-Z])[A-Za-z0-9]{20,}/',
        ], [self::EMAIL, self::EMAIL, Redactor::MASK, Redactor::MASK], $parts[2]);

        return $rest === null ? self::URL : $parts[1] . $rest;
    }
}
