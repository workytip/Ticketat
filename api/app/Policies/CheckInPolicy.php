<?php

namespace App\Policies;

use App\Enums\OrganizationPermission;
use App\Models\User;

/**
 * Every member role can work a gate (owner, manager, staff).
 */
final class CheckInPolicy
{
    public function create(User $user): bool
    {
        return $user->can(OrganizationPermission::CheckIn->value);
    }

    public function viewAny(User $user): bool
    {
        return $user->can(OrganizationPermission::CheckIn->value);
    }
}
