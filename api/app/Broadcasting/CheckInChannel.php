<?php

namespace App\Broadcasting;

use App\Enums\OrganizationPermission;
use App\Models\Event;
use App\Models\Scopes\OrganizationScope;
use App\Models\User;
use App\Services\MembershipService;

/**
 * presence-check-ins.{eventId}: members of the event's organization who can check people in.
 * Returns the user info shown to the other members (who is online at the gates).
 */
final class CheckInChannel
{
    public function __construct(private readonly MembershipService $memberships) {}

    /**
     * @return array{id: int, name: string}|false
     */
    public function join(User $user, int $eventId): array|false
    {
        $event = Event::withoutGlobalScope(OrganizationScope::class)->find($eventId);

        if (! $event) {
            return false;
        }

        $allowed = $this->memberships->inOrganization($event->organization, fn () => $user->unsetRelation('roles')->unsetRelation('permissions')
            ->hasPermissionTo(OrganizationPermission::CheckIn->value));

        return $allowed ? ['id' => $user->id, 'name' => $user->name] : false;
    }
}
