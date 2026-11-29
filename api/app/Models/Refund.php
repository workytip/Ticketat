<?php

namespace App\Models;

use App\Enums\RefundStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Money given back for some items of a payment. Processed by the ProcessRefund job.
 */
#[Fillable(['payment_id', 'amount', 'reason', 'status', 'attempts', 'last_error', 'requested_by', 'completed_at'])]
class Refund extends Model
{
    public const REASON_LATE_PAYMENT = 'late_payment';

    public const REASON_ATTENDEE_CANCELLED = 'attendee_cancelled';

    public const REASON_ORGANIZER = 'organizer';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => RefundStatus::class,
            'amount' => 'integer',
            'completed_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<Payment, $this>
     */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class)->withoutGlobalScopes();
    }

    /**
     * @return HasMany<PaymentItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(PaymentItem::class);
    }
}
