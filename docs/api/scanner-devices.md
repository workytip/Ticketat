# Scanner Devices

Dedicated devices at the gates (tablets, handheld scanners, a kiosk app) check people in **without a person's account**. Each device is an **OAuth2 client** of the organization (Laravel Passport, client credentials grant) limited to one scope: `badges:scan`.

| Method | Endpoint | Who |
|---|---|---|
| GET | [`/organizations/{slug}/scanner-devices`](#list-devices) | Owner, manager |
| POST | [`/organizations/{slug}/scanner-devices`](#register-a-device) | Owner, manager |
| DELETE | [`/organizations/{slug}/scanner-devices/{clientId}`](#revoke-a-device) | Owner, manager |
| POST | [`/oauth/token`](#get-a-token) (under `/api`, not `/api/v1`) | The device |
| GET | [`/device`](#device-info) | The device (token) |
| POST | [`/device/gate-pass`](#gate-pass) | The device (token) |
| POST | [check-in service `/v1/check-ins`](#check-in) | The device (gate pass) |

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
   │                            │◀── POST /api/v1/device/gate-pass │ Bearer token, eventId
   │                            │──── gate pass (≤ 4 h) ──────────▶│
   │                      check-in service (Go) ◀── POST /v1/check-ins │ Bearer gate pass
```

The device needs the API only to get a token and a pass. Check-ins go to the check-in service, which keeps working while the API is down ([ADR 0007](../decisions/0007-gate-passes-for-the-check-in-service.md)).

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

The device and **all its tokens** stop working immediately at the API (`401`), and it cannot get new tokens or gate passes. A gate pass it already holds keeps working at the check-in service until it expires (at most `GATE_PASS_TTL_MINUTES`, 4 hours, and never after the event ends): passes are checked offline, so they cannot be revoked. A stolen device is therefore locked out within hours, not at once.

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

## Gate pass

`POST /api/v1/device/gate-pass`

```json
{ "eventId": 42 }
```

**201 Created:** the same response as a member's [gate pass](check-in.md#gate-pass), with `"sub": "device:{clientId}"` and the device's name in the claims. Another organization's event → `404`; an event that has ended → `422 Check-in is closed for this event.`

## Check-in

`POST {checkInUrl}/v1/check-ins` with `Authorization: Bearer {gate pass}`: the same request and answers as a member's [check-in](check-in.md#check-in). For a device:

- `gate` defaults to the device's name (`Gate 2 tablet`).
- The entry records the device as the scanner; the dashboard shows its name as "scanned by".
- A badge of another event than the pass's → `422 This badge is for another event.` (a pass is for one event, so a device cannot check people in to another organization's event).

**201 Created**

```json
{
  "data": {
    "reference": "TK-7Q2M9XKA",
    "eventId": 42,
    "name": "Ahmed Ali",
    "company": "Faculty of Engineering",
    "ticketType": "Graduate",
    "seat": "Graduates · A1",
    "guestOf": null,
    "gate": "Gate 2 tablet",
    "method": "scan",
    "checkedInAt": "2026-12-28T15:42:10Z"
  },
  "totals": { "checkedIn": 313, "expected": 420 }
}
```

Rate limit at the API: 120 requests per minute per device.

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
| Device endpoints | `app/Http/Controllers/Api/V1/DeviceController.php` (gate passes from the same `GatePassIssuer` as members) |
| Scope and token lifetime | `app/Providers/AppServiceProvider.php` (`configurePassport`) |
| Tests | `tests/Feature/CheckIn/ScannerDeviceTest.php` (real token endpoint, no fakes) |
