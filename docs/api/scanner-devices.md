# Scanner Devices

Dedicated devices at the gates (tablets, handheld scanners, a kiosk app) check people in **without a person's account**. Each device is an **OAuth2 client** of the organization (Laravel Passport, client credentials grant) limited to one scope: `badges:scan`.

| Method | Endpoint | Who |
|---|---|---|
| GET | [`/organizations/{slug}/scanner-devices`](#list-devices) | Owner, manager |
| POST | [`/organizations/{slug}/scanner-devices`](#register-a-device) | Owner, manager |
| DELETE | [`/organizations/{slug}/scanner-devices/{clientId}`](#revoke-a-device) | Owner, manager |
| POST | [`/oauth/token`](#get-a-token) (under `/api`, not `/api/v1`) | The device |
| GET | [`/device`](#device-info) | The device (token) |
| POST | [`/device/check-ins`](#check-in) | The device (token) |

Members can still check people in with their own login ([check-in](check-in.md)). Devices are for gates without a dedicated person, and for kiosks that should not hold anyone's credentials.

## Flow

```
Organizer                     API                              Device
   │ POST /scanner-devices      │                                  │
   │───────────────────────────▶│ create OAuth client (owner = org) │
   │ clientId + clientSecret    │                                  │
   │◀───────────────────────────│   (secret shown once)            │
   │ enter them in the device ────────────────────────────────────▶│
   │                            │◀── POST /api/oauth/token ────────│ client_credentials, scope badges:scan
   │                            │──── access token (12 h) ────────▶│
   │                            │◀── POST /api/v1/device/check-ins │ Bearer token
```

## Why two auth systems

| | Sanctum | Passport |
|---|---|---|
| For | Our own apps (web, mobile), people | Third-party clients: devices, partner apps |
| Token | Personal access token, one per device of a person | OAuth2 access token from a client, with scopes |
| Here | `/api/v1/*` member and attendee routes | `/api/v1/device/*` only |

The two never mix: a user token on a device route is `401`, a device token on member routes is `401`. See [ADR 0005](../decisions/0005-sanctum-for-people-passport-for-devices.md).

Only the **token endpoint** of Passport is exposed. Authorization-code, device-code and refresh routes are disabled until a feature needs them.

---

## Register a device

`POST /api/v1/organizations/{slug}/scanner-devices`

| Field | Type | Rules |
|---|---|---|
| `name` | string | required, max 100. Shown on the dashboard as "scanned by" and used as the default gate name. |

**201 Created**

```json
{
  "data": {
    "clientId": "0197c1a4-8d1e-7b2a-9f0e-4c2b8f3d1a55",
    "name": "Gate 2 tablet",
    "revoked": false,
    "lastTokenAt": null,
    "createdAt": "2026-11-29T19:36:58+00:00",
    "clientSecret": "9Xr4...40 characters",
    "tokenUrl": "http://localhost:8000/api/oauth/token",
    "scope": "badges:scan"
  }
}
```

**`clientSecret` is shown once.** Only a hash is stored. If it is lost, revoke the device and register a new one.

## List devices

`GET /api/v1/organizations/{slug}/scanner-devices`

Same shape, without `clientSecret`. `lastTokenAt` is the last time the device asked for a token (roughly, the last day it was used).

## Revoke a device

`DELETE /api/v1/organizations/{slug}/scanner-devices/{clientId}`

The device and **all its tokens** stop working immediately (`401`), and it cannot get new tokens.

```json
{ "message": "Device revoked. Its tokens stopped working." }
```

Another organization's device id returns `404`.

---

## Get a token

`POST /api/oauth/token`

```json
{
  "grant_type": "client_credentials",
  "client_id": "0197c1a4-8d1e-7b2a-9f0e-4c2b8f3d1a55",
  "client_secret": "9Xr4...",
  "scope": "badges:scan"
}
```

**200 OK** (standard OAuth2 response)

```json
{ "token_type": "Bearer", "expires_in": 43200, "access_token": "eyJ0eXAiOiJKV1Qi..." }
```

Tokens last **12 hours** (one event day). Wrong credentials → `401 invalid_client`; any other scope → `400 invalid_scope`. Rate limit: 10 requests per minute per client and IP, so many devices behind one venue connection still work.

## Device info

`GET /api/v1/device` with `Authorization: Bearer {access_token}`

```json
{
  "data": {
    "name": "Gate 2 tablet",
    "organization": { "name": "Cairo University", "slug": "cairo-university" },
    "events": [
      { "id": 42, "title": "Graduation 2026", "startsAt": "2026-12-28T16:00:00+00:00", "endsAt": "2026-12-28T19:00:00+00:00", "timezone": "Africa/Cairo", "checkInOpen": true }
    ]
  }
}
```

Upcoming published events of the device's organization only.

## Check-in

`POST /api/v1/device/check-ins`

| Field | Type | Rules |
|---|---|---|
| `qr` | string | The scanned QR content (the event comes from the badge) |
| `reference` + `eventId` | string + integer | When a badge cannot be read |
| `gate` | string | optional; default is the device name |

Same rules and answers as a member's [check-in](check-in.md#check-in) (forged, other event, closed, already in, not confirmed), plus:

- A badge of **another organization's** event → `422 This badge is for another event.`
- The entry records the device (`scanner_client_id`) instead of a person; the dashboard shows the device name as "scanned by".

**201 Created**

```json
{
  "data": {
    "event": "Graduation 2026",
    "reference": "TK-7Q2M9XKA",
    "name": "Ahmed Ali",
    "company": "Faculty of Engineering",
    "ticketType": "Graduate",
    "seat": "Graduates · A1",
    "guestOf": null,
    "gate": "Gate 2 tablet",
    "checkedInAt": "2026-12-28T15:42:10+00:00"
  },
  "totals": { "checkedIn": 313, "expected": 420 }
}
```

Rate limit: 120 scans per minute per device.

---

## Setup

The OAuth server signs tokens with its own keys (gitignored), created once per environment:

```bash
php artisan passport:keys
```

In production, `PASSPORT_PRIVATE_KEY` and `PASSPORT_PUBLIC_KEY` can hold the keys instead of files.

## Code map

| Concern | File |
|---|---|
| Routes | `api/routes/api.php` (`/oauth/token`, `/v1/device/*`, `/v1/organizations/{slug}/scanner-devices`) |
| Device authentication | `app/Http/Middleware/AuthenticateScannerDevice.php` |
| Registering and revoking | `app/Services/ScannerDeviceService.php`, `app/Http/Controllers/Api/V1/ScannerDeviceController.php` |
| Device endpoints | `app/Http/Controllers/Api/V1/DeviceController.php` (uses the same `CheckInAttendee` action as members) |
| Scope and token lifetime | `app/Providers/AppServiceProvider.php` (`configurePassport`) |
| Tests | `tests/Feature/CheckIn/ScannerDeviceTest.php` (real token endpoint, no fakes) |
