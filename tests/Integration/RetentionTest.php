<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

use Carbon\CarbonImmutable;
use craft\db\Query;
use craft\db\Table;
use craft\elements\User;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use craft\services\Gc;
use johnhenry\hiccup\console\controllers\UsersController;
use johnhenry\hiccup\Hiccup;
use johnhenry\hiccup\jobs\PurgeErrors;
use johnhenry\hiccup\records\ActivityRecord;
use johnhenry\hiccup\records\ErrorDayRecord;
use johnhenry\hiccup\records\ErrorRecord;
use johnhenry\hiccup\records\ErrorTagRecord;
use johnhenry\hiccup\records\ErrorUserRecord;
use johnhenry\hiccup\records\OccurrenceRecord;
use johnhenry\hiccup\services\Inbox;
use johnhenry\hiccup\services\Retention;
use johnhenry\hiccupcore\Source;
use johnhenry\hiccupcore\Status;
use johnhenry\hiccupcore\UserContext;
use yii\console\ExitCode;
use yii\log\Logger;

// Helper names carry a `retentionTest` prefix: Pest loads every test file into
// one process, so a bare helper name would collide with another file's.

beforeEach(function() {
    Craft::$app->getCache()->delete(Inbox::UNRESOLVED_COUNT_CACHE_KEY);
});

afterEach(function() {
    CarbonImmutable::setTestNow();
    Craft::$app->getCache()->delete(Inbox::UNRESOLVED_COUNT_CACHE_KEY);
});

/**
 * Inserts an error last seen a number of days ago and returns its id.
 *
 * @param int $daysAgo How many days ago it was last seen.
 * @param string $status The error's status.
 * @param int $userCount The stored affected-user count.
 * @return int The new error id.
 */
function retentionTestError(int $daysAgo, string $status = Status::RESOLVED, int $userCount = 0): int
{
    return retentionTestErrorAt(CarbonImmutable::now('UTC')->subDays($daysAgo), $status, $userCount);
}

/**
 * Inserts an error last seen at a given moment and returns its id.
 *
 * @param CarbonImmutable $lastSeen When it was last seen.
 * @param string $status The error's status.
 * @param int $userCount The stored affected-user count.
 * @return int The new error id.
 */
function retentionTestErrorAt(CarbonImmutable $lastSeen, string $status = Status::RESOLVED, int $userCount = 0): int
{
    $firstSeen = $lastSeen->subDays(5);

    Db::insert(ErrorRecord::tableName(), [
        'fingerprint' => sha1(StringHelper::randomString(20)),
        'class' => 'RuntimeException',
        'message' => 'Boom',
        'file' => 'modules/site/Foo.php',
        'line' => 12,
        'source' => 'web',
        'environment' => 'test',
        'status' => $status,
        'snoozedUntil' => $status === Status::SNOOZED ? Db::prepareDateForDb(CarbonImmutable::now('UTC')->addDay()) : null,
        'count' => 7,
        'userCount' => $userCount,
        'anonymousCount' => 3,
        'firstSeen' => Db::prepareDateForDb($firstSeen),
        'lastSeen' => Db::prepareDateForDb($lastSeen),
        'dateCreated' => Db::prepareDateForDb($firstSeen),
        'dateUpdated' => Db::prepareDateForDb($lastSeen),
        'uid' => StringHelper::UUID(),
    ]);

    return (int)Craft::$app->getDb()->getLastInsertID(ErrorRecord::tableName());
}

/**
 * Records a user against an error, last seen a number of days ago.
 *
 * @param int $errorId The error id.
 * @param int $userId The user id.
 * @param int $daysAgo How many days ago the user last hit the error.
 * @return void
 */
function retentionTestUserRow(int $errorId, int $userId, int $daysAgo): void
{
    $lastSeen = Db::prepareDateForDb(CarbonImmutable::now('UTC')->subDays($daysAgo));

    Db::insert(ErrorUserRecord::tableName(), [
        'errorId' => $errorId,
        'userId' => $userId,
        'count' => 1,
        'firstSeen' => $lastSeen,
        'lastSeen' => $lastSeen,
        'lastMethod' => 'GET',
        'orderId' => 42,
    ]);
}

/**
 * Counts an error against the day a number of days ago.
 *
 * @param int $errorId The error id.
 * @param int $daysAgo How many days ago.
 * @return void
 */
function retentionTestDay(int $errorId, int $daysAgo): void
{
    Db::insert(ErrorDayRecord::tableName(), [
        'errorId' => $errorId,
        'day' => CarbonImmutable::now('UTC')->subDays($daysAgo)->format('Y-m-d'),
        'count' => 1,
    ]);
}

