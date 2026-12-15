<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

use Carbon\CarbonImmutable;
use craft\db\Query;
use craft\db\Table;
use craft\elements\User;
use craft\enums\CmsEdition;
use craft\helpers\Db;
use craft\helpers\Json;
use craft\helpers\StringHelper;
use craft\services\UserPermissions;
use johnhenry\hiccup\controllers\EraseController;
use johnhenry\hiccup\controllers\ErrorsController;
use johnhenry\hiccup\helpers\RequestContext;
use johnhenry\hiccup\Hiccup;
use johnhenry\hiccup\records\ActivityRecord;
use johnhenry\hiccup\records\ErrorDayRecord;
use johnhenry\hiccup\records\ErrorRecord;
use johnhenry\hiccup\records\ErrorTagRecord;
use johnhenry\hiccup\records\ErrorUserRecord;
use johnhenry\hiccup\records\OccurrenceRecord;
use johnhenry\hiccup\services\ErasureLog;
use johnhenry\hiccup\services\Retention;
use johnhenry\hiccupcore\Status;
use markhuot\craftpest\factories\User as UserFactory;
use yii\web\ForbiddenHttpException;

// What the Hiccup Personal Data utility promises: deleting a user takes what
// Hiccup linked to them, erasing leaves the aggregates, and the address
// searched for is never stored or logged. Helper names carry a `privacyTest`
// prefix: Pest loads every test file into one process.

beforeEach(function() {
    $this->originalEdition = Craft::$app->edition;
    Craft::$app->edition = CmsEdition::Pro;

    $this->originalPermissions = Craft::$app->getUserPermissions();
    $this->grants = new ArrayObject();
    $grants = $this->grants;

    Craft::$app->set('userPermissions', new class($grants) extends UserPermissions {
        /**
         * @param ArrayObject<int, string[]> $grants Permission names by user id.
         */
        public function __construct(private ArrayObject $grants)
        {
            parent::__construct();
        }

        /**
         * @inheritdoc
         */
        public function getPermissionsByUserId(int $userId): array
        {
            return array_map('strtolower', $this->grants[$userId] ?? []);
        }

        /**
         * @inheritdoc
         */
        public function doesUserHavePermission(int $userId, string $checkPermission): bool
        {
            return in_array(strtolower($checkPermission), $this->getPermissionsByUserId($userId), true);
        }
    });

    Db::delete(Retention::PENDING_TABLE);
});

afterEach(function() {
    Craft::$app->set('userPermissions', $this->originalPermissions);
    Craft::$app->edition = $this->originalEdition;
});

/**
 * Saves a user and returns it.
 *
 * @param string $email The address.
 * @return User
 */
function privacyTestUser(string $email): User
{
    $user = new User();
    $user->username = 'privacy-' . StringHelper::randomString(10);
    $user->email = $email;
    expect(Craft::$app->getElements()->saveElement($user))->toBeTrue();

    return $user;
}

/**
 * Inserts an error row and returns its id.
 *
 * @param array<string, mixed> $attributes Column overrides.
 * @return int
 */
function privacyTestError(array $attributes = []): int
{
    $now = CarbonImmutable::now('UTC');

    Db::insert(ErrorRecord::tableName(), array_merge([
        'fingerprint' => sha1(StringHelper::randomString(20)),
        'class' => 'App\\Checkout\\PaymentException',
        'message' => 'The payment could not be taken',
        'file' => 'modules/Checkout.php',
        'line' => 42,
        'source' => 'web',
        'url' => 'https://site.test/checkout',
        'statusCode' => 500,
        'environment' => 'production',
        'status' => Status::UNRESOLVED,
        'count' => 9,
        'userCount' => 0,
        'anonymousCount' => 3,
        'firstSeen' => Db::prepareDateForDb($now->subDays(3)),
        'lastSeen' => Db::prepareDateForDb($now),
        'dateCreated' => Db::prepareDateForDb($now),
        'dateUpdated' => Db::prepareDateForDb($now),
        'uid' => StringHelper::UUID(),
    ], $attributes));

    return (int)Craft::$app->getDb()->getLastInsertID(ErrorRecord::tableName());
}

/**
 * Gives a user a row on an error, or the bare row retention leaves behind.
 *
 * @param int $errorId The error id.
 * @param int $userId The user id.
 * @param bool $bare Whether it is a bare row.
 * @return void
 */
