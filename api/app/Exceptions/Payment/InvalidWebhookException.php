<?php

namespace App\Exceptions\Payment;

use App\Exceptions\DomainException;

/**
 * Bad signature or payload: the request did not come from the provider.
 */
final class InvalidWebhookException extends DomainException
{
    public function __construct()
    {
        parent::__construct('Invalid webhook.');
    }

    public function status(): int
    {
        return 400;
    }
}
