<?php

namespace App\Exceptions\Badge;

use App\Enums\RegistrationStatus;
use App\Exceptions\DomainException;

/**
 * A real badge whose registration is no longer confirmed (cancelled, refunded, unpaid...).
 */
final class RegistrationCannotEnterException extends DomainException
{
    public function __construct(RegistrationStatus $status)
    {
        parent::__construct(__('check_in.not_valid', ['status' => str_replace('_', ' ', $status->value)]));
    }

    public function status(): int
    {
        return 422;
    }
}
