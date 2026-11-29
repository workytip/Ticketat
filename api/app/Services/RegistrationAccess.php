<?php

namespace App\Services;

use App\Models\Registration;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;

/**
 * Who may open a registration from the attendee side: its reference plus either the
 * management token (?token=, from the email link) or the signed-in account that created it.
 * Anything else is a 404, so references cannot be probed.
 */
final class RegistrationAccess
{
    /**
     * @throws ModelNotFoundException
     */
    public function findOwned(Request $request, string $reference): Registration
    {
        $registration = Registration::forAttendee($reference)->with('event', 'ticketType')->first();
        $token = (string) $request->query('token', '');
        $user = $request->user('sanctum');

        $allowed = $registration && (
            ($token !== '' && $registration->tokenMatches($token))
            || ($user && $registration->user_id === $user->id)
        );

        if (! $allowed) {
            throw (new ModelNotFoundException)->setModel(Registration::class);
        }

        return $registration;
    }
}
