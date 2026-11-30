<?php

namespace App\Models;

use App\Enums\PaymentStatus;
use App\Models\Concerns\BelongsToOrganization;
use App\Models\Scopes\OrganizationScope;
use Database\Factories\PaymentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One checkout attempt for one or more registrations (an invitee pays for their guests).
 * Amounts are minor units of `currency`.
 */
#[Fillable(['event_id', 'registration_id', 'gateway', 'gateway_reference', 'gateway_payment_id', 'checkout_url', 'amount', 'refunded_amount', 'currency', 'status', 'checkout_expires_at', 'paid_at', 'failure_reason'])]
class Payment extends Model
{
    use BelongsToOrganization;

    /** @use HasFactory<PaymentFactory> */
    use HasFactory;

    /**
     * Matches the column default, so new instances have it before being re-read.
     *
     * @var array<string, mixed>
     */
    protected $attributes = ['refunded_amount' => 0];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => PaymentStatus::class,
            'amount' => 'integer',
            'refunded_amount' => 'integer',
            'checkout_expires_at' => 'immutable_datetime',
            'paid_at' => 'immutable_datetime',
        ];
    }

    /**
     * Our id for this payment at the gateway ("ticketat-payment-42"), sent as the checkout
     * reference. Every gateway sends it back in its webhooks: that is how a webhook finds its
     * payment, the same way for every gateway. (The gateway_reference column is the other
     * direction: the gateway's own id, for its dashboard and for refunds.)
     */
    public function checkoutReference(): string
    {
        return 'ticketat-payment-'.$this->id;
    }

    /**
     * The payment a checkout reference points to (any organization: webhooks have none).
     */
    public static function findByCheckoutReference(?string $reference): ?self
    {
        if ($reference === null || ! preg_match('/^ticketat-payment-(\d+)$/', $reference, $match)) {
            return null;
        }

        return static::withoutGlobalScopes()->find((int) $match[1]);
    }

    /**
     * @return BelongsTo<Registration, $this>
     */
    public function registration(): BelongsTo
    {
        return $this->belongsTo(Registration::class)->withoutGlobalScope(OrganizationScope::class);
    }

    /**
     * @return BelongsTo<Event, $this>
     */
    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class)->withoutGlobalScope(OrganizationScope::class);
    }

    /**
     * @return HasMany<Refund, $this>
     */
    public function refunds(): HasMany
    {
        return $this->hasMany(Refund::class);
    }

    /**
     * @return HasMany<PaymentItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(PaymentItem::class);
    }
}
