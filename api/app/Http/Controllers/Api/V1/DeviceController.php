<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\CheckIn\CheckInAttendee;
use App\Enums\EventStatus;
use App\Exceptions\Badge\BadgeForAnotherEventException;
use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Services\BadgeSigner;
use App\Services\MembershipService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Passport\Client;

/**
 * Scanner device side (Passport client credentials, scope badges:scan).
 * A device only checks people in to its own organization's events.
 *
 * Docs: docs/api/scanner-devices.md
 */
final class DeviceController extends Controller
{
    public function __construct(private readonly MembershipService $memberships) {}

    /**
     * Who the device is and which events it can work today and next.
     */
    public function show(Request $request): JsonResponse
    {
        $device = $this->device($request);
        $organization = $device->owner;

        $events = $this->memberships->inOrganization($organization, fn () => Event::query()
            ->where('status', EventStatus::Published)
            ->where('ends_at', '>', now())
            ->orderBy('starts_at')
            ->limit(20)
            ->get()
            ->map(fn (Event $event) => [
                'id' => $event->id,
                'title' => $event->title,
                'startsAt' => $event->starts_at->toIso8601String(),
                'endsAt' => $event->ends_at->toIso8601String(),
                'timezone' => $event->timezone,
                'checkInOpen' => $event->checkInIsOpen(),
            ])->all());

        return response()->json(['data' => [
            'name' => $device->name,
            'organization' => ['name' => $organization->name, 'slug' => $organization->slug],
            'events' => $events,
        ]]);
    }

    /**
     * Same rules as a gate member's check-in. The event comes from the badge; for a typed
     * reference the device sends eventId.
     */
    public function checkIn(Request $request, CheckInAttendee $action, BadgeSigner $signer): JsonResponse
    {
        $data = $request->validate([
            'qr' => ['required_without:reference', 'prohibits:reference', 'nullable', 'string', 'max:300'],
            'reference' => ['required_without:qr', 'nullable', 'string', 'max:20'],
            'eventId' => ['required_with:reference', 'nullable', 'integer'],
            'gate' => ['nullable', 'string', 'max:50'],
        ]);
        $device = $this->device($request);
        $organization = $device->owner;
        $eventId = isset($data['qr']) ? $signer->verify($data['qr'])['event_id'] : (int) $data['eventId'];

        return $this->memberships->inOrganization($organization, function () use ($eventId, $data, $device, $action): JsonResponse {
            // Another organization's event is out of this device's scope
            $event = Event::find($eventId) ?? throw new BadgeForAnotherEventException;
            $checkIn = $action->handle($event, $data['qr'] ?? null, $data['reference'] ?? null, $data['gate'] ?? $device->name, $device);
            $registration = $checkIn->registration->load('seatAssignment.seat.section', 'host');
            $seat = $registration->seatAssignment?->seat;

            return response()->json(['data' => [
                'event' => $event->title,
                'reference' => $registration->reference,
                'name' => $registration->name,
                'company' => $registration->company,
                'ticketType' => $registration->ticketType->name,
                'seat' => $seat ? "{$seat->section->name} · {$seat->label}" : null,
                'guestOf' => $registration->host?->name,
                'gate' => $checkIn->gate,
                'checkedInAt' => $checkIn->created_at->toIso8601String(),
            ], 'totals' => $action->totals($event)], 201);
        });
    }

    private function device(Request $request): Client
    {
        /** @var Client $device */
        $device = $request->attributes->get('scannerDevice');

        return $device->loadMissing('owner');
    }
}
