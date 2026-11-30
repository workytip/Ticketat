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

        DB::transaction(fn () => $event->update(['status' => EventStatus::Published, 'published_at' => now()]));

        return $event;
    }

    /**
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
