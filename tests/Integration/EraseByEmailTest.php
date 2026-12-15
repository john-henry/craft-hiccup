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
use johnhenry\hiccup\console\controllers\UsersController;
use johnhenry\hiccup\controllers\ErrorsController;
use johnhenry\hiccup\Hiccup;
use johnhenry\hiccup\helpers\TimeLabel;
use johnhenry\hiccup\records\ActivityRecord;
use johnhenry\hiccup\records\ErrorRecord;
use johnhenry\hiccup\records\ErrorTagRecord;
use johnhenry\hiccup\records\ErrorUserRecord;
use johnhenry\hiccup\records\OccurrenceRecord;
use johnhenry\hiccup\services\ErasureLog;
use johnhenry\hiccup\services\Retention;
use johnhenry\hiccup\utilities\ErasePersonalData;
use johnhenry\hiccupcore\Status;
use markhuot\craftpest\factories\User as UserFactory;
use yii\base\InvalidArgumentException;
use yii\console\ExitCode;
use yii\web\MethodNotAllowedHttpException;
use yii\web\ForbiddenHttpException;

// Helper names carry an `eraseEmailTest` prefix: Pest loads every test file into
// one process, so a bare helper name would collide with another file's.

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
});

afterEach(function() {
    Craft::$app->set('userPermissions', $this->originalPermissions);
    Craft::$app->edition = $this->originalEdition;
});

/**
 * Inserts an error row and returns its id.
 *
 * @param array<string, mixed> $attributes Column overrides.
 * @return int
 */
function eraseEmailTestError(array $attributes = []): int
{
    $now = CarbonImmutable::now('UTC');

    Db::insert(ErrorRecord::tableName(), array_merge([
        'fingerprint' => sha1(StringHelper::randomString(20)),
        'class' => 'App\\Contact\\MailerException',
        'message' => 'The mailer refused the message',
        'file' => 'modules/Contact.php',
        'line' => 10,
        'source' => 'web',
        'url' => 'https://site.test/contact',
        'statusCode' => 500,
        'environment' => 'production',
        'status' => Status::UNRESOLVED,
        'count' => 9,
        'userCount' => 0,
        'anonymousCount' => 9,
        'firstSeen' => Db::prepareDateForDb($now->subDay()),
        'lastSeen' => Db::prepareDateForDb($now),
        'dateCreated' => Db::prepareDateForDb($now),
        'dateUpdated' => Db::prepareDateForDb($now),
        'uid' => StringHelper::UUID(),
    ], $attributes));

    return (int)Craft::$app->getDb()->getLastInsertID(ErrorRecord::tableName());
}

/**
 * Inserts an occurrence row and returns its id.
 *
 * @param int $errorId The error id.
 * @param array<string, mixed> $attributes Column overrides; a `request` array is JSON-encoded.
 * @return int
 */
function eraseEmailTestOccurrence(int $errorId, array $attributes = []): int
{
    if (is_array($attributes['request'] ?? null)) {
        $attributes['request'] = Json::encode($attributes['request']);
    }

    Db::insert(OccurrenceRecord::tableName(), array_merge([
        'errorId' => $errorId,
        'occurredAt' => Db::prepareDateForDb(CarbonImmutable::now('UTC')),
        'source' => 'web',
        'message' => 'The mailer refused the message',
        'url' => 'https://site.test/contact',
        'statusCode' => 500,
        'userId' => null,
        'frames' => '[]',
        'request' => null,
        'tags' => '{}',
    ], $attributes));

    return (int)Craft::$app->getDb()->getLastInsertID(OccurrenceRecord::tableName());
}

/**
 * Returns a stored request snapshot with the given body.
 *
 * @param array<string, mixed>|string|null $body The parsed body fields, or the raw body text.
 * @param string $url The request URL.
 * @return array<string, mixed>
 */
function eraseEmailTestRequest(array|string|null $body, string $url = 'https://site.test/contact'): array
{
    return [
        'method' => 'POST',
        'url' => $url,
        'headers' => ['host' => 'site.test'],
        'body' => $body,
        'bodyTruncated' => false,
        'bodyWithheld' => false,
        'bodySize' => 40,
        'files' => [],
        'userAgent' => 'Mozilla/5.0',
    ];
}

/**
 * Returns the ids of the occurrences still stored for an error.
 *
 * @param int $errorId The error id.
 * @return int[]
 */
function eraseEmailTestOccurrenceIds(int $errorId): array
{
    return array_map('intval', (new Query())
        ->select(['id'])
        ->from(OccurrenceRecord::tableName())
        ->where(['errorId' => $errorId])
        ->orderBy(['id' => SORT_ASC])
        ->column());
}

/**
 * Returns an error row.
 *
 * @param int $errorId The error id.
 * @return array<string, mixed>
 */
function eraseEmailTestErrorRow(int $errorId): array
{
    $row = (new Query())->from(ErrorRecord::tableName())->where(['id' => $errorId])->one();
    expect($row)->toBeArray();

    return $row;
}

/**
 * Saves a user with an email address and returns it.
 *
 * @param string $email The address.
 * @return User
 */
function eraseEmailTestUser(string $email): User
{
    $user = new User();
    $user->username = 'erase-email-' . StringHelper::randomString(10);
    $user->email = $email;
    expect(Craft::$app->getElements()->saveElement($user))->toBeTrue();

    return $user;
}

/**
 * Moves a user to the trash without running Craft's delete, as when it happened while Hiccup was disabled.
 *
 * @param User $user The user.
 * @return void
 */
function eraseEmailTestTrash(User $user): void
{
    Db::update(Table::ELEMENTS, ['dateDeleted' => Db::prepareDateForDb(CarbonImmutable::now('UTC'))], ['id' => $user->id]);
}

/**
 * Returns the ids of the users with a row on an error.
 *
 * @param int $errorId The error id.
 * @return int[]
 */
function eraseEmailTestUserIds(int $errorId): array
{
    return array_map('intval', (new Query())->select(['userId'])->from(ErrorUserRecord::tableName())->where(['errorId' => $errorId])->column());
}

/**
 * Saves Bob, who has the address, and Ann, who doesn't, each with a row and occurrences on one error.
 *
 * Bob's row has the address in its last URL and one of his own occurrences
 * holds it. Ann, signed in, typed Bob's address into a form once.
 *
 * @return array{0: User, 1: User, 2: int, 3: array{bobsOwn: int, bobsWithAddress: int, annForBob: int, annOwn: int}}
 */
function eraseEmailTestBobAndAnn(): array
{
    $bob = eraseEmailTestUser('bob@example.com');
    $ann = eraseEmailTestUser('ann-' . StringHelper::randomString(6) . '@example.com');
    $id = eraseEmailTestError(['userCount' => 2]);
    $now = Db::prepareDateForDb(CarbonImmutable::now('UTC'));

    foreach ([[$bob, 'https://site.test/account?email=bob%40example.com'], [$ann, 'https://site.test/contact']] as [$user, $url]) {
        Db::insert(ErrorUserRecord::tableName(), [
            'errorId' => $id,
            'userId' => $user->id,
            'count' => 1,
            'firstSeen' => $now,
            'lastSeen' => $now,
            'lastUrl' => $url,
            'lastMethod' => 'GET',
        ]);
    }

    return [$bob, $ann, $id, [
        'bobsOwn' => eraseEmailTestOccurrence($id, ['userId' => $bob->id]),
        'bobsWithAddress' => eraseEmailTestOccurrence($id, ['userId' => $bob->id, 'message' => 'Could not deliver to bob@example.com']),
        'annForBob' => eraseEmailTestOccurrence($id, ['userId' => $ann->id, 'request' => eraseEmailTestRequest(['friend' => 'bob@example.com'])]),
        'annOwn' => eraseEmailTestOccurrence($id, ['userId' => $ann->id]),
    ]];
}

