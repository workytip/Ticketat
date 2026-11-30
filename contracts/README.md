# Contracts

Formats shared between services. Each file is checked by **every** service that produces or reads the format, so a change on one side fails the other side's CI.

| File | Format | Checked by |
|---|---|---|
| [`badges-v1.json`](badges-v1.json) | Badge QR codes `TK1.{reference}.{eventId}.{signature}` ([ADR 0004](../docs/decisions/0004-ed25519-signed-badges.md)) | API `tests/Feature/CheckIn/BadgeContractTest.php`, Go `checkin/internal/badge/badge_test.go` |
| [`integration-events-v1.json`](integration-events-v1.json) | Envelope and payloads of `registration.changed` and `event.changed` ([integration events](../docs/api/integration-events.md)) | API `tests/Feature/Integration/EventContractTest.php`, Go `checkin/internal/projection/projection_test.go` |

The badges were signed by the API's `BadgeSigner` with a key pair made only for this file; that key signs nothing else. To add cases, sign them the same way (a throwaway key from `BadgeSigner::generateKeys()`) and run both test suites.
