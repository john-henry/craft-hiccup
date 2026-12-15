<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

use johnhenry\hiccup\helpers\ExceptionHeader;
use johnhenry\hiccupcore\DbErrorMessage;
use johnhenry\hiccupcore\MaskedValues;
use johnhenry\hiccupcore\OccurrenceFactory;
use johnhenry\hiccupcore\Redactor;

// The exception panel shows every kind of error the site can throw, so each
// kind is pinned here: what goes beside the class, what is left to the
// heading, and that the whole stored message is never more than a click away.

/**
 * Returns a MySQL out-of-range error as Yii stores it.
 *
 * @return string
 */
function exceptionHeaderTestMysql(): string
{
    return "SQLSTATE[22003]: Numeric value out of range: 1264 Out of range value for column 'sortOrder' at row 1\n"
        . "The SQL being executed was: INSERT INTO `widgets` (`userId`, `type`, `sortOrder`) VALUES (1, 'x', -10)";
}

it('lays out a database error by its parts', function() {
    $message = exceptionHeaderTestMysql();
    $header = ExceptionHeader::build([
        'class' => 'yii\\db\\Exception',
        'message' => $message,
        'file' => 'vendor/yiisoft/yii2/db/Schema.php',
        'line' => 677,
        'lastContext' => ['dbDriver' => 'MySQL'],
        'lastChain' => [],
    ], 'Yii framework');

    expect($header['mode'])->toBe(ExceptionHeader::MODE_DATABASE)
        ->and($header['class'])->toBe('yii\\db\\Exception')
        ->and($header['codes'])->toBe(['SQLSTATE 22003', 'MySQL error 1264'])
        ->and($header['lead'])->toBeNull()
        ->and($header['condition'])->toBe('Numeric value out of range')
        ->and($header['statement'])->toBe(['operation' => 'INSERT', 'table' => 'widgets', 'column' => 'sortOrder', 'row' => 1, 'key' => null, 'clue' => false])
        ->and($header['sql']['text'])->toBe("INSERT INTO `widgets` (`userId`, `type`, `sortOrder`) VALUES (1, 'x', -10)")
        ->and($header['sql']['marked'])->toBeTrue()
        ->and($header['sql']['truncated'])->toBeFalse()
        ->and($header['sql']['prepared'])->toBeFalse()
        ->and($header['location'])->toBe(['file' => 'vendor/yiisoft/yii2/db/Schema.php', 'line' => 677, 'template' => null, 'owner' => 'Yii framework'])
        ->and($header['original'])->toBe($message);
});

it('names the database error code by the database it came from', function(?array $context, array $codes) {
    $header = ExceptionHeader::build(['class' => 'yii\\db\\Exception', 'message' => exceptionHeaderTestMysql(), 'lastContext' => $context]);

    expect($header['codes'])->toBe($codes);
})->with([
    'MySQL' => [['dbDriver' => 'MySQL'], ['SQLSTATE 22003', 'MySQL error 1264']],
    'MariaDB' => [['dbDriver' => 'MariaDB'], ['SQLSTATE 22003', 'MariaDB error 1264']],
    'not recorded' => [null, ['SQLSTATE 22003', 'Error 1264']],
    'PostgreSQL, whose code adds nothing' => [['dbDriver' => 'PostgreSQL'], ['SQLSTATE 22003']],
]);

it('lays out a PostgreSQL error with its detail lines and key', function() {
    $message = "SQLSTATE[23505]: Unique violation: 7 ERROR:  duplicate key value violates unique constraint \"idx_handle\"\n"
        . "DETAIL:  Key (handle)=(news) already exists.\n"
        . 'The SQL being executed was: INSERT INTO "sections" ("handle") VALUES (\'news\')';
    $header = ExceptionHeader::build(['class' => 'yii\\db\\IntegrityException', 'message' => $message]);

    expect($header['codes'])->toBe(['SQLSTATE 23505'])
        ->and($header['lead'])->toBeNull()
        ->and($header['details'])->toBe(['DETAIL:  Key (handle)=(news) already exists.'])
        ->and($header['statement']['key'])->toBe('idx_handle')
        ->and($header['statement']['table'])->toBe('sections')
        ->and($header['sql']['marked'])->toBeFalse();
});

