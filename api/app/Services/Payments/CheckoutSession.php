<?php

namespace App\Services\Payments;

use Carbon\CarbonImmutable;

/**
 * What a gateway returns after creating a checkout: where to send the attendee.
 */
final readonly class CheckoutSession
{
    public function __construct(
        public string $reference,
        public string $url,
        public CarbonImmutable $expiresAt,
    ) {}
}
