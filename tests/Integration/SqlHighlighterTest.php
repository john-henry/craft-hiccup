<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

use johnhenry\hiccup\helpers\SqlHighlighter;
use johnhenry\hiccupcore\SqlTokens;

// The highlighted SQL goes into the page as raw HTML, so every test also
// checks that the text read back out of the markup is the SQL that went in.

/**
 * Returns the text highlighted SQL shows.
 *
 * @param string $html The highlighted HTML.
 * @return string
 */
function sqlHighlighterTestText(string $html): string
{
    return html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

/**
 * Returns the SQL with each run of whitespace collapsed to one space.
 *
 * @param string $sql The SQL.
 * @return string
 */
function sqlHighlighterTestCollapse(string $sql): string
{
    return trim((string)preg_replace('/\s+/', ' ', $sql));
}

it('shows the same SQL it was given, laid out over lines', function() {
    $sql = "INSERT INTO `widgets` (`userId`, `type`, `sortOrder`) VALUES (1, 'johnhenry\\\\errorinbox\\\\widgets\\\\ErrorInboxWidget', -10), (2, 'x', 3)";
    $html = SqlHighlighter::highlight($sql)['html'];
    $text = sqlHighlighterTestText($html);

    expect(sqlHighlighterTestCollapse($text))->toBe(sqlHighlighterTestCollapse($sql))
        ->and($text)->toContain("\nVALUES (1,")
        ->and($text)->toContain("-10),\n  (2,");
});

// Each line is its own block so a wrapped line can hang; a break left between two blocks would show as an empty line.
it('puts each line in its own span, ending with its line break', function() {
    $html = SqlHighlighter::highlight("INSERT INTO `t` (`a`) VALUES (1), ('x\ny')", SqlTokens::DIALECT_MYSQL)['html'];

    expect(substr_count($html, SqlHighlighter::LINE_OPEN))->toBe(3)
        ->and(substr_count($html, SqlHighlighter::LINE_OPEN))->toBe(substr_count($html, '<span') - substr_count($html, '<span class="hc-hl-'))
        ->and($html)->toStartWith(SqlHighlighter::LINE_OPEN)
        ->and($html)->toEndWith(SqlHighlighter::LINE_CLOSE)
        ->and($html)->toContain("(`a`)\n" . SqlHighlighter::LINE_CLOSE . SqlHighlighter::LINE_OPEN . '<span class="hc-hl-keyword">VALUES</span>')
        ->and($html)->toContain('<span class="hc-hl-number">1</span>),' . "\n" . SqlHighlighter::LINE_CLOSE . SqlHighlighter::LINE_OPEN . '  (')
        ->and($html)->toContain('<span class="hc-hl-string">&#039;x' . "\n" . 'y&#039;</span>')
        ->and($html)->not->toMatch('/<\/span>\s+<span class="hc-sql-line">/');
});

it('never marks a double-quoted word in MySQL, where double quotes hold a string', function() {
    $mysql = SqlHighlighter::highlight('UPDATE `widgets` SET `type`="sortOrder" WHERE sortOrder = 1', SqlTokens::DIALECT_MYSQL, 'sortOrder');
    $postgres = SqlHighlighter::highlight('UPDATE "widgets" SET "sortOrder" = 1', SqlTokens::DIALECT_POSTGRES, 'sortOrder');

    expect(substr_count($mysql['html'], '<mark'))->toBe(1)
        ->and($mysql['html'])->toContain('<span class="hc-hl-string">&quot;sortOrder&quot;</span>')
        ->and($mysql['html'])->toContain('<mark class="hc-sql-mark">sortOrder</mark>')
        ->and(SqlHighlighter::highlight('UPDATE `widgets` SET `type`="sortOrder"', SqlTokens::DIALECT_MYSQL, 'sortOrder')['marked'])->toBeFalse()
        ->and($postgres['marked'])->toBeTrue();
});

it('reads # as a comment in MySQL only', function() {
    expect(SqlHighlighter::highlight("SELECT 1 # note\nFROM `t`", SqlTokens::DIALECT_MYSQL)['html'])->toContain('<span class="hc-hl-comment"># note</span>')
        ->and(SqlHighlighter::highlight('SELECT 1 # note', SqlTokens::DIALECT_POSTGRES)['html'])->not->toContain('hc-hl-comment');
});

it('wraps keywords, strings, numbers and comments in spans', function() {
    $html = SqlHighlighter::highlight("SELECT * FROM `t` WHERE `a` = 'b' AND `n` = 12 -- note")['html'];

    expect($html)->toContain('<span class="hc-hl-keyword">SELECT</span>')
        ->and($html)->toContain('<span class="hc-hl-keyword">WHERE</span>')
        ->and($html)->toContain('<span class="hc-hl-string">&#039;b&#039;</span>')
        ->and($html)->toContain('<span class="hc-hl-number">12</span>')
        ->and($html)->toContain('<span class="hc-hl-comment">-- note</span>');
});

it('escapes markup wherever it turns up in the SQL', function(string $sql, ?string $column) {
    foreach ([SqlTokens::DIALECT_ANY, SqlTokens::DIALECT_MYSQL, SqlTokens::DIALECT_POSTGRES] as $dialect) {
        $html = SqlHighlighter::highlight($sql, $dialect, $column)['html'];

        expect($html)->not->toContain('<script')
            ->and($html)->not->toContain('<img')
            ->and($html)->not->toMatch('/<(?!\/?(?:span|mark)\b)/')
            ->and(sqlHighlighterTestCollapse(sqlHighlighterTestText($html)))->toBe(sqlHighlighterTestCollapse($sql));
    }
})->with([
    'in a string' => ["INSERT INTO `t` (`a`) VALUES ('<script>alert(1)</script>')", null],
    'in a quoted name' => ['SELECT `<img src=x onerror=alert(1)>` FROM `t`', '<img src=x onerror=alert(1)>'],
    'in a double-quoted value' => ['SELECT "<img src=x onerror=alert(1)>" FROM `t`', '<img src=x onerror=alert(1)>'],
    'in a comment' => ['SELECT 1 /* <script>x</script> */', null],
    'in a MySQL # comment' => ['SELECT 1 # <script>x</script>', null],
    'as a bare word' => ['SELECT a<b FROM t', 'b'],
    'in a broken string' => ["SELECT '<script>", null],
]);

it('marks a column the database named, as a name and never as a value', function() {
    $result = SqlHighlighter::highlight("INSERT INTO `widgets` (`sortOrder`, `type`) VALUES (-10, 'sortOrder')", SqlTokens::DIALECT_MYSQL, 'sortOrder');

    expect($result['marked'])->toBeTrue()
        ->and(substr_count($result['html'], '<mark'))->toBe(1)
        ->and($result['html'])->toContain('<mark class="hc-sql-mark">`sortOrder`</mark>')
        ->and($result['html'])->toContain('<span class="hc-hl-string">&#039;sortOrder&#039;</span>');
});

it('marks a column by its own name when the database gives it with its table', function() {
    $result = SqlHighlighter::highlight('UPDATE "widgets" SET "sortOrder" = 1', SqlTokens::DIALECT_POSTGRES, 'widgets.sortOrder');

    expect($result['marked'])->toBeTrue()
        ->and($result['html'])->toContain('<mark class="hc-sql-mark">&quot;sortOrder&quot;</mark>');
});

it('marks a bare column name without regard to case', function() {
    $result = SqlHighlighter::highlight('UPDATE widgets SET SORTORDER = 1', SqlTokens::DIALECT_MYSQL, 'sortOrder');

    expect($result['marked'])->toBeTrue()
        ->and($result['html'])->toContain('<mark class="hc-sql-mark">SORTORDER</mark>');
});

it('marks nothing without a column or when the SQL never names it', function(?string $column) {
    $result = SqlHighlighter::highlight('INSERT INTO `t` (`a`) VALUES (1)', SqlTokens::DIALECT_MYSQL, $column);

    expect($result['marked'])->toBeFalse()
        ->and($result['html'])->not->toContain('<mark');
})->with([
    'no column' => [null],
    'an empty column' => [''],
    'a column the SQL does not name' => ['b'],
]);
