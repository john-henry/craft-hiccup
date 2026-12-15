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
