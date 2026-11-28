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
            'name' => fake()->unique()->randomElement(['Attendee', 'VIP', 'Student', 'Press', 'Speaker', 'Partner']),
            'price' => 150000,
            'capacity' => 100,
            'requires_approval' => false,
            'sort_order' => 1,
        ];
    }
}
