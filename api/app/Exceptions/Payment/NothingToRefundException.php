<?php

namespace App\Exceptions\Payment;

use App\Exceptions\DomainException;

/**
 * Nothing was paid for the registration, or it was already refunded.
 */
final class NothingToRefundException extends DomainException
{
    public function __construct()
    {
        parent::__construct(__('registrations.nothing_to_refund'));
    }

    public function status(): int
    {
        return 422;
    }
}
