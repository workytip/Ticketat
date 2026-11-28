<?php

namespace App\Exceptions\Venue;

use App\Exceptions\DomainException;

/**
 * The venue has events and cannot be deleted.
 */
final class VenueInUseException extends DomainException
{
    public function __construct()
    {
        parent::__construct(__('venues.in_use'));
    }

    public function status(): int
    {
        return 422;
    }
}
