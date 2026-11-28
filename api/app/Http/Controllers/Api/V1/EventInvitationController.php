<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Invitation\RespondToInvitation;
use App\Actions\Invitation\SendInvitations;
use App\Enums\InvitationStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Invitation\InvitationIndexRequest;
use App\Http\Requests\Invitation\SendInvitationsRequest;
use App\Http\Resources\InvitationResource;
use App\Models\Event;
use App\Models\Invitation;
use App\Models\Organization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

/**
 * Organizer side of invitations for one event. {invitation} must belong to {event}.
 *
 * Docs: docs/api/invitations.md#organizer
 */
final class EventInvitationController extends Controller
{
    public function index(InvitationIndexRequest $request, Organization $organization, Event $event): AnonymousResourceCollection
    {
        $filters = $request->prepareForDatabase();

        $invitations = $event->invitations()
            ->with('hostRegistration')
            ->when($filters['status'] ?? null, fn (Builder $q, string $status) => $this->whereStatus($q, $status))
            ->when($filters['search'] ?? null, fn (Builder $q, string $search) => $q->where(fn ($q) => $q
                ->where('email', 'like', "%{$search}%")->orWhere('name', 'like', "%{$search}%")))
            ->latest('id')
            ->paginate($filters['per_page'] ?? 25)
            ->withQueryString();

        return InvitationResource::collection($invitations)->additional(['summary' => $this->summary($event)]);
    }

    /**
     * 201 with the created invitations and the skipped emails (duplicates).
     */
    public function store(SendInvitationsRequest $request, Organization $organization, Event $event, SendInvitations $action): JsonResponse
    {
        $result = $action->handle($event, $request->prepareForDatabase(), $request->user());

        return response()->json([
            'data' => InvitationResource::collection($result['created']),
            'skipped' => $result['skipped'],
        ], 201);
    }

    public function resend(Organization $organization, Event $event, Invitation $invitation, RespondToInvitation $action): JsonResponse
    {
        Gate::authorize('update', $invitation);

        return (new InvitationResource($action->resend($invitation)))
            ->additional(['message' => __('invitations.resent')])->response();
    }

    public function revoke(Organization $organization, Event $event, Invitation $invitation, RespondToInvitation $action): JsonResponse
    {
        Gate::authorize('update', $invitation);

        return (new InvitationResource($action->revoke($invitation)))
            ->additional(['message' => __('invitations.revoked')])->response();
    }

    /**
     * "expired" is computed from expires_at, so it is filtered by date, not by column.
     *
     * @param  Builder<Invitation>  $query
     */
    private function whereStatus(Builder $query, string $status): void
    {
        match ($status) {
            'expired' => $query->where('status', InvitationStatus::Pending)->where('expires_at', '<=', now()),
            'pending' => $query->where('status', InvitationStatus::Pending)->where('expires_at', '>', now()),
            default => $query->where('status', $status),
        };
    }

    /**
     * Counts per status for the organizer's dashboard.
     *
     * @return array<string, int>
     */
    private function summary(Event $event): array
    {
        $summary = ['pending' => 0, 'accepted' => 0, 'declined' => 0, 'revoked' => 0, 'expired' => 0];

        foreach ($event->invitations()->get(['status', 'expires_at']) as $invitation) {
            $summary[$invitation->displayStatus()]++;
        }

        return $summary;
    }
}
