<?php

namespace Database\Factories;

use App\Enums\EventAccessMode;
use App\Enums\EventStatus;
use App\Enums\SeatingMode;
use App\Models\Event;
use App\Models\Venue;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Event>
 */
class EventFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $title = fake()->unique()->catchPhrase().' Summit';
        $startsAt = now()->addMonth()->setTime(9, 0)->toImmutable();

        return [
            // venue_id first: organization_id is read from the venue, so both always match
            'venue_id' => Venue::factory(),
            'organization_id' => fn (array $attributes) => Venue::withoutGlobalScopes()->find($attributes['venue_id'])->organization_id,
            'title' => $title,
            'slug' => Str::slug($title),
            'description' => fake()->paragraph(),
            'access_mode' => EventAccessMode::Public,
            'seating_mode' => SeatingMode::Open,
            'currency' => 'EGP',
            'starts_at' => $startsAt,
            'ends_at' => $startsAt->addHours(8),
            'timezone' => 'Africa/Cairo',
            'status' => EventStatus::Draft,
        ];
    }

    public function published(): static
    {
        return $this->state(['status' => EventStatus::Published, 'published_at' => now()]);
    }

    public function draft(): static
    {
        return $this->state(['status' => EventStatus::Draft, 'published_at' => null]);
    }

    public function inviteOnly(): static
    {
        return $this->published()->state(['access_mode' => EventAccessMode::InviteOnly]);
    }
}
