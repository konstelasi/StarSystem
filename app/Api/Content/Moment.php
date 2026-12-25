<?php

namespace App\Api\Content;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use DateTimeZone;

/**
 * Dates and times as the content API writes them, always in UTC.
 */
final class Moment
{
    private const FORMAT = 'Y-m-d\TH:i:s\Z';

    public static function write(DateTimeInterface $time): string
    {
        return CarbonImmutable::instance($time)->utc()->format(self::FORMAT);
    }

    /**
     * A date and time with its offset, such as 2026-12-31T17:00:00+07:00, or
     * null when it isn't one. PHP would turn 31 February into 3 March, so what
     * it read is compared with what was sent.
     */
    public static function instant(mixed $text): ?CarbonImmutable
    {
        if (! is_string($text) || preg_match('/^(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2})(?:\.\d{1,6})?(?:Z|[+-](?:[01]\d|2[0-3]):[0-5]\d)$/D', $text, $parts) !== 1) {
            return null;
        }

        $local = CarbonImmutable::createFromFormat('!Y-m-d\TH:i:s', $parts[1], new DateTimeZone('UTC'));

        if ($local === null || $local->format('Y-m-d\TH:i:s') !== $parts[1]) {
            return null;
        }

        $time = CarbonImmutable::parse($text)->utc();

        // What the database can store.
        return $time->year >= 1000 && $time->year <= 9999 ? $time : null;
    }

    /**
     * Whether this is a day of the calendar, such as 2026-12-31.
     */
    public static function isDay(mixed $text): bool
    {
        return is_string($text) && self::instant($text.'T00:00:00Z') !== null;
    }
}
