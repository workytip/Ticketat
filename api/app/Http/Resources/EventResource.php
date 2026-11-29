<?php

namespace App\Http\Resources;

use App\Models\Event;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An event as seen by its organization.
 *
 * Times are UTC (ISO 8601); `timezone` is the event's local zone for display.
 *
 * @mixin Event
 */
final class EventResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'slug' => $this->slug,
            'description' => $this->description,
            'status' => $this->status->value,
            'accessMode' => $this->access_mode->value,
            'seatingMode' => $this->seating_mode->value,
            'currency' => $this->currency,
            'startsAt' => $this->starts_at->toIso8601String(),
            'endsAt' => $this->ends_at->toIso8601String(),
            // Cancel before this time for an automatic full refund (null = no automatic refunds)
            'refundDeadline' => $this->refund_deadline?->toIso8601String(),
            'timezone' => $this->timezone,
            'publishedAt' => $this->published_at?->toIso8601String(),
            'venue' => $this->whenLoaded('venue', fn () => [
                'id' => $this->venue->id,
                'name' => $this->venue->name,
                'city' => $this->venue->city,
            ]),
            'ticketTypeCount' => $this->whenCounted('ticketTypes'),
            'ticketTypes' => TicketTypeResource::collection($this->whenLoaded('ticketTypes')),
            'createdAt' => $this->created_at?->toIso8601String(),
        ];
    }
}
