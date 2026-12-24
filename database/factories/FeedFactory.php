<?php

namespace Database\Factories;

use App\Models\Feed;
use App\Models\Property;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Feed>
 */
class FeedFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'property_id' => Property::factory(),
            'url' => 'https://calendar.example.test/'.fake()->uuid().'.ics',
        ];
    }
}
