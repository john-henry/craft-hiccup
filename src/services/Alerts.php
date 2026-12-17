<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

namespace johnhenry\hiccup\services;

use Carbon\CarbonImmutable;
use Closure;
use Craft;
use craft\base\Component;
use craft\db\Connection;
use craft\db\Query;
use craft\errors\SiteNotFoundException;
use craft\helpers\App;
use craft\helpers\Db;
use craft\helpers\Json;
use craft\helpers\Queue;
use craft\helpers\UrlHelper;
use craft\queue\Queue as CraftQueue;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\TransferException;
use InvalidArgumentException;
use johnhenry\hiccup\events\RecordEvent;
use johnhenry\hiccup\helpers\ErrorHeading;
use johnhenry\hiccup\helpers\ExceptionLogText;
use johnhenry\hiccup\Hiccup;
use johnhenry\hiccup\jobs\SendAlerts;
use johnhenry\hiccup\models\SettingsModel;
use johnhenry\hiccup\records\ActivityRecord;
use johnhenry\hiccup\records\ErrorRecord;
use johnhenry\hiccup\records\OccurrenceRecord;
use johnhenry\hiccup\storage\DbErrorStore;
use johnhenry\hiccupcore\AlertFacts;
use johnhenry\hiccupcore\AlertMessage;
use johnhenry\hiccupcore\Redactor;
use johnhenry\hiccupcore\SlackMessage;
use JsonException;
use Psr\Http\Message\ResponseInterface;
use SensitiveParameter;
use Throwable;

/**
 * Emails the configured recipients, and posts to a Slack channel, when an error is new or has come back.
 *
 * The alert carries the class and the location, where the error was caught
 * and raised, when it was first seen or came back, the counts, and a link to
 * the error in the control panel, with resolve and snooze links that open its
 * confirmation page. It never carries the message, a URL, request data or
 * anything about a user. Email and Slack are separate channels: each has
 * its own pending flag and last alert time, so a failure on one is retried
 * without sending the other again, and each can be on without the other.
 * An error is only marked pending on the channels that are on when it is
 * recorded, see [[enabledChannels()]].
 *
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */
class Alerts extends Component
{
    // =========================================================================
    // Const Properties
    // =========================================================================

    /**
     * @var int The most errors one run sends an alert for on each channel, so a backlog cannot build one huge job.
     */
    public const BATCH_SIZE = 50;

    /**
     * @var string The email channel.
     */
    public const CHANNEL_EMAIL = 'email';

    /**
     * @var string The Slack channel.
     */
    public const CHANNEL_SLACK = 'slack';

    /**
     * @var array<string, array{pending: string, alertedAt: string}> Each channel's pending flag and last alert time on the errors table, in the order a run sends them.
     *
     * Slack goes first: its time per run is bounded by the post timeout and
     * the pacing, while a slow mail transport is not.
     */
    public const CHANNEL_COLUMNS = [
        self::CHANNEL_SLACK => ['pending' => 'slackPending', 'alertedAt' => 'slackAlertedAt'],
        self::CHANNEL_EMAIL => ['pending' => 'alertPending', 'alertedAt' => 'lastAlertedAt'],
    ];

    /**
     * @var int The longest a `Retry-After` from Slack may put the follow-up run off, in seconds.
     */
    public const MAX_RETRY_AFTER = 3600;

    /**
     * @var int Seconds before the follow-up run that a run queues when a channel stopped early or filled its batch.
     */
    public const RETRY_DELAY = 180;

    /**
     * @var int The least time between two Slack posts in one process, in seconds, which is the rate Slack allows a webhook.
     */
    public const SLACK_INTERVAL = 1;

    /**
     * @var string[] The error codes Slack answers a 400 with when the message itself is at fault, so the next one can still go.
     */
    public const SLACK_MESSAGE_ERRORS = ['invalid_payload', 'invalid_blocks', 'no_text', 'too_many_attachments'];

    /**
     * @var int Seconds a Slack post may take, to connect and to answer, so an unreachable Slack can't hold up a run.
     */
    public const SLACK_TIMEOUT = 5;

    /**
     * @var string The cache key held while a follow-up run is waiting, so only one is queued at a time.
     */
    private const RETRY_CACHE_KEY = 'hiccup:alerts-retry';

    // =========================================================================
    // Static Properties
    // =========================================================================

    /**
     * @var string|null The ID of the last alert job this process queued, while it may still be waiting.
     */
    private static ?string $_queuedJobId = null;

    // =========================================================================
    // Private Properties
    // =========================================================================

    /**
     * @var (Closure(): ClientInterface)|null Builds the HTTP client Slack posts go through; Craft's Guzzle client when null.
     */
    private ?Closure $_slackClientFactory = null;

    /**
     * @var float|null When this process last posted an alert to Slack, as a Unix time with microseconds.
     */
    private ?float $_lastSlackPost = null;

    /**
     * @var (Closure(float): void)|null Waits the given number of seconds between Slack posts; `usleep()` when null.
     */
    private ?Closure $_slackPause = null;

    // =========================================================================
    // Public Methods
    // =========================================================================

