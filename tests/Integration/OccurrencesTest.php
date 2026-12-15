<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

use Carbon\CarbonImmutable;
use craft\db\Query;
use craft\elements\User;
use craft\enums\CmsEdition;
use craft\helpers\Db;
use craft\helpers\Json;
use craft\services\UserPermissions;
use johnhenry\hiccup\console\controllers\UsersController;
use johnhenry\hiccup\controllers\ErrorsController;
use johnhenry\hiccup\Hiccup;
use johnhenry\hiccup\jobs\PurgeErrors;
use johnhenry\hiccup\models\SettingsModel;
use johnhenry\hiccup\records\ErrorRecord;
use johnhenry\hiccup\records\OccurrenceRecord;
use johnhenry\hiccup\services\Retention;
use johnhenry\hiccupcore\Source;
use johnhenry\hiccupcore\UserContext;
use yii\caching\ArrayCache;
use yii\console\ExitCode;
use yii\web\NotFoundHttpException;

// Each exception below is constructed on its own line, because the fingerprint
// is the class, file and line: two tests sharing a line would share an error.

beforeEach(function() {
    $cache = Craft::$app->getCache();
    expect($cache)->toBeInstanceOf(ArrayCache::class);
    $cache->flush();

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

// The error, occurrence, user and HTML helpers are in tests/helpers/occurrences.php.

describe('The occurrences table', function() {
    it('exists with the documented columns', function() {
        $columns = Craft::$app->getDb()->getTableSchema(OccurrenceRecord::tableName(), true)->columnNames;

        expect($columns)->toContain('id', 'errorId', 'occurredAt', 'source', 'message', 'url', 'statusCode', 'userId', 'frames', 'context', 'request', 'tags');
    });

    it('goes with its error', function() {
        $id = occurrencesTestError();
        occurrencesTestOccurrence($id, 1);

        Hiccup::getInstance()->getInbox()->delete($id);

        expect(occurrencesTestRows($id))->toBe([]);
    });
});

describe('Recording occurrences', function() {
    it('stores one row per captured occurrence, with its own message, URL, user, frames, environment and tags', function() {
        $recorder = Hiccup::getInstance()->getRecorder();
        $user = occurrencesTestUser();
        $make = fn(string $message) => new RuntimeException($message);

        $first = $recorder->capture($make('First'), Source::WEB, 'https://example.test/a?page=1', 500);
        $second = $recorder->capture($make('Second'), Source::WEB, 'https://example.test/b', 500, new UserContext((int)$user->id));

        expect($first)->toBe($second);

        $rows = occurrencesTestRows($first);
        $error = (new Query())->from(ErrorRecord::tableName())->where(['id' => $first])->one();

        expect($rows)->toHaveCount(2)
            ->and($rows[0]['message'])->toBe('Second')
            ->and($rows[0]['url'])->toBe('https://example.test/b')
            ->and((int)$rows[0]['userId'])->toBe((int)$user->id)
            ->and((int)$rows[0]['statusCode'])->toBe(500)
            ->and($rows[0]['source'])->toBe('web')
            ->and($rows[1]['message'])->toBe('First')
            ->and($rows[1]['userId'])->toBeNull()
            ->and($rows[1]['url'])->toBe('https://example.test/a?page=1')
            ->and(Json::decode($rows[0]['frames']))->toBe(Json::decode($error['lastFrames']))
            ->and(Json::decode($rows[0]['context']))->toBe(Json::decode($error['lastContext']))
            ->and(Json::decode($rows[1]['tags'])['path'])->toBe(['/a'])
            ->and(Json::decode($rows[0]['tags'])['path'])->toBe(['/b']);
    });

    it('keeps only the newest occurrencesPerError rows for an error', function() {
        Hiccup::getInstance()->getSettings()->occurrencesPerError = 3;
        $recorder = Hiccup::getInstance()->getRecorder();
        $id = null;

        foreach (range(1, 5) as $i) {
            $id = $recorder->capture(new RuntimeException("Capped $i"), Source::WEB, 'https://example.test/capped', 500);
        }

        $rows = occurrencesTestRows($id);

        expect(array_column($rows, 'message'))->toBe(['Capped 5', 'Capped 4', 'Capped 3'])
            ->and((int)(new Query())->select(['count'])->from(ErrorRecord::tableName())->where(['id' => $id])->scalar())->toBe(5);
    });

    it('leaves the occurrences of other errors alone when it trims', function() {
        Hiccup::getInstance()->getSettings()->occurrencesPerError = 1;
        $other = occurrencesTestError();
        occurrencesTestOccurrence($other, 5);
        occurrencesTestOccurrence($other, 4);

        $recorder = Hiccup::getInstance()->getRecorder();
        foreach (['Trim one', 'Trim two'] as $message) {
            $recorder->capture(new RuntimeException($message), Source::WEB, 'https://example.test/x', 500);
        }

        expect(occurrencesTestRows($other))->toHaveCount(2);
    });

    it('stores no request for console, queue and log occurrences', function() {
        $recorder = Hiccup::getInstance()->getRecorder();

        $console = $recorder->capture(new RuntimeException('From the console'), Source::CONSOLE);
        $queue = $recorder->capture(new RuntimeException('From the queue'), Source::QUEUE);
        $log = $recorder->captureLog('occurrences-test', 'Logged here');

        foreach ([$console => 'console', $queue => 'queue', $log => 'log'] as $id => $source) {
            $rows = occurrencesTestRows($id);

            expect($rows)->toHaveCount(1)
                ->and($rows[0]['source'])->toBe($source)
                ->and($rows[0]['request'])->toBeNull();
        }
    });

    it('stores the throw site as the leading frame, as on the error row', function() {
        $id = occurrencesTestError();
        $occurrence = occurrencesTestOccurrence($id, 1, [
            'frames' => Json::encode([
                ['file' => 'modules/Thrower.php', 'line' => 9, 'class' => null, 'function' => '', 'thrown' => true],
                ['file' => 'templates/caller.twig', 'line' => 3, 'class' => null, 'function' => 'render'],
            ]),
        ]);

        $frames = Hiccup::getInstance()->getInbox()->getOccurrence($id, $occurrence, false)['frames'];

        expect($frames[0]['file'])->toBe('modules/Thrower.php')
            ->and($frames[0]['headline'])->toBeTrue()
            ->and($frames[1]['file'])->toBe('templates/caller.twig')
            ->and($frames)->toHaveCount(2);
    });
});

describe('Reading occurrences', function() {
    beforeEach(function() {
        $this->member = occurrencesTestUser();
        $this->errorId = occurrencesTestError();
        $this->ids = [
            'oldest' => occurrencesTestOccurrence($this->errorId, 30, ['url' => 'https://example.test/shop?x=1']),
            'signedIn' => occurrencesTestOccurrence($this->errorId, 20, ['userId' => $this->member->id, 'url' => 'https://example.test/library']),
            'newest' => occurrencesTestOccurrence($this->errorId, 10, ['url' => 'https://example.test/library']),
        ];
    });

    it('lists them newest first', function() {
        $list = Hiccup::getInstance()->getInbox()->getOccurrences($this->errorId, []);

        expect(array_column($list, 'id'))->toBe([$this->ids['newest'], $this->ids['signedIn'], $this->ids['oldest']])
            ->and($list[0]['occurredAt'])->toBeInstanceOf(CarbonImmutable::class);
    });

    it('filters to signed-in users, anonymous visitors and one page', function() {
        $inbox = Hiccup::getInstance()->getInbox();

        expect(array_column($inbox->getOccurrences($this->errorId, ['who' => 'signed-in']), 'id'))->toBe([$this->ids['signedIn']])
            ->and(array_column($inbox->getOccurrences($this->errorId, ['who' => 'anonymous']), 'id'))->toBe([$this->ids['newest'], $this->ids['oldest']])
            ->and(array_column($inbox->getOccurrences($this->errorId, ['path' => '/shop']), 'id'))->toBe([$this->ids['oldest']])
            ->and(array_column($inbox->getOccurrences($this->errorId, ['who' => 'anonymous', 'path' => '/library']), 'id'))->toBe([$this->ids['newest']]);
    });

    it('returns null for an occurrence of another error', function() {
        $other = occurrencesTestError();
        $foreign = occurrencesTestOccurrence($other, 1);

        expect(Hiccup::getInstance()->getInbox()->getOccurrence($this->errorId, $foreign, true))->toBeNull();
    });
});

describe('The error page', function() {
    beforeEach(function() {
        $this->member = occurrencesTestUser();
        $this->errorId = occurrencesTestError();
        $this->ids = [
            'oldest' => occurrencesTestOccurrence($this->errorId, 30, ['url' => 'https://example.test/shop', 'message' => 'Oldest message']),
            'signedIn' => occurrencesTestOccurrence($this->errorId, 20, [
                'userId' => $this->member->id,
                'url' => 'https://example.test/library',
                'context' => Json::encode(['craftVersion' => '5.9.99', 'phpVersion' => '8.4.1', 'requestType' => 'site', 'plugins' => []]),
            ]),
            'newest' => occurrencesTestOccurrence($this->errorId, 10, ['url' => 'https://example.test/library']),
        ];
        $this->url = 'admin/hiccup/errors/' . $this->errorId;
    });

    it('opens on the newest occurrence, with no Newer step', function() {
        $this->actingAs(occurrencesTestViewer());

        $html = $this->get($this->url)->assertOk()->content;

        expect(occurrencesTestXpath($html, '//*[@data-hc-occurrence-count]'))->toBe(['Occurrence 1 of 3'])
            ->and(occurrencesTestXpath($html, '//*[@data-hc-occurrence-nav="newer"]'))->toBe([])
            ->and(occurrencesTestAttr($html, '//*[@data-hc-occurrence-nav="older"]', 'href')[0])->toContain('occurrence=' . $this->ids['signedIn'])
            ->and(occurrencesTestAttr($html, '//*[@data-hc-occurrence-nav="older"]', 'aria-disabled'))->toBe([null])
            ->and($html)->toContain('templates/occurrence-10.twig')
            ->and($html)->not->toContain('templates/latest.twig');
    });

    it('steps to an occurrence and shows its own trace and environment', function() {
        $this->actingAs(occurrencesTestViewer());

        $html = $this->get($this->url . '?occurrence=' . $this->ids['signedIn'])->assertOk()->content;
        expect(occurrencesTestXpath($html, '//*[@data-hc-occurrence-count]'))->toBe(['Occurrence 2 of 3'])
            ->and(occurrencesTestAttr($html, '//*[@data-hc-occurrence-nav="newer"]', 'href')[0])->toContain('occurrence=' . $this->ids['newest'])
            ->and(occurrencesTestAttr($html, '//*[@data-hc-occurrence-nav="older"]', 'href')[0])->toContain('occurrence=' . $this->ids['oldest'])
            ->and($html)->toContain('templates/occurrence-20.twig')
            ->and($html)->toContain('5.9.99')
            ->and($html)->toContain('8.4.1');
    });

    it('has no Older step on the oldest occurrence and shows its message', function() {
        $this->actingAs(occurrencesTestViewer());

        $html = $this->get($this->url . '?occurrence=' . $this->ids['oldest'])->assertOk()->content;

        expect(occurrencesTestXpath($html, '//*[@data-hc-occurrence-count]'))->toBe(['Occurrence 3 of 3'])
            ->and(occurrencesTestXpath($html, '//*[@data-hc-occurrence-nav="older"]'))->toBe([])
            ->and(occurrencesTestAttr($html, '//*[@data-hc-occurrence-nav="newer"]', 'href')[0])->toContain('occurrence=' . $this->ids['signedIn'])
            ->and($html)->toContain('Oldest message');
    });

    it('pages within a filter and keeps the filter in the links', function() {
        $this->actingAs(occurrencesTestViewer());

        $html = $this->get($this->url . '?occurrences=anonymous')->assertOk()->content;

        expect(occurrencesTestXpath($html, '//*[@data-hc-occurrence-count]'))->toBe(['Occurrence 1 of 2'])
            ->and(occurrencesTestXpath($html, '//*[@data-hc-occurrence-scope]'))->toBe(['Showing 2 of 3 occurrences, from anonymous web visitors'])
            ->and(occurrencesTestAttr($html, '//*[@data-hc-occurrence-nav="older"]', 'href')[0])->toContain('occurrence=' . $this->ids['oldest'])
            ->and(occurrencesTestAttr($html, '//*[@data-hc-occurrence-nav="older"]', 'href')[0])->toContain('occurrences=anonymous')
            ->and(occurrencesTestAttr($html, '//select[@name="occurrences"]/option[@selected]', 'value'))->toBe(['anonymous']);
    });

    it('offers all visitors, signed in, nobody signed in, people and bots in the Show menu and its select, with pages filtered by link', function() {
        $this->actingAs(occurrencesTestViewer());

        $html = $this->get($this->url)->assertOk()->content;
        $byPage = $this->get($this->url . '?occurrences=' . rawurlencode('tag:path=/library'))->assertOk()->content;

        expect(occurrencesTestAttr($html, '//a[@data-hc-occurrence-show]', 'data-hc-occurrence-show'))
            ->toBe(['all', 'signed-in', 'anonymous', 'people', 'bots'])
            ->and(occurrencesTestAttr($html, '//select[@name="occurrences"]/option', 'value'))
            ->toBe(['all', 'signed-in', 'anonymous', 'people', 'bots'])
            ->and(occurrencesTestXpath($html, '//select[@name="occurrences"]/option'))
            ->toBe(['All visitors', 'Signed in', 'Anonymous', 'People', 'Bots'])
            ->and(occurrencesTestXpath($byPage, '//*[@data-hc-occurrence-count]'))
            ->toBe(['Occurrence 1 of 2'])
            ->and(occurrencesTestXpath($byPage, '//*[@data-hc-occurrence-chip]'))
            ->toBe(['On /library']);
    });

    it('filters by page', function() {
        $this->actingAs(occurrencesTestViewer());

        $html = $this->get($this->url . '?occurrences=' . rawurlencode('path:/shop'))->assertOk()->content;

        expect(occurrencesTestXpath($html, '//*[@data-hc-occurrence-count]'))->toBe(['Occurrence 1 of 1'])
            ->and($html)->toContain('templates/occurrence-30.twig');
    });

    it('says so when nothing matches the filter', function() {
        $other = occurrencesTestError();
        occurrencesTestOccurrence($other, 5);
        $this->actingAs(occurrencesTestViewer());

        $html = $this->get('admin/hiccup/errors/' . $other . '?occurrences=signed-in')->assertOk()->content;

        expect($html)->toContain('No occurrences match this filter.')
            ->and(occurrencesTestXpath($html, '//*[@data-hc-occurrence-count]'))->toBe([]);
    });

    it('returns a 404 for an occurrence of another error', function() {
        $other = occurrencesTestError();
        $foreign = occurrencesTestOccurrence($other, 1);
        $this->actingAs(occurrencesTestViewer());

        // craft-pest rethrows the HTTP exception instead of rendering the error page.
        expect(fn() => $this->get($this->url . '?occurrence=' . $foreign))->toThrow(NotFoundHttpException::class)
            ->and(fn() => $this->get($this->url . '?occurrence=abc'))->toThrow(NotFoundHttpException::class);
    });

    it('shows the user of an occurrence only with the view-users permission', function() {
        $this->actingAs(occurrencesTestViewer([ErrorsController::PERMISSION_VIEW_USERS]));
        $with = $this->get($this->url . '?occurrence=' . $this->ids['signedIn'])->assertOk()->content;

        $this->actingAs(occurrencesTestViewer());
        $without = $this->get($this->url . '?occurrence=' . $this->ids['signedIn'])->assertOk()->content;

        expect(occurrencesTestXpath($with, '//*[@data-hc-occurrence-user]')[0] ?? '')->toContain($this->member->username)
            ->and(occurrencesTestXpath($without, '//*[@data-hc-occurrence-user]'))->toBe(['Signed-in user'])
            ->and($without)->not->toContain($this->member->email);
    });

    it('still renders an error that has no stored occurrences', function() {
        $id = occurrencesTestError();
        $this->actingAs(occurrencesTestViewer());

        $html = $this->get('admin/hiccup/errors/' . $id)->assertOk()->content;

        expect($html)->toContain('templates/latest.twig')
            ->and(occurrencesTestXpath($html, '//*[@data-hc-occurrence-count]'))->toBe([]);
    });
});

describe('Erasure and retention', function() {
    it('deletes the occurrences of a user who is erased', function() {
        $user = occurrencesTestUser();
        $id = occurrencesTestError();
        occurrencesTestOccurrence($id, 3, ['userId' => $user->id]);
        $anonymous = occurrencesTestOccurrence($id, 2);

        Hiccup::getInstance()->getRetention()->eraseUser((int)$user->id);

        expect(array_map('intval', array_column(occurrencesTestRows($id), 'id')))->toBe([$anonymous]);
    });

    it('deletes the occurrences of a hard-deleted user, whose id the foreign key has already cleared', function() {
        $user = occurrencesTestUser();
        $id = occurrencesTestError();
        occurrencesTestOccurrence($id, 3, ['userId' => $user->id]);
        $anonymous = occurrencesTestOccurrence($id, 2);

        Craft::$app->getElements()->deleteElement($user, true);

        expect(array_map('intval', array_column(occurrencesTestRows($id), 'id')))->toBe([$anonymous]);
    });

    it('keeps what it remembered when a hard-delete erase fails, so the console command can finish it for the missing user', function() {
        $user = occurrencesTestUser();
        $userId = (int)$user->id;
        $id = occurrencesTestError();
        occurrencesTestOccurrence($id, 3, ['userId' => $userId]);
        occurrencesTestOccurrence($id, 4, ['userId' => $userId]);
        $anonymous = occurrencesTestOccurrence($id, 2);

        // The erase runs on the real service, with every table it writes missing,
        // so it fails inside its own transaction.
        $plugin = Hiccup::getInstance();
        $original = $plugin->get('retention');
        $plugin->set('retention', new class() extends Retention {
            public function eraseUser(int $userId): array
            {
                $db = Craft::$app->getDb();
                $prefix = $db->tablePrefix;
                $db->tablePrefix = 'missing_';

                try {
                    return parent::eraseUser($userId);
                } finally {
                    $db->tablePrefix = $prefix;
                }
            }
        });

        try {
            Craft::$app->getElements()->deleteElement($user, true);
        } finally {
            $plugin->set('retention', $original);
        }

        expect(User::find()->id($userId)->status(null)->trashed(null)->exists())->toBeFalse()
            ->and(count(occurrencesTestRows($id)))->toBe(3);

        $controller = new class('users', Craft::$app) extends UsersController {
            public string $captured = '';

            public function stdout($string): int
            {
                $this->captured .= $string;

                return strlen($string);
            }
        };
        $controller->interactive = false;
        $controller->user = (string)$userId;

        expect($controller->actionErase())->toBe(ExitCode::OK)
            ->and($controller->captured)->toBe("User $userId not found; erased the rows still stored for that id.\nDeleted 0 affected-user rows and 2 occurrences.\n")
            ->and(array_map('intval', array_column(occurrencesTestRows($id), 'id')))->toBe([$anonymous]);

        // Once an erase has succeeded, nothing is remembered for the id any more.
        expect($original->eraseUser($userId))->toBe(['users' => 0, 'occurrences' => 0, 'errors' => 0]);
    });

    it('keeps the ids of a failed hard-delete erase through a cache clear, and lets them go once the erase succeeds', function() {
        $user = occurrencesTestUser();
        $userId = (int)$user->id;
        $id = occurrencesTestError();
        occurrencesTestOccurrence($id, 3, ['userId' => $userId]);
        $anonymous = occurrencesTestOccurrence($id, 2);

        $plugin = Hiccup::getInstance();
        $original = $plugin->get('retention');
        $plugin->set('retention', new class() extends Retention {
            public function eraseUser(int $userId): array
            {
                throw new RuntimeException('Erase failed');
            }
        });

        try {
            Craft::$app->getElements()->deleteElement($user, true);
        } finally {
            $plugin->set('retention', $original);
        }

        // A deploy that clears caches runs between the deletion and the erase.
        Craft::$app->getCache()->flush();

        $pending = (new Query())->from(Retention::PENDING_TABLE)->where(['userId' => $userId])->one();
        expect($pending)->toBeArray()
            ->and(Json::decode($pending['occurrenceIds']))->toHaveCount(1);

        expect((new Retention())->eraseUser($userId))->toBe(['users' => 0, 'occurrences' => 1, 'errors' => 1])
            ->and(array_map('intval', array_column(occurrencesTestRows($id), 'id')))->toBe([$anonymous])
            ->and((new Query())->from(Retention::PENDING_TABLE)->where(['userId' => $userId])->exists())->toBeFalse();
    });

    it('purges pending erase rows older than the retention period and keeps newer ones', function() {
        $settings = Hiccup::getInstance()->getSettings();
        $days = $settings->retentionDays;
        $settings->retentionDays = 10;
        $now = CarbonImmutable::now('UTC');

        try {
            foreach ([987654 => $now->subDays(11), 987655 => $now->subDays(9)] as $userId => $created) {
                Db::insert(Retention::PENDING_TABLE, [
                    'userId' => $userId,
                    'errorIds' => '[]',
                    'occurrenceIds' => '[]',
                    'dateCreated' => Db::prepareDateForDb($created),
                ]);
            }

            (new Retention())->purge();

            $left = array_map('intval', (new Query())->select(['userId'])->from(Retention::PENDING_TABLE)->where(['userId' => [987654, 987655]])->column());
            expect($left)->toBe([987655]);
        } finally {
            $settings->retentionDays = $days;
            Db::delete(Retention::PENDING_TABLE, ['userId' => [987654, 987655]]);
        }
    });

    it('purges pending erase rows after 30 days when retention is switched off, also from the queue job', function(string $runner) {
        $settings = Hiccup::getInstance()->getSettings();
        $days = $settings->retentionDays;
        $settings->retentionDays = 0;
        $now = CarbonImmutable::now('UTC');

        try {
            foreach ([987654 => $now->subDays(Retention::PENDING_FALLBACK_DAYS + 1), 987655 => $now->subDays(Retention::PENDING_FALLBACK_DAYS - 1)] as $userId => $created) {
                Db::insert(Retention::PENDING_TABLE, [
                    'userId' => $userId,
                    'errorIds' => '[]',
                    'occurrenceIds' => '[]',
                    'dateCreated' => Db::prepareDateForDb($created),
                ]);
            }

            match ($runner) {
                'purge' => (new Retention())->purge(),
                'job' => (new PurgeErrors())->execute(Craft::$app->getQueue()),
            };

            $left = array_map('intval', (new Query())->select(['userId'])->from(Retention::PENDING_TABLE)->where(['userId' => [987654, 987655]])->column());
            expect($left)->toBe([987655]);
        } finally {
            $settings->retentionDays = $days;
            Db::delete(Retention::PENDING_TABLE, ['userId' => [987654, 987655]]);
        }
    })->with(['purge', 'job']);

    it('deletes the occurrences of a soft-deleted user', function() {
        $user = occurrencesTestUser();
        $id = occurrencesTestError();
        occurrencesTestOccurrence($id, 3, ['userId' => $user->id]);

        Craft::$app->getElements()->deleteElement($user, false);

        expect(occurrencesTestRows($id))->toBe([]);
    });

    it('purges occurrences older than the retention period', function() {
        Hiccup::getInstance()->getSettings()->retentionDays = 10;
        $id = occurrencesTestError();
        occurrencesTestOccurrence($id, 11 * 24 * 60);
        $recent = occurrencesTestOccurrence($id, 9 * 24 * 60);

        $totals = Hiccup::getInstance()->getRetention()->purge();

        expect(array_map('intval', array_column(occurrencesTestRows($id), 'id')))->toBe([$recent])
            ->and($totals['occurrences'])->toBe(1);
    });
});

describe('Settings', function() {
    it('stores request details and 50 occurrences per error by default', function() {
        $settings = new SettingsModel();

        expect($settings->storeRequestDetails)->toBeTrue()
            ->and($settings->occurrencesPerError)->toBe(50);
    });

    it('keeps occurrencesPerError between 1 and 500', function(int $value, bool $valid) {
        $settings = new SettingsModel();
        $settings->occurrencesPerError = $value;

        expect($settings->validate(['occurrencesPerError']))->toBe($valid);
    })->with([[0, false], [1, true], [500, true], [501, false]]);
});
