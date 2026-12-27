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
 * counted per pair of calendars, so that a flood from one calendar cannot hide another pair. It also
 * says, with or without conflicts, when new double bookings are not being checked.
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
        public bool $checksPaused = false,
        public bool $mayBeMore = false,
    ) {
        //
    }

    /**
     * @param  Collection<int, array{id: int, a: stdClass, b: stdClass}>  $conflicts  plain booking rows
     * @param  bool  $mayBeMore  only said when conflicts are listed
     */
    public static function about(
        string $propertyName,
        Collection $conflicts,
        bool $checksPaused = false,
        bool $mayBeMore = false,
    ): self {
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

        return new self(
            Str::squish($propertyName),
            $sorted->take(self::LISTED)->pluck('stays')->all(),
            $summaries,
            $checksPaused,
            $mayBeMore && $conflicts->isNotEmpty(),
        );
    }

    public function envelope(): Envelope
    {
        $about = $this->listed === [] ? 'Double bookings not checked' : 'Double booking';

        return new Envelope(subject: "{$about}: {$this->propertyName}");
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
