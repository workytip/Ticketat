<?php

namespace App\Services\Payments;

/**
 * One line on the checkout page: "VIP · Sara Ali", 500000 (minor units).
 */
final readonly class CheckoutLine
{
    public function __construct(
        public string $name,
        public int $amount,
    ) {}
}
