# Events and Ticket Types

An **event** is a formal event (conference, ceremony, graduation, workshop) held at one of the organization's [venues](venues.md). Each event has **ticket types** (Attendee, VIP, Student, Press) with their own price, capacity and rules.

See [conventions](conventions.md) for headers, money, dates and pagination.

| Method | Endpoint | Who |
|---|---|---|
| GET | [`/organizations/{slug}/events`](#list-events) | Members |
| POST | [`/organizations/{slug}/events`](#create-an-event) | Owner, manager |
| GET | [`/organizations/{slug}/events/{id}`](#show-an-event) | Members |
| PATCH | [`/organizations/{slug}/events/{id}`](#update-an-event) | Owner, manager |
| DELETE | [`/organizations/{slug}/events/{id}`](#delete-an-event) | Owner, manager (drafts only) |
| POST | [`/organizations/{slug}/events/{id}/publish`](#publish-an-event) | Owner, manager |
| GET | [`/organizations/{slug}/events/{id}/ticket-types`](#ticket-types) | Members |
| POST | [`/organizations/{slug}/events/{id}/ticket-types`](#create-a-ticket-type) | Owner, manager |
| PATCH | [`/organizations/{slug}/events/{id}/ticket-types/{ticketTypeId}`](#update-a-ticket-type) | Owner, manager |
| DELETE | [`/organizations/{slug}/events/{id}/ticket-types/{ticketTypeId}`](#delete-a-ticket-type) | Owner, manager |
| GET | [`/events`](#public-events) | **Anyone, no token** |
| GET | [`/events/{eventSlug}`](#public-event-page) | **Anyone, no token** |

## Event settings

Two settings decide how the event works. Every combination is allowed.

| `accessMode` | Meaning |
|---|---|
| `public` | Anyone can register (free or paid). Listed on the public pages. |
| `invite_only` | Only invited people can attend. **Never** listed publicly, and its public page is a `404`. |

| `seatingMode` | Meaning | Ticket types need sections? |
|---|---|---|
| `attendee_choice` | Attendees pick their seats on a live seat map | Yes |
| `assigned` | The organizer places each attendee (protocol seating) | Yes |
| `open` | No numbered seats, only the capacity of each ticket type | No (`sectionIds` is rejected) |

Examples: a tech conference is `public` + `open`, a partners ceremony is `invite_only` + `assigned`, a graduation is `invite_only` + `attendee_choice` (graduates pick seats for their guests).

## Lifecycle

```
draft ──publish──▶ published
  │
  └── delete (drafts only)
```

- **draft:** visible to the organization only; everything can change.
- **published:** listed publicly (if `public`) and open for registration (next phase). **`venueId`, `accessMode`, `seatingMode` and `currency` are locked**, because registrations depend on them. Title, description, times and timezone can still change.
- "Ended" is not a status: an event has ended when `endsAt` is in the past. It disappears from the public list automatically.

---

## List events

`GET /api/v1/organizations/{slug}/events`

All events of the organization (drafts included), sorted by start time.

**200 OK**

```json
{
  "data": [
    {
      "id": 1,
      "title": "Partners Award Ceremony",
      "slug": "partners-award-ceremony",
      "description": "Annual partners ceremony.",
      "status": "draft",
      "accessMode": "public",
      "seatingMode": "assigned",
      "currency": "EGP",
      "startsAt": "2026-12-28T17:00:00+00:00",
      "endsAt": "2026-12-28T21:00:00+00:00",
      "refundDeadline": null,
      "timezone": "Africa/Cairo",
      "publishedAt": null,
      "venue": { "id": 1, "name": "Cairo Opera House", "city": "Cairo" },
      "ticketTypeCount": 0,
      "createdAt": "2026-11-28T20:48:50+00:00"
    }
  ]
}
```

---

## Create an event

`POST /api/v1/organizations/{slug}/events`

Creates a **draft**.

| Field | Type | Rules |
|---|---|---|
| `venueId` | integer | required, a venue of **this** organization |
| `title` | string | required, max 255 |
| `description` | string | optional, max 5000 |
| `accessMode` | string | required: `public`, `invite_only` |
| `seatingMode` | string | required: `attendee_choice`, `assigned`, `open` |
| `currency` | string | optional, default `EGP`. One of `EGP`, `USD`, `EUR`, `SAR`, `AED` |
| `startsAt` | string | required, ISO 8601 **with offset**, in the future |
| `endsAt` | string | required, after `startsAt` |
| `timezone` | string | optional, default `Africa/Cairo`. IANA name, used by clients to display local times |
| `refundDeadline` | string | optional, ISO 8601, in the future and not after `startsAt`. Attendees who cancel a paid registration before it are refunded automatically; without it, cancellations are not refunded (see [payments](payments.md#refunds)). |

```json
{
  "venueId": 1,
  "title": "Partners Award Ceremony",
  "description": "Annual partners ceremony.",
  "accessMode": "public",
  "seatingMode": "assigned",
  "startsAt": "2026-12-28T19:00:00+02:00",
  "endsAt": "2026-12-28T23:00:00+02:00"
}
```

**201 Created:** the event (same shape as the list, with `ticketTypes: []`). Note that `startsAt` comes back in UTC: `19:00+02:00` is `17:00+00:00`, the same moment.

The `slug` is generated from the title and is unique across all organizations, because it is used in the [public URL](#public-event-page).

---

## Show an event

`GET /api/v1/organizations/{slug}/events/{id}`

**200 OK:** the event with its `ticketTypes`. Another organization's event id returns `404`.

---

## Update an event

`PATCH /api/v1/organizations/{slug}/events/{id}`

Same fields as create, all optional. `endsAt` must stay after `startsAt`, even when only one of them is sent.

**422** when a locked field is sent for a published event:

```json
{
  "message": "The seating mode field is prohibited.",
  "errors": { "seatingMode": ["The seating mode field is prohibited."] }
}
```

---

## Delete an event

`DELETE /api/v1/organizations/{slug}/events/{id}`

**200 OK** `{ "message": "Event deleted." }` for drafts.

**422** for published events: `{ "message": "Published events cannot be deleted." }`

A venue with events cannot be deleted either (`422`, "The venue has events and cannot be deleted.").

---

## Publish an event

`POST /api/v1/organizations/{slug}/events/{id}/publish`

Requirements:

- at least one ticket type;
- the start time is still in the future;
- seated events: every ticket type has at least one section.

**200 OK:** the event with `"status": "published"` and `publishedAt`. Publishing an already published event changes nothing.

**422** lists **every** problem at once:

```json
{
  "message": "The event cannot be published yet.",
  "reasons": ["Add at least one ticket type.", "The start time has already passed."]
}
```

---

## Ticket types

`GET /api/v1/organizations/{slug}/events/{id}/ticket-types`

```json
{
  "data": [
    { "id": 1, "name": "VIP", "price": 500000, "isFree": false, "capacity": 10, "requiresApproval": false, "sectionIds": [1] },
    { "id": 2, "name": "Guest", "price": 0, "isFree": true, "capacity": 100, "requiresApproval": true, "sectionIds": [2] }
  ]
}
```

### Create a ticket type

`POST /api/v1/organizations/{slug}/events/{id}/ticket-types`

| Field | Type | Rules |
|---|---|---|
| `name` | string | required, max 100, unique within the event |
| `price` | integer | required, **minor units** of the event currency: `500000` = EGP 5,000.00. `0` = free. |
| `capacity` | integer | required, 1 to 100,000 |
| `requiresApproval` | boolean | optional, default `false`. The organizer approves each registration (for example Press or Student). |
| `sectionIds` | integer[] | **Seated events:** required, sections of the event's venue. **Open seating:** not allowed. |

For seated events, `capacity` cannot be more than the seats in the chosen sections:

```json
{
  "message": "The capacity (11) is more than the seats in the selected sections (10).",
  "errors": { "capacity": ["The capacity (11) is more than the seats in the selected sections (10)."] }
}
```

Several ticket types may share a section (Attendee and Student both in Hall).

**201 Created:** the ticket type.

### Update a ticket type

`PATCH /api/v1/organizations/{slug}/events/{id}/ticket-types/{ticketTypeId}`

Same fields, all optional. The capacity check uses the saved sections when `sectionIds` is not sent. A ticket type of another event returns `404`.

### Delete a ticket type

`DELETE /api/v1/organizations/{slug}/events/{id}/ticket-types/{ticketTypeId}`

**200 OK** `{ "message": "Ticket type deleted." }`

> When registrations exist (next phase), price and capacity changes and deletion will be restricted.

---

## Public events

`GET /api/v1/events`

**No token needed.** Published, `public`, not ended events of **every** organization, sorted by start time. Drafts and invite-only events are never included.

| Query | Meaning |
|---|---|
| `search` | Part of the title |
| `city` | Exact venue city |
| `perPage` | 1 to 50, default 15 |
| `page` | Page number |

**200 OK** (paginated, see [conventions](conventions.md#pagination))

```json
{
  "data": [
    {
      "title": "Partners Award Ceremony",
      "slug": "partners-award-ceremony",
      "description": "Annual partners ceremony.",
      "seatingMode": "assigned",
      "currency": "EGP",
      "startsAt": "2026-12-28T17:00:00+00:00",
      "endsAt": "2026-12-28T21:00:00+00:00",
      "timezone": "Africa/Cairo",
      "organizer": { "name": "Cairo Events", "slug": "cairo-events" },
      "venue": { "name": "Cairo Opera House", "address": null, "city": "Cairo" },
      "ticketTypes": [
        { "id": 1, "name": "VIP", "price": 500000, "isFree": false, "capacity": 10, "requiresApproval": false }
      ]
    }
  ],
  "links": { "first": "…?page=1", "last": "…?page=1", "prev": null, "next": null },
  "meta": { "currentPage": 1, "lastPage": 1, "perPage": 15, "from": 1, "to": 1, "total": 1 }
}
```

Internal fields (`id`, `status`, `publishedAt`) are not exposed.

Each ticket type also has `soldOut` (public pages only): `true` when the registrations holding a spot (pending approval, confirmed, or awaiting payment within their window) reach its capacity, counted the same way registering counts them. The web app's event card uses it to show the cheapest ticket a visitor can actually get: not sold out, and not needing approval.

## Public event page

`GET /api/v1/events/{eventSlug}`

**200 OK:** one event, plus the venue's sections and each ticket type's `sectionIds` (to draw the seating layout).

**404** for drafts, invite-only and ended events: `{ "message": "Not found." }`

---

## Code map

| Concern | File |
|---|---|
| Routes | `api/routes/api.php` |
| Settings | `app/Enums/EventAccessMode.php`, `SeatingMode.php`, `EventStatus.php` |
| Create (slug, UTC) | `app/Actions/Event/CreateEvent.php` |
| Publish rules | `app/Actions/Event/PublishEvent.php` |
| Update, delete, locked fields | `app/Services/EventService.php`, `app/Http/Requests/Event/UpdateEventRequest.php` |
| Ticket types, capacity vs seats | `app/Services/TicketTypeService.php`, `app/Http/Requests/Event/TicketTypeRequest.php` |
| Public pages | `app/Services/PublicEventService.php`, `Event::scopeListedPublicly()` |
| Permissions | `app/Policies/EventPolicy.php` (`events.view`, `events.manage`) |
| Tests | `tests/Feature/Events/*` |
