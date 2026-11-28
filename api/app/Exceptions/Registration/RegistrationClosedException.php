<?php

namespace App\Exceptions\Registration;

use App\Exceptions\DomainException;

/**
 * The event has started; registration and cancellation are closed.
 */
final class RegistrationClosedException extends DomainException
{
    public function __construct()
    {
        parent::__construct(__('registrations.closed'));
    }

    public function status(): int
    {
        return 422;
    }
}
