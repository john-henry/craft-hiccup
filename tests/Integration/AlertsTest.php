<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

use craft\db\Query;
use craft\db\Table;
use craft\helpers\App;
use craft\helpers\Db;
use craft\helpers\Json;
use craft\helpers\UrlHelper;
use craft\mail\Mailer;
use craft\mail\Message;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use johnhenry\hiccup\Hiccup;
use johnhenry\hiccup\jobs\SendAlerts;
use johnhenry\hiccup\records\ActivityRecord;
use johnhenry\hiccup\records\ErrorRecord;
use johnhenry\hiccup\records\OccurrenceRecord;
use johnhenry\hiccup\services\Alerts;
use johnhenry\hiccup\services\Inbox;
use johnhenry\hiccup\storage\DbErrorStore;
use johnhenry\hiccupcore\AlertMessage;
use johnhenry\hiccupcore\SlackMessage;
use johnhenry\hiccupcore\Source;
use johnhenry\hiccupcore\Status;
use yii\base\Event;
use yii\log\Logger;

/**
 * @var Message[] The messages the mailer was asked to send.
 */
$GLOBALS['alertsTestSent'] = [];

beforeEach(function() {
    $GLOBALS['alertsTestSent'] = [];

    $mailer = Craft::$app->getMailer();
    $mailer->useFileTransport = true;
    $mailer->fileTransportPath = sys_get_temp_dir() . '/hiccup-alerts-test';

    Event::on(Mailer::class, Mailer::EVENT_BEFORE_SEND, $GLOBALS['alertsTestHandler'] = function($event) {
        $GLOBALS['alertsTestSent'][] = $event->message;
    });

    Hiccup::getInstance()->getSettings()->alertRecipients = 'ops@example.test, dev@example.test';

    // The cache is in-process and outlives each test, so a follow-up run one
    // test queued would stop the next from queueing its own.
    Craft::$app->getCache()->delete((new ReflectionClassConstant(Alerts::class, 'RETRY_CACHE_KEY'))->getValue());

    // The logger flushes its buffer every 1000 messages, which would empty it between a warning and
    // the assertion that reads it, depending on how many messages earlier tests left behind.
    $GLOBALS['alertsTestFlushInterval'] = Craft::getLogger()->flushInterval;
    Craft::getLogger()->flushInterval = PHP_INT_MAX;
});

afterEach(function() {
    Event::off(Mailer::class, Mailer::EVENT_BEFORE_SEND, $GLOBALS['alertsTestHandler']);
    Craft::$app->getMailer()->useFileTransport = false;
    Craft::getLogger()->flushInterval = $GLOBALS['alertsTestFlushInterval'];

    alertsTestResetQueued();
});

/**
 * Clears the flag that stops a second alert job being queued in one request.
 *
 * @return void
 */
function alertsTestResetQueued(): void
{
    (new ReflectionProperty(Alerts::class, '_queuedJobId'))->setValue(null, null);
}

/**
 * Inserts an error row waiting for an alert.
 *
 * @param array<string, mixed> $overrides Column values that replace the defaults.
 * @return int The error's ID.
 */
function alertsTestError(array $overrides = []): int
{
    $now = Db::prepareDateForDb(new DateTime());

    Db::insert(ErrorRecord::tableName(), $overrides + [
        'fingerprint' => sha1(uniqid('', true)),
        'class' => 'RuntimeException',
        'message' => 'Boom',
        'file' => '/app/src/Thing.php',
        'line' => 12,
        'source' => 'web',
        'environment' => 'test',
        'status' => Status::UNRESOLVED,
        'count' => 3,
        'userCount' => 2,
        'anonymousCount' => 1,
        'firstSeen' => $now,
        'lastSeen' => $now,
        'alertPending' => true,
        'dateCreated' => $now,
        'dateUpdated' => $now,
        'uid' => craft\helpers\StringHelper::UUID(),
    ]);

    return (int)Craft::$app->getDb()->getLastInsertID();
}

/**
 * Returns an error row.
 *
 * @param int $id The error's ID.
 * @return array<string, mixed>
 */
function alertsTestRow(int $id): array
{
    return (new Query())->from(ErrorRecord::tableName())->where(['id' => $id])->one();
}

/**
 * Returns the warnings logged under the plugin's category.
 *
 * @return string[]
 */
function alertsTestWarnings(): array
{
    $warnings = [];

    foreach (Craft::getLogger()->messages as $message) {
        if ($message[1] === Logger::LEVEL_WARNING && $message[2] === 'hiccup') {
            $warnings[] = (string)$message[0];
        }
    }

    return $warnings;
}

/**
 * Returns the delay of each queued alert job, oldest first.
 *
 * @return int[]
 */
function alertsTestJobDelays(): array
{
    return array_map('intval', (new Query())
        ->select(['delay'])
        ->from(Table::QUEUE)
        ->where(['like', 'job', 'SendAlerts'])
        ->orderBy(['id' => SORT_ASC])
        ->column());
}

it('leaves personal data out of alert emails', function() {
    $id = alertsTestError([
        'class' => 'App\\NotFound',
        'message' => 'User jane@example.com not found',
        'url' => 'https://example.test/account/jane',
        'userCount' => 4,
    ]);

    expect(Hiccup::getInstance()->getAlerts()->sendPending())->toBe(1);

    $sent = $GLOBALS['alertsTestSent'];
    expect($sent)->toHaveCount(1);

    $body = $sent[0]->getSymfonyEmail()->getTextBody();
    expect($body)->toContain('App\\NotFound')
        ->toContain("\nRecorded impact: 3 occurrences · 4 signed-in users\n")
        ->toContain("hiccup/errors/$id")
        ->not->toContain('jane@example.com')
        ->not->toContain('not found')
        ->not->toContain('/account/jane');

    $to = array_map(fn($a) => $a->getAddress(), $sent[0]->getSymfonyEmail()->getTo());
    expect($to)->toBe(['ops@example.test', 'dev@example.test']);
    $email = $sent[0]->getSymfonyEmail();
    $everything = $email->getSubject() . "\n" . $email->getHeaders()->toString() . "\n" . $email->getHtmlBody();
    expect($email->getSubject())->toEndWith('] New error: Not found')
        ->and($everything)->not->toContain('jane@example.com')
        ->not->toContain('not found')
        ->not->toContain('/account/jane');
});

it('heads the HTML alert with the class heading, never the message, and cuts a stored anonymous class', function() {
    alertsTestError(['class' => 'GuzzleHttp\\Exception\\ConnectException', 'message' => 'cURL error 7 for https://api.example.test']);
    alertsTestError(['class' => "class@anonymous\0/path/to/file.php:12\$0", 'message' => 'Anonymous boom']);

    expect(Hiccup::getInstance()->getAlerts()->sendPending())->toBe(2);

    $emails = array_map(fn(Message $message) => $message->getSymfonyEmail(), $GLOBALS['alertsTestSent']);
    $html = array_map(fn($email) => (string)$email->getHtmlBody(), $emails);
    $everything = implode("\n", array_map(fn($email) => $email->getSubject() . "\n" . $email->getTextBody() . "\n" . $email->getHtmlBody(), $emails));

    // The HTML breaks the full class at each separator with <wbr>, so the class is read from the text.
    expect($html[0])->toContain('>Connect exception</h1>')
        ->toContain('ConnectException</p>')
        ->not->toContain('cURL error')
        ->and($emails[0]->getTextBody())->toContain('GuzzleHttp\\Exception\\ConnectException')
        ->and($html[1])->toContain('class@anonymous')
        ->and($everything)->not->toContain('/path/to/file.php')
        ->not->toContain("\0")
        ->not->toContain('Anonymous boom');
});

it('sends one alert per cooldown', function() {
    $id = alertsTestError();
    $alerts = Hiccup::getInstance()->getAlerts();

    expect($alerts->sendPending())->toBe(1);

    $row = alertsTestRow($id);
    expect((bool)$row['alertPending'])->toBeFalse()
        ->and($row['lastAlertedAt'])->not->toBeNull();

    // Recurs inside the cooldown: stays pending, nothing sent.
    Db::update(ErrorRecord::tableName(), ['alertPending' => true], ['id' => $id]);
    expect($alerts->sendPending())->toBe(0)
        ->and((bool)alertsTestRow($id)['alertPending'])->toBeTrue();

    // Cooldown over: sent again.
    Db::update(ErrorRecord::tableName(), [
        'lastAlertedAt' => Db::prepareDateForDb(new DateTime('-61 minutes')),
    ], ['id' => $id]);
    expect($alerts->sendPending())->toBe(1)
        ->and($GLOBALS['alertsTestSent'])->toHaveCount(2);
});