    /**
     * Queues an alert job when the stored occurrence is a new or reopened error.
     *
     * Does nothing without a valid recipient or Slack webhook, or while a job
     * this process queued is still waiting: that job reads every pending
     * error when it runs, so it covers this one too. Once the job has been
     * picked up, the next new error queues another, which keeps a long-running
     * worker from waiting on a job another process ran. A failure is logged
     * and never thrown, because this runs while an error is being recorded.
     *
     * @param RecordEvent $event The after-record event.
     * @return void
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function handleRecord(RecordEvent $event): void
    {
        if (!$event->result->isNew && !$event->result->reopened) {
            return;
        }

        if ($this->_queuedJobWaiting()) {
            return;
        }

        try {
            if ($this->recipients() === [] && $this->slackWebhookUrl() === null) {
                return;
            }

            self::$_queuedJobId = $this->_outsideTransaction(static fn(): ?string => Queue::push(new SendAlerts()));
        } catch (Throwable $e) {
            self::$_queuedJobId = null;
            Craft::warning('Could not queue the alert job: ' . ExceptionLogText::describe($e), 'hiccup');
        }
    }

    /**
     * Returns the addresses alerts go to.
     *
     * @return array<int, string> The valid email addresses from the setting.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function recipients(): array
    {
        /** @var SettingsModel $settings */
        $settings = Hiccup::getInstance()->getSettings();

