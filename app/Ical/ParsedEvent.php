<?php

namespace App\Ical;

/**
 * The one state a feed gives for a UID. A cancelled event has no dates.
 * `endsOn` is the checkout day.
 */
final readonly class ParsedEvent
{
    public function __construct(
        public string $uid,
        public ?string $startsOn = null,
        public ?string $endsOn = null,
    ) {
        //
    }

    public function isCancelled(): bool
    {
        return $this->startsOn === null;
    }
}