/**
 * Stores an occurrence of an error, a number of hours ago, and returns its id.
 *
 * @param int $errorId The error id.
 * @param int $hoursAgo How many hours ago it happened.
 * @return int The occurrence id.
 */
function retentionTestOccurrence(int $errorId, int $hoursAgo): int
{
    Db::insert(OccurrenceRecord::tableName(), [
        'errorId' => $errorId,
        'occurredAt' => Db::prepareDateForDb(CarbonImmutable::now('UTC')->subHours($hoursAgo)),
        'source' => 'web',
        'message' => 'Boom',
        'frames' => '[]',
    ]);

    return (int)Craft::$app->getDb()->getLastInsertID(OccurrenceRecord::tableName());
}

/**
 * Gives an error a recent tag and activity row.
 *
 * @param int $errorId The error id.
 * @return void
 */
function retentionTestTagAndActivity(int $errorId): void
{
    Db::insert(ErrorTagRecord::tableName(), ['errorId' => $errorId, 'tagKey' => 'plugin', 'tagValue' => 'site', 'count' => 1]);
    Db::insert(ActivityRecord::tableName(), [
        'errorId' => $errorId,
        'action' => 'first-seen',
        'dateCreated' => Db::prepareDateForDb(CarbonImmutable::now('UTC')),
    ]);
}

/**
 * Saves a throwaway user and returns its id.
 *
 * @return int The user id.
 */
function retentionTestUser(): int
{
    $user = new User();
    $user->username = 'retention-test-' . StringHelper::randomString(10);
    $user->email = $user->username . '@example.test';

    expect(Craft::$app->getElements()->saveElement($user))->toBeTrue();

    return (int)$user->id;
}

/**
 * Counts the rows that belong to an error, by table.
 *
 * @param int $errorId The error id.
 * @return array<string, int>
 */
function retentionTestRows(int $errorId): array
{
    $rows = ['errors' => (int)ErrorRecord::find()->where(['id' => $errorId])->count()];

    foreach ([
        'days' => ErrorDayRecord::tableName(),
        'tags' => ErrorTagRecord::tableName(),
        'activity' => ActivityRecord::tableName(),
        'users' => ErrorUserRecord::tableName(),
    ] as $name => $table) {
        $rows[$name] = (int)(new Query())->from($table)->where(['errorId' => $errorId])->count();
    }

    return $rows;
}

/**
 * Returns an error row's stored counts.
 *
 * @param int $errorId The error id.
 * @return array{count: int, userCount: int, anonymousCount: int}
 */
function retentionTestCounts(int $errorId): array
{
    $row = (new Query())
        ->select(['count', 'userCount', 'anonymousCount'])
        ->from(ErrorRecord::tableName())
        ->where(['id' => $errorId])
        ->one();

    return array_map('intval', $row);
}

/**
 * Counts the purge jobs waiting in the queue.
 *
 * @return int
 */
function retentionTestQueuedPurges(): int
{
    return (int)(new Query())
        ->from(Table::QUEUE)
        ->where(['description' => 'Deleting old errors'])
        ->count();
}

it('registers the service on the plugin', function() {
    expect(Hiccup::getInstance()->getRetention())->toBeInstanceOf(Retention::class);
});

it('deletes a resolved error last seen before the retention period, with all its rows', function() {
    $id = retentionTestError(91, Status::RESOLVED, 1);
    retentionTestUserRow($id, retentionTestUser(), 91);
    retentionTestDay($id, 91);
    retentionTestTagAndActivity($id);

    Hiccup::getInstance()->getRetention()->purge();

    expect(retentionTestRows($id))->toBe(['errors' => 0, 'days' => 0, 'tags' => 0, 'activity' => 0, 'users' => 0]);
});

it('keeps an old unresolved error, deletes its old day rows and strips its old user rows to stubs, leaving its lifetime user count alone', function() {
    $id = retentionTestError(91, Status::UNRESOLVED, 2);
    $old = retentionTestUser();
    retentionTestUserRow($id, $old, 120);
    retentionTestUserRow($id, retentionTestUser(), 10);
    retentionTestDay($id, 120);
    retentionTestDay($id, 10);
    retentionTestTagAndActivity($id);

    $result = Hiccup::getInstance()->getRetention()->purge();
    $stub = (new Query())->from(ErrorUserRecord::tableName())->where(['errorId' => $id, 'userId' => $old])->one();

    expect(retentionTestRows($id))->toBe(['errors' => 1, 'days' => 1, 'tags' => 1, 'activity' => 1, 'users' => 2])
        ->and($result['users'])->toBe(1)
        ->and(retentionTestCounts($id))->toBe(['count' => 7, 'userCount' => 2, 'anonymousCount' => 3])
        ->and(Hiccup::getInstance()->getInbox()->getUserRowCount($id))->toBe(1)
        ->and((int)$stub['count'])->toBe(1)
        ->and($stub['firstSeen'])->not->toBeNull()
        ->and(array_intersect_key($stub, array_flip(['lastSeen', 'lastUrl', 'lastMethod', 'lastReferrer', 'groupHandles', 'plan', 'cartId', 'orderId'])))
        ->toBe(['lastSeen' => null, 'lastUrl' => null, 'lastMethod' => null, 'lastReferrer' => null, 'groupHandles' => null, 'plan' => null, 'cartId' => null, 'orderId' => null]);
});

