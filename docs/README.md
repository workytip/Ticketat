# Ticketat Documentation

## API

| Document | Covers |
|---|---|
| [Conventions](api/conventions.md) | Base URL, versioning, headers, casing, response and error shapes, status codes, localization, rate limits |
| [Authentication](api/authentication.md) | Register, login, logout, current user, sign in with Google |
| [Organizations](api/organizations.md) | Organizations (tenants), members, roles and permissions |
| [Venues](api/venues.md) | Venues, sections and generated seats |
| [Events](api/events.md) | Events, access and seating modes, ticket types, publishing, public listing |
| [Registrations](api/registrations.md) | Registering (account optional), statuses, capacity under load, approvals, emails |
| [Invitations](api/invitations.md) | Bulk invitations, secret links, accepting with guests, resend and revoke |
| [Seating](api/seating.md) | Seat maps, attendees choosing seats, protocol seating, live WebSocket updates |
| [Payments](api/payments.md) | Checkout, Stripe, Paymob and fake gateways, webhooks, idempotency, refunds, organizer summary |
| [Badges and check-in](api/check-in.md) | Signed QR badges, gate passes, check-in at the check-in service, dashboard, live presence channel |
| [Scanner devices](api/scanner-devices.md) | OAuth2 client credentials devices (Passport), tokens, device gate passes, revoking |
| [Integration events](api/integration-events.md) | Events between services, both ways: outbox, relay, envelope, types, consumers, duplicates and order, Redis Streams or RabbitMQ, operating it |
| [Platform admin](api/admin.md) | Read-only view of every organization: totals, money per gateway, health of refunds, outbox and check-in, who is an admin |

## Services

| Service | Docs |
|---|---|
| Check-in (Go): offline badge and gate pass verification, its own copy of who may enter, records check-ins | [checkin/README.md](../checkin/README.md) |
| Shared contracts between services | [contracts/](../contracts/) (badge format, gate passes, integration events both ways; run by both CI pipelines) |

## Decisions

Architecture Decision Records: why things are built the way they are.

| # | Decision |
|---|---|
| [0001](decisions/0001-row-level-tenancy-with-spatie-teams.md) | Row-level tenancy with spatie/laravel-permission teams |
| [0002](decisions/0002-seat-uniqueness-in-the-database.md) | Seat uniqueness enforced by the database, not Redis locks |
| [0003](decisions/0003-payments-through-a-gateway-interface.md) | Payments through a gateway interface, confirmed only by webhooks |
| [0004](decisions/0004-ed25519-signed-badges.md) | Badges carry an Ed25519-signed QR code |
| [0005](decisions/0005-sanctum-for-people-passport-for-devices.md) | Sanctum for people, Passport for devices |
| [0006](decisions/0006-check-in-as-a-go-service.md) | Check-in as a separate Go service, events between services |
| [0007](decisions/0007-gate-passes-for-the-check-in-service.md) | Gate passes: how scanners prove who they are to the check-in service |
| [0008](decisions/0008-rabbitmq-as-a-second-broker.md) | RabbitMQ as a second broker, next to Redis Streams |
| [0009](decisions/0009-payment-gateways-as-a-package.md) | Payment gateways as an open-source package (workytip/laravel-egypt-payments) |

## Postman

The [`postman/`](postman/) folder has a collection with every endpoint and a local environment.

1. In Postman: **Import** → select both files in `docs/postman/`.
2. Select the **Ticketat Local** environment (top right).
3. Run **Auth → Register** or **Auth → Login**. The token is saved automatically and used by every protected request.
4. **Organizations → Create** saves `orgSlug`, **Members → Add** saves `memberId`, **Venues → Create** saves `venueId`, **Events → Create** saves `eventId`, **Ticket types → Create** saves `ticketTypeId`, **Registrations → Register** saves `registrationReference`, `manageToken` and `registrationId`, and **Invitations → Send** saves `invitationId`, for the requests that need them.
5. Invitation links are only in emails. Locally, set `MAIL_MAILER=log`, copy the token from the link in `storage/logs/laravel.log`, and paste it into the `invitationToken` variable.

The collection is updated in the same pull request as the endpoints it describes. The **Check-in service (Go)** folder uses `checkinUrl` (default `http://localhost:8090`).
