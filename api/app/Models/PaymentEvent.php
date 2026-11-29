<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * A received webhook (audit log + idempotency key).
 */
#[Fillable(['gateway', 'gateway_event_id', 'type', 'payment_id', 'payload'])]
class PaymentEvent extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['payload' => 'array'];
    }
}
