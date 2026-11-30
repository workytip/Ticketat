<?php

namespace App\Services;

use App\Enums\OrganizationRole;
use App\Exceptions\Organization\AlreadyMemberException;
use App\Exceptions\Organization\LastOwnerException;
use App\Models\Organization;
use App\Models\User;
use App\Support\CurrentOrganization;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * Members of an organization and their roles (ADR 0001).
 *
 * Roles come from spatie/laravel-permission with its "teams" feature: every role
 * assignment row (model_has_roles) has an organization_id, so one user can be "owner" in
 * one organization and "staff" in another. A member is a user who has a role in the
 * organization; each member has exactly one role there.
 *
 * The catch with teams: spatie reads and writes roles for the *current team*, a global
 * value (setPermissionsTeamId). Calling $user->roles while the current team is another
 * organization would return that organization's roles. So every spatie call here is
 * wrapped in inOrganization(), which sets the team for the call and restores it after.
 */
final class MembershipService
{
    /**
     * The user's role in this organization, or null when they are not a member.
     */
    public function roleOf(Organization $organization, User $user): ?OrganizationRole
    {
        return $this->inOrganization($organization, function () use ($user): ?OrganizationRole {
            // unsetRelation: $user->roles may already be loaded for another team; drop the
            // cached copy so it is read again for this organization
            $name = $user->unsetRelation('roles')->roles->first()?->name;

            return $name ? OrganizationRole::from($name) : null;
        });
    }

    public function isMember(Organization $organization, User $user): bool
    {
        return $this->roleOf($organization, $user) !== null;
    }

    /**
     * @return Collection<int, User>
     */
    public function members(Organization $organization): Collection
    {
        return $this->inOrganization($organization, fn () => $organization->members()
            ->with('roles')
            ->orderBy('name')
            ->get());
    }

    /**
     * @throws ModelNotFoundException when the user is not a member (404, so we do not reveal other users)
     */
    public function findMember(Organization $organization, int|string $userId): User
    {
        $user = User::find($userId);

        if (! $user || ! $this->isMember($organization, $user)) {
            throw (new ModelNotFoundException)->setModel(User::class, [$userId]);
        }

        return $user;
    }

    /**
     * Adds an existing user (found by email) with a role. 404 when no account has this
     * email: the person signs up first.
     *
     * @throws AlreadyMemberException
     */
    public function add(Organization $organization, string $email, OrganizationRole $role): User
    {
        $user = User::where('email', $email)->firstOrFail();

        if ($this->isMember($organization, $user)) {
            throw new AlreadyMemberException;
        }

        $this->inOrganization($organization, fn () => $user->assignRole($role->value));

        return $user;
    }

    /**
     * Replaces the member's role (syncRoles removes the old one). An organization always
     * keeps at least one owner: demoting the last owner is refused.
     *
     * @throws LastOwnerException
     */
    public function changeRole(Organization $organization, User $member, OrganizationRole $role): User
    {
        return DB::transaction(function () use ($organization, $member, $role): User {
            if ($role !== OrganizationRole::Owner) {
                $this->ensureNotLastOwner($organization, $member);
            }

            $this->inOrganization($organization, fn () => $member->syncRoles([$role->value]));

            return $member;
        });
    }

    /**
     * Removes the member: they keep their account, but lose their role here, and with it
     * every permission in this organization. The last owner cannot be removed.
     *
     * @throws LastOwnerException
     */
    public function remove(Organization $organization, User $member): void
    {
        DB::transaction(function () use ($organization, $member): void {
            $this->ensureNotLastOwner($organization, $member);

            $this->inOrganization($organization, fn () => $member->syncRoles([]));
        });
    }

    /**
     * Run $callback with $organization as the current organization and spatie's current team,
     * then restore the previous ones. Use it in jobs, commands and anywhere outside a request.
     *
     * Two "current" values are switched together:
     * - CurrentOrganization: read by OrganizationScope, which adds
     *   "where organization_id = ?" to every query on tenant models (events, venues...).
     *   Inside the callback, Event::find() only finds this organization's events.
     * - spatie's team id: which organization roles and permissions are read for.
     *
     * In an HTTP request the ResolveOrganization middleware sets both from the URL; queued
     * jobs, console commands, consumers and broadcasting auth have no URL, so they call
     * this. finally{} restores the previous values even when the callback throws, so a
     * failure cannot leave the process pointed at the wrong organization.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function inOrganization(Organization $organization, Closure $callback): mixed
    {
        $current = app(CurrentOrganization::class);
        $previousOrganization = $current->get();
        $previousTeam = getPermissionsTeamId();

        $current->set($organization);
        setPermissionsTeamId($organization->id);

        try {
            return $callback();
        } finally {
            $current->set($previousOrganization);
            setPermissionsTeamId($previousTeam);
        }
    }

    /**
     * Refuses to demote or remove the organization's last owner.
     *
     * The race it prevents: an organization has two owners, A and B. A removes B while B
     * removes A, at the same moment. Each request counts 2 owners, so both are allowed,
     * and the organization ends with none. lockForUpdate() locks the owners' rows: the
     * second request waits for the first transaction, then counts 1 and is refused. That is
     * why changeRole() and remove() call this inside DB::transaction().
     */
    private function ensureNotLastOwner(Organization $organization, User $member): void
    {
        if ($this->roleOf($organization, $member) !== OrganizationRole::Owner) {
            return;
        }

        $owners = DB::table('model_has_roles')
            ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
            ->where('model_has_roles.organization_id', $organization->id)
            ->where('roles.name', OrganizationRole::Owner->value)
            ->lockForUpdate()
            ->count();

        if ($owners <= 1) {
            throw new LastOwnerException;
        }
    }
}
