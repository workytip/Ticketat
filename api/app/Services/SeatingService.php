<?php

namespace App\Services;

use App\Enums\RegistrationStatus;
use App\Events\SeatsChanged;
use App\Exceptions\Seating\RegistrationCannotSitException;
use App\Exceptions\Seating\SeatTakenException;
use App\Models\Event;
use App\Models\Registration;
use App\Models\Seat;
use App\Models\SeatAssignment;
use App\Models\Section;
use App\Models\User;
use App\Services\Integration\Outbox;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Seat maps and seat assignments (docs/api/seating.md).
 *
 * The data: a venue has sections ("Graduates", "Guests"), each with rows of seats. The
 * seats belong to the venue and are reused by every event held there. Who sits where in
 * one event is a separate table, seat_assignments (event_id, seat_id, registration_id):
 * a seat is "taken" in an event when it has an assignment for that event.
 *
 * Who calls this:
 * - SeatController (an attendee picks their own seat) and EventSeatController (the
 *   organizer seats people) call seatMap() and assign().
 * - RegistrationObserver calls release() when a registration is cancelled, rejected or
 *   expires, so its seat becomes free again.
 *
 * **Concurrency, the important part.** Two attendees can click the same seat at the same
 * moment. Checking "is it free?" and then inserting does not work: both requests check,
 * both see "free", both insert. Instead, the database decides: seat_assignments has a
 * unique index on (event_id, seat_id), so the second insert fails, whatever the timing
 * (ADR 0002). That failure rolls back the whole request and becomes a 409 "seat taken".
 * Measured (docs/api/seating.md): 20 attendees choosing the same seat at the same moment
 * got one 200 and nineteen 409s, and one row in the database.
 */
final class SeatingService
{
    public function __construct(private readonly Outbox $outbox) {}

    /**
     * The seat map of an event: sections, rows and seats, each marked taken or free.
     *
     * Built with two queries, not one per seat: the taken seat ids first, then every
     * section with its seats (eager loaded with with('seats')).
     *
     * @param  list<int>|null  $sectionIds  Limit to these sections (null = all sections of the venue).
     *                                      An attendee only sees the sections their ticket type allows.
     * @return list<array{id: int, name: string, rows: list<array{row: string, seats: list<array{id: int, number: int, label: string, taken: bool}>}>}>
     */
    public function seatMap(Event $event, ?array $sectionIds = null): array
    {
        // flip() turns [12, 15] into [12 => 0, 15 => 1], so "is seat 15 taken?" is a fast
        // key lookup (has(15)) instead of searching the list for every seat
        $taken = $event->seatAssignments()->pluck('seat_id')->flip();

        return Section::where('venue_id', $event->venue_id)
            ->when($sectionIds !== null, fn ($q) => $q->whereKey($sectionIds))
            ->orderBy('sort_order')
            ->with('seats')
            ->get()
            ->map(fn (Section $section) => [
                'id' => $section->id,
                'name' => $section->name,
                // Seats are stored flat (row "A", number 1); the map groups them into rows
                'rows' => $section->seats->groupBy('row')->map(fn ($seats, $row) => [
                    'row' => $row,
                    'seats' => $seats->map(fn (Seat $seat) => [
                        'id' => $seat->id,
                        'number' => $seat->number,
                        'label' => $seat->label,
                        'taken' => $taken->has($seat->id),
                    ])->values()->all(),
                ])->values()->all(),
            ])->all();
    }

    /**
     * Gives seats to registrations of one event (seat_id null = take the seat away).
     *
     * Several assignments are applied together, all or nothing: an organizer can swap two
     * people's seats in one request. Each registration's previous seat is released in the
     * same transaction, so a person never holds two seats.
     *
     * Steps: validate (outside the transaction, no locks needed) → in one transaction:
     * delete the old assignments, insert the new ones, record the outbox events → after
     * the commit, tell the live seat maps what changed.
     *
     * @param  list<array{registration: Registration, seat_id: int|null}>  $assignments
     * @param  User|null  $organizer  who seated them (null when attendees pick their own seat)
     *
     * @throws ValidationException|RegistrationCannotSitException|SeatTakenException
     */
    public function assign(Event $event, array $assignments, ?User $organizer = null): void
    {
        $this->validate($event, $assignments);

        // Filled inside the transaction, used after it for the live update. Passed to the
        // closure by reference (&) so the closure's changes are visible here.
        $released = [];
        $taken = [];

        try {
            DB::transaction(function () use ($event, $assignments, $organizer, &$released, &$taken): void {
                // 1. Free the seats these registrations had before
                $registrationIds = array_map(fn ($a) => $a['registration']->id, $assignments);
                $previous = SeatAssignment::whereIn('registration_id', $registrationIds)->get();
                $released = $previous->pluck('seat_id')->all();
                SeatAssignment::whereKey($previous->modelKeys())->delete();

                // 2. Take the new seats. If one is already taken in this event, the unique
                // index makes this insert throw, and the whole transaction is rolled back
                // (step 1 included): nobody loses their old seat because of a failed swap.
                foreach ($assignments as $assignment) {
                    if ($assignment['seat_id'] === null) {
                        continue;
                    }

                    SeatAssignment::create([
                        'event_id' => $event->id,
                        'seat_id' => $assignment['seat_id'],
                        'registration_id' => $assignment['registration']->id,
                        'assigned_by' => $organizer?->id,
                    ]);
                    $taken[] = $assignment['seat_id'];
                }

                // 3. The door shows the seat, so the check-in service must learn about it.
                // Written to the outbox inside this transaction: if the seats roll back,
                // the events roll back too (ADR 0006). unsetRelation() drops the cached
                // old seat, so the payload is built from the new one.
                foreach ($assignments as $assignment) {
                    $this->outbox->registrationChanged($assignment['registration']->unsetRelation('seatAssignment'));
                }
            });
        } catch (UniqueConstraintViolationException) {
            // Someone else got this seat a moment earlier: 409
            throw new SeatTakenException;
        }

        // Live seat maps (Reverb). A seat that was both released and taken in this request
        // (a person kept their seat, or two people swapped) did not change for the others.
        $this->broadcast($event->id, array_values(array_diff($taken, $released)), array_values(array_diff($released, $taken)));
    }