/**
 * Returns the service.
 *
 * @return Retention
 */
function eraseEmailTestRetention(): Retention
{
    return Hiccup::getInstance()->getRetention();
}

/**
 * Runs the erase-email console action and returns its exit code and output.
 *
 * @param string|null $email The --email option.
 * @param bool $dryRun The --dry-run option.
 * @return array{0: int, 1: string}
 */
function eraseEmailTestConsole(?string $email, bool $dryRun = false): array
{
    $controller = new class('users', Craft::$app) extends UsersController {
        public string $captured = '';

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
    };
    $controller->interactive = false;
    $controller->email = $email;
    $controller->dryRun = $dryRun;

    return [$controller->actionEraseEmail(), $controller->captured];
}

/**
 * Returns the utility's email input from its rendered page.
 *
 * @param string $html The page.
 * @return DOMElement
 */
function eraseEmailTestInput(string $html): DOMElement
{
    $doc = new DOMDocument();
    libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="utf-8"?>' . $html);
    libxml_clear_errors();
    $input = $doc->getElementById('hc-erase-address');
    expect($input)->toBeInstanceOf(DOMElement::class);

    return $input;
}

/**
 * Returns every message the logger holds, as text.
 *
 * @return string
 */
function eraseEmailTestLogText(): string
{
    return implode("\n", array_map(
        static fn(array $message) => is_string($message[0]) ? $message[0] : print_r($message[0], true),
        Craft::getLogger()->messages,
    ));
}

