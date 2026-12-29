<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\ListBookingsRequest;
use App\Http\Resources\BookingResource;
use App\Http\Resources\ListCollection;
use App\Models\Property;
use Carbon\CarbonImmutable;

class BookingController extends Controller
{
    public function index(ListBookingsRequest $request, Property $property): ListCollection
    {
        $bookings = $property->bookings();

        if ($request->validated('status', 'upcoming') === 'upcoming') {
            $bookings->upcoming(CarbonImmutable::now($property->timezone)->toDateString());
        }

        // The relation joins `feeds`, so the columns need their table.
        $page = $bookings->orderBy('bookings.starts_on')->orderBy('bookings.id')->simplePaginate(50, [
            'bookings.id',
            'bookings.feed_id',
            'bookings.starts_on',
            'bookings.ends_on',
            'bookings.cancelled_at',
            'bookings.created_at',
            'bookings.updated_at',
        ]);

        return BookingResource::collection($page->appends($request->safe()->only('status')));
    }
}
