# Ticketat Check-in Service

A Go service for the door. It verifies badge QR codes **without the Laravel API**: only the API's Ed25519 public key is needed, so a forged or edited badge is refused even while the API is down or unreachable.

This is the first step of check-in as its own service ([ADR 0006](../docs/decisions/0006-check-in-as-a-go-service.md)). Next it will keep its own list of who may enter, fed by events from the API, and record check-ins in its own database.

## Run

```bash
# Locally (Go 1.27+)
BADGE_PUBLIC_KEY_URL=http://localhost:8000/api/v1/badges/public-key go run ./cmd/checkin

# With the rest of the stack
docker-compose up checkin
```

| Variable | Default | Meaning |
|---|---|---|
| `BADGE_PUBLIC_KEY` | | The badge public key (base64), as `BADGE_PUBLIC_KEY` in `api/.env`. |
| `BADGE_PUBLIC_KEY_URL` | | Used when `BADGE_PUBLIC_KEY` is empty: fetched once at start-up, retried for about a minute while the API starts. |
| `HTTP_ADDR` | `:8090` | Listen address. |
| `LOG_LEVEL` | `info` | `debug`, `info`, `warn` or `error`. Logs are JSON lines and never contain QR codes. |

## Endpoints

Same conventions as the API: camelCase JSON, `{"data": ...}` on success, `{"message": ...}` on errors.

### `POST /v1/badges/verify`

```json
{ "qr": "TK1.TK-7Q2M9XKA.42.x1hJpr9lU02Uh3W8..." }
```

| Status | Body |
|---|---|
| `200` | `{"data": {"reference": "TK-7Q2M9XKA", "eventId": 42}}` |
| `422` | `{"message": "This is not a valid badge. It may be damaged or forged."}` (same text as the API) |

It answers "is this a real badge?", not "may this person enter?". Cancellations and double entry are still checked by the API, until this service receives registration events and records check-ins itself (ADR 0006).

### `GET /health`

`{"status": "ok"}`. The Docker image uses it through `checkin healthcheck`, because the image has no shell or curl.

## The badge contract

The badge format is defined by the API (`BadgeSigner`, [ADR 0004](../docs/decisions/0004-ed25519-signed-badges.md)). [`contracts/badges-v1.json`](../contracts/badges-v1.json) holds badges signed by the real PHP code with a test-only key, each marked valid or invalid: tampered reference, other event, cut signature, other key, padding, spaces...

- Go runs them in `internal/badge/badge_test.go`.
- PHP runs the same file in `api/tests/Feature/CheckIn/BadgeContractTest.php`.

Neither side can change the format alone: the other side's CI fails. Both CI workflows run when `contracts/` changes.

## Measured

On a laptop (8 cores), with the load generator on the same machine:

| | |
|---|---|
| One verification | about 0.1 ms (`go test -bench . ./internal/badge`) |
| 50 concurrent scanners, 10 s | **~14,700 requests/s**, p50 2.4 ms, p99 11 ms, no errors |
| Memory | about 11 MB |
| Image | 9.4 MB (static binary on distroless, non-root) |

Verified with a badge issued by the running API, then with the API stopped: the same badge was still accepted, and a forged one refused.

## Layout

```
cmd/checkin/          main: config, logging, HTTP server, graceful shutdown, healthcheck
internal/badge/       Ed25519 badge verification (standard library only)
internal/config/      environment variables, fetching the public key with retries
internal/httpapi/     routes, JSON responses, request logging, panic recovery
```

## Tests

```bash
gofmt -l . && go vet ./... && go test -race ./...
```
