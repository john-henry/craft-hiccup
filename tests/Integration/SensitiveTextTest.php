<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

use johnhenry\hiccup\helpers\SensitiveText;

// Stored text is cut when it is captured: the message at 2000 characters, a
// previous exception's message at 500, a job description or console argument
// at 200. A cut that falls after the `@` leaves the start of an address with
// no domain ending, which the full-address pattern no longer matches.

it('blanks whole addresses and URLs', function(string $text, string $expected) {
    expect(SensitiveText::blank($text))->toBe($expected);
})->with([
    'an address' => ['Mail to siobhan@example.test failed', 'Mail to [email] failed'],
    'a URL with credentials' => ['Could not reach mysql://user:pw@db.internal/craft', 'Could not reach [url]'],
    'an address in JSON' => ['{"email":"siobhan@example.test"}', '{"email":"[email]"}'],
]);

it('blanks an address cut off after its @ at the end of the text or before an ellipsis', function(string $text, string $expected) {
    expect(SensitiveText::blankEmails($text))->toBe($expected)
        ->and(SensitiveText::blank($text))->toBe($expected);
})->with([
    'part of the domain at the end' => ['Order failed, write to siobhan.cutmarker@examp', 'Order failed, write to [email]'],
    'nothing after the @' => ['Order failed, write to siobhan.cutmarker@', 'Order failed, write to [email]'],
    'a one-letter ending' => ['write to siobhan@example.t', 'write to [email]'],
    'before an ellipsis' => ['{"email":"siobhan@exa…', '{"email":"[email]…'],
    'a trailing line break' => ["write to siobhan@exam\n", "write to [email]\n"],
]);

it('leaves alone what only looks like a cut address', function(string $text) {
    expect(SensitiveText::blank($text))->toBe($text);
})->with([
    'an anonymous class at the end' => ['Unhandled RuntimeException@anonymous'],
    'an anonymous class before an ellipsis' => ['Unhandled class@anonymous…'],
    'no @ at all' => ['The shelf collapsed'],
    'a host with no ending in the middle' => ['Could not reach git@github now'],
    'an alias' => ['Alias not found: @webroot'],
]);

it('keeps web addresses and masks the credentials in them', function(string $text, string $expected) {
    expect(SensitiveText::maskUrls($text))->toBe($expected);
})->with([
    'a plain page' => ['Stopped retrying URL `https://example.org/blog/post-1?page=2` after', 'Stopped retrying URL `https://example.org/blog/post-1?page=2` after'],
    'a plain email cut short' => ['https://example.org/x?to=jane@exa', 'https://example.org/x?to=[email]'],
    'a handle in the path' => ['https://example.org/@jane/post.html', 'https://example.org/@jane/post.html'],
    'a package version' => ['https://example.org/vue@3.5.0/vue.js', 'https://example.org/vue@3.5.0/vue.js'],
    'an email beside an address' => ['jane@example.com at https://example.org/a', '[email] at https://example.org/a'],
    'a long slug' => ['https://example.org/blog/how-to-fix-a-craft-cms-5-plugin-in-2026', 'https://example.org/blog/how-to-fix-a-craft-cms-5-plugin-in-2026'],
    'a host with a port' => ['Failed to connect to http://localhost:9200/_search', 'Failed to connect to http://localhost:9200/_search'],
    'a token in the query' => ['https://example.org/x?token=abc123', 'https://example.org/x?token=%5Bmasked%5D'],
    'a user name and password' => ['https://user:pw@example.org/x failed', '[url] failed'],
    'a user name alone' => ['https://secretkey@example.org/1 failed', '[url] failed'],
    'a DSN' => ['Could not reach mysql://user:pw@db.internal/craft', 'Could not reach [url]'],
    'a Slack webhook' => ['https://hooks.slack.com/services/T000/B000/abcdABCDabcdABCDabcdABCD', 'https://hooks.slack.com/services/T000/B000/[masked]'],
    'a Telegram bot token' => ['https://api.telegram.org/bot123456:ABC-DEF1234ghIkl-zyx57/sendMessage', 'https://api.telegram.org/[masked]/sendMessage'],
    'an address in the query' => ['https://example.org/x?to=siobhan@example.test', 'https://example.org/x?to=[email]'],
    'an encoded address' => ['https://example.org/x?to=siobhan%40example.test&a=1', 'https://example.org/x?to=[email]&a=1'],
    'an address beside a URL' => ['siobhan@example.test at https://example.org/x', '[email] at https://example.org/x'],
]);
