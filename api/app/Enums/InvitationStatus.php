<?php

namespace App\Enums;

/**
 * "Expired" is not stored: a pending invitation past expires_at is expired
 * (Invitation::isExpired()), so nothing needs a job to update it.
 */
enum InvitationStatus: string
{
    case Pending = 'pending';
    case Accepted = 'accepted';
    case Declined = 'declined';
    case Revoked = 'revoked';
}
