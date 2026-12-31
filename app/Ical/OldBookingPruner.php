<?php

namespace App\Ical;

use App\Models\Booking;
use App\Models\Conflict;
use App\Models\Feed;
use App\Models\Property;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PDOException;
use Throwable;

/**
 * Keeps about 10,000 cancelled or past bookings for each feed, and deletes the rest for good.
 *
 * It runs after an import has committed, in a short transaction of its own, and removes a limited
 * batch, so a large backlog takes several syncs. A booking the calendar still lists, one in an open
 * conflict and an active upcoming one are never removed. Cancelled bookings go first, then past
 * ones, the earliest checkout first in each. Their resolved conflicts go with them.
 */
class OldBookingPruner
{
    private const MAX_OLD_BOOKINGS = 10000;

    private const MAX_BOOKINGS_PER_RUN = 5000;

    private const MAX_CONFLICTS_PER_RUN = 20000;

    private const CHUNK_SIZE = 500;

    /** MySQL's error for a `nowait` lock that another transaction holds. */
    private const LOCK_HELD_ERROR = 3572;

    /**
     * Never throws: the import stands, and the next successful sync tries again.
     *
     * `$syncedAt` is `last_synced_at` as the import stored it. A newer import changes it, and this
     * run then does nothing. It is stored to the second, so two imports within one second pass the
     * check: the older run could then remove an old booking that only the newer calendar lists.
     *
     * @param  list<string>  $presentUids  every usable UID in the calendar just imported
     */
    public function prune(
        int $feedId,
        int $propertyId,
        string $urlHash,
        string $syncedAt,
        #[\SensitiveParameter] array $presentUids,
    ): void {
        // An empty calendar, or one with no usable ID, proves nothing about which bookings are gone.
        if (! array_any($presentUids, fn (string $uid): bool => strlen($uid) <= CalendarParser::MAX_UID_BYTES)) {
            return;
        }

        try {
            // One attempt: whatever it could not do is left for the next sync.
            DB::transaction(function () use ($feedId, $propertyId, $urlHash, $syncedAt, $presentUids): void {
                $this->removeBatch($feedId, $propertyId, $urlHash, $syncedAt, $presentUids);
            });
        } catch (Throwable $exception) {
            try {
                $this->logSkippedRun($feedId, $exception);
            } catch (Throwable) {
                // A log that cannot be written must not fail the sync either.
            }
        }
    }

    /**
     * Never the message or the object: a query failure holds UIDs. The two error codes hold neither.
     */
    private function logSkippedRun(int $feedId, Throwable $exception): void
    {
        [$sqlState, $driverCode] = ($exception instanceof PDOException ? $exception->errorInfo : null) ?? [null, null];

        // Conflict detection holds the property, which is expected.
        if ($driverCode === self::LOCK_HELD_ERROR) {
            Log::info('Old bookings were not removed: the property is locked.', ['feed_id' => $feedId]);

            return;
        }

        Log::warning('Old bookings were not removed.', [
            'feed_id' => $feedId,
            'exception' => $exception::class,
            'sqlstate' => $sqlState,
            'driver_code' => $driverCode,
            'file' => $exception->getFile(),
            'line' => $exception->getLine(),
        ]);
    }

    /**
     * Runs inside a transaction. The property is locked first, as conflict detection locks it, so no
     * conflict appears while bookings are chosen. It does not wait for that lock: if detection holds
     * it, this run is given up.
     *
     * @param  list<string>  $presentUids
     */
    private function removeBatch(
        int $feedId,
        int $propertyId,
        string $urlHash,
        string $syncedAt,
        #[\SensitiveParameter] array $presentUids,
    ): void {
        $property = Property::query()->lock('for update nowait')->find($propertyId);

        if ($property === null) {
            return;
        }

        $feed = Feed::query()->lockForUpdate()->find($feedId);

        if (
            $feed === null
            || $feed->url_hash !== $urlHash
            || $feed->getRawOriginal('last_synced_at') !== $syncedAt
        ) {
            return;
        }

        $today = CarbonImmutable::now($property->timezone)->toDateString();
        $old = fn () => $feed->bookings()->where(
            fn ($query) => $query->whereNotNull('cancelled_at')->orWhere('ends_on', '<=', $today),
        );

        $excess = $old()->count() - self::MAX_OLD_BOOKINGS;

        if ($excess <= 0) {
            return;
        }

        $candidates = $old()
            ->whereNotIn('uid', $presentUids)
            ->whereNotIn('id', $this->bookingsInOpenConflicts($property))
            // False sorts first: cancelled bookings, then past ones.
            ->orderByRaw('cancelled_at is null')
            ->orderBy('ends_on')
            ->orderBy('id')
            ->limit(min($excess, self::MAX_BOOKINGS_PER_RUN))
            ->pluck('id')
            ->all();

        $this->remove($candidates);
    }

    /**
     * @return list<int> both sides of every open conflict of the property
     */
    private function bookingsInOpenConflicts(Property $property): array
    {
        return Conflict::query()
            ->whereNull('resolved_at')
            ->whereIn('booking_a_id', $property->bookings()->select('bookings.id'))
            ->toBase()
            ->get(['booking_a_id', 'booking_b_id'])
            ->flatMap(fn (object $conflict): array => [$conflict->booking_a_id, $conflict->booking_b_id])
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Removes the candidates, in order, as far as their conflicts fit in one run. It stops at the
     * first that does not fit: that one loses some of its conflicts and stays, so that a later run
     * can remove it.
     *
     * @param  list<int>  $candidates  none of them in an open conflict
     */
    private function remove(array $candidates): void
    {
        $budget = self::MAX_CONFLICTS_PER_RUN;
        $removable = [];
        $tooLarge = null;

        foreach (array_chunk($candidates, self::CHUNK_SIZE) as $chunk) {
            $counts = $this->conflictCounts($chunk);

            foreach ($chunk as $id) {
                $count = $counts[$id] ?? 0;

                if ($count > $budget) {
                    $tooLarge = $id;

                    break 2;
                }

                $budget -= $count;
                $removable[] = $id;
            }
        }

        // Their conflicts go by the cascade, which finds them by index. Do not delete those by booking
        // ID here: when few or none of the IDs have rows, MySQL can scan the whole table for it.
        foreach (array_chunk($removable, self::CHUNK_SIZE) as $ids) {
            Booking::query()->whereKey($ids)->delete();
        }

        if ($tooLarge !== null && $budget > 0) {
            $conflictIds = Conflict::query()
                ->where(fn ($query) => $query->where('booking_a_id', $tooLarge)->orWhere('booking_b_id', $tooLarge))
                ->limit($budget)
                ->pluck('id')
                ->all();

            foreach (array_chunk($conflictIds, self::CHUNK_SIZE) as $ids) {
                Conflict::query()->whereKey($ids)->delete();
            }
        }
    }

    /**
     * A conflict between two of the bookings counts for both, so a run never removes more than its
     * limit.
     *
     * @param  list<int>  $bookingIds
     * @return array<int, int> the number of conflicts, keyed by booking ID
     */
    private function conflictCounts(array $bookingIds): array
    {
        $counts = [];

        foreach (['booking_a_id', 'booking_b_id'] as $column) {
            $rows = Conflict::query()
                ->whereIn($column, $bookingIds)
                ->groupBy($column)
                ->toBase()
                ->selectRaw("{$column} as booking_id, count(*) as total")
                ->get();

            foreach ($rows as $row) {
                $counts[$row->booking_id] = ($counts[$row->booking_id] ?? 0) + (int) $row->total;
            }
        }

        return $counts;
    }
}
