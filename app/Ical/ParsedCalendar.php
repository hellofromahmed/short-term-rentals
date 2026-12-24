<?php

namespace App\Ical;

/**
 * A readable feed, before it is compared with the stored bookings.
 */
final readonly class ParsedCalendar
{
    /**
     * @param  list<ParsedEvent>  $events  Events to apply, one for each UID.
     * @param  list<string>  $presentUids  Every usable UID in the file, including those of skipped events.
     * @param  array{without_id?: int, long_id?: int, recurring?: int, bad_dates?: int, conflicting?: int}  $skipped
     */
    public function __construct(
        public array $events,
        public array $presentUids,
        public array $skipped,
        public int $eventCount,
        public bool $hasEventWithoutId,
        public int $unknownTimezones,
    ) {
        //
    }
}
