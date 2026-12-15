<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

namespace johnhenry\hiccup\helpers;

/**
 * Puts stored values into Markdown as literal text.
 *
 * Values go inside code spans and fences, so GitHub and chat tools neither
 * format them nor turn `@name` into a mention.
 *
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */
class Markdown
{
    // =========================================================================
    // Public Methods
    // =========================================================================

    /**
     * Wraps a value in a code span, on one line.
     *
     * @param string $value The value.
     * @return string
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public static function inlineCode(string $value): string
    {
        $value = str_replace(["\r", "\n"], ' ', $value);
        $fence = str_repeat('`', self::_longestBacktickRun($value) + 1);
        $pad = str_starts_with($value, '`') || str_ends_with($value, '`') ? ' ' : '';

        return $fence . $pad . $value . $pad . $fence;
    }

    /**
     * Wraps text in a code fence longer than any backtick run inside it.
     *
     * @param string $text The text.
     * @param string $language The fence's language hint.
     * @return string
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public static function fence(string $text, string $language = ''): string
    {
        $fence = str_repeat('`', max(3, self::_longestBacktickRun($text) + 1));

        return $fence . $language . "\n" . $text . "\n" . $fence;
    }

    /**
     * Returns the code fence language for a stack frame's file: `twig` for a site template, otherwise `php`.
     *
     * @param string $file The frame's file.
     * @return string
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public static function languageFor(string $file): string
    {
        return str_starts_with($file, 'templates:') || str_ends_with($file, '.twig') ? 'twig' : 'php';
    }

    // =========================================================================
    // Private Methods
    // =========================================================================

    /**
     * Returns the length of the longest run of backticks in a string.
     *
     * @param string $value The string.
     * @return int
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private static function _longestBacktickRun(string $value): int
    {
        preg_match_all('/`+/', $value, $matches);

        return $matches[0] === [] ? 0 : max(array_map('strlen', $matches[0]));
    }
}
