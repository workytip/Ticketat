<?php

namespace App\Policies;

use App\Enums\OrganizationPermission;
use App\Models\User;

/**
 * Money of an organization: owners and managers only.
 */
final class PaymentPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can(OrganizationPermission::ViewPayments->value);
    }
}
