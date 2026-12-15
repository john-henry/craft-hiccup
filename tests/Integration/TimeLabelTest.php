<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

use craft\elements\User;
use craft\helpers\StringHelper;
use craft\i18n\Locale;
use johnhenry\hiccup\helpers\TimeLabel;

afterEach(function() {
    Craft::$app->getUser()->setIdentity(null);
});

it('names a time zone by its place', function(string $zone, string $label) {
    expect(TimeLabel::zoneLabel($zone))->toBe($label);
})->with([
    ['Europe/Dublin', 'Dublin time'],
    ['America/New_York', 'New York time'],
    ['America/Argentina/Buenos_Aires', 'Buenos Aires time'],
    ['UTC', 'UTC'],
    ['Etc/UTC', 'UTC'],
    ['Etc/GMT', 'UTC'],
    ['Etc/GMT+2', 'UTC-2'],
    ['Etc/GMT-14', 'UTC+14'],
]);

it('writes the exact time in the given zone with its place label', function() {
    $date = new DateTimeImmutable('2026-12-12 02:25:50', new DateTimeZone('UTC'));
    $summer = new DateTimeImmutable('2026-07-01 12:00:00', new DateTimeZone('UTC'));

    expect(TimeLabel::exact($date, 'Europe/Dublin'))->toBe('2026-12-12 02:25:50, Dublin time')
        ->and(TimeLabel::exact($summer, 'Europe/Dublin'))->toBe('2026-07-01 13:00:00, Dublin time')
        ->and(TimeLabel::exact($date, 'America/New_York'))->toBe('2026-12-11 21:25:50, New York time')
        ->and(TimeLabel::exact($date, 'UTC'))->toBe('2026-12-12 02:25:50, UTC');
});

it('writes the short time to the minute in the given zone without a label', function() {
    $date = new DateTimeImmutable('2026-12-11 20:26:47', new DateTimeZone('UTC'));
    $summer = new DateTimeImmutable('2026-07-01 12:00:59', new DateTimeZone('UTC'));

    expect(TimeLabel::short($date, 'Europe/Dublin'))->toBe('2026-12-11 20:26')
        ->and(TimeLabel::short($summer, 'Europe/Dublin'))->toBe('2026-07-01 13:00')
        ->and(TimeLabel::short($date, 'America/New_York'))->toBe('2026-12-11 15:26')
        ->and(TimeLabel::short($date, 'Not/A_Zone'))->toBe('2026-12-11 20:26')
        ->and(TimeLabel::exact($date, 'Not/A_Zone'))->toBe('2026-12-11 20:26:47, UTC');
});

it('writes the compact time as day, month and minute, adding the year only when it is not this year', function() {
    $date = new DateTimeImmutable('2026-12-12 15:31:47', new DateTimeZone('UTC'));
    $now = new DateTimeImmutable('2026-12-20 09:00:00', new DateTimeZone('UTC'));

    expect(TimeLabel::compact($date, 'UTC', $now))->toBe('12 Dec, 15:31')
        ->and(TimeLabel::compact($date, 'Europe/Dublin', $now))->toBe('12 Dec, 15:31')
        ->and(TimeLabel::compact($date, 'America/New_York', $now))->toBe('12 Dec, 10:31')
        ->and(TimeLabel::compact($date, 'UTC', new DateTimeImmutable('2027-01-02 00:00:00', new DateTimeZone('UTC'))))->toBe('12 Dec 2026, 15:31')
        // The year is judged in the zone shown: 03:00 UTC on 1 January is still the old year in New York, as is the clock there.
        ->and(TimeLabel::compact(new DateTimeImmutable('2027-01-01 03:00:00', new DateTimeZone('UTC')), 'America/New_York', new DateTimeImmutable('2027-01-01 03:00:00', new DateTimeZone('UTC'))))->toBe('31 Dec, 22:00')
        ->and(TimeLabel::compact($date, 'Not/A_Zone', $now))->toBe('12 Dec, 15:31');
});