it('keeps alerts pending with no recipients', function() {
    Hiccup::getInstance()->getSettings()->alertRecipients = ' , not-an-email';
    $id = alertsTestError();

    expect(Hiccup::getInstance()->getAlerts()->sendPending())->toBe(0)
        ->and($GLOBALS['alertsTestSent'])->toBe([])
        ->and((bool)alertsTestRow($id)['alertPending'])->toBeTrue()
        ->and(array_filter(alertsTestWarnings(), fn($w) => str_contains($w, 'recipient')))->toHaveCount(1);
});

it('lists only valid recipients', function() {
    Hiccup::getInstance()->getSettings()->alertRecipients = 'a@example.test, nope,, b@example.test ';

    expect(Hiccup::getInstance()->getAlerts()->recipients())->toBe(['a@example.test', 'b@example.test']);
});

it('processes at most 50 errors per run, oldest first', function() {
    $ids = [];

    for ($i = 0; $i < 52; $i++) {
        $ids[] = alertsTestError(['lastSeen' => Db::prepareDateForDb(new DateTime("-$i minutes"))]);
    }

    expect(Hiccup::getInstance()->getAlerts()->sendPending())->toBe(50);

    // The two most recent are left for the next run.
    expect((bool)alertsTestRow($ids[0])['alertPending'])->toBeTrue()
        ->and((bool)alertsTestRow($ids[1])['alertPending'])->toBeTrue()
        ->and((bool)alertsTestRow($ids[51])['alertPending'])->toBeFalse();
});

// Every alert goes to the same recipients through the same transport, so a
// mailer that won't send one would fail the rest of the batch too.
it('leaves an error pending when the mailer will not send it, sends no more email that run, and queues a follow-up run', function() {
    $first = alertsTestError(['lastSeen' => Db::prepareDateForDb(new DateTime('-2 minutes'))]);
    $second = alertsTestError(['lastSeen' => Db::prepareDateForDb(new DateTime('-1 minute'))]);
    $before = alertsTestJobDelays();

    $calls = 0;
    $fail = function($event) use (&$calls) {
        $calls++;
        $event->isValid = false;
    };
    Event::on(Mailer::class, Mailer::EVENT_BEFORE_SEND, $fail);

    $sent = Hiccup::getInstance()->getAlerts()->sendPending();
    Event::off(Mailer::class, Mailer::EVENT_BEFORE_SEND, $fail);

    expect($sent)->toBe(0)
        ->and($calls)->toBe(1)
        ->and((bool)alertsTestRow($first)['alertPending'])->toBeTrue()
        ->and((bool)alertsTestRow($second)['alertPending'])->toBeTrue()
        ->and(alertsTestRow($first)['lastAlertedAt'])->toBeNull()
        ->and(alertsTestWarnings())->toContain("The mailer did not send the alert for error $first, so the run sends no more email.")
        ->and(array_slice(alertsTestJobDelays(), count($before)))->toBe([Alerts::RETRY_DELAY]);
});

it('queues a follow-up run after a full batch, and only one while it waits', function() {
    for ($i = 0; $i < 51; $i++) {
        alertsTestError(['lastSeen' => Db::prepareDateForDb(new DateTime("-$i minutes"))]);
    }

    $before = alertsTestJobDelays();
    $alerts = Hiccup::getInstance()->getAlerts();

    expect($alerts->sendPending())->toBe(50)
        ->and(array_slice(alertsTestJobDelays(), count($before)))->toBe([Alerts::RETRY_DELAY]);

    for ($i = 0; $i < 50; $i++) {
        alertsTestError();
    }

    expect($alerts->sendPending())->toBe(50)
        ->and(array_slice(alertsTestJobDelays(), count($before)))->toBe([Alerts::RETRY_DELAY]);
});

it('queues no follow-up run when the batch was not full and nothing stopped', function() {
    alertsTestError();
    $before = alertsTestJobDelays();

    expect(Hiccup::getInstance()->getAlerts()->sendPending())->toBe(1)
        ->and(alertsTestJobDelays())->toBe($before);
});

it('makes the error link absolute', function() {
    alertsTestError();
    Hiccup::getInstance()->getAlerts()->sendPending();

    expect($GLOBALS['alertsTestSent'][0]->getSymfonyEmail()->getTextBody())->toMatch('~https?://\S+/hiccup/errors/\d+~');
});

it('uses the control panel base URL when it is absolute', function() {
    $general = Craft::$app->getConfig()->getGeneral();
    $previous = $general->baseCpUrl;
    $general->baseCpUrl = 'https://cp.example.test';

    try {
        $id = alertsTestError();
        Hiccup::getInstance()->getAlerts()->sendPending();
    } finally {
        $general->baseCpUrl = $previous;
    }

    expect($GLOBALS['alertsTestSent'][0]->getSymfonyEmail()->getTextBody())
        ->toContain("https://cp.example.test/{$general->cpTrigger}/hiccup/errors/$id");
});

it('puts the primary site host in front of a relative control panel URL', function() {
    $host = UrlHelper::hostInfo((string)Craft::$app->getSites()->getPrimarySite()->getBaseUrl());
    $alerts = Hiccup::getInstance()->getAlerts();

    expect($host)->toStartWith('http')
        ->and($alerts->absolutise('/admin/hiccup/errors/7'))->toBe("$host/admin/hiccup/errors/7")
        ->and($alerts->absolutise('https://cp.example.test/admin/x'))->toBe('https://cp.example.test/admin/x');
});

it('does not send an alert another run has already claimed', function() {
    $first = alertsTestError(['lastSeen' => Db::prepareDateForDb(new DateTime('-2 minutes'))]);
    $second = alertsTestError(['lastSeen' => Db::prepareDateForDb(new DateTime('-1 minute'))]);

    // Another run claims the second error while this one is sending the first.
    $claim = function() use ($second) {
        Db::update(ErrorRecord::tableName(), ['alertPending' => false], ['id' => $second]);
    };
    Event::on(Mailer::class, Mailer::EVENT_BEFORE_SEND, $claim);

    $sent = Hiccup::getInstance()->getAlerts()->sendPending();
    Event::off(Mailer::class, Mailer::EVENT_BEFORE_SEND, $claim);

    expect($sent)->toBe(1)
        ->and($GLOBALS['alertsTestSent'])->toHaveCount(1)
        ->and((bool)alertsTestRow($first)['alertPending'])->toBeFalse()
        ->and(alertsTestRow($second)['lastAlertedAt'])->toBeNull();
});

it('restores the previous alert time when a mail fails', function() {
    $last = Db::prepareDateForDb(new DateTime('-90 minutes'));
    $id = alertsTestError(['lastAlertedAt' => $last]);

    $fail = function($event) {
        $event->isValid = false;
    };
    Event::on(Mailer::class, Mailer::EVENT_BEFORE_SEND, $fail);
    Hiccup::getInstance()->getAlerts()->sendPending();
    Event::off(Mailer::class, Mailer::EVENT_BEFORE_SEND, $fail);

    $row = alertsTestRow($id);
    expect((bool)$row['alertPending'])->toBeTrue()
        ->and($row['lastAlertedAt'])->toBe($last);
});

it('schedules a delayed run for errors held back by the cooldown', function() {
    $id = alertsTestError([
        'lastAlertedAt' => Db::prepareDateForDb(new DateTime('-10 minutes')),
    ]);
    $jobs = fn() => (new Query())->from(Table::QUEUE)->where(['like', 'job', 'SendAlerts'])->all();
    $before = count($jobs());

    expect(Hiccup::getInstance()->getAlerts()->sendPending())->toBe(0);

    $after = $jobs();
    expect($after)->toHaveCount($before + 1)
        ->and((bool)alertsTestRow($id)['alertPending'])->toBeTrue();

    $delay = (int)end($after)['delay'];
    expect($delay)->toBeGreaterThan(49 * 60)->toBeLessThanOrEqual(50 * 60);
});

it('schedules no delayed run when nothing is held back', function() {
    alertsTestError();
    $count = fn() => (new Query())->from(Table::QUEUE)->where(['like', 'job', 'SendAlerts'])->count();
    $before = $count();

    Hiccup::getInstance()->getAlerts()->sendPending();

    expect($count())->toBe($before);
});

it('queues an alert job for a new error, once per request', function() {
    $recorder = Hiccup::getInstance()->getRecorder();
    $recorder->getStore()->db = Craft::$app->getDb();
    $queue = Craft::$app->getQueue();
    $before = $queue->getTotalJobs();

    $recorder->capture(new RuntimeException('Alert one'), Source::WEB);
    $afterFirst = $queue->getTotalJobs();
    $recorder->capture(new LogicException('Alert two'), Source::WEB);
    $afterSecond = $queue->getTotalJobs();
    $recorder->getStore()->db = null;

    expect($afterFirst)->toBe($before + 1)
        ->and($afterSecond)->toBe($afterFirst);
});

