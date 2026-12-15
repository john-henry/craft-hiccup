<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

namespace johnhenry\hiccup\issues;

use Craft;

/**
 * The title, Markdown body and labels of an issue about to be created.
 *
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */
final class IssueDraft
{
    // =========================================================================
    // Const Properties
    // =========================================================================

    /**
     * @var int The longest title, in characters.
     */
    public const MAX_TITLE_LENGTH = 256;

    /**
     * @var int The longest body GitHub accepts, in characters.
     */
    public const GITHUB_MAX_BODY_LENGTH = 65536;

    /**
     * @var int The longest body a person can send, in characters: GitHub's limit less room for the marker line Hiccup adds.
     */
    public const MAX_BODY_LENGTH = self::GITHUB_MAX_BODY_LENGTH - 100;

    /**
     * @var string The note that ends a body cut to fit.
     */
    public const CUT_NOTE = '_The rest was cut to keep the issue under GitHub’s size limit._';

    /**
     * @var int The most labels.
     */
    public const MAX_LABELS = 10;

    /**
     * @var int The longest label, in characters.
     */
    public const MAX_LABEL_LENGTH = 50;

    // =========================================================================
    // Public Methods
    // =========================================================================

    /**
     * Creates a draft.
     *
     * @param string $title The issue title.
     * @param string $body The issue body, in Markdown.
     * @param string[] $labels The label names.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function __construct(
        public readonly string $title,
        public readonly string $body,
        public readonly array $labels,
    ) {
    }

    /**
     * Builds a draft from posted values, the same way for a preview and a create.
     *
     * The title is trimmed, the body's line endings become `\n`, and the
     * labels are read with [[labelsFromPost()]]. A value that is not a string
     * counts as empty.
     *
     * @param mixed $title The posted title.
     * @param mixed $body The posted body.
     * @param mixed $labels The posted labels.
     * @return self
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public static function fromPost(mixed $title, mixed $body, mixed $labels): self
    {
        return new self(
            trim(is_string($title) ? $title : ''),
            str_replace(["\r\n", "\r"], "\n", is_string($body) ? $body : ''),
            self::labelsFromPost($labels),
        );
    }

    /**
     * Cuts a Markdown body to a length, at a line end, and says so at its end.
     *
     * A code fence left open by the cut is closed first, so the note and
     * anything after it render as text, not code.
     *
     * @param string $body The body.
     * @param int $max The most characters to keep, note included.
     * @return string The body as it was when it fits.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public static function fitBody(string $body, int $max = self::MAX_BODY_LENGTH): string
    {
        if (mb_strlen($body) <= $max) {
            return $body;
        }

        // Room for the note, and for a closing fence as long as the longest run of backticks.
        $room = mb_strlen(self::CUT_NOTE) + 4 + self::_longestFence($body) + 2;
        $cut = mb_substr($body, 0, max(0, $max - $room));
        $lineEnd = mb_strrpos($cut, "\n");

        if ($lineEnd !== false) {
            $cut = mb_substr($cut, 0, $lineEnd);
        }

        $open = self::_openFence($cut);

        return rtrim($cut, "\n") . ($open === null ? '' : "\n" . $open) . "\n\n" . self::CUT_NOTE;
    }

    /**
     * Splits a comma separated list into label names, dropping blanks and repeats.
     *
     * @param string $list The list.
     * @return string[]
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public static function parseLabels(string $list): array
    {
        $labels = [];

        foreach (explode(',', $list) as $label) {
            $label = trim($label);

            if ($label !== '' && !in_array($label, $labels, true)) {
                $labels[] = $label;
            }
        }

        return $labels;
    }

    /**
     * Turns posted labels into label names, dropping blanks and repeats.
     *
     * A string is a comma separated list. An array holds one label per item,
     * and only its string items count, so a boolean or a nested array adds
     * nothing. An item with a comma in it is split like the string form, since
     * the setting is stored as a comma separated list and the chip fields use
     * the comma to end a label.
     *
     * @param mixed $posted The posted value.
     * @return string[]
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public static function labelsFromPost(mixed $posted): array
    {
        if (is_string($posted)) {
            return self::parseLabels($posted);
        }

        if (!is_array($posted)) {
            return [];
        }

        return self::parseLabels(implode(',', array_filter($posted, 'is_string')));
    }

    /**
     * Returns why the draft cannot be sent, or null when it can.
     *
     * @return string|null A message for the control panel.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function validate(): ?string
    {
        if (trim($this->title) === '') {
            return Craft::t('hiccup', 'The issue needs a title.');
        }

        if (mb_strlen($this->title) > self::MAX_TITLE_LENGTH) {
            return Craft::t('hiccup', 'The title can be at most {max} characters.', ['max' => self::MAX_TITLE_LENGTH]);
        }

        if (mb_strlen($this->body) > self::MAX_BODY_LENGTH) {
            return Craft::t('hiccup', 'The body can be at most {max} characters.', ['max' => self::MAX_BODY_LENGTH]);
        }

        if (count($this->labels) > self::MAX_LABELS) {
            return Craft::t('hiccup', 'An issue can have at most {max} labels.', ['max' => self::MAX_LABELS]);
        }

        foreach ($this->labels as $label) {
            if (trim($label) === '' || mb_strlen($label) > self::MAX_LABEL_LENGTH) {
                return Craft::t('hiccup', 'Each label must be 1 to {max} characters.', ['max' => self::MAX_LABEL_LENGTH]);
            }
        }

        return null;
    }

    // =========================================================================
    // Private Methods
    // =========================================================================

    /**
     * Returns the length of the longest backtick fence line in Markdown.
     *
     * @param string $markdown The Markdown.
     * @return int
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private static function _longestFence(string $markdown): int
    {
        preg_match_all('/^ {0,3}(`{3,})/m', $markdown, $matches);

        return $matches[1] === [] ? 3 : max(array_map('strlen', $matches[1]));
    }

    /**
     * Returns the fence that closes a code block left open at the end of Markdown, or null when none is open.
     *
     * A block opens on a line starting with three or more backticks and
     * closes on a line of at least as many backticks and nothing else.
     *
     * @param string $markdown The Markdown.
     * @return string|null
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private static function _openFence(string $markdown): ?string
    {
        $open = null;

        foreach (explode("\n", $markdown) as $line) {
            if ($open === null) {
                if (preg_match('/^ {0,3}(`{3,})[^`]*$/', $line, $match) === 1) {
                    $open = $match[1];
                }

                continue;
            }

            if (preg_match('/^ {0,3}(`{3,})\s*$/', $line, $match) === 1 && strlen($match[1]) >= strlen($open)) {
                $open = null;
            }
        }

        return $open;
    }
}
