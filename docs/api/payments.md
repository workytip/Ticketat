# Payments

Paid registrations (`awaiting_payment`) are paid on the **provider's hosted checkout page**. Ticketat never sees card details. The provider then calls a **webhook**, which confirms the registrations.

| Method | Endpoint | Who |
|---|---|---|
| POST | [`/registrations/{reference}/checkout`](#start-a-checkout) | The attendee (token or account) |
| GET | [`/registrations/{reference}/payments`](#payment-history) | The attendee |
| POST | [`/webhooks/{gateway}`](#webhooks) | The payment provider (signed) |
| GET | [`/organizations/{slug}/events/{id}/payments`](#organizer) | Owner, manager |
| GET/POST | [`/fake-gateway/{reference}` `/pay` `/fail`](#fake-gateway) | Local development only |

## Gateways

| Gateway | When | Needs |
|---|---|---|
| `fake` | Local development and tests (default) | Nothing |
| `stripe` | Real card payments (test mode while developing) | `STRIPE_SECRET`, `STRIPE_WEBHOOK_SECRET` |
| `paymob` | Next pull request | |

Every gateway implements the same `PaymentGateway` interface (Strategy pattern), and `PaymentManager` picks one by name. Checkout and webhook code never mention a specific provider, so adding Paymob is one new class. See [ADR 0003](../decisions/0003-payments-through-a-gateway-interface.md).

## Flow

```
Attendee            API                         Provider
   │ POST /checkout   │                              │
   │─────────────────▶│ amount from ticket types     │
   │                  │ create checkout ────────────▶│
   │ { checkoutUrl }  │◀──── session id + url ───────│
   │◀─────────────────│                              │
   │ open checkoutUrl, pay ─────────────────────────▶│
   │                  │◀── POST /webhooks/{gateway} ─│ (signed, may be retried)
   │                  │ verify, dedupe, confirm      │
   │ email: confirmed │                              │
```

The success page the provider redirects to is **not** proof of payment (anyone can open that URL). Only the signed webhook confirms registrations.

## Rules

- **The amount is computed on the server** from the ticket types; any `amount` sent by the client is ignored.
- One checkout covers the attendee **and their guests** awaiting payment (an invitee pays for their guests). Each covered registration and its price at that moment is stored in `payment_items`, so later price changes do not alter past payments.
- Calling checkout again while a checkout is still open returns **the same checkout** (no duplicate charges from double clicks).
- Starting a checkout **extends the hold** of the covered registrations until the checkout page expires (30 minutes), so nobody loses their spot while paying.
- A failed payment leaves the registrations `awaiting_payment` until their hold ends; the attendee can start a new checkout.

### Late payments

The provider may confirm a payment after the hold ended (slow bank, delayed webhook). For each covered registration, under the ticket type lock:

| Situation | Result |
|---|---|
| Still within its hold | Confirmed |
| Hold ended, spot still free | Confirmed |
| Hold ended and the spot was taken, or the registration was cancelled | **That part is refunded automatically** |

The payment becomes `partially_refunded` or `refunded` accordingly.

## Webhooks

`POST /api/v1/webhooks/{gateway}`

- **Authenticity:** the provider's signature is verified (Stripe: `Stripe-Signature`; fake: HMAC with `APP_KEY`). Invalid → `400`.
- **Idempotency:** every event is stored in `payment_events` with a unique `(gateway, gateway_event_id)`. Providers retry deliveries; a retried event returns `200` with `"result": "duplicate"` and does nothing.
- A succeeded payment receiving another success returns `"result": "ignored"`.
- Gateways that are not configured return `404`.

```json
{ "received": true, "result": "processed" }
```

### Stripe events

| Stripe event | Effect |
|---|---|
| `checkout.session.completed` with `payment_status: paid` | Succeeded |
| `checkout.session.async_payment_succeeded` | Succeeded |
| `checkout.session.async_payment_failed` | Failed |
| `checkout.session.expired` | Failed (`expired`) |

### Testing with real Stripe (test mode, free)

1. Create a Stripe account and copy the **test** secret key (`sk_test_...`) into `STRIPE_SECRET`.
2. Install the [Stripe CLI](https://docs.stripe.com/stripe-cli) and forward webhooks:
   ```bash
   stripe listen --forward-to localhost:8000/api/v1/webhooks/stripe
   ```
   Copy the printed `whsec_...` into `STRIPE_WEBHOOK_SECRET`.
3. Start a checkout with `"gateway": "stripe"`, open `checkoutUrl`, pay with card `4242 4242 4242 4242`, any future date and CVC.

---

## Start a checkout

`POST /api/v1/registrations/{reference}/checkout?token={manageToken}`

| Field | Type | Rules |
|---|---|---|
| `gateway` | string | optional, a configured gateway (`fake`, `stripe`). Default: `PAYMENT_GATEWAY`. |

**201 Created**

```json
{
  "data": {
    "id": 1,
    "gateway": "fake",
    "status": "pending",
    "amount": 500000,
    "refundedAmount": 0,
    "currency": "EGP",
    "checkoutUrl": "http://localhost:8000/api/v1/fake-gateway/fake_tLIfUQ0j2vgmgmlWVQEHwgV4",
    "checkoutExpiresAt": "2026-11-29T19:07:41+00:00",
    "paidAt": null,
    "failureReason": null,
    "items": [
      { "reference": "TK-MB47MQRT", "name": "Sara Ali", "amount": 500000, "refunded": false }
    ],
    "createdAt": "2026-11-29T18:37:41+00:00"
  }
}
```

Send the attendee to `checkoutUrl`. It is only included while the payment is `pending`.

**Errors:** `404` wrong token, `422` nothing awaiting payment (`Nothing is waiting for payment on this registration.`) or a gateway that is not configured (`errors.gateway`).

## Payment history

`GET /api/v1/registrations/{reference}/payments?token={manageToken}`

Every attempt, newest first (same shape as above).

| `status` | Meaning |
|---|---|
| `pending` | Checkout open |
| `succeeded` | Paid |
| `failed` | Declined, abandoned or expired (`failureReason`) |
| `partially_refunded` | Paid, part refunded (late payment for a lost spot) |
| `refunded` | Paid, fully refunded |

---

## Organizer

`GET /api/v1/organizations/{slug}/events/{id}/payments`

Owners and managers (`payments.view`). Paginated payments (`status`, `perPage` filters) plus a money **summary** in minor units:

```json
{
  "data": [ ... ],
  "links": { ... },
  "meta": { ... },
  "summary": { "currency": "EGP", "collected": 1100000, "refunded": 100000, "net": 1000000, "payments": 2 }
}
```

`collected` counts paid payments (including partly or fully refunded ones); `net = collected - refunded`.

---

## Fake gateway

Enabled when `APP_ENV` is not `production` (or `PAYMENT_FAKE_ENABLED=true`). Its "checkout page" is part of the API:

| Request | Effect |
|---|---|
| `GET /api/v1/fake-gateway/{reference}` | Shows amount, status, and the pay/fail URLs |
| `POST /api/v1/fake-gateway/{reference}/pay` | Sends a signed `payment.succeeded` webhook through the real webhook pipeline |
| `POST /api/v1/fake-gateway/{reference}/fail` | Sends a signed `payment.failed` webhook |

The frontend can use it to build and demo the whole flow without any provider account.

---

## Code map

| Concern | File |
|---|---|
| Gateway interface and DTOs | `app/Services/Payments/PaymentGateway.php`, `CheckoutLine.php`, `CheckoutSession.php`, `WebhookEvent.php` |
| Choosing a gateway | `app/Services/Payments/PaymentManager.php`, `config/payments.php` |
| Providers | `app/Services/Payments/Gateways/StripeGateway.php`, `FakeGateway.php` |
| Start a checkout | `app/Actions/Payment/StartCheckout.php` |
| Webhooks: dedupe, confirm, late payments, refunds | `app/Actions/Payment/HandlePaymentWebhook.php` |
| Controllers | `app/Http/Controllers/Api/V1/PaymentController.php`, `EventPaymentController.php`, `FakeGatewayController.php` |
| Tests | `tests/Feature/Payments/*` (Stripe calls recorded, no network) |