it('gives the database message in full when the heading had to cut it', function() {
    $said = 'Out of range value for column ' . str_repeat('x', 120) . ' at row 1';
    $header = ExceptionHeader::build(['class' => 'yii\\db\\Exception', 'message' => "SQLSTATE[22003]: Numeric value out of range: 1264 {$said}"]);

    expect($header['lead'])->toBe($said)
        ->and($header['sql'])->toBeNull()
        ->and($header['statement'])->toBeNull();
});

// The clue line repeats the heading when the heading is the database's own message, so it is only kept when the heading isn't.
it('gives the named column a line of its own only when the database’s message isn’t the heading', function() {
    $long = 'Out of range value for column ' . str_repeat('x', 120) . ' at row 1';
    $sql = "\nThe SQL being executed was: INSERT INTO `t` (`a`) VALUES (1)";
    $headed = ExceptionHeader::build(['class' => 'yii\\db\\Exception', 'message' => exceptionHeaderTestMysql()]);
    $occurrence = ExceptionHeader::build(['class' => 'yii\\db\\Exception', 'message' => exceptionHeaderTestMysql()], null, true);
    $cut = ExceptionHeader::build(['class' => 'yii\\db\\Exception', 'message' => "SQLSTATE[22003]: Numeric value out of range: 1264 {$long}{$sql}"]);

    expect($headed['statement']['clue'])->toBeFalse()
        ->and($headed['sql']['marked'])->toBeTrue()
        ->and($occurrence['statement']['clue'])->toBeFalse()
        ->and($cut['statement']['clue'])->toBeTrue()
        ->and($cut['lead'])->toBe($long);
});

it('says the SQL may be cut when the message is as long as a stored message can be', function() {
    $message = "SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry 'a' for key 'b'\nThe SQL being executed was: INSERT INTO `t` VALUES ('";
    $message .= str_repeat('x', OccurrenceFactory::MAX_MESSAGE_LENGTH - mb_strlen($message));
    $header = ExceptionHeader::build(['class' => 'yii\\db\\IntegrityException', 'message' => $message]);

    expect($header['sql']['truncated'])->toBeTrue()
        ->and($header['sql']['limit'])->toBe(OccurrenceFactory::MAX_MESSAGE_LENGTH)
        ->and($header['sql']['text'])->toEndWith('xxx');
});

// Capture cuts a message at the limit and then masks it, and a mask is shorter than the hash it hides, so the length alone can't tell.
it('says the SQL may be cut when masking left a cut message shorter than the limit', function() {
    $hash = '$2y$13$' . str_repeat('aB3dE5gH7jK9mN1pQ3sT5', 2) . 'vWxYz0123ab';
    $raw = "SQLSTATE[22001]: String data, right truncated: 1406 Data too long for column 'bio' at row 1\n"
        . 'The SQL being executed was: INSERT INTO `users` (`bio`, `password`, `note`) VALUES ('
        . "'" . str_repeat('b', 1700) . "', '{$hash}', '" . str_repeat('n', 600) . "')";
    $stored = (string)Redactor::chainMessage($raw, OccurrenceFactory::MAX_MESSAGE_LENGTH, new MaskedValues());
    $header = ExceptionHeader::build(['class' => 'yii\\db\\Exception', 'message' => $stored, 'lastContext' => ['dbDriver' => 'MySQL']]);

    expect(mb_strlen($raw))->toBeGreaterThan(OccurrenceFactory::MAX_MESSAGE_LENGTH)
        ->and(mb_strlen($stored))->toBeLessThan(OccurrenceFactory::MAX_MESSAGE_LENGTH)
        ->and($stored)->not->toContain($hash)
        ->and($header['sql']['truncated'])->toBeTrue();
});

it('doesn’t take SQL as cut when it ends whole, or when the database called it a syntax error', function() {
    $whole = ExceptionHeader::build(['class' => 'yii\\db\\Exception', 'message' => exceptionHeaderTestMysql()]);
    $syntax = ExceptionHeader::build(['class' => 'yii\\db\\Exception', 'message' => "SQLSTATE[42000]: Syntax error or access violation: 1064 You have an error in your SQL syntax\nThe SQL being executed was: SELECT (1"]);
    $postgres = ExceptionHeader::build(['class' => 'yii\\db\\Exception', 'message' => "SQLSTATE[23505]: Unique violation: 7 ERROR:  duplicate key value\nThe SQL being executed was: INSERT INTO \"t\" (\"a\") VALUES ('C:\\')"]);

    expect($whole['sql']['truncated'])->toBeFalse()
        ->and($syntax['sql']['truncated'])->toBeFalse()
        ->and($postgres['sql']['truncated'])->toBeFalse();
});