it('recognises a user who comes back after their row was stripped, and counts them once', function() {
    $userId = retentionTestUser();
    $recorder = Hiccup::getInstance()->getRecorder();
    $capture = fn() => $recorder->capture(new RuntimeException('Returning user'), Source::WEB, 'https://example.test/account', 500, new UserContext($userId));
    $id = $capture();
    Db::update(ErrorUserRecord::tableName(), [
        'firstSeen' => Db::prepareDateForDb(CarbonImmutable::now('UTC')->subDays(130)),
        'lastSeen' => Db::prepareDateForDb(CarbonImmutable::now('UTC')->subDays(120)),
    ], ['errorId' => $id]);

    Hiccup::getInstance()->getRetention()->purge();

    expect((new Query())->select(['lastSeen'])->from(ErrorUserRecord::tableName())->where(['errorId' => $id])->scalar())->toBeNull()
        ->and($capture())->toBe($id);

    $row = (new Query())->from(ErrorUserRecord::tableName())->where(['errorId' => $id])->one();

    expect(retentionTestCounts($id)['userCount'])->toBe(1)
        ->and((int)(new Query())->from(ErrorUserRecord::tableName())->where(['errorId' => $id])->count())->toBe(1)
        ->and((int)$row['count'])->toBe(2)
        ->and($row['lastSeen'])->not->toBeNull()
        ->and($row['lastUrl'])->toBe('https://example.test/account')
        ->and(CarbonImmutable::parse($row['firstSeen'], 'UTC')->lessThan(CarbonImmutable::now('UTC')->subDays(100)))->toBeTrue();
});

it('leaves stub rows out of every user list and count', function() {
    $inbox = Hiccup::getInstance()->getInbox();
    $stubbed = retentionTestUser();
    $kept = retentionTestUser();
    $id = retentionTestError(1, Status::UNRESOLVED, 2);
    retentionTestUserRow($id, $stubbed, 120);
    retentionTestUserRow($id, $kept, 1);

    Hiccup::getInstance()->getRetention()->purge();

    expect(array_column($inbox->getUsers($id, 100, true), 'userId'))->toBe([$kept])
        ->and(array_column($inbox->getTopUsers($id), 'userId'))->toBe([$kept])
        ->and($inbox->getUserRowCount($id))->toBe(1)
        ->and($inbox->getErrorsForUser($stubbed))->toBe([])
        ->and($inbox->countErrorsForUser($stubbed, 365))->toBe(0)
        ->and($inbox->getWindowCounts($id)['month']['users'])->toBe(1)
        ->and(array_column($inbox->getErrorsForUser($kept), 'id'))->toBe([$id]);
});

it('lowers the user count by one when a user is erased after a purge, whatever rows retention left', function() {
    $erased = retentionTestUser();
    $expired = retentionTestUser();
    // Three users ever: the erased one, one whose row expires, and one whose row an earlier purge deleted outright.
    $id = retentionTestError(1, Status::UNRESOLVED, 3);
    retentionTestUserRow($id, $erased, 1);
    retentionTestUserRow($id, $expired, 120);

    Hiccup::getInstance()->getRetention()->purge();
    $deleted = Hiccup::getInstance()->getRetention()->eraseUser($erased);

    expect($deleted['users'])->toBe(1)
        ->and(retentionTestCounts($id)['userCount'])->toBe(2)
        ->and(retentionTestRows($id)['users'])->toBe(1);
});

it('erases a user\'s stub rows and counts them off the errors they were on', function() {
    $userId = retentionTestUser();
    $id = retentionTestError(1, Status::UNRESOLVED, 1);
    retentionTestUserRow($id, $userId, 120);

    Hiccup::getInstance()->getRetention()->purge();
    $deleted = Hiccup::getInstance()->getRetention()->eraseUser($userId);

    expect($deleted['users'])->toBe(1)
        ->and(retentionTestRows($id)['users'])->toBe(0)
        ->and(retentionTestCounts($id)['userCount'])->toBe(0);
});