it('writes the compact time in the locale\'s own order and month names, with English always day first', function(string $locale, string $thisYear, string $otherYear) {
    $date = new DateTimeImmutable('2026-12-12 15:31:47', new DateTimeZone('UTC'));

    expect(TimeLabel::compact($date, 'UTC', new DateTimeImmutable('2026-12-20 09:00:00', new DateTimeZone('UTC')), $locale))->toBe($thisYear)
        ->and(TimeLabel::compact($date, 'UTC', new DateTimeImmutable('2027-01-02 00:00:00', new DateTimeZone('UTC')), $locale))->toBe($otherYear);
})->with([
    'US English' => ['en-US', '12 Dec, 15:31', '12 Dec 2026, 15:31'],
    'English' => ['en', '12 Dec, 15:31', '12 Dec 2026, 15:31'],
    'Irish English' => ['en-IE', '12 Dec, 15:31', '12 Dec 2026, 15:31'],
    'German' => ['de-DE', '12. Dez., 15:31', '12. Dez. 2026, 15:31'],
    'French' => ['fr-FR', '12 déc., 15:31', '12 déc. 2026, 15:31'],
    'Japanese' => ['ja-JP', '12月12日 15:31', '2026年12月12日 15:31'],
]);

it('writes the compact day as day and month in the locale\'s order, adding the year only when it is not this year', function(string $locale, string $thisYear, string $otherYear) {
    $date = new DateTimeImmutable('2026-12-12 23:31:47', new DateTimeZone('UTC'));

    expect(TimeLabel::compactDay($date, 'UTC', new DateTimeImmutable('2026-12-20 09:00:00', new DateTimeZone('UTC')), $locale))->toBe($thisYear)
        ->and(TimeLabel::compactDay($date, 'UTC', new DateTimeImmutable('2027-01-02 00:00:00', new DateTimeZone('UTC')), $locale))->toBe($otherYear);
})->with([
    'US English' => ['en-US', '12 Dec', '12 Dec 2026'],
    'German' => ['de-DE', '12. Dez.', '12. Dez. 2026'],
    'Japanese' => ['ja-JP', '12月12日', '2026年12月12日'],
]);

it('writes the compact day in the zone it is given, so a UTC day keeps its date for a viewer east of UTC', function() {
    $date = new DateTimeImmutable('2026-12-12 23:00:00', new DateTimeZone('UTC'));
    $now = new DateTimeImmutable('2026-12-20 09:00:00', new DateTimeZone('UTC'));

    expect(TimeLabel::compactDay($date, 'UTC', $now, 'en'))->toBe('12 Dec')
        ->and(TimeLabel::compactDay($date, 'Asia/Tokyo', $now, 'en'))->toBe('13 Dec');
});

it('writes a list time in minutes within the hour, then today, yesterday or the date with the clock time, then the day and year', function(string $date, string $expected) {
    $now = new DateTimeImmutable('2026-12-13 15:00:00', new DateTimeZone('UTC'));

    expect(TimeLabel::relative(new DateTimeImmutable($date, new DateTimeZone('UTC')), 'UTC', $now, 'en'))->toBe($expected);
})->with([
    'a few seconds' => ['2026-12-13 14:59:30', 'just now'],
    'in the future' => ['2026-12-13 15:02:00', 'just now'],
    'one minute' => ['2026-12-13 14:59:00', '1 min ago'],
    '59 minutes' => ['2026-12-13 14:01:00', '59 min ago'],
    'an hour' => ['2026-12-13 14:00:00', 'today 14:00'],
    'just after midnight today' => ['2026-12-13 00:00:00', 'today 00:00'],
    'just before midnight yesterday' => ['2026-12-12 23:59:00', 'yesterday 23:59'],
    'early yesterday' => ['2026-12-12 00:05:00', 'yesterday 00:05'],
    'two days' => ['2026-12-11 23:59:00', '11 Dec, 23:59'],
    'new year\'s day' => ['2026-01-01 00:00:00', '1 Jan, 00:00'],
    'new year\'s eve last year' => ['2025-12-31 23:59:00', '31 Dec 2025'],
    'last year' => ['2025-12-08 10:00:00', '8 Dec 2025'],
]);