describe('Finding and erasing by email address', function() {
    it('finds and erases an anonymous occurrence with the address in a form body', function() {
        $id = eraseEmailTestError();
        $match = eraseEmailTestOccurrence($id, ['request' => eraseEmailTestRequest(['fromEmail' => 'Bob@Example.com', 'message' => 'Hello'])]);
        $other = eraseEmailTestOccurrence($id, ['request' => eraseEmailTestRequest(['fromEmail' => 'ann@example.com'])]);

        $preview = eraseEmailTestRetention()->findByEmail('bob@example.com');

        expect($preview['occurrences'])->toBe(1)
            ->and($preview['errors'])->toHaveCount(1)
            ->and($preview['errors'][0]['id'])->toBe($id)
            ->and($preview['errors'][0]['class'])->toBe('App\\Contact\\MailerException')
            ->and($preview['errors'][0]['occurrences'])->toBe(1)
            ->and($preview['errors'][0]['lastSeen'])->toBeString()
            ->and(eraseEmailTestOccurrenceIds($id))->toBe([$match, $other]);

        expect(eraseEmailTestRetention()->eraseByEmail('bob@example.com'))->toBe(['occurrences' => 1, 'errorsTouched' => 1])
            ->and(eraseEmailTestOccurrenceIds($id))->toBe([$other]);
    });

    it('finds an address in a raw form body, where it is percent-encoded', function() {
        $id = eraseEmailTestError();
        eraseEmailTestOccurrence($id, ['request' => eraseEmailTestRequest('fromEmail=bob%40example.com&message=Hi')]);

        expect(eraseEmailTestRetention()->eraseByEmail('bob@example.com'))->toBe(['occurrences' => 1, 'errorsTouched' => 1])
            ->and(eraseEmailTestOccurrenceIds($id))->toBe([]);
    });

    it('finds an address in a raw JSON body', function() {
        $id = eraseEmailTestError();
        eraseEmailTestOccurrence($id, ['request' => eraseEmailTestRequest('{"customer":{"email":"bob@example.com"}}')]);

        expect(eraseEmailTestRetention()->eraseByEmail('BOB@example.com')['occurrences'])->toBe(1)
            ->and(eraseEmailTestOccurrenceIds($id))->toBe([]);
    });

    it('finds an address in a URL query string, percent-encoded', function() {
        $id = eraseEmailTestError();
        $url = 'https://site.test/unsubscribe?email=bob%40example.com&list=news';
        eraseEmailTestOccurrence($id, ['url' => $url, 'request' => eraseEmailTestRequest(null, $url)]);

        expect(eraseEmailTestRetention()->findByEmail('bob@example.com')['occurrences'])->toBe(1)
            ->and(eraseEmailTestRetention()->eraseByEmail('bob@example.com')['occurrences'])->toBe(1)
            ->and(eraseEmailTestOccurrenceIds($id))->toBe([]);
    });

    it('finds an address in an occurrence message', function() {
        $id = eraseEmailTestError();
        eraseEmailTestOccurrence($id, ['message' => 'Could not deliver to <bob@example.com>.']);

        expect(eraseEmailTestRetention()->eraseByEmail('bob@example.com')['occurrences'])->toBe(1)
            ->and(eraseEmailTestOccurrenceIds($id))->toBe([]);
    });

    it('leaves a longer address that only contains the one being erased', function() {
        $id = eraseEmailTestError(['message' => 'Could not deliver to jimbob@example.com']);
        $kept = [
            eraseEmailTestOccurrence($id, ['request' => eraseEmailTestRequest(['fromEmail' => 'jimbob@example.com'])]),
            eraseEmailTestOccurrence($id, ['message' => 'Could not deliver to jimbob@example.com']),
            eraseEmailTestOccurrence($id, ['url' => 'https://site.test/u?email=jimbob%40example.com']),
            eraseEmailTestOccurrence($id, ['message' => 'Could not deliver to bob@example.community']),
            eraseEmailTestOccurrence($id, ['request' => eraseEmailTestRequest('email=bob%40example.com.au')]),
        ];

        expect(eraseEmailTestRetention()->findByEmail('bob@example.com'))->toBe(['errors' => [], 'occurrences' => 0, 'users' => 0, 'liveUsers' => []])
            ->and(eraseEmailTestRetention()->eraseByEmail('bob@example.com'))->toBe(['occurrences' => 0, 'errorsTouched' => 0])
            ->and(eraseEmailTestOccurrenceIds($id))->toBe($kept)
            ->and(eraseEmailTestErrorRow($id)['message'])->toBe('Could not deliver to jimbob@example.com');
    });

    it('replaces the error row message and URL holding the address with [erased], and leaves the counts', function() {
        $id = eraseEmailTestError([
            'message' => 'Could not deliver to bob@example.com',
            'url' => 'https://site.test/unsubscribe?email=bob%40example.com',
        ]);
        $untouched = eraseEmailTestError(['message' => 'Unrelated', 'url' => 'https://site.test/']);

        $preview = eraseEmailTestRetention()->findByEmail('bob@example.com');

        expect($preview['occurrences'])->toBe(0)
            ->and($preview['errors'])->toHaveCount(1)
            ->and($preview['errors'][0]['message'])->toBeTrue()
            ->and($preview['errors'][0]['url'])->toBeTrue();

        expect(eraseEmailTestRetention()->eraseByEmail('bob@example.com'))->toBe(['occurrences' => 0, 'errorsTouched' => 1]);

        $row = eraseEmailTestErrorRow($id);
        expect($row['message'])->toBe('[erased]')
            ->and($row['url'])->toBe('[erased]')
            ->and((int)$row['count'])->toBe(9)
            ->and((int)$row['anonymousCount'])->toBe(9)
            ->and(eraseEmailTestErrorRow($untouched)['message'])->toBe('Unrelated');
    });

    it('erases a trashed user who has the address, lowers the user count and leaves other users alone', function() {
        [$bob, $ann, $id, $occurrences] = eraseEmailTestBobAndAnn();
        // Trashed while Hiccup was off, so nothing erased the rows on the way.
        eraseEmailTestTrash($bob);

        $preview = eraseEmailTestRetention()->findByEmail('bob@example.com');
        expect($preview['users'])->toBe(1)
            ->and($preview['liveUsers'])->toBe([])
            ->and($preview['occurrences'])->toBe(3);

        expect(eraseEmailTestRetention()->eraseByEmail('bob@example.com'))->toBe(['occurrences' => 3, 'errorsTouched' => 1])
            ->and(eraseEmailTestOccurrenceIds($id))->toBe([$occurrences['annOwn']])
            ->and((int)eraseEmailTestErrorRow($id)['userCount'])->toBe(1)
            ->and((int)eraseEmailTestErrorRow($id)['count'])->toBe(9)
            ->and(eraseEmailTestUserIds($id))->toBe([(int)$ann->id]);
    });

    it('leaves the rows and occurrences of a user who still exists with the address, and erases the rest', function() {
        [$bob, $ann, $id, $occurrences] = eraseEmailTestBobAndAnn();
        $anonymous = eraseEmailTestOccurrence($id, ['request' => eraseEmailTestRequest(['fromEmail' => 'bob@example.com'])]);
        Db::insert(ErrorTagRecord::tableName(), ['errorId' => $id, 'tagKey' => 'customer', 'tagValue' => 'bob@example.com', 'count' => 1]);
        Db::update(ErrorRecord::tableName(), ['message' => 'Bounce from bob@example.com'], ['id' => $id]);

        $preview = eraseEmailTestRetention()->findByEmail('bob@example.com');

        expect($preview['liveUsers'])->toBe([(int)$bob->id])
            ->and($preview['users'])->toBe(0)
            // Ann's occurrence for Bob and the anonymous form post; Bob's own two are his account's.
            ->and($preview['occurrences'])->toBe(2)
            ->and($preview['errors'][0]['userUrls'])->toBeFalse()
            ->and($preview['errors'][0]['tags'])->toBe(1)
            ->and($preview['errors'][0]['message'])->toBeTrue();

        expect(eraseEmailTestRetention()->eraseByEmail('bob@example.com'))->toBe(['occurrences' => 2, 'errorsTouched' => 1])
            ->and(eraseEmailTestOccurrenceIds($id))->toEqualCanonicalizing([$occurrences['bobsOwn'], $occurrences['bobsWithAddress'], $occurrences['annOwn']])
            ->and($anonymous)->not->toBeIn(eraseEmailTestOccurrenceIds($id))
            ->and(eraseEmailTestUserIds($id))->toEqualCanonicalizing([(int)$bob->id, (int)$ann->id])
            ->and((new Query())->select(['lastUrl'])->from(ErrorUserRecord::tableName())->where(['errorId' => $id, 'userId' => $bob->id])->scalar())->toBe('https://site.test/account?email=bob%40example.com')
            ->and((int)eraseEmailTestErrorRow($id)['userCount'])->toBe(2)
            ->and(eraseEmailTestErrorRow($id)['message'])->toBe('[erased]')
            ->and((new Query())->from(ErrorTagRecord::tableName())->where(['errorId' => $id])->exists())->toBeFalse();
    });

    it('names a user who still exists with the address even when nothing else matches, and changes nothing', function() {
        $bob = eraseEmailTestUser('bob@example.com');
        $id = eraseEmailTestError(['userCount' => 1]);
        $own = eraseEmailTestOccurrence($id, ['userId' => $bob->id, 'message' => 'Could not deliver to bob@example.com']);

        expect(eraseEmailTestRetention()->findByEmail('bob@example.com'))->toBe(['errors' => [], 'occurrences' => 0, 'users' => 0, 'liveUsers' => [(int)$bob->id]])
            ->and(eraseEmailTestRetention()->eraseByEmail('bob@example.com'))->toBe(['occurrences' => 0, 'errorsTouched' => 0])
            ->and(eraseEmailTestOccurrenceIds($id))->toBe([$own]);
    });

    it('does not report a user deleted through Craft, whose data went with the erase on delete', function() {
        [$bob, $ann, $id, $occurrences] = eraseEmailTestBobAndAnn();
        expect(Craft::$app->getElements()->deleteElement($bob))->toBeTrue()
            ->and((int)eraseEmailTestErrorRow($id)['userCount'])->toBe(1);

        $preview = eraseEmailTestRetention()->findByEmail('bob@example.com');

        // Only Ann's occurrence for Bob is left.
        expect($preview['users'])->toBe(0)
            ->and($preview['liveUsers'])->toBe([])
            ->and($preview['occurrences'])->toBe(1)
            ->and(eraseEmailTestRetention()->eraseByEmail('bob@example.com'))->toBe(['occurrences' => 1, 'errorsTouched' => 1])
            ->and(eraseEmailTestOccurrenceIds($id))->toBe([$occurrences['annOwn']])
            ->and((int)eraseEmailTestErrorRow($id)['userCount'])->toBe(1)
            ->and(eraseEmailTestUserIds($id))->toBe([(int)$ann->id]);
    });

    it('does not report a user who still exists with the address but has nothing stored', function() {
        $guest = eraseEmailTestUser('bob@example.com');
        $id = eraseEmailTestError();
        $anonymous = eraseEmailTestOccurrence($id, ['request' => eraseEmailTestRequest(['fromEmail' => 'bob@example.com'])]);

        $preview = eraseEmailTestRetention()->findByEmail('bob@example.com');

        expect($preview['liveUsers'])->toBe([])
            ->and($preview['users'])->toBe(0)
            ->and($preview['occurrences'])->toBe(1)
            ->and(User::find()->id($guest->id)->exists())->toBeTrue();

        [$code, $output] = eraseEmailTestConsole('bob@example.com');

        expect($code)->toBe(ExitCode::OK)
            ->and($output)->not->toContain('still exists')
            ->and($anonymous)->not->toBeIn(eraseEmailTestOccurrenceIds($id));
    });

    it('reports a user who still exists with only a bare row left by retention', function() {
        $bob = eraseEmailTestUser('bob@example.com');
        $id = eraseEmailTestError(['userCount' => 1]);
        Db::insert(ErrorUserRecord::tableName(), [
            'errorId' => $id,
            'userId' => $bob->id,
            'count' => 3,
            'firstSeen' => Db::prepareDateForDb(CarbonImmutable::now('UTC')->subDays(200)),
            'lastSeen' => null,
            'lastMethod' => null,
        ]);

        expect(eraseEmailTestRetention()->findByEmail('bob@example.com')['liveUsers'])->toBe([(int)$bob->id]);
    });

    it('replaces the address in any user\'s last URL or referrer with [erased], and leaves the rest of the row', function() {
        $ann = eraseEmailTestUser('ann-' . StringHelper::randomString(6) . '@example.com');
        $cid = eraseEmailTestUser('cid-' . StringHelper::randomString(6) . '@example.com');
        $id = eraseEmailTestError(['userCount' => 2]);
        $now = Db::prepareDateForDb(CarbonImmutable::now('UTC'));
        $rows = [
            (int)$ann->id => ['https://site.test/account?email=bob%40example.com', 'https://mail.test/?to=bob@example.com'],
            (int)$cid->id => ['https://site.test/contact', 'https://site.test/u?email=jimbob%40example.com'],
        ];

        foreach ($rows as $userId => [$url, $referrer]) {
            Db::insert(ErrorUserRecord::tableName(), [
                'errorId' => $id,
                'userId' => $userId,
                'count' => 3,
                'firstSeen' => $now,
                'lastSeen' => $now,
                'lastUrl' => $url,
                'lastMethod' => 'GET',
                'lastReferrer' => $referrer,
            ]);
        }

        $preview = eraseEmailTestRetention()->findByEmail('bob@example.com');

        expect($preview['errors'])->toHaveCount(1)
            ->and($preview['errors'][0]['userUrls'])->toBeTrue()
            ->and($preview['errors'][0]['occurrences'])->toBe(0);

        expect(eraseEmailTestRetention()->eraseByEmail('bob@example.com'))->toBe(['occurrences' => 0, 'errorsTouched' => 1]);

        $stored = (new Query())->from(ErrorUserRecord::tableName())->where(['errorId' => $id])->indexBy('userId')->all();

        expect($stored[$ann->id]['lastUrl'])->toBe('[erased]')
            ->and($stored[$ann->id]['lastReferrer'])->toBe('[erased]')
            ->and((int)$stored[$ann->id]['count'])->toBe(3)
            ->and($stored[$cid->id]['lastUrl'])->toBe('https://site.test/contact')
            ->and($stored[$cid->id]['lastReferrer'])->toBe('https://site.test/u?email=jimbob%40example.com')
            ->and((int)eraseEmailTestErrorRow($id)['userCount'])->toBe(2);
    });

    it('deletes tag values holding the address and keeps the other tags', function() {
        $id = eraseEmailTestError();

        foreach ([['customer', 'bob@example.com', 4], ['customer', 'jimbob@example.com', 2], ['browser', 'Firefox', 6]] as [$key, $value, $count]) {
            Db::insert(ErrorTagRecord::tableName(), ['errorId' => $id, 'tagKey' => $key, 'tagValue' => $value, 'count' => $count]);
        }

        $tagged = eraseEmailTestOccurrence($id, ['tags' => Json::encode(['customer' => ['bob@example.com']])]);
        $other = eraseEmailTestOccurrence($id, ['tags' => Json::encode(['customer' => ['jimbob@example.com']])]);

        $preview = eraseEmailTestRetention()->findByEmail('bob@example.com');

        expect($preview['errors'])->toHaveCount(1)
            ->and($preview['errors'][0]['tags'])->toBe(1)
            ->and($preview['occurrences'])->toBe(1);

        expect(eraseEmailTestRetention()->eraseByEmail('bob@example.com'))->toBe(['occurrences' => 1, 'errorsTouched' => 1])
            ->and(eraseEmailTestOccurrenceIds($id))->toBe([$other])
            ->and($tagged)->not->toBe($other);

        $values = (new Query())->select(['tagValue'])->from(ErrorTagRecord::tableName())->where(['errorId' => $id])->column();

        expect($values)->toEqualCanonicalizing(['jimbob@example.com', 'Firefox']);
    });

    it('does not take an address with more local-part characters in front for the one being erased', function(string $text) {
        $id = eraseEmailTestError();
        $kept = eraseEmailTestOccurrence($id, ['message' => $text]);

        expect(eraseEmailTestRetention()->findByEmail('bob@example.com')['occurrences'])->toBe(0)
            ->and(eraseEmailTestOccurrenceIds($id))->toBe([$kept]);
    })->with([
        'apostrophe' => "Could not deliver to o'bob@example.com",
        'hash' => 'Could not deliver to #bob@example.com',
        'brace' => 'Could not deliver to {bob@example.com',
        'backtick' => 'Could not deliver to `bob@example.com',
        'tilde' => 'Could not deliver to ~bob@example.com',
    ]);

    it('still finds an address that ends a URL path', function() {
        $id = eraseEmailTestError();
        eraseEmailTestOccurrence($id, ['url' => 'https://site.test/profile/bob@example.com']);

        expect(eraseEmailTestRetention()->findByEmail('bob@example.com')['occurrences'])->toBe(1);
    });

    it('records one erasure log entry with the counts and adds nothing to the errors\' activity', function() {
        $a = eraseEmailTestError();
        $b = eraseEmailTestError(['message' => 'Bounce from bob@example.com']);
        $c = eraseEmailTestError();
        eraseEmailTestOccurrence($a, ['message' => 'bob@example.com']);

        eraseEmailTestRetention()->eraseByEmail('bob@example.com');

        $entries = (new Query())->from(ErasureLog::TABLE)->all();

        expect((int)(new Query())->from(ActivityRecord::tableName())->where(['errorId' => [$a, $b, $c]])->count())->toBe(0)
            ->and($entries)->toHaveCount(1)
            ->and($entries[0]['operation'])->toBe(ErasureLog::OPERATION_EMAIL)
            ->and($entries[0]['outcome'])->toBe(ErasureLog::OUTCOME_COMPLETED)
            ->and(array_map('intval', [$entries[0]['errors'], $entries[0]['occurrences'], $entries[0]['fields']]))->toBe([2, 1, 1])
            ->and(Json::encode($entries))->not->toContain('bob@');
    });

    it('scans more than one batch', function() {
        $id = eraseEmailTestError();

        for ($i = 0; $i < Retention::EMAIL_SCAN_BATCH_SIZE + 5; $i++) {
            eraseEmailTestOccurrence($id, ['message' => $i % 2 ? 'Failed for bob@example.com' : 'Failed for someone else']);
        }

        $expected = intdiv(Retention::EMAIL_SCAN_BATCH_SIZE + 5, 2);

        expect(eraseEmailTestRetention()->findByEmail('bob@example.com')['occurrences'])->toBe($expected)
            ->and(eraseEmailTestRetention()->eraseByEmail('bob@example.com')['occurrences'])->toBe($expected)
            ->and(count(eraseEmailTestOccurrenceIds($id)))->toBe(Retention::EMAIL_SCAN_BATCH_SIZE + 5 - $expected);
    });

    it('refuses an invalid address', function(string $email) {
        expect(fn() => eraseEmailTestRetention()->findByEmail($email))->toThrow(InvalidArgumentException::class)
            ->and(fn() => eraseEmailTestRetention()->eraseByEmail($email))->toThrow(InvalidArgumentException::class);
    })->with(['', 'bob', 'bob@', 'bob@localhost', 'bob@example.com\' OR 1=1']);

    it('never writes the address to the log', function() {
        $id = eraseEmailTestError(['message' => 'Bounce from bob@example.com']);
        eraseEmailTestOccurrence($id, ['message' => 'bob@example.com']);
        Craft::getLogger()->flush();

        eraseEmailTestRetention()->findByEmail('bob@example.com');
        eraseEmailTestRetention()->eraseByEmail('bob@example.com');
        eraseEmailTestConsole('bob@example.com');

        $log = eraseEmailTestLogText();

        expect($log)->toContain('Erased personal data on request')
            ->and(strtolower($log))->not->toContain('bob@example.com')
            ->and(strtolower($log))->not->toContain('bob%40example.com');
    });

    it('finds and erases an address in a cause chain message', function() {
        $chain = Json::encode([['class' => 'PDOException', 'message' => 'Duplicate entry \'bob@example.com\' for key \'email\'', 'file' => 'vendor/yiisoft/yii2/db/Command.php', 'line' => 1302]]);
        $id = eraseEmailTestError(['lastChain' => $chain]);
        eraseEmailTestOccurrence($id, ['chain' => $chain]);
        $kept = eraseEmailTestOccurrence($id, ['chain' => Json::encode([['class' => 'PDOException', 'message' => 'Duplicate entry \'ann@example.com\'', 'file' => 'a.php', 'line' => 1]])]);

        $preview = eraseEmailTestRetention()->findByEmail('bob@example.com');

        expect($preview['occurrences'])->toBe(1)
            ->and($preview['errors'][0]['details'])->toBeTrue()
            ->and($preview['errors'][0]['message'])->toBeFalse();

        expect(eraseEmailTestRetention()->eraseByEmail('bob@example.com'))->toBe(['occurrences' => 1, 'errorsTouched' => 1])
            ->and(eraseEmailTestOccurrenceIds($id))->toBe([$kept])
            ->and(eraseEmailTestErrorRow($id)['lastChain'])->toBeNull()
            ->and(eraseEmailTestErrorRow($id)['message'])->toBe('The mailer refused the message');
    });

    it('finds and erases an address in a queue job description', function() {
        $context = Json::encode(['craftVersion' => '5.6.0', 'job' => ['class' => 'modules\\jobs\\SendReceipt', 'description' => 'Sending a receipt to bob@example.com', 'attempt' => 2, 'id' => '481']]);
        $id = eraseEmailTestError(['source' => 'queue', 'lastContext' => $context]);
        eraseEmailTestOccurrence($id, ['source' => 'queue', 'context' => $context]);

        expect(eraseEmailTestRetention()->findByEmail('bob@example.com')['errors'][0]['details'])->toBeTrue()
            ->and(eraseEmailTestRetention()->eraseByEmail('bob@example.com'))->toBe(['occurrences' => 1, 'errorsTouched' => 1])
            ->and(eraseEmailTestOccurrenceIds($id))->toBe([])
            ->and(eraseEmailTestErrorRow($id)['lastContext'])->toBeNull()
            ->and((int)eraseEmailTestErrorRow($id)['count'])->toBe(9);
    });

    it('finds and erases an address in a console command argument', function() {
        $context = Json::encode(['craftVersion' => '5.6.0', 'command' => ['route' => 'site-module/users/resend', 'arguments' => ['bob@example.com', '--force']]]);
        $id = eraseEmailTestError(['source' => 'console', 'lastContext' => $context]);
        eraseEmailTestOccurrence($id, ['source' => 'console', 'context' => $context]);
        $other = eraseEmailTestOccurrence($id, ['source' => 'console', 'context' => Json::encode(['command' => ['route' => 'site-module/users/resend', 'arguments' => ['jimbob@example.com']]])]);

        expect(eraseEmailTestRetention()->eraseByEmail('bob@example.com'))->toBe(['occurrences' => 1, 'errorsTouched' => 1])
            ->and(eraseEmailTestOccurrenceIds($id))->toBe([$other])
            ->and(eraseEmailTestErrorRow($id)['lastContext'])->toBeNull();
    });
});

