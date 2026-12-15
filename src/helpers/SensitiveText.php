<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

namespace johnhenry\hiccup\helpers;

/**
 * Blanks out URLs and email addresses in text that leaves the site.
 *
 * Used for messages and headings in the Copy for AI prompt, MCP results and
 * the GitHub issue body, where a URL can carry a host, a token or a DSN
 * password and an email address identifies a person. Text is blanked before
 * it is cut to a length, never after.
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
        return self::blankEmails((string)preg_replace('/\b[A-Za-z][A-Za-z0-9+.-]*:\/\/[^\s<>"\'`]+/u', self::URL, $text));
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
}
