<?php

namespace App\Conflicts;

/**
 * Reads the configured waiting period. It never throws, so a typing mistake in `.env` cannot stop
 * the emails.
 */
class NotifyDelay
{
    public const DEFAULT_MINUTES = 30;

    public static function minutes(mixed $value): int
    {
        return is_numeric($value) ? max(0, (int) $value) : self::DEFAULT_MINUTES;
    }
}