describe('The erase-email console command', function() {
    it('prints the preview and erases', function() {
        $id = eraseEmailTestError();
        eraseEmailTestOccurrence($id, ['message' => 'bob@example.com']);

        [$code, $output] = eraseEmailTestConsole('bob@example.com');

        expect($code)->toBe(ExitCode::OK)
            ->and($output)->toContain('App\\Contact\\MailerException')
            ->and($output)->toContain('1 occurrence')
            ->and($output)->toContain('Deleted 1 occurrence and touched 1 error.')
            ->and(eraseEmailTestOccurrenceIds($id))->toBe([]);
    });

    it('changes nothing on a dry run', function() {
        $id = eraseEmailTestError(['message' => 'Bounce from bob@example.com']);
        $occurrence = eraseEmailTestOccurrence($id, ['message' => 'bob@example.com']);

        [$code, $output] = eraseEmailTestConsole('bob@example.com', true);

        expect($code)->toBe(ExitCode::OK)
            ->and($output)->toContain('Dry run')
            ->and(eraseEmailTestOccurrenceIds($id))->toBe([$occurrence])
            ->and(eraseEmailTestErrorRow($id)['message'])->toBe('Bounce from bob@example.com')
            ->and((new Query())->from(ActivityRecord::tableName())->where(['errorId' => $id])->exists())->toBeFalse();
    });

    it('names a user who still exists with the address, skips their rows and erases the rest', function() {
        [$bob, , $id, $occurrences] = eraseEmailTestBobAndAnn();

        [$code, $output] = eraseEmailTestConsole('bob@example.com');

        expect($code)->toBe(ExitCode::OK)
            ->and($output)->toContain("User $bob->id has this address and still exists, so their own rows are skipped. Delete the user in Craft to erase those too, or keep the account and run hiccup/users/erase --user=$bob->id --force.")
            ->and($output)->toContain('Matches 1 occurrence on 1 error:')
            ->and($output)->not->toContain('deleted user')
            ->and($output)->toContain('Deleted 1 occurrence and touched 1 error.')
            ->and(eraseEmailTestOccurrenceIds($id))->toEqualCanonicalizing([$occurrences['bobsOwn'], $occurrences['bobsWithAddress'], $occurrences['annOwn']])
            ->and(eraseEmailTestUserIds($id))->toContain((int)$bob->id);
    });

    it('names a user who still exists with the address on a dry run, and says when nothing else matches', function() {
        $bob = eraseEmailTestUser('bob@example.com');
        $id = eraseEmailTestError(['userCount' => 1]);
        $own = eraseEmailTestOccurrence($id, ['userId' => $bob->id, 'message' => 'bob@example.com']);

        [$code, $output] = eraseEmailTestConsole('bob@example.com', true);

        expect($code)->toBe(ExitCode::OK)
            ->and($output)->toBe("User $bob->id has this address and still exists, so their own rows are skipped. Delete the user in Craft to erase those too, or keep the account and run hiccup/users/erase --user=$bob->id --force. See https://johnhenry.ie/plugins/hiccup/docs/guide/users-and-erasure#data-erasure-options\nNothing else stored matches that address.\n")
            ->and(eraseEmailTestOccurrenceIds($id))->toBe([$own]);
    });

    it('counts a trashed user with the address as a deleted user', function() {
        [$bob] = eraseEmailTestBobAndAnn();
        eraseEmailTestTrash($bob);

        [$code, $output] = eraseEmailTestConsole('bob@example.com', true);

        expect($code)->toBe(ExitCode::OK)
            ->and($output)->toContain('Matches 3 occurrences on 1 error, and the data of 1 deleted user:')
            ->and($output)->not->toContain('still exists');
    });

    it('says so when nothing matches', function() {
        [$code, $output] = eraseEmailTestConsole('nobody-' . StringHelper::randomString(6) . '@example.com');

        expect($code)->toBe(ExitCode::OK)
            ->and($output)->toContain('Nothing stored matches that address.');
    });

    it('exits non-zero on a missing or invalid address', function(?string $email) {
        [$code] = eraseEmailTestConsole($email);

        expect($code)->toBe(ExitCode::USAGE);
    })->with([null, '', 'not-an-address']);
});

