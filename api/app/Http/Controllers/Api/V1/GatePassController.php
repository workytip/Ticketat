<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\CheckIn;
use App\Models\Event;
use App\Models\Organization;
use App\Services\GatePassIssuer;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Gate passes for the check-in service (ADR 0007). The scanner screen asks for one when
 * it opens and renews it while the API is reachable; check-ins then go to the Go service
 * with the pass, so the door keeps working if the API is down.
 *
 * Docs: docs/api/check-in.md
 */
final class GatePassController extends Controller
{
    public function __construct(private readonly GatePassIssuer $issuer) {}

    /**
     * 201 with a pass for the signed-in member, for this event.
     */
    public function store(Request $request, Organization $organization, Event $event): JsonResponse
    {
        Gate::authorize('create', CheckIn::class);

        return $this->respond($event, $this->issuer->issue($event, $request->user()));
    }

    /**
     * @param  array{token: string, expiresAt: CarbonImmutable}  $pass
     */
    public static function respond(Event $event, array $pass): JsonResponse
    {
        return response()->json(['data' => [
            'token' => $pass['token'],
            'expiresAt' => $pass['expiresAt']->toIso8601String(),
            'checkInUrl' => config('gate_passes.check_in_url'),
            'event' => ['id' => $event->id, 'title' => $event->title],
        ]], 201);
    }

    /**
     * For the check-in service: verifies passes offline with this key.
     */
    public function publicKey(): JsonResponse
    {
        return response()->json(['data' => [
            'algorithm' => 'Ed25519',
            'publicKey' => $this->issuer->publicKey(),
            'format' => 'JWT, "alg": "EdDSA", "aud": "'.GatePassIssuer::AUDIENCE.'"',
        ]]);
    }
}