it('removes a hard-deleted user\'s stub rows and counts them off', function() {
    $userId = retentionTestUser();
    $id = retentionTestError(1, Status::UNRESOLVED, 1);
    retentionTestUserRow($id, $userId, 120);

    Hiccup::getInstance()->getRetention()->purge();
    Craft::$app->getElements()->deleteElement(User::findOne(['id' => $userId]), true);

    expect(retentionTestRows($id)['users'])->toBe(0)
        ->and(retentionTestCounts($id)['userCount'])->toBe(0);
});

it('never lowers a user count below zero', function() {
    $userId = retentionTestUser();
    $id = retentionTestError(1, Status::UNRESOLVED, 0);
    retentionTestUserRow($id, $userId, 1);

    Hiccup::getInstance()->getRetention()->eraseUser($userId);

    expect(retentionTestCounts($id)['userCount'])->toBe(0);
});

it('keeps userCount when every user row on a kept error expires', function() {
    $id = retentionTestError(91, Status::UNRESOLVED, 1);
    retentionTestUserRow($id, retentionTestUser(), 120);

    Hiccup::getInstance()->getRetention()->purge();

    expect(retentionTestCounts($id)['userCount'])->toBe(1)
        ->and(Hiccup::getInstance()->getInbox()->getUserRowCount($id))->toBe(0);
});

it('trims each error to the occurrences-per-error setting on every purge', function() {
    Hiccup::getInstance()->getSettings()->occurrencesPerError = 2;
    $id = retentionTestError(1, Status::UNRESOLVED);
    $other = retentionTestError(1, Status::UNRESOLVED);
    $ids = [];

    for ($i = 5; $i >= 1; $i--) {
        $ids[] = retentionTestOccurrence($id, $i);
    }

    retentionTestOccurrence($other, 1);

    $result = Hiccup::getInstance()->getRetention()->purge();
    $kept = (new Query())->select(['id'])->from(OccurrenceRecord::tableName())->where(['errorId' => $id])->orderBy(['id' => SORT_ASC])->column();

    expect($result['occurrences'])->toBe(3)
        ->and(array_map('intval', $kept))->toBe(array_slice($ids, -2))
        ->and((int)(new Query())->from(OccurrenceRecord::tableName())->where(['errorId' => $other])->count())->toBe(1)
        ->and(retentionTestCounts($id)['count'])->toBe(7);
});

it('trims every error over the cap in one call, batch after batch', function() {
    Hiccup::getInstance()->getSettings()->occurrencesPerError = 1;
    $ids = [];

    for ($i = 0; $i <= Retention::BATCH_SIZE; $i++) {
        $ids[] = $id = retentionTestError(1, Status::UNRESOLVED);
        retentionTestOccurrence($id, 2);
        retentionTestOccurrence($id, 1);
    }

    expect(Hiccup::getInstance()->getRetention()->trimToCap())->toBe(Retention::BATCH_SIZE + 1)
        ->and((int)(new Query())->from(OccurrenceRecord::tableName())->where(['errorId' => $ids])->count())->toBe(Retention::BATCH_SIZE + 1);
});

it('leaves the cap to the purge as a whole, not to each batch', function() {
    Hiccup::getInstance()->getSettings()->occurrencesPerError = 1;
    $id = retentionTestError(1, Status::UNRESOLVED);
    retentionTestOccurrence($id, 2);
    retentionTestOccurrence($id, 1);

    expect(Hiccup::getInstance()->getRetention()->purgeBatch()['occurrences'])->toBe(0)
        ->and((int)(new Query())->from(OccurrenceRecord::tableName())->where(['errorId' => $id])->count())->toBe(2);

    (new PurgeErrors())->execute(Craft::$app->getQueue());

    expect((int)(new Query())->from(OccurrenceRecord::tableName())->where(['errorId' => $id])->count())->toBe(1);
});

it('trims to the cap even when retention is turned off', function() {
    Hiccup::getInstance()->getSettings()->retentionDays = 0;
    Hiccup::getInstance()->getSettings()->occurrencesPerError = 1;
    $id = retentionTestError(1, Status::UNRESOLVED);
    retentionTestOccurrence($id, 3);
    retentionTestOccurrence($id, 2);

    expect(Hiccup::getInstance()->getRetention()->purge()['occurrences'])->toBe(1)
        ->and((int)(new Query())->from(OccurrenceRecord::tableName())->where(['errorId' => $id])->count())->toBe(1);
});

it('keeps an old snoozed error', function() {
    $id = retentionTestError(200, Status::SNOOZED);

    Hiccup::getInstance()->getRetention()->purge();

    expect(retentionTestRows($id)['errors'])->toBe(1);
});

