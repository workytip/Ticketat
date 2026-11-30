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
 * Seat maps and seat assignments.
 *
 * Concurrency: the unique (event_id, seat_id) index decides who gets a seat. When two
 * requests insert the same seat at the same moment, the second insert fails and the
 * whole request is rolled back with 409, so a seat is never given twice.
 */
final class SeatingService
{
    public function __construct(private readonly Outbox $outbox) {}

    /**
     * Sections with every seat and whether it is taken.
     *
     * @param  list<int>|null  $sectionIds  Limit to these sections (null = all sections of the venue)
     * @return list<array{id: int, name: string, rows: list<array{row: string, seats: list<array{id: int, number: int, label: string, taken: bool}>}>}>
     */
    public function seatMap(Event $event, ?array $sectionIds = null): array
    {
        $taken = $event->seatAssignments()->pluck('seat_id')->flip();

        return Section::where('venue_id', $event->venue_id)
            ->when($sectionIds !== null, fn ($q) => $q->whereKey($sectionIds))
            ->orderBy('sort_order')
            ->with('seats')
            ->get()
            ->map(fn (Section $section) => [
                'id' => $section->id,
                'name' => $section->name,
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
     * Give seats to registrations of one event (null seat = remove the seat).
     * Each registration's previous seat is released in the same transaction.
     *
     * @param  list<array{registration: Registration, seat_id: int|null}>  $assignments
     *
     * @throws ValidationException|RegistrationCannotSitException|SeatTakenException
     */
    public function assign(Event $event, array $assignments, ?User $organizer = null): void
    {
        $this->validate($event, $assignments);

        $released = [];
        $taken = [];

        try {
            DB::transaction(function () use ($event, $assignments, $organizer, &$released, &$taken): void {
                $registrationIds = array_map(fn ($a) => $a['registration']->id, $assignments);
                $previous = SeatAssignment::whereIn('registration_id', $registrationIds)->get();
                $released = $previous->pluck('seat_id')->all();
                SeatAssignment::whereKey($previous->modelKeys())->delete();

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

                // The door shows the seat: tell other services, in the same transaction
                foreach ($assignments as $assignment) {
                    $this->outbox->registrationChanged($assignment['registration']->unsetRelation('seatAssignment'));
                }
            });
        } catch (UniqueConstraintViolationException) {
            throw new SeatTakenException;
        }

        // A seat moved within the same request is neither released nor newly taken.
        $this->broadcast($event->id, array_values(array_diff($taken, $released)), array_values(array_diff($released, $taken)));
    }

    /**
     * Free the seats of registrations that stopped holding a spot (cancelled, rejected, expired).
     *
     * @param  iterable<Registration>  $registrations
     */
    public function release(iterable $registrations): void
    {
        foreach (collect($registrations)->groupBy('event_id') as $eventId => $group) {
            $assignments = SeatAssignment::whereIn('registration_id', $group->pluck('id'))->get();

            if ($assignments->isNotEmpty()) {
                SeatAssignment::whereKey($assignments->modelKeys())->delete();
                $this->broadcast((int) $eventId, [], $assignments->pluck('seat_id')->all());
            }
        }
    }

    /**
     * @param  list<array{registration: Registration, seat_id: int|null}>  $assignments
     */
    private function validate(Event $event, array $assignments): void
    {
        $seatIds = array_filter(array_map(fn ($a) => $a['seat_id'], $assignments));
        if (count($seatIds) !== count(array_unique($seatIds))) {
            throw ValidationException::withMessages(['assignments' => __('seating.duplicate_seat')]);
        }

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
                throw ValidationException::withMessages([
                    "assignments.{$index}.seatId" => __('seating.wrong_section', ['seat' => $seat?->label ?? $assignment['seat_id']]),
                ]);
            }
        }
    }

    /**
     * @param  Collection<int, Registration>  $registrations
     * @return array<int, list<int>> ticket type id => allowed section ids
     */
    private function allowedSections($registrations): array
    {
        return DB::table('section_ticket_type')
            ->whereIn('ticket_type_id', $registrations->pluck('ticket_type_id')->unique())
            ->get()
            ->groupBy('ticket_type_id')
            ->map(fn ($rows) => $rows->pluck('section_id')->map(fn ($id) => (int) $id)->all())
            ->all();
    }

    /**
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
