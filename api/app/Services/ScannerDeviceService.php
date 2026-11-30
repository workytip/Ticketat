<?php

namespace App\Services;

use App\Models\Organization;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Once;
use Laravel\Passport\Client;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\Passport;

/**
 * Scanner devices are Passport clients (client credentials grant) owned by an organization
 * (ADR 0005, docs/api/scanner-devices.md).
 *
 * OAuth2 "client credentials" is the login for machines, not people: a device gets a
 * client id and a client secret once (from the organizer), and trades them at
 * POST /api/oauth/token for a short-lived access token. No user, no password, nothing to
 * type at the gate; revoking the client cuts the device off without touching anyone's
 * account.
 */
final class ScannerDeviceService
{
    public function __construct(private readonly ClientRepository $clients) {}

    /**
     * @return Collection<int, Client>
     */
    public function list(Organization $organization): Collection
    {
        return Passport::client()->newQuery()
            ->whereMorphedTo('owner', $organization)
            ->latest()
            ->get();
    }

    /**
     * The plain secret is only available on the returned instance ($client->plainSecret).
     * Passport stores it hashed, like a password: it is shown to the organizer once, and
     * a lost secret means registering the device again.
     */
    public function create(Organization $organization, string $name): Client
    {
        $client = $this->clients->createClientCredentialsGrantClient($name);
        $client->owner()->associate($organization)->save();

        return $client;
    }

    public function find(Organization $organization, string $id): Client
    {
        return Passport::client()->newQuery()->whereMorphedTo('owner', $organization)->findOrFail($id);
    }

    /**
     * Revokes the device and every token it holds: it stops working immediately.
     *
     * Passport memoizes client lookups with once() for the life of the process, so a
     * long-running worker (Octane) could keep issuing tokens to a revoked client; the
     * memo is flushed here. Device routes are protected regardless: AuthenticateScannerDevice
     * reads the client from the database on every request.
     */
    public function revoke(Client $client): void
    {
        $client->tokens()->update(['revoked' => true]);
        $client->forceFill(['revoked' => true])->save();

        Once::flush();
    }

    /**
     * Last time the device asked for a token (roughly: last day it was used).
     */
    public function lastTokenAt(Client $client): ?string
    {
        return $client->tokens()->latest()->value('created_at')?->toIso8601String();
    }
}
