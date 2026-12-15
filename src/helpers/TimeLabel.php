<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

namespace johnhenry\hiccup\helpers;

use Craft;
use craft\elements\User;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use IntlDateFormatter;
use IntlDatePatternGenerator;
use Throwable;

/**
 * Writes exact times in the viewer's time zone, named by place rather than by abbreviation.
 *
 * An abbreviation such as GMT hides that Irish winter time is local time, so
 * the label names the zone's city instead: "Dublin time", "New York time".
 *
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */
class TimeLabel
{
    // =========================================================================
    // Const Properties
    // =========================================================================

    /**
     * @var string The locale whose patterns every English locale's compact times use.
     */
    public const ENGLISH_PATTERN_LOCALE = 'en-IE';

    /**
     * @var string[] Zone IDs that are plain UTC under another name.
     */
    private const UTC_ZONES = ['UTC', 'GMT', 'Universal', 'Zulu', 'Etc/UTC', 'Etc/GMT', 'Etc/Universal', 'Etc/Zulu'];

    // =========================================================================
    // Public Methods
    // =========================================================================

    /**
     * Returns a date as `Y-m-d H:i:s, {zone label}` in the given zone, or in the viewer's zone.
     *
     * @param DateTimeInterface $date The date.
     * @param string|null $zoneId A time zone ID, or null for [[viewerZone()]].
     * @return string
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public static function exact(DateTimeInterface $date, ?string $zoneId = null): string
    {
        $zone = self::_zone($zoneId);

        return DateTimeImmutable::createFromInterface($date)->setTimezone($zone)->format('Y-m-d H:i:s') . ', ' . self::zoneLabel($zone->getName());
    }

    /**
     * Returns a date as `Y-m-d H:i` in the given zone, or in the viewer's zone, without the zone label.
     *
     * For lists that name the zone once, in a heading, with [[viewerZoneLabel()]].
     *
     * @param DateTimeInterface $date The date.
     * @param string|null $zoneId A time zone ID, or null for [[viewerZone()]].
     * @return string
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public static function short(DateTimeInterface $date, ?string $zoneId = null): string
    {
        return DateTimeImmutable::createFromInterface($date)->setTimezone(self::_zone($zoneId))->format('Y-m-d H:i');
    }

    /**
     * Returns a date as day, short month and 24-hour time to the minute, such as `12 Dec, 15:31`, in the given zone or the viewer's.
     *
     * The order, punctuation and month names follow the locale, through
     * ICU's best pattern for the skeleton `dMMMHHmm`: `12. Dez., 15:31` in
     * German, `12月12日 15:31` in Japanese. Every English locale is written
     * day first, as [[ENGLISH_PATTERN_LOCALE]] writes it, so the control
     * panel's default `en-US` reads `12 Dec, 15:31` like the plugin's own
     * copy. The year is added, as `12 Dec 2025, 15:31`, when it differs from
     * the current year in that zone. There is no zone label.
     *
     * @param DateTimeInterface $date The date.
     * @param string|null $zoneId A time zone ID, or null for [[viewerZone()]].
     * @param DateTimeInterface|null $now The current time, or null for the clock.
     * @param string|null $locale A locale ID, or null for the viewer's formatting locale.
     * @return string
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public static function compact(DateTimeInterface $date, ?string $zoneId = null, ?DateTimeInterface $now = null, ?string $locale = null): string
    {
        return self::_format($date, $zoneId, $now, $locale, ['dMMMHHmm', 'j M, H:i'], ['yMMMdHHmm', 'j M Y, H:i']);
    }

    /**
     * Returns a date as day and short month, such as `12 Dec`, in the given zone or the viewer's.
     *
     * The day-only form of [[compact()]], for a chart's day labels: the
     * skeleton is `dMMM`, English locales are written day first, and the year
     * is added when it differs from the current year in that zone.
     *
     * @param DateTimeInterface $date The date.
     * @param string|null $zoneId A time zone ID, or null for [[viewerZone()]].
     * @param DateTimeInterface|null $now The current time, or null for the clock.
     * @param string|null $locale A locale ID, or null for the viewer's formatting locale.
     * @return string
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public static function compactDay(DateTimeInterface $date, ?string $zoneId = null, ?DateTimeInterface $now = null, ?string $locale = null): string
    {
        return self::_format($date, $zoneId, $now, $locale, ['dMMM', 'j M'], ['yMMMd', 'j M Y']);
    }

    /**
     * Returns when a date was, in the short form every list time in the control panel uses.
     *
     * Under a minute, or in the future, it is "just now"; under an hour,
     * "12 min ago". Past that the clock time is kept, so errors from the same
     * day stay apart: "today 14:05" on today's date in the given zone,
     * "yesterday 14:05" on the day before, and [[compact()]]'s "7 Dec, 14:05"
     * earlier in the current year. An older date is the day alone, as
     * [[compactDay()]] writes it with its year: "7 Dec 2025". The words are
     * lower case so the time can sit inside a sentence.
     *
     * @param DateTimeInterface $date The date.
     * @param string|null $zoneId A time zone ID, or null for [[viewerZone()]].
     * @param DateTimeInterface|null $now The current time, or null for the clock.
     * @param string|null $locale A locale ID, or null for the viewer's formatting locale.
     * @return string
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public static function relative(DateTimeInterface $date, ?string $zoneId = null, ?DateTimeInterface $now = null, ?string $locale = null): string
    {
        $now = DateTimeImmutable::createFromInterface($now ?? new DateTimeImmutable());
        $seconds = $now->getTimestamp() - $date->getTimestamp();

        if ($seconds < 60) {
            return Craft::t('hiccup', 'just now');
        }

        if ($seconds < 3600) {
            return Craft::t('hiccup', '{count, number} min ago', ['count' => intdiv($seconds, 60)]);
        }

        $zone = self::_zone($zoneId);
        $day = DateTimeImmutable::createFromInterface($date)->setTimezone($zone)->format('Y-m-d');
        $today = $now->setTimezone($zone);
        $clock = fn() => self::_format($date, $zone->getName(), $now, $locale, ['HHmm', 'H:i'], ['HHmm', 'H:i']);

        if ($day === $today->format('Y-m-d')) {
            return Craft::t('hiccup', 'today {time}', ['time' => $clock()]);
        }

        if ($day === $today->modify('-1 day')->format('Y-m-d')) {
            return Craft::t('hiccup', 'yesterday {time}', ['time' => $clock()]);
        }

        if (substr($day, 0, 4) === $today->format('Y')) {
            return self::compact($date, $zone->getName(), $now, $locale);
        }

        return self::compactDay($date, $zone->getName(), $now, $locale);
    }

    /**
     * Returns the place name of the zone [[exact()]] and [[short()]] write the viewer's times in, such as "Dublin time".
     *
     * @return string
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public static function viewerZoneLabel(): string
    {
        return self::zoneLabel(self::_zone(null)->getName());
    }

    /**
     * Returns the place name for a time zone ID, such as "Dublin time", "UTC", or a fixed offset such as "UTC-2".
     *
     * The label is the last part of the ID with underscores as spaces, so
     * `America/Argentina/Buenos_Aires` reads "Buenos Aires time". An ID with
     * no place in it is used as it is. `Etc/GMT±N` zones carry POSIX signs,
     * which run opposite to the usual ones: `Etc/GMT+2` is two hours behind
     * UTC, so it reads "UTC-2".
     *
     * @param string $zoneId The time zone ID.
     * @return string
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public static function zoneLabel(string $zoneId): string
    {
        if (in_array($zoneId, self::UTC_ZONES, true)) {
            return 'UTC';
        }

        if (preg_match('~^Etc/GMT([+-])(\d{1,2})$~', $zoneId, $match) === 1) {
            $hours = (int)$match[2];

            return $hours === 0 ? 'UTC' : 'UTC' . ($match[1] === '+' ? '-' : '+') . $hours;
        }

        $slash = strrpos($zoneId, '/');

        if ($slash === false) {
            return $zoneId;
        }

        return Craft::t('hiccup', '{place} time', ['place' => str_replace('_', ' ', substr($zoneId, $slash + 1))]);
    }

    /**
     * Returns the viewer's time zone ID: their own preference when set, otherwise the system's.
     *
     * @return string
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public static function viewerZone(): string
    {
        try {
            $user = Craft::$app->getUser()->getIdentity();
        } catch (Throwable $e) {
            Craft::warning('Could not read the signed-in user for their time zone: ' . ExceptionLogText::describe($e), 'hiccup');
            $user = null;
        }

        $preference = $user instanceof User ? Craft::$app->getUsers()->getUserPreference((int)$user->id, 'timeZone') : null;

        return is_string($preference) && $preference !== '' ? $preference : Craft::$app->getTimeZone();
    }

    // =========================================================================
    // Private Methods
    // =========================================================================

    /**
     * Formats a date with ICU's best pattern for a skeleton in the locale, choosing the skeleton by whether the year is the current one.
     *
     * @param DateTimeInterface $date The date.
     * @param string|null $zoneId A time zone ID, or null for [[viewerZone()]].
     * @param DateTimeInterface|null $now The current time, or null for the clock.
     * @param string|null $locale A locale ID, or null for the viewer's formatting locale.
     * @param array{string, string} $thisYear The ICU skeleton and the PHP fallback format for a date in the current year.
     * @param array{string, string} $otherYear The ICU skeleton and the PHP fallback format for a date in another year.
     * @return string
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private static function _format(DateTimeInterface $date, ?string $zoneId, ?DateTimeInterface $now, ?string $locale, array $thisYear, array $otherYear): string
    {
        $zone = self::_zone($zoneId);
        $local = DateTimeImmutable::createFromInterface($date)->setTimezone($zone);
        $year = DateTimeImmutable::createFromInterface($now ?? new DateTimeImmutable())->setTimezone($zone)->format('Y');
        [$skeleton, $fallback] = $local->format('Y') === $year ? $thisYear : $otherYear;
        $locale = self::_patternLocale($locale ?? self::_viewerLocale());
        $pattern = (new IntlDatePatternGenerator($locale))->getBestPattern($skeleton);
        $formatted = $pattern === false
            ? false
            : (new IntlDateFormatter($locale, IntlDateFormatter::NONE, IntlDateFormatter::NONE, $zone, IntlDateFormatter::GREGORIAN, $pattern))->format($local);

        return is_string($formatted) ? $formatted : $local->format($fallback);
    }

    /**
     * Returns the locale whose patterns a compact time is written with: [[ENGLISH_PATTERN_LOCALE]] for any English locale, otherwise the locale itself.
     *
     * @param string $locale A locale ID, such as `en-US` or `de_DE`.
     * @return string
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private static function _patternLocale(string $locale): string
    {
        return strtolower((string)preg_replace('/[-_].*$/', '', $locale)) === 'en' ? self::ENGLISH_PATTERN_LOCALE : $locale;
    }

    /**
     * Returns the viewer's formatting locale ID, or `en` when the application can't give one.
     *
     * @return string
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private static function _viewerLocale(): string
    {
        try {
            return Craft::$app->getFormattingLocale()->id;
        } catch (Throwable $e) {
            Craft::warning('Could not read the formatting locale: ' . ExceptionLogText::describe($e), 'hiccup');

            return 'en';
        }
    }

    /**
     * Returns the time zone for an ID, or for the viewer's zone when null; an ID PHP does not know falls back to UTC.
     *
     * @param string|null $zoneId A time zone ID, or null for [[viewerZone()]].
     * @return DateTimeZone
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private static function _zone(?string $zoneId): DateTimeZone
    {
        try {
            return new DateTimeZone($zoneId ?? self::viewerZone());
        } catch (Throwable) {
            return new DateTimeZone('UTC');
        }
    }
}
