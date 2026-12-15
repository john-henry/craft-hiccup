<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

use Carbon\CarbonImmutable;
use craft\db\Query;
use craft\elements\User;
use craft\helpers\Db;
use johnhenry\hiccup\records\ActivityRecord;
use johnhenry\hiccup\records\ErrorDayRecord;
use johnhenry\hiccup\records\ErrorRecord;
use johnhenry\hiccup\records\ErrorTagRecord;
use johnhenry\hiccup\records\ErrorUserRecord;
use johnhenry\hiccup\records\OccurrenceRecord;
use johnhenry\hiccup\services\Retention;
use johnhenry\hiccup\storage\DbErrorStore;
use johnhenry\hiccupcore\Visitor;

/**
 * Inserts a minimal error row and returns its id.
 *
 * @param string $fingerprint The fingerprint, which must be unique.
 * @return int The new error id.
 */
function schemaTestInsertError(string $fingerprint = 'a'): int
{
    $now = Db::prepareDateForDb(new DateTime());

    Db::insert(ErrorRecord::tableName(), [
        'fingerprint' => str_repeat($fingerprint, 40),
        'class' => 'RuntimeException',
        'message' => 'Boom',
        'file' => '/app/foo.php',
        'line' => 12,
        'source' => 'web',
        'environment' => 'test',
        'firstSeen' => $now,
        'lastSeen' => $now,
        'dateCreated' => $now,
        'dateUpdated' => $now,
        'uid' => craft\helpers\StringHelper::UUID(),
    ]);

    return (int)Craft::$app->getDb()->getLastInsertID(ErrorRecord::tableName());
}

/**
 * Saves a throwaway user and returns it.
 *
 * @return User The saved user.
 */
function schemaTestCreateUser(): User
{
    $user = new User();
    $user->username = 'schema-test-' . uniqid();
    $user->email = $user->username . '@example.test';

    expect(Craft::$app->getElements()->saveElement($user))->toBeTrue();

    return $user;
}

it('creates all five tables', function() {
    $db = Craft::$app->getDb();

    foreach ([
        ErrorRecord::tableName(),
        ErrorDayRecord::tableName(),
        ErrorUserRecord::tableName(),
        ErrorTagRecord::tableName(),
        ActivityRecord::tableName(),
    ] as $table) {
        expect($db->tableExists($table))->toBeTrue($table);
    }

    expect($db->getTableSchema(ErrorRecord::tableName())->columnNames)->toContain(
        'fingerprint',
        'lastFrames',
        'plugin',
        'alertPending',
        'lastAlertedAt',
        'slackPending',
        'slackAlertedAt',
        'issueTracker',
        'issueNumber',
        'issueUrl',
        'issueState',
        'issueCheckedAt',
        'lastContext',
    );
});

it('keeps the Slack alert state apart from email, nothing pending by default', function() {
    $db = Craft::$app->getDb();

    $schema = $db->getTableSchema(ErrorRecord::tableName(), true);

    expect($schema->getColumn('slackPending')->allowNull)->toBeFalse()
        ->and((bool)$schema->getColumn('slackPending')->defaultValue)->toBeFalse()
        ->and($schema->getColumn('slackAlertedAt')->allowNull)->toBeTrue();
});

it('lets a user row stand as a stub and has no people or bots counters', function() {
    $db = Craft::$app->getDb();

    $users = $db->getTableSchema(ErrorUserRecord::tableName(), true);
    $errors = $db->getTableSchema(ErrorRecord::tableName(), true)->columnNames;

    expect($users->getColumn('lastSeen')->allowNull)->toBeTrue()
        ->and($users->getColumn('lastMethod')->allowNull)->toBeTrue()
        ->and($errors)->not->toContain('peopleCount')
        ->and($errors)->not->toContain('botsCount');
});

it('cascades user rows when a user is hard-deleted', function() {
    $errorId = schemaTestInsertError();
    $user = schemaTestCreateUser();
    $now = Db::prepareDateForDb(new DateTime());

    Db::insert(ErrorUserRecord::tableName(), [
        'errorId' => $errorId,
        'userId' => $user->id,
        'count' => 1,
        'firstSeen' => $now,
        'lastSeen' => $now,
        'lastMethod' => 'GET',
    ]);

    expect(ErrorUserRecord::find()->where(['userId' => $user->id])->count())->toBe(1);

    Craft::$app->getElements()->deleteElement($user, true);

    expect(ErrorUserRecord::find()->where(['userId' => $user->id])->count())->toBe(0)
        ->and(ErrorRecord::find()->where(['id' => $errorId])->count())->toBe(1);
});

it('keeps activity when the acting CP user is deleted', function() {
    $errorId = schemaTestInsertError();
    $user = schemaTestCreateUser();
    $now = Db::prepareDateForDb(new DateTime());

    Db::insert(ActivityRecord::tableName(), [
        'errorId' => $errorId,
        'action' => 'resolved',
        'userId' => $user->id,
        'dateCreated' => $now,
    ]);

    Craft::$app->getElements()->deleteElement($user, true);

    $row = ActivityRecord::find()->where(['errorId' => $errorId])->one();

    expect($row)->not->toBeNull()
        ->and($row->userId)->toBeNull();
});
