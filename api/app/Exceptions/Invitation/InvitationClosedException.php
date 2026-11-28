<?php

namespace App\Exceptions\Invitation;

use App\Exceptions\DomainException;

/**
 * The invitation has expired, was already answered, or the event has started.
 */
final class InvitationClosedException extends DomainException
{
    public function __construct()
    {
        parent::__construct(__('invitations.closed'));
    }

    public function status(): int
    {
        return 422;
    }
}
