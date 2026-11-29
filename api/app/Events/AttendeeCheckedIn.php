<?php

namespace App\Events;

use App\Models\CheckIn;
use Illuminate\Broadcasting\PresenceChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Someone entered. Feeds the live check-in dashboard and every gate's screen.
 *
 * Presence channel (members only, see CheckInChannel): it carries attendee names,
 * and presence shows which staff are online at the gates.
 */
final class AttendeeCheckedIn implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    use Dispatchable, SerializesModels;

    /**
     * @param  array{checkedIn: int, expected: int}  $totals
     */
    public function __construct(public readonly CheckIn $checkIn, public readonly array $totals) {}

    public function broadcastOn(): PresenceChannel
    {
        return new PresenceChannel("check-ins.{$this->checkIn->event_id}");
    }

    public function broadcastAs(): string
    {
        return 'attendee.checked-in';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        $registration = $this->checkIn->registration;

        return [
            'reference' => $registration->reference,
            'name' => $registration->name,
            'company' => $registration->company,
            'ticketType' => $registration->ticketType->name,
            'gate' => $this->checkIn->gate,
            'checkedInAt' => $this->checkIn->created_at->toIso8601String(),
            'totals' => $this->totals,
        ];
    }
}
