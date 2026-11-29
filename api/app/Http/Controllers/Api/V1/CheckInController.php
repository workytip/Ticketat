<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\CheckIn\CheckInAttendee;
use App\Enums\RegistrationStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\CheckIn\CheckInRequest;
use App\Models\CheckIn;
use App\Models\Event;
use App\Models\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Gate staff check people in; the dashboard shows who is in.
 * Live updates: presence channel check-ins.{eventId} (AttendeeCheckedIn).
 *
 * Docs: docs/api/check-in.md
 */
final class CheckInController extends Controller
{
    /**
     * 201 with who just entered, so the gate screen can greet them and show their seat.
     */
    public function store(CheckInRequest $request, Organization $organization, Event $event, CheckInAttendee $action): JsonResponse
    {
        $checkIn = $action->handle($event, $request->validated('qr'), $request->validated('reference'), $request->validated('gate'), $request->user());
        $registration = $checkIn->registration->load('seatAssignment.seat.section', 'host');
        $seat = $registration->seatAssignment?->seat;

        return response()->json(['data' => [
            'reference' => $registration->reference,
            'name' => $registration->name,
            'company' => $registration->company,
            'ticketType' => $registration->ticketType->name,
            'seat' => $seat ? "{$seat->section->name} · {$seat->label}" : null,
            'guestOf' => $registration->host?->name,
            'gate' => $checkIn->gate,
            'method' => $checkIn->method,
            'checkedInAt' => $checkIn->created_at->toIso8601String(),
        ], 'totals' => $action->totals($event)], 201);
    }

    /**
     * Dashboard: totals, per ticket type, and the latest entries.
     */
    public function index(Organization $organization, Event $event, CheckInAttendee $action): JsonResponse
    {
        Gate::authorize('viewAny', CheckIn::class);

        $byTicketType = $event->ticketTypes()
            ->withCount([
                'registrations as expected' => fn ($q) => $q->where('status', RegistrationStatus::Confirmed),
                'registrations as checked_in' => fn ($q) => $q->whereHas('checkIn'),
            ])
            ->get()
            ->map(fn ($type) => ['name' => $type->name, 'expected' => $type->expected, 'checkedIn' => $type->checked_in])
            ->all();

        $recent = $event->checkIns()
            ->with('registration.ticketType', 'scannedBy', 'scannerDevice')
            ->latest('id')
            ->limit(20)
            ->get()
            ->map(fn (CheckIn $checkIn) => [
                'reference' => $checkIn->registration->reference,
                'name' => $checkIn->registration->name,
                'ticketType' => $checkIn->registration->ticketType->name,
                'gate' => $checkIn->gate,
                'method' => $checkIn->method,
                'scannedBy' => $checkIn->scannerName(),
                'checkedInAt' => $checkIn->created_at->toIso8601String(),
            ])
            ->all();

        return response()->json(['data' => [
            'isOpen' => $event->checkInIsOpen(),
            'totals' => $action->totals($event),
            'byTicketType' => $byTicketType,
            'byGate' => $event->checkIns()->select('gate', DB::raw('count(*) as total'))->groupBy('gate')->pluck('total', 'gate')->all(),
            'recent' => $recent,
        ]]);
    }
}
