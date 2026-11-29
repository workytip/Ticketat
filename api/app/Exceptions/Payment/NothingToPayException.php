<?php

namespace App\Exceptions\Payment;

use App\Exceptions\DomainException;

/**
 * No registration of this attendee is waiting for payment.
 */
final class NothingToPayException extends DomainException
{
    public function __construct()
    {
        parent::__construct(__('payments.nothing_to_pay'));
    }

    public function status(): int
    {
        return 422;
    }
}
