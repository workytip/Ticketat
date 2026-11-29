<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\Seating\SeatingNotAllowedException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Seating\AssignSeatsRequest;
use App\Models\Event;
use App\Models\Organization;
use App\Models\Registration;
use App\Services\SeatingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

/**
 * Organizer side of seating: the full map with who sits where, and assigning seats
 * (protocol seating, or moving people in any seated event).
 *
 * Docs: docs/api/seating.md#organizer
 */
final class EventSeatController extends Controller
{
    public function __construct(private readonly SeatingService $seating) {}

    public function show(Organization $organization, Event $event): JsonResponse
    {
        Gate::authorize('viewAny', Registration::class);

        return response()->json(['data' => $this->payload($event)]);
    }

    public function update(AssignSeatsRequest $request, Organization $organization, Event $event): JsonResponse
    {
        if (! $event->seating_mode->usesSeats()) {
            throw new SeatingNotAllowedException;
        }

        $registrations = $event->registrations()->whereKey(collect($request->validated('assignments'))->pluck('registrationId'))->get()->keyBy('id');

        $this->seating->assign($event, collect($request->validated('assignments'))->map(fn (array $item) => [
            'registration' => $registrations[$item['registrationId']],
            'seat_id' => $item['seatId'],
        ])->all(), $request->user());

        return response()->json(['data' => $this->payload($event)]);
    }

    /**
     * Seat map with occupants, plus everyone holding a spot without a seat yet.
     *
     * @return array<string, mixed>
     */
    private function payload(Event $event): array
    {
        $occupants = $event->seatAssignments()
            ->with('registration.ticketType')
            ->get()
            ->mapWithKeys(fn ($assignment) => [$assignment->seat_id => [
                'registrationId' => $assignment->registration->id,
                'reference' => $assignment->registration->reference,
                'name' => $assignment->registration->name,
                'ticketType' => $assignment->registration->ticketType->name,
            ]]);

        $sections = collect($this->seating->seatMap($event))->map(fn (array $section) => [
            ...$section,
            'rows' => collect($section['rows'])->map(fn (array $row) => [
                ...$row,
                'seats' => collect($row['seats'])->map(fn (array $seat) => [...$seat, 'occupant' => $occupants->get($seat['id'])])->all(),
            ])->all(),
        ])->all();

        $unassigned = $event->registrations()
            ->holdingSpot()
            ->whereDoesntHave('seatAssignment')
            ->with('ticketType')
            ->orderBy('id')
            ->get()
            ->map(fn (Registration $r) => ['registrationId' => $r->id, 'reference' => $r->reference, 'name' => $r->name, 'ticketType' => $r->ticketType->name, 'status' => $r->status->value])
            ->all();

        return ['seatingMode' => $event->seating_mode->value, 'sections' => $sections, 'unassigned' => $unassigned];
    }
}