function privacyTestRow(int $errorId, int $userId, bool $bare = false): void
{
    $now = Db::prepareDateForDb(CarbonImmutable::now('UTC'));

    Db::insert(ErrorUserRecord::tableName(), [
        'errorId' => $errorId,
        'userId' => $userId,
        'count' => 2,
        'firstSeen' => $now,
        'lastSeen' => $bare ? null : $now,
        'lastUrl' => $bare ? null : 'https://site.test/checkout?step=2',
        'lastMethod' => $bare ? null : 'POST',
    ]);
}

/**
 * Stores an occurrence and returns its id.
 *
 * @param int $errorId The error id.
 * @param int|null $userId The user it was recorded for.
 * @param string $message The message.
 * @param array<string, mixed>|null $body The posted fields, kept as the request body.
 * @return int
 */
function privacyTestOccurrence(int $errorId, ?int $userId, string $message = 'The payment could not be taken', ?array $body = null): int
{
    Db::insert(OccurrenceRecord::tableName(), [
        'errorId' => $errorId,
        'occurredAt' => Db::prepareDateForDb(CarbonImmutable::now('UTC')),
        'source' => 'web',
        'message' => $message,
        'url' => 'https://site.test/checkout',
        'userId' => $userId,
        'frames' => '[]',
        'request' => $body === null ? null : Json::encode(['method' => 'POST', 'url' => 'https://site.test/checkout', 'headers' => [], 'body' => $body]),
        'tags' => '{}',
    ]);

    return (int)Craft::$app->getDb()->getLastInsertID(OccurrenceRecord::tableName());
}

/**
 * Returns a column of an error row.
 *
 * @param int $errorId The error id.
 * @param string $column The column.
 * @return mixed
 */
function privacyTestErrorValue(int $errorId, string $column): mixed
{
    return (new Query())->select([$column])->from(ErrorRecord::tableName())->where(['id' => $errorId])->scalar();
}

/**
 * Returns every row of Hiccup's own tables, and Craft's queue, as one string.
 *
 * @return string
 */
function privacyTestStoredText(): string
{
    $text = '';

    foreach ([ErrorRecord::tableName(), OccurrenceRecord::tableName(), ErrorUserRecord::tableName(), ErrorTagRecord::tableName(), ActivityRecord::tableName(), ErrorDayRecord::tableName(), Retention::PENDING_TABLE, ErasureLog::TABLE] as $table) {
        $text .= Json::encode((new Query())->from($table)->all());
    }

    foreach ((new Query())->select(['job', 'description'])->from(Table::QUEUE)->all() as $job) {
        $text .= (string)$job['job'] . (string)$job['description'];
    }

    return strtolower(rawurldecode($text));
}

