<?php

namespace App\Ical;

/**
 * What one import changed. `skipped` counts events in the file, the others count bookings.
 */
final readonly class ImportResult
{
    public function __construct(
        public int $created,
        public int $updated,
        public int $cancelled,
        public int $reactivated,
        public int $skipped,
        public bool $absenceCheckSuppressed,
    ) {
        //
    }
}
