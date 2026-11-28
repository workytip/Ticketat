<?php

namespace App\Exceptions\Registration;

use App\Enums\RegistrationStatus;
use App\Exceptions\DomainException;

/**
 * For example approving a registration that was already cancelled.
 */
final class InvalidRegistrationTransitionException extends DomainException
{
    public function __construct(public readonly RegistrationStatus $from, public readonly RegistrationStatus $to)
    {
        parent::__construct(__('registrations.invalid_transition', ['from' => $from->value, 'to' => $to->value]));
    }

    public function status(): int
    {
        return 422;
    }
}