it('keeps recent errors and their recent rows whatever their status', function() {
    $userId = retentionTestUser();
    $ids = [];

    foreach ([Status::RESOLVED, Status::UNRESOLVED, Status::SNOOZED] as $status) {
        $id = retentionTestError(5, $status, 1);
        retentionTestUserRow($id, $userId, 5);
        retentionTestDay($id, 5);
        retentionTestTagAndActivity($id);
        $ids[] = $id;
    }

    Hiccup::getInstance()->getRetention()->purge();

    foreach ($ids as $id) {
        expect(retentionTestRows($id))->toBe(['errors' => 1, 'days' => 1, 'tags' => 1, 'activity' => 1, 'users' => 1])
            ->and(retentionTestCounts($id)['userCount'])->toBe(1);
    }
});

it('follows the retentionDays setting', function() {
    Hiccup::getInstance()->getSettings()->retentionDays = 10;
    $expired = retentionTestError(11);
    $kept = retentionTestError(9);

    Hiccup::getInstance()->getRetention()->purge();

    expect(retentionTestRows($expired)['errors'])->toBe(0)
        ->and(retentionTestRows($kept)['errors'])->toBe(1);
});

it('deletes nothing when a config override sets retentionDays below one', function() {
    Hiccup::getInstance()->getSettings()->retentionDays = 0;
    $id = retentionTestError(400);
    retentionTestDay($id, 400);

    expect(Hiccup::getInstance()->getRetention()->purge())->toBe(['errors' => 0, 'days' => 0, 'users' => 0, 'occurrences' => 0])
        ->and(retentionTestRows($id)['errors'])->toBe(1)
        ->and(retentionTestRows($id)['days'])->toBe(1);
});

it('deletes one batch at a time', function() {
    $ids = [];

    for ($i = 0; $i <= Retention::BATCH_SIZE; $i++) {
        $ids[] = retentionTestError(200);
    }

    $retention = Hiccup::getInstance()->getRetention();
    $batch = $retention->purgeBatch();

    expect($batch['errors'])->toBe(Retention::BATCH_SIZE)
        ->and(Retention::isFullBatch($batch))->toBeTrue()
        ->and((int)ErrorRecord::find()->where(['id' => $ids])->count())->toBe(1);

    $retention->purge();

    expect((int)ErrorRecord::find()->where(['id' => $ids])->count())->toBe(0);
});

it('clears the cached unresolved count when it deletes an error', function() {
    retentionTestError(120);
    Craft::$app->getCache()->set(Inbox::UNRESOLVED_COUNT_CACHE_KEY, 999);

    Hiccup::getInstance()->getRetention()->purge();

    expect(Craft::$app->getCache()->get(Inbox::UNRESOLVED_COUNT_CACHE_KEY))->toBeFalse();
});

it('queues the purge from garbage collection on a web request instead of deleting in place', function() {
    $id = retentionTestError(120);
    $before = retentionTestQueuedPurges();

    Craft::$app->getGc()->trigger(Gc::EVENT_RUN);

    expect(retentionTestQueuedPurges())->toBe($before + 1)
        ->and(retentionTestRows($id)['errors'])->toBe(1);
});

it('purges when the queued job runs', function() {
    $expired = retentionTestError(120);
    $kept = retentionTestError(1);

    (new PurgeErrors())->execute(Craft::$app->getQueue());

    expect(retentionTestRows($expired)['errors'])->toBe(0)
        ->and(retentionTestRows($kept)['errors'])->toBe(1);
});

it('erases a soft-deleted user, keeps the totals and sets userCount to zero', function() {
    $userId = retentionTestUser();
    $id = retentionTestError(1, Status::UNRESOLVED, 1);
    retentionTestUserRow($id, $userId, 1);

    Craft::$app->getElements()->deleteElement(User::findOne(['id' => $userId]), false);

    expect(retentionTestRows($id)['users'])->toBe(0)
        ->and(retentionTestCounts($id))->toBe(['count' => 7, 'userCount' => 0, 'anonymousCount' => 3]);
});

it('lowers userCount after a hard delete, where the foreign key already removed the rows', function() {
    $gone = retentionTestUser();
    $stays = retentionTestUser();
    $both = retentionTestError(1, Status::UNRESOLVED, 2);
    $onlyGone = retentionTestError(1, Status::UNRESOLVED, 1);
    retentionTestUserRow($both, $gone, 1);
    retentionTestUserRow($both, $stays, 1);
    retentionTestUserRow($onlyGone, $gone, 1);

    Craft::$app->getElements()->deleteElement(User::findOne(['id' => $gone]), true);

    expect(retentionTestCounts($both))->toBe(['count' => 7, 'userCount' => 1, 'anonymousCount' => 3])
        ->and(retentionTestCounts($onlyGone))->toBe(['count' => 7, 'userCount' => 0, 'anonymousCount' => 3])
        ->and(retentionTestRows($both)['users'])->toBe(1);
});

