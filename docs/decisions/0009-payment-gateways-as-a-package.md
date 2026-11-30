# 0009. Payment gateways as an open-source package

- **Status:** Accepted
- **Date:** 2026-11-30

## Context

[ADR 0003](0003-payments-through-a-gateway-interface.md) put every payment provider behind one interface inside Ticketat. The Egyptian gateways (Paymob, then Kashier) are useful to any Laravel application in Egypt, and the existing open-source packages for them are old or incomplete. Their trickiest parts (webhook signatures, amounts, refunds) are also the parts that most need to be shared and reviewed.

## Decision

- The gateways move to a separate open-source package, [`workytip/laravel-egypt-payments`](https://github.com/workytip/laravel-egypt-payments): Paymob, Kashier, and a signed fake gateway, behind one `Gateway` interface (`createCheckout`, `parseWebhook`, `status`, `refund`) with provider-neutral data (`Money` in minor units, `CheckoutRequest`, `WebhookEvent`).
- **The package knows nothing about Ticketat.** It takes and returns its own data objects, never Ticketat's models. Ticketat maps: a payment is sent with the reference `ticketat-payment-{id}`, and every webhook finds its payment by that reference, the same way for every gateway.
- **Stripe stays in Ticketat** (`App\Services\Payments\StripeGateway`): it is not Egyptian, and it shows the package's extension point: it implements the package's interface and is registered with `extend('stripe', ...)`.
- **The business rules stay in Ticketat** (`HandlePaymentWebhook`, `RefundService`, late payments). The package verifies and translates; it does not decide.
- **Installed from GitHub (`dev-main`) until the first tagged version**, then from Packagist. A version is tagged only after each gateway has run against its real sandbox.

## Consequences

- Ticketat is the package's first real user, and it found three gaps before anyone else could: the fake gateway lost its state between HTTP requests, its checkout URL could not follow the app's routes, and refunds had no idempotency key. All three were fixed in the package.
- A signed webhook is no longer trusted for its amount alone: Ticketat ignores a success whose amount differs from the payment's.
- Two repositories to keep in step. A breaking change in the package is caught by Ticketat's CI, which installs it and runs the payment tests (including Paymob's documentation sample, as a guard).
