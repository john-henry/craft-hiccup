<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

namespace johnhenry\hiccup\helpers;

use Throwable;

/**
 * Highlights the code lines shown for a stack frame, as escaped HTML.
 *
 * PHP files are read with PHP's own tokenizer: keywords, strings, variables,
 * comments and function names each go in an `hc-hl-<kind>` span. Twig
 * templates get spans for their tags and comments only. Any other file is
 * escaped and nothing more.
 *
 * The lines are a window cut out of a file, so the code may open or close
 * part-way through a token. The tokenizer only sees the window, so where a PHP
 * window starts is guessed from its first line alone:
 *
 * - A window that starts at line 1 is read as a file, from HTML mode.
 * - A window whose first line starts with `*` after any spaces is read as the
 *   inside of a comment, up to the comment's end. That is how a docblock or a
 *   starred block comment continues. A line that starts with `*` as a
 *   continued multiplication is read as a comment too.
 * - Any other window is read as PHP code.
 *
 * Nothing else is guessed. A window that opens inside a string, a heredoc or a
 * block comment whose lines do not start with `*` is read as code, so its
 * colours are wrong up to where that token ends, and an opening quote or
 * comment that is really a closing one colours the rest of the window.
 * Whatever the tokenizer makes of it, every character of the input comes back
 * out, escaped, on the line it came from.
 *
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */
class CodeHighlighter
{
    // =========================================================================
    // Const Properties
    // =========================================================================

    /**
     * @var int[] Tokens that name a class, function or constant.
     */
    private const NAME_TOKENS = [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE];

    /**
     * @var int[] Tokens that stand between two tokens without changing what the first one is.
     */
    private const SKIPPED_TOKENS = [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT];

    /**
     * @var int[] Tokens after which a name is a member, never a type word.
     */
    private const MEMBER_TOKENS = [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON];

    /**
     * @var string[] Type and constant words the tokenizer returns as plain names.
     */
    private const TYPE_WORDS = ['bool', 'false', 'float', 'int', 'iterable', 'mixed', 'never', 'null', 'object', 'parent', 'self', 'string', 'true', 'void'];

    // =========================================================================
    // Public Methods
    // =========================================================================

