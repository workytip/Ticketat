<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Invitation\AcceptInvitation;
use App\Actions\Invitation\RespondToInvitation;
use App\Http\Controllers\Controller;
use App\Http\Requests\Invitation\AcceptInvitationRequest;
use App\Http\Resources\PublicInvitationResource;
use App\Http\Resources\RegistrationResource;
use App\Models\Invitation;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;

/**
 * Invitee side, through the secret link: view, accept (with guests), decline.
 * Unknown or revoked tokens are a 404. Signing in is optional.
 *
 * Docs: docs/api/invitations.md
 */
final class InvitationController extends Controller
{
    public function show(string $token): PublicInvitationResource
    {
        return new PublicInvitationResource($this->find($token));
    }

    /**
     * 201 with the invitee's registration (and guests) and its management token.
     */
    public function accept(AcceptInvitationRequest $request, string $token, AcceptInvitation $action): JsonResponse
    {
        $data = $request->prepareForDatabase();
        $guests = $data['guests'] ?? [];
        unset($data['guests']);

        $result = $action->handle($this->find($token), $data, $guests, $request->user('sanctum'));

        $resource = new RegistrationResource($result['registration']->load('event', 'ticketType', 'guests'));
        $resource->manageToken = $result['token'];

        return $resource->response()->setStatusCode(201);
    }

    public function decline(string $token, RespondToInvitation $action): JsonResponse
    {
        return (new PublicInvitationResource($action->decline($this->find($token))))
            ->additional(['message' => __('invitations.declined')])->response();
    }

    private function find(string $token): Invitation
    {
        return Invitation::byToken($token)
            ->with(['event.organization', 'event.venue', 'ticketType', 'guestTicketType', 'hostRegistration'])
            ->firstOr(fn () => throw (new ModelNotFoundException)->setModel(Invitation::class));
    }
}
