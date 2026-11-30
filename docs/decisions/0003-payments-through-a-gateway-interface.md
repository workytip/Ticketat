# 0003. Payments through a gateway interface, confirmed only by webhooks

- **Status:** Accepted. The gateways themselves moved to a package in [ADR 0009](0009-payment-gateways-as-a-package.md); the decisions below still hold.
- **Date:** 2026-11-29

## Context

Ticketat needs card payments in Egypt (Paymob) and internationally (Stripe), and a way to develop and demo the whole flow without provider accounts. Providers differ in APIs, webhook formats and signatures, but the business rules (what to charge, what confirms a registration, what to refund) are the same.

## Decision

- **Strategy pattern:** a `PaymentGateway` interface with four operations (`createCheckout`, `parseWebhook`, `refund`, `name`). Each provider is one class. A `PaymentManager` (Laravel `Manager`) resolves a gateway by name, like Laravel's mail and cache drivers.
- Gateways translate provider events into a provider-neutral `WebhookEvent` (`succeeded`, `failed`, `ignored`). `HandlePaymentWebhook` contains all business rules and knows no provider.
- **Hosted checkout pages**, so card data never reaches Ticketat (smaller PCI scope).
- **Only signed webhooks confirm payments.** The redirect back from the provider is not trusted.
- **Idempotency in two places:** webhook events are stored with a unique `(gateway, gateway_event_id)`, and the payment row is locked and its status checked before acting. Outgoing Stripe calls carry idempotency keys.
- A **Fake gateway** implements the same interface (signed webhooks with `APP_KEY`), so tests and local development use the real webhook pipeline.

## Consequences

- Adding Paymob is a new class plus its config; checkout, webhooks and refunds do not change (Open/Closed, Dependency Inversion).
- Tests run without network: the Fake gateway covers the flow, and Stripe's HTTP client is replaced by a recorder to check the exact requests.
- Webhooks can arrive late or out of order. The rules for late payments (confirm if the spot is still free, otherwise refund that part) live in one action.
- A failed or slow provider call during checkout leaves a `failed` payment row; the attendee can retry.

## Update (2026-11-29): Paymob and refunds

- Paymob was added as one new class, `PaymobGateway`; checkout, webhook and refund code did not change, as intended.
- The `refund()` operation now receives an idempotency key (`refund-{refundId}`). Refunds go through a `refunds` table and a queued `ProcessRefund` job with retries, so cancelling never waits on a provider and the same items can never be refunded twice.
- Paymob's webhook HMAC follows its official documentation and is tested against the documentation's sample. Its intention, checkout URL and refund endpoints could not be checked against the official reference and must be verified in the sandbox.

