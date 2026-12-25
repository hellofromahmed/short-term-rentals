<?php

namespace App\Conflicts;

use App\Models\Conflict;
use App\Models\Property;
use Carbon\CarbonImmutable;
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
 */
class ConflictDetector
{
    /** Feeds are untrusted, and two large ones could overlap in millions of pairs. */
    private const MAX_OPEN_CONFLICTS = 1000;

    private const CHUNK_SIZE = 500;

    public function detect(int $propertyId): void
    {
        $capped = DB::transaction(fn (): bool => $this->reconcile($propertyId), attempts: 3);

        if ($capped) {
            Log::warning('A property has too many conflicts to record them all.', ['property_id' => $propertyId]);
        }
    }

    /**
     * Runs inside a transaction. The property row is locked before anything else is read, so two
     * runs for one property happen one after the other and the later one sees what the first wrote.
     *
     * @return bool whether pairs were left unrecorded because of the cap
     */
    private function reconcile(int $propertyId): bool
    {
        $property = Property::query()->lockForUpdate()->find($propertyId);

        if ($property === null) {
            return false;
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

        return $capped;
    }

    /**
     * Plain rows, so the casts do not apply: the dates are `Y-m-d` strings.
     *
     * @return Collection<int, stdClass> ordered by start date
     */
    private function activeBookings(Property $property): Collection
    {
        $today = CarbonImmutable::now($property->timezone)->toDateString();

        return $property->bookings()
            ->whereNull('bookings.cancelled_at')
            ->where('bookings.ends_on', '>', $today)
            ->orderBy('bookings.starts_on')
            ->orderBy('bookings.id')
            ->toBase()
            ->get(['bookings.id', 'feed_id', 'starts_on', 'ends_on']);
    }

    /**
     * Resolves every open conflict that no longer holds. The cap never limits this.
     *
     * @param  Collection<int, stdClass>  $active  keyed by booking ID
     * @return array<string, true> the pairs that stay open, keyed as `a:b`
     */
    private function resolveFalseConflicts(Property $property, Collection $active): array
    {
        $rows = Conflict::query()
            ->whereNull('resolved_at')
            ->whereIn('booking_a_id', $property->bookings()->select('bookings.id'))
            ->toBase()
            ->get(['id', 'booking_a_id', 'booking_b_id']);

        $open = [];
        $resolved = [];

        foreach ($rows as $row) {
            $a = $active->get($row->booking_a_id);
            $b = $active->get($row->booking_b_id);

            if ($a !== null && $b !== null && $this->conflicts($a, $b)) {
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
     * Compares each booking only with later ones that start before it ends.
     *
     * @param  list<stdClass>  $bookings  ordered by start date
     * @return iterable<array{int, int}> booking IDs, the lower one first
     */
    private function conflictingPairs(array $bookings): iterable
    {
        foreach ($bookings as $index => $booking) {
            for (
                $next = $index + 1;
                isset($bookings[$next]) && $bookings[$next]->starts_on < $booking->ends_on;
                $next++
            ) {
                $other = $bookings[$next];

                if ($this->conflicts($booking, $other)) {
                    yield [min($booking->id, $other->id), max($booking->id, $other->id)];
                }
            }
        }
    }

    /**
     * `ends_on` is the checkout day, so a stay may start on it. Sites that import each other's
     * calendars repeat a stay with the same dates, so those are not a conflict.
     */
    private function conflicts(stdClass $a, stdClass $b): bool
    {
        return $a->feed_id !== $b->feed_id
            && $a->starts_on < $b->ends_on
            && $b->starts_on < $a->ends_on
            && ($a->starts_on !== $b->starts_on || $a->ends_on !== $b->ends_on);
    }
}
