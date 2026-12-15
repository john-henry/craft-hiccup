<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

namespace johnhenry\hiccup\helpers;

use johnhenry\hiccupcore\DbErrorMessage;
use johnhenry\hiccupcore\MessageSummary;
use johnhenry\hiccupcore\OccurrenceFactory;
use johnhenry\hiccupcore\Redactor;
use johnhenry\hiccupcore\SqlTokens;

/**
 * Sorts a stored error into the parts the exception panel on its page shows.
 *
 * Everything is read from the stored, already masked message, class,
 * location and chain; nothing is added. The panel separates what a person
 * reads (the message, in sentences) from the identifiers (class, codes,
 * location) and from the SQL, and leaves out what the page heading already
 * says, so the same words aren't shown twice. Wherever the panel shows only
 * part of the message, the whole stored message stays one click away.
 *
 * A database error, one whose message opens with `SQLSTATE[`, is read with
 * `DbErrorMessage`: its condition, codes, statement, any detail lines and the
 * SQL each get their own place. Any other message is split into the part the
 * heading leaves out and any lines after the first.
 *
 * @author John Henry Donovan
 * @since 1.0.0
 */
class ExceptionHeader
{
    // =========================================================================
    // Const Properties
    // =========================================================================

    /**
     * @var string The panel for an error whose class and location say it all.
     */
    public const MODE_COMPACT = 'compact';

    /**
     * @var string The panel for an error with a message to read.
     */
    public const MODE_MESSAGE = 'message';

    /**
     * @var string The panel for a database error.
     */
    public const MODE_DATABASE = 'database';

    // =========================================================================
    // Public Methods
    // =========================================================================

