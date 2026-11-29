<?php

namespace App\Exceptions\Badge;

use App\Exceptions\DomainException;

/**
 * Only confirmed registrations have badges.
 */
final class BadgeNotAvailableException extends DomainException
{
    public function __construct()
    {
        parent::__construct(__('check_in.badge_not_ready'));
    }

    public function status(): int
    {
        return 422;
    }
}
