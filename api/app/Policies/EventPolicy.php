<?php

namespace App\Policies;

use App\Enums\OrganizationPermission;
use App\Models\Event;
use App\Models\User;

/**
 * Event permissions inside the current organization. Ticket types follow the
 * permissions of their event. Tenant isolation is handled by OrganizationScope.
 */
final class EventPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can(OrganizationPermission::ViewEvents->value);
    }

    public function view(User $user, Event $event): bool
    {
        return $user->can(OrganizationPermission::ViewEvents->value);
    }

    public function create(User $user): bool
    {
        return $user->can(OrganizationPermission::ManageEvents->value);
    }

    /**
     * Also covers publishing and managing ticket types.
     */
    public function update(User $user, Event $event): bool
    {
        return $user->can(OrganizationPermission::ManageEvents->value);
    }

    public function delete(User $user, Event $event): bool
    {
        return $user->can(OrganizationPermission::ManageEvents->value);
    }
}
