<?php

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Seats became taken or free at an event. Every open seat map updates live.
 *
 * Public channel on purpose: the payload is seat ids only, never who sits there.
 * Dispatched after commit, so clients never see a seat that was rolled back.
 */
final class SeatsChanged implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    use Dispatchable, SerializesModels;

    /**
     * @param  list<int>  $taken
     * @param  list<int>  $released
     */
    public function __construct(
        public readonly int $eventId,
        public readonly array $taken = [],
        public readonly array $released = [],
    ) {}

    public function broadcastOn(): Channel
    {
        return new Channel("events.{$this->eventId}.seats");
    }

    public function broadcastAs(): string
    {
        return 'seats.changed';
    }

    /**
     * @return array{taken: list<int>, released: list<int>}
     */
    public function broadcastWith(): array
    {
        return ['taken' => $this->taken, 'released' => $this->released];
    }
}
