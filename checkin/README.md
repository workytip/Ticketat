# Ticketat Check-in Service

A Go service for the door ([ADR 0006](../docs/decisions/0006-check-in-as-a-go-service.md)):

- verifies badge QR codes **without the Laravel API** (Ed25519 public key only);
- keeps **its own copy of who may enter**, built from the API's [integration events](../docs/api/integration-events.md) in **its own PostgreSQL**;
- answers "may this person enter now?" from that copy, so the door keeps working while the API is down.

Next: recording check-ins here and publishing them back to the API.

## Run

```bash
# With the rest of the stack (API, outbox relay, Redis, this service and its PostgreSQL)
docker-compose up checkin outbox

# Locally (Go 1.27+)
DATABASE_URL=postgres://checkin:secret@localhost:5433/checkin?sslmode=disable \
REDIS_URL=redis://localhost:6379/0 \
BADGE_PUBLIC_KEY_URL=http://localhost:8000/api/v1/badges/public-key \
go run ./cmd/checkin
```

| Variable | Default | Meaning |
|---|---|---|
| `DATABASE_URL` | | This service's PostgreSQL. Migrations run at start-up. |
| `REDIS_URL` | | Where the API publishes events. |
| `BADGE_PUBLIC_KEY` | | The badge public key (base64), as in `api/.env`. |
| `BADGE_PUBLIC_KEY_URL` | | Used when `BADGE_PUBLIC_KEY` is empty: fetched once at start-up, retried for about a minute while the API starts. |
| `EVENTS_STREAM` | `ticketat.events` | The API's stream. |
| `EVENTS_GROUP` | `checkin` | Consumer group: all instances share it, so each event is handled once. A new group name replays the whole stream. |
| `EVENTS_CONSUMER` | host name | This instance's name in the group. |
| `HTTP_ADDR` | `:8090` | Listen address. |
| `LOG_LEVEL` | `info` | JSON logs; QR codes and contact details are never logged. |

## Endpoints

Same conventions as the API: camelCase JSON, `{"data": ...}`, errors as `{"message": ...}` with the API's wording.

### `POST /v1/admissions/check`

"May the holder of this badge enter now?" Verifies the badge, then decides from the service's own data: the registration must be **confirmed**, the badge for **its** event, and check-in **open**. Nothing is recorded yet.

```json
{ "qr": "TK1.TK-7Q2M9XKA.42.x1hJpr9lU02Uh3W8..." }
```

| Status | When |
|---|---|
| `200` | `{"data": {"reference", "eventId", "name", "company", "ticketType", "seat", "guestOf", "status": "confirmed", "mayEnter": true}}` |
| `422` | Not a valid badge, or may not enter: `{"message": "This registration is cancelled and cannot enter.", "code": "not_confirmed", "data": {...}}`. Codes: `other_event`, `not_confirmed`, `closed`. |
| `404` | A real badge the service has not heard of: events are behind, or it started empty (run `php artisan outbox:snapshot`). |

### `POST /v1/badges/verify`

Only "is this a real badge?": `200 {"data": {"reference", "eventId"}}` or `422`.

### `GET /health` and `GET /ready`

- `/health`: the process is alive (Docker's healthcheck, through `checkin healthcheck`).
- `/ready`: it can do its job. `503` when PostgreSQL or Redis is unreachable. `lag` is how many published events it has not read yet.

```json
{ "status": "ready", "checks": { "database": "ok", "events": "ok" }, "lag": 0 }
```

## Events

The service reads `ticketat.events` with the consumer group `checkin` (`internal/events/redisstream`):

- An event is **acknowledged only after** it was stored. One that fails stays pending and is **retried** after 30 seconds, by this or another instance (an instance that crashed mid-event loses nothing).
- After **5 failed deliveries**, or when it can never succeed (unknown version, unreadable), it goes to **`ticketat.events.dead`** with the reason, and the events behind it continue.
- Events carry the full state and a `sequence`; the store keeps the highest per registration and event, so **duplicates and out-of-order events change nothing**.
- A new group (or an empty database plus `php artisan outbox:snapshot`) rebuilds everything.

The broker is behind `events.Subscriber`: moving to RabbitMQ means another adapter and one line in `main.go`.

Look at dead letters with `redis-cli XRANGE ticketat.events.dead - +`.

## Contracts

| File | Checked here | Checked by the API |
|---|---|---|
| [`contracts/badges-v1.json`](../contracts/badges-v1.json) | `internal/badge/badge_test.go` | `BadgeContractTest.php` |
| [`contracts/integration-events-v1.json`](../contracts/integration-events-v1.json) | `internal/projection/projection_test.go` | `EventContractTest.php` |

## Measured

On a laptop (8 cores), everything on the same machine:

| | |
|---|---|
| Badge verification | about 0.1 ms each; 50 concurrent scanners: ~14,700 requests/s, p99 11 ms |
| Cancel → refused at the door | the door refused the badge **about 30 ms** after the API's cancel request returned |
| Events, end to end | 1,003 events outbox → relay → Redis → projection in about 1.5 s (~650/s) |
| Catching up | ~2,000 waiting events after a restart in about 5 s |
| Memory, image | about 11 MB; 16.6 MB image (static binary on distroless, non-root) |

Verified: the service stopped while someone registered and caught up when it restarted; a new consumer group rebuilt the database from the stream; a re-sent snapshot of 1,002 registrations left exactly 1,002 rows.

## Layout

```
cmd/checkin/                 wiring: config, PostgreSQL, Redis, consumer, HTTP, graceful shutdown
internal/admission/          the rule: may this person enter now? (pure, no I/O)
internal/badge/              Ed25519 badge verification (standard library only)
internal/config/             environment variables, fetching the public key
internal/events/             the envelope and the Subscriber port
internal/events/redisstream/ Redis Streams adapter: consumer group, retries, dead letters, lag
internal/httpapi/            routes and JSON
internal/projection/         applies events to the store
internal/store/              PostgreSQL: embedded migrations, upserts by sequence
```

## Tests

```bash
gofmt -l . && go vet ./... && go test -race ./...

# Also against a real PostgreSQL and Redis (skipped when not set; CI sets them)
TEST_DATABASE_URL=postgres://checkin:secret@localhost:5433/checkin?sslmode=disable \
TEST_REDIS_URL=redis://localhost:6379/15 go test -race ./...
```
