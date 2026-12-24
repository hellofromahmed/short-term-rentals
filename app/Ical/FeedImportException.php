<?php

namespace App\Ical;

use RuntimeException;

/**
 * A sync or an import that changed no booking.
 *
 * Messages are defined by the app and safe to store in `feeds.last_error`. They never hold feed
 * content, a UID, SQL or a URL, and no previous exception is attached.
 */
class FeedImportException extends RuntimeException
{
    /**
     * What the code means for a retry. The default code, 0, means that the feed or its property
     * has to change first.
     *
     * The database failed, so a retry may succeed.
     */
    public const DATABASE_FAILURE = 1;

    /**
     * The download failed. A retry may succeed, though some causes, such as a status 404 or a feed
     * over the size limit, last until the server or the URL changes.
     */
    public const DOWNLOAD_FAILURE = 2;

    /** The cause is unknown (see the log), so a retry may or may not succeed. */
    public const UNEXPECTED_FAILURE = 3;

    public function isDatabaseFailure(): bool
    {
        return $this->getCode() === self::DATABASE_FAILURE;
    }
}
