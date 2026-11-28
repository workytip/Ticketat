<?php

namespace App\Exceptions\Invitation;

use App\Exceptions\DomainException;

/**
 * Resending or revoking an invitation that was already answered, revoked or expired.
 */
final class InvitationNotPendingException extends DomainException
{
    public function __construct(string $action)
    {
        parent::__construct(__('invitations.only_pending', ['action' => $action]));
    }

    public function status(): int
    {
        return 422;
    }
}
