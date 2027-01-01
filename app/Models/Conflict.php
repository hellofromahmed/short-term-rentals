<?php

namespace App\Models;

use Database\Factories\ConflictFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Two bookings of one property that overlap. `booking_a_id` is the lower ID. It is open while
 * `resolved_at` is null, and is re-opened in the same row if the pair overlaps again.
 */
#[Fillable(['booking_a_id', 'booking_b_id', 'notified_at', 'resolved_at'])]
class Conflict extends Model
{
    /** @use HasFactory<ConflictFactory> */
    use HasFactory;

    /**
     * @return BelongsTo<Booking, $this>
     */
    public function bookingA(): BelongsTo
    {
        return $this->belongsTo(Booking::class, 'booking_a_id');
    }

    /**
     * @return BelongsTo<Booking, $this>
     */
    public function bookingB(): BelongsTo
    {
        return $this->belongsTo(Booking::class, 'booking_b_id');
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'notified_at' => 'datetime',
            'resolved_at' => 'datetime',
        ];
    }
}
