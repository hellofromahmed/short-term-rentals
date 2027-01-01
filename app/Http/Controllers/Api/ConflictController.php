<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\ListConflictsRequest;
use App\Http\Resources\ConflictResource;
use App\Http\Resources\ListCollection;
use App\Models\Booking;
use App\Models\Conflict;
use App\Models\Property;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

class ConflictController extends Controller
{
    /**
     * Both bookings of a pair belong to one property, so the first one scopes the list.
     */
    public function index(ListConflictsRequest $request, Property $property): ListCollection
    {
        $status = $request->validated('status', 'open');
        $conflicts = Conflict::query()->whereIn('booking_a_id', $property->bookings()->select('bookings.id'));

        if ($status === 'open') {
            $today = CarbonImmutable::now($property->timezone)->toDateString();
            /** @param Builder<Booking> $booking */
            $upcoming = fn (Builder $booking) => $booking->upcoming($today);

            $conflicts->whereNull('resolved_at')
                ->whereHas('bookingA', $upcoming)
                ->whereHas('bookingB', $upcoming);
        } elseif ($status === 'resolved') {
            $conflicts->whereNotNull('resolved_at');
        }

        $columns = 'id,feed_id,starts_on,ends_on,cancelled_at,created_at,updated_at';
        $page = $conflicts->with(["bookingA:{$columns}", "bookingB:{$columns}"])->orderBy('id')->simplePaginate(50);

        // A booking deleted since the first query took its conflicts with it, so they are left out.
        $page->setCollection($page->getCollection()
            ->filter(fn (Conflict $conflict): bool => $conflict->bookingA !== null && $conflict->bookingB !== null)
            ->values());

        return ConflictResource::collection($page->appends($request->safe()->only('status')));
    }
}