it('lays out every kind of error the site can throw', function(array $error, array $expected) {
    $header = ExceptionHeader::build($error + ['file' => 'src/Shelf.php', 'line' => 12]);

    foreach ($expected as $key => $value) {
        expect($header[$key])->toBe($value);
    }
})->with([
    'a type error, which the heading gives whole' => [
        ['class' => 'TypeError', 'message' => 'App\\Shelf::load(): Argument #1 ($id) must be of type int, string given'],
        ['mode' => ExceptionHeader::MODE_COMPACT, 'lead' => null, 'tail' => null, 'codes' => [], 'original' => null],
    ],
    'a type error too long for the heading, which the heading starts and the original gives whole' => [
        ['class' => 'TypeError', 'message' => $long = 'App\\Shelf::load(): Argument #1 ($id) must be of type int, string given, called in /var/www/html/src/Shelf.php on line 40 and defined in /var/www/html/src/Shelf.php:12'],
        ['mode' => ExceptionHeader::MODE_MESSAGE, 'lead' => null, 'original' => $long],
    ],
    'a Twig error at its own template' => [
        ['class' => 'Twig\\Error\\RuntimeError', 'message' => 'Variable "entry" does not exist in "_layouts/site.twig" at line 12.', 'file' => 'templates:_layouts/site.twig'],
        ['mode' => ExceptionHeader::MODE_COMPACT, 'codes' => [], 'original' => null],
    ],
    'a Twig error naming another template' => [
        ['class' => 'Twig\\Error\\RuntimeError', 'message' => $twig = 'Variable "entry" does not exist in "_partials/card.twig" at line 3.', 'file' => 'templates:_layouts/site.twig'],
        ['mode' => ExceptionHeader::MODE_MESSAGE, 'codes' => ['_partials/card.twig:3'], 'original' => $twig],
    ],
    'an API timeout' => [
        ['class' => 'GuzzleHttp\\Exception\\ConnectException', 'message' => $curl = 'cURL error 28: Operation timed out after 5001 milliseconds with 0 bytes received (see https://curl.haxx.se/libcurl/c/libcurl-errors.html) for https://api.example.com/v1/orders'],
        ['mode' => ExceptionHeader::MODE_MESSAGE, 'codes' => ['cURL error 28'], 'lead' => null, 'original' => $curl],
    ],
    'an HTTP error with a response body' => [
        ['class' => 'GuzzleHttp\\Exception\\ClientException', 'message' => "Client error: `POST https://api.example.com/v1/orders` resulted in a `422 Unprocessable Entity` response:\n{\"error\":\"invalid_order\"}\n"],
        ['mode' => ExceptionHeader::MODE_MESSAGE, 'lead' => null, 'tail' => '{"error":"invalid_order"}', 'tailIsCode' => true],
    ],
    'a queue job error with sentences after the first line' => [
        ['class' => 'App\\jobs\\SyncException', 'message' => "Sync failed\nThe remote end hung up.\nIt will be retried."],
        ['mode' => ExceptionHeader::MODE_MESSAGE, 'lead' => null, 'tail' => "The remote end hung up.\nIt will be retried.", 'tailIsCode' => false],
    ],
    'a console error whose message is only a number' => [
        ['class' => 'yii\\console\\Exception', 'message' => '500'],
        ['mode' => ExceptionHeader::MODE_MESSAGE, 'lead' => '500'],
    ],
    'no message' => [
        ['class' => 'RuntimeException', 'message' => ''],
        ['mode' => ExceptionHeader::MODE_COMPACT, 'lead' => null, 'tail' => null, 'codes' => [], 'original' => null, 'class' => 'RuntimeException'],
    ],
    'a message that is only the class' => [
        ['class' => 'RuntimeException', 'message' => 'RuntimeException'],
        ['mode' => ExceptionHeader::MODE_COMPACT, 'lead' => null],
    ],
    'a log error' => [
        ['class' => 'log:payments', 'message' => 'Card declined'],
        ['mode' => ExceptionHeader::MODE_COMPACT, 'class' => null, 'codes' => ['Log category payments']],
    ],
    'an anonymous class' => [
        ['class' => "App\\Base@anonymous\0/var/www/html/src/Shelf.php:4\$0", 'message' => 'Boom'],
        ['class' => 'App\\Base@anonymous'],
    ],
]);

