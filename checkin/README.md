# Ticketat Check-in Service

A Go service that owns the door ([ADR 0006](../docs/decisions/0006-check-in-as-a-go-service.md)):

- verifies badge QR codes and **gate passes** **without the Laravel API** (Ed25519 public keys only, [ADR 0007](../docs/decisions/0007-gate-passes-for-the-check-in-service.md));
- keeps **its own copy of who may enter**, built from the API's [integration events](../docs/api/integration-events.md) in **its own PostgreSQL**;
- **records check-ins** (one per badge, decided by PostgreSQL) and publishes `attendee.checked_in` back to the API through its own outbox.

Scanners call it directly, so the door keeps working while the API is down or being deployed.

![The scanner checking someone in while the API is down](https://raw.githubusercontent.com/workytip/Ticketat/main/docs/screenshots/check-in-api-down.png)

## Run

```bash
# With the rest of the stack (API, outbox relay, API consumer, Redis, this service and its PostgreSQL)
docker-compose up checkin outbox integration

# Locally (Go 1.27+)
DATABASE_URL=postgres://checkin:secret@localhost:5433/checkin?sslmode=disable \
REDIS_URL=redis://localhost:6379/0 \
BADGE_PUBLIC_KEY_URL=http://localhost:8000/api/v1/badges/public-key \
GATE_PASS_PUBLIC_KEY_URL=http://localhost:8000/api/v1/gate-passes/public-key \
ALLOWED_ORIGINS=http://localhost:5173 \
go run ./cmd/checkin
```

| Variable | Default | Meaning |
|---|---|---|
| `DATABASE_URL` | | This service's PostgreSQL. Migrations run at start-up. |
| `BROKER` | `redis` | `redis` or `rabbitmq` ([ADR 0008](../docs/decisions/0008-rabbitmq-as-a-second-broker.md)); the same as the API's `INTEGRATION_BUS`. |
| `REDIS_URL` | | Where the API publishes events (`BROKER=redis`). |
| `AMQP_URL` | | RabbitMQ (`BROKER=rabbitmq`), e.g. `amqp://guest:guest@localhost:5672/`, or `amqps://` for TLS. |
| `BADGE_PUBLIC_KEY` | | The badge public key (base64), as in `api/.env`. |
| `BADGE_PUBLIC_KEY_URL` | | Used when `BADGE_PUBLIC_KEY` is empty: fetched once at start-up, retried for about a minute while the API starts. |
| `GATE_PASS_PUBLIC_KEY` | | The gate pass public key (base64), as in `api/.env`. |
| `GATE_PASS_PUBLIC_KEY_URL` | | Used when `GATE_PASS_PUBLIC_KEY` is empty, like the badge key. |
| `ALLOWED_ORIGINS` | | Comma-separated origins allowed to call from a browser (the web app), or `*`. |
| `EVENTS_STREAM` | `ticketat.events` | The API's stream (RabbitMQ: exchange). |
| `EVENTS_GROUP` | `checkin` | Consumer group (RabbitMQ: queue): all instances share it, so each event is handled once. On Redis, a new group name replays the whole stream. |
| `EVENTS_CONSUMER` | host name | This instance's name in the group (Redis only). |
| `PUBLISH_STREAM` | `ticketat.checkin.events` | Where this service publishes `attendee.checked_in` (RabbitMQ: exchange). |
| `HTTP_ADDR` | `:8090` | Listen address. |
| `LOG_LEVEL` | `info` | JSON logs; QR codes and contact details are never logged. |

## Endpoints

Same conventions as the API: camelCase JSON, `{"data": ...}`, errors as `{"message": ...}` with the API's wording, in English or Arabic (`Accept-Language: ar`). Check-in endpoints need a **gate pass** from the API (`Authorization: Bearer ...`), which says who scans and for which event; `401` without a valid one.

### `POST /v1/check-ins`

Lets one person in, from a scanned QR or a typed reference ([full description](../docs/api/check-in.md#check-in)).

```json
{ "qr": "TK1.TK-7Q2M9XKA.42.x1hJpr9lU02Uh3W8...", "gate": "Gate 2" }
{ "reference": "tk-7q2m9xka" }
```

| Status | When |
|---|---|
| `201` | In: `{"data": {"reference", "name", "company", "ticketType", "seat", "guestOf", "gate", "method", "checkedInAt", ...}, "totals": {"checkedIn", "expected"}}` |
| `409` | Already in: `"Already checked in at 17:42 (Gate 2)."` (venue time) with `checkIn` (when, gate, name). Also the answer to the slower of two gates scanning the same badge at once. |
| `422` | Refused: `invalid_badge`, `other_event`, `closed`, `not_confirmed` (same rules and order as the API had), or a validation error. |
| `404` | Unknown reference (or another event's), or a real badge the service has not heard of yet. |
| `401` | No valid gate pass. |
| `503` | PostgreSQL unreachable. |

The check-in and its `attendee.checked_in` event are written in **one transaction**; a relay inside the service publishes it, woken by the check-in itself.

### `POST /v1/admissions/check`

"May the holder of this badge enter now?", without recording anything. Same pass and rules; `{"qr": ...}` only.

| Status | When |
|---|---|
| `200` | `{"data": {"reference", "eventId", "name", "company", "ticketType", "seat", "guestOf", "status": "confirmed", "mayEnter": true}}` |
| `409` | Already in. |
| `422` | Not a valid badge, or may not enter: `{"message": "This registration is cancelled and cannot enter.", "code": "not_confirmed", "data": {...}}`. |
| `404` | A real badge the service has not heard of: events are behind, or it started empty (run `php artisan outbox:snapshot`). |

### `POST /v1/badges/verify`

Only "is this a real badge?": `200 {"data": {"reference", "eventId"}}` or `422`. No pass needed: it says nothing about the person.

### `GET /health` and `GET /ready`

- `/health`: the process is alive (Docker's healthcheck, through `checkin healthcheck`).
- `/ready`: it can do its job. `503` when PostgreSQL or Redis is unreachable. `lag` is how many published events it has not read yet.

```json
{ "status": "ready", "checks": { "database": "ok", "events": "ok" }, "lag": 0 }
```

## Events

Redis Streams by default, or RabbitMQ with `BROKER=rabbitmq` (`internal/events/rabbitmq`): same guarantees, built with the broker's own tools (a retry queue with TTL and a dead letter exchange, `checkin.dead`, publisher confirms). See [Brokers](../docs/api/integration-events.md#brokers).

### Received

On Redis, the service reads `ticketat.events` with the consumer group `checkin` (`internal/events/redisstream`):

- An event is **acknowledged only after** it was stored. One that fails stays pending and is **retried** after 30 seconds, by this or another instance (an instance that crashed mid-event loses nothing).
- After **5 failed deliveries**, or when it can never succeed (unknown version, unreadable), it goes to **`ticketat.events.dead`** with the reason, and the events behind it continue.
- Events carry the full state and a `sequence`; the store keeps the highest per registration and event, so **duplicates and out-of-order events change nothing**.
- A new group (or an empty database plus `php artisan outbox:snapshot`) rebuilds everything.

Look at dead letters with `redis-cli XRANGE ticketat.events.dead - +`.

### Published

`attendee.checked_in` on `ticketat.checkin.events` ([payload](../docs/api/integration-events.md#attendeechecked_in-v1)), through a transactional outbox like the API's (`internal/outbox`):

- written to the `outbox` table in the same transaction as the check-in;
- published oldest first; a refused event stops the batch and is retried (order kept); `FOR UPDATE SKIP LOCKED` lets several instances relay;
- woken by each check-in (no waiting for the next poll), polled every second otherwise, flushed on shutdown;
- published rows are deleted after 7 days.

The API reads it with `php artisan integration:consume`. The brokers are behind `events.Subscriber` and `events.Publisher`; `connectBroker` in `main.go` is the only place that knows which one runs.

## Contracts

| File | Checked here | Checked by the API |
|---|---|---|
| [`contracts/badges-v1.json`](../contracts/badges-v1.json) | `internal/badge/badge_test.go` | `BadgeContractTest.php` |
| [`contracts/gate-passes-v1.json`](../contracts/gate-passes-v1.json) | `internal/gatepass/gatepass_test.go` | `GatePassContractTest.php` |
| [`contracts/integration-events-v1.json`](../contracts/integration-events-v1.json) | `internal/projection/projection_test.go` | `EventContractTest.php` |
| [`contracts/check-in-events-v1.json`](../contracts/check-in-events-v1.json) | `internal/store/checkins_test.go` | `CheckInTest.php` |

## Measured

On a laptop (8 cores), everything on the same machine:

| | |
|---|---|
| Badge verification | about 0.1 ms each; 50 concurrent scanners: ~14,700 requests/s, p99 11 ms |
| Cancel → refused at the door | the door refused the badge **about 30 ms** after the API's cancel request returned |
| Events, end to end | 1,003 events outbox → relay → Redis → projection in about 1.5 s (~650/s) |
| Catching up | ~2,000 waiting events after a restart in about 5 s |
| Check-in | about 15 to 30 ms per scan over HTTP; 500 people through 20 gates in 1.3 s, all `201` |
| Check-in → dashboard | the live dashboard (API consumer + Reverb) received it **58 to 81 ms** after the service answered the scanner |
| Same badge at 10 gates at once | 1 × `201`, 9 × `409` |
| Memory, image | about 11 MB; 17.6 MB image (static binary on distroless, non-root, time zones included) |
| On RabbitMQ | the same end-to-end run: dashboard 71–75 ms after the scan, 10 gates → 1 × `201`, 9 × `409`, 500 people through 20 gates in 1.4 s, all 505 check-ins and broadcasts at the API |

Verified: the service stopped while someone registered and caught up when it restarted; a new consumer group rebuilt the database from the stream; a re-sent snapshot of 1,002 registrations left exactly 1,002 rows. With the API (server and consumer) stopped, check-ins kept working, from curl and from the web scanner in a browser; the dashboard had them all once the API was back.

## Layout

```
cmd/checkin/                 wiring: config, PostgreSQL, Redis, consumer, relay, HTTP, graceful shutdown
internal/admission/          the rule: may this person enter now? (pure, no I/O)
internal/badge/              Ed25519 badge verification (standard library only)
internal/gatepass/           gate pass (EdDSA JWT) verification (standard library only)
internal/config/             environment variables, fetching the public keys
internal/events/             the envelope, the Subscriber and Publisher ports, attendee.checked_in
internal/events/redisstream/ Redis Streams adapters: consumer group, retries, dead letters, lag; publisher
internal/events/rabbitmq/    RabbitMQ adapters: topology, retry queue (TTL), dead letters, confirms, lag
internal/httpapi/            routes, JSON, messages (en, ar), CORS
internal/outbox/             relay: publishes the outbox, woken by check-ins
internal/projection/         applies events to the store
internal/store/              PostgreSQL: embedded migrations, upserts by sequence, check-ins and outbox
```

## Tests

```bash
gofmt -l . && go vet ./... && go test -race ./...

# Also against a real PostgreSQL, Redis and RabbitMQ (skipped when not set; CI sets them)
TEST_DATABASE_URL=postgres://checkin:secret@localhost:5433/checkin?sslmode=disable \
TEST_REDIS_URL=redis://localhost:6379/15 \
TEST_AMQP_URL=amqp://guest:guest@localhost:5672/ go test -race ./...
```
