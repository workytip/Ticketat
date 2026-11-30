<?php

namespace App\Observers;

use App\Models\Event;
use App\Services\Integration\Outbox;

/**
 * Tells other services when an event changes in a way they care about (the check-in
 * service needs the times and status). Callers save events inside a transaction, so the
 * outbox row commits with the change.
 */
final class EventObserver
{
    /**
     * Fields that are in the event.changed payload (the check-in window is computed from
     * starts_at and ends_at). A new description or cover image is not sent.
     */
    private const SHARED = ['title', 'status', 'starts_at', 'ends_at', 'timezone'];

    public function __construct(private readonly Outbox $outbox) {}

    public function created(Event $event): void
    {
        $this->outbox->eventChanged($event);
    }

    public function updated(Event $event): void
    {
        if ($event->wasChanged(self::SHARED)) {
            $this->outbox->eventChanged($event);
        }
    }
}
