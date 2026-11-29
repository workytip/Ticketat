<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Organization;
use App\Policies\ScannerDevicePolicy;
use App\Services\ScannerDeviceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Laravel\Passport\Client;

/**
 * Organizer side: register, list and revoke scanner devices.
 *
 * Docs: docs/api/scanner-devices.md
 */
final class ScannerDeviceController extends Controller
{
    public function __construct(private readonly ScannerDeviceService $devices)
    {
        Gate::define('manage-devices', [ScannerDevicePolicy::class, 'manage']);
    }

    public function index(Organization $organization): JsonResponse
    {
        Gate::authorize('manage-devices');

        return response()->json(['data' => $this->devices->list($organization)->map(fn (Client $client) => $this->present($client))->all()]);
    }

    /**
     * 201 with the client secret. It is shown once and cannot be read again.
     */
    public function store(Request $request, Organization $organization): JsonResponse
    {
        Gate::authorize('manage-devices');
        $data = $request->validate(['name' => ['required', 'string', 'max:100']]);

        $client = $this->devices->create($organization, $data['name']);

        return response()->json(['data' => [
            ...$this->present($client),
            'clientSecret' => $client->plainSecret,
            'tokenUrl' => route('passport.token'),
            'scope' => 'badges:scan',
        ]], 201);
    }

    public function destroy(Organization $organization, string $device): JsonResponse
    {
        Gate::authorize('manage-devices');

        $this->devices->revoke($this->devices->find($organization, $device));

        return response()->json(['message' => __('devices.revoked')]);
    }

    /**
     * @return array<string, mixed>
     */
    private function present(Client $client): array
    {
        return [
            'clientId' => $client->getKey(),
            'name' => $client->name,
            'revoked' => (bool) $client->revoked,
            'lastTokenAt' => $this->devices->lastTokenAt($client),
            'createdAt' => $client->created_at?->toIso8601String(),
        ];
    }
}
