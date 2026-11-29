<?php

namespace App\Http\Resources;

use App\Models\Registration;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A registration as seen by the organizer (attendee list, approvals).
 *
 * @mixin Registration
 */
final class OrganizerRegistrationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'reference' => $this->reference,
            'status' => $this->status->value,
            'name' => $this->name,
            'email' => $this->email,
            'phone' => $this->phone,
            'company' => $this->company,
            'jobTitle' => $this->job_title,
            'ticketType' => ['id' => $this->ticketType->id, 'name' => $this->ticketType->name],
            'hasAccount' => $this->user_id !== null,
            // public | invitation | guest
            'source' => match (true) {
                $this->host_registration_id !== null => 'guest',
                $this->invitation_id !== null => 'invitation',
                default => 'public',
            },
            'guestOf' => $this->whenLoaded('host', fn () => $this->host?->reference),
            // "VIP · B7" once seated
            'seat' => $this->whenLoaded('seatAssignment', fn () => $this->seatAssignment
                ? $this->seatAssignment->seat->section->name.' · '.$this->seatAssignment->seat->label
                : null),
            'checkedInAt' => $this->whenLoaded('checkIn', fn () => $this->checkIn?->created_at->toIso8601String()),
            'expiresAt' => $this->expires_at?->toIso8601String(),
            'confirmedAt' => $this->confirmed_at?->toIso8601String(),
            'decidedAt' => $this->decided_at?->toIso8601String(),
            'rejectionReason' => $this->rejection_reason,
            'cancelledAt' => $this->cancelled_at?->toIso8601String(),
            'createdAt' => $this->created_at?->toIso8601String(),
        ];
    }
}
