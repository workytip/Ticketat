<?php

namespace App\Http\Resources;

use App\Models\Invitation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An invitation as seen by the organizer.
 *
 * @mixin Invitation
 */
final class InvitationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'email' => $this->email,
            'name' => $this->name,
            // pending | accepted | declined | revoked | expired (pending past its deadline)
            'status' => $this->displayStatus(),
            'ticketTypeId' => $this->ticket_type_id,
            'guestTicketTypeId' => $this->guestTicketTypeId(),
            'guestAllowance' => $this->guest_allowance,
            'registrationReference' => $this->whenLoaded('hostRegistration', fn () => $this->hostRegistration?->reference),
            'expiresAt' => $this->expires_at->toIso8601String(),
            'sentAt' => $this->sent_at?->toIso8601String(),
            'respondedAt' => $this->responded_at?->toIso8601String(),
        ];
    }
}
