<?php

namespace App\Exceptions\Badge;

use App\Exceptions\DomainException;

/**
 * Outside the check-in window (before it opens or after the event ends).
 */
final class CheckInClosedException extends DomainException
{
    public function __construct()
    {
        parent::__construct(__('check_in.closed'));
    }

    public function status(): int
    {
        return 422;
    }
}
