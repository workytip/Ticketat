<?php

namespace App\Policies;

use App\Enums\OrganizationPermission;
use App\Models\Registration;
use App\Models\User;

/**
 * Organizer side of registrations (inside the current organization).
 * Attendees reach their own registration by token or account, see RegistrationController.
 */
final class RegistrationPolicy
{
    /**
     * Every member: reception staff need the attendee list.
     */
    public function viewAny(User $user): bool
    {
        return $user->can(OrganizationPermission::ViewRegistrations->value);
    }

    public function decide(User $user, Registration $registration): bool
    {
        return $user->can(OrganizationPermission::ManageRegistrations->value);
    }
}
