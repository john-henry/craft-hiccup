<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

use johnhenry\hiccup\helpers\ErrorHeading;

// The heading is shared by the error page, the inbox and the alert email, so
// every branch of the rule is pinned here rather than through one screen.

it('heads an error with its message when the message has words in it', function(string $class, string $message, string $expected) {
    expect(ErrorHeading::errorHeading(['class' => $class, 'message' => $message]))->toBe($expected);
})->with([
    'plain' => ['App\\ShelfException', 'The shelf collapsed', 'The shelf collapsed'],
    'surrounding whitespace' => ['App\\ShelfException', "  The shelf collapsed \n", 'The shelf collapsed'],
    'exactly the limit' => ['App\\ShelfException', str_repeat('a', 120), str_repeat('a', 120)],
    'the first of several lines' => ['App\\ShelfException', "Could not connect\nRetried 3 times", 'Could not connect'],
    'a database message, by what the database said' => [
        'yii\\db\\Exception',
        "SQLSTATE[22003]: Numeric value out of range: 1264 Out of range value for column 'sortOrder' at row 1\nThe SQL being executed was: INSERT INTO `widgets`",
        "Out of range value for column 'sortOrder' at row 1",
    ],
    'a log error with a message' => ['log:payments', 'Card declined', 'Card declined'],
]);

it('cuts a message longer than the limit at a word boundary', function(string $message, string $expected) {
    $heading = ErrorHeading::errorHeading(['class' => 'App\\ShelfException', 'message' => $message]);

    expect($heading)->toBe($expected)
        ->and(mb_strlen($heading))->toBeLessThanOrEqual(ErrorHeading::MAX_LENGTH);
})->with([
    'words' => [str_repeat('shelf ', 25), rtrim(str_repeat('shelf ', 20)) . '…'],
    'a space right at the cut' => [str_repeat('a', 119) . ' tail', str_repeat('a', 119) . '…'],
    'no space to cut at' => [str_repeat('a', 121), str_repeat('a', 119) . '…'],
    'one past the limit' => [str_repeat('a', 116) . ' word', str_repeat('a', 116) . '…'],
]);

it('heads an error with its class in words when the message is not a usable heading', function(string $message) {
    expect(ErrorHeading::errorHeading(['class' => 'GuzzleHttp\\Exception\\ConnectException', 'message' => $message]))->toBe('Connect exception');
})->with([
    'empty' => [''],
    'only whitespace' => ["  \n "],
    'an empty first line' => ["\nCould not connect"],
    'the class again' => ['GuzzleHttp\\Exception\\ConnectException'],
    'only a number' => ['500'],
    'only punctuation' => ['--- : ---'],
    'only a server path' => ['/var/www/html/templates/_shop/index.twig'],
    'only a relative path' => ['modules/library/Shelf.php'],
    'only a Windows path' => ['C:\\inetpub\\wwwroot\\craft\\config\\general.php'],
    'only a web address' => ['https://api.example.com/v1/items?page=2'],
    'a path, then more lines' => ["/var/www/html/storage/runtime/x.lock\nCould not be opened"],
    'a SELECT' => ['SELECT * FROM `entries` WHERE `id` = 5'],
    'an INSERT' => ['INSERT INTO `widgets` (`sortOrder`) VALUES (99999)'],
    'an UPDATE' => ['UPDATE `users` SET `lastLoginDate` = NOW()'],
    'a DELETE' => ['DELETE FROM `sessions` WHERE 1'],
    'a REPLACE' => ['REPLACE INTO `cache` VALUES (1)'],
    'a CREATE' => ['CREATE TABLE `x` (`id` int)'],
    'an ALTER' => ['ALTER TABLE `x` ADD `y` int'],
    'a DROP' => ['DROP TABLE `x`'],
]);