// Byte 0x85 is the second byte of each of these characters, and PCRE's \R without the u flag reads it as a line break.
it('keeps a line whole when it holds a character with the byte 0x85 in it', function(string $character) {
    $first = "Shelf {$character}lpha could not be loaded";
    $header = ExceptionHeader::build(['class' => 'App\\ShelfException', 'message' => "{$first}\nstate: broken"]);
    $said = "Duplicate entry '{$character}sa' for key 'name'";
    $db = ExceptionHeader::build(['class' => 'yii\\db\\IntegrityException', 'message' => "SQLSTATE[23000]: Integrity constraint violation: 1062 {$said}\nThe SQL being executed was: INSERT INTO `t` (`name`) VALUES ('{$character}sa')"], null, true);

    expect($header['lead'])->toBeNull()
        ->and($header['tail'])->toBe('state: broken')
        ->and($header['original'])->toBeNull()
        ->and($db['lead'])->toBe($said)
        ->and($db['details'])->toBe([])
        ->and($db['sql']['text'])->toBe("INSERT INTO `t` (`name`) VALUES ('{$character}sa')");
})->with([
    'Å' => ['Å'],
    'ą' => ['ą'],
    'х' => ['х'],
    'ゅ' => ['ゅ'],
]);

it('keeps an extremely long message whole, with its lines after the first', function() {
    $first = str_repeat('The shelf could not be loaded because ', 30);
    $message = $first . "\nstate: broken\n  retries: 3";
    $header = ExceptionHeader::build(['class' => 'App\\ShelfException', 'message' => $message]);

    expect($header['lead'])->toBeNull()
        ->and($header['original'])->toBe($message)
        ->and($header['tail'])->toBe("state: broken\n  retries: 3")
        ->and($header['tailIsCode'])->toBeTrue();
});

it('lists a chain outermost first and says when a link repeats the message', function() {
    $message = exceptionHeaderTestMysql();
    $header = ExceptionHeader::build([
        'class' => 'yii\\db\\Exception',
        'message' => $message,
        'lastChain' => [
            ['class' => 'PDOException', 'message' => strtok($message, "\n"), 'file' => 'vendor/yiisoft/yii2/db/Command.php', 'line' => 1320],
            ['class' => 'App\\ShelfException', 'message' => 'The shelf collapsed', 'file' => 'templates:_shelf.twig', 'line' => 4],
            ['class' => 'RuntimeException', 'message' => '', 'file' => '', 'line' => 0],
        ],
    ]);

    expect($header['chainFolded'])->toBeFalse()
        ->and($header['chain'])->toBe([
        [
            'class' => 'PDOException',
            'summary' => null,
            'repeats' => true,
            'message' => strtok($message, "\n"),
            'file' => 'vendor/yiisoft/yii2/db/Command.php',
            'line' => 1320,
            'short' => 'Command.php:1320',
        ],
        [
            'class' => 'App\\ShelfException',
            'summary' => 'The shelf collapsed',
            'repeats' => false,
            'message' => 'The shelf collapsed',
            'file' => 'templates:_shelf.twig',
            'line' => 4,
            'short' => '_shelf.twig:4',
        ],
        [
            'class' => 'RuntimeException',
            'summary' => null,
            'repeats' => false,
            'message' => '',
            'file' => '',
            'line' => 0,
            'short' => null,
        ],
    ]);
});

