<?php

namespace Tests;

/**
 * Builds small fake calendars for the import tests.
 */
trait BuildsCalendars
{
    /**
     * A calendar holding the given blocks, each written as lines separated by "\n".
     */
    protected static function calendar(string ...$blocks): string
    {
        return implode("\n", ['BEGIN:VCALENDAR', 'VERSION:2.0', ...$blocks, 'END:VCALENDAR'])."\n";
    }

    /**
     * A VEVENT holding the given property lines.
     */
    protected static function vevent(string ...$lines): string
    {
        return implode("\n", ['BEGIN:VEVENT', ...$lines, 'END:VEVENT']);
    }

    /**
     * An all-day VEVENT, with any extra lines.
     */
    protected static function stay(string $uid, string $start, string $end, string ...$lines): string
    {
        return static::vevent(
            "UID:{$uid}",
            "DTSTART;VALUE=DATE:{$start}",
            "DTEND;VALUE=DATE:{$end}",
            ...$lines,
        );
    }
}