it('queues the alert job outside the transaction the request has open, so a rollback keeps it', function() {
    // The test itself runs in a transaction on the app's connection, as a failing save would.
    $db = Craft::$app->getDb();
    expect($db->getTransaction())->not->toBeNull();

    $other = Craft::createObject(App::dbConfig());
    $transaction = $other->beginTransaction();
    $store = Hiccup::getInstance()->getRecorder()->getStore();
    $store->db = $other;
    $count = fn($connection) => (int)(new Query())->from(Table::QUEUE)->where(['like', 'job', 'SendAlerts'])->count('*', $connection);
    $before = [$count($db), $count($other)];

    try {
        Hiccup::getInstance()->getRecorder()->capture(new RuntimeException('Mid-save one'), Source::WEB);
        Hiccup::getInstance()->getRecorder()->capture(new LogicException('Mid-save two'), Source::WEB);

        expect($count($other))->toBe($before[1] + 1)
            ->and($count($db))->toBe($before[0])
            ->and(Craft::$app->getQueue()->db)->toBe($db);
    } finally {
        $store->db = null;
        $transaction->rollBack();
        $other->close();
    }
});

it('queues another alert job once the last one has been picked up, across jobs in one process', function() {
    $recorder = Hiccup::getInstance()->getRecorder();
    $recorder->getStore()->db = Craft::$app->getDb();
    $queue = Craft::$app->getQueue();
    $before = $queue->getTotalJobs();
    $jobIds = static fn() => (new Query())
        ->select(['id'])
        ->from(Table::QUEUE)
        ->where(['like', 'description', 'alert'])
        ->column();
    $known = $jobIds();

    try {
        // A long-lived worker records a new error in each of three jobs. Between
        // them another process picks up and runs the alert job it queued.
        $recorder->capture(new RuntimeException('Worker job one'), Source::QUEUE);
        $recorder->capture(new RuntimeException('Worker job one, second error'), Source::QUEUE);
        expect($queue->getTotalJobs())->toBe($before + 1);

        foreach (array_diff($jobIds(), $known) as $id) {
            $queue->release((string)$id);
        }

        $recorder->capture(new RuntimeException('Worker job two'), Source::QUEUE);
        expect($queue->getTotalJobs())->toBe($before + 1);

        foreach (array_diff($jobIds(), $known) as $id) {
            $queue->release((string)$id);
        }

        $recorder->capture(new LogicException('Worker job three'), Source::QUEUE);
        expect($queue->getTotalJobs())->toBe($before + 1);
    } finally {
        $recorder->getStore()->db = null;
    }
});

it('queues nothing for a repeat occurrence or without recipients', function() {
    $recorder = Hiccup::getInstance()->getRecorder();
    $recorder->getStore()->db = Craft::$app->getDb();
    $queue = Craft::$app->getQueue();

    Hiccup::getInstance()->getSettings()->alertRecipients = '';
    $before = $queue->getTotalJobs();
    $recorder->capture(new RuntimeException('No recipients'), Source::WEB);
    expect($queue->getTotalJobs())->toBe($before);

    Hiccup::getInstance()->getSettings()->alertRecipients = 'ops@example.test';
    $repeat = static fn() => $recorder->capture(new RuntimeException('Repeat'), Source::WEB);
    $repeat();
    alertsTestResetQueued();
    $before = $queue->getTotalJobs();
    $repeat();
    $recorder->getStore()->db = null;

    expect($queue->getTotalJobs())->toBe($before);
});

it('runs the alert job', function() {
    alertsTestError();

    (new SendAlerts())->execute(Craft::$app->getQueue());

    expect($GLOBALS['alertsTestSent'])->toHaveCount(1);
});

it('sends an HTML part and a text part that both carry the four action links and no personal data', function() {
    $id = alertsTestError([
        'class' => 'App\\NotFound',
        'message' => 'User jane@example.com not found, phone 0851234567',
        'url' => 'https://example.test/account/jane?email=jane@example.com',
    ]);
    Db::insert(OccurrenceRecord::tableName(), [
        'errorId' => $id,
        'occurredAt' => Db::prepareDateForDb(new DateTime()),
        'source' => 'web',
        'message' => 'User jane@example.com not found, phone 0851234567',
        'url' => 'https://example.test/account/jane?email=jane@example.com',
        'frames' => '[]',
        'request' => Json::encode([
            'headers' => ['cookie' => 'session=secret-cookie'],
            'body' => 'email=jane@example.com&phone=0851234567',
        ]),
    ]);

    expect(Hiccup::getInstance()->getAlerts()->sendPending())->toBe(1);

    $email = $GLOBALS['alertsTestSent'][0]->getSymfonyEmail();
    $text = (string)$email->getTextBody();
    $html = (string)$email->getHtmlBody();
    $confirm = "hiccup/errors/$id/confirm";

    expect($html)->toContain('<table')
        ->toContain($confirm . '?do=resolve')
        ->toContain($confirm . '?do=snooze&amp;hours=24')
        ->toContain($confirm . '?do=snooze&amp;hours=168')
        ->toContain("hiccup/errors/$id\"")
        ->toMatch('~<a href="https?://\S+/hiccup/settings#hc-settings-alerts"[^>]*>Manage alerts</a>~');
    expect($text)->toContain($confirm . '?do=resolve')
        ->toMatch('~^Sent by Hiccup\.\nManage alerts:\nhttps?://\S+/hiccup/settings#hc-settings-alerts$~m')
        ->toContain($confirm . '?do=snooze&hours=24')
        ->toContain($confirm . '?do=snooze&hours=168');

    foreach ([$text, $html] as $part) {
        expect($part)->toMatch('~https?://\S+/hiccup/errors/\d+/confirm~')
            ->not->toContain('jane')
            ->not->toContain('0851234567')
            ->not->toContain('secret-cookie')
            ->not->toContain('not found');
    }
});

it('does not change an error by sending its alert', function() {
    $id = alertsTestError();

    Hiccup::getInstance()->getAlerts()->sendPending();

    expect(alertsTestRow($id)['status'])->toBe(Status::UNRESOLVED);
});

it('splits and validates every recipient entry, including env vars that hold several addresses', function() {
    $previous = App::env('ALERTS_TEST_ENV');
    putenv('ALERTS_TEST_ENV=one@example.test,two@example.test');
    $_SERVER['ALERTS_TEST_ENV'] = 'one@example.test,two@example.test';
    Hiccup::getInstance()->getSettings()->alertRecipients = '$ALERTS_TEST_ENV, someone@example.test';

    try {
        expect(Hiccup::getInstance()->getAlerts()->recipients())
            ->toBe(['one@example.test', 'two@example.test', 'someone@example.test']);
    } finally {
        putenv($previous === null || $previous === false ? 'ALERTS_TEST_ENV' : "ALERTS_TEST_ENV=$previous");
        unset($_SERVER['ALERTS_TEST_ENV']);
    }
});

it('logs an invalid address once an hour, not on every call', function() {
    Craft::$app->getCache()->flush();
    Hiccup::getInstance()->getSettings()->alertRecipients = 'ok@example.test, bad-address';
    $count = fn() => count(array_filter(alertsTestWarnings(), fn($w) => str_contains($w, 'invalid email')));
    $before = $count();

    Hiccup::getInstance()->getAlerts()->recipients();
    Hiccup::getInstance()->getAlerts()->recipients();

    expect($count())->toBe($before + 1);
});

it('drops an invalid address from an env var and logs a warning', function() {
    Craft::$app->getCache()->flush();
    putenv('ALERTS_TEST_ENV=one@example.test,not-an-email');
    $_SERVER['ALERTS_TEST_ENV'] = 'one@example.test,not-an-email';
    Hiccup::getInstance()->getSettings()->alertRecipients = '$ALERTS_TEST_ENV';

    try {
        expect(Hiccup::getInstance()->getAlerts()->recipients())->toBe(['one@example.test'])
            ->and(array_filter(alertsTestWarnings(), fn($w) => str_contains($w, 'invalid')))->not->toBe([]);
    } finally {
        putenv('ALERTS_TEST_ENV');
        unset($_SERVER['ALERTS_TEST_ENV']);
    }
});

