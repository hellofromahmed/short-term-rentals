<?php

namespace App\Http\Resources;

use App\Models\Conflict;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Both bookings must be loaded.
 *
 * @mixin Conflict
 */
class ConflictResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'booking_a' => new BookingResource($this->bookingA),
            'booking_b' => new BookingResource($this->bookingB),
            'notified_at' => $this->notified_at,
            'resolved_at' => $this->resolved_at,
            'created_at' => $this->created_at,
        ];
    }

    protected static function newCollection($resource): ListCollection
    {
        return new ListCollection($resource, static::class);
    }
}
