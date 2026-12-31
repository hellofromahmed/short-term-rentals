<?php

namespace App\Ical;

use App\Models\Booking;
use App\Models\Feed;
use Carbon\CarbonImmutable;
use Closure;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use PDOException;
use Throwable;

/**
 * Applies the contents of a calendar feed to its stored bookings. Downloading is the caller's job.
 *
 * On success it writes `last_synced_at` and `last_error` on the feed row, so the caller has to
 * refresh its `$feed`. When it throws, nothing is written: the caller records the message.
 *
 * Once the import is committed, it runs `$afterCommit` and then removes old bookings over the limit.
 */
class FeedImporter
{
    /** One file holds at most 2,000 events, so only kept bookings can take a feed this far. */
    private const MAX_UPCOMING_BOOKINGS = 4000;

    private const CHANGED_OR_REMOVED_MESSAGE =
        'The feed changed or was removed while it was syncing, so nothing was imported.';

    private const SKIP_DESCRIPTIONS = [
        'without_id' => 'without a usable ID',
        'long_id' => 'with an ID over 512 bytes',
        'recurring' => 'recurring',
        'bad_dates' => 'with unusable dates',
        'conflicting' => 'sharing an ID but not dates',
    ];

    public function __construct(private CalendarParser $parser, private OldBookingPruner $pruner)
    {
        //
    }

    /**
     * @param  (Closure(): void)|null  $afterCommit  must not throw
     *
     * @throws FeedImportException
     */
    public function import(
        Feed $feed,
        #[\SensitiveParameter] string $contents,
        ?Closure $afterCommit = null,
    ): ImportResult {
        try {
            $timezone = $this->propertyTimezone($feed);
            $calendar = $this->parser->parse($contents, $timezone);

            [$result, $syncedAt] = DB::transaction(
                fn (): array => $this->reconcile($feed, $calendar, $timezone),
                attempts: 3,
            );
        } catch (PDOException $exception) {
            // The original holds the query bindings, which include UIDs. Keep only the SQLSTATE.
            $state = (string) $exception->getCode();
            $state = preg_match('/^[0-9A-Z]{5}\z/', $state) ? $state : 'unknown';

            throw new FeedImportException(
                "The database could not save the feed (SQLSTATE {$state}).",
                FeedImportException::DATABASE_FAILURE,
            );
        }

        if ($afterCommit !== null) {
            $afterCommit();
        }

        $this->pruner->prune($feed->id, $feed->property_id, $feed->url_hash, $syncedAt, $calendar->presentUids);

        return $result;
    }

    private function propertyTimezone(Feed $feed): DateTimeZone
    {
        $name = $feed->property()->value('timezone');

        // The column is required, so null means the property was removed, and its feeds with it.
        if ($name === null) {
            throw new FeedImportException(self::CHANGED_OR_REMOVED_MESSAGE);
        }

        try {
            return new DateTimeZone($name);
        } catch (Throwable) {
            throw new FeedImportException('The property timezone is not valid.');
        }
    }

    /**
     * Runs inside a transaction. The feed row is locked before the bookings are read, so two
     * imports of one feed run one after the other.
     *
     * The download took place without a lock, so the link may have been replaced or removed since.
     * The hash is checked again under the lock, and nothing is written unless it still matches.
     *
     * @return array{ImportResult, string} the result, and `last_synced_at` as it was stored
     *
     * @throws FeedImportException
     */
    private function reconcile(
        Feed $feed,
        #[\SensitiveParameter] ParsedCalendar $calendar,
        DateTimeZone $timezone,
    ): array {
        $lockedFeed = Feed::query()->lockForUpdate()->find($feed->getKey());

        if ($lockedFeed === null || $lockedFeed->url_hash !== $feed->url_hash) {
            throw new FeedImportException(self::CHANGED_OR_REMOVED_MESSAGE);
        }

        $today = CarbonImmutable::now($timezone)->toDateString();

        $bookings = $lockedFeed->bookings()
            ->where(fn ($query) => $query
                ->whereIn('uid', $calendar->presentUids)
                ->orWhere(fn ($query) => $query->whereNull('cancelled_at')->where('ends_on', '>', $today)))
            ->get()
            ->keyBy('uid');

        $created = $updated = $cancelled = $reactivated = 0;

        foreach ($calendar->events as $event) {
            /** @var Booking|null $booking */
            $booking = $bookings->get($event->uid);

            if ($event->isCancelled()) {
                if ($booking !== null && $booking->cancelled_at === null) {
                    $booking->update(['cancelled_at' => now()]);
                    $cancelled++;
                }

                continue;
            }

            $dates = ['starts_on' => $event->startsOn, 'ends_on' => $event->endsOn];

            if ($booking === null) {
                $lockedFeed->bookings()->create(['uid' => $event->uid, ...$dates]);
                $created++;

                continue;
            }

            $wasCancelled = $booking->cancelled_at !== null;
            $booking->fill([...$dates, 'cancelled_at' => null]);

            if ($booking->isDirty()) {
                $booking->save();
                $wasCancelled ? $reactivated++ : $updated++;
            }
        }

        // An empty calendar, or an event we cannot identify, proves nothing about what is missing.
        $suppressed = $calendar->eventCount === 0 || $calendar->hasEventWithoutId;

        if (! $suppressed) {
            $present = array_flip($calendar->presentUids);

            foreach ($bookings as $booking) {
                if (
                    ! isset($present[$booking->uid])
                    && $booking->cancelled_at === null
                    && $booking->ends_on->toDateString() > $today
                ) {
                    $booking->update(['cancelled_at' => now()]);
                    $cancelled++;
                }
            }
        }

        // Checked on the result, inside the transaction: throwing undoes every booking write above.
        $upcoming = $lockedFeed->bookings()->whereNull('cancelled_at')->where('ends_on', '>', $today)->count();

        if ($upcoming > self::MAX_UPCOMING_BOOKINGS) {
            throw new FeedImportException(
                'The feed would have more than 4,000 upcoming bookings, so nothing was imported.',
            );
        }

        $lockedFeed->update(['last_synced_at' => now(), 'last_error' => $this->notes($calendar)]);

        $result = new ImportResult(
            $created,
            $updated,
            $cancelled,
            $reactivated,
            array_sum($calendar->skipped),
            $suppressed,
        );

        // The stored value, to the second: `now()` has microseconds, which the column drops.
        return [$result, $lockedFeed->getRawOriginal('last_synced_at')];
    }

    /**
     * What the host should know about an import that succeeded. It holds only counts and our text.
     */
    private function notes(#[\SensitiveParameter] ParsedCalendar $calendar): ?string
    {
        $notes = [];

        if ($calendar->eventCount === 0) {
            $notes[] = 'The calendar has no events, so no bookings were cancelled.';
        }

        if ($calendar->skipped !== []) {
            $reasons = [];

            foreach ($calendar->skipped as $reason => $count) {
                $reasons[] = $count.' '.self::SKIP_DESCRIPTIONS[$reason];
            }

            $notes[] = 'Skipped events: '.implode(', ', $reasons).'.';
        }

        if ($calendar->hasEventWithoutId) {
            $notes[] = 'Removed bookings were not cancelled because of events without a usable ID.';
        }

        if ($calendar->unknownTimezones > 0) {
            $notes[] = 'Events read in the property timezone because theirs is unknown: '
                .$calendar->unknownTimezones.'.';
        }

        return $notes === [] ? null : implode(' ', $notes);
    }
}