describe('Recipient parsing', function() {
    it('splits env vars that hold several addresses, drops invalid entries and keeps repeats once', function() {
        putenv('ALERTS_TEST_ENV=one@example.test, two@example.test,bad-address');
        $_SERVER['ALERTS_TEST_ENV'] = 'one@example.test, two@example.test,bad-address';

        try {
            expect(Hiccup::getInstance()->getAlerts()->parseRecipients('$ALERTS_TEST_ENV, not-an-email, two@example.test, , ONE@example.test, one@example.test'))
                ->toBe(['one@example.test', 'two@example.test']);
        } finally {
            putenv('ALERTS_TEST_ENV');
            unset($_SERVER['ALERTS_TEST_ENV']);
        }
    });

    it('keeps the first spelling of an address repeated in another case', function() {
        expect(Hiccup::getInstance()->getAlerts()->parseRecipients('Ops@Example.test, ops@example.test, dev@example.test, OPS@EXAMPLE.TEST'))
            ->toBe(['Ops@Example.test', 'dev@example.test']);
    });

    it('drops an env value that smuggles a header after a line break', function() {
        $values = [
            'ALERTS_TEST_CRLF' => "ops@example.test\r\nBcc: evil@example.test",
            'ALERTS_TEST_CONTROL' => 'control@example.test',
        ];

        foreach ($values as $name => $value) {
            putenv("$name=$value");
            $_SERVER[$name] = $value;
        }

        try {
            expect(Hiccup::getInstance()->getAlerts()->parseRecipients('$ALERTS_TEST_CONTROL'))->toBe(['control@example.test'])
                ->and(Hiccup::getInstance()->getAlerts()->parseRecipients('$ALERTS_TEST_CRLF, $ALERTS_TEST_CONTROL'))->toBe(['control@example.test']);
        } finally {
            foreach (array_keys($values) as $name) {
                putenv($name);
                unset($_SERVER[$name]);
            }
        }
    });

    it('returns nothing for an empty list or one with no valid address', function(string $list) {
        expect(Hiccup::getInstance()->getAlerts()->parseRecipients($list))->toBe([]);
    })->with(['', ' , ', 'nobody', '$ALERTS_TEST_UNSET_VAR']);

    it('reads the saved setting through the same parser', function() {
        Hiccup::getInstance()->getSettings()->alertRecipients = 'a@example.test, a@example.test, nope';

        expect(Hiccup::getInstance()->getAlerts()->recipients())->toBe(['a@example.test']);
    });
});

describe('Test alerts', function() {
    it('sends a test alert that names no error, lists the installation, environment, recipients and cooldown, and links to the inbox only', function() {
        $settings = Hiccup::getInstance()->getSettings();
        $cooldown = $settings->alertCooldownMinutes;
        $settings->alertCooldownMinutes = 45;

        try {
            $sent = Hiccup::getInstance()->getAlerts()->sendTest(['ops@example.test', 'dev@example.test']);
        } finally {
            $settings->alertCooldownMinutes = $cooldown;
        }

        expect($sent)->toBeTrue()
            ->and($GLOBALS['alertsTestSent'])->toHaveCount(1);

        $email = $GLOBALS['alertsTestSent'][0]->getSymfonyEmail();
        $text = (string)$email->getTextBody();
        $html = (string)$email->getHtmlBody();
        $installation = Craft::$app->getSystemName();
        $env = (string)Craft::$app->env;

        expect($email->getSubject())->toBe("[$installation · $env] Hiccup test alert")
            ->and(array_map(fn($a) => $a->getAddress(), $email->getTo()))->toBe(['ops@example.test', 'dev@example.test'])
            ->and(array_slice(explode("\n", $text), 0, 11))->toBe([
                "Hiccup · $installation · $env",
                '',
                'Test alert',
                'Alerts are reaching this address',
                AlertMessage::TEST_NOTE,
                '',
                "Installation: $installation",
                "Environment: $env",
                'Recipients: 2 addresses',
                'Cooldown: 45 minutes',
                '',
            ])
            ->and($text)->toMatch('~^Open Hiccup:\nhttps?://\S+/hiccup$~m')
            ->toMatch('~^Manage alerts:\nhttps?://\S+/hiccup/settings#hc-settings-alerts$~m')
            ->and($html)->toContain('>Open Hiccup</a>')
            ->toContain('>Manage alerts</a>')
            ->toContain('class="hc-environment"')
            ->toContain('>Alerts reach this address. No error happened.');

        foreach ([$text, $html] as $part) {
            expect($part)->not->toContain('confirm')
                ->not->toContain('Resolve')
                ->not->toContain('Snooze')
                ->not->toContain('Exception')
                ->not->toContain('occurrence')
                ->not->toContain('.twig');
        }
    });

    it('leaves the errors and activity tables and every pending alert alone', function() {
        $id = alertsTestError(['lastAlertedAt' => null]);
        $before = alertsTestRow($id);
        $count = fn(string $table) => (int)(new Query())->from($table)->count();
        $errors = $count(ErrorRecord::tableName());
        $activity = $count(ActivityRecord::tableName());

        Hiccup::getInstance()->getAlerts()->sendTest(['ops@example.test']);

        expect($count(ErrorRecord::tableName()))->toBe($errors)
            ->and($count(ActivityRecord::tableName()))->toBe($activity)
            ->and(alertsTestRow($id))->toBe($before);
    });

    it('reports a mail the mailer would not send, and logs it without the address', function() {
        $fail = fn($event) => $event->isValid = false;
        Event::on(Mailer::class, Mailer::EVENT_BEFORE_SEND, $fail);

        try {
            $sent = Hiccup::getInstance()->getAlerts()->sendTest(['secret-person@example.test']);
        } finally {
            Event::off(Mailer::class, Mailer::EVENT_BEFORE_SEND, $fail);
        }

        expect($sent)->toBeFalse()
            ->and(alertsTestWarnings())->toContain('The mailer did not send the test alert.')
            ->and(implode("\n", alertsTestWarnings()))->not->toContain('secret-person');
    });
});

it('logs a warning when an error row has a source an alert cannot name, and still builds the alert as a web error', function() {
    $unknown = alertsTestError(['source' => 'cron']);
    $known = alertsTestError(['source' => Source::QUEUE]);
    Craft::getLogger()->messages = [];

    $alert = alertsTestCompose($unknown);
    alertsTestCompose($known);

    expect(alertsTestWarnings())->toBe(['Error ' . $unknown . ' has a source alerts do not know, "cron", so its alert names it as a web error.'])
        ->and($alert['body'])->toContain('Web request');
});

describe('A renamed plugin', function() {
    it('keeps its name out of alert emails, which say Hiccup', function() {
        Hiccup::getInstance()->getSettings()->pluginName = 'Site Problems';
        alertsTestError(['class' => 'App\\RenamedException']);

        expect(Hiccup::getInstance()->getAlerts()->sendPending())->toBe(1)
            ->and(Hiccup::getInstance()->getAlerts()->sendTest(['ops@example.test']))->toBeTrue();

        [$alert, $test] = array_map(fn($message) => $message->getSymfonyEmail(), $GLOBALS['alertsTestSent']);

        foreach ([$alert, $test] as $email) {
            expect($email->getSubject() . "\n" . $email->getTextBody() . "\n" . $email->getHtmlBody())->not->toContain('Site Problems');
        }

        expect($test->getSubject())->toEndWith('] Hiccup test alert')
            ->and((string)$test->getTextBody())->toContain(AlertMessage::TEST_NOTE);
    });
});

/**
 * Builds an error's alert email without sending it.
 *
 * @param int $id The error's ID.
 * @return array{subject: string, preheader: string, body: string, html: string}
 */
function alertsTestCompose(int $id): array
{
    return (new ReflectionMethod(Alerts::class, '_compose'))->invoke(Hiccup::getInstance()->getAlerts(), alertsTestRow($id));
}

/**
 * Inserts an occurrence of an error.
 *
 * @param int $errorId The error's ID.
 * @param array<string, mixed> $overrides Column values that replace the defaults.
 * @return void
 */
function alertsTestOccurrence(int $errorId, array $overrides = []): void
{
    Db::insert(OccurrenceRecord::tableName(), $overrides + [
        'errorId' => $errorId,
        'occurredAt' => Db::prepareDateForDb(new DateTime()),
        'source' => 'web',
        'message' => 'Boom',
        'frames' => '[]',
    ]);
}

/**
 * Logs a status change on an error.
 *
 * @param int $errorId The error's ID.
 * @param string $action The activity action.
 * @param DateTimeInterface $when When it happened.
 * @param string|null $note The note left with it.
 * @return void
 */
function alertsTestActivity(int $errorId, string $action, DateTimeInterface $when, ?string $note = null): void
{
    Db::insert(ActivityRecord::tableName(), [
        'errorId' => $errorId,
        'action' => $action,
        'note' => $note,
        'dateCreated' => Db::prepareDateForDb($when),
    ]);
}

/**
 * Formats a time as the alert's short exact UTC time.
 *
 * @param DateTimeInterface $when The time.
 * @return string
 */
function alertsTestExact(DateTimeInterface $when): string
{
    return DateTimeImmutable::createFromInterface($when)->setTimezone(new DateTimeZone('UTC'))->format('j M Y, H:i') . ' UTC';
}

/**
 * Returns the subject an alert in the test environment gets: the installation and environment in brackets, the kind, the site when it is not the installation, and the headline.
 *
 * @param string $kind "New error" or "Reopened error".
 * @param string $site The name of the site the error happened on.
 * @param string $headline The headline.
 * @return string
 */
function alertsTestSubject(string $kind, string $site, string $headline): string
{
    $installation = Craft::$app->getSystemName();
    $on = $site === $installation ? '' : " on $site";

    return "[$installation · test] $kind$on: $headline";
}

