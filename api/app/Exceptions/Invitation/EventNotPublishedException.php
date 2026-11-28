<?php

namespace App\Exceptions\Invitation;

use App\Exceptions\DomainException;

/**
 * Invitations can only be sent for published events.
 */
final class EventNotPublishedException extends DomainException
{
    public function __construct()
    {
        parent::__construct(__('invitations.event_not_published'));
    }

    public function status(): int
    {
        return 422;
    }
}
