# Invitations

Organizers invite people by email. Each invitation has a **secret link**; the invitee opens it, accepts (with guests, if allowed) or declines. Accepting creates [registrations](registrations.md): one for the invitee and **one per guest**, so every person has their own badge and check-in.

Typical uses: protocol ceremonies (`invite_only` + `assigned`), graduations (graduate + 2 guests), VIP invitations to a public conference.

| Method | Endpoint | Who |
|---|---|---|
| GET | [`/organizations/{slug}/events/{id}/invitations`](#list-invitations) | Owner, manager |
| POST | [`/organizations/{slug}/events/{id}/invitations`](#send-invitations) | Owner, manager |
| POST | [`/organizations/{slug}/events/{id}/invitations/{invitationId}/resend`](#resend) | Owner, manager |
| POST | [`/organizations/{slug}/events/{id}/invitations/{invitationId}/revoke`](#revoke) | Owner, manager |
| GET | [`/invitations/{token}`](#view-an-invitation) | Anyone with the link |
| POST | [`/invitations/{token}/accept`](#accept) | Anyone with the link (signing in optional) |
| POST | [`/invitations/{token}/decline`](#decline) | Anyone with the link |

Staff cannot see or manage invitations: the guest list of a ceremony is sensitive.

## Statuses

```
pending ──accept──▶ accepted   (registrations created)
   │ ──decline─▶ declined
   │ ──revoke──▶ revoked       (organizer; the link becomes a 404)
   └── deadline passed ▶ expired (computed, not stored)
```

`expired` is shown for pending invitations past `expiresAt`. By default an invitation expires when the event starts.

## Rules

- **Capacity is taken on acceptance**, not when sending. Organizers can invite more people than seats (some always decline); late accepters get `409` when it is full.
- **Guests** use the invitation's `guestTicketTypeId` (for example *Guest* in the guests section) or, when not set, the invitee's ticket type. Guest emails are optional; guests without an email get no emails (their badges will go to the invitee).
- Host and guests are created **all or nothing**: if the guests do not fit, nothing is created and the invitation stays pending.
- **Approval is skipped**: the organizer chose the invitee. Paid ticket types still go to `awaiting_payment`.
- The invitee's email is the **invited one**; whoever holds the link cannot change it.
- **Cancelling the invitee's registration cancels their guests.**
- One live (pending or accepted) invitation per email per event. Declined, revoked or expired invitations can be sent again.
- Works for any event, but `invite_only` events can **only** be joined this way (their public registration is a `404`).

## The link

```
{FRONTEND_URL}/invitations/{token}
```

Only a SHA-256 hash of the token is stored, so a database leak does not expose working links. Because of that, **resending generates a new token**: the old link stops working (useful when an email was forwarded by mistake).

---

## Send invitations

`POST /api/v1/organizations/{slug}/events/{id}/invitations`

The event must be published. Up to 500 invitations per request.

| Field | Type | Rules |
|---|---|---|
| `ticketTypeId` | integer | required, ticket type of the event (the invitee's) |
| `guestTicketTypeId` | integer | optional, ticket type of the guests (default: same as the invitee) |
| `guestAllowance` | integer | optional, 0 to 10, default 0. Guests each invitee may bring. |
| `expiresAt` | string | optional, ISO 8601, in the future and before the event starts. Default: event start. |
| `invitations` | array | required, 1 to 500 |
| `invitations[].email` | string | required |
| `invitations[].name` | string | optional |
| `invitations[].guestAllowance` | integer | optional, overrides `guestAllowance` for this person |

```json
{
  "ticketTypeId": 1,
  "guestTicketTypeId": 2,
  "guestAllowance": 2,
  "invitations": [
    { "email": "ahmed@example.com", "name": "Ahmed Ali" },
    { "email": "nour@example.com", "guestAllowance": 4 }
  ]
}
```

**201 Created:** the created invitations, plus the emails that were **skipped** instead of failing the whole batch:

```json
{
  "data": [
    {
      "id": 1,
      "email": "ahmed@example.com",
      "name": "Ahmed Ali",
      "status": "pending",
      "ticketTypeId": 1,
      "guestTicketTypeId": 2,
      "guestAllowance": 2,
      "expiresAt": "2026-12-28T16:00:00+00:00",
      "sentAt": "2026-11-28T21:18:09+00:00",
      "respondedAt": null
    }
  ],
  "skipped": [
    { "email": "ahmed@example.com", "reason": "Repeated in this request." }
  ]
}
```

Skip reasons: `Repeated in this request.`, `Already has a live invitation for this event.`

**Errors:** `403` staff, `422` invalid fields, deadline after the start, or event not published (`Publish the event before sending invitations.`).

---

## List invitations

`GET /api/v1/organizations/{slug}/events/{id}/invitations`

| Query | Meaning |
|---|---|
| `status` | `pending`, `accepted`, `declined`, `revoked` or `expired` |
| `search` | Part of email or name |
| `perPage` | 1 to 100, default 25 |

**200 OK:** paginated invitations (with `registrationReference` once accepted), plus a `summary` of every invitation of the event:

```json
{
  "data": [ ... ],
  "links": { ... },
  "meta": { "currentPage": 1, "lastPage": 1, "perPage": 25, "from": 1, "to": 2, "total": 2 },
  "summary": { "pending": 1, "accepted": 1, "declined": 0, "revoked": 0, "expired": 0 }
}
```

---

## Resend

`POST /api/v1/organizations/{slug}/events/{id}/invitations/{invitationId}/resend`

Pending (not expired) invitations only. Sends a **new link**; the previous one returns `404`.

**200 OK** `{ "data": { ... }, "message": "Invitation sent again. The previous link no longer works." }`

## Revoke

`POST /api/v1/organizations/{slug}/events/{id}/invitations/{invitationId}/revoke`

Pending invitations only; the link becomes a `404`. To remove someone who already accepted, cancel their registration.

**422** `{ "message": "Only pending invitations can be revoked." }`

---

## View an invitation

`GET /api/v1/invitations/{token}`

**200 OK**

```json
{
  "data": {
    "status": "pending",
    "name": "Ahmed Ali",
    "email": "ahmed@example.com",
    "guestAllowance": 2,
    "expiresAt": "2026-12-28T16:00:00+00:00",
    "event": {
      "title": "Graduation 2026",
      "description": null,
      "seatingMode": "assigned",
      "startsAt": "2026-12-28T16:00:00+00:00",
      "endsAt": "2026-12-28T19:00:00+00:00",
      "timezone": "Africa/Cairo",
      "organizer": "Cairo University",
      "venue": { "name": "Grand Hall", "address": null, "city": "Giza" }
    },
    "ticketType": { "name": "Graduate", "price": 0, "currency": "EGP" },
    "guestTicketType": { "name": "Guest" },
    "registrationReference": null
  }
}
```

**404** for unknown or revoked links.

---

## Accept

`POST /api/v1/invitations/{token}/accept`

Optional `Authorization: Bearer <token>` links the registration to the account.

| Field | Type | Rules |
|---|---|---|
| `name` | string | optional (default: the invited name) |
| `phone`, `company`, `jobTitle` | string | optional |
| `guests` | array | optional, at most the invitation's `guestAllowance` |
| `guests[].name` | string | required |
| `guests[].email` | string | optional, unique within the request |

```json
{
  "company": "Faculty of Engineering",
  "guests": [
    { "name": "Mona Ali", "email": "mona@example.com" },
    { "name": "Hassan Ali" }
  ]
}
```

**201 Created:** the invitee's registration with its guests and management token:

```json
{
  "data": {
    "reference": "TK-82SJX7RT",
    "status": "confirmed",
    "attendee": { "name": "Ahmed Ali", "email": "ahmed@example.com", "phone": null, "company": "Faculty of Engineering", "jobTitle": null },
    "event": { "title": "Graduation 2026", "...": "..." },
    "ticketType": { "name": "Graduate", "price": 0, "currency": "EGP" },
    "expiresAt": null,
    "confirmedAt": "2026-11-28T21:18:09+00:00",
    "guests": [
      { "reference": "TK-Y625KY8N", "name": "Mona Ali", "email": "mona@example.com", "status": "confirmed" },
      { "reference": "TK-PJK3NB4R", "name": "Hassan Ali", "email": null, "status": "confirmed" }
    ],
    "manageToken": "CzYc1X34UC2IR5kyKWTrEwBLnFwcL0YMLPBEEXEb",
    "createdAt": "2026-11-28T21:18:09+00:00"
  }
}
```

**Errors**

| Code | When |
|---|---|
| `404` | Unknown or revoked link |
| `409` | Not enough spots for the invitee and their guests |
| `422` | More guests than allowed (`This invitation allows up to 2 guest(s).`), already answered or expired (`This invitation can no longer be answered.`), the email already has a registration for the event, or invalid fields |

## Decline

`POST /api/v1/invitations/{token}/decline`

**200 OK** `{ "data": { "status": "declined", ... }, "message": "Invitation declined." }`

---

## Code map

| Concern | File |
|---|---|
| Routes | `api/routes/api.php` |
| Send in bulk, skip duplicates | `app/Actions/Invitation/SendInvitations.php` |
| Accept with guests, locks | `app/Actions/Invitation/AcceptInvitation.php` |
| Decline, resend (new token), revoke | `app/Actions/Invitation/RespondToInvitation.php` |
| Shared registration logic (capacity lock, first status) | `app/Services/RegistrationWriter.php` |
| Invitation email | `app/Notifications/InvitationSent.php`, `lang/{en,ar}/invitations.php` |
| Permissions | `app/Policies/InvitationPolicy.php` (`invitations.manage`) |
| Tests | `tests/Feature/Invitations/*` |
