<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

namespace johnhenry\hiccup\issues;

use Craft;
use craft\helpers\Html;
use craft\markdown\GithubMarkdown;

/**
 * Renders an issue body for the create issue preview, from Craft's GitHub-flavoured Markdown parser.
 *
 * The preview is built from text anyone with the create-issues permission
 * can type, so nothing in it may run or load. Raw HTML, block or inline, is
 * shown as escaped text. An image is shown as its alt text and address and
 * never fetched. A link keeps its address only when it is `http`, `https`
 * or `mailto`, and opens in a new tab with no opener or referrer. HTML
 * entities are kept, since one cannot form a tag. Single line breaks
 * become `<br>`, as GitHub shows them in an issue.
 *
 * @author John Henry Donovan
 * @since 1.0.0
 */
class PreviewMarkdown extends GithubMarkdown
{
    // =========================================================================
    // Const Properties
    // =========================================================================

    /**
     * @var string[] The URL schemes a preview link may have.
     */
    public const LINK_SCHEMES = ['http', 'https', 'mailto'];

    /**
     * @var string The pattern a code block's language must match to be kept.
     */
    private const LANGUAGE_PATTERN = '/^[A-Za-z0-9_+.#-]{1,30}$/';

    // =========================================================================
    // Public Properties
    // =========================================================================

    /**
     * @inheritdoc
     */
    public $html5 = true;

    /**
     * @inheritdoc
     */
    public $enableNewlines = true;

    // =========================================================================
    // Public Methods
    // =========================================================================

    /**
     * Returns whether an address may be a preview link's target.
     *
     * @param string $url The address.
     * @return bool
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public static function isSafeUrl(string $url): bool
    {
        $scheme = parse_url(trim($url), PHP_URL_SCHEME);

        return is_string($scheme) && in_array(strtolower($scheme), self::LINK_SCHEMES, true);
    }

    // =========================================================================
    // Protected Methods
    // =========================================================================

    /**
     * Shows a raw HTML block as escaped text.
     *
     * @param array<string, mixed> $block The block.
     * @return string
     * @author John Henry Donovan
     * @since 1.0.0
     */
    protected function renderHtml($block): string
    {
        return '<p>' . nl2br(Html::encode((string)$block['content']), false) . "</p>\n";
    }

    /**
     * Renders a code block, keeping its language only when it is a plain name.
     *
     * The language is the text after the opening fence. The parser puts it in
     * the `class` attribute as written, so one that is not a plain name is
     * dropped.
     *
     * @param array<string, mixed> $block The block.
     * @return string
     * @author John Henry Donovan
     * @since 1.0.0
     */
    protected function renderCode($block): string
    {
        $language = isset($block['language']) ? (string)$block['language'] : '';
        $class = preg_match(self::LANGUAGE_PATTERN, $language) === 1 ? ' class="language-' . $language . '"' : '';

        return "<pre><code$class>" . htmlspecialchars($block['content'] . "\n", ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8') . "</code></pre>\n";
    }

    /**
     * Shows inline HTML as escaped text, and keeps an HTML entity.
     *
     * @param array<int, mixed> $block The block.
     * @return string
     * @author John Henry Donovan
     * @since 1.0.0
     */
    protected function renderInlineHtml($block): string
    {
        $html = (string)$block[1];

        return preg_match('/^&#?[A-Za-z0-9]+;$/', $html) === 1 ? $html : Html::encode($html);
    }

    /**
     * Shows an image as its alt text and address, without loading it.
     *
     * @param array<string, mixed> $block The block.
     * @return string
     * @author John Henry Donovan
     * @since 1.0.0
     */
    protected function renderImage($block): string
    {
        if (isset($block['refkey'])) {
            $reference = $this->lookupReference($block['refkey']);

            if ($reference === false) {
                return Html::encode((string)$block['orig']);
            }

            $block = array_merge($block, $reference);
        }

        return Html::tag('span', Html::encode(Craft::t('hiccup', 'Image: {text} ({url})', [
            'text' => (string)$block['text'],
            'url' => (string)$block['url'],
        ])), ['class' => 'hc-issue-preview-image']);
    }

    /**
     * Renders a link that opens in a new tab, or just its text when its address is not a safe one.
     *
     * @param array<string, mixed> $block The block.
     * @return string
     * @author John Henry Donovan
     * @since 1.0.0
     */
    protected function renderLink($block): string
    {
        if (isset($block['refkey'])) {
            $reference = $this->lookupReference($block['refkey']);

            if ($reference === false) {
                return Html::encode((string)$block['orig']);
            }

            $block = array_merge($block, $reference);
        }

        $text = $this->renderAbsy($block['text']);
        $url = (string)$block['url'];

        if (!self::isSafeUrl($url)) {
            return $text;
        }

        return $this->_anchor($url, $text, empty($block['title']) ? null : (string)$block['title']);
    }

    /**
     * Renders a bare web address as a link that opens in a new tab, or as text when it is not a safe one.
     *
     * @param array<int, mixed> $block The block.
     * @return string
     * @author John Henry Donovan
     * @since 1.0.0
     */
    protected function renderAutoUrl($block): string
    {
        return $this->renderUrl($block);
    }

    /**
     * Renders an address in angle brackets as a link that opens in a new tab, or as text when it is not a safe one.
     *
     * @param array<int, mixed> $block The block.
     * @return string
     * @author John Henry Donovan
     * @since 1.0.0
     */
    protected function renderUrl($block): string
    {
        $url = (string)$block[1];

        return self::isSafeUrl($url) ? $this->_anchor($url, Html::encode($url)) : Html::encode($url);
    }

    /**
     * Renders an email address in angle brackets as a mailto link.
     *
     * @param array<int, mixed> $block The block.
     * @return string
     * @author John Henry Donovan
     * @since 1.0.0
     */
    protected function renderEmail($block): string
    {
        return $this->_anchor('mailto:' . (string)$block[1], Html::encode((string)$block[1]));
    }

    // =========================================================================
    // Private Methods
    // =========================================================================

    /**
     * Returns a link that opens in a new tab with no opener or referrer.
     *
     * @param string $url The address, not yet encoded.
     * @param string $html The link's content, already HTML.
     * @param string|null $title The link's title, not yet encoded.
     * @return string
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _anchor(string $url, string $html, ?string $title = null): string
    {
        return Html::tag('a', $html, [
            'href' => $url,
            'title' => $title,
            'target' => '_blank',
            'rel' => 'noopener noreferrer',
        ]);
    }
}
