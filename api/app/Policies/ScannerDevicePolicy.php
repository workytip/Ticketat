<?php

namespace App\Policies;

use App\Enums\OrganizationPermission;
use App\Models\User;

/**
 * Scanner devices are credentials: owners and managers only.
 */
final class ScannerDevicePolicy
{
    public function manage(User $user): bool
    {
        return $user->can(OrganizationPermission::ManageDevices->value);
    }
}