    /**
     * Returns the parts of an error's exception panel.
     *
     * - `mode`: [[MODE_COMPACT]], [[MODE_MESSAGE]] or [[MODE_DATABASE]].
     * - `class`: the class as recorded, without the path PHP adds to an
     *   anonymous class's name, or null for a log error.
     * - `codes`: identifiers beside the class, such as `SQLSTATE 22003`,
     *   `MySQL error 1264`, `cURL error 28` or `Log category payments`.
     * - `lead`: the first line in full, when the heading was made from the
     *   class, or for a database error the database's own words when they
     *   could not head the page whole. Null otherwise: a heading cut short
     *   leaves the whole message to `original`.
     *   `leadIsCode` is true when the lead reads as a path or as SQL, which
     *   is why the heading could not use it.
     * - `tail`: the lines after the first, or null; `tailIsCode` is true when
     *   they look like data or code rather than sentences: a line starts
     *   with whitespace, `{`, `[` or `<`, or holds a tab.
     * - `condition`: a database error's SQLSTATE condition, such as "Numeric
     *   value out of range".
     * - `statement`: the SQL's `operation` and `table`, the `column`, `row`
     *   and `key` the database's message names, and `clue`, true when those
     *   are worth a line of their own because the database's message isn't
     *   the page heading. Null without SQL.
     * - `details`: a database's lines between its message and the SQL.
     * - `sql`: the SQL `text` as stored, its highlighted `html`, `marked`
     *   when the named column was marked in it, `truncated` when the SQL may
     *   be cut (the message is as long as a stored message can be, `limit`,
     *   or the SQL stops part way), and `prepared` for SQL the database
     *   could not prepare.
     * - `location`: `file`, `line`, `template` (the name, for a template) and
     *   `owner` (who the code belongs to), or null without a file.
     * - `call`: the `method` named on the first frame in the site's or a
     *   plugin's own code, as `ShortClass::function()` with the full name as
     *   `title`, and the `file` and `line` it was called from, from
     *   [[call()]], or null when the frames don't say.
     * - `chain`: each previous exception, outermost first, from [[chain()]].
     *   `chainFolded` is true when every link repeats the message and the
     *   whole message is shown as the original, so the links are listed
     *   with it rather than on their own.
     * - `original`: the whole stored message, for a database error, wherever
     *   a summary rule rewrote the first line without it being shown as the
     *   lead, and wherever the heading cut the first line short, or null.
     *
     * With `$forOccurrence`, the panel is for one occurrence's message shown
     * under its own facts, which differs from the error's: the lead is never
     * left to the heading, and there is no chain.
     *
     * @param array<string, mixed> $error The error or occurrence, with `class`, `message`, `file` and `line`, and `lastChain` and `lastContext` for an error.
     * @param string|null $owner Who the file's code belongs to, from `Inbox::getFileOwnerLabel()`.
     * @param bool $forOccurrence Whether the panel is for an occurrence's own message.
     * @param array<int, array{file: string, line: int, class: ?string, function: ?string, app?: bool}> $frames The frames of the trace the page shows, from `Inbox::getTraceFrames()`.
     * @return array{mode: string, class: ?string, codes: list<string>, lead: ?string, leadIsCode: bool, tail: ?string, tailIsCode: bool, condition: ?string, statement: ?array{operation: string, table: ?string, column: ?string, row: ?int, key: ?string, clue: bool}, details: list<string>, sql: ?array{text: string, html: string, marked: bool, truncated: bool, limit: int, prepared: bool}, location: ?array{file: string, line: int, template: ?string, owner: ?string}, call: ?array{method: string, title: string, file: string, line: int}, chain: list<array{class: string, summary: ?string, repeats: bool, message: string, file: string, line: int, short: ?string}>, chainFolded: bool, original: ?string}
     *
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public static function build(array $error, ?string $owner = null, bool $forOccurrence = false, array $frames = []): array
    {
        $class = (string)($error['class'] ?? '');
        $message = (string)($error['message'] ?? '');
        $file = (string)($error['file'] ?? '');
        $line = (int)($error['line'] ?? 0);
        $context = is_array($error['lastContext'] ?? null) ? $error['lastContext'] : [];
        $driver = is_string($context['dbDriver'] ?? null) ? $context['dbDriver'] : null;
        $isLog = str_starts_with($class, MessageSummary::LOG_CLASS_PREFIX);

        $header = [
            'mode' => self::MODE_MESSAGE,
            'class' => $isLog || $class === '' ? null : Redactor::className($class),
            'codes' => [],
            'lead' => null,
            'leadIsCode' => false,
            'tail' => null,
            'tailIsCode' => false,
            'condition' => null,
            'statement' => null,
            'details' => [],
            'sql' => null,
            'location' => $file === '' ? null : [
                'file' => $file,
                'line' => $line,
                'template' => str_starts_with($file, 'templates:') ? substr($file, strlen('templates:')) : null,
                'owner' => $owner,
            ],
            'call' => $forOccurrence ? null : self::call($frames, $file),
            'chain' => $forOccurrence ? [] : self::chain(is_array($error['lastChain'] ?? null) ? $error['lastChain'] : [], $message),
            'chainFolded' => false,
            'original' => null,
        ];

        $db = DbErrorMessage::parse($message);
        $header = $db !== null
            ? self::_database($header, $db, $message, $driver, $forOccurrence)
            : self::_message($header, $class, $message, $file, $line, $forOccurrence);
        $header['leadIsCode'] = $header['lead'] !== null && ErrorHeading::looksLikeCode($header['lead']);
        $header['chainFolded'] = $header['original'] !== null && $header['chain'] !== [] && array_filter($header['chain'], fn(array $link) => !$link['repeats']) === [];

        if ($header['mode'] === self::MODE_MESSAGE && $header['lead'] === null && $header['tail'] === null && $header['original'] === null && $header['chain'] === []) {
            $header['mode'] = self::MODE_COMPACT;
        }

        return $header;
    }

    /**
     * Returns the previous exceptions of a chain as the panel lists them, outermost first.
     *
     * Each link has its `class`, its `summary` (what its message says, from
     * `MessageSummary`, or a database's own words), the whole `message`, its
     * `file` and `line`, and `short`, the file name and line without the
     * folders. A link whose message is the start of the error's own message
     * `repeats` it, as a PDO exception repeats the database error Yii wraps
     * it in. Its summary is then null, so the same words aren't listed twice.
     *
     * @param list<array{class: string, message: string, file: string, line: int}> $chain The stored chain.
     * @param string $message The error's own message.
     * @return list<array{class: string, summary: ?string, repeats: bool, message: string, file: string, line: int, short: ?string}>
     *
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public static function chain(array $chain, string $message): array
    {
        $links = [];

        foreach ($chain as $link) {
            ['class' => $class, 'message' => $linkMessage, 'file' => $file, 'line' => $line] = $link;
            $db = DbErrorMessage::parse($linkMessage);
            $repeats = trim($linkMessage) !== '' && str_starts_with($message, rtrim($linkMessage));
            $summary = $db !== null
                ? ($db['driverMessage'] ?? $db['condition'])
                : MessageSummary::summarise($class, $linkMessage)['summary'];

            $links[] = [
                'class' => Redactor::className($class),
                'summary' => $repeats ? null : $summary,
                'repeats' => $repeats,
                'message' => $linkMessage,
                'file' => $file,
                'line' => $line,
                'short' => $file === '' ? null : self::_shortFile($file) . ($line > 0 ? ':' . $line : ''),
            ];
        }

        return $links;
    }

    /**
     * Returns the call the panel names as the error's method, or null.
     *
     * The call is the first frame in the site's or a plugin's own code that
     * names a function, as the trace lists it: the `method` called and the
     * `file` and `line` it was called from. Framework and package frames
     * above it are passed over, since a method such as
     * `yii\base\Module::runAction()` says nothing about the error. Without
     * such a frame the top frame that names a function is used, unless the
     * error is in a template, whose remaining frames are compiled Twig.
     * `method` uses the class's short name and `title` the full one. `file`
     * is empty when the call came from PHP itself.
     *
     * @param array<int, array{file: string, line: int, class: ?string, function: ?string, app?: bool}> $frames The frames of the trace the page shows, from `Inbox::getTraceFrames()`.
     * @param string $file The error's file.
     * @return array{method: string, title: string, file: string, line: int}|null
     *
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public static function call(array $frames, string $file): ?array
    {
        $named = array_values(array_filter($frames, fn(array $frame) => (string)$frame['function'] !== ''));
        $app = array_values(array_filter($named, fn(array $frame) => ($frame['app'] ?? false) === true));
        $frame = $app[0] ?? (str_starts_with($file, 'templates:') ? null : ($named[0] ?? null));

        if ($frame === null) {
            return null;
        }

        $class = (string)$frame['class'];
        $slash = strrpos($class, '\\');
        $short = $slash === false ? $class : substr($class, $slash + 1);
        $function = $frame['function'] . '()';

        return [
            'method' => $short !== '' ? $short . '::' . $function : $function,
            'title' => $class !== '' ? $class . '::' . $function : $function,
            'file' => $frame['file'],
            'line' => $frame['line'],
        ];
    }

    /**
     * Returns the codes a database error's message gives, labelled as the panel shows them.
     *
     * The SQLSTATE comes first, as `SQLSTATE 22003`. The driver's error
     * number follows as `MySQL error 1264` or `MariaDB error 1264` when the
     * database is known, or `Error 1264` when it isn't. PostgreSQL's number
     * is the client library's own and says nothing about the error, so it
     * is left out.
     *
     * @param array{sqlState: string, code: ?string, postgres: bool} $db The message, from `DbErrorMessage::parse()`.
     * @param string|null $driver The database the error was recorded on, such as `MySQL`, from the environment.
     * @return list<string>
     *
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public static function databaseCodes(array $db, ?string $driver): array
    {
        $codes = ['SQLSTATE ' . $db['sqlState']];

        if ($db['code'] === null || $db['postgres'] || $driver === 'PostgreSQL') {
            return $codes;
        }

        $codes[] = $driver !== null && $driver !== '' ? $driver . ' error ' . $db['code'] : 'Error ' . $db['code'];

        return $codes;
    }

    // =========================================================================
    // Private Methods
    // =========================================================================

    /**
     * Fills in the panel for a database error.
     *
     * @param array<string, mixed> $header The panel so far.
     * @param array{sqlState: string, condition: ?string, code: ?string, driverMessage: ?string, postgres: bool, details: list<string>, sql: ?string, prepared: bool, operation: ?string, table: ?string, column: ?string, row: ?int, key: ?string} $db The parsed message.
     * @param string $message The stored message.
     * @param string|null $driver The database the error was recorded on, such as `MySQL`, from the environment.
     * @param bool $forOccurrence Whether the panel is for an occurrence's own message.
     * @return array<string, mixed>
     *
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private static function _database(array $header, array $db, string $message, ?string $driver, bool $forOccurrence): array
    {
        $dialect = $db['postgres'] || $driver === 'PostgreSQL' ? SqlTokens::DIALECT_POSTGRES : SqlTokens::DIALECT_MYSQL;
        $driverMessage = $db['driverMessage'];
        $headed = $driverMessage !== null && ErrorHeading::isUsableHeading($driverMessage) && mb_strlen($driverMessage) <= ErrorHeading::MAX_LENGTH;
        $sql = null;

        if ($db['sql'] !== null) {
            $highlighted = SqlHighlighter::highlight($db['sql'], $dialect, $db['column']);
            $sql = [
                'text' => $db['sql'],
                'html' => $highlighted['html'],
                'marked' => $highlighted['marked'],
                'truncated' => mb_strlen($message) >= OccurrenceFactory::MAX_MESSAGE_LENGTH || self::_sqlCut($db['sql'], $db['sqlState'], $dialect),
                'limit' => OccurrenceFactory::MAX_MESSAGE_LENGTH,
                'prepared' => $db['prepared'],
            ];
        }

        return array_merge($header, [
            'mode' => self::MODE_DATABASE,
            'codes' => self::databaseCodes($db, $driver),
            'lead' => $forOccurrence || !$headed ? $driverMessage : null,
            'condition' => $db['condition'],
            'statement' => $db['operation'] === null ? null : [
                'operation' => $db['operation'],
                'table' => $db['table'],
                'column' => $db['column'],
                'row' => $db['row'],
                'key' => $db['key'],
                'clue' => !$headed,
            ],
            'details' => $db['details'],
            'sql' => $sql,
            'original' => $message,
        ]);
    }

    /**
     * Fills in the panel for any other error.
     *
     * The first line is the lead when the heading came from the class. When
     * the heading cut the first line short, the lead would only repeat it, so
     * the whole message is the original instead. A summary rule that
     * rewrote the first line gives its codes to the class line; a Twig
     * error's template and line are left out when they are the error's own
     * location, and otherwise the whole message stays available as the
     * original.
     *
     * @param array<string, mixed> $header The panel so far.
     * @param string $class The error class.
     * @param string $message The stored message.
     * @param string $file The error's file.
     * @param int $line The error's line.
     * @param bool $forOccurrence Whether the panel is for an occurrence's own message.
     * @return array<string, mixed>
     *
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private static function _message(array $header, string $class, string $message, string $file, int $line, bool $forOccurrence): array
    {
        $lines = preg_split(MessageSummary::LINE_BREAK, trim($message), 2) ?: [''];
        $first = trim($lines[0]);
        $tail = rtrim($lines[1] ?? '');
        $summary = MessageSummary::summarise($class, $message, null);
        $text = $summary['summary'];
        $headed = $text !== null && ErrorHeading::isUsableHeading($text);
        $cut = $headed && mb_strlen((string)$text) > ErrorHeading::MAX_LENGTH;
        $rewritten = $text !== null && $text !== $first;
        $codes = $summary['parts'];

        // A Twig message ends with its template and line, which the location line shows when they are the error's own.
        if ($rewritten && preg_match('/ in "([^"]+)" at line (\d+)\.?$/', $first, $twig) === 1 && $file === 'templates:' . $twig[1] && $line === (int)$twig[2]) {
            $part = $twig[1] . ':' . $twig[2];
            $codes = array_values(array_filter($codes, fn(string $code) => $code !== $part));
            $rewritten = false;
        }

        $lead = null;

        if ($first !== '' && $first !== $class && ($forOccurrence || !$headed)) {
            $lead = $first;
        }

        return array_merge($header, [
            'codes' => $codes,
            'lead' => $lead,
            'tail' => trim($tail) !== '' ? $tail : null,
            'tailIsCode' => preg_match('/^[ \t{\[<]|\t/m', $tail) === 1,
            'original' => ($rewritten || $cut) && $lead === null ? $message : null,
        ]);
    }

    /**
     * Returns whether SQL a database ran stops part way, so the stored message was cut inside it.
     *
     * A stored message is cut before its credentials are masked, and a mask
     * is often shorter than the value it hides, so a cut message can be
     * shorter than the limit. SQL that stops inside a string, name or
     * comment, or with a bracket open, was cut all the same. SQL the
     * database rejected as a syntax error (SQLSTATE `42000` or `42601`) can
     * stop like that as written, so it isn't taken as cut.
     *
     * @param string $sql The SQL.
     * @param string $sqlState The error's SQLSTATE.
     * @param string $dialect How quotes and comments read, one of the `SqlTokens::DIALECT_*` constants.
     * @return bool
     *
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private static function _sqlCut(string $sql, string $sqlState, string $dialect): bool
    {
        if (in_array($sqlState, ['42000', '42601'], true)) {
            return false;
        }

        return SqlTokens::isUnfinished($sql, $dialect);
    }

    /**
     * Returns a file's name without its folders, or a template's name as it is.
     *
     * @param string $file The file, relative to the project root, or `templates:<name>`.
     * @return string
     *
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private static function _shortFile(string $file): string
    {
        if (str_starts_with($file, 'templates:')) {
            return substr($file, strlen('templates:'));
        }

        $file = rtrim(str_replace('\\', '/', $file), '/');
        $slash = strrpos($file, '/');

        return $slash === false ? $file : substr($file, $slash + 1);
    }
}
