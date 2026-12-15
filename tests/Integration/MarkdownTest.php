<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

use johnhenry\hiccup\helpers\Markdown;

// Stored text reaches GitHub and chat tools through these helpers, so a
// backtick in it must not close the code span or fence early, or the rest
// would render as Markdown and an @name would notify someone.

it('wraps a value in a code span longer than any backtick run inside it', function(string $value, string $expected) {
    expect(Markdown::inlineCode($value))->toBe($expected);
})->with([
    'plain' => ['@octocat', '`@octocat`'],
    'one backtick' => ['a`b @team', '``a`b @team``'],
    'leading backtick' => ['`@team', '`` `@team ``'],
    'run of two' => ['x``y', '```x``y```'],
    'newline' => ["# Heading\n@team", '`# Heading @team`'],
]);

it('fences text with more backticks than any run inside it', function() {
    expect(Markdown::fence("# Heading\n@team"))->toBe("```\n# Heading\n@team\n```")
        ->and(Markdown::fence("```\n@team", 'php'))->toBe("````php\n```\n@team\n````")
        ->and(Markdown::fence('`````'))->toStartWith("``````\n")->toEndWith("\n``````");
});
