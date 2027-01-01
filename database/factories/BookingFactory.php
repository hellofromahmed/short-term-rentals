<?php

namespace Database\Factories;

use App\Models\Booking;
use App\Models\Feed;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Booking>
 */
class BookingFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'feed_id' => Feed::factory(),
            'uid' => fake()->uuid().'@example.test',
            'starts_on' => fake()->dateTimeBetween('+1 day', '+1 year')->format('Y-m-d'),
            'ends_on' => fn (array $attributes): CarbonImmutable => CarbonImmutable::parse($attributes['starts_on'])
                ->addDays(fake()->numberBetween(1, 14)),
        ];
    }
}
