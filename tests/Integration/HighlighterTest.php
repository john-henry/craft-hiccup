<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

use johnhenry\hiccup\helpers\CodeHighlighter;

// The highlighted lines go into the page as HTML, so every test also checks
// that the text read back out of the markup is the text that went in.

/**
 * Returns the text a highlighted line shows.
 *
 * @param string $html The line's HTML.
 * @return string
 */
function highlighterTestText(string $html): string
{
    return html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

/**
 * Returns the text of every span of one kind across highlighted lines.
 *
 * @param array<int, string> $lines The highlighted lines.
 * @param string $kind The kind, such as `keyword`.
 * @return string[]
 */
function highlighterTestSpans(array $lines, string $kind): array
{
    preg_match_all('#<span class="hc-hl-' . $kind . '">(.*?)</span>#s', implode("\n", $lines), $matches);

    return array_map(fn(string $text) => html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8'), $matches[1]);
}

it('wraps PHP keywords, strings, variables, comments and function names in spans', function() {
    $lines = [
        20 => '    // Load the shelf',
        21 => '    public function collapse(string $name): void',
        22 => '    {',
        23 => '        $label = sprintf(\'Shelf %s\', $name);',
        24 => '        throw new RuntimeException("Shelf $label fell");',
        25 => '    }',
    ];

    $html = CodeHighlighter::lines($lines, 'src/Shelf.php');

    expect(array_keys($html))->toBe([20, 21, 22, 23, 24, 25])
        ->and(array_map('highlighterTestText', $html))->toBe($lines)
        ->and(highlighterTestSpans($html, 'comment'))->toBe(['// Load the shelf'])
        ->and(highlighterTestSpans($html, 'keyword'))->toBe(['public', 'function', 'string', 'void', 'throw', 'new'])
        ->and(highlighterTestSpans($html, 'function'))->toBe(['collapse', 'sprintf'])
        ->and(highlighterTestSpans($html, 'variable'))->toBe(['$name', '$label', '$name', '$label'])
        ->and(highlighterTestSpans($html, 'string'))->toBe(["'Shelf %s'", '"', 'Shelf ', ' fell', '"']);
});

it('escapes every character of PHP code, in and out of spans', function() {
    $lines = [
        3 => '$html = \'<script>alert("x")</script>\'; // <b>&amp;</b>',
        4 => 'if ($a < $b && $c > 1) { echo "<img src=x onerror=alert(1)>"; }',
    ];

    $html = CodeHighlighter::lines($lines, 'src/View.php');

    expect(implode('', $html))->not->toContain('<script')
        ->and(implode('', $html))->not->toContain('<img')
        ->and(implode('', $html))->not->toContain('<b>')
        ->and(implode('', $html))->toContain('&lt;script&gt;')
        ->and(implode('', $html))->toContain('&amp;amp;')
        ->and(array_map('highlighterTestText', $html))->toBe($lines)
        ->and(preg_replace('#</?span(?: class="hc-hl-[a-z]+")?>#', '', implode('', $html)))->not->toMatch('/[<>]/');
});

it('starts the file in HTML mode only from its first line', function() {
    $first = CodeHighlighter::lines([1 => '<?php', 2 => '', 3 => 'namespace App;'], 'src/App.php');
    $later = CodeHighlighter::lines([10 => 'return $this;'], 'src/App.php');

    expect(highlighterTestSpans($first, 'keyword'))->toBe(['<?php', 'namespace'])
        ->and(array_map('highlighterTestText', $first))->toBe([1 => '<?php', 2 => '', 3 => 'namespace App;'])
        ->and(highlighterTestSpans($later, 'keyword'))->toBe(['return'])
        ->and(highlighterTestSpans($later, 'variable'))->toBe(['$this']);
});

it('reads lines that open inside a docblock as a comment up to its end', function() {
    $lines = [
        40 => '     * @param string $name The name.',
        41 => '     */',
        42 => '    public function load(string $name): void',
    ];

    $html = CodeHighlighter::lines($lines, 'src/Shelf.php');

    expect(highlighterTestSpans($html, 'comment'))->toBe(['     * @param string $name The name.', '     */'])
        ->and(highlighterTestSpans($html, 'function'))->toBe(['load'])
        ->and(array_map('highlighterTestText', $html))->toBe($lines);
});

it('wraps Twig tags and comments in spans, and nothing else', function() {
    $lines = [
        5 => '{# The card #}',
        6 => '{% if entry.title %}<h2 class="card">{{ entry.title }}</h2>{% endif %}',
        7 => '{#- open',
        8 => '   still a comment -#}',
    ];

    $html = CodeHighlighter::lines($lines, 'templates:_components/card');

    expect(highlighterTestSpans($html, 'comment'))->toBe(['{# The card #}', '{#- open', '   still a comment -#}'])
        ->and(highlighterTestSpans($html, 'tag'))->toBe(['{% if entry.title %}', '{% endif %}'])
        ->and(implode('', $html))->toContain('&lt;h2 class=&quot;card&quot;&gt;{{ entry.title }}&lt;/h2&gt;')
        ->and(array_map('highlighterTestText', $html))->toBe($lines);
});

it('highlights a .twig file by its extension', function() {
    expect(highlighterTestSpans(CodeHighlighter::lines([1 => '{% set a = 1 %}'], 'templates/_card.twig'), 'tag'))->toBe(['{% set a = 1 %}']);
});

it('never highlights a file that is not PHP or Twig, and still escapes it', function(string $file) {
    $lines = [1 => '<?php $a = "x"; // {% if %} {# c #}', 2 => 'function go() { return 1; }'];

    $html = CodeHighlighter::lines($lines, $file);

    expect(implode('', $html))->not->toContain('<span')
        ->and($html[1])->toBe('&lt;?php $a = &quot;x&quot;; // {% if %} {# c #}')
        ->and(array_map('highlighterTestText', $html))->toBe($lines);
})->with([
    'JavaScript' => ['web/app.js'],
    'a PHP-looking name with another extension' => ['src/Shelf.php.bak'],
    'no extension' => ['bin/console'],
    'an empty file name' => [''],
]);

it('handles a 2,000-character line without errors', function(string $file) {
    $long = '$a = \'' . str_repeat('x', 1992) . '\';';
    $lines = [7 => $long, 8 => '$b = 1;'];

    $html = CodeHighlighter::lines($lines, $file);

    expect(mb_strlen($long))->toBeGreaterThanOrEqual(2000)
        ->and(array_map('highlighterTestText', $html))->toBe($lines);
})->with([
    'PHP' => ['src/Long.php'],
    'Twig' => ['templates:_long'],
]);

it('handles a broken partial token without errors, keeping every character', function(string $file, array $lines) {
    $html = CodeHighlighter::lines($lines, $file);

    expect(array_map('highlighterTestText', $html))->toBe($lines)
        ->and(array_keys($html))->toBe(array_keys($lines));
})->with([
    'an unterminated string cut at the line limit' => ['src/A.php', [3 => '$a = \'abcdef', 4 => '$b = 2;']],
    'an unterminated comment' => ['src/A.php', [3 => '/* opens here', 4 => '$b = 2;']],
    'a heredoc with no end' => ['src/A.php', [3 => '$a = <<<EOT', 4 => 'text']],
    'a lone quote' => ['src/A.php', [3 => '"', 4 => '$b']],
    'a close tag and HTML' => ['src/A.php', [3 => '?>', 4 => '<div><?= $a ?></div>']],
    'a line break inside a line' => ['src/A.php', [3 => "\$a = 1;\n\$b = 2;", 4 => '$c = 3;']],
    'an unterminated Twig tag' => ['templates:_a', [3 => '{% if a', 4 => '<p>']],
    'a Twig closer with no opener' => ['templates:_a', [3 => 'a %} b #}', 4 => '{{']],
]);

it('keeps tabs, a carriage return left at a line end and a lone carriage return inside a line', function(string $file) {
    $lines = [
        3 => "\tif (\$a) {\t// tabbed",
        4 => "\t\t\$b = 'x';\r",
        5 => "\$c = 1;\r\$d = 2; // one\rtwo",
        6 => "/* a\r",
        7 => " b */ \$e = 3;",
    ];

    $html = CodeHighlighter::lines($lines, $file);

    expect(array_keys($html))->toBe(array_keys($lines))
        ->and(array_map('highlighterTestText', $html))->toBe($lines);
})->with([
    'PHP' => ['src/A.php'],
    'Twig' => ['templates:_a'],
]);

it('closes a terminated heredoc and nowdoc, and reads the code after them as code', function() {
    $lines = [
        10 => '$a = <<<EOT',
        11 => '    Hello $name',
        12 => '    EOT;',
        13 => '$b = <<<\'EOT\'',
        14 => '    raw $x',
        15 => '    EOT;',
        16 => 'return $c;',
    ];

    $html = CodeHighlighter::lines($lines, 'src/A.php');

    expect(array_map('highlighterTestText', $html))->toBe($lines)
        ->and(highlighterTestSpans($html, 'variable'))->toBe(['$a', '$name', '$b', '$c'])
        ->and(highlighterTestSpans($html, 'string'))->toContain('    raw $x')
        ->and(highlighterTestSpans($html, 'keyword'))->toBe(['return']);
});

it('keeps every character when the window opens inside a string or a comment whose lines do not start with a star', function(array $lines) {
    $html = CodeHighlighter::lines($lines, 'src/A.php');

    expect(array_keys($html))->toBe(array_keys($lines))
        ->and(array_map('highlighterTestText', $html))->toBe($lines)
        ->and(preg_replace('#</?span(?: class="hc-hl-[a-z]+")?>#', '', implode('', $html)))->not->toMatch('/[<>]/');
})->with([
    'a single-quoted string' => [[20 => 'still inside <b>the</b> string', 21 => "and it ends here';", 22 => '$b = 2;']],
    'a double-quoted string' => [[20 => 'still "inside" the string', 21 => 'and it ends here";', 22 => '$b = 2;']],
    'a heredoc' => [[20 => '    body of a heredoc with $var', 21 => '    EOT;', 22 => '$b = 2;']],
    'a block comment' => [[20 => '   a comment line with no star', 21 => '   */', 22 => '$b = 2;']],
]);

it('gives back every character of odd input, line for line', function(string $file) {
    $odd = [
        '', ' ', "\t", "\r", "\r\n", '<?php', '?>', '<?= $a ?>', '<?php /*', '*/', '/**', ' * @var', '"', "'", '`', '\\', '{', '}',
        '<<<EOT', 'EOT;', "<<<'EOT'", '#[Attr]', '# hash comment', '// <script>', '/* <b> */', '&amp; &lt; &#039;', '$', '$$a', '${a}',
        '{$a->b["c"]}', '"$a[0] {$b}"', '<div class="x">', '{{ a }}', '{% if %}', '{#', '#}', '{%', '%}', 'ü é 中 😀', "\x0B\x0C",
        str_repeat('x', 500), '?><?php', '<?php ?>', 'namespace A\\B;', 'fn() => 1', 'match ($a) { 1 => 2 }',
    ];

    foreach (array_chunk($odd, 7) as $chunk) {
        foreach ([1, 40] as $start) {
            $lines = array_combine(range($start, $start + count($chunk) - 1), $chunk);
            $html = CodeHighlighter::lines($lines, $file);

            foreach ($lines as $number => $line) {
                expect(html_entity_decode(strip_tags($html[$number]), ENT_QUOTES | ENT_HTML5, 'UTF-8'))->toBe($line);
            }
        }
    }
})->with([
    'PHP' => ['src/Odd.php'],
    'Twig' => ['templates:_odd'],
]);

it('replaces invalid UTF-8 rather than dropping the line', function() {
    $html = CodeHighlighter::lines([3 => "\$a = '\xC3\x28';"], 'src/A.php');

    expect(highlighterTestText($html[3]))->toBe("\$a = '\u{FFFD}(';");
});

it('returns nothing for no lines', function() {
    expect(CodeHighlighter::lines([], 'src/A.php'))->toBe([]);
});

it('names the language it highlights a file as', function(string $file, ?string $expected) {
    expect(CodeHighlighter::language($file))->toBe($expected);
})->with([
    ['src/Shelf.php', 'php'],
    ['src/Shelf.PHP', 'php'],
    ['templates:_layouts/cp', 'twig'],
    ['templates/_card.twig', 'twig'],
    ['web/app.js', null],
    ['templates/_card.html', null],
    ['', null],
]);