it('folds the chain into the full original message when every link repeats it', function() {
    $message = exceptionHeaderTestMysql();
    $pdo = ['class' => 'PDOException', 'message' => strtok($message, "\n"), 'file' => 'vendor/yiisoft/yii2/db/Command.php', 'line' => 1320];
    $folded = ExceptionHeader::build(['class' => 'yii\\db\\Exception', 'message' => $message, 'lastChain' => [$pdo]]);
    $mixed = ExceptionHeader::build(['class' => 'yii\\db\\Exception', 'message' => $message, 'lastChain' => [$pdo, ['class' => 'App\\ShelfException', 'message' => 'Other', 'file' => '', 'line' => 0]]]);
    $plain = ExceptionHeader::build(['class' => 'App\\ShelfException', 'message' => 'The shelf collapsed', 'lastChain' => [['class' => 'RuntimeException', 'message' => 'The shelf collapsed', 'file' => '', 'line' => 0]]]);

    expect($folded['chainFolded'])->toBeTrue()
        ->and($folded['original'])->toBe($message)
        ->and($mixed['chainFolded'])->toBeFalse()
        ->and($plain['chainFolded'])->toBeFalse()
        ->and($plain['chain'][0]['repeats'])->toBeTrue();
});

it('marks a lead the heading turned down as a path or SQL as code', function(string $message, bool $isCode) {
    $header = ExceptionHeader::build(['class' => 'App\\ShelfException', 'message' => $message]);

    expect($header['lead'])->toBe($message)
        ->and($header['leadIsCode'])->toBe($isCode);
})->with([
    'a path' => ['/var/www/html/storage/runtime/cache/ab/cd.bin', true],
    'a Windows path' => ['C:\\Sites\\shop\\storage\\x.lock', true],
    'SQL' => ['SELECT * FROM `orders` WHERE `id` = 5', true],
    'a number' => ['500', false],
]);

it('labels database codes by the database they came from', function(string $message, ?string $driver, array $codes) {
    expect(ExceptionHeader::databaseCodes((array)DbErrorMessage::parse($message), $driver))->toBe($codes);
})->with([
    'MySQL' => ['SQLSTATE[22003]: Numeric value out of range: 1264 x', 'MySQL', ['SQLSTATE 22003', 'MySQL error 1264']],
    'unknown' => ['SQLSTATE[HY000] [2002] Connection refused', null, ['SQLSTATE HY000', 'Error 2002']],
    'an empty driver' => ['SQLSTATE[HY000] [2002] Connection refused', '', ['SQLSTATE HY000', 'Error 2002']],
    'PostgreSQL by its message' => ['SQLSTATE[08006] [7] FATAL:  no', null, ['SQLSTATE 08006']],
    'PostgreSQL by its driver' => ['SQLSTATE[22003]: Numeric value out of range: 7 x', 'PostgreSQL', ['SQLSTATE 22003']],
    'no code' => ['SQLSTATE[HY093]: Invalid parameter number: parameter was not defined', 'MySQL', ['SQLSTATE HY093']],
]);

it('shows a chain even when the error itself says nothing more than its heading', function() {
    $header = ExceptionHeader::build([
        'class' => 'App\\ShelfException',
        'message' => 'The shelf collapsed',
        'lastChain' => [['class' => 'PDOException', 'message' => 'gone away', 'file' => 'src/Db.php', 'line' => 9]],
    ]);

    expect($header['mode'])->toBe(ExceptionHeader::MODE_MESSAGE)
        ->and($header['chain'])->toHaveCount(1);
});

it('gives an occurrence its own message in full, without a chain', function() {
    $header = ExceptionHeader::build([
        'class' => 'yii\\db\\Exception',
        'message' => exceptionHeaderTestMysql(),
        'lastChain' => [['class' => 'PDOException', 'message' => 'x', 'file' => '', 'line' => 0]],
    ], null, true);

    expect($header['lead'])->toBe("Out of range value for column 'sortOrder' at row 1")
        ->and($header['chain'])->toBe([])
        ->and($header['sql'])->not->toBeNull();

    $plain = ExceptionHeader::build(['class' => 'App\\ShelfException', 'message' => 'The shelf collapsed'], null, true);

    expect($plain['lead'])->toBe('The shelf collapsed');
});

it('names a template by its name rather than its stored path', function() {
    $header = ExceptionHeader::build(['class' => 'Twig\\Error\\RuntimeError', 'message' => 'Boom', 'file' => 'templates:_shelf.twig', 'line' => 4]);

    expect($header['location'])->toBe(['file' => 'templates:_shelf.twig', 'line' => 4, 'template' => '_shelf.twig', 'owner' => null]);
});