it('keeps a message that names a path or opens with an SQL word in a sentence', function(string $message) {
    expect(ErrorHeading::errorHeading(['class' => 'App\\ShelfException', 'message' => $message]))->toBe($message);
})->with([
    'a path inside a sentence' => ['Unable to open /var/www/html/storage/runtime/x.lock'],
    'a sentence starting Update' => ['Update failed for entry 5'],
    'a sentence starting Select' => ['Select a site first'],
    'a capital word that only starts with a verb' => ['SELECTION is empty'],
]);

// A heading that leaves the site is blanked before it is cut. Cut first, an
// address across the cut loses its domain ending and slips past the blanking.
it('blanks a heading that leaves the site before cutting it', function(int $into) {
    $message = str_repeat('x', ErrorHeading::MAX_LENGTH - 2 - $into) . '"siobhan.cutmarker@example.test"}';
    $heading = ErrorHeading::errorHeading(['class' => 'App\\ShelfException', 'message' => $message], true);

    expect($heading)->not->toContain('siobh')
        ->and($heading)->toStartWith('xxx')
        ->and(mb_strlen($heading))->toBeLessThanOrEqual(ErrorHeading::MAX_LENGTH)
        ->and(ErrorHeading::errorHeading(['class' => 'App\\ShelfException', 'message' => $message]))->toContain('siobh');
})->with([
    'cut inside the name' => [5],
    'cut inside the domain' => [22],
]);

it('decides on a blanked heading from the message as stored', function() {
    $url = ['class' => 'GuzzleHttp\\Exception\\ConnectException', 'message' => 'https://api.example.com/v1/items?page=2'];
    $sentence = ['class' => 'App\\ShelfException', 'message' => 'Mail to siobhan@example.test failed at https://x.test/a'];

    expect(ErrorHeading::errorHeading($url, true))->toBe('Connect exception')
        ->and(ErrorHeading::errorHeading($sentence, true))->toBe('Mail to [email] failed at [url]')
        ->and(ErrorHeading::errorHeading($sentence))->toBe($sentence['message']);
});

it('heads an error with no class and no message Unknown error', function() {
    expect(ErrorHeading::errorHeading([]))->toBe('Unknown error')
        ->and(ErrorHeading::errorHeading(['class' => '', 'message' => '']))->toBe('Unknown error')
        ->and(ErrorHeading::errorHeading(['class' => ' ', 'message' => " \n"]))->toBe('Unknown error')
        ->and(ErrorHeading::classHeading(''))->toBe('Unknown error')
        ->and(ErrorHeading::errorHeading(['class' => '', 'message' => 'The shelf collapsed']))->toBe('The shelf collapsed')
        ->and(ErrorHeading::errorHeading(['class' => 'RuntimeException']))->toBe('Runtime exception');
});

it('cuts a heading by characters, never splitting an accented letter, an emoji or Chinese text', function(string $message, string $expected) {
    $heading = ErrorHeading::errorHeading(['class' => 'App\\ShelfException', 'message' => $message]);

    expect($heading)->toBe($expected)
        ->and(mb_strlen($heading))->toBeLessThanOrEqual(ErrorHeading::MAX_LENGTH)
        ->and(mb_check_encoding($heading, 'UTF-8'))->toBeTrue();
})->with([
    'accented words' => [str_repeat('café ', 30), rtrim(str_repeat('café ', 23)) . ' café…'],
    'accents with no space' => [str_repeat('é', 130), str_repeat('é', 119) . '…'],
    'emoji and letters with no space' => [str_repeat('a🔥', 65), mb_substr(str_repeat('a🔥', 65), 0, 119) . '…'],
    'emoji between words' => [str_repeat('fire 🔥 ', 20), rtrim(str_repeat('fire 🔥 ', 17)) . '…'],
    'Chinese with no spaces' => [str_repeat('数据库连接失败', 20), mb_substr(str_repeat('数据库连接失败', 20), 0, 119) . '…'],
]);

