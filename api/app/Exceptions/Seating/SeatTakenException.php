<?php

namespace App\Exceptions\Seating;

use App\Exceptions\DomainException;

/**
 * Someone else got the seat first.
 */
final class SeatTakenException extends DomainException
{
    public function __construct()
    {
        parent::__construct(__('seating.seat_taken'));
    }

    public function status(): int
    {
        return 409;
    }
}
