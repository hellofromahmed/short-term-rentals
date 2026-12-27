<?php

namespace App\Mail;

use Carbon\CarbonImmutable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use stdClass;

/**
 * Tells a host about the double bookings of one property: the earliest ones in full, the rest
 * counted per pair of calendars, so that a flood from one calendar cannot hide another pair.
 *
 * It holds only the property name, feed IDs and dates. It is deliberately not `ShouldQueue`: the
 * conflicts are marked as sent after `send()` returns.
 */
class ConflictsFound extends Mailable
{
    public const LISTED = 50;

    /**
     * @param  list<array<int, array{calendar: int, checkIn: string, checkOut: string}>>  $listed
     * @param  list<array{calendars: array{int, int}, count: int, first: string, last: string}>  $summaries
     */
    public function __construct(
        public string $propertyName,
        public array $listed,
        public array $summaries,
    ) {
        //
    }

    /**
     * @param  Collection<int, array{id: int, a: stdClass, b: stdClass}>  $conflicts  plain booking rows
     */
    public static function about(string $propertyName, Collection $conflicts): self
    {
        $sorted = $conflicts
            ->map(function (array $conflict): array {
                // The lower calendar first; booking A is only the booking with the lower ID.
                [$first, $second] = $conflict['a']->feed_id < $conflict['b']->feed_id
                    ? [$conflict['a'], $conflict['b']]
                    : [$conflict['b'], $conflict['a']];

                return [
                    'id' => $conflict['id'],
                    'stays' => [self::stay($first), self::stay($second)],
                    'from' => max($first->starts_on, $second->starts_on),
                    // The checkout day is not a night.
                    'to' => CarbonImmutable::parse(min($first->ends_on, $second->ends_on))->subDay()->toDateString(),
                ];
            })
            ->sortBy([['from', 'asc'], ['id', 'asc']])
            ->values();

        $summaries = $sorted
            ->skip(self::LISTED)
            ->groupBy(fn (array $conflict): string => implode(':', array_column($conflict['stays'], 'calendar')))
            ->map(fn (Collection $pair): array => [
                'calendars' => array_column($pair->first()['stays'], 'calendar'),
                'count' => $pair->count(),
                'first' => $pair->min('from'),
                'last' => $pair->max('to'),
            ])
            ->values()
            ->all();

        return new self(Str::squish($propertyName), $sorted->take(self::LISTED)->pluck('stays')->all(), $summaries);
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: "Double booking: {$this->propertyName}");
    }

    public function content(): Content
    {
        return new Content(text: 'mail.conflicts-found');
    }

    /**
     * @return array{calendar: int, checkIn: string, checkOut: string}
     */
    private static function stay(stdClass $booking): array
    {
        return ['calendar' => $booking->feed_id, 'checkIn' => $booking->starts_on, 'checkOut' => $booking->ends_on];
    }
}
