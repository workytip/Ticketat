<?php

namespace App\Services;

use App\Models\Event;
use App\Models\Scopes\OrganizationScope;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Events anyone can see without signing in: published, public, not ended.
 * Invite-only events are never listed and their public page is a 404.
 */
final class PublicEventService
{
    /**
     * @param  array{search?: string|null, city?: string|null, per_page?: int|null}  $filters
     * @return LengthAwarePaginator<int, Event>
     */
    public function list(array $filters): LengthAwarePaginator
    {
        return Event::listedPublicly()
            ->with(['venue', 'organization', 'ticketTypes' => $this->withTakenSpots(...)])
            ->when($filters['search'] ?? null, fn ($query, string $search) => $query->where('title', 'like', '%'.$search.'%'))
            ->when($filters['city'] ?? null, fn ($query, string $city) => $query->whereHas(
                'venue',
                fn ($venue) => $venue->withoutGlobalScope(OrganizationScope::class)->where('city', $city),
            ))
            ->orderBy('starts_at')
            ->paginate($filters['per_page'] ?? 15)
            ->withQueryString();
    }

    public function findBySlug(string $slug): Event
    {
        return Event::listedPublicly()
            ->where('slug', $slug)
            ->with(['venue.sections', 'organization', 'ticketTypes' => fn ($query) => $this->withTakenSpots($query->with('sections'))])
            ->firstOr(fn () => throw (new ModelNotFoundException)->setModel(Event::class));
    }

    /**
     * Adds taken_count to each ticket type: the registrations holding a spot, counted the
     * same way registering counts them (RegistrationWriter::ensureSpots). One subquery in
     * the same SQL, not one query per ticket type, so a page of 15 events stays one query.
     * TicketTypeResource turns it into soldOut.
     */
    private function withTakenSpots(HasMany $query): HasMany
    {
        return $query->withCount(['registrations as taken_count' => fn ($registrations) => $registrations->withoutGlobalScopes()->holdingSpot()]);
    }
}