describe('Deleting a user in Craft', function() {
    it('removes everything Hiccup linked to the user and leaves the aggregates', function(bool $hard) {
        $user = privacyTestUser('niamh-' . StringHelper::randomString(6) . '@example.com');
        $other = privacyTestUser('ann-' . StringHelper::randomString(6) . '@example.com');
        $error = privacyTestError(['userCount' => 2]);
        $old = privacyTestError(['userCount' => 1, 'status' => Status::RESOLVED]);
        privacyTestRow($error, (int)$user->id);
        privacyTestRow($error, (int)$other->id);
        // The bare row retention leaves behind still goes with the user.
        privacyTestRow($old, (int)$user->id, true);
        $own = privacyTestOccurrence($error, (int)$user->id, 'The payment could not be taken', ['note' => 'Leave it with the neighbour']);
        $kept = privacyTestOccurrence($error, (int)$other->id);
        $anonymous = privacyTestOccurrence($error, null);
        Db::insert(ErrorDayRecord::tableName(), ['errorId' => $error, 'day' => CarbonImmutable::now('UTC')->format('Y-m-d'), 'count' => 9]);
        Db::insert(ErrorTagRecord::tableName(), ['errorId' => $error, 'tagKey' => 'plan', 'tagValue' => 'Gold', 'count' => 9]);
        // The user once resolved an error as a team member: that history is not diagnostic data about them.
        Db::insert(ActivityRecord::tableName(), ['errorId' => $old, 'action' => 'resolved', 'userId' => $user->id, 'dateCreated' => Db::prepareDateForDb(CarbonImmutable::now('UTC'))]);

        expect(Craft::$app->getElements()->deleteElement($user, $hard))->toBeTrue();

        expect((new Query())->from(ErrorUserRecord::tableName())->where(['userId' => $user->id])->exists())->toBeFalse()
            ->and((new Query())->from(OccurrenceRecord::tableName())->where(['id' => $own])->exists())->toBeFalse()
            ->and((new Query())->from(OccurrenceRecord::tableName())->where(['userId' => $user->id])->exists())->toBeFalse()
            ->and((new Query())->from(Retention::PENDING_TABLE)->where(['userId' => $user->id])->exists())->toBeFalse()
            ->and(Hiccup::getInstance()->getRetention()->getLeftoverUsers()['total'])->toBe(0)
            // One off the count of each error they were on; everything else about the errors stays.
            ->and((int)privacyTestErrorValue($error, 'userCount'))->toBe(1)
            ->and((int)privacyTestErrorValue($old, 'userCount'))->toBe(0)
            ->and((int)privacyTestErrorValue($error, 'count'))->toBe(9)
            ->and((int)privacyTestErrorValue($error, 'anonymousCount'))->toBe(3)
            ->and(privacyTestErrorValue($error, 'message'))->toBe('The payment could not be taken')
            ->and(privacyTestErrorValue($error, 'url'))->toBe('https://site.test/checkout')
            ->and((int)(new Query())->select(['count'])->from(ErrorDayRecord::tableName())->where(['errorId' => $error])->scalar())->toBe(9)
            ->and((new Query())->select(['tagValue'])->from(ErrorTagRecord::tableName())->where(['errorId' => $error])->column())->toBe(['Gold'])
            ->and(array_map('intval', (new Query())->select(['userId'])->from(ErrorUserRecord::tableName())->where(['errorId' => $error])->column()))->toBe([(int)$other->id])
            ->and(array_map('intval', (new Query())->select(['id'])->from(OccurrenceRecord::tableName())->where(['errorId' => $error])->orderBy(['id' => SORT_ASC])->column()))->toBe([$kept, $anonymous]);

        // The activity entry stays; a delete for good clears who acted, as the foreign key says.
        $actor = (new Query())->select(['userId'])->from(ActivityRecord::tableName())->where(['errorId' => $old])->scalar();
        expect($actor === null ? null : (int)$actor)->toBe($hard ? null : (int)$user->id);
    })->with([
        'to the trash' => [false],
        'for good' => [true],
    ]);
});

describe('Erasing remaining data and erasing a user who still exists', function() {
    it('deletes the user\'s rows and occurrences and leaves the error\'s totals, messages, URLs and tags', function(string $how) {
        $user = privacyTestUser('bob@example.com');
        $error = privacyTestError(['userCount' => 1, 'message' => 'Bounce from bob@example.com', 'lastChain' => Json::encode([['class' => 'PDOException', 'message' => 'x', 'file' => 'a.php', 'line' => 1]])]);
        privacyTestRow($error, (int)$user->id);
        privacyTestOccurrence($error, (int)$user->id);
        Db::insert(ErrorTagRecord::tableName(), ['errorId' => $error, 'tagKey' => 'customer', 'tagValue' => 'bob@example.com', 'count' => 1]);
        $before = (new Query())->from(ErrorRecord::tableName())->where(['id' => $error])->one();

        match ($how) {
            'residual' => (function() use ($user) {
                Db::update(Table::ELEMENTS, ['dateDeleted' => Db::prepareDateForDb(CarbonImmutable::now('UTC'))], ['id' => $user->id]);
                expect((new Retention())->cleanUpLeftoverUsers()['users'])->toBe(1);
            })(),
            'live' => expect((new Retention())->eraseLiveUser((int)$user->id, 'bob@example.com'))->toBe(['users' => 1, 'occurrences' => 1, 'errors' => 1]),
        };

        $after = (new Query())->from(ErrorRecord::tableName())->where(['id' => $error])->one();

        expect((new Query())->from(ErrorUserRecord::tableName())->where(['userId' => $user->id])->exists())->toBeFalse()
            ->and((new Query())->from(OccurrenceRecord::tableName())->where(['userId' => $user->id])->exists())->toBeFalse()
            ->and((int)$after['userCount'])->toBe(0)
            // Erasing a user is not erasing an address: the message and tag that hold it are left for the search by email address.
            ->and(array_diff_key($after, ['userCount' => true, 'dateUpdated' => true]))->toBe(array_diff_key($before, ['userCount' => true, 'dateUpdated' => true]))
            ->and((new Query())->select(['tagValue'])->from(ErrorTagRecord::tableName())->where(['errorId' => $error])->column())->toBe(['bob@example.com']);
    })->with(['residual', 'live']);
});