it('keeps the activity of a deleted user, with the user cleared', function() {
    $userId = retentionTestUser();
    $id = retentionTestError(1, Status::UNRESOLVED);
    Db::insert(ActivityRecord::tableName(), [
        'errorId' => $id,
        'userId' => $userId,
        'action' => 'resolved',
        'dateCreated' => Db::prepareDateForDb(CarbonImmutable::now('UTC')),
    ]);

    Craft::$app->getElements()->deleteElement(User::findOne(['id' => $userId]), true);

    $row = (new Query())->from(ActivityRecord::tableName())->where(['errorId' => $id])->one();

    expect($row)->not->toBeFalse()
        ->and($row['userId'])->toBeNull();
});

it('erases a user on request and returns the rows deleted', function() {
    $userId = retentionTestUser();
    $otherId = retentionTestUser();
    $a = retentionTestError(1, Status::UNRESOLVED, 2);
    $b = retentionTestError(1, Status::UNRESOLVED, 1);
    retentionTestUserRow($a, $userId, 1);
    retentionTestUserRow($a, $otherId, 1);
    retentionTestUserRow($b, $userId, 1);

    $deleted = Hiccup::getInstance()->getRetention()->eraseUser($userId);

    expect($deleted)->toBe(['users' => 2, 'occurrences' => 0, 'errors' => 2])
        ->and(retentionTestCounts($a)['userCount'])->toBe(1)
        ->and(retentionTestCounts($b)['userCount'])->toBe(0)
        ->and(retentionTestRows($a)['users'])->toBe(1)
        ->and(User::findOne(['id' => $userId]))->not->toBeNull();
});

it('returns zero when the user has no rows', function() {
    expect(Hiccup::getInstance()->getRetention()->eraseUser(retentionTestUser()))->toBe(['users' => 0, 'occurrences' => 0, 'errors' => 0]);
});

it('purges on the cutoff boundary: a row exactly at the cutoff stays, one second older goes', function() {
    $now = CarbonImmutable::parse('2026-06-15 12:00:00', 'UTC');
    CarbonImmutable::setTestNow($now);
    $cutoff = $now->subDays(90);

    $before = retentionTestErrorAt($cutoff->subSecond());
    $exact = retentionTestErrorAt($cutoff);
    $after = retentionTestErrorAt($cutoff->addSecond());

    $unresolved = retentionTestErrorAt($cutoff->subYear(), Status::UNRESOLVED, 3);
    $userIds = [];

    foreach ([$cutoff->subSecond(), $cutoff, $cutoff->addSecond()] as $moment) {
        $userId = retentionTestUser();
        Db::insert(ErrorUserRecord::tableName(), [
            'errorId' => $unresolved,
            'userId' => $userId,
            'count' => 1,
            'firstSeen' => Db::prepareDateForDb($moment),
            'lastSeen' => Db::prepareDateForDb($moment),
            'lastMethod' => 'GET',
            'orderId' => null,
        ]);
        $userIds[] = $userId;
    }

    foreach (['2026-03-16', '2026-03-17', '2026-03-18'] as $day) {
        Db::insert(ErrorDayRecord::tableName(), ['errorId' => $unresolved, 'day' => $day, 'count' => 1]);
    }

    Hiccup::getInstance()->getRetention()->purge();

    $days = (new Query())->select('day')->from(ErrorDayRecord::tableName())->where(['errorId' => $unresolved])->orderBy('day')->column();
    $users = (new Query())
        ->select('userId')
        ->from(ErrorUserRecord::tableName())
        ->where(['errorId' => $unresolved])
        ->andWhere(['not', ['lastSeen' => null]])
        ->orderBy('id')
        ->column();

    expect(retentionTestRows($before)['errors'])->toBe(0)
        ->and(retentionTestRows($exact)['errors'])->toBe(1)
        ->and(retentionTestRows($after)['errors'])->toBe(1)
        ->and(array_map('intval', $users))->toBe([$userIds[1], $userIds[2]])
        ->and(retentionTestCounts($unresolved)['userCount'])->toBe(3)
        ->and($days)->toBe(['2026-03-17', '2026-03-18']);
});

