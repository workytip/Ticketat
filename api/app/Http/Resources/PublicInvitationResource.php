<?php

namespace App\Http\Resources;

use App\Models\Invitation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * What the invitee sees when opening the link.
 *
 * @mixin Invitation
 */
final class PublicInvitationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $event = $this->event;

        return [
            'status' => $this->displayStatus(),
            'name' => $this->name,
            'email' => $this->email,
            'guestAllowance' => $this->guest_allowance,
            'expiresAt' => $this->expires_at->toIso8601String(),
            'event' => [
                'title' => $event->title,
                'description' => $event->description,
                'seatingMode' => $event->seating_mode->value,
                'startsAt' => $event->starts_at->toIso8601String(),
                'endsAt' => $event->ends_at->toIso8601String(),
                'timezone' => $event->timezone,
                'organizer' => $event->organization->name,
                'venue' => ['name' => $event->venue->name, 'address' => $event->venue->address, 'city' => $event->venue->city],
            ],
            'ticketType' => ['name' => $this->ticketType->name, 'price' => $this->ticketType->price, 'currency' => $event->currency],
            'guestTicketType' => ['name' => $this->guestTicketType?->name ?? $this->ticketType->name],
            // After accepting: the registration created for the invitee
            'registrationReference' => $this->hostRegistration?->reference,
        ];
    }
}
