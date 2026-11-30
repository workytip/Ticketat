<?php

namespace App\Console\Commands;

use App\Models\Event;
use App\Models\Registration;
use App\Services\Integration\Outbox;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Records the current state of events and registrations as integration events, so a
 * consumer that starts late (a new service, an emptied database, a trimmed stream)
 * catches up. Safe to repeat: events carry full state and consumers keep the newest.
 */
final class SnapshotOutbox extends Command
{
    protected $signature = 'outbox:snapshot {--event= : Only this event id}';

    protected $description = 'Record the current state of events and registrations for other services';

    public function handle(Outbox $outbox): int
    {
        $events = Event::withoutGlobalScopes()->when($this->option('event'), fn ($q, $id) => $q->whereKey($id))->orderBy('id')->get();
        $registrations = 0;

        foreach ($events as $event) {
            DB::transaction(fn () => $outbox->eventChanged($event));

            Registration::withoutGlobalScopes()->where('event_id', $event->id)->orderBy('id')
                ->with(['event', 'ticketType', 'host', 'seatAssignment.seat.section'])
                ->chunkById(500, function ($chunk) use ($outbox, &$registrations) {
                    DB::transaction(fn () => $chunk->each(fn (Registration $registration) => $outbox->registrationChanged($registration)));
                    $registrations += $chunk->count();
                });
        }

        $this->components->info("Recorded {$events->count()} event(s) and {$registrations} registration(s). outbox:relay publishes them.");

        return self::SUCCESS;
    }
}