describe('The Hiccup Personal Data utility', function() {
    it('is registered as a utility', function() {
        expect(Craft::$app->getUtilities()->getAllUtilityTypes())->toContain(ErasePersonalData::class)
            ->and(ErasePersonalData::id())->toBe('hiccup-erase-personal-data')
            ->and(ErasePersonalData::displayName())->toBe('Hiccup Personal Data');
    });

    it('renders the form for an admin', function() {
        $this->actingAs(UserFactory::factory()->admin(true)->create());

        $html = $this->get('admin/utilities/' . ErasePersonalData::id())->assertOk()->content;

        $input = eraseEmailTestInput($html);
        $attributes = [];

        foreach ($input->attributes as $attribute) {
            $attributes[$attribute->name] = $attribute->value;
        }

        ksort($attributes);

        expect($html)->toContain('Hiccup Personal Data')
            ->and($html)->not->toContain('Clean up personal data')
            ->and($html)->toContain('Find and remove personal information retained by Hiccup.</strong> This utility does not change Craft accounts, entries, orders or other plugin data.')
            ->and($html)->toContain('Hiccup automatically removes linked diagnostic data when a Craft user is deleted.')
            // The technical detail sits behind Craft's own field toggle.
            ->and($html)->toContain('<button type="button" class="fieldtoggle" data-target="hc-erase-about">')
            ->and($html)->toContain('data already sent through optional integrations: alert emails, Slack messages, GitHub issues and MCP clients')
            ->and($html)->toContain('<h2 id="hc-find-heading">Find personal data by email</h2>')
            ->and($html)->toContain('Searching does not erase any data.')
            ->and($html)->toContain('>Find matching data</button>')
            ->and($html)->toContain('class="hc-erase-field"')
            ->and($html)->toContain('<button type="button" class="fieldtoggle" data-target="hc-erase-about">How data removal works</button>')
            // One set of terms, explained once.
            ->and(occurrencesTestXpath($html, '//ul[@data-hc-erase-terms]/li/strong'))->toBe(['Associated issues', 'User associations', 'Retained occurrence details', 'Diagnostic records'])
            // The JSON-encoded copy for the account result and its confirmation.
            ->and($html)->toContain('"active":"Active Craft user"')
            ->and($html)->toContain('"associatedIssues":"Associated issues"')
            ->and($html)->toContain('"retainedDetails":"Retained occurrence details"')
            ->and($html)->toContain('"keepAccount":"You can erase this user\\u2019s Hiccup history without deleting their Craft account."')
            ->and($html)->toContain('"permanent":"Erasure is permanent. Stored occurrence details will be deleted and the user will no longer be associated with the relevant issues."')
            ->and($html)->toContain('"eraseUser":"Erase user\\u2019s Hiccup data"')
            ->and($html)->toContain('"viewUser":"View user account"')
            ->and($html)->toContain('"userRows":"Remove the user\\u2019s association with {count, plural, =1{# issue} other{# issues}}."')
            ->and($html)->toContain('"userOccurrences":"Permanently erase {count, plural, =1{# retained occurrence record} other{# retained occurrence records}}."')
            ->and($html)->toContain('"preserveAccount":"Preserve the underlying Craft user account."')
            ->and($html)->toContain('"preserveUnrelated":"Preserve unrelated diagnostic records."')
            ->and($html)->toContain('"confirmGo":"Erase Hiccup data"')
            ->and($html)->toContain('"noAdditional":"No additional matching data found."')
            ->and($html)->toContain('"undone":"This action cannot be undone."')
            ->and($html)->toContain('"eraseMatching":"Erase matching data"')
            ->and($html)->toContain('send(\'erase-user\', { userId: user.id, confirmed: true })')
            ->and($html)->toMatch('~"optionsUrl":"https:[^"]+users-and-erasure#data-erasure-options"~')
            ->and($html)->toContain('"options":"Data erasure options"')
            // The old wording is gone.
            ->and($html)->not->toContain('Edit {name}')
            ->and($html)->not->toContain('Nothing else stored matches')
            ->and($html)->not->toContain('If you can\\u2019t delete the user')
            ->and($html)->not->toContain('Residual')
            ->and($html)->not->toContain('residual data')
            // The preview writes each error's last seen time relative, with the exact time beside it when there is one.
            ->and($html)->toContain('"lastSeen":"last seen {date} ({exact})"')
            ->and($html)->toContain('"lastSeenAlone":"last seen {date}"')
            ->and($html)->toContain('error.lastSeenExact === null ? text.lastSeenAlone')
            ->and($attributes)->toBe([
                'aria-describedby' => 'hc-erase-address-instructions',
                'aria-labelledby' => 'hc-erase-address-label',
                'autocapitalize' => 'none',
                'autocomplete' => 'off',
                'autocorrect' => 'off',
                'class' => 'text fullwidth',
                'data-1p-ignore' => '',
                'data-bwignore' => '',
                'data-lpignore' => 'true',
                'dir' => 'ltr',
                'id' => 'hc-erase-address',
                'inputmode' => 'email',
                'name' => 'hc-erase-address',
                'spellcheck' => 'false',
                'type' => 'text',
            ]);
    });

    it('shows a notice instead of the form to a non-admin who may manage errors', function() {
        $user = eraseEmailTestUser('manager-' . StringHelper::randomString(6) . '@example.com');
        $this->grants[$user->id] = ['accessCp', 'accessPlugin-hiccup', ErrorsController::PERMISSION_VIEW, ErrorsController::PERMISSION_MANAGE];
        Craft::$app->getUser()->setIdentity($user);
        $view = Craft::$app->getView();
        $mode = $view->getTemplateMode();
        $view->setTemplateMode($view::TEMPLATE_MODE_CP);

        try {
            $html = ErasePersonalData::contentHtml();
        } finally {
            $view->setTemplateMode($mode);
            Craft::$app->getUser()->setIdentity(null);
        }

        expect($html)->toContain('This utility is for admins who also have the “Resolve, snooze and delete errors” permission.')
            ->and($html)->toContain('data-hc-erase-denied')
            ->and($html)->not->toContain('data-hc-erase-find')
            ->and($html)->not->toContain('hc-erase-address');
    });

    it('gives no exact last seen time in the preview when the stored time does not parse, so the line never repeats it', function() {
        $this->actingAs(UserFactory::factory()->admin(true)->create());
        $plugin = Hiccup::getInstance();
        $original = $plugin->get('retention');
        $plugin->set('retention', new class() extends Retention {
            public function findByEmail(string $email): array
            {
                return ['occurrences' => 1, 'users' => 0, 'liveUsers' => [], 'errors' => [[
                    'id' => 9, 'class' => 'App\PreviewException', 'lastSeen' => 'not a date', 'occurrences' => 1,
                    'message' => false, 'url' => false, 'details' => false, 'userUrls' => 0, 'tags' => 0,
                ]]];
            }
        });

        try {
            $preview = $this->postJson('actions/hiccup/erase/find', ['email' => 'bob@example.com'])->assertOk()->json();
        } finally {
            $plugin->set('retention', $original);
        }

        expect($preview['errors'][0]['lastSeen'])->toBe('not a date')
            ->and($preview['errors'][0]['lastSeenExact'])->toBeNull();
    });

    it('returns a preview, with the relative and the exact last seen time, and erases for an admin', function() {
        $this->actingAs(UserFactory::factory()->admin(true)->create());
        // A fixed date in an earlier year, so the relative label is the date alone whenever the test runs.
        $lastSeen = CarbonImmutable::create(2024, 3, 7, 10, 15, 0, 'UTC');
        $id = eraseEmailTestError(['lastSeen' => Db::prepareDateForDb($lastSeen)]);
        eraseEmailTestOccurrence($id, ['message' => 'bob@example.com']);

        $preview = $this->postJson('actions/hiccup/erase/find', ['email' => 'bob@example.com'])
            ->assertOk()
            ->assertJson(['success' => true, 'occurrences' => 1])
            ->json();

        expect($preview['errors'][0]['id'])->toBe($id)
            ->and($preview['errors'][0]['lastSeen'])->toBe(TimeLabel::relative($lastSeen))
            ->and($preview['errors'][0]['lastSeenExact'])->toBe(TimeLabel::exact($lastSeen))
            ->and(eraseEmailTestOccurrenceIds($id))->toHaveCount(1);

        $this->postJson('actions/hiccup/erase/erase', ['email' => 'bob@example.com'])
            ->assertOk()
            ->assertJson(['success' => true, 'occurrences' => 1, 'errorsTouched' => 1]);

        expect(eraseEmailTestOccurrenceIds($id))->toBe([]);
    });

    it('names a user who still exists with the address in the preview, with their edit page, and leaves their rows on erase', function() {
        $this->actingAs(UserFactory::factory()->admin(true)->create());
        [$bob, , $id, $occurrences] = eraseEmailTestBobAndAnn();

        $preview = $this->postJson('actions/hiccup/erase/find', ['email' => 'bob@example.com'])
            ->assertOk()
            ->assertJson(['success' => true, 'occurrences' => 1, 'users' => 0])
            ->json();

        expect($preview['liveUsers'])->toBe([[
            'id' => (int)$bob->id,
            // With no full name Craft names him by his address, which is never shown.
            'name' => 'User #' . $bob->id,
            'cpEditUrl' => $bob->getCpEditUrl(),
            'errors' => 1,
            'occurrences' => 2,
        ]]);

        $this->postJson('actions/hiccup/erase/erase', ['email' => 'bob@example.com'])
            ->assertOk()
            ->assertJson(['success' => true, 'occurrences' => 1, 'errorsTouched' => 1]);

        expect(eraseEmailTestOccurrenceIds($id))->toEqualCanonicalizing([$occurrences['bobsOwn'], $occurrences['bobsWithAddress'], $occurrences['annOwn']])
            ->and(eraseEmailTestUserIds($id))->toContain((int)$bob->id);
    });

    it('refuses an invalid address with a JSON error', function() {
        $this->actingAs(UserFactory::factory()->admin(true)->create());

        $this->postJson('actions/hiccup/erase/find', ['email' => 'not-an-address'])
            ->assertStatus(400)
            ->assertJson(['success' => false]);
    });

    it('refuses a non-admin, even one who may manage errors', function(string $action) {
        [$bob, , $id] = eraseEmailTestBobAndAnn();
        $user = eraseEmailTestUser('manager-' . StringHelper::randomString(6) . '@example.com');
        $this->grants[$user->id] = ['accessCp', 'accessPlugin-hiccup', 'utility:' . ErasePersonalData::id(), ErrorsController::PERMISSION_VIEW, ErrorsController::PERMISSION_MANAGE];
        $this->actingAs($user);

        expect(fn() => $this->postJson('actions/hiccup/erase/' . $action, ['email' => 'bob@example.com', 'userId' => $bob->id, 'confirmed' => true]))
            ->toThrow(ForbiddenHttpException::class)
            ->and(eraseEmailTestOccurrenceIds($id))->toHaveCount(4)
            ->and(eraseEmailTestUserIds($id))->toContain((int)$bob->id)
            ->and((int)eraseEmailTestErrorRow($id)['userCount'])->toBe(2);
    })->with(['find', 'erase', 'erase-user', 'clean-up']);

    it('refuses a GET request', function() {
        $this->actingAs(UserFactory::factory()->admin(true)->create());

        expect(fn() => $this->get('actions/hiccup/erase/erase?email=bob%40example.com'))
            ->toThrow(MethodNotAllowedHttpException::class);
    });

    it('sums up what erasing would change by kind, with the address masked', function() {
        $this->actingAs(UserFactory::factory()->admin(true)->create());
        [$bob, $ann, $id] = eraseEmailTestBobAndAnn();
        eraseEmailTestTrash($bob);
        $other = eraseEmailTestError(['message' => 'Bounce from bob@example.com', 'url' => 'https://site.test/u?email=bob%40example.com']);
        Db::insert(ErrorTagRecord::tableName(), ['errorId' => $other, 'tagKey' => 'customer', 'tagValue' => 'bob@example.com', 'count' => 1]);
        $now = Db::prepareDateForDb(CarbonImmutable::now('UTC'));
        Db::insert(ErrorUserRecord::tableName(), ['errorId' => $other, 'userId' => $ann->id, 'count' => 1, 'firstSeen' => $now, 'lastSeen' => $now, 'lastReferrer' => 'https://mail.test/?to=bob@example.com', 'lastMethod' => 'GET']);

        $preview = $this->postJson('actions/hiccup/erase/find', ['email' => ' Bob@Example.com '])->assertOk()->json();

        // Bob's own two occurrences and Ann's form post for him; his row is the trashed account's.
        expect($preview['address'])->toBe('b•••@example.com')
            ->and($preview['summary'])->toBe([
                'errors' => 2,
                'occurrences' => 3,
                'messages' => 1,
                'urls' => 2,
                'details' => 0,
                'records' => 2,
                'tags' => 1,
                'users' => 1,
            ])
            ->and($id)->not->toBe($other);
    });
});

