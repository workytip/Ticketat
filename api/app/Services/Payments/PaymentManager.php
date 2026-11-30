<?php

namespace App\Services\Payments;

use App\Services\Payments\Gateways\FakeGateway;
use App\Services\Payments\Gateways\PaymobGateway;
use App\Services\Payments\Gateways\StripeGateway;
use Illuminate\Support\Manager;
use InvalidArgumentException;
use Stripe\StripeClient;

/**
 * Picks a gateway by name, the same way Laravel picks mail or cache drivers:
 * app(PaymentManager::class)->driver('stripe').
 *
 * How Laravel's Manager works: driver('stripe') calls createStripeDriver() the first
 * time, keeps the object, and returns the same one afterwards. driver() with no name
 * uses getDefaultDriver() (PAYMENT_GATEWAY in .env). Adding a provider = one
 * create{Name}Driver() method and one class implementing PaymentGateway.
 *
 * @method PaymentGateway driver(string|null $driver = null)
 */
final class PaymentManager extends Manager
{
    public function getDefaultDriver(): string
    {
        return $this->config->get('payments.default');
    }

    /**
     * Gateways the API accepts right now: those whose keys are in .env. The checkout form
     * shows only these, so a missing key never produces a broken payment button.
     *
     * @return list<string>
     */
    public function available(): array
    {
        return array_values(array_filter([
            $this->config->get('payments.gateways.stripe.secret') ? 'stripe' : null,
            $this->config->get('payments.gateways.paymob.secret_key') ? 'paymob' : null,
            $this->config->get('payments.gateways.fake.enabled') ? 'fake' : null,
        ]));
    }

    protected function createStripeDriver(): PaymentGateway
    {
        return new StripeGateway(
            new StripeClient((string) $this->config->get('payments.gateways.stripe.secret')),
            (string) $this->config->get('payments.gateways.stripe.webhook_secret'),
        );
    }

    protected function createPaymobDriver(): PaymentGateway
    {
        $config = $this->config->get('payments.gateways.paymob');

        return new PaymobGateway(
            (string) $config['secret_key'],
            (string) $config['public_key'],
            (string) $config['hmac_secret'],
            array_map('intval', array_filter(explode(',', (string) $config['integration_ids']))),
            rtrim((string) $config['base_url'], '/'),
        );
    }

    /**
     * A pretend provider for local development, tests and the demo (PAYMENT_FAKE_ENABLED).
     * Refused when disabled, so it can never take "payments" in production.
     */
    protected function createFakeDriver(): PaymentGateway
    {
        if (! $this->config->get('payments.gateways.fake.enabled')) {
            throw new InvalidArgumentException('The fake payment gateway is disabled.');
        }

        return new FakeGateway;
    }
}