/**
 * Posts to an erase action as JSON, expects a 200 and returns the decoded answer.
 *
 * @param string $action The action, after `hiccup/erase/`.
 * @param array<string, mixed> $body The body.
 * @return array<string, mixed>
 */
function privacyTestPost(string $action, array $body = []): array
{
    return Json::decode(test()->postJson('actions/hiccup/erase/' . $action, $body)->assertOk()->content);
}

describe('Results, counts and links before and after erasure', function() {
    beforeEach(function() {
        $this->actingAs(UserFactory::factory()->admin(true)->create());
        $this->bob = privacyTestUser('bob@example.com');
        $this->bob->fullName = 'Bob Byrne';
        expect(Craft::$app->getElements()->saveElement($this->bob))->toBeTrue();
        $this->ann = privacyTestUser('ann@example.com');
        $this->ann->fullName = 'Ann Walsh';
        expect(Craft::$app->getElements()->saveElement($this->ann))->toBeTrue();
        $this->cara = privacyTestUser('cara@example.com');
        $this->cara->fullName = 'Cara Trashed';
        expect(Craft::$app->getElements()->saveElement($this->cara))->toBeTrue();

        $this->checkout = privacyTestError(['userCount' => 3]);
        $this->contact = privacyTestError(['userCount' => 2, 'class' => 'App\\Contact\\MailerException']);
        $this->form = privacyTestError(['class' => 'App\\Forms\\SubmitException']);
        $this->unrelated = privacyTestError(['userCount' => 1, 'class' => 'App\\Search\\IndexException']);

        privacyTestRow($this->checkout, (int)$this->bob->id);
        privacyTestRow($this->contact, (int)$this->bob->id);
        privacyTestOccurrence($this->checkout, (int)$this->bob->id);
        privacyTestOccurrence($this->checkout, (int)$this->bob->id);
        privacyTestOccurrence($this->contact, (int)$this->bob->id);
        privacyTestRow($this->checkout, (int)$this->ann->id);
        privacyTestOccurrence($this->checkout, (int)$this->ann->id);
        privacyTestRow($this->unrelated, (int)$this->ann->id);
        privacyTestOccurrence($this->unrelated, (int)$this->ann->id);
        // Someone not signed in typed Bob's address into a form.
        privacyTestOccurrence($this->form, null, 'Could not submit', ['email' => 'bob@example.com']);
        privacyTestRow($this->contact, (int)$this->cara->id);
        privacyTestOccurrence($this->contact, (int)$this->cara->id);
        privacyTestRow($this->checkout, (int)$this->cara->id);
        Db::update(Table::ELEMENTS, ['dateDeleted' => Db::prepareDateForDb(CarbonImmutable::now('UTC'))], ['id' => $this->cara->id]);

        $this->untouched = static fn(array $users, array $errors) => Json::encode([
            (new Query())->from(ErrorUserRecord::tableName())->where(['userId' => $users])->orderBy(['id' => SORT_ASC])->all(),
            (new Query())->from(OccurrenceRecord::tableName())->where(['userId' => $users])->orderBy(['id' => SORT_ASC])->all(),
            (new Query())->from(ErrorRecord::tableName())->where(['id' => $errors])->orderBy(['id' => SORT_ASC])->all(),
        ]);
    });

    it('shows no more about an account than its name or id, its status counts and its edit page, and never the address', function() {
        $found = privacyTestPost('find', ['email' => 'bob@example.com']);
        $text = strtolower(Json::encode($found));

        expect(array_keys($found))->toBe(['success', 'address', 'summary', 'errors', 'occurrences', 'users', 'liveUsers'])
            ->and($found['address'])->toBe('b•••@example.com')
            ->and($found['liveUsers'])->toBe([[
                'id' => (int)$this->bob->id,
                'name' => 'Bob Byrne',
                'cpEditUrl' => $this->bob->getCpEditUrl(),
                'errors' => 2,
                'occurrences' => 3,
            ]])
            ->and(array_keys($found['errors'][0]))->toBe(['id', 'class', 'lastSeen', 'lastSeenExact', 'occurrences', 'message', 'url', 'details', 'userUrls', 'tags', 'cpUrl'])
            ->and($text)->not->toContain('bob@example.com')
            ->and($text)->not->toContain('ann walsh')
            ->and($text)->not->toContain('ann@example.com')
            ->and($text)->not->toContain('cara')
            // Only the anonymous form post is an additional match; Bob's own data is counted on his account.
            ->and($found['summary'])->toBe(['errors' => 1, 'occurrences' => 1, 'messages' => 0, 'urls' => 0, 'details' => 0, 'records' => 0, 'tags' => 0, 'users' => 0]);
    });

    it('counts an existing user as their erase counts, links to their account, and shows neither once erased, leaving the account and everyone else alone', function() {
        $before = ($this->untouched)([(int)$this->ann->id], [$this->unrelated]);
        $found = privacyTestPost('find', ['email' => 'bob@example.com']);
        $account = $found['liveUsers'][0];

        $erased = privacyTestPost('erase-user', ['email' => 'bob@example.com', 'userId' => $this->bob->id, 'confirmed' => true]);
        $after = privacyTestPost('find', ['email' => 'bob@example.com']);

        // The confirmation's numbers come from the same counts the erase removes.
        expect([$erased['users'], $erased['occurrences']])->toBe([$account['errors'], $account['occurrences']])
            ->and($account['cpEditUrl'])->toContain('users/' . $this->bob->id)
            ->and(User::find()->id($this->bob->id)->one()?->email)->toBe('bob@example.com')
            ->and($after['liveUsers'])->toBe([])
            // The anonymous match is still found, and nothing else.
            ->and($after['summary'])->toBe($found['summary'])
            ->and(($this->untouched)([(int)$this->ann->id], [$this->unrelated]))->toBe($before)
            ->and((int)privacyTestErrorValue($this->checkout, 'userCount'))->toBe(2)
            ->and((int)privacyTestErrorValue($this->contact, 'userCount'))->toBe(1)
            ->and((int)(new Query())->from(ErrorUserRecord::tableName())->where(['userId' => $this->cara->id])->count())->toBe(2);

        expect(privacyTestPost('erase', ['email' => 'bob@example.com']))->toMatchArray(['outcome' => 'completed', 'occurrences' => 1, 'errorsTouched' => 1])
            ->and(privacyTestPost('find', ['email' => 'bob@example.com']))->toMatchArray(['errors' => [], 'liveUsers' => [], 'occurrences' => 0, 'users' => 0])
            ->and(($this->untouched)([(int)$this->ann->id], [$this->unrelated]))->toBe($before);
    });

    it('erases a trashed account found by address, and a user deleted for good from the remaining data, with the counts the page showed', function() {
        $before = ($this->untouched)([(int)$this->ann->id, (int)$this->bob->id], [$this->unrelated]);
        $found = privacyTestPost('find', ['email' => 'cara@example.com']);
        $leftovers = Hiccup::getInstance()->getRetention()->getLeftoverUsers();
        $listed = array_column($leftovers['users'], null, 'id')[(int)$this->cara->id];

        expect($found['liveUsers'])->toBe([])
            ->and($found['summary']['users'])->toBe(1)
            ->and($found['summary']['occurrences'])->toBe(1)
            ->and($listed)->toMatchArray(['trashed' => true, 'errors' => 2, 'occurrences' => 1]);

        expect(privacyTestPost('erase', ['email' => 'cara@example.com']))->toMatchArray(['outcome' => 'completed', 'occurrences' => 1, 'errorsTouched' => 2])
            ->and((new Query())->from(ErrorUserRecord::tableName())->where(['userId' => $this->cara->id])->exists())->toBeFalse()
            ->and(Hiccup::getInstance()->getRetention()->getLeftoverUsers()['total'])->toBe(0)
            ->and(privacyTestPost('find', ['email' => 'cara@example.com'])['summary']['users'])->toBe(0)
            // The account itself stays in the trash.
            ->and(User::find()->id($this->cara->id)->status(null)->trashed()->exists())->toBeTrue();

        // A user deleted for good while Hiccup was off leaves rows with no account behind them.
        $orphan = 990000777;
        $db = Craft::$app->getDb();
        $db->createCommand('SET FOREIGN_KEY_CHECKS = 0')->execute();

        try {
            privacyTestRow($this->contact, $orphan);
            privacyTestOccurrence($this->contact, $orphan);
            privacyTestOccurrence($this->contact, $orphan);
        } finally {
            $db->createCommand('SET FOREIGN_KEY_CHECKS = 1')->execute();
        }

        $leftovers = Hiccup::getInstance()->getRetention()->getLeftoverUsers();
        $cleaned = privacyTestPost('clean-up');

        expect($leftovers)->toMatchArray(['total' => 1, 'errors' => 1, 'occurrences' => 2])
            ->and([$cleaned['outcome'], $cleaned['users'], $cleaned['rows'], $cleaned['occurrences']])->toBe(['completed', 1, $leftovers['errors'], $leftovers['occurrences']])
            ->and(Hiccup::getInstance()->getRetention()->getLeftoverUsers()['total'])->toBe(0)
            ->and(($this->untouched)([(int)$this->ann->id, (int)$this->bob->id], [$this->unrelated]))->toBe($before);
    });

    it('treats a user restored from the trash as an existing user again, and lists them nowhere as remaining data', function() {
        Db::update(Table::ELEMENTS, ['dateDeleted' => null], ['id' => $this->cara->id]);

        $found = privacyTestPost('find', ['email' => 'cara@example.com']);

        expect(array_column(Hiccup::getInstance()->getRetention()->getLeftoverUsers()['users'], 'id'))->not->toContain((int)$this->cara->id)
            ->and($found['liveUsers'])->toBe([[
                'id' => (int)$this->cara->id,
                'name' => 'Cara Trashed',
                'cpEditUrl' => $this->cara->getCpEditUrl(),
                'errors' => 2,
                'occurrences' => 1,
            ]])
            ->and($found['summary']['users'])->toBe(0);

        expect(privacyTestPost('erase-user', ['email' => 'cara@example.com', 'userId' => $this->cara->id, 'confirmed' => true]))
            ->toMatchArray(['outcome' => 'completed', 'users' => 2, 'occurrences' => 1]);
    });
});

