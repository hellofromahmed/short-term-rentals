<?php

namespace Database\Factories;

use App\Models\Booking;
use App\Models\Conflict;
use App\Models\Feed;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Conflict>
 */
class ConflictFactory extends Factory
{
    /**
     * Define the model's default state: an open conflict between two feeds of one property. The
     * second booking is created after the first, so it has the higher ID.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'booking_a_id' => Booking::factory(),
            'booking_b_id' => function (array $attributes): Factory {
                $first = Booking::query()->findOrFail($attributes['booking_a_id']);

                return Booking::factory()
                    ->for(Feed::factory()->state(['property_id' => $first->feed->property_id]))
                    ->state([
                        'starts_on' => $first->starts_on,
                        'ends_on' => $first->ends_on->addDay(),
                    ]);
            },
        ];
    }
}
