<?php

namespace App\Enums;

/**
 * Who decides where an attendee sits.
 */
enum SeatingMode: string
{
    /** Attendees pick seats on a live seat map. */
    case AttendeeChoice = 'attendee_choice';

    /** The organizer places each attendee (protocol seating). */
    case Assigned = 'assigned';

    /** No numbered seats: only the capacity of each ticket type counts. */
    case Open = 'open';

    public function usesSeats(): bool
    {
        return $this !== self::Open;
    }
}
