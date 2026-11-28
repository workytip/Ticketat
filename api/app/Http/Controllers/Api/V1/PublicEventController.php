<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Event\PublicEventIndexRequest;
use App\Http\Resources\PublicEventResource;
use App\Services\PublicEventService;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Public pages, no sign in: published, public, upcoming events of every organization.
 *
 * Docs: docs/api/events.md#public-events
 */
final class PublicEventController extends Controller
{
    public function __construct(private readonly PublicEventService $events) {}

    public function index(PublicEventIndexRequest $request): AnonymousResourceCollection
    {
        return PublicEventResource::collection($this->events->list($request->prepareForDatabase()));
    }

    public function show(string $slug): PublicEventResource
    {
        return new PublicEventResource($this->events->findBySlug($slug));
    }
}
