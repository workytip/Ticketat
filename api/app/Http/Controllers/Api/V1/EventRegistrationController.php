<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Payment\RefundRegistration;
use App\Actions\Registration\DecideRegistration;
use App\Http\Controllers\Controller;
use App\Http\Requests\Registration\RegistrationIndexRequest;
use App\Http\Requests\Registration\RejectRegistrationRequest;
use App\Http\Resources\OrganizerRegistrationResource;
use App\Models\Event;
use App\Models\Organization;
use App\Models\Registration;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

/**
 * Organizer side: the attendee list of an event and approvals.
 * {registration} is the id and must belong to {event} (scoped bindings).
 *
 * Docs: docs/api/registrations.md#organizer
 */
final class EventRegistrationController extends Controller
{
    public function index(RegistrationIndexRequest $request, Organization $organization, Event $event): AnonymousResourceCollection
    {
        $filters = $request->prepareForDatabase();

        $registrations = $event->registrations()
            ->with('ticketType', 'host', 'seatAssignment.seat.section', 'checkIn')
            ->when($filters['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->when($filters['ticket_type_id'] ?? null, fn ($q, $id) => $q->where('ticket_type_id', $id))
            ->when($filters['search'] ?? null, fn ($q, $search) => $q->where(fn ($q) => $q
                ->where('name', 'like', "%{$search}%")
                ->orWhere('email', 'like', "%{$search}%")
                ->orWhere('company', 'like', "%{$search}%")
                ->orWhere('reference', $search)))
            // Newest first; id breaks ties between rows created in the same second
            ->latest('id')
            ->paginate($filters['per_page'] ?? 25)
            ->withQueryString();

        return OrganizerRegistrationResource::collection($registrations);
    }

    public function approve(Request $request, Organization $organization, Event $event, Registration $registration, DecideRegistration $action): OrganizerRegistrationResource
    {
        Gate::authorize('decide', $registration);

        return new OrganizerRegistrationResource($action->approve($registration->load('ticketType', 'event'), $request->user()));
    }

    /**
     * Full refund of the registration and its guests, cancelling them if still active.
     */
    public function refund(Request $request, Organization $organization, Event $event, Registration $registration, RefundRegistration $action): JsonResponse
    {
        Gate::authorize('decide', $registration);

        $amount = $action->handle($registration, $request->user());

        return (new OrganizerRegistrationResource($registration->fresh(['ticketType', 'host', 'seatAssignment.seat.section'])))
            ->additional(['message' => __('registrations.refunded'), 'refund' => ['amount' => $amount, 'currency' => $event->currency]])
            ->response();
    }

    public function reject(RejectRegistrationRequest $request, Organization $organization, Event $event, Registration $registration, DecideRegistration $action): OrganizerRegistrationResource
    {
        return new OrganizerRegistrationResource($action->reject($registration->load('ticketType', 'event'), $request->user(), $request->validated('reason')));
    }
}
