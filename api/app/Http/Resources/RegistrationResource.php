<?php

namespace App\Http\Resources;

use App\Models\Registration;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A registration as seen by the attendee.
 *
 * @mixin Registration
 */
final class RegistrationResource extends JsonResource
{
    /**
     * Only in the registration response: the guest management token (also in every email link).
     */
    public ?string $manageToken = null;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'reference' => $this->reference,
            'status' => $this->status->value,
            'attendee' => [
                'name' => $this->name,
                'email' => $this->email,
                'phone' => $this->phone,
                'company' => $this->company,
                'jobTitle' => $this->job_title,
            ],
            'event' => [
                'title' => $this->event->title,
                'slug' => $this->event->slug,
                'startsAt' => $this->event->starts_at->toIso8601String(),
                'endsAt' => $this->event->ends_at->toIso8601String(),
                'refundDeadline' => $this->event->refund_deadline?->toIso8601String(),
                'timezone' => $this->event->timezone,
                'seatingMode' => $this->event->seating_mode->value,
            ],
            'ticketType' => [
                'name' => $this->ticketType->name,
                'price' => $this->ticketType->price,
                'currency' => $this->event->currency,
            ],
            // awaiting_payment: pay before this time or the spot is released
            'expiresAt' => $this->expires_at?->toIso8601String(),
            'confirmedAt' => $this->confirmed_at?->toIso8601String(),
            // Invitees: the guests registered with them
            'guests' => $this->whenLoaded('guests', fn () => $this->guests->map(fn ($guest) => [
                'reference' => $guest->reference,
                'name' => $guest->name,
                'email' => $guest->email,
                'status' => $guest->status->value,
            ])->all()),
            'manageToken' => $this->when($this->manageToken !== null, fn () => $this->manageToken),
            'createdAt' => $this->created_at?->toIso8601String(),
        ];
    }
}
