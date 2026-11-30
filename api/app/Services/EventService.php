<?php

namespace App\Services;

use App\Actions\Event\CreateEvent;
use App\Exceptions\Event\EventAlreadyPublishedException;
use App\Models\Event;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Events of the current organization (tenant-scoped by OrganizationScope).
 */
final class EventService
{
    /**
     * @return Collection<int, Event>
     */
    public function list(): Collection
    {
        return Event::query()
            ->with('venue')
            ->withCount('ticketTypes')
            ->orderBy('starts_at')
            ->get();
    }

    public function load(Event $event): Event
    {
        return $event->load(['venue', 'ticketTypes.sections']);
    }

    /**
     * Mode, venue and currency changes after publishing are rejected by UpdateEventRequest.
     *
     * @param  array<string, mixed>  $data
     */
    public function update(Event $event, array $data): Event
    {
        foreach (['starts_at', 'ends_at', 'refund_deadline'] as $field) {
            if (isset($data[$field])) {
                $data[$field] = CreateEvent::toUtc($data[$field]);
            }
        }

        if (isset($data['currency'])) {
            $data['currency'] = strtoupper($data['currency']);
        }

        // With its outbox row (EventObserver), or not at all
        DB::transaction(fn () => $event->update($data));

        return $this->load($event);
    }

    /**
     * @throws EventAlreadyPublishedException
     */
    public function delete(Event $event): void
    {
        if ($event->isPublished()) {
            throw new EventAlreadyPublishedException;
        }

        $event->delete();
    }
}
