<?php

namespace App\Exceptions\Registration;

use App\Exceptions\DomainException;

/**
 * This email already has an active registration for the event.
 */
final class AlreadyRegisteredException extends DomainException
{
    public function __construct()
    {
        parent::__construct(__('registrations.already_registered'));
    }

    public function status(): int
    {
        return 422;
    }
}