/**
 * Swaps in a mutex where one lock is held by another process, and returns the mutex it replaced.
 *
 * @param string $held The name held elsewhere.
 * @return yii\mutex\Mutex
 */
function eraseEmailTestHeldMutex(string $held): yii\mutex\Mutex
{
    $original = Craft::$app->getMutex();

    Craft::$app->set('mutex', new class($held) extends yii\mutex\Mutex {
        /**
         * @param string $held The name held elsewhere.
         */
        public function __construct(private string $held)
        {
            parent::__construct(['autoRelease' => false]);
        }

        /**
         * @inheritdoc
         */
        protected function acquireLock($name, $timeout = 0): bool
        {
            return $name !== $this->held;
        }

        /**
         * @inheritdoc
         */
        protected function releaseLock($name): bool
        {
            return true;
        }
    });

    return $original;
}

describe('Erasing a user who still exists from the utility', function() {
    beforeEach(function() {
        $this->actingAs(UserFactory::factory()->admin(true)->create());
        [$this->bob, $this->ann, $this->error, $this->occurrences] = eraseEmailTestBobAndAnn();
        $this->bob->fullName = 'Bob Byrne';
        expect(Craft::$app->getElements()->saveElement($this->bob))->toBeTrue();
        $this->second = eraseEmailTestError(['userCount' => 1]);
        $now = Db::prepareDateForDb(CarbonImmutable::now('UTC'));
        Db::insert(ErrorUserRecord::tableName(), ['errorId' => $this->second, 'userId' => $this->bob->id, 'count' => 1, 'firstSeen' => $now, 'lastSeen' => $now, 'lastMethod' => 'GET']);
    });

    it('erases their Hiccup data, keeps the account and lowers each error\'s user count by one', function() {
        $response = $this->postJson('actions/hiccup/erase/erase-user', ['email' => 'bob@example.com', 'userId' => $this->bob->id, 'confirmed' => true])
            ->assertOk()
            ->assertJson(['success' => true, 'users' => 2, 'occurrences' => 2, 'nothingLeft' => false])
            ->json();

        $account = User::find()->id($this->bob->id)->status(null)->one();

        expect($response['message'])->toBe('Erased Bob Byrne’s Hiccup data: removed their association with 2 issues and erased 2 retained occurrence records. Their Craft account was not changed.')
            ->and($response['outcome'])->toBe('completed')
            ->and($account)->toBeInstanceOf(User::class)
            ->and($account->email)->toBe('bob@example.com')
            ->and($account->dateDeleted)->toBeNull()
            ->and(eraseEmailTestUserIds($this->error))->toBe([(int)$this->ann->id])
            ->and(eraseEmailTestUserIds($this->second))->toBe([])
            ->and(eraseEmailTestOccurrenceIds($this->error))->toEqualCanonicalizing([$this->occurrences['annForBob'], $this->occurrences['annOwn']])
            ->and((int)eraseEmailTestErrorRow($this->error)['userCount'])->toBe(1)
            ->and((int)eraseEmailTestErrorRow($this->second)['userCount'])->toBe(0)
            ->and((int)eraseEmailTestErrorRow($this->error)['count'])->toBe(9);

        // The search no longer names them, since Hiccup holds nothing for them.
        expect(eraseEmailTestRetention()->findByEmail('bob@example.com')['liveUsers'])->toBe([]);
    });

    it('does nothing without the confirmation', function(array $body) {
        $this->postJson('actions/hiccup/erase/erase-user', ['email' => 'bob@example.com', 'userId' => $this->bob->id, ...$body])
            ->assertStatus(400)
            ->assertJson(['success' => false, 'error' => 'Confirm the erase first. Nothing was changed.']);

        expect(eraseEmailTestUserIds($this->error))->toContain((int)$this->bob->id)
            ->and(eraseEmailTestOccurrenceIds($this->error))->toHaveCount(4)
            ->and((int)eraseEmailTestErrorRow($this->error)['userCount'])->toBe(2);
    })->with([
        'missing' => [[]],
        'false' => [['confirmed' => false]],
        'empty' => [['confirmed' => '']],
    ]);

    it('changes nothing when the user no longer exists with that address', function(string $case) {
        $userId = $this->bob->id;
        $email = 'bob@example.com';

        match ($case) {
            'trashed since the search' => eraseEmailTestTrash($this->bob),
            'another user' => $userId = $this->ann->id,
            'another address' => $email = 'someone-else@example.com',
        };

        $this->postJson('actions/hiccup/erase/erase-user', ['email' => $email, 'userId' => $userId, 'confirmed' => true])
            ->assertStatus(400)
            ->assertJson(['success' => false, 'stale' => true, 'error' => 'No user who still exists has that address any more, so nothing was erased. Search again.']);

        expect(eraseEmailTestUserIds($this->error))->toEqualCanonicalizing([(int)$this->bob->id, (int)$this->ann->id])
            ->and((int)eraseEmailTestErrorRow($this->error)['userCount'])->toBe(2);
    })->with(['trashed since the search', 'another user', 'another address']);

    it('keeps the per-user lock: while another erase of the user runs it fails and changes nothing', function() {
        $mutex = eraseEmailTestHeldMutex(Retention::ERASE_USER_LOCK . $this->bob->id);

        try {
            $this->postJson('actions/hiccup/erase/erase-user', ['email' => 'bob@example.com', 'userId' => $this->bob->id, 'confirmed' => true])
                ->assertStatus(400)
                ->assertJson(['success' => false, 'outcome' => 'failed', 'error' => 'Could not erase Bob Byrne’s Hiccup data. Nothing was changed. Check the logs.']);
        } finally {
            Craft::$app->set('mutex', $mutex);
        }

        expect(eraseEmailTestUserIds($this->second))->toBe([(int)$this->bob->id])
            ->and((int)eraseEmailTestErrorRow($this->second)['userCount'])->toBe(1);
    });

    it('says when nothing was left to erase, and lowers no count twice', function() {
        $body = ['email' => 'bob@example.com', 'userId' => $this->bob->id, 'confirmed' => true];
        $this->postJson('actions/hiccup/erase/erase-user', $body)->assertOk();

        $this->postJson('actions/hiccup/erase/erase-user', $body)
            ->assertOk()
            ->assertJson(['success' => true, 'nothingLeft' => true, 'users' => 0, 'occurrences' => 0, 'message' => 'Nothing was left to erase for Bob Byrne. Their Hiccup data was removed since you searched.']);

        expect((int)eraseEmailTestErrorRow($this->error)['userCount'])->toBe(1)
            ->and((int)eraseEmailTestErrorRow($this->second)['userCount'])->toBe(0);
    });

    it('records one erasure log entry naming the admin by id, not the erased user, and adds nothing to the errors\' activity', function() {
        $admin = Craft::$app->getUser()->getIdentity();
        $before = (int)(new Query())->from(ActivityRecord::tableName())->count();

        $this->postJson('actions/hiccup/erase/erase-user', ['email' => 'bob@example.com', 'userId' => $this->bob->id, 'confirmed' => true])->assertOk();

        $entries = (new Query())->from(ErasureLog::TABLE)->all();

        expect((int)(new Query())->from(ActivityRecord::tableName())->count())->toBe($before)
            ->and($entries)->toHaveCount(1)
            ->and($entries[0]['operation'])->toBe(ErasureLog::OPERATION_USER)
            ->and($entries[0]['initiatedBy'])->toBe(ErasureLog::INITIATED_ADMIN)
            ->and((int)$entries[0]['userId'])->toBe((int)$admin->id)
            ->and(array_map('intval', [$entries[0]['users'], $entries[0]['links'], $entries[0]['occurrences'], $entries[0]['errors']]))->toBe([1, 2, 2, 2])
            ->and(Json::encode($entries))->not->toContain('bob@example.com')
            ->and(Json::encode($entries))->not->toContain('Bob Byrne');
    });

    it('records no second entry when nothing was left to erase', function() {
        $body = ['email' => 'bob@example.com', 'userId' => $this->bob->id, 'confirmed' => true];
        $this->postJson('actions/hiccup/erase/erase-user', $body)->assertOk();

        $this->postJson('actions/hiccup/erase/erase-user', $body)->assertOk()->assertJson(['nothingLeft' => true]);

        expect((new Query())->from(ErasureLog::TABLE)->select(['outcome'])->column())->toBe([ErasureLog::OUTCOME_COMPLETED]);
    });

    it('records a failed erase as Failed, with the lock as its reason, and nothing as completed', function() {
        $mutex = eraseEmailTestHeldMutex(Retention::ERASE_USER_LOCK . $this->bob->id);

        try {
            $this->postJson('actions/hiccup/erase/erase-user', ['email' => 'bob@example.com', 'userId' => $this->bob->id, 'confirmed' => true])->assertStatus(400);
        } finally {
            Craft::$app->set('mutex', $mutex);
        }

        expect((new Query())->from(ErasureLog::TABLE)->select(['outcome', 'reason'])->all())->toBe([['outcome' => ErasureLog::OUTCOME_FAILED, 'reason' => ErasureLog::REASON_LOCKED]]);
    });

    it('says in each confirmation whether Craft accounts change, and that the erase is logged', function() {
        $html = $this->get('admin/utilities/' . ErasePersonalData::id())->assertOk()->content;

        expect($html)->toContain('"preserveAccounts":"Preserve the underlying Craft user accounts, including any in the trash."')
            ->and($html)->toContain('points(lines.concat([text.preserveAccounts, text.preserveUnrelated]))')
            ->and($html)->toContain('"userActivity":"Each issue\\u2019s count of affected users goes down by one. The erase is noted under Recent erasures, which records you, not them."')
            ->and($html)->not->toContain('Personal data erased on request')
            ->and($html)->toContain('text.preserveAccount,')
            ->and($html)->toContain('make(\'p\', null, text.userActivity + \' \' + text.userAgain)');
    });

    it('answers each erase with its outcome and a message of its own for success and failure', function() {
        $erased = $this->postJson('actions/hiccup/erase/erase', ['email' => 'bob@example.com'])->assertOk()->json();
        $plugin = Hiccup::getInstance();
        $original = $plugin->get('retention');
        $plugin->set('retention', new class() extends Retention {
            public function eraseByEmail(string $email, string $initiatedBy = ErasureLog::INITIATED_ADMIN): array
            {
                throw new RuntimeException('Erase failed');
            }
        });

        try {
            $failed = $this->postJson('actions/hiccup/erase/erase', ['email' => 'bob@example.com'])->assertStatus(400)->json();
        } finally {
            $plugin->set('retention', $original);
        }

        expect($erased['outcome'])->toBe('completed')
            ->and($erased['message'])->toBe('Erased the matching data from 1 issue, including 1 retained occurrence record.')
            ->and($failed['outcome'])->toBe('failed')
            ->and($failed['error'])->toBe('Could not erase the matching data. Nothing was changed. Check the logs.');
    });

    it('names the user by full name, and by id when Craft would name them by an address', function() {
        $named = $this->postJson('actions/hiccup/erase/find', ['email' => 'bob@example.com'])->assertOk()->json();

        $this->bob->fullName = null;
        $this->bob->firstName = null;
        $this->bob->lastName = null;
        $this->bob->username = 'bob@example.com';
        expect(Craft::$app->getElements()->saveElement($this->bob))->toBeTrue();

        $unnamed = $this->postJson('actions/hiccup/erase/find', ['email' => 'bob@example.com'])->assertOk()->json();

        expect($named['liveUsers'][0]['name'])->toBe('Bob Byrne')
            ->and($unnamed['liveUsers'][0]['name'])->toBe('User #' . $this->bob->id);
    });
});
