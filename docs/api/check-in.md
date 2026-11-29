# Badges and Check-in

Every confirmed registration has a **badge** with a **signed QR code**. At the door, organization members scan it; the check-in dashboard updates **live**.

| Method | Endpoint | Who |
|---|---|---|
| GET | [`/registrations/{reference}/badges`](#badges) | The attendee (token or account) |
| GET | [`/badges/public-key`](#public-key) | Anyone (scanner apps and services) |
| POST | [`/organizations/{slug}/events/{id}/check-ins`](#check-in) | Owner, manager, staff |
| GET | [`/organizations/{slug}/events/{id}/check-ins`](#dashboard) | Owner, manager, staff |
| WebSocket | [`presence-check-ins.{eventId}`](#live-dashboard) | Members of the organization |

Dedicated scanner devices (OAuth2 client credentials with Passport) are described in [scanner devices](scanner-devices.md).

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

## Check-in

`POST /api/v1/organizations/{slug}/events/{id}/check-ins`

Any member (owner, manager, staff). Send **one** of:

| Field | Type | Rules |
|---|---|---|
| `qr` | string | The scanned QR content |
| `reference` | string | Typed by staff when a badge cannot be read |
| `gate` | string | optional, max 50, for example `Gate 2` |

Checks, in order:

1. The QR signature is valid (forged or damaged → `422`).
2. The badge is for **this** event (`422 This badge is for another event.`).
3. Check-in is **open**: from 3 hours before the start (`CHECK_IN_OPENS_MINUTES_BEFORE`) until the end.
4. Not already checked in (`409`).
5. The registration is **confirmed** (cancelled, refunded, unpaid → `422 This registration is cancelled and cannot enter.`).

**201 Created:** who just entered, so the gate screen can greet them and show their seat.

```json
{
  "data": {
    "reference": "TK-7Q2M9XKA",
    "name": "Ahmed Ali",
    "company": "Faculty of Engineering",
    "ticketType": "Graduate",
    "seat": "Graduates · A1",
    "guestOf": null,
    "gate": "Gate 2",
    "method": "scan",
    "checkedInAt": "2026-12-28T15:42:10+00:00"
  },
  "totals": { "checkedIn": 1, "expected": 420 }
}
```

**409 Already checked in:** tells staff when and where, to tell a returning attendee from a copied badge.

```json
{
  "message": "Already checked in at 17:42 (Gate 2).",
  "checkIn": { "checkedInAt": "2026-12-28T15:42:10+00:00", "gate": "Gate 2", "name": "Ahmed Ali" }
}
```

The time is shown in the event's timezone.

### One entry per badge

A unique index on `check_ins.registration_id` decides when two gates scan the same badge at the same moment. **Measured on MySQL 8.4:** 20 simultaneous scans of one badge (10 parallel PHP workers): **1 × `201`, 19 × `409`**, one check-in row.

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

**Verified end to end:** an outsider's token got `403` from channel auth; a staff member joined (presence listed them) and received `attendee.checked-in` while 20 concurrent scans hit the API.

---

## Code map

| Concern | File |
|---|---|
| Routes | `api/routes/api.php`, channel in `routes/channels.php` |
| Signing and verifying QR codes | `app/Services/BadgeSigner.php`, `config/badges.php`, `php artisan badges:keys` |
| Badge content and QR SVG | `app/Services/BadgeService.php` |
| Check-in rules | `app/Actions/CheckIn/CheckInAttendee.php` |
| Unique entry | `database/migrations/*_create_check_ins_table.php` |
| Live updates and channel auth | `app/Events/AttendeeCheckedIn.php`, `app/Broadcasting/CheckInChannel.php` |
| Controllers | `app/Http/Controllers/Api/V1/BadgeController.php`, `CheckInController.php` |
| Tests | `tests/Feature/CheckIn/*` |
