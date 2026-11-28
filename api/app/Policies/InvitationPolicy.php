<?php

namespace App\Policies;

use App\Enums\OrganizationPermission;
use App\Models\Invitation;
use App\Models\User;

/**
 * Organizer side of invitations: owners and managers only (the guest list of a
 * ceremony is sensitive). Invitees answer through the link, see InvitationController.
 */
final class InvitationPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can(OrganizationPermission::ManageInvitations->value);
    }

    public function create(User $user): bool
    {
        return $user->can(OrganizationPermission::ManageInvitations->value);
    }

    public function update(User $user, Invitation $invitation): bool
    {
        return $user->can(OrganizationPermission::ManageInvitations->value);
    }
}
