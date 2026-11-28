<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Event\TicketTypeRequest;
use App\Http\Resources\TicketTypeResource;
use App\Models\Event;
use App\Models\Organization;
use App\Models\TicketType;
use App\Services\TicketTypeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

/**
 * Ticket types of an event. {ticketType} must belong to {event} (scoped bindings).
 *
 * Docs: docs/api/events.md#ticket-types
 */
final class TicketTypeController extends Controller
{
    public function __construct(private readonly TicketTypeService $ticketTypes) {}

    public function index(Organization $organization, Event $event): AnonymousResourceCollection
    {
        Gate::authorize('view', $event);

        return TicketTypeResource::collection($event->ticketTypes()->with('sections')->get());
    }

    public function store(TicketTypeRequest $request, Organization $organization, Event $event): JsonResponse
    {
        $ticketType = $this->ticketTypes->create($event, $request->prepareForDatabase());

        return (new TicketTypeResource($ticketType))->response()->setStatusCode(201);
    }

    public function update(TicketTypeRequest $request, Organization $organization, Event $event, TicketType $ticketType): TicketTypeResource
    {
        return new TicketTypeResource($this->ticketTypes->update($ticketType, $request->prepareForDatabase()));
    }

    public function destroy(Organization $organization, Event $event, TicketType $ticketType): JsonResponse
    {
        Gate::authorize('update', $event);

        $this->ticketTypes->delete($ticketType);

        return response()->json(['message' => __('events.ticket_type_deleted')]);
    }
}
