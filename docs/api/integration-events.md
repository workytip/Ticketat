# Integration Events

Events the API publishes for other services ([ADR 0006](../decisions/0006-check-in-as-a-go-service.md)). Today the Go check-in service consumes them; any new service can.

## How they are published

```
change + outbox row ──(same transaction)──▶ outbox_events ──outbox:relay──▶ Redis stream "ticketat.events" ──▶ consumers
```

- **Transactional outbox:** the event is written to `outbox_events` in the same database transaction as the change. A committed change always has its event; a rolled-back change never does (for example a seat that was taken at the same moment: `409`, nothing recorded).
- **Relay:** `php artisan outbox:relay` (a long-running process, `outbox` in docker-compose) publishes unpublished rows oldest first. If the broker refuses one, it stops there, keeps the order, and retries. Database or broker errors never stop the process.
- **At least once:** an event is marked published only after the broker accepted it. After a crash it can be published again, so **consumers must ignore duplicates** (see below).
- **Broker:** Redis Streams, stream `ticketat.events` (no key prefix), trimmed to about 100,000 entries. The broker is an adapter (`App\Services\Integration\EventBus`); the envelope does not depend on it.

## Envelope

```json
{
  "id": "0193f1c2-7a4e-7c1a-9d2b-3f4e5a6b7c8d",
  "type": "registration.changed",
  "version": 1,
  "sequence": 1042,
  "occurredAt": "2026-12-28T15:42:10.123456+00:00",
  "payload": { }
}
```

| Field | Meaning |
|---|---|
| `id` | Unique event id (UUID v7) |
| `type` | What happened, see below |
| `version` | Payload version. A breaking change gets a new version; consumers refuse versions they do not know (dead letter) instead of guessing. |
| `sequence` | Publishing order (outbox id). Higher means newer. |
| `occurredAt` | When the change was committed (microseconds) |
| `payload` | The **whole current state** of what changed, never a diff |

In Redis each entry has two fields: `type` (for filtering) and `envelope` (the JSON above).

### Duplicates and order

Payloads carry full state, so a consumer only needs to keep, **per entity, the state with the highest `sequence`**, and ignore anything older or equal. That makes duplicates, replays and out-of-order delivery harmless. The check-in service does it in one SQL statement (`ON CONFLICT ... DO UPDATE ... WHERE stored.sequence < incoming.sequence`).

## Types

### `registration.changed` (v1)

A registration was created or changed: status, seat, name, company, ticket type, host. Only what a door needs, **never contact details**.

```json
{
  "registrationId": 87,
  "reference": "TK-Y625KY8N",
  "eventId": 42,
  "organizationId": 3,
  "status": "confirmed",
  "name": "Mona Ali",
  "company": "Cairo University",
  "ticketType": "Guest",
  "seat": "Guests · B3",
  "guestOf": "TK-82SJX7RT"
}
```

`status` is one of the [registration statuses](registrations.md#statuses). `company`, `seat` and `guestOf` can be `null`.

### `event.changed` (v1)

An event was created, or its title, status, times or timezone changed.

```json
{
  "eventId": 42,
  "organizationId": 3,
  "title": "Graduation 2026",
  "status": "published",
  "startsAt": "2026-12-28T16:00:00+00:00",
  "endsAt": "2026-12-28T19:00:00+00:00",
  "timezone": "Africa/Cairo",
  "checkInOpensAt": "2026-12-28T13:00:00+00:00",
  "checkInClosesAt": "2026-12-28T19:00:00+00:00"
}
```

The check-in window is computed by the API (`CHECK_IN_OPENS_MINUTES_BEFORE`), so consumers do not copy the rule.

## The contract

[`contracts/integration-events-v1.json`](../../contracts/integration-events-v1.json) holds one example of each type. The API checks it still produces exactly these fields and types (`tests/Feature/Integration/EventContractTest.php`); the check-in service checks it reads them (`checkin/internal/projection/projection_test.go`). Renaming a field fails the other side's CI.

## Operating it

| Command | When |
|---|---|
| `php artisan outbox:relay` | Always running (`outbox` in docker-compose). `--once` publishes what is waiting and exits. |
| `php artisan outbox:snapshot [--event=ID]` | A consumer starts late or lost its data: records the current state of events and registrations again. Safe to repeat. |
| `php artisan model:prune --model="App\Models\OutboxEvent"` | Daily (scheduler): deletes published rows older than `INTEGRATION_KEEP_DAYS` (7). |

Unpublished rows with `last_error` show what the broker refused. Consumers put events they cannot process in `ticketat.events.dead` with the reason (see [checkin/README.md](../../checkin/README.md#events)).

| Variable | Default | |
|---|---|---|
| `INTEGRATION_BUS` | `redis` | `redis`, or `memory` (tests, no broker) |
| `INTEGRATION_STREAM` | `ticketat.events` | Stream name |
| `INTEGRATION_STREAM_MAX_LENGTH` | `100000` | Approximate trimming |
| `INTEGRATION_KEEP_DAYS` | `7` | Days published rows are kept |

## Code map

| Concern | File |
|---|---|
| Recording (payloads) | `app/Services/Integration/Outbox.php` |
| When registrations and events are recorded | `app/Observers/RegistrationObserver.php`, `EventObserver.php`, `app/Services/SeatingService.php` |
| Broker interface and adapters | `app/Services/Integration/EventBus.php`, `Buses/RedisStreamsBus.php`, `Buses/InMemoryBus.php` |
| Relay, snapshot | `app/Console/Commands/RelayOutbox.php`, `SnapshotOutbox.php` |
| Table | `database/migrations/*_create_outbox_events_table.php` |
| Tests | `tests/Feature/Integration/*` |
