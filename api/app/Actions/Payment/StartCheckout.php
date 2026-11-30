<?php

namespace App\Actions\Payment;

use App\Enums\PaymentStatus;
use App\Enums\RegistrationStatus;
use App\Exceptions\Payment\NothingToPayException;
use App\Models\Payment;
use App\Models\Registration;
use App\Services\Payments\CheckoutLine;
use App\Services\Payments\PaymentManager;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Starts paying for a registration and its guests that are awaiting payment
 * (POST /registrations/{reference}/checkout, docs/api/payments.md).
 *
 * The flow: we create a Payment row (pending) with one item per registration, ask the
 * provider for a hosted checkout page, and send the attendee there. We never see the card:
 * the provider does, and tells us the result by webhook (HandlePaymentWebhook).
 *
 * - The amount is computed here from the ticket types, never sent by the client.
 * - Calling it again while a checkout is still open returns the same checkout
 *   (no duplicate sessions when the attendee clicks "Pay" twice).
 * - The registrations' hold is extended until the checkout page expires, so someone
 *   who is paying does not lose their spot in the middle of it.
 */
final class StartCheckout
{
    public function __construct(private readonly PaymentManager $gateways) {}

    /**
     * @param  string  $gatewayName  the provider the attendee chose (stripe, paymob, fake)
     *
     * @throws NothingToPayException when nothing is awaiting payment (already paid, expired)
     */
    public function handle(Registration $registration, string $gatewayName): Payment
    {
        $unpaid = $this->unpaid($registration);

        if ($unpaid->isEmpty()) {
            throw new NothingToPayException;
        }

        if ($open = $this->openCheckout($registration, $gatewayName, $unpaid)) {
            return $open;
        }

        $gateway = $this->gateways->driver($gatewayName);

        // The payment and its items are saved before calling the provider, so the webhook
        // that comes back can always find them
        $payment = DB::transaction(function () use ($registration, $unpaid, $gateway): Payment {
            $payment = new Payment([
                'event_id' => $registration->event_id,
                'registration_id' => $registration->id,
                'gateway' => $gateway->name(),
                // Minor units (piastres, cents): integers, never floats, so no rounding errors
                'amount' => $unpaid->sum(fn (Registration $r) => $r->ticketType->price),
                'currency' => $registration->event->currency,
                'status' => PaymentStatus::Pending,
            ]);
            // Set explicitly: attendees pay without an organization context.
            $payment->organization_id = $registration->organization_id;
            $payment->save();

            $payment->items()->createMany($unpaid->map(fn (Registration $r) => [
                'registration_id' => $r->id,
                'amount' => $r->ticketType->price,
            ])->all());

            return $payment;
        });

        // The HTTP call to the provider happens outside the transaction: a slow provider
        // must not keep database rows locked
        try {
            $session = $gateway->createCheckout($payment->load('registration'), $unpaid->map(fn (Registration $r) => new CheckoutLine(
                "{$registration->event->title} · {$r->ticketType->name} · {$r->name}",
                $r->ticketType->price,
            ))->values()->all());
        } catch (Throwable $e) {
            $payment->update(['status' => PaymentStatus::Failed, 'failure_reason' => 'checkout_error']);

            throw $e;
        }

        $payment->update([
            'gateway_reference' => $session->reference,
            'checkout_url' => $session->url,
            'checkout_expires_at' => $session->expiresAt,
        ]);

        // Keep the spots for as long as the checkout page is open (only ever extended,
        // never shortened)
        Registration::withoutGlobalScopes()
            ->whereKey($unpaid->modelKeys())
            ->where('expires_at', '<', $session->expiresAt)
            ->update(['expires_at' => $session->expiresAt]);

        return $payment;
    }

    /**
     * The attendee and their guests whose spot is reserved and unpaid.
     *
     * @return Collection<int, Registration>
     */
    private function unpaid(Registration $registration): Collection
    {
        return Registration::withoutGlobalScopes()
            ->where(fn ($q) => $q->whereKey($registration->id)->orWhere('host_registration_id', $registration->id))
            ->where('status', RegistrationStatus::AwaitingPayment)
            ->where('expires_at', '>', now())
            ->with('ticketType')
            ->orderBy('id')
            ->get();
    }

    /**
     * A checkout started earlier that can be reused: same provider, still pending, its
     * page open for at least another minute, and for exactly the same registrations (if a
     * guest was added or cancelled since, the amount differs, so a new one is needed).
     *
     * @param  Collection<int, Registration>  $unpaid
     */
    private function openCheckout(Registration $registration, string $gatewayName, Collection $unpaid): ?Payment
    {
        $payment = $registration->payments()
            ->where('gateway', $gatewayName)
            ->where('status', PaymentStatus::Pending)
            ->where('checkout_expires_at', '>', now()->addMinute())
            ->with('items')
            ->latest('id')
            ->first();

        $sameItems = $payment && $payment->items->pluck('registration_id')->sort()->values()->all() === $unpaid->modelKeys();

        return $sameItems ? $payment : null;
    }
}
