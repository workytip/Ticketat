<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\EventStatus;
use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Services\GatePassIssuer;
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
     * A gate pass for one of the device's organization's events. The device then sends
     * check-ins to the check-in service with it (ADR 0007).
     */
    public function gatePass(Request $request, GatePassIssuer $issuer): JsonResponse
    {
        $data = $request->validate(['eventId' => ['required', 'integer']]);
        $device = $this->device($request);

        return $this->memberships->inOrganization($device->owner, function () use ($data, $device, $issuer): JsonResponse {
            // Another organization's event is out of this device's scope
            $event = Event::findOrFail($data['eventId']);

            return GatePassController::respond($event, $issuer->issue($event, $device));
        });
    }

    private function device(Request $request): Client
    {
        /** @var Client $device */
        $device = $request->attributes->get('scannerDevice');

        return $device->loadMissing('owner');
    }
}
