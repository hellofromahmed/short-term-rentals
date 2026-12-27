<?php

namespace App\Conflicts;

use App\Models\Booking;
use App\Models\Conflict;
use App\Models\Feed;
use App\Models\Property;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use stdClass;

/**
 * Makes the open conflicts of one property match its stored bookings. It works from what is stored,
 * not from what changed, so running it twice changes nothing.
 *
 * Two bookings conflict when both are active (not cancelled, ending after today in the property
 * timezone), they come from different feeds, their nights overlap and their dates are not the same.
 *
 * A property over the upcoming booking limit is not searched, but open conflicts that no longer
 * hold are still resolved. `checks_paused_at` says since when, so that the host can be told.
 */
class ConflictDetector
{
    /** Feeds are untrusted, and two large ones could overlap in millions of pairs. */
    public const MAX_OPEN_CONFLICTS = 1000;

    /** The search can slow down with the square of the bookings, and feeds are untrusted. */
    private const MAX_UPCOMING_BOOKINGS = 10000;

    private const CHUNK_SIZE = 500;

    public function detect(int $propertyId): void
    {
        $warning = DB::transaction(fn (): ?string => $this->reconcile($propertyId), attempts: 3);

        if ($warning !== null) {
            Log::warning($warning, ['property_id' => $propertyId]);
        }
    }

    public function isOverBookingLimit(Property $property): bool
    {
        // Counted before loading: the number of feeds, and so of bookings, is not limited.
        return $this->activeBookingsQuery($property)->count() > self::MAX_UPCOMING_BOOKINGS;
    }

    /**
     * Runs inside a transaction. The property row is locked before anything else is read, so two
     * runs for one property happen one after the other and the later one sees what the first wrote.
     *
     * @return string|null what to warn about, if a limit left conflicts unrecorded
     */
    private function reconcile(int $propertyId): ?string
    {
        $property = Property::query()->lockForUpdate()->find($propertyId);

        if ($property === null) {
            return null;
        }

        $overLimit = $this->isOverBookingLimit($property);
        $this->recordPause($property, $overLimit);

        if ($overLimit) {
            // Only the bookings in open conflicts. Judging them against part of the property's
            // bookings would resolve conflicts that still hold.
            $this->resolveFalseConflicts($property, $this->bookingsInOpenConflicts($property)->keyBy('id'));

            return 'A property has too many upcoming bookings to search for conflicts.';
        }

        $bookings = $this->activeBookings($property);
        $open = $this->resolveFalseConflicts($property, $bookings->keyBy('id'));

        $budget = self::MAX_OPEN_CONFLICTS - count($open);
        $pairs = [];
        $capped = false;

        foreach ($this->conflictingPairs($bookings->all()) as [$aId, $bId]) {
            if (isset($open["{$aId}:{$bId}"])) {
                continue;
            }

            if (count($pairs) >= $budget) {
                $capped = true;

                break;
            }

            $pairs[] = [
                'booking_a_id' => $aId,
                'booking_b_id' => $bId,
                'notified_at' => null,
                'resolved_at' => null,
            ];
        }

        // Inserts new pairs and re-opens resolved ones, without reading the resolved rows.
        foreach (array_chunk($pairs, self::CHUNK_SIZE) as $chunk) {
            Conflict::query()->upsert($chunk, ['booking_a_id', 'booking_b_id'], ['notified_at', 'resolved_at']);
        }

        return $capped ? 'A property has too many conflicts to record them all.' : null;
    }

    /**
     * Writes only on a change. Leaving the limit also forgets that the host was told, so going over
     * it again tells them again.
     */
    private function recordPause(Property $property, bool $paused): void
    {
        $changes = match (true) {
            $paused && $property->checks_paused_at === null => ['checks_paused_at' => now()],
            ! $paused && $property->checks_paused_at !== null => [
                'checks_paused_at' => null,
                'checks_paused_notified_at' => null,
            ],
            default => [],
        };

        if ($changes !== []) {
            // Through the base query, so that `updated_at` is left alone.
            Property::query()->whereKey($property->id)->toBase()->update($changes);
        }
    }

    /**
     * The upcoming bookings of a property that are not cancelled.
     *
     * @return HasManyThrough<Booking, Feed, Property>
     */
    private function activeBookingsQuery(Property $property): HasManyThrough
    {
        $today = CarbonImmutable::now($property->timezone)->toDateString();

        return $property->bookings()
            ->whereNull('bookings.cancelled_at')
            ->where('bookings.ends_on', '>', $today);
    }

