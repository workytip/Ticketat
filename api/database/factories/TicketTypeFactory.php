<?php

namespace Database\Factories;

use App\Models\Event;
use App\Models\TicketType;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TicketType>
 */
class TicketTypeFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'event_id' => Event::factory(),
            // Unique per event in the database; a number keeps it unique for any number of rows
            // (a unique pick among 6 names ran out after 6 ticket types).
            'name' => fake()->randomElement(['Attendee', 'VIP', 'Student', 'Press', 'Speaker', 'Partner']).' '.fake()->unique()->numberBetween(1, 1_000_000),
            'price' => 150000,
            'capacity' => 100,
            'requires_approval' => false,
            'sort_order' => 1,
        ];
    }
}
