# 0008. RabbitMQ as a second broker, next to Redis Streams

- **Status:** Accepted
- **Date:** 2026-11-30

## Context

[ADR 0006](0006-check-in-as-a-go-service.md) started integration events on Redis Streams, with the plan to try RabbitMQ later behind the same ports (`EventBus` and `EventSubscriber` in the API, `events.Publisher` and `events.Subscriber` in Go). RabbitMQ is the broker many teams run, with routing, dead letter exchanges and publisher confirms built in. The demo server has about 1 GB of RAM, where RabbitMQ (about 110 MB idle) is a real cost.

## Decision

Add RabbitMQ as a **second adapter on both sides**, chosen by configuration: `INTEGRATION_BUS=redis|rabbitmq` in the API, `BROKER=redis|rabbitmq` in the check-in service. **Redis stays the default.** Nothing above the adapters changed: the outbox, the relays, the envelope, the handlers and the contracts are the same for both.

Topology (declared idempotently by both services, with identical arguments):

- **One topic exchange per producer:** `ticketat.events` (API) and `ticketat.checkin.events` (check-in service). The routing key is the event type, so each consumer binds its own queue to the types it wants (`registration.*`, `event.*` for the check-in service; `attendee.*` for the API). A new service binds a new queue: fan-out without changing a producer.
- **Quorum queues**, one per consumer (`checkin`, `api`), shared by all instances of that service.
- **Retries with TTL and a dead letter exchange:** a failed message is rejected; the queue's dead letter route moves it to `{queue}.retry`, which holds it for 30 s (`x-message-ttl`) and dead-letters it back to `{queue}`. Attempts are counted from the `x-death` header. This replaces the `XPENDING`/`XCLAIM` loop written by hand for Redis.
- **Dead letters:** after 5 attempts, or at once for an event that can never succeed, the consumer copies it to `{queue}.dead` with the reason (`x-reason`) and then acknowledges it.
- **Nothing silently dropped:** both exchanges have the alternate exchange `ticketat.unrouted`, so a message no queue is bound for yet is kept there instead of being discarded.
- **Publisher confirms:** an outbox event is marked published only after RabbitMQ confirmed it, like after `XADD` returned an id.

Libraries: `php-amqplib/php-amqplib` (pure PHP, needs `ext-sockets`) and `github.com/rabbitmq/amqp091-go` (the RabbitMQ team's Go client).

## Consequences

- **No replay.** A stream is a log that a new consumer group can read from the start; a queue is emptied as it is consumed. With RabbitMQ, a new service or a lost database is rebuilt with `php artisan outbox:snapshot` (safe, since consumers keep the newest state by `sequence`), not by reading history.
- **Order across retries is not kept** (a retried message comes back after newer ones). It never mattered here: `registration.changed` and `event.changed` carry full state with a `sequence`, and `attendee.checked_in` is recorded once per registration.
- **Switching brokers:** let the queues drain (`lag` 0 in `/ready`) before switching, or switch and run `php artisan outbox:snapshot`. Messages waiting in one broker do not move to the other.
- **Cost:** about 110 MB of RAM for RabbitMQ, so it runs only with `docker-compose --profile rabbitmq`, or on a hosted free plan (CloudAMQP "Little Lemur": 1 million messages a month, 20 connections, 100 queues; deleted after two months without traffic, no uptime guarantee, so for the demo only). The code costs nothing while unused: the adapters connect only when chosen. The check-in service image grew from 17.1 to 17.6 MB.
- Both adapters are tested against real brokers in CI, so either can be switched on at any time.
