<?php

use App\Actions\Venue\CreateVenue;
use App\Enums\OrganizationRole;
use App\Models\Organization;
use App\Models\User;
use App\Models\Venue;
use App\Services\MembershipService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/*
| Bind every Feature test to the Laravel TestCase so they can use the
| application helpers ($this->get(), $this->actingAs(), ...), and reset
| the database between tests.
*/
pest()->extend(TestCase::class)->use(RefreshDatabase::class)->in('Feature');

/**
 * A new user who is a member of $organization with $role.
 */
function memberOf(Organization $organization, OrganizationRole $role): User
{
    $user = User::factory()->create();
    $previous = getPermissionsTeamId();
    setPermissionsTeamId($organization->id);
    $user->assignRole($role->value);
    setPermissionsTeamId($previous);

    return $user;
}

/**
 * A venue of $organization with generated seats.
 * Default: VIP (1 row x 5 seats) and Hall (2 rows x 10 seats).
 *
 * @param  list<array{name: string, rows: int, seats_per_row: int}>|null  $sections
 */
function venueWithSeats(Organization $organization, ?array $sections = null): Venue
{
    return app(MembershipService::class)->inOrganization($organization, fn () => app(CreateVenue::class)->handle([
        'name' => 'Main Hall',
        'city' => 'Cairo',
        'sections' => $sections ?? [
            ['name' => 'VIP', 'rows' => 1, 'seats_per_row' => 5],
            ['name' => 'Hall', 'rows' => 2, 'seats_per_row' => 10],
        ],
    ]))->load('sections');
}
