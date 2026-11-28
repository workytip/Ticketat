<?php

namespace Database\Factories;

use App\Enums\RegistrationStatus;
use App\Models\Registration;
use App\Models\TicketType;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Registration>
 */
class RegistrationFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            // ticket_type_id first: event and organization are read from it
            'ticket_type_id' => TicketType::factory(),
            'event_id' => fn (array $a) => TicketType::find($a['ticket_type_id'])->event_id,
            'organization_id' => fn (array $a) => TicketType::find($a['ticket_type_id'])->event()->withoutGlobalScopes()->first()->organization_id,
            'reference' => 'TK-'.Str::upper(Str::random(8)),
            'access_token' => Str::random(40),
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'company' => fake()->company(),
            'job_title' => fake()->jobTitle(),
            'status' => RegistrationStatus::Confirmed,
            'confirmed_at' => now(),
        ];
    }

    public function status(RegistrationStatus $status): static
    {
        return $this->state(fn () => [
            'status' => $status,
            'confirmed_at' => $status === RegistrationStatus::Confirmed ? now() : null,
            'expires_at' => $status === RegistrationStatus::AwaitingPayment ? now()->addMinutes(15) : null,
        ]);
    }
}
