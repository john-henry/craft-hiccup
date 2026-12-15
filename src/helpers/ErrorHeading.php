<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

namespace johnhenry\hiccup\helpers;

use Craft;
use johnhenry\hiccupcore\MessageSummary;
use johnhenry\hiccupcore\Redactor;

/**
 * Writes the heading an error is shown under, from its message or, failing that, its class in words.
 *
 * [[errorHeading()]] may use the message and is for the control panel.
 * [[classHeading()]] reads the class alone, for the alert email, which never
 * carries the message.
 *
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */
class ErrorHeading
{
    // =========================================================================
    // Const Properties
    // =========================================================================

    /**
     * @var int The longest heading taken from a message, in characters, including the ellipsis.
     */
    public const MAX_LENGTH = 120;

    /**
     * @var string[] Product and protocol names written as one word with capitals inside, kept whole and as written.
     */
    public const JOINED_WORDS = [
        'OAuth',
        'GitHub',
        'GitLab',
        'PayPal',
        'MySQL',
        'PostgreSQL',
        'GraphQL',
        'JavaScript',
        'TypeScript',
        'WordPress',
        'YouTube',
        'iOS',
        'macOS',
    ];

    /**
     * @var string[] Words that class names write in title case but that read as acronyms, upper-cased in a heading.
     */
    public const ACRONYMS = ['Http', 'Url', 'Json', 'Xml', 'Api', 'Sql', 'Id'];

    /**
     * @var string[] The SQL statements a message can open with when it is a query rather than a sentence.
     */
    public const SQL_VERBS = ['SELECT', 'INSERT', 'UPDATE', 'DELETE', 'REPLACE', 'CREATE', 'ALTER', 'DROP'];

    // =========================================================================
    // Public Methods
    // =========================================================================

