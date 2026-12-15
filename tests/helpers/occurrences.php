<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

// Error, occurrence, user and HTML helpers shared by OccurrencesTest, OccurrencePaneTest,
// ErrorPageTest, PageScriptsTest, RecorderTest and TraceTest.

use Carbon\CarbonImmutable;
use craft\db\Query;
use craft\elements\User;
use craft\helpers\Db;
use craft\helpers\Json;
use craft\helpers\StringHelper;
use johnhenry\hiccup\controllers\ErrorsController;
use johnhenry\hiccup\records\ErrorRecord;
use johnhenry\hiccup\records\OccurrenceRecord;
use johnhenry\hiccupcore\Status;

/**
 * Saves a throwaway user and returns it.
 *
 * @return User
 */
function occurrencesTestUser(): User
{
    $user = new User();
    $user->username = 'occurrences-' . StringHelper::randomString(10);
    $user->email = $user->username . '@example.test';
    expect(Craft::$app->getElements()->saveElement($user))->toBeTrue();

    return $user;
}

/**
 * Saves a control panel user who may view the inbox, plus any extra permissions.
 *
 * The calling test file keeps the permission grants in `test()->grants`.
 *
 * @param string[] $extra Extra permission names.
 * @return User
 */
function occurrencesTestViewer(array $extra = []): User
{
    $viewer = occurrencesTestUser();
    test()->grants[$viewer->id] = ['accessCp', 'accessPlugin-hiccup', ErrorsController::PERMISSION_VIEW, ...$extra];

    return $viewer;
}

/**
 * Inserts an error row.
 *
 * @param array<string, mixed> $attributes Column overrides.
 * @return int The error id.
 */
function occurrencesTestError(array $attributes = []): int
{
    $now = CarbonImmutable::now('UTC');

    Db::insert(ErrorRecord::tableName(), array_merge([
        'fingerprint' => sha1(StringHelper::randomString(20)),
        'class' => 'App\\Library\\ShelfException',
        'message' => 'The shelf collapsed',
        'file' => 'plugins/craft-hiccup/tests/Integration/OccurrencesTest.php',
        'line' => 20,
        'source' => 'web',
        'statusCode' => 500,
        'environment' => 'production',
        'status' => Status::UNRESOLVED,
        'count' => 3,
        'userCount' => 1,
        'anonymousCount' => 2,
        'firstSeen' => Db::prepareDateForDb($now->subDays(3)),
        'lastSeen' => Db::prepareDateForDb($now),
        'lastFrames' => Json::encode([['file' => 'templates/latest.twig', 'line' => 4, 'class' => null, 'function' => 'render']]),
        'dateCreated' => Db::prepareDateForDb($now),
        'dateUpdated' => Db::prepareDateForDb($now),
        'uid' => StringHelper::UUID(),
    ], $attributes));

    return (int)Craft::$app->getDb()->getLastInsertID(ErrorRecord::tableName());
}

/**
 * Inserts an occurrence row.
 *
 * @param int $errorId The error id.
 * @param int $minutesAgo How long ago it happened.
 * @param array<string, mixed> $attributes Column overrides.
 * @return int The occurrence id.
 */
function occurrencesTestOccurrence(int $errorId, int $minutesAgo, array $attributes = []): int
{
    Db::insert(OccurrenceRecord::tableName(), array_merge([
        'errorId' => $errorId,
        'occurredAt' => Db::prepareDateForDb(CarbonImmutable::now('UTC')->subMinutes($minutesAgo)),
        'source' => 'web',
        'message' => 'The shelf collapsed',
        'url' => 'https://example.test/library',
        'statusCode' => 500,
        'userId' => null,
        'frames' => Json::encode([['file' => 'templates/occurrence-' . $minutesAgo . '.twig', 'line' => 7, 'class' => null, 'function' => 'render']]),
        'context' => null,
        'request' => null,
        'tags' => Json::encode(['source' => ['web']]),
    ], $attributes));

    return (int)Craft::$app->getDb()->getLastInsertID(OccurrenceRecord::tableName());
}

/**
 * Returns the stored occurrence rows of an error, newest first.
 *
 * @param int $errorId The error id.
 * @return array<int, array<string, mixed>>
 */
function occurrencesTestRows(int $errorId): array
{
    return (new Query())
        ->from(OccurrenceRecord::tableName())
        ->where(['errorId' => $errorId])
        ->orderBy(['id' => SORT_DESC])
        ->all();
}

/**
 * Returns the text of the elements matching an XPath query in an HTML page.
 *
 * @param string $html The page.
 * @param string $query The XPath query.
 * @return string[]
 */
function occurrencesTestXpath(string $html, string $query): array
{
    $document = new DOMDocument();
    libxml_use_internal_errors(true);
    $document->loadHTML($html);
    libxml_clear_errors();

    return array_map(
        fn(DOMNode $node) => trim(preg_replace('/\s+/', ' ', $node->textContent)),
        iterator_to_array((new DOMXPath($document))->query($query)),
    );
}

/**
 * Returns an attribute of the elements matching an XPath query.
 *
 * @param string $html The page.
 * @param string $query The XPath query.
 * @param string $attribute The attribute name.
 * @return array<int, string|null>
 */
function occurrencesTestAttr(string $html, string $query, string $attribute): array
{
    $document = new DOMDocument();
    libxml_use_internal_errors(true);
    $document->loadHTML($html);
    libxml_clear_errors();

    return array_map(
        fn(DOMElement $node) => $node->hasAttribute($attribute) ? $node->getAttribute($attribute) : null,
        iterator_to_array((new DOMXPath($document))->query($query)),
    );
}