    /**
     * Frees the seats of registrations that stopped holding a spot (cancelled, rejected,
     * expired). Called by RegistrationObserver, inside the transaction that changed the
     * status, so the seat is freed exactly when the registration stops counting.
     *
     * @param  iterable<Registration>  $registrations
     */
    public function release(iterable $registrations): void
    {
        // Grouped by event: each event's seat map gets one live update
        foreach (collect($registrations)->groupBy('event_id') as $eventId => $group) {
            $assignments = SeatAssignment::whereIn('registration_id', $group->pluck('id'))->get();

            if ($assignments->isNotEmpty()) {
                SeatAssignment::whereKey($assignments->modelKeys())->delete();
                $this->broadcast((int) $eventId, [], $assignments->pluck('seat_id')->all());
            }
        }
    }

    /**
     * Refuses assignments that break the rules, before touching the database:
     * - the same seat twice in one request;
     * - a registration that cannot sit (only confirmed or awaiting payment can: someone
     *   paying right now keeps the seat they chose while they pay);
     * - a seat of another venue, or of a section the ticket type does not allow
     *   (a "Guest" ticket cannot sit in the "Graduates" section).
     *
     * Note what is *not* checked here: whether the seat is free. That is left to the
     * unique index in assign(), the only check that is safe under concurrency.
     *
     * @param  list<array{registration: Registration, seat_id: int|null}>  $assignments
     */
    private function validate(Event $event, array $assignments): void
    {
        // array_filter drops the nulls (seats being taken away)
        $seatIds = array_filter(array_map(fn ($a) => $a['seat_id'], $assignments));
        if (count($seatIds) !== count(array_unique($seatIds))) {
            throw ValidationException::withMessages(['assignments' => __('seating.duplicate_seat')]);
        }

        // Every seat and every allowed section in two queries, then checked in memory
        $seats = Seat::whereKey($seatIds)->with('section')->get()->keyBy('id');
        $allowed = $this->allowedSections(collect($assignments)->pluck('registration'));

        foreach ($assignments as $index => $assignment) {
            $registration = $assignment['registration'];

            if (! in_array($registration->status, [RegistrationStatus::Confirmed, RegistrationStatus::AwaitingPayment], true)) {
                throw new RegistrationCannotSitException;
            }

            if ($assignment['seat_id'] === null) {
                continue;
            }

            $seat = $seats->get($assignment['seat_id']);
            $sectionAllowed = $seat !== null
                && $seat->section->venue_id === $event->venue_id
                && in_array($seat->section_id, $allowed[$registration->ticket_type_id] ?? [], true);

            if (! $sectionAllowed) {
                // The error key points at the exact assignment, so the form can highlight it
                throw ValidationException::withMessages([
                    "assignments.{$index}.seatId" => __('seating.wrong_section', ['seat' => $seat?->label ?? $assignment['seat_id']]),
                ]);
            }
        }
    }

    /**
     * Which sections each ticket type may sit in, from the pivot table section_ticket_type
     * (filled when the organizer links a ticket type to sections).
     *
     * @param  Collection<int, Registration>  $registrations
     * @return array<int, list<int>> ticket type id => allowed section ids
     */
    private function allowedSections($registrations): array
    {
        return DB::table('section_ticket_type')
            ->whereIn('ticket_type_id', $registrations->pluck('ticket_type_id')->unique())
            ->get()
            ->groupBy('ticket_type_id')
            // (int): rows from DB::table come back as plain values; ids must be ints for
            // the strict in_array() above
            ->map(fn ($rows) => $rows->pluck('section_id')->map(fn ($id) => (int) $id)->all())
            ->all();
    }

    /**
     * Tells every open seat map of this event which seats were just taken or freed
     * (SeatsChanged, broadcast on Reverb on the public channel events.{eventId}.seats). Only the changed seat ids
     * are sent, not the whole map. Nothing is sent when nothing changed.
     *
     * @param  list<int>  $taken
     * @param  list<int>  $released
     */
    private function broadcast(int $eventId, array $taken, array $released): void
    {
        if ($taken !== [] || $released !== []) {
            SeatsChanged::dispatch($eventId, $taken, $released);
        }
    }
}
