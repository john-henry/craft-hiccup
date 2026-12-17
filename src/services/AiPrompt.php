<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

namespace johnhenry\hiccup\services;

use Craft;
use craft\base\Component;
use craft\elements\User;
use InvalidArgumentException;
use johnhenry\hiccup\controllers\ErrorsController;
use johnhenry\hiccup\helpers\ExceptionHeader;
use johnhenry\hiccup\helpers\Markdown;
use johnhenry\hiccup\helpers\QuotedCode;
use johnhenry\hiccup\helpers\SensitiveText;
use johnhenry\hiccup\Hiccup;
use johnhenry\hiccup\models\SettingsModel;
use johnhenry\hiccupcore\DbErrorMessage;
use johnhenry\hiccupcore\MessageSummary;
use johnhenry\hiccupcore\Redactor;
use johnhenry\hiccupcore\RequestSnapshot;
use yii\base\InvalidConfigException;

/**
 * Builds the Markdown prompt the "Copy for AI" button puts on the clipboard.
 *
 * The prompt holds the error's summary, class, message and previous
 * exceptions, the nearest frame with its code (site code, or the blamed
 * plugin's own code when that is where it points) and the other in-app frames
 * by location, the chosen occurrence's request line (path and query, no
 * host) and environment, the impact counts and the enabled plugins with
 * their versions. Web addresses in messages and job descriptions are kept with
 * the credentials in them masked. Other URLs, and email addresses there, in the
 * request line and in console arguments, are blanked out. It never holds users, browser or OS names, or vendor code other than
 * a blamed plugin's nearest frame.
 *
 * For people with the view-request permission (see [[includesRequestFor()]]),
 * the request method, headers and body are added as stored, the same as the
 * occurrence pane shows them:
 * masked for credentials at capture and nothing more, so headers such as
 * Host, Origin and Referer appear. Credential-named headers are masked again
 * and the headers and body are capped. Nothing is sent anywhere: the person
 * pastes the prompt where they choose.
 *
 * For anyone who may not view affected users, and for nobody signed in,
 * personal information is masked with `PersonalRedaction` before the
 * prompt reads the error or the occurrence, so the prompt holds no more
 * than the error page shows them.
 *
 * The MCP tools hand the same prompt to whichever client called them,
 * through [[forMcp()]], which leaves out the opening request, blanks every URL
 * and quotes code only from the site's own files.
 *
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */
class AiPrompt extends Component
{
    // =========================================================================
    // Const Properties
    // =========================================================================

    /**
     * @var string The request the Copy for AI prompt opens with, left out of MCP results, where the client asked its own question.
     */
    public const OPENING = 'This error keeps happening on a Craft CMS site. Explain the likely cause and how to fix it.';

    /**
     * @var string Names the message in `included`.
     */
    public const PART_MESSAGE = 'message';

    /**
     * @var string Names the previous exceptions in `included`.
     */
    public const PART_CHAIN = 'cause chain';

    /**
     * @var string Names the frames in `included`.
     */
    public const PART_TRACE = 'stack trace';

    /**
     * @var string Names the request method and address in `included`.
     */
    public const PART_REQUEST_LINE = 'request line';

    /**
     * @var string Names the request headers in `included`.
     */
    public const PART_REQUEST_HEADERS = 'request headers';

    /**
     * @var string Names the request body in `included`.
     */
    public const PART_REQUEST_BODY = 'request body';

    /**
     * @var string Names the environment in `included`.
     */
    public const PART_ENVIRONMENT = 'environment';

    /**
     * @var string Names the counts in `included`.
     */
    public const PART_IMPACT = 'impact';

    /**
     * @var int The longest previous-exception message kept, in characters.
     */
    private const MAX_CHAIN_MESSAGE = 500;

    /**
     * @var int The longest request body kept, in characters.
     */
    private const MAX_BODY = 4000;

    /**
     * @var int The most request headers listed.
     */
    private const MAX_HEADERS = 50;

    /**
     * @var int The longest header name kept, in characters.
     */
    private const MAX_HEADER_NAME = 100;

    /**
     * @var int The longest header value kept, in characters.
     */
    private const MAX_HEADER_VALUE = 500;

    /**
     * @var array<string, string> How each source reads in the prompt.
     */
    private const SOURCE_LABELS = [
        'web' => 'Web request',
        'console' => 'Console command',
        'queue' => 'Queue job',
        'log' => 'Log message',
    ];

