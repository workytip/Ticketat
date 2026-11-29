<?php

namespace App\Exceptions\Seating;

use App\Exceptions\DomainException;

/**
 * Seats are not chosen this way for this event.
 */
final class SeatingNotAllowedException extends DomainException
{
    public function __construct()
    {
        parent::__construct(__('seating.not_allowed'));
    }

    public function status(): int
    {
        return 422;
    }
}