it('keeps two errors from yesterday apart by their clock times', function() {
    $now = new DateTimeImmutable('2026-12-13 15:00:00', new DateTimeZone('UTC'));

    expect(TimeLabel::relative(new DateTimeImmutable('2026-12-12 09:12:00', new DateTimeZone('UTC')), 'UTC', $now, 'en'))->toBe('yesterday 09:12')
        ->and(TimeLabel::relative(new DateTimeImmutable('2026-12-12 17:40:00', new DateTimeZone('UTC')), 'UTC', $now, 'en'))->toBe('yesterday 17:40');
});

it('judges today and yesterday at midnight in the zone it is given, not UTC', function(string $zone, string $date, string $expected) {
    // 23:30 UTC on the 12th is already 08:30 on the 13th in Tokyo, and still 18:30 on the 12th in New York.
    $now = new DateTimeImmutable('2026-12-12 23:30:00', new DateTimeZone('UTC'));

    expect(TimeLabel::relative(new DateTimeImmutable($date, new DateTimeZone('UTC')), $zone, $now, 'en'))->toBe($expected);
})->with([
    'UTC, earlier today' => ['UTC', '2026-12-12 15:10:00', 'today 15:10'],
    'Tokyo, after its midnight' => ['Asia/Tokyo', '2026-12-12 15:10:00', 'today 00:10'],
    'Tokyo, before its midnight' => ['Asia/Tokyo', '2026-12-12 14:50:00', 'yesterday 23:50'],
    'Tokyo, two days back' => ['Asia/Tokyo', '2026-12-11 14:50:00', '11 Dec, 23:50'],
    'New York, before its midnight' => ['America/New_York', '2026-12-12 04:50:00', 'yesterday 23:50'],
    'New York, after its midnight' => ['America/New_York', '2026-12-12 05:10:00', 'today 00:10'],
]);

it('writes the compact time in the viewer\'s formatting locale when none is given', function() {
    $date = new DateTimeImmutable('2026-12-12 15:31:47', new DateTimeZone('UTC'));
    $now = new DateTimeImmutable('2026-12-20 09:00:00', new DateTimeZone('UTC'));
    $original = Craft::$app->getFormattingLocale();

    try {
        Craft::$app->set('formattingLocale', new Locale('de-DE'));

        expect(TimeLabel::compact($date, 'UTC', $now))->toBe('12. Dez., 15:31');
    } finally {
        Craft::$app->set('formattingLocale', $original);
    }
});

it('names the viewer\'s zone for a list heading, matching the short times beneath it', function() {
    $user = new User();
    $user->username = 'time-label-' . StringHelper::randomString(8);
    $user->email = $user->username . '@example.test';
    expect(Craft::$app->getElements()->saveElement($user))->toBeTrue();
    Craft::$app->getUsers()->saveUserPreferences($user, ['timeZone' => 'America/New_York']);

    Craft::$app->getUser()->setIdentity($user);

    expect(TimeLabel::viewerZoneLabel())->toBe('New York time')
        ->and(TimeLabel::short(new DateTimeImmutable('2026-12-11 20:26:47', new DateTimeZone('UTC'))))->toBe('2026-12-11 15:26');

    Craft::$app->getUsers()->saveUserPreferences($user, ['timeZone' => 'Not/A_Zone']);

    expect(TimeLabel::viewerZoneLabel())->toBe('UTC');
});

it('uses the viewer\'s own time zone preference over the system one', function() {
    $user = new User();
    $user->username = 'time-label-' . StringHelper::randomString(8);
    $user->email = $user->username . '@example.test';
    expect(Craft::$app->getElements()->saveElement($user))->toBeTrue();
    Craft::$app->getUsers()->saveUserPreferences($user, ['timeZone' => 'America/New_York']);

    Craft::$app->getUser()->setIdentity($user);

    expect(TimeLabel::viewerZone())->toBe('America/New_York')
        ->and(TimeLabel::exact(new DateTimeImmutable('2026-12-12 02:25:50', new DateTimeZone('UTC'))))->toBe('2026-12-11 21:25:50, New York time');
});

it('falls back to the system time zone', function() {
    $user = new User();
    $user->username = 'time-label-' . StringHelper::randomString(8);
    $user->email = $user->username . '@example.test';
    expect(Craft::$app->getElements()->saveElement($user))->toBeTrue();

    Craft::$app->getUser()->setIdentity($user);

    expect(TimeLabel::viewerZone())->toBe(Craft::$app->getTimeZone());
});
