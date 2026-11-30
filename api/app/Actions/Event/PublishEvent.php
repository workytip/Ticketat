<?php

namespace App\Actions\Event;

use App\Enums\EventStatus;
use App\Exceptions\Event\EventNotPublishableException;
use App\Models\Event;
use Illuminate\Support\Facades\DB;

/**
 * Publishes an event once it can take registrations.
 * Publishing again is harmless: an already published event is returned unchanged.
 */
final class PublishEvent
{
    /**
     * @throws EventNotPublishableException with every missing requirement
     */
    public function handle(Event $event): Event
    {
        if ($event->isPublished()) {
            return $event;
        }

        $reasons = $this->problems($event->load('ticketTypes.sections'));

        if ($reasons !== []) {
            throw new EventNotPublishableException($reasons);
        }

        // A transaction around a single update: EventObserver writes event.changed to the
        // outbox during this update, and both must be committed together (ADR 0006)
        DB::transaction(fn () => $event->update(['status' => EventStatus::Published, 'published_at' => now()]));

        return $event;
    }

    /**
     * Everything that stops publishing, all at once (not just the first problem), so the
     * organizer can fix them in one go: no ticket types, already started, or (for seated
     * events) a ticket type not linked to any section.
     *
     * @return list<string>
     */
    private function problems(Event $event): array
    {
        $reasons = [];

        if ($event->ticketTypes->isEmpty()) {
            $reasons[] = __('events.reason_no_ticket_types');
        }

        if ($event->starts_at->isPast()) {
            $reasons[] = __('events.reason_started');
        }

        if ($event->seating_mode->usesSeats()) {
            foreach ($event->ticketTypes as $ticketType) {
                if ($ticketType->sections->isEmpty()) {
                    $reasons[] = __('events.reason_no_sections', ['name' => $ticketType->name]);
                }
            }
        }

        return $reasons;
    }
}