it('heads a log error with its category when the message is not usable', function(string $class, string $expected) {
    expect(ErrorHeading::errorHeading(['class' => $class, 'message' => '']))->toBe($expected)
        ->and(ErrorHeading::classHeading($class))->toBe($expected);
})->with([
    'with a category' => ['log:payments', 'Logged error: payments'],
    'without a category' => ['log:', 'Logged error'],
]);

it('makes the class heading from the class alone', function() {
    expect(ErrorHeading::classHeading('yii\\web\\NotFoundHttpException'))->toBe('Not found HTTP exception');
});

it('turns a class name into words', function(string $class, string $expected) {
    expect(ErrorHeading::humanise($class))->toBe($expected);
})->with([
    'namespaced' => ['GuzzleHttp\\Exception\\ConnectException', 'Connect exception'],
    'global' => ['RuntimeException', 'Runtime exception'],
    'one word' => ['Error', 'Error'],
    'acronym first' => ['PDOException', 'PDO exception'],
    'acronym inside' => ['App\\InvalidSQLQueryError', 'Invalid SQL query error'],
    'digits' => ['Oauth2Exception', 'Oauth2 exception'],
    'underscores' => ['Twig_Error_Runtime', 'Twig error runtime'],
    'lower-case first letter' => ['weirdException', 'Weird exception'],
    'OAuth kept whole' => ['League\\OAuth2\\Client\\OAuthException', 'OAuth exception'],
    'GitHub kept whole' => ['App\\GitHubException', 'GitHub exception'],
    'MySQL kept whole' => ['MySQLException', 'MySQL exception'],
    'a joined word inside' => ['InvalidPayPalResponseException', 'Invalid PayPal response exception'],
    'a joined word that starts lower-case' => ['iOSPushException', 'iOS push exception'],
    'PostgreSQL and GraphQL' => ['PostgreSQLGraphQLError', 'PostgreSQL GraphQL error'],
    'title-case acronyms' => ['yii\\web\\NotFoundHttpException', 'Not found HTTP exception'],
    'every title-case acronym' => ['HttpUrlJsonXmlApiSqlIdException', 'HTTP URL JSON XML API SQL ID exception'],
    'an acronym that only starts a word' => ['IdentityException', 'Identity exception'],
    'trailing backslash' => ['App\\', 'App\\'],
    'only underscores' => ['__', '__'],
    'empty' => ['', ''],
]);

it('names an anonymous class by its parent, without the path PHP adds', function() {
    $anonymous = get_class(new class extends RuntimeException {
    });
    $parentless = get_class(new class {
    });
    $namespaced = get_class(new class extends yii\web\NotFoundHttpException {
    });

    expect($anonymous)->toContain("\0")
        ->and(ErrorHeading::humanise($anonymous))->toBe('Runtime exception (anonymous class)')
        ->and(ErrorHeading::classHeading($anonymous))->toBe('Runtime exception (anonymous class)')
        ->and(ErrorHeading::errorHeading(['class' => $anonymous, 'message' => '']))->toBe('Runtime exception (anonymous class)')
        ->and(ErrorHeading::humanise($namespaced))->toBe('Not found HTTP exception (anonymous class)')
        ->and(ErrorHeading::humanise($parentless))->toBe('Anonymous class')
        ->and(ErrorHeading::humanise('RuntimeException@anonymous'))->toBe('Runtime exception (anonymous class)');
});

it('says whether a message summary can stand as the heading', function(string $summary, bool $usable) {
    expect(ErrorHeading::isUsableHeading($summary))->toBe($usable);
})->with([
    'a sentence' => ['The shelf collapsed', true],
    'only a number' => ['500', false],
    'a path on its own' => ['/var/www/html/config/app.php', false],
    'a web address on its own' => ['https://example.test/a', false],
    'a query' => ['SELECT * FROM `t`', false],
    'a lower-case word that starts like a query' => ['select failed', true],
]);