    /**
     * Plain rows, so the casts do not apply: the dates are `Y-m-d` strings.
     *
     * @return Collection<int, stdClass> ordered by start date, then end date
     */
    private function activeBookings(Property $property): Collection
    {
        return $this->activeBookingsQuery($property)
            ->orderBy('bookings.starts_on')
            ->orderBy('bookings.ends_on')
            ->orderBy('bookings.id')
            ->toBase()
            ->get(['bookings.id', 'feed_id', 'starts_on', 'ends_on']);
    }

    /**
     * The active bookings named by open conflicts, so at most twice the conflict cap.
     *
     * @return Collection<int, stdClass>
     */
    private function bookingsInOpenConflicts(Property $property): Collection
    {
        $ids = $this->openConflicts($property)
            ->flatMap(fn (stdClass $conflict): array => [$conflict->booking_a_id, $conflict->booking_b_id])
            ->unique();

        return $this->activeBookingsQuery($property)
            ->whereIn('bookings.id', $ids->all())
            ->toBase()
            ->get(['bookings.id', 'feed_id', 'starts_on', 'ends_on']);
    }

    /**
     * @return Collection<int, stdClass> plain conflict rows
     */
    private function openConflicts(Property $property): Collection
    {
        return Conflict::query()
            ->whereNull('resolved_at')
            ->whereIn('booking_a_id', $property->bookings()->select('bookings.id'))
            ->toBase()
            ->get(['id', 'booking_a_id', 'booking_b_id']);
    }

    /**
     * Resolves every open conflict that no longer holds. The cap never limits this.
     *
     * @param  Collection<int, stdClass>  $active  keyed by booking ID
     * @return array<string, true> the pairs that stay open, keyed as `a:b`
     */
    private function resolveFalseConflicts(Property $property, Collection $active): array
    {
        $rows = $this->openConflicts($property);

        $open = [];
        $resolved = [];

        foreach ($rows as $row) {
            $a = $active->get($row->booking_a_id);
            $b = $active->get($row->booking_b_id);

            if ($a !== null && $b !== null && self::conflicts($a, $b)) {
                $open["{$row->booking_a_id}:{$row->booking_b_id}"] = true;
            } else {
                $resolved[] = $row->id;
            }
        }

        foreach (array_chunk($resolved, self::CHUNK_SIZE) as $ids) {
            Conflict::query()->whereKey($ids)->update(['resolved_at' => now()]);
        }

        return $open;
    }

    /**
     * Compares each booking only with later ones that start before it ends, and that have other
     * dates: stays with identical dates never conflict, and thousands could share them.
     *
     * @param  list<stdClass>  $bookings  ordered by start date, then end date
     * @return iterable<array{int, int}> booking IDs, the lower one first
     */
    private function conflictingPairs(array $bookings): iterable
    {
        // For each index, the first later one with other dates.
        $after = [];

        for ($index = count($bookings) - 1; $index >= 0; $index--) {
            $following = $bookings[$index + 1] ?? null;
            $sameDates = $following !== null
                && $following->starts_on === $bookings[$index]->starts_on
                && $following->ends_on === $bookings[$index]->ends_on;

            $after[$index] = $sameDates ? $after[$index + 1] : $index + 1;
        }

        foreach ($bookings as $index => $booking) {
            for (
                $next = $after[$index];
                isset($bookings[$next]) && $bookings[$next]->starts_on < $booking->ends_on;
                $next++
            ) {
                $other = $bookings[$next];

                if (self::conflicts($booking, $other)) {
                    yield [min($booking->id, $other->id), max($booking->id, $other->id)];
                }
            }
        }
    }

    /**
     * `ends_on` is the checkout day, so a stay may start on it. Sites that import each other's
     * calendars repeat a stay with the same dates, so those are not a conflict.
     *
     * Public so that the email asks the same question just before it is sent. Each row needs
     * `feed_id`, `starts_on` and `ends_on`, and the caller checks cancelled and ended stays.
     */
    public static function conflicts(stdClass $a, stdClass $b): bool
    {
        return $a->feed_id !== $b->feed_id
            && $a->starts_on < $b->ends_on
            && $b->starts_on < $a->ends_on
            && ($a->starts_on !== $b->starts_on || $a->ends_on !== $b->ends_on);
    }
}
