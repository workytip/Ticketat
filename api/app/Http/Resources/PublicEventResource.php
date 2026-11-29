<?php

namespace App\Http\Resources;

use App\Models\Event;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An event as seen by the public: no internal status or ids of other tenants' data.
 *
 * @mixin Event
 */
final class PublicEventResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'title' => $this->title,
            'slug' => $this->slug,
            'description' => $this->description,
            'seatingMode' => $this->seating_mode->value,
            'currency' => $this->currency,
            'startsAt' => $this->starts_at->toIso8601String(),
            'endsAt' => $this->ends_at->toIso8601String(),
            // Cancel before this time for an automatic full refund (null = no automatic refunds)
            'refundDeadline' => $this->refund_deadline?->toIso8601String(),
            'timezone' => $this->timezone,
            'organizer' => [
                'name' => $this->organization->name,
                'slug' => $this->organization->slug,
            ],
            'venue' => [
                'name' => $this->venue->name,
                'address' => $this->venue->address,
                'city' => $this->venue->city,
                'sections' => $this->when(
                    $this->venue->relationLoaded('sections'),
                    fn () => $this->venue->sections->map(fn ($section) => ['id' => $section->id, 'name' => $section->name])->all(),
                ),
            ],
            'ticketTypes' => TicketTypeResource::collection($this->ticketTypes),
        ];
    }
}