describe('What the alert says', function() {
    it('heads the brand row with the installation and environment, and names the source, the blamed plugin with its recorded version, the first sighting and the counts', function() {
        $first = new DateTimeImmutable('2026-12-01 08:30:00', new DateTimeZone('UTC'));
        $id = alertsTestError([
            'class' => 'GuzzleHttp\\Exception\\ConnectException',
            'file' => 'vendor/guzzlehttp/guzzle/src/Handler/CurlFactory.php',
            'line' => 275,
            'statusCode' => 503,
            'plugin' => 'acme-shop',
            'lastContext' => Json::encode(['plugins' => ['acme-shop' => '2.0.1']]),
            'firstSeen' => Db::prepareDateForDb($first),
            'count' => 3,
            'userCount' => 2,
        ]);

        $message = alertsTestCompose($id);
        $site = Craft::$app->getSites()->getPrimarySite()->getName();

        expect($message['subject'])->toBe(alertsTestSubject('New error', $site, 'Connect exception'))
            ->and($message['preheader'])->toBe('Connect exception · Web request, status 503 · acme-shop 2.0.1')
            ->and(array_slice(explode("\n", $message['body']), 0, 12))->toBe([
                'Hiccup · ' . Craft::$app->getSystemName() . ' · test',
                '',
                'New error',
                'Connect exception',
                'GuzzleHttp\\Exception\\ConnectException',
                'vendor/guzzlehttp/guzzle/src/Handler/CurlFactory.php:275',
                '',
                'Source: Web request, status 503',
                'Raised in: acme-shop 2.0.1',
                'First seen: 1 Dec 2026, 08:30 UTC',
                'Recorded impact: 3 occurrences · 2 signed-in users',
                '',
            ]);
    });

    it('says Site code when no plugin is blamed, and leaves the version off a module', function() {
        $site = alertsTestError(['plugin' => null]);
        $module = alertsTestError(['plugin' => 'module:sync', 'lastContext' => Json::encode(['plugins' => ['module:sync' => '9.9']])]);

        expect(explode("\n", alertsTestCompose($site)['body']))->toContain('Raised in: Site code')
            ->and(explode("\n", alertsTestCompose($module)['body']))->toContain('Raised in: Module: sync');
    });

    it('describes a console, queue and log error by its source, with the counts but no users', function(string $source, string $headline, string $label) {
        $id = alertsTestError([
            'class' => $source === Source::LOG ? 'log:blitz' : 'App\\Boom',
            'file' => $source === Source::LOG ? '' : 'src/Boom.php',
            'line' => $source === Source::LOG ? 0 : 8,
            'source' => $source,
            'statusCode' => null,
            'count' => 2,
            'userCount' => 4,
        ]);

        $lines = explode("\n", alertsTestCompose($id)['body']);

        expect($lines[3])->toBe($headline)
            ->and($lines)->toContain("Source: $label")
            ->toContain('Recorded impact: 2 occurrences')
            ->toContain(AlertMessage::PRIVACY_NOTE)
            ->and(implode("\n", $lines))->not->toContain('signed-in');
    })->with([
        'console' => [Source::CONSOLE, 'Boom', 'Console command'],
        'queue' => [Source::QUEUE, 'Boom', 'Queue job'],
        'log' => [Source::LOG, 'Logged error: blitz', 'Log message'],
    ]);

    it('names the site the error last happened on, from its newest occurrence, and falls back to the primary site', function() {
        $sites = Craft::$app->getSites();
        $primary = $sites->getPrimarySite();
        $other = array_values(array_filter($sites->getAllSites(true), fn($site) => $site->id !== $primary->id))[0] ?? null;

        if ($other === null) {
            $this->markTestSkipped('The test install has one site.');
        }

        $id = alertsTestError(['class' => 'App\\Boom']);
        alertsTestOccurrence($id, ['occurredAt' => Db::prepareDateForDb(new DateTime('-2 minutes')), 'tags' => Json::encode(['site' => [$primary->handle]])]);
        alertsTestOccurrence($id, ['tags' => Json::encode(['site' => [$other->handle]])]);
        $gone = alertsTestError(['class' => 'App\\Boom']);
        alertsTestOccurrence($gone, ['tags' => Json::encode(['site' => ['noSuchSite']])]);
        $untagged = alertsTestError(['class' => 'App\\Boom']);

        expect(alertsTestCompose($id)['subject'])->toBe(alertsTestSubject('New error', $other->getName(), 'Boom'))
            ->and(alertsTestCompose($gone)['subject'])->toBe(alertsTestSubject('New error', $primary->getName(), 'Boom'))
            ->and(alertsTestCompose($untagged)['subject'])->toBe(alertsTestSubject('New error', $primary->getName(), 'Boom'))
            ->and(explode("\n", alertsTestCompose($id)['body'])[0])->toBe('Hiccup · ' . Craft::$app->getSystemName() . ' · test');
    });

    it('says when a reopened error was resolved and came back, never who resolved it', function() {
        $back = new DateTimeImmutable('-20 minutes');
        $id = alertsTestError([
            'lastAlertedAt' => Db::prepareDateForDb(new DateTime('-4 days')),
            'count' => 9,
            'userCount' => 0,
            'statusCode' => 500,
        ]);
        alertsTestActivity($id, Inbox::ACTION_RESOLVED, new DateTime('-3 days -2 hours'), 'Fixed by the resolver');
        alertsTestActivity($id, DbErrorStore::ACTION_REOPENED, $back);

        $message = alertsTestCompose($id);
        $lines = explode("\n", $message['body']);

        expect($message['subject'])->toBe(alertsTestSubject('Reopened error', Craft::$app->getSites()->getPrimarySite()->getName(), 'Runtime exception'))
            ->and($message['preheader'])->toBe('Runtime exception · resolved 3 days ago · 9 occurrences in total')
            ->and($lines[2])->toBe('Reopened: it was resolved 3 days ago')
            ->and($lines)->toContain('Back since: ' . alertsTestExact($back))
            ->toContain('In total: 9 occurrences · no signed-in users')
            ->not->toContain('First seen: ' . alertsTestExact(new DateTime()))
            ->and(implode("\n", $message))->not->toContain('resolver');
    });

    it('drops the resolve time for an error that came back from a snooze', function() {
        $id = alertsTestError(['lastAlertedAt' => Db::prepareDateForDb(new DateTime('-12 days')), 'count' => 9]);
        alertsTestActivity($id, Inbox::ACTION_RESOLVED, new DateTime('-10 days'));
        alertsTestActivity($id, Inbox::ACTION_UNRESOLVED, new DateTime('-9 days'));
        alertsTestActivity($id, Inbox::ACTION_SNOOZED, new DateTime('-2 days'));
        alertsTestActivity($id, DbErrorStore::ACTION_REOPENED, new DateTime('-5 minutes'));

        $message = alertsTestCompose($id);

        expect(explode("\n", $message['body'])[2])->toBe('Reopened')
            ->and($message['preheader'])->toBe('Runtime exception · 9 occurrences in total');
    });
});

describe('Privacy', function() {
    it('keeps the message, URL, request, user and console arguments out of the subject, preheader, text and HTML', function(string $source, bool $reopened) {
        $poisonedMessage = 'Card declined for siobhan.userpoison@example.test, password=msgpoison55';
        $poisonedUrl = 'https://site.test/account/urlpoison?token=tokenpoison';
        $poisonedContext = Json::encode([
            'command' => ['route' => 'sync/run', 'arguments' => ['--password=argpoison', '--email=siobhan.userpoison@example.test']],
            'plugins' => [],
        ]);
        $id = alertsTestError([
            'class' => 'App\\Checkout\\Failed',
            'message' => $poisonedMessage,
            'url' => $poisonedUrl,
            'source' => $source,
            'statusCode' => $source === Source::WEB ? 500 : null,
            'lastAlertedAt' => $reopened ? Db::prepareDateForDb(new DateTime('-2 hours')) : null,
            'lastContext' => $poisonedContext,
        ]);
        alertsTestOccurrence($id, [
            'source' => $source,
            'message' => $poisonedMessage,
            'url' => $poisonedUrl,
            'request' => Json::encode([
                'headers' => ['cookie' => 'CraftSessionId=cookiepoison', 'referer' => $poisonedUrl],
                'body' => 'firstName=Siobhan&lastName=Userpoison&email=siobhan.userpoison@example.test',
            ]),
            'context' => $poisonedContext,
            'tags' => Json::encode(['path' => ['/account/urlpoison']]),
        ]);

        if ($reopened) {
            alertsTestActivity($id, Inbox::ACTION_RESOLVED, new DateTime('-1 day'), 'Siobhan Userpoison says it is fixed');
            alertsTestActivity($id, DbErrorStore::ACTION_REOPENED, new DateTime('-1 hour'));
        }

        $message = alertsTestCompose($id);
        $everything = html_entity_decode(implode("\n", $message), ENT_QUOTES | ENT_HTML5);

        expect(array_keys($message))->toBe(['subject', 'preheader', 'body', 'html'])
            ->and($message['subject'])->toEndWith(': Failed');

        foreach (['Card declined', 'Siobhan', 'userpoison', 'msgpoison', 'urlpoison', 'tokenpoison', 'argpoison', 'cookiepoison', 'sync/run', '/account/'] as $poison) {
            expect($everything)->not->toContain($poison);
        }
    })->with([Source::WEB, Source::CONSOLE, Source::QUEUE, Source::LOG])->with(['new' => false, 'reopened' => true]);
});

