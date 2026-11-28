<?php

namespace App\Http\Resources;

use App\Models\TicketType;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin TicketType
 */
final class TicketTypeResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            // Minor units of the event currency: 150000 = EGP 1,500.00
            'price' => $this->price,
            'isFree' => $this->isFree(),
            'capacity' => $this->capacity,
            'requiresApproval' => $this->requires_approval,
            'sectionIds' => $this->whenLoaded('sections', fn () => $this->sections->pluck('id')->all()),
        ];
    }
}
