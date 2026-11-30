<?php

namespace Tests;

use App\Services\BadgeSigner;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /**
     * Roles and permissions are reference data every feature needs,
     * so they are seeded after each database refresh.
     */
    protected bool $seed = true;

    protected string $seeder = RolesAndPermissionsSeeder::class;

    /**
     * Fresh badge and gate pass signing keys for every test (never the ones in .env).
     */
    protected function setUp(): void
    {
        parent::setUp();

        $keys = BadgeSigner::generateKeys();
        config(['badges.secret_key' => $keys['secret'], 'badges.public_key' => $keys['public']]);
        $passKeys = BadgeSigner::generateKeys();
        config(['gate_passes.secret_key' => $passKeys['secret'], 'gate_passes.public_key' => $passKeys['public']]);
    }
}
