<?php

namespace App\Ical;

/**
 * Turns the configured sync interval into a cron expression. Only divisors of 60 from 5 up are
 * accepted, so that runs are evenly spaced.
 */
class SyncInterval
{
    public const DEFAULT_CRON = '*/15 * * * *';

    private const VALID_MINUTES = ['5', '6', '10', '12', '15', '20', '30', '60'];

    /**
     * Returns null for a value that is not valid. It never throws, because the schedule is built for
     * every Artisan command, the queue worker included.
     */
    public static function cron(mixed $minutes): ?string
    {
        if (! is_int($minutes) && ! is_string($minutes)) {
            return null;
        }

        $minutes = (string) $minutes;

        if (! in_array($minutes, self::VALID_MINUTES, true)) {
            return null;
        }

        return $minutes === '60' ? '0 * * * *' : "*/{$minutes} * * * *";
    }
}
