<?php

namespace App\Conflicts;

use RuntimeException;

/**
 * Thrown instead of the real error, which can quote the recipient or the message. The worker logs
 * it and stores it in `failed_jobs`, so give it only `MESSAGE` and no previous exception.
 */
class ConflictEmailException extends RuntimeException
{
    public const MESSAGE = 'The conflict email could not be sent.';
}