        return $this->parseRecipients($settings->alertRecipients);
    }

    /**
     * Returns the valid addresses in a recipients list.
     *
     * The list is comma separated. Each entry may be an environment variable,
     * which can itself hold several comma separated addresses. Invalid
     * addresses are dropped and logged without the address. Repeats are kept
     * once, compared without regard to case, in the spelling first given.
     *
     * @param string $list The recipients, as the setting holds them.
     * @return array<int, string> The valid email addresses.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function parseRecipients(string $list): array
    {
        $recipients = [];

        foreach (explode(',', $list) as $entry) {
            foreach (explode(',', (string)App::parseEnv(trim($entry))) as $address) {
                $address = trim($address);

                if ($address === '') {
                    continue;
                }

                if (filter_var($address, FILTER_VALIDATE_EMAIL) === false) {
                    $this->_warnInvalid($address);

                    continue;
                }

                $recipients[mb_strtolower($address)] ??= $address;
            }
        }

        return array_values($recipients);
    }

    /**
     * Returns the channels that are on, in the order a run sends them.
     *
     * A channel is on when its setting holds something in this environment:
     * for email, at least one entry that isn't empty once its environment
     * variable is read, and for Slack, a value whose variable is set here. An
     * empty setting, or a variable that isn't set here, is off, so errors are
     * never marked pending for it. A channel that is on but can't send, such
     * as recipients that are all invalid or a variable holding something other
     * than a Slack webhook, keeps its errors pending and logs a warning.
     *
     * @return list<string> The `CHANNEL_*` constants of the channels that are on.
     *
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public function enabledChannels(): array
    {
        /** @var SettingsModel $settings */
        $settings = Hiccup::getInstance()->getSettings();
        $on = [
            self::CHANNEL_SLACK => $this->_isSetHere($settings->slackWebhookUrl),
            self::CHANNEL_EMAIL => array_filter(explode(',', $settings->alertRecipients), fn(string $entry): bool => $this->_isSetHere($entry)) !== [],
        ];

        return array_keys(array_filter($on));
    }

    /**
     * Returns the Slack webhook URL alerts are posted to.
     *
     * Slack is off when the setting is empty or names a variable that isn't
     * set here, and nothing is logged. A setting that holds anything but a
     * Slack incoming webhook URL posts nothing and is logged at most once an
     * hour, without the value.
     *
     * @return string|null The URL, or null when nothing is to be posted.
     *
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public function slackWebhookUrl(): ?string
    {
        /** @var SettingsModel $settings */
        $settings = Hiccup::getInstance()->getSettings();

        if (!$this->_isSetHere($settings->slackWebhookUrl)) {
            return null;
        }

        $url = $this->resolveSlackWebhookUrl($settings->slackWebhookUrl);

        if ($url === null && Craft::$app->getCache()->add('hiccup:invalid-slack-webhook', 1, 3600)) {
            Craft::warning('The Slack webhook setting does not hold a Slack incoming webhook URL here, so no Slack alerts are posted.', 'hiccup');
        }

        return $url;
    }

    /**
     * Resolves a Slack webhook setting, usually an environment variable reference, to the URL it holds.
     *
     * Only `https://hooks.slack.com/services/...` is accepted, so the setting
     * can never point a request at another host.
     *
     * @param string $setting The setting's value.
     * @return string|null The URL, or null when it is empty or anything else.
     *
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public function resolveSlackWebhookUrl(string $setting): ?string
    {
        $url = App::parseEnv(trim($setting));

        if (!is_string($url)) {
            return null;
        }

        $url = trim($url);

        return SlackMessage::isWebhookUrl($url) ? $url : null;
    }

    /**
     * Sets how the HTTP client Slack posts go through is built.
     *
     * @param (Closure(): ClientInterface)|null $factory Builds the client, or null for Craft's Guzzle client.
     * @return void
     *
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public function setSlackClientFactory(?Closure $factory): void
    {
        $this->_slackClientFactory = $factory;
    }

    /**
     * Sets how the wait between two Slack alert posts is made.
     *
     * @param (Closure(float): void)|null $pause Waits the given number of seconds, or null for `usleep()`.
     * @return void
     *
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public function setSlackPause(?Closure $pause): void
    {
        $this->_slackPause = $pause;
    }

    /**
     * Posts a test message to a Slack webhook.
     *
     * Like the test email, it names no class, file or count, links to the
     * inbox only, and reads or changes no error. Failures are logged without
     * the URL.
     *
     * @param string $url The webhook URL, which must be a Slack incoming webhook URL.
     * @return bool Whether Slack accepted it.
     *
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public function sendTestSlack(#[SensitiveParameter] string $url): bool
    {
        try {
            /** @var SettingsModel $settings */
            $settings = Hiccup::getInstance()->getSettings();
            $payload = SlackMessage::payload($this->_testFacts(0, max(0, $settings->alertCooldownMinutes)));
        } catch (Throwable $e) {
            Craft::warning(sprintf('Could not build the Slack test message (%s).', $e::class), 'hiccup');

            return false;
        }

        return $this->_postSlack($url, $payload, 'the test message') === true;
    }

    /**
     * Sends a test alert to the given addresses.
     *
     * It names no class, file or count: it says alerts reach the address and
     * lists the installation, environment, number of recipients and
     * cooldown, and links to the inbox only. No error is read or changed, and
     * the cooldown and pending state are left alone. The warning logged here
     * on failure names only the exception class; Craft's mailer logs its own
     * failure details, which can include an address.
     *
     * @param array<int, string> $recipients The addresses to send to.
     * @return bool Whether the mailer sent it.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function sendTest(array $recipients): bool
    {
        try {
            /** @var SettingsModel $settings */
            $settings = Hiccup::getInstance()->getSettings();
            $message = $this->_composeTest(count($recipients), max(0, $settings->alertCooldownMinutes));

            $sent = Craft::$app->getMailer()
                ->compose()
                ->setTo($recipients)
                ->setSubject($message['subject'])
                ->setTextBody($message['body'])
                ->setHtmlBody($message['html'])
                ->send();
        } catch (Throwable $e) {
            Craft::warning(sprintf('Could not send the test alert (%s).', $e::class), 'hiccup');

            return false;
        }

        if (!$sent) {
            Craft::warning('The mailer did not send the test alert.', 'hiccup');
        }

        return $sent;
    }

    /**
     * Sends the alerts that are waiting, to Slack and by email.
     *
     * Each channel that can send takes up to 50 errors, oldest first, that
     * are pending on it and not inside the cooldown since its last alert on
     * it. One message goes to the Slack channel for each, at most one a
     * second, and one email to all recipients. Slack goes first. A message
     * that failed on its own leaves that error pending on that channel alone,
     * and the run carries on. A failure the next message would meet too, such
     * as an unreachable Slack, a Slack rate limit or a mailer that won't
     * send, stops that channel for the run.
     *
     * When a channel stopped for a reason that can pass, or filled its batch,
     * one delayed run is queued to carry on: after Slack's `Retry-After` for
     * a rate limit, otherwise after [[RETRY_DELAY]] seconds. A Slack refusal
     * that won't change by itself, such as a removed webhook, waits for the
     * next run instead.
     *
     * A channel that is off has its pending flags cleared, so turning it on
     * later doesn't send an alert for every error since. One that is on but
     * can't send, such as recipients that are all invalid, keeps its errors
     * pending.
     *
     * @return int The number of emails and Slack messages sent.
     *
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function sendPending(): int
    {
        self::$_queuedJobId = null;

        $enabled = $this->enabledChannels();
        $this->_clearOffChannels($enabled);
        $senders = $this->_senders($enabled);

        if ($senders === []) {
            if ($enabled !== []) {
                Craft::warning('Error alerts are waiting but no valid recipient or Slack webhook is set.', 'hiccup');
            }

            return 0;
        }

        /** @var SettingsModel $settings */
        $settings = Hiccup::getInstance()->getSettings();
        // A config file bypasses validation, so a negative cooldown counts as none.
        $cooldownMinutes = max(0, $settings->alertCooldownMinutes);
        $cutoff = CarbonImmutable::now('UTC')->subMinutes($cooldownMinutes);
        $sent = 0;
        $retryIn = null;

        foreach ($senders as $channel => $send) {
            $result = $this->_sendChannel($channel, $send, $cutoff);
            $sent += $result['sent'];

            if ($result['retryIn'] !== null) {
                $retryIn = min($retryIn ?? $result['retryIn'], $result['retryIn']);
            }
        }

        $this->_scheduleCooldownRun(array_keys($senders), $cutoff, $cooldownMinutes);

        if ($retryIn !== null) {
            $this->_scheduleRetry($retryIn);
        }

        return $sent;
    }

    /**
     * Makes a control panel URL absolute.
     *
     * A console or queue run cannot work the host out from the request, so a
     * relative URL gets the primary site's scheme and host in front. An
     * absolute one, which is the control panel's own base, is left alone.
     *
     * @param string $url The URL from `UrlHelper::cpUrl()`.
     * @return string
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function absolutise(string $url): string
    {
        if (UrlHelper::isAbsoluteUrl($url)) {
            return $url;
        }

        $base = (string)Craft::$app->getSites()->getPrimarySite()->getBaseUrl();

        return UrlHelper::hostInfo($base) . '/' . ltrim($url, '/');
    }

    // =========================================================================
    // Private Methods
    // =========================================================================

    /**
     * Returns whether the last alert job this process queued is still waiting to run.
     *
     * A queue that cannot report a job's status counts as not waiting, so a
     * new job is queued. A duplicate job is harmless: each error's alert is
     * claimed by one run only.
     *
     * @return bool
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _queuedJobWaiting(): bool
    {
        if (self::$_queuedJobId === null) {
            return false;
        }

        try {
            if ($this->_outsideTransaction(static fn(): bool => Craft::$app->getQueue()->isWaiting(self::$_queuedJobId))) {
                return true;
            }
        } catch (Throwable) {
        }

        self::$_queuedJobId = null;

        return false;
    }

    /**
     * Runs a queue call through the error store's connection while the request has a transaction open.
     *
     * The error is stored outside that transaction, so its alert job has to be
     * too: a rollback, or a fatal error that ends the request, would undo the
     * job and leave the error waiting for an alert nothing sends. A queue that
     * keeps its jobs anywhere but Craft's database is called as it is.
     *
     * @template T
     * @param Closure(): T $callback The queue call.
     * @return T
     * @throws Throwable If the queue call fails.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _outsideTransaction(Closure $callback): mixed
    {
        $queue = Craft::$app->getQueue();

        if (!$queue instanceof CraftQueue || !$queue->db instanceof Connection || $queue->db->getTransaction() === null) {
            return $callback();
        }

        $db = $queue->db;
        $queue->db = Hiccup::getInstance()->getRecorder()->getStore()->getConnection();

        try {
            return $callback();
        } finally {
            $queue->db = $db;
        }
    }

    /**
     * Returns whether a setting, or one entry of it, holds anything in this environment.
     *
     * An environment variable that isn't set here, or is set to nothing,
     * holds nothing.
     *
     * @param string $value The setting or entry, possibly an environment variable reference.
     * @return bool
     *
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _isSetHere(string $value): bool
    {
        $value = trim($value);

        if ($value === '') {
            return false;
        }

        $resolved = App::parseEnv($value);

        return $resolved !== null && (!is_string($resolved) || trim($resolved) !== '');
    }

    /**
     * Returns a sender for each channel that is on and can send now, in the order a run sends them.
     *
     * A sender takes an error row and returns true once the alert is sent,
     * or false when this alert failed and the next may still go. Any other
     * answer stops the channel for the run: a number of seconds after which a
     * follow-up run should try again, or null when only a change of settings
     * will help.
     *
     * @param string[] $enabled The channels that are on, from [[enabledChannels()]].
     * @return array<string, Closure(array<string, mixed>): (bool|int|null)>
     *
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _senders(array $enabled): array
    {
        $senders = [];
        $webhook = in_array(self::CHANNEL_SLACK, $enabled, true) ? $this->slackWebhookUrl() : null;
        $recipients = in_array(self::CHANNEL_EMAIL, $enabled, true) ? $this->recipients() : [];

        if ($webhook !== null) {
            $senders[self::CHANNEL_SLACK] = fn(array $row): bool|int|null => $this->_sendSlack($row, $webhook);
        }

        if ($recipients !== []) {
            $senders[self::CHANNEL_EMAIL] = fn(array $row): bool|int => $this->_send($row, $recipients);
        }

        return $senders;
    }

    /**
     * Clears the pending flags of each channel that is off.
     *
     * @param string[] $enabled The channels that are on, from [[enabledChannels()]].
     * @return void
     *
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _clearOffChannels(array $enabled): void
    {
        foreach (array_keys(self::CHANNEL_COLUMNS) as $channel) {
            if (in_array($channel, $enabled, true)) {
                continue;
            }

            $pending = self::CHANNEL_COLUMNS[$channel]['pending'];

            Db::update(ErrorRecord::tableName(), [$pending => false], [$pending => true], [], false);
        }
    }

    /**
     * Sends one channel's waiting alerts.
     *
     * @param string $channel The channel.
     * @param Closure(array<string, mixed>): (bool|int|null) $send Sends one error's alert on it, as [[_senders()]] describes.
     * @param CarbonImmutable $cutoff The time before which a last alert is out of cooldown.
     * @return array{sent: int, retryIn: int|null} The number sent, and the seconds after which a follow-up run should carry on, or null when none is needed.
     *
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _sendChannel(string $channel, Closure $send, CarbonImmutable $cutoff): array
    {
        ['pending' => $pending, 'alertedAt' => $alertedAt] = self::CHANNEL_COLUMNS[$channel];

        $rows = (new Query())
            ->from(ErrorRecord::tableName())
            ->where([$pending => true])
            ->andWhere(['or', [$alertedAt => null], ['<', $alertedAt, Db::prepareDateForDb($cutoff)]])
            ->orderBy(['lastSeen' => SORT_ASC, 'id' => SORT_ASC])
            ->limit(self::BATCH_SIZE)
            ->all();

        $sent = 0;
        // A full batch may have left more waiting behind it.
        $retryIn = count($rows) === self::BATCH_SIZE ? self::RETRY_DELAY : null;

        foreach ($rows as $row) {
            if (!$this->_claim((int)$row['id'], $channel)) {
                continue;
            }

            $result = $send($row);

            if ($result === true) {
                $sent++;

                continue;
            }

            $this->_release($row, $channel);

            if ($result === false) {
                continue;
            }

            $retryIn = $result;

            break;
        }

        return ['sent' => $sent, 'retryIn' => $retryIn];
    }

    /**
     * Claims an error's alert on one channel so that only one run sends it.
     *
     * The update only matches while the error is still pending on the
     * channel, so of two runs that selected the same row, one changes it and
     * the other changes nothing.
     *
     * @param int $id The error's ID.
     * @param string $channel The channel.
     * @return bool Whether this run now owns the alert.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _claim(int $id, string $channel): bool
    {
        ['pending' => $pending, 'alertedAt' => $alertedAt] = self::CHANNEL_COLUMNS[$channel];

        return Db::update(ErrorRecord::tableName(), [
            $pending => false,
            $alertedAt => Db::prepareDateForDb(CarbonImmutable::now('UTC')),
        ], ['id' => $id, $pending => true]) === 1;
    }

    /**
     * Hands a claimed alert back after it failed, so a later run retries it on that channel.
     *
     * @param array<string, mixed> $row The error row as it was before the claim.
     * @param string $channel The channel.
     * @return void
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _release(array $row, string $channel): void
    {
        ['pending' => $pending, 'alertedAt' => $alertedAt] = self::CHANNEL_COLUMNS[$channel];

        Db::update(ErrorRecord::tableName(), [
            $pending => true,
            $alertedAt => $row[$alertedAt],
        ], ['id' => $row['id']]);
    }

    /**
     * Queues a delayed run for the errors held back by the cooldown on any of the channels.
     *
     * The delay lasts until the earliest of those cooldowns ends, and is never
     * under a minute.
     *
     * @param string[] $channels The channels the run sent on.
     * @param CarbonImmutable $cutoff The time before which a last alert is out of cooldown.
     * @param int $cooldownMinutes The cooldown length.
     * @return void
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _scheduleCooldownRun(array $channels, CarbonImmutable $cutoff, int $cooldownMinutes): void
    {
        try {
            $earliest = null;

            foreach ($channels as $channel) {
                ['pending' => $pending, 'alertedAt' => $alertedAt] = self::CHANNEL_COLUMNS[$channel];

                $min = (new Query())
                    ->from(ErrorRecord::tableName())
                    ->where([$pending => true])
                    ->andWhere(['>=', $alertedAt, Db::prepareDateForDb($cutoff)])
                    ->min("[[$alertedAt]]");

                if ($min !== null && ($earliest === null || (string)$min < $earliest)) {
                    $earliest = (string)$min;
                }
            }

            if ($earliest === null) {
                return;
            }

            $ends = CarbonImmutable::createFromFormat('Y-m-d H:i:s', $earliest, 'UTC');
            $delay = max(60, (int)ceil($ends->getTimestamp() + $cooldownMinutes * 60 - time()));

            Queue::push(new SendAlerts(), delay: $delay);
        } catch (Throwable $e) {
            Craft::warning('Could not schedule the next alert run: ' . $e::class, 'hiccup');
        }
    }

    /**
     * Queues the delayed run that carries on after a channel stopped early or filled its batch.
     *
     * A cache entry that lasts until the run is due keeps it to one waiting
     * run, so runs that keep stopping, such as through a long Slack outage,
     * can't multiply their follow-ups.
     *
     * @param int $delay Seconds until the run.
     * @return void
     *
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _scheduleRetry(int $delay): void
    {
        $delay = max(1, $delay);

        try {
            if (!Craft::$app->getCache()->add(self::RETRY_CACHE_KEY, true, $delay)) {
                return;
            }

            Queue::push(new SendAlerts(), delay: $delay);
        } catch (Throwable $e) {
            Craft::warning('Could not schedule the follow-up alert run: ' . $e::class, 'hiccup');
        }
    }

    /**
     * Builds the alert email for one error, without sending it.
     *
     * @param array<string, mixed> $row The error row.
     * @return array{subject: string, preheader: string, body: string, html: string}
     * @throws InvalidArgumentException if an action URL is not absolute.
     * @throws SiteNotFoundException if there is no primary site.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _compose(array $row): array
    {
        return AlertMessage::compose($this->_facts($row));
    }

    /**
     * Returns the facts an alert for one error may carry, for any channel that sends it.
     *
     * The alert reads as "back" when the error's latest status change is a
     * reopening, so every channel tells the same story whatever it sent
     * before. It is headed by `ErrorHeading::classHeading()`, which never reads the
     * message, and the class is cut as `Redactor::className()` cuts it. From
     * the row, only the class, file, line, counts, environment, source, status
     * code, blamed plugin and first-seen time reach the alert, plus the
     * counts by source from the `source` tags; the blamed
     * plugin's version is read from the stored environment. Nothing from the
     * message, the request or the users does. A source the alert can't name
     * is logged as a warning and the alert reads it as a web error.
     *
     * @param array<string, mixed> $row The error row.
     * @return AlertFacts
     * @throws InvalidArgumentException if an action URL is not absolute.
     * @throws SiteNotFoundException if there is no primary site.
     *
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _facts(array $row): AlertFacts
    {
        $id = (int)$row['id'];
        $class = Redactor::className((string)$row['class']);
        $plugin = $row['plugin'] === null || $row['plugin'] === '' ? null : (string)$row['plugin'];
        $story = $this->_comeback($id);
        $reopened = $story['backSince'] !== null;
        $source = (string)$row['source'];

        if (!in_array($source, AlertFacts::SOURCES, true)) {
            Craft::warning("Error {$id} has a source alerts do not know, \"{$source}\", so its alert names it as a web error.", 'hiccup');
        }

        return new AlertFacts(
            siteName: $this->_siteName($id),
            class: $class,
            file: (string)$row['file'],
            line: (int)$row['line'],
            count: (int)$row['count'],
            userCount: (int)$row['userCount'],
            environment: (string)$row['environment'],
            reopened: $reopened,
            actionUrls: $this->_actionUrls($id),
            heading: ErrorHeading::classHeading($class),
            installation: Craft::$app->getSystemName(),
            source: $source,
            statusCode: $row['statusCode'] === null ? null : (int)$row['statusCode'],
            raisedIn: $plugin === null ? null : $this->_raisedIn($plugin, $row['lastContext'] ?? null),
            firstSeen: $this->_date($row['firstSeen']),
            resolvedAt: $story['resolvedAt'],
            backSince: $story['backSince'],
            sourceCounts: Hiccup::getInstance()->getInbox()->getSourceCounts([$id])[$id] ?? [],
        );
    }

    /**
     * Builds the test alert email, without sending it.
     *
     * @param int $recipientCount How many addresses it goes to.
     * @param int $cooldownMinutes The alert cooldown.
     * @return array{subject: string, preheader: string, body: string, html: string}
     * @throws InvalidArgumentException if an action URL is not absolute.
     * @throws SiteNotFoundException if there is no primary site.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _composeTest(int $recipientCount, int $cooldownMinutes): array
    {
        return AlertMessage::compose($this->_testFacts($recipientCount, $cooldownMinutes));
    }

    /**
     * Returns the facts of a test alert, for any channel that sends one.
     *
     * @param int $recipientCount How many addresses it goes to.
     * @param int $cooldownMinutes The alert cooldown.
     * @return AlertFacts
     * @throws InvalidArgumentException if an action URL is not absolute.
     * @throws SiteNotFoundException if there is no primary site.
     *
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _testFacts(int $recipientCount, int $cooldownMinutes): AlertFacts
    {
        return AlertFacts::test(
            installation: Craft::$app->getSystemName(),
            siteName: Craft::$app->getSites()->getPrimarySite()->getName(),
            environment: (string)Craft::$app->env,
            recipientCount: $recipientCount,
            cooldownMinutes: $cooldownMinutes,
            actionUrls: ['view' => $this->_cpUrl('hiccup'), 'settings' => $this->_settingsUrl()],
        );
    }

    /**
     * Returns the name of the site an error last happened on, from its newest occurrence's `site` tag.
     *
     * Falls back to the primary site when the occurrence has no site tag or
     * names a site that no longer exists. A site's name is set by the site's
     * admins, so it carries nothing about a visitor.
     *
     * @param int $id The error's ID.
     * @return string
     * @throws SiteNotFoundException if there is no primary site.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _siteName(int $id): string
    {
        $tags = (new Query())
            ->select(['tags'])
            ->from(OccurrenceRecord::tableName())
            ->where(['errorId' => $id])
            ->orderBy(['occurredAt' => SORT_DESC, 'id' => SORT_DESC])
            ->limit(1)
            ->scalar();
        $decoded = is_string($tags) ? Json::decodeIfJson($tags) : null;
        $handle = is_array($decoded) ? ($decoded['site'] ?? null) : null;
        $handle = is_array($handle) ? ($handle[0] ?? null) : $handle;
        $sites = Craft::$app->getSites();
        $site = is_string($handle) && $handle !== '' ? $sites->getSiteByHandle($handle, true) : null;

        return ($site ?? $sites->getPrimarySite())->getName();
    }

    /**
     * Returns a blamed plugin's name, with the version recorded in the error's stored environment when there is one.
     *
     * @param string $plugin The plugin or `module:` handle.
     * @param mixed $lastContext The error's stored environment, as JSON.
     * @return string
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _raisedIn(string $plugin, mixed $lastContext): string
    {
        $inbox = Hiccup::getInstance()->getInbox();
        $context = is_string($lastContext) ? Json::decodeIfJson($lastContext) : null;
        $version = $inbox->pluginVersion($plugin, is_array($context) ? $context : null);
        $label = $inbox->getPluginLabel($plugin);

        return $version !== null ? "$label $version" : $label;
    }

    /**
     * Returns when a reopened error came back, and when it was resolved before that.
     *
     * Reads the error's two latest status changes. `backSince` is set when
     * the latest is a reopening, and `resolvedAt` when the change before it
     * is a resolve; an error that came back from a snooze has none.
     *
     * @param int $id The error's ID.
     * @return array{resolvedAt: CarbonImmutable|null, backSince: CarbonImmutable|null}
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _comeback(int $id): array
    {
        $changes = (new Query())
            ->select(['action', 'dateCreated'])
            ->from(ActivityRecord::tableName())
            ->where([
                'errorId' => $id,
                'action' => [Inbox::ACTION_RESOLVED, Inbox::ACTION_UNRESOLVED, Inbox::ACTION_SNOOZED, DbErrorStore::ACTION_REOPENED],
            ])
            ->orderBy(['dateCreated' => SORT_DESC, 'id' => SORT_DESC])
            ->limit(2)
            ->all();

        if (($changes[0]['action'] ?? null) !== DbErrorStore::ACTION_REOPENED) {
            return ['resolvedAt' => null, 'backSince' => null];
        }

        return [
            'resolvedAt' => ($changes[1]['action'] ?? null) === Inbox::ACTION_RESOLVED ? $this->_date($changes[1]['dateCreated']) : null,
            'backSince' => $this->_date($changes[0]['dateCreated']),
        ];
    }

    /**
     * Reads a database datetime, which is naive UTC, as a UTC time.
     *
     * @param mixed $value The stored value.
     * @return CarbonImmutable|null Null for an empty or unreadable value.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _date(mixed $value): ?CarbonImmutable
    {
        if (!is_string($value) || $value === '') {
            return null;
        }

        $date = CarbonImmutable::createFromFormat('Y-m-d H:i:s', $value, 'UTC');

        return $date instanceof CarbonImmutable ? $date : null;
    }

    /**
     * Sends the alert for one error.
     *
     * An alert that can't be put together is skipped on its own. Every alert
     * goes to the same recipients through the same transport, so when the
     * mailer won't send one, which is how Craft reports a transport failure,
     * the rest of the run's emails would fail too and the channel stops.
     *
     * @param array<string, mixed> $row The error row.
     * @param array<int, string> $recipients The addresses to send to.
     * @return bool|int True once sent, false when this alert could not be built, or [[RETRY_DELAY]] when the mailer failed.
     *
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _send(array $row, array $recipients): bool|int
    {
        try {
            $message = $this->_compose($row);
        } catch (Throwable $e) {
            Craft::warning(sprintf('Could not build the alert for error %d (%s).', $row['id'], $e::class), 'hiccup');

            return false;
        }

        try {
            $sent = Craft::$app->getMailer()
                ->compose()
                ->setTo($recipients)
                ->setSubject($message['subject'])
                ->setTextBody($message['body'])
                ->setHtmlBody($message['html'])
                ->send();
        } catch (Throwable $e) {
            Craft::warning(sprintf('Could not send the alert for error %d (%s), so the run sends no more email.', $row['id'], $e::class), 'hiccup');

            return self::RETRY_DELAY;
        }

        if (!$sent) {
            Craft::warning(sprintf('The mailer did not send the alert for error %d, so the run sends no more email.', $row['id']), 'hiccup');

            return self::RETRY_DELAY;
        }

        return true;
    }

    /**
     * Posts the alert for one error to Slack, at most one post a second.
     *
     * The payload is built from the same facts as the email.
     *
     * @param array<string, mixed> $row The error row.
     * @param string $url The webhook URL.
     * @return bool|int|null As [[_postSlack()]], or false when this alert could not be built.
     *
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _sendSlack(array $row, #[SensitiveParameter] string $url): bool|int|null
    {
        try {
            $payload = SlackMessage::payload($this->_facts($row));
        } catch (Throwable $e) {
            Craft::warning(sprintf('Could not build the Slack alert for error %d (%s).', $row['id'], $e::class), 'hiccup');

            return false;
        }

        $this->_paceSlack();

        return $this->_postSlack($url, $payload, sprintf('the alert for error %d', $row['id']));
    }

    /**
     * Waits, when needed, so that Slack posts from this process are at least [[SLACK_INTERVAL]] apart.
     *
     * @return void
     *
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _paceSlack(): void
    {
        if ($this->_lastSlackPost !== null) {
            $wait = $this->_lastSlackPost + self::SLACK_INTERVAL - microtime(true);

            if ($wait > 0) {
                ($this->_slackPause ?? static function(float $seconds): void {
                    usleep((int)ceil($seconds * 1000000));
                })($wait);
            }
        }

        $this->_lastSlackPost = microtime(true);
    }

    /**
     * Posts a payload to a Slack webhook and sorts the outcome.
     *
     * The URL is checked again here, so nothing but a Slack incoming webhook
     * is ever requested, and redirects are not followed. The URL is a secret,
     * so it never reaches the log: a failure logs the status and Slack's
     * short error code, or the exception class, only.
     *
     * What comes back says what the next post can expect. A payload that
     * won't encode, an exception that isn't a transfer failure, or a 400 for
     * one of the [[SLACK_MESSAGE_ERRORS]] is about this message alone. A
     * transfer failure (no connection, a timeout) or a server error can pass,
     * and a 429 names when to come back. Any other refusal, such as a removed
     * webhook, an archived channel or a revoked token, lasts until someone
     * changes it.
     *
     * @param string $url The webhook URL.
     * @param array<string, mixed> $payload The payload.
     * @param string $what What is being posted, for the log.
     * @return bool|int|null True once Slack accepted it, false when only this message failed, the seconds to wait before trying again, or null when posting can't succeed until the webhook is changed.
     *
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _postSlack(#[SensitiveParameter] string $url, array $payload, string $what): bool|int|null
    {
        if (!SlackMessage::isWebhookUrl($url)) {
            Craft::warning("Did not post $what to Slack: the webhook is not a Slack incoming webhook URL.", 'hiccup');

            return null;
        }

        try {
            $body = json_encode($payload, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            Craft::warning("Could not encode $what for Slack.", 'hiccup');

            return false;
        }

        $factory = $this->_slackClientFactory ?? static fn(): ClientInterface => Craft::createGuzzleClient();

        try {
            $response = $factory()->request('POST', $url, [
                'body' => $body,
                'headers' => ['Content-Type' => 'application/json'],
                'timeout' => self::SLACK_TIMEOUT,
                'connect_timeout' => self::SLACK_TIMEOUT,
                'http_errors' => false,
                'allow_redirects' => false,
            ]);
        } catch (TransferException $e) {
            // Guzzle's own message quotes the URL, so only the class is logged.
            Craft::warning(sprintf('Could not post %s to Slack (%s).', $what, $e::class), 'hiccup');

            return self::RETRY_DELAY;
        } catch (Throwable $e) {
            Craft::warning(sprintf('Could not post %s to Slack (%s).', $what, $e::class), 'hiccup');

            return false;
        }

        $status = $response->getStatusCode();

        if ($status >= 200 && $status < 300) {
            return true;
        }

        $code = trim(mb_substr((string)$response->getBody(), 0, 100));
        $code = preg_match('/^[a-z_]{1,64}$/', $code) === 1 ? $code : null;

        Craft::warning(sprintf('Slack refused %s (%d%s).', $what, $status, $code !== null ? ": $code" : ''), 'hiccup');

        return match (true) {
            $status === 429 => $this->_retryAfter($response),
            $status >= 500 => self::RETRY_DELAY,
            $status === 400 && in_array($code, self::SLACK_MESSAGE_ERRORS, true) => false,
            default => null,
        };
    }

    /**
     * Returns how long Slack asked to wait after a 429, within one second and [[MAX_RETRY_AFTER]].
     *
     * @param ResponseInterface $response Slack's answer.
     * @return int Seconds, or [[RETRY_DELAY]] when the answer gives no number.
     *
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _retryAfter(ResponseInterface $response): int
    {
        $header = trim($response->getHeaderLine('Retry-After'));

        if (!ctype_digit($header)) {
            return self::RETRY_DELAY;
        }

        return max(1, min(self::MAX_RETRY_AFTER, (int)$header));
    }

    /**
     * Logs that an address in the settings is invalid, at most once an hour per address.
     *
     * The address itself stays out of the log.
     *
     * @param string $address The invalid address.
     * @return void
     *
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _warnInvalid(string $address): void
    {
        if (!Craft::$app->getCache()->add('hiccup:invalid-alert-address:' . sha1($address), 1, 3600)) {
            return;
        }

        Craft::warning('Ignored an invalid email address in the alert settings.', 'hiccup');
    }

    /**
     * Returns an absolute control panel URL.
     *
     * @param string $path The control panel path.
     * @param array<string, int|string> $params The query string params.
     * @return string
     *
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _cpUrl(string $path, array $params = []): string
    {
        return $this->absolutise(UrlHelper::cpUrl($path, $params));
    }

    /**
     * Returns the links the alert opens: the error, its confirmation pages and the alert settings.
     *
     * The resolve and snooze links open the confirmation page; nothing changes
     * until a signed-in user posts that page's form.
     *
     * @param int $id The error's ID.
     * @return array{resolve: string, snooze24: string, snooze168: string, view: string, settings: string}
     *
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _actionUrls(int $id): array
    {
        $confirm = "hiccup/errors/$id/confirm";

        return [
            'resolve' => $this->_cpUrl($confirm, ['do' => 'resolve']),
            'snooze24' => $this->_cpUrl($confirm, ['do' => 'snooze', 'hours' => 24]),
            'snooze168' => $this->_cpUrl($confirm, ['do' => 'snooze', 'hours' => 168]),
            'view' => $this->_cpUrl('hiccup/errors/' . $id),
            'settings' => $this->_settingsUrl(),
        ];
    }

    /**
     * Returns the link to the Alerts tab of the plugin's settings, which the alert footer offers.
     *
     * @return string
     *
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _settingsUrl(): string
    {
        return $this->_cpUrl('hiccup/settings') . '#hc-settings-alerts';
    }
}
