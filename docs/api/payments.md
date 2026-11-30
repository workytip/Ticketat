# Payments

Paid registrations (`awaiting_payment`) are paid on the **provider's hosted checkout page**. Ticketat never sees card details. The provider then calls a **webhook**, which confirms the registrations.

| Method | Endpoint | Who |
|---|---|---|
| POST | [`/registrations/{reference}/checkout`](#start-a-checkout) | The attendee (token or account) |
| GET | [`/registrations/{reference}/payments`](#payment-history) | The attendee |
| POST | [`/webhooks/{gateway}`](#webhooks) | The payment provider (signed) |
| GET | [`/organizations/{slug}/events/{id}/payments`](#organizer) | Owner, manager |
| POST | [`/organizations/{slug}/events/{id}/registrations/{registrationId}/refund`](#organizer-refund) | Owner, manager |
| GET/POST | [`/fake-gateway/{reference}` `/pay` `/fail`](#fake-gateway) | Local development only |

## Gateways

| Gateway | When | Needs |
|---|---|---|
| `fake` | Local development and tests (default) | Nothing |
| `stripe` | Real card payments (test mode while developing) | `STRIPE_SECRET`, `STRIPE_WEBHOOK_SECRET` |
| `paymob` | Card and wallet payments in Egypt | `PAYMOB_SECRET_KEY`, `PAYMOB_PUBLIC_KEY`, `PAYMOB_HMAC_SECRET`, `PAYMOB_INTEGRATION_IDS` (`PAYMOB_API_KEY` for status checks) |
| `kashier` | Card and wallet payments in Egypt | `KASHIER_MERCHANT_ID`, `KASHIER_SECRET_KEY`, `KASHIER_API_KEY`, `KASHIER_MODE` |

Paymob, Kashier and the fake gateway come from Ticketat's open-source package [`workytip/laravel-egypt-payments`](https://github.com/workytip/laravel-egypt-payments) ([ADR 0009](../decisions/0009-payment-gateways-as-a-package.md)); Stripe is Ticketat's own adapter, registered on the same manager. Every gateway implements the package's `Gateway` interface (Strategy pattern), and `App\Services\Payments\PaymentGateways` picks one by name. Checkout, webhook and refund code never mention a specific provider. See [ADR 0003](../decisions/0003-payments-through-a-gateway-interface.md).

Every checkout is sent with our reference, `ticketat-payment-{id}`; every gateway sends it back in its webhooks, and that is how a webhook finds its payment, when the gateway signs it. When it does not (Paymob), the payment is found by the gateway's own signed id instead (`WebhookEvent::isSigned()`).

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

- **Authenticity:** the provider's signature is verified (Stripe: `Stripe-Signature`; Paymob: `hmac`; Kashier: `x-kashier-signature`; fake: HMAC with `APP_KEY`). Invalid → `400`.
- **Amount:** a correctly signed success for another amount than the payment's is ignored (and logged): the signature proves who sent it, not that it pays for this checkout.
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

### Paymob callbacks

Paymob calls `POST /api/v1/webhooks/paymob?hmac=...` (set this URL as the transaction processed callback, or it is sent per checkout as `notification_url`).

- **HMAC:** SHA-512 with the account **HMAC secret** over fields of `obj` in a fixed order (the package's `PaymobSignature`). A Ticketat test still checks the string against the sample of Paymob's docs, as a guard on the package.
- The payment is found by `obj.order.id`, Paymob's order id, stored when the checkout opened. Not by `obj.order.merchant_order_id` (our reference): the HMAC does not cover it, so a real callback with a changed reference could otherwise confirm someone else's payment (a test reproduces it).
- `success: true` and not pending → succeeded; `success: false` → failed; pending, refund and void notifications → ignored.
- Paymob sends no event id, so the idempotency key is the transaction id plus its state.

> **Verify in the Paymob sandbox before going live.** The requests follow Paymob's official Postman collections, but the HMAC page was unreachable when the package was written. Paymob refunds have no idempotency key: see the note in `ProcessRefund`.

### Kashier webhooks

Kashier calls `POST /api/v1/webhooks/kashier` (sent per checkout as `serverWebhook`). The signature (`x-kashier-signature`, HMAC-SHA256 with the Payment API key over the sorted `signatureKeys`) is checked by the package. `pay`/`capture` with `SUCCESS` → succeeded, `FAILURE` → failed, others ignored. Refunds use Kashier's order id, stored on the payment when it succeeds.

### Testing with real Stripe (test mode, free)

1. Create a Stripe account and copy the **test** secret key (`sk_test_...`) into `STRIPE_SECRET`.
2. Install the [Stripe CLI](https://docs.stripe.com/stripe-cli) and forward webhooks:
   ```bash
   stripe listen --forward-to localhost:8000/api/v1/webhooks/stripe
   ```
   Copy the printed `whsec_...` into `STRIPE_WEBHOOK_SECRET`.
3. Start a checkout with `"gateway": "stripe"`, open `checkoutUrl`, pay with card `4242 4242 4242 4242`, any future date and CVC.

---

## Refunds

| Trigger | When | Amount |
|---|---|---|
| Attendee cancels | Before the event's `refundDeadline` | Everything paid for them and their guests |
| Attendee cancels | After the deadline, or no deadline set | Nothing (the message says so) |
| Organizer refunds | Any time | Everything paid for the registration and its guests |
| Late payment | The spot was lost before the payment arrived | That part |

How it works:

1. The paid items are linked to a new **refund** (`pending`) in the same transaction, so the same money can never be refunded twice.
2. The **`ProcessRefund` job** (queue) asks the provider, with the idempotency key `refund-{id}`. Cancelling never waits on the provider.
3. On success the refund becomes `succeeded`, the items `refunded`, and the payment `partially_refunded` or `refunded`.
4. If the provider fails, the job retries after 1 minute, 5 minutes, 15 minutes and 1 hour. After 5 attempts the refund is `failed` with `lastError`, for a person to handle; the items stay reserved.

Refunds appear on payments:

```json
"refunds": [
  { "amount": 500000, "reason": "attendee_cancelled", "status": "succeeded", "completedAt": "2026-11-29T19:13:59+00:00" }
]
```

`reason`: `late_payment`, `attendee_cancelled`, `organizer`. `status`: `pending`, `succeeded`, `failed`.

### Organizer refund

`POST /api/v1/organizations/{slug}/events/{id}/registrations/{registrationId}/refund`

Owners and managers. Refunds in full, whatever the deadline, and cancels the registration and its guests if they still hold a spot (seats are released).

**200 OK**

```json
{
  "data": { "id": 12, "reference": "TK-7Q2M9XKA", "status": "cancelled", "...": "..." },
  "message": "Refund started.",
  "refund": { "amount": 1000000, "currency": "EGP" }
}
```

**422** `{ "message": "Nothing to refund for this registration." }` when nothing was paid or it was already refunded. **403** for staff.

---

## Start a checkout

`POST /api/v1/registrations/{reference}/checkout?token={manageToken}`

| Field | Type | Rules |
|---|---|---|
| `gateway` | string | optional, a configured gateway (`fake`, `stripe`, `paymob`). Default: `PAYMENT_GATEWAY`. |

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
| `GET /api/v1/fake-gateway/{reference}` | Shows amount, status, and the pay/fail URLs (`{reference}` is `ticketat-payment-{id}`) |
| `POST /api/v1/fake-gateway/{reference}/pay` | Sends a signed "succeeded" webhook through the real webhook pipeline |
| `POST /api/v1/fake-gateway/{reference}/fail` | Sends a signed "failed" webhook |

The frontend can use it to build and demo the whole flow without any provider account.

---

## Code map

| Concern | File |
|---|---|
| Gateway interface, data, Paymob, Kashier, fake | the package [`workytip/laravel-egypt-payments`](https://github.com/workytip/laravel-egypt-payments), configured in `config/egypt-payments.php` |
| Choosing a gateway | `app/Services/Payments/PaymentGateways.php`, `config/payments.php` |
| Stripe (Ticketat's own adapter) | `app/Services/Payments/StripeGateway.php`, registered in `AppServiceProvider` |
| Refunds | `app/Services/RefundService.php`, `app/Jobs/ProcessRefund.php`, `app/Actions/Payment/RefundRegistration.php` |
| Start a checkout | `app/Actions/Payment/StartCheckout.php` |
| Webhooks: dedupe, confirm, late payments, refunds | `app/Actions/Payment/HandlePaymentWebhook.php` |
| Controllers | `app/Http/Controllers/Api/V1/PaymentController.php`, `EventPaymentController.php`, `FakeGatewayController.php` |
| Tests | `tests/Feature/Payments/*` (Stripe and Paymob calls faked, no network) |
