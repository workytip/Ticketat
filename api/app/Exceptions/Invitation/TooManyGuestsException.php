<?php

namespace App\Exceptions\Invitation;

use App\Exceptions\DomainException;

/**
 * More guests than the invitation allows.
 */
final class TooManyGuestsException extends DomainException
{
    public function __construct(int $allowance)
    {
        parent::__construct(__('invitations.too_many_guests', ['allowance' => $allowance]));
    }

    public function status(): int
    {
        return 422;
    }
}
