<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\SeatingMode;
use App\Exceptions\Registration\RegistrationClosedException;
use App\Exceptions\Seating\SeatingNotAllowedException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Seating\ChooseSeatsRequest;
use App\Models\Registration;
use App\Services\RegistrationAccess;
use App\Services\SeatingService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Attendee side of seating: the seat map of their registration (and guests),
 * and choosing seats when the event lets attendees choose.
 *
 * Docs: docs/api/seating.md
 */
final class SeatController extends Controller
{
    public function __construct(
        private readonly RegistrationAccess $access,
        private readonly SeatingService $seating,
    ) {}

    public function show(Request $request, string $reference): JsonResponse
    {
        $registration = $this->access->findOwned($request, $reference);

        return response()->json(['data' => $this->payload($registration)]);
    }

    /**
     * Choose (or change) seats. Every seat is checked against the sections of the person's
     * ticket type; a seat taken by someone else at the same moment returns 409.
     */
    public function update(ChooseSeatsRequest $request, string $reference): JsonResponse
    {
        $registration = $this->access->findOwned($request, $reference);
        $event = $registration->event;

        if ($event->seating_mode !== SeatingMode::AttendeeChoice) {
            throw new SeatingNotAllowedException;
        }

        if ($event->starts_at->isPast()) {
            throw new RegistrationClosedException;
        }

        $people = $this->people($registration)->keyBy('reference');

        $assignments = collect($request->validated('assignments'))->map(function (array $item, int $index) use ($people) {
            $person = $people->get($item['reference']) ?? throw ValidationException::withMessages([
                "assignments.{$index}.reference" => __('seating.not_your_registration', ['reference' => $item['reference']]),
            ]);

            return ['registration' => $person, 'seat_id' => $item['seatId']];
        })->all();

        $this->seating->assign($event, $assignments);

        return response()->json(['data' => $this->payload($registration->fresh(['event', 'ticketType']))]);
    }

    /**
     * The registration, its guests, their seats, and the map of the sections they may use.
     *
     * @return array<string, mixed>
     */
    private function payload(Registration $registration): array
    {
        $event = $registration->event;
        $people = $this->people($registration)->load('seatAssignment.seat.section', 'ticketType');
        // ticket type id => the sections its holders may sit in
        $sectionsByTicketType = $event->seating_mode->usesSeats()
            ? DB::table('section_ticket_type')->whereIn('ticket_type_id', $people->pluck('ticket_type_id')->unique())->get()
                ->groupBy('ticket_type_id')->map(fn ($rows) => $rows->pluck('section_id')->map(fn ($id) => (int) $id)->values()->all())
            : collect();
        $sectionIds = $sectionsByTicketType->flatten()->unique()->values()->all();

        return [
            'eventId' => $event->id, // live updates: events.{eventId}.seats
            'seatingMode' => $event->seating_mode->value,
            'canChoose' => $event->seating_mode === SeatingMode::AttendeeChoice && $event->starts_at->isFuture(),
            'people' => $people->map(fn (Registration $person) => [
                'reference' => $person->reference,
                'name' => $person->name,
                'ticketType' => $person->ticketType->name,
                'status' => $person->status->value,
                // So the seat map can disable seats this person may not take
                'sectionIds' => $sectionsByTicketType->get($person->ticket_type_id, []),
                'seat' => $person->seatAssignment ? [
                    'id' => $person->seatAssignment->seat->id,
                    'label' => $person->seatAssignment->seat->label,
                    'section' => $person->seatAssignment->seat->section->name,
                ] : null,
            ])->values()->all(),
            'sections' => $sectionIds === [] ? [] : $this->seating->seatMap($event, $sectionIds),
        ];
    }

    /**
     * The attendee and the guests registered with them who still hold a spot.
     *
     * @return Collection<int, Registration>
     */
    private function people(Registration $registration)
    {
        return Registration::withoutGlobalScopes()
            ->where(fn ($q) => $q->whereKey($registration->id)->orWhere('host_registration_id', $registration->id))
            ->holdingSpot()
            ->orderBy('id')
            ->get();
    }
}