    /**
     * Returns the language a file is highlighted as.
     *
     * @param string $file The frame's file: a path, or `templates:<name>` for a Twig template.
     * @return string|null `php`, `twig`, or null when the file is highlighted as neither.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public static function language(string $file): ?string
    {
        if (str_starts_with($file, 'templates:')) {
            return 'twig';
        }

        return match (strtolower(pathinfo($file, PATHINFO_EXTENSION))) {
            'php' => 'php',
            'twig' => 'twig',
            default => null,
        };
    }

    /**
     * Returns code lines as escaped HTML, highlighted when the file is PHP or Twig.
     *
     * @param array<int, string> $lines The lines, keyed by line number, without line breaks.
     * @param string $file The frame's file, which picks the language; see [[language()]].
     * @return array<int, string> The HTML for each line, under the same keys.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public static function lines(array $lines, string $file): array
    {
        $plain = array_map(fn(mixed $line) => self::_escape((string)$line), $lines);
        $language = self::language($file);

        if ($lines === [] || $language === null) {
            return $plain;
        }

        foreach ($lines as $line) {
            if (str_contains((string)$line, "\n")) {
                return $plain;
            }
        }

        $numbers = array_keys($lines);
        $code = implode("\n", array_map(fn(mixed $line) => (string)$line, $lines));

        try {
            $pieces = $language === 'php' ? self::_phpPieces($code, $numbers[0] === 1) : self::_twigPieces($code);
        } catch (Throwable) {
            return $plain;
        }

        $html = $pieces === null ? [] : self::_toLines($pieces);

        return count($html) === count($numbers) ? array_combine($numbers, $html) : $plain;
    }

    // =========================================================================
    // Private Methods
    // =========================================================================

    /**
     * Splits PHP code into pieces of text, each with the kind it is highlighted as.
     *
     * Code that does not start at the file's first line is given an opening
     * tag, plus a comment opener when it starts on a docblock line, and the
     * text of those is left out of the pieces again. The tokenizer's warnings
     * are ignored: a broken token still comes back as text.
     *
     * @param string $code The code.
     * @param bool $fromStart Whether the code starts at the file's first line.
     * @return array<int, array{0: ?string, 1: string}>
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private static function _phpPieces(string $code, bool $fromStart): array
    {
        $prefix = '';

        if (!$fromStart) {
            $prefix = preg_match('/^\s*\*/', $code) === 1 ? '<?php /*' : '<?php ';
        }

        set_error_handler(fn() => true);

        try {
            $tokens = token_get_all($prefix . $code);
        } finally {
            restore_error_handler();
        }

        $skip = strlen($prefix);
        $pieces = [];

        foreach ($tokens as $i => $token) {
            $text = is_array($token) ? $token[1] : $token;

            if ($skip > 0) {
                $cut = min($skip, strlen($text));
                $text = substr($text, $cut);
                $skip -= $cut;
            }

            if ($text !== '') {
                $pieces[] = [self::_phpKind($tokens, $i), $text];
            }
        }

        return $pieces;
    }

    /**
     * Returns the kind a PHP token is highlighted as, or null for plain text.
     *
     * @param array<int, array{0: int, 1: string, 2: int}|string> $tokens The tokens.
     * @param int $i The token's position.
     * @return string|null
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private static function _phpKind(array $tokens, int $i): ?string
    {
        $token = $tokens[$i];

        if (!is_array($token)) {
            return $token === '"' || $token === '`' ? 'string' : null;
        }

        [$id, $text] = $token;

        return match (true) {
            in_array($id, [T_COMMENT, T_DOC_COMMENT], true) => 'comment',
            in_array($id, [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE, T_START_HEREDOC, T_END_HEREDOC], true) => 'string',
            $id === T_VARIABLE => 'variable',
            in_array($id, [T_OPEN_TAG, T_OPEN_TAG_WITH_ECHO, T_CLOSE_TAG], true) => 'keyword',
            in_array($id, self::NAME_TOKENS, true) => self::_nameKind($tokens, $i),
            in_array($id, [T_INLINE_HTML, T_WHITESPACE], true) => null,
            preg_match('/^[A-Za-z_]+$/', $text) === 1 => 'keyword',
            default => null,
        };
    }

    /**
     * Returns the kind a name token is highlighted as: a type word, a called or declared function, or plain.
     *
     * @param array<int, array{0: int, 1: string, 2: int}|string> $tokens The tokens.
     * @param int $i The name token's position.
     * @return string|null
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private static function _nameKind(array $tokens, int $i): ?string
    {
        $token = $tokens[$i];
        $previous = self::_neighbour($tokens, $i, -1);
        $previousId = is_array($previous) ? $previous[0] : null;

        if (is_array($token) && $token[0] === T_STRING && !in_array($previousId, self::MEMBER_TOKENS, true) && in_array(strtolower($token[1]), self::TYPE_WORDS, true)) {
            return 'keyword';
        }

        if ($previousId === T_FUNCTION) {
            return 'function';
        }

        return self::_neighbour($tokens, $i, 1) === '(' && $previousId !== T_NEW ? 'function' : null;
    }

    /**
     * Returns the nearest token before or after a position that is not whitespace or a comment.
     *
     * @param array<int, array{0: int, 1: string, 2: int}|string> $tokens The tokens.
     * @param int $i The position.
     * @param int $step -1 to look back, 1 to look ahead.
     * @return array{0: int, 1: string, 2: int}|string|null
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private static function _neighbour(array $tokens, int $i, int $step): array|string|null
    {
        for ($at = $i + $step; isset($tokens[$at]); $at += $step) {
            $token = $tokens[$at];

            if (!is_array($token) || !in_array($token[0], self::SKIPPED_TOKENS, true)) {
                return $token;
            }
        }

        return null;
    }

    /**
     * Splits Twig code into pieces of text: tags, comments and everything else.
     *
     * A tag or comment with no end runs to the end of the code.
     *
     * @param string $code The code.
     * @return array<int, array{0: ?string, 1: string}>|null Null when the pattern fails.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private static function _twigPieces(string $code): ?array
    {
        if (preg_match_all('/\{#.*?(?:#\}|\z)|\{%.*?(?:%\}|\z)/s', $code, $matches, PREG_OFFSET_CAPTURE) === false) {
            return null;
        }

        $pieces = [];
        $at = 0;

        foreach ($matches[0] as [$text, $offset]) {
            if ($offset > $at) {
                $pieces[] = [null, substr($code, $at, $offset - $at)];
            }

            $pieces[] = [str_starts_with($text, '{#') ? 'comment' : 'tag', $text];
            $at = $offset + strlen($text);
        }

        if ($at < strlen($code)) {
            $pieces[] = [null, substr($code, $at)];
        }

        return $pieces;
    }

    /**
     * Turns pieces of text into lines of HTML, breaking at each line break.
     *
     * @param array<int, array{0: ?string, 1: string}> $pieces The pieces, each with its kind or null.
     * @return string[]
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private static function _toLines(array $pieces): array
    {
        $lines = [''];

        foreach ($pieces as [$kind, $text]) {
            foreach (explode("\n", $text) as $n => $segment) {
                if ($n > 0) {
                    $lines[] = '';
                }

                if ($segment === '') {
                    continue;
                }

                $escaped = self::_escape($segment);
                $lines[array_key_last($lines)] .= $kind === null ? $escaped : '<span class="hc-hl-' . $kind . '">' . $escaped . '</span>';
            }
        }

        return $lines;
    }

    /**
     * Escapes text for HTML, replacing invalid UTF-8.
     *
     * @param string $text The text.
     * @return string
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private static function _escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
