<?php

namespace App\Exceptions\Event;

use App\Exceptions\DomainException;

/**
 * Published events cannot be deleted. Registrations may already exist.
 */
final class EventAlreadyPublishedException extends DomainException
{
    public function __construct()
    {
        parent::__construct(__('events.cannot_delete_published'));
    }

    public function status(): int
    {
        return 422;
    }
}
