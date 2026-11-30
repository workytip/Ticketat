# Contracts

Formats shared between services. Each file is checked by **every** service that produces or reads the format, so a change on one side fails the other side's CI.

| File | Format | Checked by |
|---|---|---|
| [`badges-v1.json`](badges-v1.json) | Badge QR codes `TK1.{reference}.{eventId}.{signature}` ([ADR 0004](../docs/decisions/0004-ed25519-signed-badges.md)) | API `tests/Feature/CheckIn/BadgeContractTest.php`, Go `checkin/internal/badge/badge_test.go` |
| [`gate-passes-v1.json`](gate-passes-v1.json) | Gate passes, EdDSA JWTs ([ADR 0007](../docs/decisions/0007-gate-passes-for-the-check-in-service.md)) | API `tests/Feature/CheckIn/GatePassContractTest.php` (signs the claims to exactly these tokens), Go `checkin/internal/gatepass/gatepass_test.go` (accepts exactly the valid ones) |
| [`integration-events-v1.json`](integration-events-v1.json) | Envelope and payloads of `registration.changed` and `event.changed`, published by the API ([integration events](../docs/api/integration-events.md)) | API `tests/Feature/Integration/EventContractTest.php`, Go `checkin/internal/projection/projection_test.go` |
| [`check-in-events-v1.json`](check-in-events-v1.json) | Envelope and payload of `attendee.checked_in`, published by the check-in service | Go `checkin/internal/store/checkins_test.go`, API `tests/Feature/CheckIn/CheckInTest.php` |

The badges were signed by the API's `BadgeSigner` with a key pair made only for this file; that key signs nothing else. To add cases, sign them the same way (a throwaway key from `BadgeSigner::generateKeys()`) and run both test suites.

The gate passes were signed by the API's `GatePassIssuer` with a key pair made only for that file. Its secret key is in the file on purpose, so the API's test can check it signs byte for byte the same tokens; it signs nothing else.
