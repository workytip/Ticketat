<?php

namespace App\Actions\Invitation;

use App\Enums\InvitationStatus;
use App\Exceptions\Invitation\InvitationClosedException;
use App\Exceptions\Invitation\InvitationNotPendingException;
use App\Models\Invitation;
use App\Notifications\InvitationSent;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

/**
 * Decline (invitee), resend and revoke (organizer). Only pending, not expired invitations.
 */
final class RespondToInvitation
{
    public function decline(Invitation $invitation): Invitation
    {
        if ($invitation->status !== InvitationStatus::Pending || $invitation->isExpired()) {
            throw new InvitationClosedException;
        }

        $invitation->update(['status' => InvitationStatus::Declined, 'responded_at' => now()]);

        return $invitation;
    }

    /**
     * A new token is generated: the old link stops working (useful if the email was forwarded).
     */
    public function resend(Invitation $invitation): Invitation
    {
        $this->ensurePending($invitation, 'resent');

        $token = Str::random(40);
        $invitation->update(['token_hash' => Invitation::hashToken($token), 'sent_at' => now()]);
        Notification::route('mail', $invitation->email)->notify(new InvitationSent($invitation, $token));

        return $invitation;
    }

    public function revoke(Invitation $invitation): Invitation
    {
        $this->ensurePending($invitation, 'revoked');

        $invitation->update(['status' => InvitationStatus::Revoked]);

        return $invitation;
    }

    private function ensurePending(Invitation $invitation, string $action): void
    {
        if ($invitation->status !== InvitationStatus::Pending || $invitation->isExpired()) {
            throw new InvitationNotPendingException($action);
        }
    }
}
