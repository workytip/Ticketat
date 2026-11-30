<?php

namespace App\Actions\Payment;

use App\Enums\PaymentStatus;
use App\Enums\RegistrationStatus;
use App\Exceptions\Payment\NothingToPayException;
use App\Models\Payment;
use App\Models\Registration;
use App\Services\Payments\PaymentGateways;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;
use Workytip\EgyptPayments\Data\CheckoutRequest;
use Workytip\EgyptPayments\Data\Customer;
use Workytip\EgyptPayments\Data\Item;
use Workytip\EgyptPayments\Data\Money;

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
    public function __construct(private readonly PaymentGateways $gateways) {}

    /**
     * @param  string  $gatewayName  the provider the attendee chose (stripe, paymob, fake)
     *
     * @throws NothingToPayException when nothing is awaiting payment (already paid, expired)
     */
    public function handle(Registration $registration, string $gatewayName): Payment
    {
        // One checkout at a time per registration. Without this, a double click on "Pay"
        // sends two requests that both find no open checkout and both create one, and the
        // attendee could pay twice.
        //
        // A database row lock cannot cover this: the gateway is called over HTTP in the
        // middle, and a row lock lives only as long as a transaction. Cache::lock() is an
        // atomic lock shared by every PHP process (stored in the cache: Redis or the
        // database table cache_locks). The second request waits for the first (up to 15 s),
        // then finds its open checkout and returns it. The lock expires by itself after
        // 30 s, so a crashed request cannot block the attendee forever.
        return Cache::lock("checkout:registration:{$registration->id}", 30)
            ->block(15, fn () => $this->start($registration, $gatewayName));
    }

    private function start(Registration $registration, string $gatewayName): Payment
    {
        $unpaid = $this->unpaid($registration);

        if ($unpaid->isEmpty()) {
            throw new NothingToPayException;
        }

        if ($open = $this->openCheckout($registration, $gatewayName, $unpaid)) {
            return $open;
        }

        $gateway = $this->gateways->gateway($gatewayName);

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
        // must not keep database rows locked. One request shape for every gateway
        // (workytip/laravel-egypt-payments); the reference ("ticketat-payment-42") comes back
        // in the webhook and finds this payment again.
        try {
            $checkout = $gateway->createCheckout(new CheckoutRequest(
                reference: $payment->checkoutReference(),
                money: new Money($payment->amount, $payment->currency),
                customer: Customer::fromFullName($registration->name, $registration->email, $registration->phone),
                items: $unpaid->map(fn (Registration $r) => new Item(
                    "{$registration->event->title} · {$r->ticketType->name} · {$r->name}",
                    $r->ticketType->price,
                ))->values()->all(),
                returnUrl: config('payments.success_url').'?payment='.$payment->id,
                webhookUrl: route('v1.webhooks.payments', $gateway->name()),
                expiresInMinutes: (int) config('payments.checkout_minutes'),
                description: $registration->event->title,
            ));
        } catch (Throwable $e) {
            $payment->update(['status' => PaymentStatus::Failed, 'failure_reason' => 'checkout_error']);

            throw $e;
        }

        $payment->update([
            'gateway_reference' => $checkout->gatewayReference,
            'checkout_url' => $checkout->url,
            'checkout_expires_at' => $checkout->expiresAt,
        ]);

        // Keep the spots for as long as the checkout page is open (only ever extended,
        // never shortened)
        Registration::withoutGlobalScopes()
            ->whereKey($unpaid->modelKeys())
            ->where('expires_at', '<', $checkout->expiresAt)
            ->update(['expires_at' => $checkout->expiresAt]);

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