it('keeps unresolved and snoozed errors however old, while a resolved one of the same age goes', function() {
    $unresolved = retentionTestError(500, Status::UNRESOLVED);
    $snoozed = retentionTestError(500, Status::SNOOZED);
    $resolved = retentionTestError(500, Status::RESOLVED);

    Hiccup::getInstance()->getRetention()->purge();

    expect(retentionTestRows($unresolved)['errors'])->toBe(1)
        ->and(retentionTestRows($snoozed)['errors'])->toBe(1)
        ->and(retentionTestRows($resolved)['errors'])->toBe(0);
});

it('lowers the count only on the errors the deleted user was on', function() {
    $gone = retentionTestUser();
    $stays = retentionTestUser();
    $affected = retentionTestError(1, Status::UNRESOLVED, 2);
    $drifted = retentionTestError(1, Status::UNRESOLVED, 5);
    retentionTestUserRow($affected, $gone, 1);
    retentionTestUserRow($affected, $stays, 1);
    retentionTestUserRow($drifted, $stays, 1);

    Craft::$app->getElements()->deleteElement(User::findOne(['id' => $gone]), true);

    expect(retentionTestCounts($affected)['userCount'])->toBe(1)
        ->and(retentionTestCounts($drifted)['userCount'])->toBe(5);
});

it('logs a failure inside the delete hook and still deletes the user', function() {
    $userId = retentionTestUser();
    $id = retentionTestError(1, Status::UNRESOLVED, 1);
    retentionTestUserRow($id, $userId, 1);

    $plugin = Hiccup::getInstance();
    $original = $plugin->get('retention');
    $plugin->set('retention', new class() extends Retention {
        public function eraseUser(int $userId): array
        {
            throw new RuntimeException('boom');
        }
    });
    Craft::getLogger()->flush();

    try {
        $deleted = Craft::$app->getElements()->deleteElement(User::findOne(['id' => $userId]), false);
    } finally {
        $plugin->set('retention', $original);
    }

    $logged = array_values(array_filter(
        Craft::getLogger()->messages,
        static fn(array $message) => $message[1] === Logger::LEVEL_ERROR && $message[2] === 'hiccup',
    ));

    expect(array_column($logged, 0))->toContain("Could not erase the stored rows of deleted user $userId; run hiccup/users/erase --user=$userId to finish: RuntimeException")
        ->and($deleted)->toBeTrue()
        ->and((int)User::find()->id($userId)->status(null)->trashed(true)->count())->toBe(1)
        ->and(retentionTestRows($id)['users'])->toBe(1);
});

it('exits non-zero on a bad --user and zero on success from the console command', function() {
    $userId = retentionTestUser();
    $id = retentionTestError(1, Status::UNRESOLVED, 1);
    retentionTestUserRow($id, $userId, 1);

    $run = function($user): int {
        $controller = new UsersController('users', Craft::$app);
        $controller->interactive = false;
        $controller->force = true;
        $controller->user = $user;

        ob_start();

        try {
            return $controller->actionErase();
        } finally {
            ob_end_clean();
        }
    };

    expect($run(null))->toBe(ExitCode::USAGE)
        ->and($run('abc'))->toBe(ExitCode::USAGE)
        ->and($run('0'))->toBe(ExitCode::USAGE)
        ->and($run((string)(retentionTestUser() + 100000)))->toBe(ExitCode::OK)
        ->and(retentionTestRows($id)['users'])->toBe(1)
        ->and($run((string)$userId))->toBe(ExitCode::OK)
        ->and(retentionTestRows($id)['users'])->toBe(0)
        ->and(retentionTestCounts($id)['userCount'])->toBe(0);
});

/**
 * Runs the erase console action for a user and returns its exit code and output.
 *
 * @param int $userId The --user option.
 * @param bool $force The --force option.
 * @param bool $interactive Whether the run is interactive.
 * @param bool $answer What the confirmation prompt answers when it is asked.
 * @return array{0: int, 1: string, 2: int} The exit code, the output and how many times the prompt was asked.
 */
function retentionTestEraseCommand(int $userId, bool $force = false, bool $interactive = false, bool $answer = false): array
{
    $controller = new class('users', Craft::$app) extends UsersController {
        public string $captured = '';
        public bool $answer = false;
        public int $asked = 0;

        public function stdout($string): int
        {
            $this->captured .= $string;

            return strlen($string);
        }

        public function stderr($string): int
        {
            $this->captured .= $string;

            return strlen($string);
        }

        public function confirm($message, $default = false): bool
        {
            $this->asked++;
            $this->captured .= $message . "\n";

            return $this->answer;
        }
    };
    $controller->interactive = $interactive;
    $controller->force = $force;
    $controller->answer = $answer;
    $controller->user = (string)$userId;

    return [$controller->actionErase(), $controller->captured, $controller->asked];
}

