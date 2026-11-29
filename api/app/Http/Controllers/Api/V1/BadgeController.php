<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\RegistrationStatus;
use App\Exceptions\Badge\BadgeNotAvailableException;
use App\Http\Controllers\Controller;
use App\Models\Registration;
use App\Services\BadgeService;
use App\Services\BadgeSigner;
use App\Services\RegistrationAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Attendee badges (the attendee and their guests) and the public key scanners verify with.
 *
 * Docs: docs/api/check-in.md
 */
final class BadgeController extends Controller
{
    public function __construct(private readonly BadgeService $badges) {}

    /**
     * Badges of the attendee and every confirmed guest (guests without email get theirs here).
     */
    public function index(Request $request, string $reference, RegistrationAccess $access): JsonResponse
    {
        $registration = $access->findOwned($request, $reference);

        $people = Registration::withoutGlobalScopes()
            ->where(fn ($q) => $q->whereKey($registration->id)->orWhere('host_registration_id', $registration->id))
            ->where('status', RegistrationStatus::Confirmed)
            ->orderBy('id')
            ->get();

        if ($people->isEmpty()) {
            throw new BadgeNotAvailableException;
        }

        return response()->json(['data' => $people->map(fn (Registration $person) => $this->badges->badge($person))->all()]);
    }

    /**
     * For scanner apps and services that verify badges offline.
     */
    public function publicKey(BadgeSigner $signer): JsonResponse
    {
        return response()->json(['data' => [
            'algorithm' => 'Ed25519',
            'publicKey' => $signer->publicKey(),
            'format' => 'TK1.{reference}.{eventId}.{base64url signature of "TK1.{reference}.{eventId}"}',
        ]]);
    }
}
