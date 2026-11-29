<?php

namespace App\Exceptions\Badge;

use App\Exceptions\DomainException;

/**
 * Not a Ticketat badge, damaged, or its signature does not match (forged or edited).
 */
final class InvalidBadgeException extends DomainException
{
    public function __construct()
    {
        parent::__construct(__('check_in.invalid_badge'));
    }

    public function status(): int
    {
        return 422;
    }
}
