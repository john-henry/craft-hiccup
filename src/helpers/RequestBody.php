<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

namespace johnhenry\hiccup\helpers;

use johnhenry\hiccupcore\PersonalData;
use johnhenry\hiccupcore\Redactor;

/**
 * Formats a stored request body for the error page: plain text to copy, and highlighted HTML to show.
 *
 * Parsed form fields, a JSON body and a form-encoded body are shown as the
 * same structure: pretty-printed with two-space indentation, keys, strings,
 * numbers, booleans and null each in their own span. Masked values, for
 * credentials or personal information, are shown unquoted and muted, so they do not read as the value that was sent,
 * and so is a withheld body. Any other text is shown as it is. Every
 * piece of stored text is escaped before it goes into the HTML.
 *
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */
class RequestBody
{
    // =========================================================================
    // Const Properties
    // =========================================================================

    /**
     * @var int JSON flags for display: slashes and Unicode left as they are, invalid UTF-8 replaced.
     */
    private const JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;

    // =========================================================================
    // Public Methods
    // =========================================================================

    /**
     * Returns the body as text to copy and as highlighted HTML.
     *
     * @param mixed $body The stored body: parsed fields, raw text, or null.
     * @param bool $withheld Whether the body was withheld, so the text is a placeholder.
     * @return array{text: string|null, html: string|null} Both null when there is no body.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public static function format(mixed $body, bool $withheld): array
    {
        if ($body === null || $body === '' || $body === []) {
            return ['text' => null, 'html' => null];
        }

        if (!is_array($body) && !is_scalar($body)) {
            return ['text' => null, 'html' => null];
        }

        if (is_scalar($body) && !is_string($body)) {
            $body = (string)$body;
        }

        if ($withheld && is_string($body)) {
            return ['text' => $body, 'html' => self::_span('muted', $body)];
        }

        $structure = is_array($body) ? $body : self::parse($body);

        if ($structure === null) {
            return ['text' => $body, 'html' => self::_escape((string)$body)];
        }

        return [
            'text' => (string)json_encode($structure, JSON_PRETTY_PRINT | self::JSON_FLAGS),
            'html' => self::_render($structure, ''),
        ];
    }

    /**
     * Reads a raw body as a JSON object or array, or as form-encoded fields.
     *
     * @param string $body The raw body.
     * @return array<int|string, mixed>|null The structure, or null when the body is neither.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public static function parse(string $body): ?array
    {
        $trimmed = trim($body);

        if ($trimmed !== '' && ($trimmed[0] === '{' || $trimmed[0] === '[')) {
            $decoded = json_decode($trimmed, true);

            if (is_array($decoded)) {
                return $decoded;
            }
        }

        if (preg_match('/^[^=&\s]+=[^&\s]*(?:&[^=&\s]+=[^&\s]*)*$/', $trimmed) !== 1) {
            return null;
        }

        $fields = [];

        foreach (explode('&', $trimmed) as $pair) {
            [$name, $value] = explode('=', $pair, 2);
            $name = urldecode($name);
            $value = urldecode($value);

            if (!array_key_exists($name, $fields)) {
                $fields[$name] = $value;

                continue;
            }

            $fields[$name] = [...(array)$fields[$name], $value];
        }

        return $fields;
    }

    // =========================================================================
    // Private Methods
    // =========================================================================

    /**
     * Renders a value as highlighted, indented HTML.
     *
     * @param mixed $value The value.
     * @param string $indent The indentation of the line the value starts on.
     * @return string
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private static function _render(mixed $value, string $indent): string
    {
        if (is_array($value)) {
            return self::_renderArray($value, $indent);
        }

        return match (true) {
            $value === null => self::_span('null', 'null'),
            is_bool($value) => self::_span('bool', $value ? 'true' : 'false'),
            is_int($value), is_float($value) => self::_span('number', (string)json_encode($value, self::JSON_FLAGS)),
            $value === Redactor::MASK, $value === PersonalData::VALUE => self::_span('muted', $value),
            default => self::_span('string', (string)json_encode((string)$value, self::JSON_FLAGS)),
        };
    }

    /**
     * Renders an array as an indented object or list.
     *
     * @param array<int|string, mixed> $value The array.
     * @param string $indent The indentation of the line it starts on.
     * @return string
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private static function _renderArray(array $value, string $indent): string
    {
        $isList = array_is_list($value);
        [$open, $close] = $isList ? ['[', ']'] : ['{', '}'];

        if ($value === []) {
            return $open . $close;
        }

        $inner = $indent . '  ';
        $lines = [];

        foreach ($value as $key => $item) {
            $prefix = $isList ? '' : self::_span('key', (string)json_encode((string)$key, self::JSON_FLAGS)) . ': ';
            $lines[] = $inner . $prefix . self::_render($item, $inner);
        }

        return $open . "\n" . implode(",\n", $lines) . "\n" . $indent . $close;
    }

    /**
     * Returns escaped text in a highlighting span.
     *
     * @param string $kind The kind: key, string, number, bool, null or muted.
     * @param string $text The text.
     * @return string
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private static function _span(string $kind, string $text): string
    {
        return '<span class="hc-code-' . $kind . '">' . self::_escape($text) . '</span>';
    }

    /**
     * Escapes text for HTML element content.
     *
     * Quotes are left as they are: the output is only ever element content,
     * never an attribute value.
     *
     * @param string $text The text.
     * @return string
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private static function _escape(string $text): string
    {
        return htmlspecialchars($text, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
