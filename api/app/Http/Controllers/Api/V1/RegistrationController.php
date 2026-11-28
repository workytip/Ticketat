<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Registration\CancelRegistration;
use App\Actions\Registration\RegisterForEvent;
use App\Http\Controllers\Controller;
use App\Http\Requests\Registration\RegisterRequest;
use App\Http\Resources\RegistrationResource;
use App\Models\Registration;
use App\Models\Scopes\OrganizationScope;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Attendee side: register (account optional), view and cancel own registrations.
 *
 * A registration is reachable by its reference plus either the management token
 * (?token=..., from the email) or the signed-in account that created it.
 * Anything else is a 404, so references cannot be probed.
 *
 * Docs: docs/api/registrations.md
 */
final class RegistrationController extends Controller
{
    public function store(RegisterRequest $request, RegisterForEvent $action): JsonResponse
    {
        $result = $action->handle($request->event(), $request->prepareForDatabase(), $this->optionalUser($request));

        $resource = new RegistrationResource($result['registration']->load('event', 'ticketType'));
        $resource->manageToken = $result['token'];

        return $resource->response()->setStatusCode(201);
    }

    public function show(Request $request, string $reference): RegistrationResource
    {
        return new RegistrationResource($this->findOwned($request, $reference));
    }

    public function cancel(Request $request, string $reference, CancelRegistration $action): JsonResponse
    {
        $registration = $action->handle($this->findOwned($request, $reference));

        return (new RegistrationResource($registration))
            ->additional(['message' => __('registrations.cancelled')])
            ->response();
    }

    /**
     * Registrations made while signed in, newest first.
     */
    public function mine(Request $request): AnonymousResourceCollection
    {
        return RegistrationResource::collection(
            Registration::withoutGlobalScope(OrganizationScope::class)
                ->where('user_id', $request->user()->id)
                ->with('event', 'ticketType')
                ->latest('id')
                ->get(),
        );
    }

    private function findOwned(Request $request, string $reference): Registration
    {
        $registration = Registration::forAttendee($reference)->with('event', 'ticketType')->first();
        $token = (string) $request->query('token', '');
        $user = $this->optionalUser($request);

        $allowed = $registration && (
            ($token !== '' && $registration->tokenMatches($token))
            || ($user && $registration->user_id === $user->id)
        );

        if (! $allowed) {
            throw (new ModelNotFoundException)->setModel(Registration::class);
        }

        return $registration;
    }

    /**
     * These routes are public; a Bearer token is used when present.
     */
    private function optionalUser(Request $request): ?User
    {
        return $request->user('sanctum');
    }
}