    /**
     * Returns an error's heading.
     *
     * The message is good enough to be the heading when its summary, from
     * `MessageSummary::summarise()`, is not empty, does not just repeat the
     * class, holds at least one letter, is not a path or web address on its
     * own (one word with a `/` or `\` in it), and does not open with one of
     * the [[SQL_VERBS]] in capitals. The summary reads the first line only,
     * and takes the database, Twig and cURL boilerplate off it, so a
     * multi-line database error is headed by what the database said rather
     * than by its class. A summary longer than [[MAX_LENGTH]] is cut at the
     * last word boundary that fits and ends with an ellipsis; the page then
     * shows the whole message under the heading.
     *
     * Any other message gives [[classHeading()]].
     *
     * With `$blank`, for a heading that leaves the site, URLs and email
     * addresses are blanked out with `SensitiveText::blank()` before the cut,
     * so the cut can't leave part of an address. Whether the message can be
     * the heading is still decided on the message as stored, so a message
     * that is only a web address keeps the class heading.
     *
     * @param array<string, mixed> $error The error, with `class` and `message`.
     * @param bool $blank Whether to blank out URLs and email addresses.
     * @return string
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public static function errorHeading(array $error, bool $blank = false): string
    {
        $class = (string)($error['class'] ?? '');
        $summary = MessageSummary::summarise($class, (string)($error['message'] ?? ''), null)['summary'];

        if ($summary === null || !self::isUsableHeading($summary)) {
            return self::classHeading($class);
        }

        return MessageSummary::clamp($blank ? SensitiveText::blank($summary) : $summary, self::MAX_LENGTH);
    }

    /**
     * Returns the heading made from an error's class alone, never from its message.
     *
     * A log error reads "Logged error: {category}", an error with no class
     * reads "Unknown error", and any other class is [[humanise()]]d.
     *
     * @param string $class The error class, or `log:<category>` for a log error.
     * @return string
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public static function classHeading(string $class): string
    {
        if (trim($class) === '') {
            return Craft::t('hiccup', 'Unknown error');
        }

        if (!str_starts_with($class, MessageSummary::LOG_CLASS_PREFIX)) {
            return self::humanise($class);
        }

        $category = substr($class, strlen(MessageSummary::LOG_CLASS_PREFIX));

        return $category === ''
            ? Craft::t('hiccup', 'Logged error')
            : Craft::t('hiccup', 'Logged error: {category}', ['category' => $category]);
    }

    /**
     * Returns whether a message summary can stand as the heading.
     *
     * It can when it holds at least one letter, is not a path or web address
     * on its own (one word with a `/` or `\` in it), and does not open with
     * one of the [[SQL_VERBS]] in capitals.
     *
     * @param string $summary The summary, from `MessageSummary::summarise()`.
     * @return bool
     *
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public static function isUsableHeading(string $summary): bool
    {
        if (preg_match('/\p{L}/u', $summary) !== 1) {
            return false;
        }

        return !self::looksLikeCode($summary);
    }

    /**
     * Returns whether text reads as code rather than a sentence: a path or web address on its own (one word with a `/` or `\` in it), or SQL opening with one of the [[SQL_VERBS]] in capitals.
     *
     * @param string $text The text.
     * @return bool
     *
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public static function looksLikeCode(string $text): bool
    {
        if (preg_match('/^\S*[\/\\\\]\S*$/u', $text) === 1) {
            return true;
        }

        return preg_match('/^(?:' . implode('|', self::SQL_VERBS) . ')\b/', $text) === 1;
    }

    /**
     * Turns a class name into words: `ConnectException` reads "Connect exception".
     *
     * The namespace is dropped. Words split where a lower-case letter or digit
     * meets a capital, before the last capital of a run followed by a
     * lower-case letter, and at underscores. The [[JOINED_WORDS]] are never
     * split and keep their case wherever they fall, so `OAuthException` reads
     * "OAuth exception". The [[ACRONYMS]] are upper-cased, so
     * `NotFoundHttpException` reads "Not found HTTP exception". Words already
     * in capitals keep them, so `PDOException` reads "PDO exception". The
     * first of any other word starts with a capital and the rest are
     * lower-cased.
     *
     * An anonymous class is named by its parent: `RuntimeException@anonymous`
     * reads "Runtime exception (anonymous class)", and one with no parent
     * reads "Anonymous class". Any other name that isn't a plain PHP
     * identifier is returned as it is.
     *
     * @param string $class The class name.
     * @return string
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public static function humanise(string $class): string
    {
        $class = Redactor::className($class);

        if (str_ends_with($class, Redactor::ANONYMOUS_CLASS_MARKER)) {
            $parent = substr($class, 0, -strlen(Redactor::ANONYMOUS_CLASS_MARKER));

            return $parent === 'class' || $parent === ''
                ? Craft::t('hiccup', 'Anonymous class')
                : Craft::t('hiccup', '{class} (anonymous class)', ['class' => self::humanise($parent)]);
        }

        $slash = strrpos($class, '\\');
        $short = $slash === false ? $class : substr($class, $slash + 1);

        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $short) !== 1 || trim($short, '_') === '') {
            return $class;
        }

        $words = [];

        foreach (self::_segments($short) as $segment) {
            if (in_array($segment, self::JOINED_WORDS, true)) {
                $words[] = $segment;
                continue;
            }

            $spaced = (string)preg_replace('/(?<=[a-z0-9])(?=[A-Z])|(?<=[A-Z])(?=[A-Z][a-z])/', ' ', str_replace('_', ' ', $segment));
            array_push($words, ...(preg_split('/\s+/', trim($spaced), -1, PREG_SPLIT_NO_EMPTY) ?: []));
        }

        foreach ($words as $i => $word) {
            $words[$i] = self::_wordCase($word, $i === 0);
        }

        return implode(' ', $words);
    }

    // =========================================================================
    // Private Methods
    // =========================================================================

    /**
     * Splits a short class name into the [[JOINED_WORDS]] it holds and the runs of text between them.
     *
     * A joined word counts only where the next word starts after it: it must
     * be followed by a capital, a digit, an underscore or the end of the
     * name, so `MySQLi` is not read as `MySQL`.
     *
     * @param string $short The class name without its namespace.
     * @return string[]
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private static function _segments(string $short): array
    {
        $joined = implode('|', array_map(fn(string $word) => preg_quote($word, '/'), self::JOINED_WORDS));

        return preg_split('/(' . $joined . ')(?=[A-Z0-9_]|$)/', $short, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [$short];
    }

    /**
     * Returns a word of a humanised class name in the case it is shown in.
     *
     * @param string $word The word.
     * @param bool $first Whether it is the first word.
     * @return string
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private static function _wordCase(string $word, bool $first): string
    {
        if (in_array($word, self::JOINED_WORDS, true)) {
            return $word;
        }

        if (in_array(ucfirst(strtolower($word)), self::ACRONYMS, true)) {
            return strtoupper($word);
        }

        if (strlen($word) > 1 && strtoupper($word) === $word) {
            return $word;
        }

        return $first ? ucfirst(strtolower($word)) : strtolower($word);
    }
}
