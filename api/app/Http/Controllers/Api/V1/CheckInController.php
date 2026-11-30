<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\RegistrationStatus;
use App\Http\Controllers\Controller;
use App\Models\CheckIn;
use App\Models\Event;
use App\Models\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * The dashboard shows who is in. Check-ins are recorded by the Go check-in service and
 * arrive here as attendee.checked_in events (RecordCheckIn, ADR 0006).
 * Live updates: presence channel check-ins.{eventId} (AttendeeCheckedIn).
 *
 * Docs: docs/api/check-in.md
 */
final class CheckInController extends Controller
{
    /**
     * Dashboard: totals, per ticket type, and the latest entries.
     */
    public function index(Organization $organization, Event $event): JsonResponse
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
            'totals' => $event->checkInTotals(),
            'byTicketType' => $byTicketType,
            'byGate' => $event->checkIns()->select('gate', DB::raw('count(*) as total'))->groupBy('gate')->pluck('total', 'gate')->all(),
            'recent' => $recent,
        ]]);
    }
}