/**
 * Turns Slack on with the test webhook, optionally with email off.
 *
 * @param bool $emailToo Whether email stays on beside it.
 * @return void
 */
function alertsTestSlackOn(bool $emailToo = false): void
{
    $settings = Hiccup::getInstance()->getSettings();
    $settings->slackWebhookUrl = SLACK_TEST_WEBHOOK;

    if (!$emailToo) {
        $settings->alertRecipients = '';
    }
}

/**
 * Inserts an error row waiting for a Slack alert only.
 *
 * @param array<string, mixed> $overrides Column values that replace the defaults.
 * @return int The error's ID.
 */
function alertsTestSlackError(array $overrides = []): int
{
    return alertsTestError($overrides + ['alertPending' => false, 'slackPending' => true]);
}

describe('Slack', function() {
    it('posts the alert to the webhook as JSON, built from the same facts as the email, and clears its pending flag', function() {
        alertsTestSlackOn();
        $id = alertsTestSlackError([
            'class' => 'GuzzleHttp\\Exception\\ConnectException',
            'file' => 'vendor/guzzlehttp/guzzle/src/Handler/CurlFactory.php',
            'line' => 275,
            'statusCode' => 503,
        ]);
        $requests = slackTestStub([new Response(200, [], 'ok')]);

        expect(Hiccup::getInstance()->getAlerts()->sendPending())->toBe(1)
            ->and($requests)->toHaveCount(1)
            ->and($GLOBALS['alertsTestSent'])->toBe([]);

        $request = $requests[0];
        $payload = slackTestPayload($request);
        $row = alertsTestRow($id);
        $email = alertsTestCompose($id);

        expect($request->getMethod())->toBe('POST')
            ->and((string)$request->getUri())->toBe(SLACK_TEST_WEBHOOK)
            ->and($request->getHeaderLine('Content-Type'))->toBe('application/json')
            ->and($payload['text'])->toBe(str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], $email['subject']))
            ->and($payload['blocks'][1]['text']['text'])->toBe("New error\n*Connect exception*")
            ->and(Json::encode($payload))->toContain('GuzzleHttp\\\\Exception\\\\ConnectException')
            ->toContain('3 occurrences · 2 signed-in users')
            ->and(array_column(array_values(array_filter($payload['blocks'], fn($b) => $b['type'] === 'actions'))[0]['elements'], 'url'))
            ->each->toMatch('~^https?://\S+/hiccup/errors/' . $id . '(/confirm\?do=(resolve|snooze&hours=(24|168)))?$~')
            ->and((bool)$row['slackPending'])->toBeFalse()
            ->and($row['slackAlertedAt'])->not->toBeNull()
            ->and($row['lastAlertedAt'])->toBeNull();
    });

    it('sends email and Slack independently, each once, when both are on', function() {
        alertsTestSlackOn(emailToo: true);
        $id = alertsTestError(['slackPending' => true]);
        $requests = slackTestStub([new Response(200, [], 'ok')]);

        expect(Hiccup::getInstance()->getAlerts()->sendPending())->toBe(2)
            ->and($GLOBALS['alertsTestSent'])->toHaveCount(1)
            ->and($requests)->toHaveCount(1);

        $row = alertsTestRow($id);
        expect((bool)$row['alertPending'])->toBeFalse()
            ->and((bool)$row['slackPending'])->toBeFalse()
            ->and($row['lastAlertedAt'])->not->toBeNull()
            ->and($row['slackAlertedAt'])->not->toBeNull()
            ->and(Hiccup::getInstance()->getAlerts()->sendPending())->toBe(0);
    });

    it('keeps the alert pending on Slack alone when the post fails, and still sends the email', function($answer) {
        alertsTestSlackOn(emailToo: true);
        $id = alertsTestError(['slackPending' => true]);
        $requests = slackTestStub([$answer]);
        Craft::getLogger()->messages = [];

        expect(Hiccup::getInstance()->getAlerts()->sendPending())->toBe(1)
            ->and($GLOBALS['alertsTestSent'])->toHaveCount(1)
            ->and($requests)->toHaveCount(1);

        $row = alertsTestRow($id);
        $warnings = implode("\n", alertsTestWarnings());

        expect((bool)$row['alertPending'])->toBeFalse()
            ->and((bool)$row['slackPending'])->toBeTrue()
            ->and($row['slackAlertedAt'])->toBeNull()
            ->and($warnings)->toContain("the alert for error $id")
            ->not->toContain('hooks.slack.com')
            ->not->toContain('slacktestsecret');
    })->with([
        'a 400' => fn() => new Response(400, [], 'invalid_payload'),
        'a 404' => fn() => new Response(404, [], 'no_service'),
        'a 500' => fn() => new Response(500, [], 'rollup_error'),
        'a timeout' => fn() => new ConnectException(
            'cURL error 28: Operation timed out for ' . SLACK_TEST_WEBHOOK,
            new Request('POST', SLACK_TEST_WEBHOOK),
        ),
    ]);

    it('logs Slack\'s short error code and the status', function() {
        alertsTestSlackOn();
        $id = alertsTestSlackError();
        slackTestStub([new Response(410, [], 'channel_is_archived')]);
        Craft::getLogger()->messages = [];

        Hiccup::getInstance()->getAlerts()->sendPending();

        expect(alertsTestWarnings())->toContain("Slack refused the alert for error $id (410: channel_is_archived).");
    });

    it('carries on after Slack refuses one message, and stops posting for the run when Slack is unreachable', function() {
        alertsTestSlackOn();
        $ids = [];

        foreach ([4, 3, 2, 1] as $minutes) {
            $ids[] = alertsTestSlackError(['lastSeen' => Db::prepareDateForDb(new DateTime("-$minutes minutes"))]);
        }

        $requests = slackTestStub([
            new Response(400, [], 'invalid_blocks'),
            new Response(200, [], 'ok'),
            new Response(503, [], ''),
            new Response(200, [], 'ok'),
        ]);

        expect(Hiccup::getInstance()->getAlerts()->sendPending())->toBe(1)
            ->and($requests)->toHaveCount(3)
            ->and(array_map(fn($id) => (bool)alertsTestRow($id)['slackPending'], $ids))->toBe([true, false, true, true])
            ->and(alertsTestRow($ids[3])['slackAlertedAt'])->toBeNull();
    });

    it('posts nothing, logs it without the value, and keeps the alert pending when the variable holds anything but a Slack webhook', function(string $value) {
        putenv("ALERTS_TEST_SLACK=$value");
        $_SERVER['ALERTS_TEST_SLACK'] = $value;
        Craft::$app->getCache()->delete('hiccup:invalid-slack-webhook');
        Hiccup::getInstance()->getSettings()->slackWebhookUrl = '$ALERTS_TEST_SLACK';
        $id = alertsTestError(['slackPending' => true]);
        $requests = slackTestStub([new Response(200, [], 'ok')]);
        Craft::getLogger()->messages = [];

        try {
            $sent = Hiccup::getInstance()->getAlerts()->sendPending();
        } finally {
            putenv('ALERTS_TEST_SLACK');
            unset($_SERVER['ALERTS_TEST_SLACK']);
        }

        expect($sent)->toBe(1)
            ->and($requests)->toHaveCount(0)
            ->and($GLOBALS['alertsTestSent'])->toHaveCount(1)
            ->and((bool)alertsTestRow($id)['slackPending'])->toBeTrue()
            ->and(alertsTestWarnings())->toContain('The Slack webhook setting does not hold a Slack incoming webhook URL here, so no Slack alerts are posted.')
            ->and(implode("\n", alertsTestWarnings()))->not->toContain($value);
    })->with([
        'another host' => 'https://hooks.example.test/services/T0/B0/X0',
        'plain http' => 'http://hooks.slack.com/services/T0/B0/X0',
        'an IP literal' => 'https://169.254.169.254/services/T0/B0/X0',
        'user info' => 'https://hooks.slack.com@10.0.0.1/services/T0/B0/X0',
    ]);

    it('refuses a literal URL to another host that a config file could set', function() {
        Hiccup::getInstance()->getSettings()->slackWebhookUrl = 'https://attacker.example.test/services/T0/B0/X0';
        Hiccup::getInstance()->getSettings()->alertRecipients = '';
        $id = alertsTestSlackError();
        $requests = slackTestStub([new Response(200, [], 'ok')]);

        expect(Hiccup::getInstance()->getAlerts()->sendPending())->toBe(0)
            ->and($requests)->toHaveCount(0)
            ->and((bool)alertsTestRow($id)['slackPending'])->toBeTrue();
    });

    it('reads the webhook from an environment variable', function() {
        putenv('ALERTS_TEST_SLACK=' . SLACK_TEST_WEBHOOK);
        $_SERVER['ALERTS_TEST_SLACK'] = SLACK_TEST_WEBHOOK;
        Hiccup::getInstance()->getSettings()->slackWebhookUrl = '$ALERTS_TEST_SLACK';

        try {
            expect(Hiccup::getInstance()->getAlerts()->slackWebhookUrl())->toBe(SLACK_TEST_WEBHOOK);
        } finally {
            putenv('ALERTS_TEST_SLACK');
            unset($_SERVER['ALERTS_TEST_SLACK']);
        }
    });

    it('holds a Slack alert back for the same cooldown as email, and schedules the run that sends it', function() {
        alertsTestSlackOn();
        $id = alertsTestSlackError(['slackAlertedAt' => Db::prepareDateForDb(new DateTime('-10 minutes'))]);
        $requests = slackTestStub([new Response(200, [], 'ok')]);
        $jobs = fn() => (new Query())->from(Table::QUEUE)->where(['like', 'job', 'SendAlerts'])->all();
        $before = count($jobs());

        expect(Hiccup::getInstance()->getAlerts()->sendPending())->toBe(0)
            ->and($requests)->toHaveCount(0)
            ->and((bool)alertsTestRow($id)['slackPending'])->toBeTrue();

        $after = $jobs();
        $delay = (int)end($after)['delay'];

        expect($after)->toHaveCount($before + 1)
            ->and($delay)->toBeGreaterThan(49 * 60)->toBeLessThanOrEqual(50 * 60);

        Db::update(ErrorRecord::tableName(), ['slackAlertedAt' => Db::prepareDateForDb(new DateTime('-61 minutes'))], ['id' => $id]);

        expect(Hiccup::getInstance()->getAlerts()->sendPending())->toBe(1)
            ->and($requests)->toHaveCount(1);
    });

    it('posts at most 50 errors per run, oldest first, as email sends', function() {
        alertsTestSlackOn();
        $ids = [];

        for ($i = 0; $i < 52; $i++) {
            $ids[] = alertsTestSlackError(['lastSeen' => Db::prepareDateForDb(new DateTime("-$i minutes"))]);
        }

        $requests = slackTestStub(array_fill(0, 52, new Response(200, [], 'ok')));

        expect(Hiccup::getInstance()->getAlerts()->sendPending())->toBe(50)
            ->and($requests)->toHaveCount(50)
            ->and((bool)alertsTestRow($ids[0])['slackPending'])->toBeTrue()
            ->and((bool)alertsTestRow($ids[1])['slackPending'])->toBeTrue()
            ->and((bool)alertsTestRow($ids[51])['slackPending'])->toBeFalse();
    });

    it('reads a Slack retry as new while the email for the same error has gone out', function() {
        alertsTestSlackOn(emailToo: true);
        $id = alertsTestError(['slackPending' => true]);
        $requests = slackTestStub([
            new Response(500, [], ''),
            new Response(200, [], 'ok'),
        ]);

        Hiccup::getInstance()->getAlerts()->sendPending();
        Hiccup::getInstance()->getAlerts()->sendPending();

        expect($requests)->toHaveCount(2)
            ->and($GLOBALS['alertsTestSent'])->toHaveCount(1)
            ->and(slackTestPayload($requests[1])['blocks'][1]['text']['text'])->toStartWith("New error\n")
            ->and((bool)alertsTestRow($id)['slackPending'])->toBeFalse();
    });

    it('clears the pending flags of a channel that is off, so turning it on later sends nothing old', function() {
        alertsTestSlackOn();
        $id = alertsTestError(['alertPending' => true, 'slackPending' => true]);
        slackTestStub([new Response(200, [], 'ok')]);

        Hiccup::getInstance()->getAlerts()->sendPending();

        expect((bool)alertsTestRow($id)['alertPending'])->toBeFalse()
            ->and($GLOBALS['alertsTestSent'])->toBe([]);

        Hiccup::getInstance()->getSettings()->alertRecipients = 'ops@example.test';
        Hiccup::getInstance()->getSettings()->slackWebhookUrl = '';
        $other = alertsTestError(['alertPending' => true, 'slackPending' => true]);

        expect(Hiccup::getInstance()->getAlerts()->sendPending())->toBe(1)
            ->and((bool)alertsTestRow($other)['slackPending'])->toBeFalse();
    });

    it('queues the alert job for a new error with only Slack set up', function() {
        alertsTestSlackOn();
        $recorder = Hiccup::getInstance()->getRecorder();
        $recorder->getStore()->db = Craft::$app->getDb();
        $queue = Craft::$app->getQueue();
        $before = $queue->getTotalJobs();

        $recorder->capture(new RuntimeException('Slack only'), Source::WEB);
        $recorder->getStore()->db = null;

        expect($queue->getTotalJobs())->toBe($before + 1);
    });

    it('posts a test message that names no error, links to the inbox only, and changes nothing', function() {
        $id = alertsTestError(['slackPending' => true]);
        $before = alertsTestRow($id);
        $requests = slackTestStub([new Response(200, [], 'ok')]);

        expect(Hiccup::getInstance()->getAlerts()->sendTestSlack(SLACK_TEST_WEBHOOK))->toBeTrue()
            ->and($requests)->toHaveCount(1)
            ->and(alertsTestRow($id))->toBe($before);

        $payload = slackTestPayload($requests[0]);
        $json = Json::encode($payload);

        expect($payload['text'])->toEndWith('] Hiccup test alert')
            ->and($payload['blocks'][1]['text']['text'])->toContain(SlackMessage::TEST_HEADLINE)
            ->and($json)->not->toContain('confirm')
            ->not->toContain('Recipients')
            ->not->toContain('Exception');
    });

    it('reports a test message Slack would not take', function() {
        slackTestStub([new Response(403, [], 'invalid_token')]);

        expect(Hiccup::getInstance()->getAlerts()->sendTestSlack(SLACK_TEST_WEBHOOK))->toBeFalse()
            ->and(alertsTestWarnings())->toContain('Slack refused the test message (403: invalid_token).');
    });

    it('never requests a URL that is not a Slack webhook, even when handed one', function() {
        $requests = slackTestStub([new Response(200, [], 'ok')]);

        expect(Hiccup::getInstance()->getAlerts()->sendTestSlack('https://hooks.slack.com.evil.test/services/T0/B0/X0'))->toBeFalse()
            ->and($requests)->toHaveCount(0);
    });

    it('posts to Slack before it sends the email', function() {
        alertsTestSlackOn(emailToo: true);
        alertsTestError(['slackPending' => true]);
        $order = [];
        $requests = slackTestStub([new Response(200, [], 'ok')]);
        $factory = (new ReflectionProperty(Alerts::class, '_slackClientFactory'))->getValue(Hiccup::getInstance()->getAlerts());
        Hiccup::getInstance()->getAlerts()->setSlackClientFactory(function() use ($factory, &$order) {
            $order[] = 'slack';

            return $factory();
        });
        $mail = function() use (&$order) {
            $order[] = 'email';
        };
        Event::on(Mailer::class, Mailer::EVENT_BEFORE_SEND, $mail);

        try {
            Hiccup::getInstance()->getAlerts()->sendPending();
        } finally {
            Event::off(Mailer::class, Mailer::EVENT_BEFORE_SEND, $mail);
        }

        expect($order)->toBe(['slack', 'email'])
            ->and($requests)->toHaveCount(1);
    });

    it('posts at most one alert a second', function() {
        alertsTestSlackOn();
        $alerts = Hiccup::getInstance()->getAlerts();
        (new ReflectionProperty(Alerts::class, '_lastSlackPost'))->setValue($alerts, null);
        $waits = [];
        $alerts->setSlackPause(function(float $seconds) use (&$waits) {
            $waits[] = $seconds;
        });

        foreach ([3, 2, 1] as $minutes) {
            alertsTestSlackError(['lastSeen' => Db::prepareDateForDb(new DateTime("-$minutes minutes"))]);
        }

        $requests = slackTestStub(array_fill(0, 3, new Response(200, [], 'ok')));

        expect($alerts->sendPending())->toBe(3)
            ->and($requests)->toHaveCount(3)
            ->and($waits)->toHaveCount(2);

        foreach ($waits as $wait) {
            expect($wait)->toBeGreaterThan(0)->toBeLessThanOrEqual((float)Alerts::SLACK_INTERVAL);
        }
    });

    it('stops posting for the run and queues a follow-up run when Slack can be tried again later', function($answer, int $delay) {
        alertsTestSlackOn();
        $ids = [alertsTestSlackError(['lastSeen' => Db::prepareDateForDb(new DateTime('-2 minutes'))]), alertsTestSlackError()];
        $requests = slackTestStub([$answer, new Response(200, [], 'ok')]);
        $before = alertsTestJobDelays();

        expect(Hiccup::getInstance()->getAlerts()->sendPending())->toBe(0)
            ->and($requests)->toHaveCount(1)
            ->and(array_map(fn($id) => (bool)alertsTestRow($id)['slackPending'], $ids))->toBe([true, true])
            ->and(array_slice(alertsTestJobDelays(), count($before)))->toBe([$delay]);
    })->with([
        'a rate limit, after Slack\'s Retry-After' => [fn() => new Response(429, ['Retry-After' => '30'], 'rate_limited'), 30],
        'a rate limit with no Retry-After' => [fn() => new Response(429, [], 'rate_limited'), Alerts::RETRY_DELAY],
        'a rate limit with a very long Retry-After' => [fn() => new Response(429, ['Retry-After' => '86400'], 'rate_limited'), Alerts::MAX_RETRY_AFTER],
        'a server error' => [fn() => new Response(503, [], ''), Alerts::RETRY_DELAY],
        'a timeout' => [fn() => new ConnectException('cURL error 28', new Request('POST', SLACK_TEST_WEBHOOK)), Alerts::RETRY_DELAY],
    ]);

    it('stops posting for the run but queues no follow-up run when only a change to the webhook will help', function($answer) {
        alertsTestSlackOn();
        $ids = [alertsTestSlackError(['lastSeen' => Db::prepareDateForDb(new DateTime('-2 minutes'))]), alertsTestSlackError()];
        $requests = slackTestStub([$answer, new Response(200, [], 'ok')]);
        $before = alertsTestJobDelays();

        expect(Hiccup::getInstance()->getAlerts()->sendPending())->toBe(0)
            ->and($requests)->toHaveCount(1)
            ->and(array_map(fn($id) => (bool)alertsTestRow($id)['slackPending'], $ids))->toBe([true, true])
            ->and(alertsTestJobDelays())->toBe($before);
    })->with([
        'a removed webhook' => fn() => new Response(404, [], 'no_service'),
        'an archived channel' => fn() => new Response(410, [], 'channel_is_archived'),
        'a revoked token' => fn() => new Response(403, [], 'invalid_token'),
        'a 400 that is not about the message' => fn() => new Response(400, [], 'invalid_token'),
    ]);

    it('skips only the message when the client fails with anything but a transfer error', function() {
        alertsTestSlackOn();
        $ids = [alertsTestSlackError(['lastSeen' => Db::prepareDateForDb(new DateTime('-2 minutes'))]), alertsTestSlackError()];
        $requests = slackTestStub([new Response(200, [], 'ok')]);
        $alerts = Hiccup::getInstance()->getAlerts();
        $factory = (new ReflectionProperty(Alerts::class, '_slackClientFactory'))->getValue($alerts);
        $calls = 0;
        $alerts->setSlackClientFactory(function() use ($factory, &$calls) {
            if ($calls++ === 0) {
                throw new LogicException('Not a transfer error');
            }

            return $factory();
        });

        expect($alerts->sendPending())->toBe(1)
            ->and($requests)->toHaveCount(1)
            ->and(array_map(fn($id) => (bool)alertsTestRow($id)['slackPending'], $ids))->toBe([true, false]);
    });

    it('skips only the message when its payload will not encode as JSON', function() {
        $requests = slackTestStub([new Response(200, [], 'ok')]);
        $post = new ReflectionMethod(Alerts::class, '_postSlack');

        expect($post->invoke(Hiccup::getInstance()->getAlerts(), SLACK_TEST_WEBHOOK, ['text' => "Bad \xB1 bytes"], 'the alert for error 1'))->toBeFalse()
            ->and($requests)->toHaveCount(0)
            ->and(alertsTestWarnings())->toContain('Could not encode the alert for error 1 for Slack.');
    });

    it('says Reopened on Slack for an error that came back, even when only the email went out the first time', function() {
        $recorder = Hiccup::getInstance()->getRecorder();
        $alerts = Hiccup::getInstance()->getAlerts();
        $capture = static fn() => $recorder->capture(new RuntimeException('Back again'), Source::WEB);

        $id = $capture();
        expect($alerts->sendPending())->toBe(1);

        alertsTestSlackOn(emailToo: true);
        Db::update(ErrorRecord::tableName(), ['status' => Status::RESOLVED], ['id' => $id]);
        alertsTestActivity($id, Inbox::ACTION_RESOLVED, new DateTime('-1 hour'));
        $capture();

        $requests = slackTestStub([new Response(200, [], 'ok')]);
        $alerts->sendPending();

        expect($requests)->toHaveCount(1)
            ->and(slackTestPayload($requests[0])['blocks'][1]['text']['text'])->toStartWith('Reopened: it was resolved');
    });
});

