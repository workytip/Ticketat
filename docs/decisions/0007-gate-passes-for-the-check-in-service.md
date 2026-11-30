# 0007. Gate passes for the check-in service

- **Status:** Accepted
- **Date:** 2026-11-30

## Context

With [ADR 0006](0006-check-in-as-a-go-service.md), the Go check-in service records check-ins, so scanners must call it directly: going through the API would put the API back in the path of the door. The service must then know **who is scanning, for which event**, without asking the API.

- Members sign in with **Sanctum**, whose tokens are random strings checked against the API's database. The service cannot verify them.
- Devices use **Passport** ([ADR 0005](0005-sanctum-for-people-passport-for-devices.md)) access tokens, which are JWTs (RS256), but they say nothing about the organization's events, and revocation lives in the API's database.

## Options considered

1. **The API in front of the service:** the scanner calls the API, which calls the service. Simplest, but the door stops when the API stops, which is what ADR 0006 is meant to prevent.
2. **The service verifies Passport tokens, devices only:** members' phones keep checking in through the API. Two places would record check-ins, and the same badge could enter once through each.
3. **Gate passes:** the API issues a short-lived signed pass to a member or a device, for one event. The service verifies it offline with the API's public key, like a badge.

## Decision

Option 3.

- A gate pass is a **JWT signed with Ed25519** (`"alg": "EdDSA"`, RFC 8037): `iss`, `aud: ticketat-checkin`, `sub` (`member:{id}` or `device:{client id}`), `name`, `org`, `event`, `iat`, `exp`.
- **Its own key pair** (`php artisan gate-passes:keys`), not the badge keys: a key signs one kind of thing, and either can be rotated alone. The service reads the public key from the API at start-up (`/api/v1/gate-passes/public-key`), like the badge key.
- **Short-lived:** 4 hours (`GATE_PASS_TTL_MINUTES`), and never after the event ends. Members get one from `POST /organizations/{slug}/events/{id}/gate-pass` (the check-in permission), devices from `POST /device/gate-pass` with their Passport token. The web scanner renews it every 30 minutes while the API is reachable and keeps the last one for the session.
- **The algorithm is fixed by the verifier**, never read from the token: `alg: none` and HS256 signed with the public key (the classic JWT confusions) are refused. No JWT library on either side: about 40 lines each, with a shared contract (`contracts/gate-passes-v1.json`): the API must sign its claims to exactly its tokens (Ed25519 is deterministic), the service must accept exactly the valid ones.
- The **check-in service is the only place that records check-ins**. The API's `POST .../check-ins` and `POST /device/check-ins` were removed; its `check_ins` table is a copy fed by `attendee.checked_in` events.

## Consequences

- The door keeps working while the API is down, for scanners that opened before the outage (tested in a browser: the API was stopped and the open scanner kept checking people in).
- **A pass cannot be revoked.** A member removed from the organization, or a revoked device, can keep scanning with a pass it already holds until it expires (at most 4 hours, and only for that event). This is the price of not asking the API; it is documented for organizers, and the lifetime is a setting. A denylist published as an event is the next step if it is ever needed.
- One more key pair to manage per environment, and one more contract to keep in sync.
- The browser calls a second origin, so the service has CORS for the web app (`ALLOWED_ORIGINS`). Passes go in the `Authorization` header, never in cookies, so no credentials mode and no CSRF surface.
