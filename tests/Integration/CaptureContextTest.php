<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

use craft\console\Request as ConsoleRequest;
use craft\db\Query;
use craft\events\ExceptionEvent;
use craft\helpers\Db;
use craft\queue\BaseJob;
use johnhenry\hiccup\capture\Craft5Capture;
use johnhenry\hiccup\Hiccup;
use johnhenry\hiccup\records\ErrorRecord;
use johnhenry\hiccup\records\OccurrenceRecord;
use johnhenry\hiccupcore\Source;
use yii\caching\ArrayCache;
use yii\queue\ExecEvent;
use yii\queue\JobInterface;

// Each exception below is constructed on its own line, because the fingerprint
// is the class, file and line: two tests sharing a line would share an error.

beforeEach(function() {
    $cache = Craft::$app->getCache();
    expect($cache)->toBeInstanceOf(ArrayCache::class);
    $cache->flush();

    Hiccup::getInstance()->getRecorder()->getStore()->db = Craft::$app->getDb();
});

afterEach(function() {
    Hiccup::getInstance()->getRecorder()->getStore()->db = null;
});

/**
 * Returns the newest stored occurrence of an error, as the inbox reads it.
 *
 * @param int $errorId The error ID.
 * @return array<string, mixed>
 */
function captureContextOccurrence(int $errorId): array
{
    $occurrenceId = (int)(new Query())
        ->select(['id'])
        ->from(OccurrenceRecord::tableName())
        ->where(['errorId' => $errorId])
        ->orderBy(['id' => SORT_DESC])
        ->scalar();

    $occurrence = Hiccup::getInstance()->getInbox()->getOccurrence($errorId, $occurrenceId, false);
    expect($occurrence)->toBeArray();

    return $occurrence;
}

/**
 * Returns the ID of the only stored error.
 *
 * @return int
 */
function captureContextErrorId(): int
{
    $ids = (new Query())->select(['id'])->from(ErrorRecord::tableName())->column();
    expect($ids)->toHaveCount(1);

    return (int)$ids[0];
}

/**
 * Captures a console exception while the given request is the app's, and returns the stored context.
 *
 * Asserts that the error was recorded.
 *
 * @param ConsoleRequest $request The console request.
 * @return array<string, mixed>
 */
function captureContextConsole(ConsoleRequest $request): array
{
    $original = Craft::$app->getRequest();
    Craft::$app->set('request', $request);

    try {
        (new Craft5Capture())->handleConsoleException(new ExceptionEvent([
            'exception' => new RuntimeException('command failed'),
        ]));
    } finally {
        Craft::$app->set('request', $original);
    }

    return captureContextOccurrence(captureContextErrorId())['context'];
}

it('stores the chain on the occurrence and the error', function() {
    $e = new RuntimeException('outer', 0, new LogicException('the cause'));

    $id = Hiccup::getInstance()->getRecorder()->capture($e, Source::WEB);

    $occurrence = captureContextOccurrence($id);
    $error = Hiccup::getInstance()->getInbox()->getError($id);

    expect($occurrence['chain'])->toHaveCount(1)
        ->and($occurrence['chain'][0]['class'])->toBe(LogicException::class)
        ->and($occurrence['chain'][0]['message'])->toBe('the cause')
        ->and($occurrence['chain'][0]['file'])->toBe('plugins/craft-hiccup/tests/Integration/CaptureContextTest.php')
        ->and($error['lastChain'])->toBe($occurrence['chain']);
});

it('stores no chain for a single exception', function() {
    $id = Hiccup::getInstance()->getRecorder()->capture(new RuntimeException('alone'), Source::WEB);

    $row = (new Query())->from(OccurrenceRecord::tableName())->where(['errorId' => $id])->one();

    expect($row['chain'])->toBeNull()
        ->and(captureContextLastChain($id))->toBeNull()
        ->and(captureContextOccurrence($id)['chain'])->toBe([]);
});

it('stores the queue job class, description and attempt', function() {
    $job = new class(['description' => 'Resave entries']) extends BaseJob {
        /**
         * @inheritdoc
         */
        public function execute($queue): void
        {
        }
    };

    (new Craft5Capture())->handleQueueError(new ExecEvent([
        'job' => $job,
        'id' => '42',
        'attempt' => 2,
        'retry' => false,
        'error' => new RuntimeException('job failed'),
    ]));

    $ctx = captureContextOccurrence(captureContextErrorId())['context'];

    expect($ctx['job'])->toMatchArray([
        'class' => $job::class,
        'description' => 'Resave entries',
        'attempt' => 2,
        'id' => '42',
    ])
        ->and($ctx['command'])->toBeNull();
});

it('stores the console route with credential options masked', function() {
    $ctx = captureContextConsole(new ConsoleRequest([
        'params' => ['mailer/send', '--api-key=abc', 'list-7', '--password', 'hunter2', '--verbose'],
    ]));

    expect($ctx['command'])->toBe([
        'route' => 'mailer/send',
        'arguments' => ['--api-key=[masked]', 'list-7', '--password', '[masked]', '--verbose'],
    ])
        ->and($ctx['job'])->toBeNull();
});

it('masks every positional argument when the action is named for a credential', function() {
    $ctx = captureContextConsole(new ConsoleRequest([
        'params' => ['users/set-password', 'admin', 'hunter2', '--verbose', '--site=main'],
    ]));

    expect($ctx['command'])->toBe([
        'route' => 'users/set-password',
        'arguments' => ['[masked]', '[masked]', '--verbose', '--site=main'],
    ]);
});

