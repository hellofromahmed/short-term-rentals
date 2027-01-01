<?php

namespace Database\Factories;

use App\Models\Property;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Property>
 */
class PropertyFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->words(2, true),
            'timezone' => fake()->timezone(),
            'email' => fake()->userName().'@example.com',
        ];
    }

    /**
     * A property whose host has given no address, so it is sent nothing.
     */
    public function withoutEmail(): static
    {
        return $this->state(['email' => null]);
    }
}
