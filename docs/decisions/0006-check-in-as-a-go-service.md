# 0006. Check-in as a separate Go service

- **Status:** Accepted
- **Date:** 2026-11-30

## Context

Check-in is the one part of Ticketat with a hard deadline: hundreds of people arrive in the same half hour, and the door cannot wait for anything else. In the Laravel API it shares a process, a database and deploys with registration, payments and the dashboard. A slow refund job, a migration, or an API outage should not stop people from entering a ceremony.

Badges are already designed for this: they are Ed25519-signed ([ADR 0004](0004-ed25519-signed-badges.md)), so anything holding the public key can tell a real badge from a forged one without asking the API.

## Decision

Check-in becomes a separate service, written in Go, that **owns check-in**:

1. **Verify badges offline** with the public key.
2. **Keep its own list of who may enter** ([integration events](../api/integration-events.md)). The API publishes events (`registration.confirmed`, `registration.cancelled`...) and the service builds its own copy in **its own PostgreSQL database**. It never reads the API's MySQL.
3. **Record check-ins itself**, with a unique constraint deciding double scans (as the API did, [ADR 0002](0002-seat-uniqueness-in-the-database.md)), and publish `attendee.checked_in` events back. The API consumes them for the dashboard and Reverb. Scanners call the service directly with a gate pass from the API ([ADR 0007](0007-gate-passes-for-the-check-in-service.md)).

Messaging between the services:

- **Redis Streams first**: Redis already runs in the stack, so there is no new infrastructure, and it has consumer groups, acknowledgements and replay.
- **RabbitMQ later**, to learn exchanges, routing and dead letter queues (done: [ADR 0008](0008-rabbitmq-as-a-second-broker.md), as a second adapter; Redis stays the default). To make that switch an adapter change and not a rewrite:
  - Both services talk to an **event bus interface** (ports and adapters). Redis is one adapter.
  - Events use one **envelope**, independent of the broker: `id`, `type`, `version`, `occurredAt`, `payload`.
  - The API writes events to an **outbox table** in the same transaction as the change, and a relay publishes them. An event is never lost after a commit, and never sent for a rolled-back change.
  - Consumers are **idempotent**, because every broker can deliver twice: events carry the whole current state and a `sequence`, and a consumer keeps the highest sequence per entity, so duplicates and out-of-order events change nothing (no table of processed ids needed).
  - Events a consumer cannot process (unknown version, unreadable, failing again and again) go to a **dead letter** stream with the reason, so they never block the events behind them.

Why Go: a small static binary (an image under 20 MB, about 11 MB of memory), fast cryptography in the standard library, and simple concurrency for many scanners at once.

## Consequences

- The door keeps working when the API is down or being deployed, and knows about cancellations made before the outage. Check-ins made during it reach the dashboard when the API is back.
- **Eventual consistency:** a cancellation reaches the door after the event is delivered (normally under a second). For the seconds in between, a just-cancelled badge could still enter. This is accepted, and documented for organizers.
- Two services to run, monitor and deploy, and a contract to keep in sync. The badge format is pinned by a shared contract test ([`contracts/badges-v1.json`](../../contracts/badges-v1.json)) that both CI pipelines run.
- More infrastructure on the free hosting plan: PostgreSQL is small, and RabbitMQ, if adopted, could run on a hosted free plan instead of on the server.
