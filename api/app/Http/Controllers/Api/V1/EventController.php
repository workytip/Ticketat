<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Event\CreateEvent;
use App\Actions\Event\PublishEvent;
use App\Http\Controllers\Controller;
use App\Http\Requests\Event\StoreEventRequest;
use App\Http\Requests\Event\UpdateEventRequest;
use App\Http\Resources\EventResource;
use App\Models\Event;
use App\Models\Organization;
use App\Services\EventService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

/**
 * Events of the organization in the URL ({event} is the id, resolved through the tenant scope).
 *
 * Docs: docs/api/events.md
 */
final class EventController extends Controller
{
    public function __construct(private readonly EventService $events) {}

    public function index(Organization $organization): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', Event::class);

        return EventResource::collection($this->events->list());
    }

    /**
     * Create a draft event (201).
     */
    public function store(StoreEventRequest $request, Organization $organization, CreateEvent $action): JsonResponse
    {
        $event = $action->handle($request->prepareForDatabase());

        return (new EventResource($this->events->load($event)))->response()->setStatusCode(201);
    }

    public function show(Organization $organization, Event $event): EventResource
    {
        Gate::authorize('view', $event);

        return new EventResource($this->events->load($event));
    }

    public function update(UpdateEventRequest $request, Organization $organization, Event $event): EventResource
    {
        return new EventResource($this->events->update($event, $request->prepareForDatabase()));
    }

    /**
     * Drafts only.
     */
    public function destroy(Organization $organization, Event $event): JsonResponse
    {
        Gate::authorize('delete', $event);

        $this->events->delete($event);

        return response()->json(['message' => __('events.deleted')]);
    }

    /**
     * 422 with every missing requirement when the event is not ready.
     */
    public function publish(Organization $organization, Event $event, PublishEvent $action): EventResource
    {
        Gate::authorize('update', $event);

        return new EventResource($this->events->load($action->handle($event)));
    }
}
