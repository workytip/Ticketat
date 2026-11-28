<?php

namespace Database\Factories;

use App\Enums\InvitationStatus;
use App\Models\Invitation;
use App\Models\TicketType;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Invitation>
 *
 * The plain token is "token-{email}" unless given: Invitation::factory()->withToken('abc').
 */
class InvitationFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'ticket_type_id' => TicketType::factory(),
            'event_id' => fn (array $a) => TicketType::find($a['ticket_type_id'])->event_id,
            'organization_id' => fn (array $a) => TicketType::find($a['ticket_type_id'])->event->organization_id,
            'guest_allowance' => 0,
            'email' => fake()->unique()->safeEmail(),
            'name' => fake()->name(),
            'token_hash' => fn (array $a) => Invitation::hashToken('token-'.$a['email']),
            'status' => InvitationStatus::Pending,
            'expires_at' => now()->addWeek(),
            'sent_at' => now(),
        ];
    }

    public function withToken(string $token): static
    {
        return $this->state(['token_hash' => Invitation::hashToken($token)]);
    }

    public function status(InvitationStatus $status): static
    {
        return $this->state(['status' => $status, 'responded_at' => now()]);
    }

    public function expired(): static
    {
        return $this->state(['expires_at' => now()->subMinute()]);
    }
}
