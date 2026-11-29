<?php

namespace App\Exceptions\Seating;

use App\Exceptions\DomainException;

/**
 * Registration is pending approval or no longer active.
 */
final class RegistrationCannotSitException extends DomainException
{
    public function __construct()
    {
        parent::__construct(__('seating.registration_cannot_sit'));
    }

    public function status(): int
    {
        return 422;
    }
}