    /**
     * @var array<string, string> How each visitor type reads in the prompt, in the error page's order.
     */
    private const VISITOR_LABELS = [
        'user' => 'Signed-in visitor',
        'likely-human' => 'Likely human',
        'bot' => 'Known bot',
        'possible-bot' => 'Possible bot',
        'system' => 'Console, queue or log',
        'unclassified' => 'Not classified',
    ];

    /**
     * @var array<string, string> How each recorded request type reads in the prompt.
     */
    private const REQUEST_TYPE_LABELS = [
        'site' => 'Site request',
        'cp' => 'Control panel request',
        'action' => 'Action request',
        'console' => 'Console command',
        'queue' => 'Queue job',
        'log' => 'Log message',
    ];

    // =========================================================================
    // Public Methods
    // =========================================================================

    /**
     * Returns the prompt for an error, built from the latest occurrence's stored details.
     *
     * @param int $errorId The error ID.
     * @return string Markdown.
     * @throws InvalidArgumentException If there is no such error.
     * @throws InvalidConfigException If a service cannot be created.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function forError(int $errorId): string
    {
        return $this->build($errorId, null, null)['text'];
    }

    /**
     * Returns the prompt for an error and the names of the parts it holds.
     *
     * With an occurrence, its message, previous exceptions, frames, request
     * line and environment are used; without one, the error's latest and no
     * request line. The request method, headers and body are added only when
     * [[includesRequestFor()]] allows them for the user, and personal
     * information is masked unless the user may view affected users.
     * `included` lists, in order, which of the `PART_*` names the text holds.
     *
     * @param int $errorId The error ID.
     * @param int|null $occurrenceId The occurrence on screen, or null for the error's latest details.
     * @param User|null $user The user the prompt is for, or null for nobody signed in.
     * @return array{text: string, included: list<string>}
     * @throws InvalidArgumentException If there is no such error, or the occurrence is not one of its kept occurrences.
     * @throws InvalidConfigException If a service cannot be created.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function build(int $errorId, ?int $occurrenceId, ?User $user): array
    {
        $built = $this->_build($errorId, $occurrenceId, $this->includesRequestFor($user), false, $this->_masksPersonalFor($user));

        return ['text' => $built['text'], 'included' => $built['included']];
    }

    /**
     * Returns what an MCP tool result carries for an error: the report, the names of its parts, the frames and the occurrence.
     *
     * The report is [[build()]]'s prompt without its [[OPENING]] request, and
     * code is quoted only from the site's own files: a blamed plugin's frame
     * under `vendor/` is listed by location and never quoted. The request
     * method, headers and body are added only while the
     * `mcpIncludeRequestDetails` setting is on and [[includesRequestFor()]]
     * allows them for the user. `frames` lists every frame by location and
     * call, as [[listFrames()]] does. `occurrence` is null without an
     * occurrence; with one it holds its ID, when it happened (ISO 8601, UTC),
     * source, status code and visitor verdict, plus the signed-in user's ID
     * only for a user who may view affected users. No name or email from the
     * users table is ever added, and personal information is masked as
     * [[build()]] masks it.
     *
     * @param int $errorId The error ID.
     * @param int|null $occurrenceId A kept occurrence of the error, or null for the error's latest details.
     * @param User|null $user The MCP user, or null for nobody, which adds no request details and no user ID.
     * @return array{text: string, included: list<string>, frames: list<array{file: string, line: int, call: ?string, inApp: bool, tag: string, code: ?array<int, string>}>, occurrence: ?array<string, mixed>}
     * @throws InvalidArgumentException If there is no such error, or the occurrence is not one of its kept occurrences.
     * @throws InvalidConfigException If a service cannot be created.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public function forMcp(int $errorId, ?int $occurrenceId, ?User $user): array
    {
        /** @var SettingsModel $settings */
        $settings = Hiccup::getInstance()->getSettings();
        $withRequest = $settings->mcpIncludeRequestDetails && $this->includesRequestFor($user);
        $withUserId = $user !== null && $user->can(ErrorsController::PERMISSION_VIEW_USERS);
        $built = $this->_build($errorId, $occurrenceId, $withRequest, true, $this->_masksPersonalFor($user));
        $occurrence = $built['occurrence'];

