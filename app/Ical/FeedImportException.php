<?php

namespace App\Ical;

use RuntimeException;

/**
 * An import that wrote nothing.
 *
 * Messages are defined by the app and safe to store in `feeds.last_error`. They never hold feed
 * content, a UID, SQL or a URL, and no previous exception is attached.
 */
class FeedImportException extends RuntimeException
{
    /**
     * The code when the database failed, so a retry may succeed. Any other code means that the
     * feed or its property has to change first.
     */
    public const DATABASE_FAILURE = 1;

    public function isDatabaseFailure(): bool
    {
        return $this->getCode() === self::DATABASE_FAILURE;
    }
}
