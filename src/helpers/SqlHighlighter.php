<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

namespace johnhenry\hiccup\helpers;

use johnhenry\hiccupcore\SqlFormatter;
use johnhenry\hiccupcore\SqlTokens;

/**
 * Lays out and highlights the SQL a database error quotes, as escaped HTML.
 *
 * The layout comes from `SqlFormatter`, which only changes whitespace between
 * tokens, so the statement says what it said. Every token is escaped before it
 * is wrapped: keywords, strings, whole numbers and comments each go in an
 * `hc-hl-<kind>` span, as in the stack trace. A column the database's own message names can be
 * marked wherever the SQL names it, as a name and never as a value.
 *
 * Each line goes in an `hc-sql-line` span, so a line too long for the panel
 * can wrap with a hanging indent. A line break between tokens closes one line
 * and opens the next; one inside a string or comment stays in its line.
 *
 * @author John Henry Donovan
 * @since 1.0.0
 */
class SqlHighlighter
{
    // =========================================================================
    // Const Properties
    // =========================================================================

    /**
     * @var string The tag that opens each line.
     */
    public const LINE_OPEN = '<span class="hc-sql-line">';

    /**
     * @var string The tag that closes each line.
     */
    public const LINE_CLOSE = '</span>';

    // =========================================================================
    // Public Methods
    // =========================================================================

    /**
     * Returns the SQL as highlighted HTML, and whether the column was marked anywhere.
     *
     * A quoted name, or a bare word that isn't a keyword, is marked when it
     * matches the column without regard to case, or matches the last part of
     * a column given as `table.column`. A string is never marked, so in MySQL,
     * where double quotes hold a string, a double-quoted word never is.
     *
     * @param string $sql The SQL, as stored.
     * @param string $dialect How quotes and comments read, one of the `SqlTokens::DIALECT_*` constants.
     * @param string|null $column The column to mark, or null.
     * @return array{html: string, marked: bool}
     *
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public static function highlight(string $sql, string $dialect = SqlTokens::DIALECT_ANY, ?string $column = null): array
    {
        $names = $column !== null && $column !== '' ? array_unique([$column, substr((string)strrchr('.' . $column, '.'), 1)]) : [];
        $html = self::LINE_OPEN;
        $marked = false;

        foreach (SqlFormatter::format($sql, $dialect) as $token) {
            if ($token['type'] === SqlTokens::SPACE) {
                $html .= self::_space($token['text']);
                continue;
            }

            $escaped = htmlspecialchars($token['text'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $kind = match (true) {
                $token['keyword'] => 'keyword',
                $token['type'] === SqlTokens::STRING => 'string',
                $token['type'] === SqlTokens::COMMENT => 'comment',
                $token['type'] === SqlTokens::WORD && ctype_digit($token['text']) => 'number',
                default => null,
            };

            if ($kind !== null) {
                $html .= '<span class="hc-hl-' . $kind . '">' . $escaped . '</span>';
                continue;
            }

            if ($names !== [] && self::_isName($token, $names)) {
                $html .= '<mark class="hc-sql-mark">' . $escaped . '</mark>';
                $marked = true;
                continue;
            }

            $html .= $escaped;
        }

        return ['html' => $html . self::LINE_CLOSE, 'marked' => $marked];
    }

    // =========================================================================
    // Private Methods
    // =========================================================================

    /**
     * Returns a run of whitespace, closing the line and opening the next after each line break in it.
     *
     * The line break stays inside the line it ends, so the text reads the
     * same and no break sits between two lines to show as an empty one.
     *
     * @param string $space The whitespace.
     * @return string
     *
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private static function _space(string $space): string
    {
        return str_replace("\n", "\n" . self::LINE_CLOSE . self::LINE_OPEN, $space);
    }

    /**
     * Returns whether a token names one of the given columns.
     *
     * @param array{type: string, text: string, keyword: bool} $token The token.
     * @param string[] $names The column names.
     * @return bool
     *
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private static function _isName(array $token, array $names): bool
    {
        $text = $token['text'];

        if ($token['type'] === SqlTokens::IDENTIFIER) {
            if (strlen($text) < 2 || $text[strlen($text) - 1] !== $text[0]) {
                return false;
            }

            $text = str_replace($text[0] . $text[0], $text[0], substr($text, 1, -1));
        } elseif ($token['type'] !== SqlTokens::WORD) {
            return false;
        }

        foreach ($names as $name) {
            if (strcasecmp($text, $name) === 0) {
                return true;
            }
        }

        return false;
    }
}