describe('Erasing a user who still exists from the console', function() {
    beforeEach(function() {
        $this->userId = retentionTestUser();
        $this->errorId = retentionTestError(1, Status::UNRESOLVED, 1);
        retentionTestUserRow($this->errorId, $this->userId, 1);
        $this->user = User::find()->id($this->userId)->one();
    });

    it('names the user and refuses without --force when not interactive, changing nothing', function() {
        [$code, $output, $asked] = retentionTestEraseCommand($this->userId);

        expect($code)->toBe(ExitCode::USAGE)
            ->and($asked)->toBe(0)
            ->and($output)->toMatch('/^User ' . $this->userId . '(, [^,\n]+,)? still exists\./m')
            ->and($output)->not->toContain($this->user->email)
            ->and($output)->not->toContain('@')
            ->and($output)->toContain('https://johnhenry.ie/plugins/hiccup/docs/guide/users-and-erasure#data-erasure-options')
            ->and($output)->toContain('Nothing was changed. Pass --force to erase a user who still exists.')
            ->and(retentionTestRows($this->errorId)['users'])->toBe(1)
            ->and(retentionTestCounts($this->errorId)['userCount'])->toBe(1);
    });

    it('names the user by their full name, or by ID alone when the username is their email address', function() {
        $this->user->fullName = 'Nóra Byrne';
        expect(Craft::$app->getElements()->saveElement($this->user))->toBeTrue();

        [, $named] = retentionTestEraseCommand($this->userId);

        $this->user->fullName = null;
        $this->user->firstName = null;
        $this->user->lastName = null;
        $this->user->username = $this->user->email;
        expect(Craft::$app->getElements()->saveElement($this->user))->toBeTrue();

        [, $bare] = retentionTestEraseCommand($this->userId);

        expect($named)->toContain(sprintf('User %d, Nóra Byrne, still exists.', $this->userId))
            ->and($bare)->toContain(sprintf('User %d still exists.', $this->userId))
            ->and($named . $bare)->not->toContain('@');
    });

    // An internationalised address fails a strict email check, so any name
    // holding an @ is left out.
    it('never prints a name that holds an @, internationalised addresses included', function(?string $fullName, string $username) {
        $name = new ReflectionMethod(UsersController::class, '_name');
        $controller = new UsersController('users', Craft::$app);

        expect($name->invoke($controller, new User(['fullName' => $fullName, 'username' => $username, 'email' => 'nora@example.test'])))->toBeNull();
    })->with([
        'an internationalised username' => [null, 'nóra@bríd.example'],
        'an upper case username' => [null, 'NORA@EXAMPLE.TEST'],
        'an address as the full name' => ['nóra@bríd.example', 'nora'],
    ]);

    it('asks when interactive, and changes nothing when the answer is no', function() {
        [$code, $output, $asked] = retentionTestEraseCommand($this->userId, interactive: true);

        expect($code)->toBe(ExitCode::OK)
            ->and($asked)->toBe(1)
            ->and($output)->toContain('Erase what Hiccup holds for this user and keep the account?')
            ->and($output)->toEndWith("Nothing was changed.\n")
            ->and(retentionTestRows($this->errorId)['users'])->toBe(1);
    });

    it('erases when the answer is yes, and keeps the account', function() {
        [$code, , $asked] = retentionTestEraseCommand($this->userId, interactive: true, answer: true);

        expect($code)->toBe(ExitCode::OK)
            ->and($asked)->toBe(1)
            ->and(retentionTestRows($this->errorId)['users'])->toBe(0)
            ->and(retentionTestCounts($this->errorId)['userCount'])->toBe(0)
            ->and(User::find()->id($this->userId)->exists())->toBeTrue();
    });

    it('erases without asking with --force', function() {
        [$code, $output, $asked] = retentionTestEraseCommand($this->userId, force: true, interactive: true);

        expect($code)->toBe(ExitCode::OK)
            ->and($asked)->toBe(0)
            ->and($output)->toContain('still exists')
            ->and($output)->toContain('Deleted 1 affected-user row and 0 occurrences.')
            ->and(retentionTestRows($this->errorId)['users'])->toBe(0);
    });

    it('does not ask about a user in the trash, which counts as deleted', function() {
        Db::update(Table::ELEMENTS, ['dateDeleted' => Db::prepareDateForDb(CarbonImmutable::now('UTC'))], ['id' => $this->userId]);

        [$code, $output, $asked] = retentionTestEraseCommand($this->userId);

        expect($code)->toBe(ExitCode::OK)
            ->and($asked)->toBe(0)
            ->and($output)->toBe("Deleted 1 affected-user row and 0 occurrences.\n")
            ->and(retentionTestRows($this->errorId)['users'])->toBe(0);
    });
});
