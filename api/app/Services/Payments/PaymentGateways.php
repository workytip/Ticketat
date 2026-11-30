<?php

namespace App\Services\Payments;

use Workytip\EgyptPayments\Contracts\Gateway;
use Workytip\EgyptPayments\PaymentsManager;

/**
 * The payment gateways Ticketat offers: Paymob, Kashier and the fake one from
 * workytip/laravel-egypt-payments, plus Stripe, Ticketat's own adapter registered on the
 * package's manager (AppServiceProvider). Everything else asks this class, so it never
 * needs to know which gateway comes from where.
 */
final class PaymentGateways
{
    public function __construct(private readonly PaymentsManager $manager) {}

    public function gateway(?string $name = null): Gateway
    {
        return $this->manager->gateway($name ?? $this->default());
    }

    public function default(): string
    {
        return (string) config('payments.default');
    }

    /**
     * Gateways whose keys are configured: the checkout form offers only these, and webhooks
     * for any other name are answered 404.
     *
     * @return list<string>
     */
    public function available(): array
    {
        return array_values(array_filter([
            ...$this->manager->available(),
            config('payments.gateways.stripe.secret') ? 'stripe' : null,
        ]));
    }
}