it('redacts URLs in arguments and option values', function() {
    $ctx = captureContextConsole(new ConsoleRequest([
        'params' => ['sync/run', '--dsn=mysql://root:secret@db/craft', 'https://a.test/feed?token=abc&page=2'],
    ]));

    expect($ctx['command']['arguments'])->toBe([
        '--dsn=mysql://root:%5Bmasked%5D@db/craft',
        'https://a.test/feed?token=%5Bmasked%5D&page=2',
    ]);
});

it('blanks email addresses in option values and positional arguments', function() {
    $ctx = captureContextConsole(new ConsoleRequest([
        'params' => ['users/sync', '--email=jane@example.com', 'john.doe@example.co.uk', 'no address here'],
    ]));

    expect($ctx['command']['arguments'])->toBe(['--email=[email]', '[email]', 'no address here']);
});

it('takes the route from the first parameter that is not an option', function() {
    $ctx = captureContextConsole(new ConsoleRequest([
        'params' => ['--interactive=0', 'mailer/send', 'list-7'],
    ]));

    expect($ctx['command'])->toBe([
        'route' => 'mailer/send',
        'arguments' => ['--interactive=0', 'list-7'],
    ]);
});

it('masks the value after a credential option even when it starts with a dash', function() {
    $ctx = captureContextConsole(new ConsoleRequest([
        'params' => ['mailer/send', '--password', '-starts-with-dash'],
    ]));

    expect($ctx['command']['arguments'])->toBe(['--password', '[masked]']);
});

it('keeps short options as given', function() {
    $ctx = captureContextConsole(new ConsoleRequest([
        'params' => ['mailer/send', '-p', 'value'],
    ]));

    expect($ctx['command']['arguments'])->toBe(['-p', 'value']);
});

it('keeps 20 arguments and counts the rest', function() {
    $params = ['mailer/send'];

    for ($i = 1; $i <= 25; $i++) {
        $params[] = "arg-$i";
    }

    $ctx = captureContextConsole(new ConsoleRequest(['params' => $params]));
    $arguments = $ctx['command']['arguments'];

    expect($arguments)->toHaveCount(Craft5Capture::MAX_COMMAND_ARGUMENTS + 1)
        ->and($arguments[19])->toBe('arg-20')
        ->and($arguments[20])->toBe('(5 more)');
});

it('records the console exception without a command when reading the request throws', function() {
    $ctx = captureContextConsole(new class() extends ConsoleRequest {
        /**
         * @inheritdoc
         */
        public function getParams()
        {
            throw new RuntimeException('argv is broken');
        }
    });

    expect($ctx['command'])->toBeNull();
});

it('keeps the job without a description when the description throws', function() {
    $job = new class() extends BaseJob {
        /**
         * @inheritdoc
         */
        public function execute($queue): void
        {
        }

        /**
         * @inheritdoc
         */
        public function getDescription(): ?string
        {
            throw new RuntimeException('description is broken');
        }
    };

    (new Craft5Capture())->handleQueueError(new ExecEvent([
        'job' => $job,
        'attempt' => 1,
        'retry' => false,
        'error' => new RuntimeException('job failed while describing'),
    ]));

    expect(captureContextOccurrence(captureContextErrorId())['context']['job'])->toMatchArray([
        'class' => $job::class,
        'description' => null,
        'attempt' => 1,
    ]);
});

it('stores a null description for a job that is not a BaseJob', function() {
    $job = new class() implements JobInterface {
        /**
         * @inheritdoc
         */
        public function execute($queue)
        {
        }
    };

    (new Craft5Capture())->handleQueueError(new ExecEvent([
        'job' => $job,
        'attempt' => 3,
        'retry' => false,
        'error' => new RuntimeException('plain job failed'),
    ]));

    expect(captureContextOccurrence(captureContextErrorId())['context']['job'])->toBe([
        'class' => $job::class,
        'description' => null,
        'attempt' => 3,
        'id' => null,
    ]);
});

it('records the console exception without a command when the request is not a console request', function() {
    (new Craft5Capture())->handleConsoleException(new ExceptionEvent([
        'exception' => new RuntimeException('no console request'),
    ]));

    expect(captureContextOccurrence(captureContextErrorId())['context']['command'])->toBeNull();
});

it('reads the blamed plugin version from the occurrence context', function() {
    $inbox = Hiccup::getInstance()->getInbox();

    expect($inbox->pluginVersion('seomatic', ['plugins' => ['seomatic' => '5.1.3']]))->toBe('5.1.3')
        ->and($inbox->pluginVersion('module:services', ['plugins' => []]))->toBeNull()
        ->and($inbox->pluginVersion(null, ['plugins' => ['seomatic' => '5.1.3']]))->toBeNull()
        ->and($inbox->pluginVersion('seomatic', null))->toBeNull()
        ->and($inbox->pluginVersion('seomatic', ['plugins' => []]))->toBeNull();
});

it('reads errors recorded before the chain existed', function() {
    $id = Hiccup::getInstance()->getRecorder()->capture(new RuntimeException('older', 0, new LogicException('cause')), Source::WEB);

    Db::update(OccurrenceRecord::tableName(), ['chain' => null], ['errorId' => $id]);
    Db::update(ErrorRecord::tableName(), ['lastChain' => null], ['id' => $id]);

    expect(captureContextOccurrence($id)['chain'])->toBe([])
        ->and(Hiccup::getInstance()->getInbox()->getError($id)['lastChain'])->toBe([]);
});

/**
 * Returns the raw `lastChain` column of an error.
 *
 * @param int $id The error ID.
 * @return string|null
 */
function captureContextLastChain(int $id): ?string
{
    $value = (new Query())->select(['lastChain'])->from(ErrorRecord::tableName())->where(['id' => $id])->scalar();

    return $value === null || $value === false ? null : (string)$value;
}