describe('Turning a channel on', function() {
    it('posts nothing old to Slack when both channels were off while errors came in', function() {
        Hiccup::getInstance()->getSettings()->alertRecipients = '';
        $id = Hiccup::getInstance()->getRecorder()->capture(new RuntimeException('While everything was off'), Source::WEB);

        expect((bool)alertsTestRow($id)['alertPending'])->toBeFalse()
            ->and((bool)alertsTestRow($id)['slackPending'])->toBeFalse();

        alertsTestSlackOn();
        $requests = slackTestStub([new Response(200, [], 'ok')]);

        expect(Hiccup::getInstance()->getAlerts()->sendPending())->toBe(0)
            ->and($requests)->toHaveCount(0);
    });

    it('clears what is pending when a run finds every channel off, without a warning', function() {
        Hiccup::getInstance()->getSettings()->alertRecipients = '';
        $id = alertsTestError(['alertPending' => true, 'slackPending' => true]);
        Craft::getLogger()->messages = [];

        expect(Hiccup::getInstance()->getAlerts()->sendPending())->toBe(0)
            ->and((bool)alertsTestRow($id)['alertPending'])->toBeFalse()
            ->and((bool)alertsTestRow($id)['slackPending'])->toBeFalse()
            ->and(alertsTestWarnings())->toBe([]);
    });

    it('treats a Slack variable that is not set here as off: nothing is marked, nothing is logged, and setting it later posts nothing old', function() {
        Hiccup::getInstance()->getSettings()->slackWebhookUrl = '$ALERTS_TEST_SLACK_LATER';
        Craft::$app->getCache()->delete('hiccup:invalid-slack-webhook');
        Craft::getLogger()->messages = [];
        $alerts = Hiccup::getInstance()->getAlerts();

        $id = Hiccup::getInstance()->getRecorder()->capture(new RuntimeException('Slack not set here'), Source::WEB);

        expect($alerts->enabledChannels())->toBe([Alerts::CHANNEL_EMAIL])
            ->and((bool)alertsTestRow($id)['alertPending'])->toBeTrue()
            ->and((bool)alertsTestRow($id)['slackPending'])->toBeFalse()
            ->and($alerts->sendPending())->toBe(1)
            ->and(implode("\n", alertsTestWarnings()))->not->toContain('Slack');

        putenv('ALERTS_TEST_SLACK_LATER=' . SLACK_TEST_WEBHOOK);
        $_SERVER['ALERTS_TEST_SLACK_LATER'] = SLACK_TEST_WEBHOOK;
        $requests = slackTestStub([new Response(200, [], 'ok')]);

        try {
            expect($alerts->enabledChannels())->toBe([Alerts::CHANNEL_SLACK, Alerts::CHANNEL_EMAIL])
                ->and($alerts->sendPending())->toBe(0)
                ->and($requests)->toHaveCount(0);
        } finally {
            putenv('ALERTS_TEST_SLACK_LATER');
            unset($_SERVER['ALERTS_TEST_SLACK_LATER']);
        }
    });

    it('treats recipients whose variables are not set here as off', function() {
        Hiccup::getInstance()->getSettings()->alertRecipients = '$ALERTS_TEST_UNSET_VAR, ';

        expect(Hiccup::getInstance()->getAlerts()->enabledChannels())->toBe([]);
    });

    it('keeps errors pending on a channel that is on but holds something unusable', function() {
        putenv('ALERTS_TEST_SLACK_BAD=https://hooks.example.test/services/T0/B0/X0');
        $_SERVER['ALERTS_TEST_SLACK_BAD'] = 'https://hooks.example.test/services/T0/B0/X0';
        Hiccup::getInstance()->getSettings()->slackWebhookUrl = '$ALERTS_TEST_SLACK_BAD';

        try {
            $id = Hiccup::getInstance()->getRecorder()->capture(new RuntimeException('Slack set to the wrong thing'), Source::WEB);

            expect(Hiccup::getInstance()->getAlerts()->enabledChannels())->toBe([Alerts::CHANNEL_SLACK, Alerts::CHANNEL_EMAIL])
                ->and((bool)alertsTestRow($id)['slackPending'])->toBeTrue();
        } finally {
            putenv('ALERTS_TEST_SLACK_BAD');
            unset($_SERVER['ALERTS_TEST_SLACK_BAD']);
        }
    });
});
