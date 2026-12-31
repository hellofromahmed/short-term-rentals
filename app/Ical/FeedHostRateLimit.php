<?php

namespace App\Ical;

/**
 * The configured number of queued syncs that one feed host gets in a window of 10 seconds.
 */
class FeedHostRateLimit
{
    public const WINDOW_SECONDS = 10;

    public const DEFAULT_REQUESTS = 10;

    private const MAX_REQUESTS = 1000;

    /**
     * Returns null for a value that is not valid. It never throws, because the schedule is built for
     * every Artisan command, the queue worker included.
     */
    public static function parse(mixed $requests): ?int
    {
        if (! is_int($requests) && ! is_string($requests)) {
            return null;
        }

        if (preg_match('/^[1-9][0-9]{0,3}$/D', (string) $requests) !== 1) {
            return null;
        }

        return (int) $requests <= self::MAX_REQUESTS ? (int) $requests : null;
    }
}
