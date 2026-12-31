<?php

namespace App\Ical;

use Illuminate\Contracts\Debug\ShouldntReport;
use RuntimeException;

/**
 * A sync or an import that changed no booking.
 *
 * Messages are defined by the app and safe to store in `feeds.last_error`. They never hold feed
 * content, a UID, SQL or a URL, and no previous exception is attached.
 *
 * It is not reported: the synchronizer logs how each sync attempt ended, with this message.
 */
class FeedImportException extends RuntimeException implements ShouldntReport
{
    /**
     * What the code means for a retry. The default code, 0, means that the feed or its property
     * has to change first.
     *
     * The database failed, so a retry may succeed.
     */
    public const DATABASE_FAILURE = 1;

    /**
     * The download failed for a reason that may pass: the network, DNS, a time limit, or a status
     * 408, 429 or 5xx.
     */
    public const DOWNLOAD_FAILURE = 2;

    /** The cause is unknown (see the log), so a retry may or may not succeed. */
    public const UNEXPECTED_FAILURE = 3;

    /**
     * The download was refused, and would be again until the server or the URL changes: a disallowed
     * address, a bad redirect, another status, or a response that is too large or encoded.
     */
    public const REFUSED_DOWNLOAD = 4;

    public const UNEXPECTED_MESSAGE = 'The sync failed because of an unexpected error.';

    private bool $discarded = false;

    /** The feed was removed, or its link replaced, during the sync that failed. */
    public function markDiscarded(): void
    {
        $this->discarded = true;
    }

    public function isDiscarded(): bool
    {
        return $this->discarded;
    }

    public function isDatabaseFailure(): bool
    {
        return $this->getCode() === self::DATABASE_FAILURE;
    }

    public function isRetryable(): bool
    {
        return in_array(
            $this->getCode(),
            [self::DATABASE_FAILURE, self::DOWNLOAD_FAILURE, self::UNEXPECTED_FAILURE],
            true,
        );
    }
}
