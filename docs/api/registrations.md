# Registrations

A **registration** is one attendee's place at an event: one person, one ticket type, one (future) badge. Attendees **do not need an account**. Organizers see the attendee list and approve registrations when the ticket type requires it.

See [conventions](conventions.md) for headers, money and pagination, and [events](events.md) for ticket types.

| Method | Endpoint | Who |
|---|---|---|
| POST | [`/events/{eventSlug}/registrations`](#register) | Anyone (signing in is optional) |
| GET | [`/registrations/{reference}`](#view-a-registration) | The attendee (token or account) |
| POST | [`/registrations/{reference}/cancel`](#cancel) | The attendee (token or account) |
| GET | [`/me/registrations`](#my-registrations) | Signed-in user |
| GET | [`/organizations/{slug}/events/{id}/registrations`](#attendee-list) | Members |
| POST | [`/organizations/{slug}/events/{id}/registrations/{registrationId}/approve`](#approve-or-reject) | Owner, manager |
| POST | [`/organizations/{slug}/events/{id}/registrations/{registrationId}/reject`](#approve-or-reject) | Owner, manager |

## Statuses

```
                 ┌─ requires approval ─▶ pending_approval ──approve──┐
register ────────┤                            │ reject ▶ rejected   │
                 ├─ free ───────────────────────────────────────────┼─▶ confirmed
                 └─ paid ─▶ awaiting_payment ◀── approve (paid) ────┘       ▲
                                │   └──────── paid (webhook) ───────────────┘
                                └─ window passed ▶ expired

pending_approval / awaiting_payment / confirmed ── cancel ▶ cancelled
```

| Status | Holds a spot | Meaning |
|---|:---:|---|
| `pending_approval` | ✓ | Waiting for the organizer |
| `awaiting_payment` | ✓ until `expiresAt` | Spot reserved while the attendee pays ([payments](payments.md)) |
| `confirmed` | ✓ | Attending |
| `rejected` | ✗ | Refused by the organizer (final) |
| `expired` | ✗ | Not paid in time (final) |
| `cancelled` | ✗ | Cancelled by the attendee (final) |

Any other change (for example approving a cancelled registration) returns `422`:

```json
{ "message": "A cancelled registration cannot become confirmed." }
```

**Payment windows** (configurable in `config/registrations.php`):

| Situation | Window |
|---|---|
| Paid ticket, right after registering | 15 minutes |
| Paid ticket, after the organizer approves | 48 hours (the attendee comes back from the email) |

`php artisan registrations:expire` runs **every minute** (scheduler) and marks unpaid registrations as expired. Capacity does not wait for it: an unpaid registration past its `expiresAt` already stops counting.

> **Run the scheduler** locally with `php artisan schedule:work`, and in production with a cron entry for `php artisan schedule:run`. **Emails are queued**: run `php artisan queue:work`.

## Invitations and guests

Registrations are also created by accepting an [invitation](invitations.md): one for the invitee and one per guest. Guests may have no email. The organizer's list shows where each registration came from:

| `source` | Meaning |
|---|---|
| `public` | Registered through the public event page |
| `invitation` | The invitee of an invitation |
| `guest` | A guest; `guestOf` is the invitee's reference |

Cancelling an invitee's registration also cancels their guests.

When a registration is cancelled, rejected or expires, its [seat](seating.md) is released automatically.

## Capacity and concurrency

A ticket type never gets more active registrations than its `capacity`, even when many people register for the last spots at the same moment.

While counting, the ticket type row is locked (`SELECT ... FOR UPDATE` inside a transaction), so concurrent registrations for the same ticket type are handled one at a time. When an invitation needs two ticket types (invitee and guests), both rows are locked **in id order**, so two requests can never wait for each other in opposite orders (deadlock).

**Measured on MySQL 8.4**, 20 simultaneous registrations for a ticket type with capacity 5, 10 parallel PHP workers, 300 ms artificial delay between counting and saving (to simulate a slow server):

| | Accepted | Capacity | Result |
|---|---:|---:|---|
| With the lock | 5 | 5 | correct |
| Without the lock | **7** | 5 | **oversold** |

The other 15 requests get `409 Conflict`:

```json
{ "message": "No spots are left for this ticket type." }
```

## Access to a registration

Every registration has:

- a **reference**, shown to the attendee and on the badge: `TK-7Q2M9XKA` (no look-alike characters such as `0/O` or `1/I`);
- a **management token**, returned **once** in the registration response and included in the link of every email.

A registration can be opened with its reference **plus** either:

- `?token=...` (guests, from the email link), or
- the Bearer token of the account that registered.

Anything else returns `404`, so references cannot be guessed and checked.

## Emails

The attendee receives an email for every status (sent to the registration email, account or not). Each email contains the reference and a link to the frontend:

```
{FRONTEND_URL}/registrations/{reference}?token={token}
```

Rejected emails include the organizer's reason and no link.

---

## Register

`POST /api/v1/events/{eventSlug}/registrations`

Public events only (drafts and invite-only events are `404`). Optional `Authorization: Bearer <token>` links the registration to the account.

| Field | Type | Rules |
|---|---|---|
| `ticketTypeId` | integer | required, a ticket type of this event |
| `name` | string | required, max 255 |
| `email` | string | required, valid email. Stored in lowercase. |
| `phone` | string | optional, max 30 |
| `company` | string | optional, max 255 |
| `jobTitle` | string | optional, max 255 |

```json
{
  "ticketTypeId": 1,
  "name": "Sara Ali",
  "email": "sara@example.com",
  "company": "Vodafone Egypt",
  "jobTitle": "Backend Engineer"
}
```

**201 Created**

```json
{
  "data": {
    "reference": "TK-7Q2M9XKA",
    "status": "awaiting_payment",
    "attendee": {
      "name": "Sara Ali",
      "email": "sara@example.com",
      "phone": null,
      "company": "Vodafone Egypt",
      "jobTitle": "Backend Engineer"
    },
    "event": {
      "title": "Cairo Tech Summit",
      "slug": "cairo-tech-summit",
      "startsAt": "2026-12-28T07:00:00+00:00",
      "endsAt": "2026-12-28T15:00:00+00:00",
      "timezone": "Africa/Cairo",
      "seatingMode": "open"
    },
    "ticketType": { "name": "VIP", "price": 500000, "currency": "EGP" },
    "expiresAt": "2026-11-28T21:20:00+00:00",
    "confirmedAt": null,
    "manageToken": "u8Lr0V3n...40 characters",
    "createdAt": "2026-11-28T21:05:00+00:00"
  }
}
```

`manageToken` is only in this response. Store it (or rely on the email link) to view or cancel the registration later without an account.

**Errors**

| Code | When |
|---|---|
| `404` | Draft, invite-only or unknown event |
| `409` | Sold out |
| `422` | Invalid fields, ticket type of another event, the same email already has an active registration for the event, or the event has started |
| `429` | More than 10 registrations per minute from the same IP |

---

## View a registration

`GET /api/v1/registrations/{reference}?token={manageToken}`

Or without `token`, signed in as the account that registered.

**200 OK:** same shape as the register response, without `manageToken`.

---

## Cancel

`POST /api/v1/registrations/{reference}/cancel?token={manageToken}`

Allowed until the event starts. The spot (and seat) is released immediately, and the attendee's guests are cancelled too.

Paid registrations are **refunded automatically before the event's `refundDeadline`** ([refunds](payments.md#refunds)). The message tells the attendee what happens to the money:

| Situation | `message` |
|---|---|
| Nothing was paid | `Registration cancelled.` |
| Paid, before the deadline | `Registration cancelled. A refund of 5,000.00 EGP is on its way.` |
| Paid, after the deadline or no deadline | `Registration cancelled. The refund deadline has passed, so the payment is not refunded.` |

**200 OK**

```json
{
  "data": { "reference": "TK-7Q2M9XKA", "status": "cancelled", "...": "..." },
  "message": "Registration cancelled. A refund of 5,000.00 EGP is on its way.",
  "refund": { "amount": 500000, "currency": "EGP" }
}
```

**422** if the event has started, or the registration is already final (`rejected`, `expired`, `cancelled`).

---

## My registrations

`GET /api/v1/me/registrations` (Bearer token)

Registrations made while signed in, newest first. Registrations made as a guest with the same email are **not** included: owning an email address is not verified when registering.

---

## Attendee list

`GET /api/v1/organizations/{slug}/events/{id}/registrations`

Every member (reception staff need it). Paginated, newest first.

| Query | Meaning |
|---|---|
| `status` | One status, for example `pending_approval` |
| `ticketTypeId` | One ticket type |
| `search` | Part of name, email or company, or an exact reference |
| `perPage` | 1 to 100, default 25 |

**200 OK**

```json
{
  "data": [
    {
      "id": 12,
      "reference": "TK-7Q2M9XKA",
      "status": "pending_approval",
      "name": "Mona Kamal",
      "email": "mona@example.com",
      "phone": null,
      "company": "Al-Ahram",
      "jobTitle": "Journalist",
      "ticketType": { "id": 3, "name": "Press" },
      "hasAccount": false,
      "source": "public",
      "guestOf": null,
      "seat": "VIP · A1",
      "checkedInAt": null,
      "expiresAt": null,
      "confirmedAt": null,
      "decidedAt": null,
      "rejectionReason": null,
      "cancelledAt": null,
      "createdAt": "2026-11-28T21:05:00+00:00"
    }
  ],
  "links": { "...": "..." },
  "meta": { "currentPage": 1, "lastPage": 1, "perPage": 25, "from": 1, "to": 1, "total": 1 }
}
```

---

## Approve or reject

`POST /api/v1/organizations/{slug}/events/{id}/registrations/{registrationId}/approve`

- Free ticket → `confirmed`.
- Paid ticket → `awaiting_payment` with a 48-hour window.

`POST /api/v1/organizations/{slug}/events/{id}/registrations/{registrationId}/reject`

| Field | Type | Rules |
|---|---|---|
| `reason` | string | optional, max 500. Sent to the attendee. |

**200 OK:** the registration (attendee list shape). The attendee is emailed.

**Errors:** `403` staff, `404` registration of another event or organization, `422` registration not `pending_approval`.

---

## Code map

| Concern | File |
|---|---|
| Routes | `api/routes/api.php` |
| Statuses and allowed transitions | `app/Enums/RegistrationStatus.php`, `Registration::moveTo()` |
| Register | `app/Actions/Registration/RegisterForEvent.php` |
| Capacity lock, first status, references | `app/Services/RegistrationWriter.php` (shared with invitations) |
| Approve / reject | `app/Actions/Registration/DecideRegistration.php` |
| Cancel | `app/Actions/Registration/CancelRegistration.php` |
| Expiry job | `app/Console/Commands/ExpireRegistrations.php`, scheduled in `routes/console.php` |
| Emails | `app/Notifications/RegistrationUpdated.php`, `lang/{en,ar}/registration_mail.php` |
| Attendee access (token or account) | `app/Http/Controllers/Api/V1/RegistrationController.php` |
| Organizer side | `app/Http/Controllers/Api/V1/EventRegistrationController.php`, `app/Policies/RegistrationPolicy.php` |
| Settings | `config/registrations.php` |
| Tests | `tests/Feature/Registrations/*`, `tests/Unit/RegistrationStatusTest.php` |