describe('The address searched for', function() {
    beforeEach(function() {
        $this->address = 'bob@example.com';
        $this->bob = privacyTestUser($this->address);
        $this->error = privacyTestError(['userCount' => 1, 'message' => 'Bounce from bob@example.com']);
        privacyTestRow($this->error, (int)$this->bob->id);
        privacyTestOccurrence($this->error, (int)$this->bob->id, 'Could not deliver to bob@example.com');
        privacyTestOccurrence($this->error, null, 'The payment could not be taken', ['email' => 'bob@example.com']);

        $this->db = Craft::$app->getDb();
        $this->logger = Craft::getLogger();
        $this->security = Craft::$app->getSecurity();
        $this->dbLogging = [$this->db->enableLogging, $this->db->enableProfiling];
        $this->flushInterval = $this->logger->flushInterval;
        $this->keywords = $this->security->sensitiveKeywords;

        // Query logging on, as in dev mode, and every message kept in memory to read back.
        $this->db->enableLogging = true;
        $this->db->enableProfiling = true;
        $this->logger->flush();
        $this->logger->flushInterval = PHP_INT_MAX;
        $this->security->sensitiveKeywords = array_values(array_diff($this->keywords, [EraseController::ADDRESS_PARAM]));
    });

    afterEach(function() {
        [$this->db->enableLogging, $this->db->enableProfiling] = $this->dbLogging;
        $this->logger->flushInterval = $this->flushInterval;
        $this->logger->flush();
        $this->security->sensitiveKeywords = $this->keywords;
    });

    it('is not written to the log, the session flash, the queue or Hiccup\'s own tables by a search and the erases', function() {
        $this->actingAs(UserFactory::factory()->admin(true)->create());
        $queued = (int)(new Query())->from(Table::QUEUE)->count();

        $this->postJson('actions/hiccup/erase/find', ['email' => $this->address])->assertOk();
        $this->postJson('actions/hiccup/erase/erase-user', ['email' => $this->address, 'userId' => $this->bob->id, 'confirmed' => true])->assertOk();
        $this->postJson('actions/hiccup/erase/erase', ['email' => $this->address])->assertOk();
        $this->postJson('actions/hiccup/erase/find', ['email' => $this->address])->assertOk()->assertJson(['summary' => ['errors' => 0]]);

        $log = strtolower(rawurldecode(implode("\n", array_map(
            static fn(array $message) => is_string($message[0]) ? $message[0] : print_r($message[0], true),
            $this->logger->messages,
        ))));

        expect($log)->toContain('erased personal data on request')
            ->and($log)->toContain('select')
            ->and($log)->not->toContain($this->address)
            ->and(strtolower(Json::encode(Craft::$app->getSession()->getAllFlashes())))->not->toContain($this->address)
            ->and((int)(new Query())->from(Table::QUEUE)->count())->toBe($queued)
            ->and(privacyTestStoredText())->not->toContain($this->address);
    });

    // A database error's message can quote the address it was searching for, and a success line that named the user would record who was erased.
    it('is kept out of the log when a search fails, and an erase logs neither the address nor the user', function() {
        $this->actingAs(UserFactory::factory()->admin(true)->create());
        $plugin = Hiccup::getInstance();
        $original = $plugin->get('retention');
        $plugin->set('retention', new class() extends Retention {
            public function findByEmail(string $email): array
            {
                throw new yii\db\Exception("SQLSTATE[HY000]: General error. The SQL being executed was: SELECT * WHERE message LIKE '%$email%'");
            }
        });

        try {
            $failed = Json::decode($this->postJson('actions/hiccup/erase/find', ['email' => $this->address])->assertStatus(400)->content);
        } finally {
            $plugin->set('retention', $original);
        }

        $this->postJson('actions/hiccup/erase/erase-user', ['email' => $this->address, 'userId' => $this->bob->id, 'confirmed' => true])->assertOk();
        $this->postJson('actions/hiccup/erase/erase', ['email' => $this->address])->assertOk();
        $own = array_map(
            static fn(array $message) => strtolower(rawurldecode(is_string($message[0]) ? $message[0] : print_r($message[0], true))),
            array_values(array_filter($this->logger->messages, static fn(array $message) => $message[2] === 'hiccup')),
        );

        expect($failed['error'])->toBe('Could not search the stored errors. Check the logs.')
            ->and(implode("\n", $own))->toContain('could not search for an address to erase: yii\db\exception')
            ->and(implode("\n", $own))->toContain('erased the data of a user who still exists')
            ->and(implode("\n", $own))->not->toContain($this->address)
            ->and(array_filter($own, fn(string $line) => preg_match('/\b' . $this->bob->id . '\b/', $line) === 1))->toBe([]);
    });

    it('is redacted from the request body Craft writes to its log as request context', function() {
        $this->actingAs(UserFactory::factory()->admin(true)->create());

        expect($this->security->redactIfSensitive('', ['email' => $this->address])['email'])->toBe($this->address);

        $this->postJson('actions/hiccup/erase/find', ['email' => $this->address])->assertOk();

        // What Craft's ContextProcessor does with a JSON body before logging it.
        $logged = $this->security->redactIfSensitive('', Json::decode(Json::encode(['email' => $this->address, 'userId' => 4])));

        expect($logged['email'])->not->toBe($this->address)
            ->and($logged['email'])->toBe(str_repeat('•', strlen($this->address)))
            ->and($logged['userId'])->toBe(4);
    });

    it('leads to erases that leave the Craft account with it exactly as it was: its row, field values, groups, permissions and status', function() {
        $this->actingAs(UserFactory::factory()->admin(true)->create());
        $id = (int)$this->bob->id;
        $now = Db::prepareDateForDb(CarbonImmutable::now('UTC'));
        Db::insert(Table::USERGROUPS, ['name' => 'Customers D8f', 'handle' => 'customersD8f', 'dateCreated' => $now, 'dateUpdated' => $now, 'uid' => StringHelper::UUID()]);
        Db::insert(Table::USERGROUPS_USERS, ['groupId' => (int)Craft::$app->getDb()->getLastInsertID(Table::USERGROUPS), 'userId' => $id, 'dateCreated' => $now, 'dateUpdated' => $now, 'uid' => StringHelper::UUID()]);
        Db::insert(Table::USERPERMISSIONS, ['name' => 'accesscp-d8f', 'dateCreated' => $now, 'dateUpdated' => $now, 'uid' => StringHelper::UUID()]);
        Db::insert(Table::USERPERMISSIONS_USERS, ['permissionId' => (int)Craft::$app->getDb()->getLastInsertID(Table::USERPERMISSIONS), 'userId' => $id, 'dateCreated' => $now, 'dateUpdated' => $now, 'uid' => StringHelper::UUID()]);
        Db::update(Table::ELEMENTS_SITES, ['content' => [StringHelper::UUID() => 'Loyalty number 4471']], ['elementId' => $id]);
        Db::update(Table::USERS, ['fullName' => 'Bob Byrne', 'firstName' => 'Bob', 'lastName' => 'Byrne', 'active' => true, 'pending' => false], ['id' => $id]);
        expect(User::find()->id($id)->status(null)->one()?->getStatus())->toBe(User::STATUS_ACTIVE);
        $account = static fn() => Json::encode([
            (new Query())->from(Table::USERS)->where(['id' => $id])->one(),
            (new Query())->from(Table::ELEMENTS)->where(['id' => $id])->one(),
            (new Query())->from(Table::ELEMENTS_SITES)->where(['elementId' => $id])->orderBy(['id' => SORT_ASC])->all(),
            (new Query())->from(Table::USERGROUPS_USERS)->where(['userId' => $id])->all(),
            (new Query())->from(Table::USERPERMISSIONS_USERS)->where(['userId' => $id])->all(),
        ]);
        $before = $account();

        expect(privacyTestPost('erase-user', ['email' => $this->address, 'userId' => $id, 'confirmed' => true]))->toMatchArray(['outcome' => 'completed', 'users' => 1, 'occurrences' => 1])
            ->and(privacyTestPost('erase', ['email' => $this->address]))->toMatchArray(['outcome' => 'completed', 'occurrences' => 1])
            ->and((new Query())->from(ErrorUserRecord::tableName())->where(['userId' => $id])->exists())->toBeFalse()
            ->and($account())->toBe($before)
            ->and(User::find()->id($id)->status(null)->one()?->getStatus())->toBe(User::STATUS_ACTIVE)
            ->and($before)->toContain('Loyalty number 4471')
            ->and(Json::decode($before)[3])->toHaveCount(1)
            ->and(Json::decode($before)[4])->toHaveCount(1);
    });

    it('is off the request before anything that could capture it runs, even when the request is refused', function() {
        $snapshots = new ArrayObject();
        $plugin = Hiccup::getInstance();
        $original = $plugin->get('retention');
        $plugin->set('retention', new class($snapshots) extends Retention {
            public function __construct(private ArrayObject $snapshots)
            {
                parent::__construct();
            }

            public function findByEmail(string $email): array
            {
                // What Hiccup's own capture would store if this request failed here.
                $this->snapshots[] = RequestContext::snapshot(null);

                return parent::findByEmail($email);
            }
        });

        try {
            $this->actingAs(UserFactory::factory()->admin(true)->create());
            $this->postJson('actions/hiccup/erase/find', ['email' => $this->address, 'note' => 'kept'])->assertOk();
        } finally {
            $plugin->set('retention', $original);
        }

        $manager = privacyTestUser('manager-' . StringHelper::randomString(6) . '@example.com');
        $this->grants[$manager->id] = ['accessCp', ErrorsController::PERMISSION_VIEW, ErrorsController::PERMISSION_MANAGE];
        $this->actingAs($manager);

        expect(fn() => $this->postJson('actions/hiccup/erase/find', ['email' => $this->address, 'note' => 'kept']))->toThrow(ForbiddenHttpException::class);

        $request = Craft::$app->getRequest();

        expect($snapshots)->toHaveCount(1)
            ->and(strtolower(Json::encode($snapshots[0])))->not->toContain($this->address)
            ->and(Json::encode($snapshots[0]))->toContain('kept')
            // The refused request is the one still in place: its other fields are there and the address is not.
            ->and($request->getBodyParam('note'))->toBe('kept')
            ->and($request->getBodyParam('email'))->toBeNull()
            ->and(strtolower($request->getRawBody()))->not->toContain($this->address)
            ->and(strtolower(Json::encode(RequestContext::snapshot(null))))->not->toContain($this->address);
    });
});
