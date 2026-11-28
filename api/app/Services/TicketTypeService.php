<?php

namespace App\Services;

use App\Models\Event;
use App\Models\TicketType;
use Illuminate\Support\Facades\DB;

/**
 * Ticket types of an event. Validation (sections of the event's venue, capacity vs seats)
 * happens in the form requests.
 */
final class TicketTypeService
{
    /**
     * @param  array{name: string, price: int, capacity: int, requires_approval?: bool, section_ids?: list<int>}  $data
     */
    public function create(Event $event, array $data): TicketType
    {
        return DB::transaction(function () use ($event, $data): TicketType {
            $ticketType = $event->ticketTypes()->create([
                'name' => $data['name'],
                'price' => $data['price'],
                'capacity' => $data['capacity'],
                'requires_approval' => $data['requires_approval'] ?? false,
                'sort_order' => (int) $event->ticketTypes()->max('sort_order') + 1,
            ]);

            $ticketType->sections()->sync($data['section_ids'] ?? []);

            return $ticketType->load('sections');
        });
    }

    /**
     * @param  array{name?: string, price?: int, capacity?: int, requires_approval?: bool, section_ids?: list<int>}  $data
     */
    public function update(TicketType $ticketType, array $data): TicketType
    {
        return DB::transaction(function () use ($ticketType, $data): TicketType {
            $sectionIds = $data['section_ids'] ?? null;
            unset($data['section_ids']);

            $ticketType->update($data);

            if ($sectionIds !== null) {
                $ticketType->sections()->sync($sectionIds);
            }

            return $ticketType->load('sections');
        });
    }

    public function delete(TicketType $ticketType): void
    {
        $ticketType->delete();
    }
}
