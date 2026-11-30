# Integration Events

Events the services publish for each other ([ADR 0006](../decisions/0006-check-in-as-a-go-service.md)):

| Stream | Published by | Types | Read by |
|---|---|---|---|
| `ticketat.events` | the API | [`registration.changed`](#registrationchanged-v1), [`event.changed`](#eventchanged-v1) | the check-in service (group `checkin`) |
| `ticketat.checkin.events` | the check-in service | [`attendee.checked_in`](#attendeechecked_in-v1) | the API (group `api`, [`integration:consume`](#receiving-events-in-the-api)) |

Both sides use the same pattern: a transactional outbox, a relay, the same envelope, consumer groups with dead letters. Any new service can read either stream with its own group.

## How they are published

```
change + outbox row ──(same transaction)──▶ outbox_events ──outbox:relay──▶ Redis stream "ticketat.events" ──▶ consumers
```

- **Transactional outbox:** the event is written to `outbox_events` in the same database transaction as the change. A committed change always has its event; a rolled-back change never does (for example a seat that was taken at the same moment: `409`, nothing recorded).
- **Relay:** `php artisan outbox:relay` (a long-running process, `outbox` in docker-compose) publishes unpublished rows oldest first. If the broker refuses one, it stops there, keeps the order, and retries. Database or broker errors never stop the process.
- **At least once:** an event is marked published only after the broker accepted it. After a crash it can be published again, so **consumers must ignore duplicates** (see below).
- **Broker:** Redis Streams by default, stream `ticketat.events` (no key prefix), trimmed to about 100,000 entries. Or RabbitMQ (see [Brokers](#brokers)). The broker is an adapter (`App\Services\Integration\EventBus`); the envelope does not depend on it.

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

`registration.changed` and `event.changed` payloads carry full state, so a consumer only needs to keep, **per entity, the state with the highest `sequence`**, and ignore anything older or equal. That makes duplicates, replays and out-of-order delivery harmless. The check-in service does it in one SQL statement (`ON CONFLICT ... DO UPDATE ... WHERE stored.sequence < incoming.sequence`).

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

### `attendee.checked_in` (v1)

Published by the check-in service when someone enters. Written to its outbox (PostgreSQL) in the same transaction as the check-in, and published by a relay inside the service, woken by each check-in (so the dashboard sees it within milliseconds, not at the next poll).

```json
{
  "checkInId": "0194a3b1-2c3d-7e4f-8a9b-0c1d2e3f4a5c",
  "registrationId": 87,
  "reference": "TK-Y625KY8N",
  "eventId": 42,
  "organizationId": 3,
  "gate": "Gate 2",
  "method": "scan",
  "scannedBy": { "type": "member", "id": "12", "name": "Omar Hassan" },
  "checkedInAt": "2026-12-28T15:42:10.123456Z"
}
```

`method` is `scan` or `manual` (typed reference). `scannedBy.type` is `member` (a user id) or `device` (an OAuth client id). `gate` can be `null`.

A check-in never changes and a registration enters once, so a consumer records it **once per registration** and ignores repeats: no sequence check needed.

## The contracts

Each stream has a contract with one example of each type, and each side tests its role. Renaming a field fails the other side's CI.

| Contract | Producer checks it produces exactly these fields and types | Consumer checks it reads them |
|---|---|---|
| [`integration-events-v1.json`](../../contracts/integration-events-v1.json) | API: `tests/Feature/Integration/EventContractTest.php` | Go: `checkin/internal/projection/projection_test.go` |
| [`check-in-events-v1.json`](../../contracts/check-in-events-v1.json) | Go: `checkin/internal/store/checkins_test.go` (same payload as the example) | API: `tests/Feature/CheckIn/CheckInTest.php` (records the example) |

## Receiving events in the API

`php artisan integration:consume` (always running, `integration` in docker-compose) reads `ticketat.checkin.events` with the consumer group `api`, and hands each event to `App\Services\Integration\Inbox`:

- **Acknowledged after it is handled.** A failure (database down) is delivered again after 30 seconds, to this consumer or another one of the group.
- **Dead letters** (with the reason) after 5 attempts, or at once for a version the API does not know or an unreadable entry, so one bad event never blocks the others.
- **Types the API does not handle are acknowledged and skipped**, so the check-in service can add types freely.
- `attendee.checked_in` → `RecordCheckIn`: writes the API's copy in `check_ins` (unique per registration, so a repeat does nothing) and broadcasts `attendee.checked-in` on the [live dashboard](check-in.md#live-dashboard).

The consumer is an adapter of `App\Services\Integration\EventSubscriber` (`Subscribers/RedisStreamsSubscriber.php` or `RabbitMqSubscriber.php`), like the publisher.

## Brokers

Both services must use the same broker: `INTEGRATION_BUS` in the API, `BROKER` in the check-in service. With docker-compose, `BROKER=rabbitmq docker-compose --profile rabbitmq up` switches every service at once.

| | Redis Streams (default) | RabbitMQ ([ADR 0008](../decisions/0008-rabbitmq-as-a-second-broker.md)) |
|---|---|---|
| Where a producer publishes | stream `ticketat.events` / `ticketat.checkin.events` | topic exchange of the same name, routing key = event type |
| A consumer's place | consumer group `checkin` / `api` | quorum queue `checkin` / `api`, bound to `registration.*` + `event.*` / `attendee.*` |
| Published when | `XADD` returned an id | the broker confirmed it (publisher confirms) |
| Retry after a failure | pending, claimed again after 30 s (`XPENDING`, `XCLAIM`) | rejected to `{queue}.retry`, back after 30 s (TTL + dead letter exchange); attempts from `x-death` |
| Dead letters | stream `{stream}.dead`, field `reason` | queue `{queue}.dead`, header `x-reason` |
| Nobody listening yet | kept in the stream | kept in `ticketat.unrouted` (alternate exchange) |
| A new consumer, or rebuilding | a new group reads the whole stream | `php artisan outbox:snapshot` (a queue has no history) |
| Lag in the check-in service's `/ready` | unread + pending | messages in its queue and retry queue |
| Memory | Redis already runs | about 110 MB more (or a hosted plan) |

**Switching:** let consumers finish (`lag` 0) before switching, or switch and run `php artisan outbox:snapshot`. Waiting messages do not move between brokers.

Look at RabbitMQ in the management UI (`http://localhost:15672`, guest / guest, with the `rabbitmq` profile): queues, rates, and dead letters with their `x-reason`.

## Operating it

| Command | When |
|---|---|
| `php artisan outbox:relay` | Always running (`outbox` in docker-compose). `--once` publishes what is waiting and exits. |
| `php artisan outbox:snapshot [--event=ID]` | A consumer starts late or lost its data: records the current state of events and registrations again. Safe to repeat. |
| `php artisan model:prune --model="App\Models\OutboxEvent"` | Daily (scheduler): deletes published rows older than `INTEGRATION_KEEP_DAYS` (7). |
| `php artisan integration:consume` | Always running (`integration` in docker-compose): receives check-ins. |

Unpublished rows with `last_error` show what the broker refused. Consumers put events they cannot process in their dead letters with the reason (see [checkin/README.md](../../checkin/README.md#events)).

| Variable | Default | |
|---|---|---|
| `INTEGRATION_BUS` | `redis` | `redis`, `rabbitmq`, or `memory` (tests, no broker) |
| `INTEGRATION_STREAM` | `ticketat.events` | Stream name (RabbitMQ: exchange name) |
| `INTEGRATION_STREAM_MAX_LENGTH` | `100000` | Approximate trimming |
| `INTEGRATION_KEEP_DAYS` | `7` | Days published rows are kept |
| `INTEGRATION_CONSUME_STREAM` | `ticketat.checkin.events` | Stream the API reads (RabbitMQ: exchange) |
| `INTEGRATION_CONSUME_GROUP` | `api` | The API's consumer group, shared by all its instances (RabbitMQ: queue) |
| `INTEGRATION_CONSUMER` | host name | This instance's name in the group (Redis only) |
| `AMQP_URL` | `amqp://guest:guest@localhost:5672/%2f` | RabbitMQ only. `amqps://` for TLS (CloudAMQP) |
| `INTEGRATION_RETRY_AFTER_MS` | `30000` | RabbitMQ only: how long a failed event waits before it is delivered again |

## Code map

| Concern | File |
|---|---|
| Recording (payloads) | `app/Services/Integration/Outbox.php` |
| When registrations and events are recorded | `app/Observers/RegistrationObserver.php`, `EventObserver.php`, `app/Services/SeatingService.php` |
| Broker interface and adapters | `app/Services/Integration/EventBus.php`, `Buses/RedisStreamsBus.php`, `Buses/RabbitMqBus.php`, `Buses/InMemoryBus.php` |
| RabbitMQ connection and topology | `app/Services/Integration/RabbitMq/AmqpConnector.php`, `Topology.php` (same as `checkin/internal/events/rabbitmq/topology.go`) |
| Relay, snapshot | `app/Console/Commands/RelayOutbox.php`, `SnapshotOutbox.php` |
| Receiving | `app/Console/Commands/ConsumeIntegrationEvents.php`, `app/Services/Integration/Inbox.php`, `EventSubscriber.php`, `Subscribers/RedisStreamsSubscriber.php`, `Subscribers/RabbitMqSubscriber.php`, `Handlers/RecordCheckIn.php` |
| The check-in service's side | `checkin/internal/store/checkins.go` (outbox), `checkin/internal/outbox` (relay), `checkin/internal/events/redisstream`, `checkin/internal/events/rabbitmq` |
| Table | `database/migrations/*_create_outbox_events_table.php` |
| Tests | `tests/Feature/Integration/*` |
