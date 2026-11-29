<?php

namespace App\Exceptions\Badge;

use App\Exceptions\DomainException;

/**
 * The badge is valid but for a different event.
 */
final class BadgeForAnotherEventException extends DomainException
{
    public function __construct()
    {
        parent::__construct(__('check_in.other_event'));
    }

    public function status(): int
    {
        return 422;
    }
}