/**
 * Returns a trace frame as `Inbox::getTraceFrames()` gives it.
 *
 * @param string $file The frame's file.
 * @param int $line The frame's line.
 * @param string|null $class The class called.
 * @param string|null $function The function called.
 * @param bool $app Whether the frame is in the site's or a plugin's own code.
 * @return array{file: string, line: int, class: ?string, function: ?string, headline: bool, app: bool}
 */
function exceptionHeaderTestFrame(string $file, int $line, ?string $class, ?string $function, bool $app): array
{
    return ['file' => $file, 'line' => $line, 'class' => $class, 'function' => $function, 'headline' => $function === null, 'app' => $app];
}

// The method row has to point at code the developer can change: a framework
// method such as Module::runAction() sits above every controller action and
// says nothing about the error.
it('names the first method in the site\'s own code, passing over the vendor frames above it', function() {
    $frames = [
        exceptionHeaderTestFrame('vendor/guzzlehttp/guzzle/src/Handler/CurlFactory.php', 66, null, null, false),
        exceptionHeaderTestFrame('vendor/guzzlehttp/guzzle/src/Client.php', 189, 'GuzzleHttp\\Client', 'transfer', false),
        exceptionHeaderTestFrame('vendor/yiisoft/yii2/base/Module.php', 547, 'yii\\base\\Module', 'runAction', false),
        exceptionHeaderTestFrame('plugins/rates/src/services/Rates.php', 163, 'acme\\rates\\services\\Rates', 'request', true),
        exceptionHeaderTestFrame('modules/Module.php', 40, 'modules\\Module', 'syncEntry', true),
    ];

    $header = ExceptionHeader::build(['class' => 'GuzzleHttp\\Exception\\ConnectException', 'message' => 'cURL error 7: Connection refused', 'file' => 'plugins/rates/src/services/Rates.php', 'line' => 163], frames: $frames);

    expect($header['call'])->toBe([
        'method' => 'Rates::request()',
        'title' => 'acme\\rates\\services\\Rates::request()',
        'file' => 'plugins/rates/src/services/Rates.php',
        'line' => 163,
    ]);
});

it('falls back to the top method when none of the trace is the site\'s own code', function() {
    $frames = [
        exceptionHeaderTestFrame('vendor/yiisoft/yii2/db/Command.php', 1325, null, null, false),
        exceptionHeaderTestFrame('vendor/yiisoft/yii2/db/Command.php', 1120, 'yii\\db\\Command', 'internalExecute', false),
        exceptionHeaderTestFrame('vendor/yiisoft/yii2/base/Module.php', 547, 'yii\\base\\Module', 'runAction', false),
    ];

    expect(ExceptionHeader::call($frames, 'vendor/yiisoft/yii2/db/Command.php'))->toBe([
        'method' => 'Command::internalExecute()',
        'title' => 'yii\\db\\Command::internalExecute()',
        'file' => 'vendor/yiisoft/yii2/db/Command.php',
        'line' => 1120,
    ]);
});

it('names a plain function without a class, and leaves a template error with only compiled frames unnamed', function() {
    $function = [exceptionHeaderTestFrame('src/helpers.php', 9, null, 'shelf_load', true)];
    $compiled = [
        exceptionHeaderTestFrame('templates:_shelf.twig', 4, null, null, false),
        exceptionHeaderTestFrame('storage/runtime/compiled_templates/ab/cd.php', 40, '__TwigTemplate_abcd', 'doDisplay', false),
    ];

    expect(ExceptionHeader::call($function, 'src/helpers.php'))->toBe(['method' => 'shelf_load()', 'title' => 'shelf_load()', 'file' => 'src/helpers.php', 'line' => 9])
        ->and(ExceptionHeader::call($compiled, 'templates:_shelf.twig'))->toBeNull()
        ->and(ExceptionHeader::call([], 'src/Shelf.php'))->toBeNull()
        ->and(ExceptionHeader::build(['class' => 'RuntimeException', 'message' => 'Boom', 'file' => 'src/helpers.php', 'line' => 9], null, true, $function)['call'])->toBeNull();
});