        return [
            'text' => $built['text'],
            'included' => $built['included'],
            'frames' => $this->listFrames($built['frames']),
            'occurrence' => $occurrence === null ? null : array_filter([
                'id' => (int)$occurrence['id'],
                'occurredAt' => $occurrence['occurredAt']->toIso8601ZuluString(),
                'source' => (string)$occurrence['source'],
                'statusCode' => $occurrence['statusCode'],
                'visitor' => $occurrence['visitor'],
                'userId' => $withUserId ? $occurrence['userId'] : null,
            ], static fn($value): bool => $value !== null),
        ];
    }

    /**
     * Returns frames in the structured form an MCP result carries them in.
     *
     * Every frame, vendor frames included, keeps its location, its call
     * (`Class->method()`, or null), whether it is the site's own code, and
     * its tag. `code` holds the lines
     * around it, keyed by line number, only for the site's own files: never
     * for `vendor/` or `storage/`, never for a config file, and with
     * hard-coded credentials masked, by the same rules as the quoted code in
     * the prompt.
     *
     * @param array<int, array<string, mixed>> $frames Frames as from `Inbox::getFrames()`.
     * @return list<array{file: string, line: int, call: ?string, inApp: bool, tag: string, code: ?array<int, string>}>
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public function listFrames(array $frames): array
    {
        $list = [];

        foreach (QuotedCode::frames($this->_projectCode($frames)) as $frame) {
            $function = (string)($frame['function'] ?? '');
            $class = (string)($frame['class'] ?? '');
            $code = $frame['context'] ?? null;

            $list[] = [
                'file' => (string)($frame['file'] ?? ''),
                'line' => (int)($frame['line'] ?? 0),
                'call' => $function === '' ? null : ($class !== '' ? $class . '->' : '') . $function . '()',
                'inApp' => ($frame['inApp'] ?? false) === true,
                'tag' => (string)($frame['tag'] ?? ''),
                'code' => is_array($code) && $code !== [] ? $code : null,
            ];
        }

        return $list;
    }

    /**
     * Returns whether a prompt built for a user may hold the stored request method, headers and body.
     *
     * It may when the user can view request details, the same permission
     * that shows them in the occurrence pane. [[build()]] and [[forMcp()]]
     * apply it to the user they are given, so the rule lives here alone.
     *
     * @param User|null $user The user the prompt is for, or null for nobody signed in.
     * @return bool
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public function includesRequestFor(?User $user): bool
    {
        return $user !== null && $user->can(ErrorsController::PERMISSION_VIEW_REQUEST);
    }

    // =========================================================================
    // Private Methods
    // =========================================================================

    /**
     * Returns whether a prompt built for a user masks personal information: whenever `PersonalRedaction::canView()` says they may not see it.
     *
     * @param User|null $user The user the prompt is for, or null for nobody signed in.
     * @return bool
     * @throws InvalidConfigException If the redaction service cannot be created.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _masksPersonalFor(?User $user): bool
    {
        return !Hiccup::getInstance()->getPersonalRedaction()->canView($user);
    }

    /**
     * Builds the prompt for [[build()]] and [[forMcp()]], and returns the frames and occurrence it was built from.
     *
     * @param int $errorId The error ID.
     * @param int|null $occurrenceId The occurrence, or null for the error's latest details.
     * @param bool $withRequest Whether to add the request method, headers and body.
     * @param bool $forMcp Whether the text is an MCP report: no [[OPENING]], and code quoted only from the site's own files.
     * @param bool $maskPersonal Whether to mask the error and occurrence with `PersonalRedaction` before anything reads them.
     * @return array{text: string, included: list<string>, frames: array<int, array<string, mixed>>, occurrence: ?array<string, mixed>}
     * @throws InvalidArgumentException If there is no such error, or the occurrence is not one of its kept occurrences.
     * @throws InvalidConfigException If a service cannot be created.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _build(int $errorId, ?int $occurrenceId, bool $withRequest, bool $forMcp, bool $maskPersonal): array
    {
        $inbox = Hiccup::getInstance()->getInbox();
        $redaction = Hiccup::getInstance()->getPersonalRedaction();
        $error = $inbox->getError($errorId);

        if ($error === null) {
            throw new InvalidArgumentException("Error $errorId does not exist.");
        }

        $error = $maskPersonal ? $redaction->error($error) : $error;
        $occurrence = null;

        if ($occurrenceId !== null) {
            $occurrence = $inbox->getOccurrence($errorId, $occurrenceId, $withRequest);

            if ($occurrence === null) {
                throw new InvalidArgumentException("Occurrence $occurrenceId is not kept for error $errorId.");
            }

            $occurrence = $maskPersonal ? $redaction->occurrence($occurrence) : $occurrence;
        }

        $class = (string)$error['class'];
        $message = $occurrence !== null && (string)$occurrence['message'] !== ''
            ? (string)$occurrence['message']
            : (string)$error['message'];
        /** @var array<string, mixed>|null $context */
        $context = $occurrence !== null ? $occurrence['context'] : ($error['lastContext'] ?? null);
        /** @var list<array{class: string, message: string, file: string, line: int}> $chain */
        $chain = $occurrence !== null ? $occurrence['chain'] : ($error['lastChain'] ?? []);
        /** @var array<int, array<string, mixed>> $frames */
        $frames = $occurrence !== null ? $occurrence['frames'] : $inbox->getFrames($errorId);
        $quotable = $forMcp ? $this->_projectCode($frames) : $frames;
        $plugin = $occurrence !== null ? $occurrence['plugin'] : $error['plugin'];
        $plugin = $plugin === null ? null : (string)$plugin;
        $included = [];
        $summary = MessageSummary::summarise($class, $message, null);
        $summaryLine = $summary['summary'] !== null
            ? MessageSummary::clamp($this->_maskText($summary['summary'], $forMcp), MessageSummary::MAX_LENGTH)
            : $class;

        $lines = [
            ...($forMcp ? [] : [self::OPENING, '']),
            '## Summary',
            '',
            $this->_plainLine($summaryLine),
            '',
            '## Error',
            '',
            str_starts_with($class, MessageSummary::LOG_CLASS_PREFIX)
                ? '- Logged error in category ' . Markdown::inlineCode(substr($class, strlen(MessageSummary::LOG_CLASS_PREFIX)))
                : '- Class: ' . Markdown::inlineCode($class),
        ];

        // A database error's codes carry the same labels as the exception panel.
        $db = DbErrorMessage::parse($message);
        $driver = is_string($context['dbDriver'] ?? null) ? $context['dbDriver'] : null;
        $codes = $db !== null ? ExceptionHeader::databaseCodes($db, $driver) : $summary['parts'];

        if ($codes !== []) {
            $lines[] = '- Code: ' . Markdown::inlineCode(implode(' · ', $codes));
        }

        if ((string)$error['file'] !== '') {
            $lines[] = '- Location: ' . Markdown::inlineCode($error['file'] . ':' . $error['line']);
        }

        $lines[] = '- Source: ' . ($occurrence !== null
            ? self::SOURCE_LABELS[$occurrence['source']] ?? (string)$occurrence['source']
            : $inbox->sourceMixLabel($inbox->getSourceCounts([$errorId])[$errorId] ?? []) ?? self::SOURCE_LABELS[$error['source']] ?? (string)$error['source']);

        if ($plugin !== null) {
            $version = $inbox->pluginVersion($plugin, $context);
            $lines[] = '- Raised in: ' . Markdown::inlineCode($inbox->getPluginLabel($plugin) . ($version !== null ? ' ' . $version : ''));
        }

        $masked = $this->_maskText($message, $forMcp);

        if ($masked !== '') {
            $included[] = self::PART_MESSAGE;
            array_push($lines, '', '## Message', '', Markdown::fence($masked));
        }

        if ($chain !== []) {
            $included[] = self::PART_CHAIN;
            array_push($lines, '', '## Caused by', '', ...$this->_chainLines($chain, $forMcp));
        }

        $trace = $this->_traceLines($quotable);

        if ($trace !== []) {
            $included[] = self::PART_TRACE;
            array_push($lines, ...$trace);
        }

        if ($occurrence !== null) {
            $request = $this->_requestLines($occurrence, $withRequest);

            if ($request['lines'] !== []) {
                $included = [...$included, ...$request['included']];
                array_push($lines, '', '## Request', '', ...$request['lines']);
            }
        }

        $included[] = self::PART_ENVIRONMENT;
        array_push($lines, '', '## Environment', '', ...$this->_environment($context, $forMcp));

        $included[] = self::PART_IMPACT;
        array_push($lines, '', '## Impact', '', ...$this->_impactLines($errorId, (int)$error['count'], (string)$error['source']));

        $plugins = is_array($context) && ($context['plugins'] ?? []) !== [] ? $context['plugins'] : $this->_plugins();

        if ($plugins !== []) {
            array_push($lines, '', '## Installed plugins', '');

            foreach ($plugins as $handle => $pluginVersion) {
                $lines[] = '- ' . $handle . ' ' . $pluginVersion;
            }
        }

        return [
            'text' => implode("\n", $lines) . "\n",
            'included' => $included,
            'frames' => $frames,
            'occurrence' => $occurrence,
        ];
    }

    /**
     * Drops the code from every frame that is not the site's own, so only project files can be quoted.
     *
     * @param array<int, array<string, mixed>> $frames Frames as from `Inbox::getFrames()`.
     * @return array<int, array<string, mixed>>
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _projectCode(array $frames): array
    {
        foreach ($frames as $i => $frame) {
            if (($frame['inApp'] ?? false) !== true) {
                $frames[$i]['context'] = null;
            }
        }

        return $frames;
    }

    /**
     * Returns text with email addresses blanked out, and its URLs masked for the clipboard or blanked out for MCP.
     *
     * An MCP result goes to the client without anyone reading it first, so it gets no addresses at all.
     *
     * @param string $text The text.
     * @param bool $forMcp Whether the text is an MCP report.
     * @return string
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _maskText(string $text, bool $forMcp): string
    {
        return $forMcp ? SensitiveText::blank($text) : SensitiveText::maskUrls($text);
    }

    /**
     * Returns a line per previous exception: class, masked message and location.
     *
     * @param list<array{class: string, message: string, file: string, line: int}> $chain The previous exceptions, outermost first.
     * @param bool $forMcp Whether the text is an MCP report.
     * @return string[]
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _chainLines(array $chain, bool $forMcp): array
    {
        $lines = [];

        foreach ($chain as $link) {
            $message = mb_substr(trim((string)preg_replace('/\s+/u', ' ', $this->_maskText($link['message'], $forMcp))), 0, self::MAX_CHAIN_MESSAGE);
            $line = '- ' . Markdown::inlineCode($link['class']);

            if ($message !== '') {
                $line .= ': ' . $message;
            }

            if ($link['file'] !== '') {
                $line .= ' (' . Markdown::inlineCode($link['file'] . ':' . $link['line']) . ')';
            }

            $lines[] = $line;
        }

        return $lines;
    }

    /**
     * Returns the "Nearest code" section and the list of the other in-app frames.
     *
     * The nearest frame is the one tagged `nearest` or `nearest-plugin`,
     * otherwise the first in-app frame with code that is not an entry script.
     * A trace with neither has no "Nearest code". Only it is quoted; config
     * files are never quoted and other code has hard-coded credentials masked.
     *
     * @param array<int, array<string, mixed>> $frames Frames as from `Inbox::getFrames()`.
     * @return string[] Empty when there is nothing to show.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _traceLines(array $frames): array
    {
        $frames = array_values(QuotedCode::frames($frames));
        $nearest = null;

        foreach ($frames as $i => $frame) {
            if (in_array($frame['tag'] ?? null, ['nearest', 'nearest-plugin'], true) && is_array($frame['context'])) {
                $nearest = $i;

                break;
            }
        }

        if ($nearest === null) {
            foreach ($frames as $i => $frame) {
                if (($frame['inApp'] ?? false) === true && ($frame['tag'] ?? null) !== 'entry' && is_array($frame['context'])) {
                    $nearest = $i;

                    break;
                }
            }
        }

        $lines = [];

        if ($nearest !== null) {
            $frame = $frames[$nearest];
            /** @var array<int, string> $code */
            $code = $frame['context'];
            array_push(
                $lines,
                '',
                '## Nearest code',
                '',
                '### ' . Markdown::inlineCode($frame['file'] . ':' . $frame['line']) . $this->_caller($frame),
                '',
                Markdown::fence($this->_codeBlock($code, (int)$frame['line']), Markdown::languageFor((string)$frame['file'])),
            );
        }

        $others = [];

        foreach ($frames as $i => $frame) {
            if ($i === $nearest || ($frame['inApp'] ?? false) !== true) {
                continue;
            }

            $others[] = '- ' . Markdown::inlineCode($frame['file'] . ':' . $frame['line']) . $this->_caller($frame);
        }

        if ($others !== []) {
            array_push($lines, '', '## Other frames in the site\'s own code', '', ...$others);
        }

        return $lines;
    }

    /**
     * Returns the request lines for an occurrence and the names of the parts they hold.
     *
     * The address is the path and query of the stored URL, masked again,
     * without the host. The method is added only with `$withRequest`, and
     * only when it is 1 to 10 capital letters, since older rows may hold
     * anything.
     *
     * @param array<string, mixed> $occurrence The occurrence, as from `Inbox::getOccurrence()` with the request.
     * @param bool $withRequest Whether to add the method, headers and body.
     * @return array{lines: string[], included: list<string>}
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _requestLines(array $occurrence, bool $withRequest): array
    {
        /** @var array<string, mixed>|null $request */
        $request = $withRequest && is_array($occurrence['request'] ?? null) ? $occurrence['request'] : null;
        $method = (string)($request['method'] ?? '');
        $method = preg_match('/^[A-Z]{1,10}$/', $method) === 1 ? $method : '';
        $target = $this->_target(is_string($occurrence['url'] ?? null) ? $occurrence['url'] : '');
        $requestLine = trim($method . ' ' . $target);
        $lines = [];
        $included = [];

        if ($requestLine !== '') {
            $included[] = self::PART_REQUEST_LINE;
            $status = $occurrence['statusCode'] ?? null;
            $lines[] = '- Request: ' . Markdown::inlineCode($requestLine) . (is_int($status) ? ' (status ' . $status . ')' : '');
        }

        if ($request === null) {
            return ['lines' => $lines, 'included' => $included];
        }

        $headers = [];
        $stored = is_array($request['headers'] ?? null) ? $request['headers'] : [];

        foreach (array_slice($stored, 0, self::MAX_HEADERS, true) as $name => $value) {
            $name = mb_substr(str_replace(["\r", "\n", ':'], '', (string)$name), 0, self::MAX_HEADER_NAME);
            $value = mb_substr(str_replace(["\r", "\n"], ' ', Redactor::header($name, is_scalar($value) ? (string)$value : '')), 0, self::MAX_HEADER_VALUE);
            $headers[] = $name . ': ' . $value;
        }

        if ($headers !== []) {
            $included[] = self::PART_REQUEST_HEADERS;
            array_push($lines, '', 'Headers:', '', Markdown::fence(implode("\n", $headers)));

            if (count($stored) > self::MAX_HEADERS) {
                $lines[] = sprintf('(%d more headers)', count($stored) - self::MAX_HEADERS);
            }
        }

        $body = is_string($request['bodyText'] ?? null) ? trim($request['bodyText']) : '';

        if ($body !== '') {
            $included[] = self::PART_REQUEST_BODY;
            array_push($lines, '', 'Body:', '', Markdown::fence(mb_substr($body, 0, self::MAX_BODY)));
        }

        return ['lines' => $lines, 'included' => $included];
    }

    /**
     * Returns the path and query of a URL with credential values and email addresses masked.
     *
     * @param string $url The stored URL.
     * @return string An empty string when there is no path.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _target(string $url): string
    {
        if ($url === '') {
            return '';
        }

        $parts = parse_url(RequestSnapshot::maskUrl($url));

        if (!is_array($parts)) {
            return '';
        }

        $target = ($parts['path'] ?? '') . (isset($parts['query']) ? '?' . $parts['query'] : '');

        return SensitiveText::blankEmails($target);
    }

    /**
     * Returns the environment lines: the given environment when one was recorded, otherwise this install's.
     *
     * Browser and OS names are left out; they say nothing about the cause and
     * the prompt leaves the site.
     *
     * @param array<string, mixed>|null $context The recorded environment.
     * @param bool $forMcp Whether the text is an MCP report.
     * @return string[]
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _environment(?array $context, bool $forMcp): array
    {
        $version = ($context['craftVersion'] ?? null) ?: Craft::$app->getVersion();
        $edition = ($context['craftEdition'] ?? null) ?: Craft::$app->edition->name;

        $lines = [
            sprintf('- Craft CMS %s (%s)', $version, $edition),
            '- PHP ' . (($context['phpVersion'] ?? null) ?: PHP_VERSION),
        ];

        $requestType = $context['requestType'] ?? null;

        if (is_string($requestType) && isset(self::REQUEST_TYPE_LABELS[$requestType])) {
            $lines[] = '- Request type: ' . self::REQUEST_TYPE_LABELS[$requestType];
        }

        if (($context['isLivePreview'] ?? false) === true) {
            $lines[] = '- Live preview: yes';
        }

        $job = $context['job'] ?? null;

        if (is_array($job) && is_string($job['class'] ?? null)) {
            $line = '- Queue job: ' . Markdown::inlineCode($job['class']);

            if (is_string($job['description'] ?? null) && $job['description'] !== '') {
                $line .= ' ' . Markdown::inlineCode($this->_maskText($job['description'], $forMcp));
            }

            $lines[] = $line . (is_int($job['attempt'] ?? null) && $job['attempt'] > 0 ? ', attempt ' . $job['attempt'] : '');
        }

        $command = $context['command'] ?? null;

        if (is_array($command) && is_string($command['route'] ?? null)) {
            $arguments = is_array($command['arguments'] ?? null) ? $command['arguments'] : [];
            $lines[] = '- Console command: ' . Markdown::inlineCode(SensitiveText::blankEmails(trim($command['route'] . ' ' . implode(' ', array_map('strval', $arguments)))));
        }

        return $lines;
    }

    /**
     * Returns the impact lines: occurrences, signed-in users, occurrences by visitor type for web errors, and pages.
     *
     * @param int $errorId The error ID.
     * @param int $count The error's total occurrences.
     * @param string $source The error's source.
     * @return string[]
     * @throws InvalidConfigException If the inbox service cannot be created.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _impactLines(int $errorId, int $count, string $source): array
    {
        $inbox = Hiccup::getInstance()->getInbox();
        $windows = $inbox->getWindowCounts($errorId);
        $summary = $inbox->getSummary($errorId);

        $lines = [sprintf(
            '- Occurrences: %d (%d today, %d in the last 7 days, %d in the last %d days, UTC days)',
            $count,
            $windows['day']['count'],
            $windows['week']['count'],
            $windows['month']['count'],
            $windows['month']['days'],
        )];

        if ($summary === []) {
            return $lines;
        }

        $lines[] = '- Signed-in users: ' . $summary['users']['count'];
        $visitors = $summary['users']['visitors'];

        if ($source === 'web' || $visitors['people'] + $visitors['bots'] > 0) {
            $parts = [];

            foreach (self::VISITOR_LABELS as $key => $label) {
                if (($visitors[$key] ?? 0) > 0) {
                    $parts[] = $label . ' ' . $visitors[$key];
                }
            }

            $lines[] = '- Occurrences by visitor type: ' . implode(', ', $parts);
        }

        if ($summary['urls']['count'] > 0) {
            $lines[] = '- Pages: ' . $summary['urls']['count'] . ($summary['urls']['capped'] ? ' or more' : '');
        }

        return $lines;
    }

    /**
     * Returns the handle and version of every enabled plugin.
     *
     * @return array<string, string> Versions keyed by handle, by handle.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _plugins(): array
    {
        $plugins = [];

        foreach (Craft::$app->getPlugins()->getAllPluginInfo() as $handle => $info) {
            if (($info['isEnabled'] ?? false) !== true) {
                continue;
            }

            $plugins[(string)$handle] = (string)($info['version'] ?? '');
        }

        ksort($plugins);

        return $plugins;
    }

    /**
     * Returns how a frame's caller reads after its location, or an empty string.
     *
     * @param array<string, mixed> $frame The frame.
     * @return string
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _caller(array $frame): string
    {
        if (($frame['headline'] ?? false) === true) {
            return ' (where it was thrown)';
        }

        $function = (string)($frame['function'] ?? '');

        if ($function === '') {
            return '';
        }

        $class = (string)($frame['class'] ?? '');

        return ' in ' . Markdown::inlineCode(($class !== '' ? $class . '->' : '') . $function . '()');
    }

    /**
     * Lays out code lines with their numbers, marking the frame's own line.
     *
     * @param array<int, string> $context Code lines keyed by line number.
     * @param int $line The frame's line.
     * @return string
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _codeBlock(array $context, int $line): string
    {
        if ($context === []) {
            return '';
        }

        $width = strlen((string)max(array_keys($context)));
        $rows = [];

        foreach ($context as $number => $text) {
            $rows[] = sprintf('%s %' . $width . 'd | %s', $number === $line ? '>' : ' ', $number, $text);
        }

        return implode("\n", $rows);
    }

    /**
     * Returns text on one line that cannot start a Markdown block.
     *
     * @param string $text The text.
     * @return string
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _plainLine(string $text): string
    {
        $text = trim((string)preg_replace('/\s+/u', ' ', $text));

        return (string)preg_replace('/^([#>|`~=*+-]|\d+[.)])/', '\\\\$1', $text);
    }
}
