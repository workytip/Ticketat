<?php

namespace App\Enums;

enum PaymentStatus: string
{
    /** Checkout created, waiting for the gateway. */
    case Pending = 'pending';

    case Succeeded = 'succeeded';

    /** Declined, abandoned or the checkout expired. */
    case Failed = 'failed';

    /** Some items were refunded (for example a guest whose spot was lost). */
    case PartiallyRefunded = 'partially_refunded';

    case Refunded = 'refunded';
}
