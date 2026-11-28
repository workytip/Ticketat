<?php

namespace App\Exceptions\Registration;

use App\Exceptions\DomainException;

/**
 * No spots are left for this ticket type.
 */
final class SoldOutException extends DomainException
{
    public function __construct()
    {
        parent::__construct(__('registrations.sold_out'));
    }

    public function status(): int
    {
        return 409;
    }
}
