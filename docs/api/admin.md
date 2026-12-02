# Platform Admin

A read-only view of the whole platform for the people who run Ticketat: totals, money per gateway, the health of the background work, and lists of every organization, user, event and payment.

| Method | Endpoint | Who |
|---|---|---|
| GET | [`/admin/overview`](#overview) | Platform admins |
| GET | [`/admin/organizations`](#lists) | Platform admins |
| GET | [`/admin/users`](#lists) | Platform admins |
| GET | [`/admin/events`](#lists) | Platform admins |
| GET | [`/admin/payments`](#lists) | Platform admins |

## Who is an admin

A platform admin is a user with `is_admin`. It is not an organization role (owner, manager and staff are per organization); it is platform-wide.

- **Only the server sets it:** `php artisan admin:grant you@example.com` (and `--revoke`). The column is not fillable and no endpoint changes it, so no request can make anyone an admin (a test sends `isAdmin: true` on register to prove it).
- **Everyone else gets `404`**, not `403`, so the admin area does not announce itself (`EnsurePlatformAdmin`).
- `GET /auth/me` includes `isAdmin` for the signed-in user only; member lists never show it.

## Across organizations

Tenant models are filtered to the current organization everywhere else, and querying them without one is an error. The admin controller is the one place that must see every organization, so each query says so with `withoutGlobalScopes()`.

## Overview

`GET /api/v1/admin/overview`

```json
{
  "totals": { "users": 12, "organizations": 3, "events": 9, "publishedEvents": 7, "registrations": 140, "confirmedRegistrations": 120, "checkIns": 31 },
  "money": [
    { "gateway": "kashier", "currency": "EGP", "payments": 4, "collected": 400000, "refunded": 100000, "net": 300000 }
  ],
  "health": {
    "failedRefunds": 0,
    "stuckRefunds": 0,
    "unpublishedEvents": 0,
    "oldestUnpublishedAt": null,
    "checkIn": { "status": "ready", "lag": 0 }
  }
}
```

- `money` is grouped by gateway **and** currency (EGP and USD are never added together). Amounts are minor units; failed and pending payments are not money.
- `health` lists what needs a person; every number should be 0:
  - `failedRefunds`: refunds that gave up after 5 attempts.
  - `stuckRefunds`: refunds still pending after an hour (queue worker stopped, or the gateway keeps failing).
  - `unpublishedEvents`: integration events not yet sent to the check-in service (`outbox:relay` stopped, or the broker refuses).
  - `checkIn`: the check-in service's `/ready` (2-second timeout; `unreachable` when it is down, and the overview still loads).

## Lists

Paginated (`page`, `perPage` 1 to 100, default 25), newest first.

| Endpoint | Filters | Each item |
|---|---|---|
| `/admin/organizations` | `search` (name, slug) | name, slug, members, events, venues |
| `/admin/users` | `search` (name, email) | name, email, isAdmin, organizations |
| `/admin/events` | `search` (title), `status` | title, organization, status, access, seating, registrations, check-ins, start |
| `/admin/payments` | `status`, `gateway` | event, organization, amount, refunded, gateway, status, failure reason |

## Code map

| Concern | File |
|---|---|
| Routes | `api/routes/api.php` (`admin` prefix) |
| Who is an admin | `users.is_admin`, `app/Console/Commands/GrantAdmin.php`, `app/Http/Middleware/EnsurePlatformAdmin.php` |
| Queries | `app/Http/Controllers/Api/V1/Admin/AdminController.php` |
| Web | `web/src/features/admin/` (`/admin`) |
| Tests | `tests/Feature/Admin/AdminTest.php`, `web/src/features/admin/admin.test.tsx` |
