# Badges and Check-in

Every confirmed registration has a **badge** with a **signed QR code**. At the door, organization members scan it; the check-in dashboard updates **live**.

Check-ins are recorded by the **check-in service** (Go, [ADR 0006](../decisions/0006-check-in-as-a-go-service.md)), not the API, so the door keeps working while the API is down or being deployed. The API gives each scanner a **gate pass** ([ADR 0007](../decisions/0007-gate-passes-for-the-check-in-service.md)); the scanner then talks to the check-in service directly, and the API learns about every check-in from the `attendee.checked_in` event.

```
scanner ──POST gate-pass──▶ API                  (when the scanner opens, then every 30 min)
scanner ──POST /v1/check-ins + pass──▶ check-in service ──attendee.checked_in──▶ API ──Reverb──▶ dashboard
```

| Method | Endpoint | Who |
|---|---|---|
| GET | [`/registrations/{reference}/badges`](#badges) | The attendee (token or account) |
| GET | [`/badges/public-key`](#public-key) | Anyone (scanner apps and services) |
| POST | [`/organizations/{slug}/events/{id}/gate-pass`](#gate-pass) | Owner, manager, staff |
| GET | [`/gate-passes/public-key`](#gate-pass) | Anyone (the check-in service) |
| POST | [check-in service `/v1/check-ins`](#check-in) | Holder of a gate pass |
| GET | [`/organizations/{slug}/events/{id}/check-ins`](#dashboard) | Owner, manager, staff |
| WebSocket | [`presence-check-ins.{eventId}`](#live-dashboard) | Members of the organization |

Dedicated scanner devices (OAuth2 client credentials with Passport) get their gate pass as described in [scanner devices](scanner-devices.md).

## The QR code

```
TK1.{reference}.{eventId}.{signature}
TK1.TK-7Q2M9XKA.42.Xq3hT0...   (signature: Ed25519, 64 bytes, base64url, 86 characters)
```

The signature covers `TK1.{reference}.{eventId}`. Editing any part (another reference, another event) or cutting the signature makes it invalid.

- **Ed25519 (asymmetric):** the API signs with a secret key; anyone with the **public key** can check a badge, **even offline**, but cannot create one. A leaked public key is harmless. See [ADR 0004](../decisions/0004-ed25519-signed-badges.md).
- A reference alone does not get anyone in through the QR path: without a valid signature the scan is refused.

Generate the keys once per environment and put them in `.env`:

```bash
php artisan badges:keys
```

Changing the keys invalidates every badge already issued.

---

## Badges

`GET /api/v1/registrations/{reference}/badges?token={manageToken}`

Badges of the attendee **and their confirmed guests** (guests without an email get their badges through the invitee).

**200 OK**

```json
{
  "data": [
    {
      "reference": "TK-7Q2M9XKA",
      "name": "Ahmed Ali",
      "company": "Faculty of Engineering",
      "jobTitle": null,
      "ticketType": "Graduate",
      "seat": { "section": "Graduates", "label": "A1" },
      "guestOf": null,
      "event": { "title": "Graduation 2026", "startsAt": "2026-12-28T16:00:00+00:00", "timezone": "Africa/Cairo", "venue": "Grand Hall" },
      "qr": {
        "payload": "TK1.TK-7Q2M9XKA.42.Xq3hT0...",
        "svg": "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<svg xmlns=\"http://www.w3.org/2000/svg\" ..."
      }
    }
  ]
}
```

The frontend lays out and prints the badge (`qr.svg` can be inserted as is). **422** `Badges are available for confirmed registrations only.` when nobody is confirmed yet (for example awaiting payment).

## Public key

`GET /api/v1/badges/public-key`

```json
{
  "data": {
    "algorithm": "Ed25519",
    "publicKey": "Eb6J5U4DChTog...",
    "format": "TK1.{reference}.{eventId}.{base64url signature of \"TK1.{reference}.{eventId}\"}"
  }
}
```

---

## Gate pass

`POST /api/v1/organizations/{slug}/events/{id}/gate-pass`

Any member (owner, manager, staff). No body. The scanner screen asks for one when it opens.

**201 Created**

```json
{
  "data": {
    "token": "eyJhbGciOiJFZERTQSIsInR5cCI6IkpXVCJ9.eyJpc3MiOi...",
    "expiresAt": "2026-12-28T19:00:00+00:00",
    "checkInUrl": "https://checkin.ticketat.example",
    "event": { "id": 42, "title": "Graduation 2026" }
  }
}
```

- `token` is a JWT signed with **Ed25519** (`"alg": "EdDSA"`), with its own key pair (`php artisan gate-passes:keys`), not the badge keys. Claims:

  ```json
  { "iss": "ticketat-api", "aud": "ticketat-checkin", "sub": "member:12", "name": "Omar Hassan",
    "org": 3, "event": 42, "iat": 1798470000, "exp": 1798484400 }
  ```

  For a device, `sub` is `device:{client id}` and `name` is the device's name.
- It stops working after `GATE_PASS_TTL_MINUTES` (240) or when the event ends, whichever comes first. A pass cannot be revoked, so it is kept short; the web scanner renews it every 30 minutes while the API is reachable, and keeps the last one for the session so a reload during an outage still works.
- `checkInUrl` is where to send check-ins (`CHECK_IN_URL`).
- **422** `Check-in is closed for this event.` once the event has ended, or before it is published.

`GET /api/v1/gate-passes/public-key` returns the public key (`{"algorithm": "Ed25519", "publicKey": ...}`); the check-in service reads it at start-up. The format is pinned by [`contracts/gate-passes-v1.json`](../../contracts/gate-passes-v1.json), which both sides test: the API signs its claims to exactly its tokens, and the service accepts exactly the valid ones (`alg: none`, HS256 with the public key, expired, another audience or a changed claim are refused).

---

## Check-in

`POST {checkInUrl}/v1/check-ins` (the check-in service)

```http
Authorization: Bearer {gate pass}
Accept-Language: ar
```

Send **one** of:

| Field | Type | Rules |
|---|---|---|
| `qr` | string | The scanned QR content (max 300) |
| `reference` | string | Typed by staff when a badge cannot be read (max 20, any case) |
| `gate` | string | optional, max 50, for example `Gate 2`. A device's pass defaults it to the device's name |

The event comes from the gate pass. Checks, in order:

1. A valid gate pass (`401 Your gate pass is missing or has expired. Open the scanner again.`).
2. The QR signature is valid (forged or damaged → `422`).
3. The badge is for the pass's event (`422 This badge is for another event.`). A typed reference of another event is `404`, like an unknown one.
4. Check-in is **open**: from 3 hours before the start (`CHECK_IN_OPENS_MINUTES_BEFORE`, applied by the API) until the end, and the event is published.
5. Not already checked in (`409`).
6. The registration is **confirmed** (cancelled, refunded, unpaid → `422 This registration is cancelled and cannot enter.`).

Refusals carry a `code` (`invalid_badge`, `other_event`, `closed`, `already`, `not_confirmed`). Messages are in English or Arabic (`Accept-Language`), with the API's wording.

**201 Created:** who just entered, so the gate screen can greet them and show their seat.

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
    "gate": "Gate 2",
    "method": "scan",
    "checkedInAt": "2026-12-28T15:42:10Z"
  },
  "totals": { "checkedIn": 1, "expected": 420 }
}
```

**409 Already checked in:** tells staff when and where, to tell a returning attendee from a copied badge.

```json
{
  "message": "Already checked in at 17:42 (Gate 2).",
  "code": "already",
  "checkIn": { "checkedInAt": "2026-12-28T15:42:10Z", "gate": "Gate 2", "name": "Ahmed Ali" }
}
```

The time is shown in the event's timezone.

**404** for an unknown typed reference; for a real badge the service has not heard of yet, `This registration is not known to the check-in service yet.` (its copy is behind; see [integration events](integration-events.md)).

The service also has `POST /v1/admissions/check` (same pass and body, without `reference`), which answers "may this person enter?" without recording anything. See [checkin/README.md](../../checkin/README.md).

### One entry per badge

A unique index on `check_ins.registration_id` in the service's PostgreSQL decides when two gates scan the same badge at the same moment: `INSERT ... ON CONFLICT DO NOTHING`, and the loser gets the winner's check-in as a `409`. The check-in and its `attendee.checked_in` event are written in **one transaction** (outbox), so the API never misses one and never gets one that did not happen.

**Measured:** 20 goroutines recording the same badge against PostgreSQL 17: one check-in, one outbox event (test `TestTwoGatesScanningTheSameBadgeAtOnceLetItInOnce`). End to end, 10 gates scanning the same badge at once over HTTP: **1 × `201`, 9 × `409`**.

---

## Dashboard

`GET /api/v1/organizations/{slug}/events/{id}/check-ins`

```json
{
  "data": {
    "isOpen": true,
    "totals": { "checkedIn": 312, "expected": 420 },
    "byTicketType": [
      { "name": "Graduate", "expected": 120, "checkedIn": 118 },
      { "name": "Guest", "expected": 300, "checkedIn": 194 }
    ],
    "byGate": { "Gate 1": 140, "Gate 2": 172 },
    "recent": [
      { "reference": "TK-7Q2M9XKA", "name": "Ahmed Ali", "ticketType": "Graduate", "gate": "Gate 2", "method": "scan", "scannedBy": "Omar", "checkedInAt": "2026-12-28T15:42:10+00:00" }
    ]
  }
}
```

`expected` counts confirmed registrations. The attendee list (`/registrations`) also shows `checkedInAt` for each person.

The API's `check_ins` table is a copy, written only by `php artisan integration:consume` from the check-in service's `attendee.checked_in` events. While that consumer or the API is down, the door keeps letting people in; the dashboard catches up when it is back.

## Live dashboard

Private **presence** channel `presence-check-ins.{eventId}`, event `attendee.checked-in`:

```json
{
  "reference": "TK-7Q2M9XKA",
  "name": "Ahmed Ali",
  "company": "Faculty of Engineering",
  "ticketType": "Graduate",
  "gate": "Gate 2",
  "checkedInAt": "2026-12-28T15:42:10+00:00",
  "totals": { "checkedIn": 313, "expected": 420 }
}
```

- **Private** because it carries names: only members of the event's organization with the check-in permission can join. Echo authorizes at `POST /api/broadcasting/auth` with the API token; others get `403`.
- **Presence** shows which staff are connected (`{ id, name }`), so the dashboard can show who is at the gates.

```js
const echo = new Echo({
  broadcaster: 'reverb',
  key: REVERB_APP_KEY, wsHost: 'localhost', wsPort: 8080, forceTLS: false,
  authEndpoint: 'http://localhost:8000/api/broadcasting/auth',
  auth: { headers: { Authorization: `Bearer ${token}` } },
});

echo.join(`check-ins.${eventId}`)
  .here((staff) => {})
  .joining((member) => {})
  .listen('.attendee.checked-in', (entry) => {});
```

Sent by the consumer when it records a new check-in (a repeated event is not sent again).

**Measured end to end** (Go service, Redis Streams, consumer, Reverb, on one laptop): the dashboard received the check-in **58 to 81 ms** after the check-in service answered the scanner. 500 check-ins through 20 gates: all 500 reached the API's dashboard and the live channel (505 broadcasts in that run, 0 dead letters). An outsider's token gets `403` from channel auth.

---

## Code map

| Concern | File |
|---|---|
| Routes | `api/routes/api.php`, channel in `routes/channels.php` |
| Signing and verifying QR codes | `app/Services/BadgeSigner.php`, `config/badges.php`, `php artisan badges:keys` |
| Badge content and QR SVG | `app/Services/BadgeService.php` |
| Gate passes | `app/Services/GatePassIssuer.php`, `GatePassController.php`, `config/gate_passes.php`, `php artisan gate-passes:keys` |
| Check-in rules and recording | `checkin/internal/admission`, `checkin/internal/httpapi`, `checkin/internal/store/checkins.go` |
| Receiving check-ins in the API | `app/Services/Integration/Handlers/RecordCheckIn.php`, `php artisan integration:consume` |
| Live updates and channel auth | `app/Events/AttendeeCheckedIn.php`, `app/Broadcasting/CheckInChannel.php` |
| Dashboard | `app/Http/Controllers/Api/V1/CheckInController.php` |
| Contracts | `contracts/gate-passes-v1.json`, `contracts/check-in-events-v1.json` |
| Tests | `api/tests/Feature/CheckIn/*`, `checkin/internal/*/*_test.go` |
