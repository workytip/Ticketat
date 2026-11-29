# Seating

For seated events (`seatingMode` `attendee_choice` or `assigned`), every attendee can get a numbered seat. Seat maps update **live over WebSocket** for everyone looking at them.

| `seatingMode` | Who places people |
|---|---|
| `attendee_choice` | Attendees choose for themselves and their guests. Organizers can still move anyone. |
| `assigned` | Only the organizer (protocol seating). |
| `open` | No seats; these endpoints return `422`. |

| Method | Endpoint | Who |
|---|---|---|
| GET | [`/registrations/{reference}/seats`](#attendee-seat-map) | The attendee (token or account) |
| PUT | [`/registrations/{reference}/seats`](#choose-seats) | The attendee, `attendee_choice` only |
| GET | [`/organizations/{slug}/events/{id}/seat-map`](#organizer-seat-map) | Members |
| PUT | [`/organizations/{slug}/events/{id}/seat-assignments`](#assign-seats) | Owner, manager |
| WebSocket | [`events.{eventId}.seats`](#live-updates) | Anyone |

## Rules

- **Register first, then choose a seat.** The registration already holds a spot in the ticket type capacity; the seat is chosen afterwards.
- A seat must be in a **section allowed for the person's ticket type** (Graduate → Graduates, Guest → Guests).
- Only `confirmed` and `awaiting_payment` registrations can sit. `pending_approval` cannot yet.
- Choosing again **moves** the person: the previous seat is released in the same transaction.
- When a registration stops holding a spot (cancelled, rejected, expired), **its seat is released automatically** and the map updates. Cancelling an invitee releases their guests' seats too.
- Attendees can change seats until the event starts.

## One seat, one person

A unique index on `(event_id, seat_id)` in `seat_assignments` is the guarantee. When two people take the same seat at the same moment, the database accepts the first insert and rejects the second; the second request is rolled back entirely and returns:

```json
{ "message": "One of the seats was just taken by someone else. Refresh the map and choose again." }
```

with status **`409`**.

**Measured on MySQL 8.4:** 20 attendees choosing the same seat at the same moment (10 parallel PHP workers): **1 × `200`, 19 × `409`**, one row in the database.

See [ADR 0002](../decisions/0002-seat-uniqueness-in-the-database.md) for why this uses a database constraint instead of Redis locks.

## Live updates

Seat changes are broadcast on the **public** channel `events.{eventId}.seats`, event name `seats.changed`:

```json
{ "taken": [12, 13], "released": [7] }
```

Only seat ids are sent, never who sits there, so the channel needs no authorization. Messages are sent **after the transaction commits**, so a client never sees a seat that was rolled back.

With Laravel Echo in the frontend:

```js
Echo.channel(`events.${eventId}.seats`)
  .listen('.seats.changed', ({ taken, released }) => {
    // mark `taken` seats as unavailable, `released` as available
  });
```

Run the WebSocket server with `php artisan reverb:start` (port 8080), and a queue worker (`php artisan queue:work`): broadcasts are queued. `docker-compose up` starts both.

**Verified end to end:** a WebSocket client subscribed to `events.1.seats` received `{"taken":[2]}` when an attendee chose seat 2 through the API, then `{"released":[2]}` when they cancelled.

---

## Attendee seat map

`GET /api/v1/registrations/{reference}/seats?token={manageToken}`

The attendee, their guests, their current seats, and the map of the sections **they** may use.

**200 OK**

```json
{
  "data": {
    "eventId": 42,
    "seatingMode": "attendee_choice",
    "canChoose": true,
    "people": [
      { "reference": "TK-82SJX7RT", "name": "Ahmed Ali", "ticketType": "Graduate", "status": "confirmed", "sectionIds": [1], "seat": { "id": 1, "label": "A1", "section": "Graduates" } },
      { "reference": "TK-Y625KY8N", "name": "Mona Ali", "ticketType": "Guest", "status": "confirmed", "sectionIds": [2], "seat": null }
    ],
    "sections": [
      {
        "id": 1,
        "name": "Graduates",
        "rows": [
          { "row": "A", "seats": [ { "id": 1, "number": 1, "label": "A1", "taken": true }, { "id": 2, "number": 2, "label": "A2", "taken": false } ] }
        ]
      }
    ]
  }
}
```

`sectionIds` lists the sections each person may sit in (so the map can disable the rest). `eventId` is the channel to listen on for live changes (`events.{eventId}.seats`). `canChoose` is `false` for `assigned` events (the organizer will place them) and after the event starts.

## Choose seats

`PUT /api/v1/registrations/{reference}/seats?token={manageToken}`

| Field | Type | Rules |
|---|---|---|
| `assignments` | array | required, 1 to 11 |
| `assignments[].reference` | string | required, the attendee's or one of their guests' references |
| `assignments[].seatId` | integer or null | required (`null` removes the seat) |

```json
{
  "assignments": [
    { "reference": "TK-82SJX7RT", "seatId": 1 },
    { "reference": "TK-Y625KY8N", "seatId": 42 }
  ]
}
```

**200 OK:** the same shape as the attendee seat map, updated. All assignments in the request succeed or none do.

**Errors**

| Code | When |
|---|---|
| `404` | Wrong token or reference |
| `409` | One of the seats is taken |
| `422` | Seat outside the allowed sections (`errors.assignments.0.seatId`), a reference that is not the attendee's or a guest's, the same seat twice, registration pending approval or final, `assigned`/`open` event, or event started |

---

## Organizer seat map

`GET /api/v1/organizations/{slug}/events/{id}/seat-map`

Every section and seat with its **occupant**, plus everyone who holds a spot but has **no seat yet** (the protocol team's to-do list).

**200 OK**

```json
{
  "data": {
    "seatingMode": "assigned",
    "sections": [
      {
        "id": 1,
        "name": "VIP",
        "rows": [
          {
            "row": "A",
            "seats": [
              { "id": 1, "number": 1, "label": "A1", "taken": true,
                "occupant": { "registrationId": 7, "reference": "TK-3MBC9QXA", "name": "Dr. Ahmed Sami", "ticketType": "VIP Guest" } },
              { "id": 2, "number": 2, "label": "A2", "taken": false, "occupant": null }
            ]
          }
        ]
      }
    ],
    "unassigned": [
      { "registrationId": 8, "reference": "TK-9QW2RZ4M", "name": "Eng. Hoda Fouad", "ticketType": "VIP Guest", "status": "confirmed" }
    ]
  }
}
```

The attendee list (`/registrations`) also shows each person's seat: `"seat": "VIP · A1"`.

## Assign seats

`PUT /api/v1/organizations/{slug}/events/{id}/seat-assignments`

Owner or manager. Works for `assigned` and `attendee_choice` events.

| Field | Type | Rules |
|---|---|---|
| `assignments` | array | required, 1 to 500 |
| `assignments[].registrationId` | integer | required, a registration of this event |
| `assignments[].seatId` | integer or null | required (`null` removes the seat) |

**200 OK:** the organizer seat map, updated. Same `409` and `422` rules as attendees, plus `403` for staff.

---

## Code map

| Concern | File |
|---|---|
| Routes | `api/routes/api.php` |
| Seat maps, assigning, releasing, 409 on conflicts | `app/Services/SeatingService.php` |
| Unique index | `database/migrations/*_create_seat_assignments_table.php` |
| Auto release on cancel/reject/expire | `app/Observers/RegistrationObserver.php` |
| Broadcast | `app/Events/SeatsChanged.php`, `routes/channels.php` |
| Attendee side | `app/Http/Controllers/Api/V1/SeatController.php` |
| Organizer side | `app/Http/Controllers/Api/V1/EventSeatController.php` |
| Tests | `tests/Feature/Seating/*` |
