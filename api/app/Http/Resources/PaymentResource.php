<?php

namespace App\Http\Resources;

use App\Enums\PaymentStatus;
use App\Models\Payment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Payment
 */
final class PaymentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'gateway' => $this->gateway,
            'status' => $this->status->value,
            'amount' => $this->amount,
            'refundedAmount' => $this->refunded_amount,
            'currency' => $this->currency,
            // Send the attendee here; only while the checkout is open
            'checkoutUrl' => $this->when($this->status === PaymentStatus::Pending, $this->checkout_url),
            'checkoutExpiresAt' => $this->checkout_expires_at?->toIso8601String(),
            'paidAt' => $this->paid_at?->toIso8601String(),
            'failureReason' => $this->failure_reason,
            'items' => $this->whenLoaded('items', fn () => $this->items->map(fn ($item) => [
                'reference' => $item->registration->reference,
                'name' => $item->registration->name,
                'amount' => $item->amount,
                'refunded' => $item->refunded,
            ])->all()),
            'refunds' => $this->whenLoaded('refunds', fn () => $this->refunds->map(fn ($refund) => [
                'amount' => $refund->amount,
                // late_payment | attendee_cancelled | organizer
                'reason' => $refund->reason,
                // pending | succeeded | failed
                'status' => $refund->status->value,
                'completedAt' => $refund->completed_at?->toIso8601String(),
            ])->all()),
            'createdAt' => $this->created_at?->toIso8601String(),
        ];
    }
}
