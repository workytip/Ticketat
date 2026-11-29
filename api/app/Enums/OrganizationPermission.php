<?php

namespace App\Enums;

/**
 * Permissions inside an organization. Stored in spatie's permissions table
 * by RolesAndPermissionsSeeder; checked with $user->can($permission->value)
 * while the organization is the current spatie team.
 */
enum OrganizationPermission: string
{
    case UpdateOrganization = 'organization.update';
    case ViewMembers = 'members.view';
    case ManageMembers = 'members.manage';
    case ViewVenues = 'venues.view';
    case ManageVenues = 'venues.manage';
    case ViewEvents = 'events.view';
    case ManageEvents = 'events.manage';
    case ViewRegistrations = 'registrations.view';
    case ManageRegistrations = 'registrations.manage';
    case ManageInvitations = 'invitations.manage';
    case ViewPayments = 'payments.view';
    case CheckIn = 'check-ins.create';
    case ManageDevices = 'devices.manage';
}
