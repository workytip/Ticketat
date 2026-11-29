# 0002. Seat uniqueness enforced by the database, not Redis locks

- **Status:** Accepted
- **Date:** 2026-11-28

## Context

The first design (concert ticketing) let people pick a seat **before** registering: a seat had to be held for a few minutes while they filled in details and paid. That needed a temporary lock per seat with an expiry, planned in Redis (`SET seat:{event}:{seat} NX PX 600000`).

Ticketat now serves formal events, and the flow is **register first, then choose a seat**. By the time someone picks a seat, their registration already holds a spot in the ticket type capacity (row lock on the ticket type, see the registrations docs). Choosing a seat is a single, short write.

## Options considered

1. **Redis lock per seat**, then write the assignment to MySQL. Two systems must agree; if Redis restarts or a lock expires early, MySQL is the only real record anyway. Needs cleanup of stale locks.
2. **Unique index `(event_id, seat_id)` on `seat_assignments`.** The database rejects the second insert for the same seat. No extra system, no expiry, the guarantee lives where the data lives.
3. **`SELECT ... FOR UPDATE` on the seat row**, then insert. Works, but the unique index already gives the same guarantee with less code.

## Decision

Option 2. `SeatingService::assign()` deletes the person's previous seat and inserts the new ones in one transaction. A `UniqueConstraintViolationException` rolls everything back and becomes `409 Conflict`.

Seats are released by `RegistrationObserver` whenever a registration stops holding a spot, so every path (cancel, reject, expiry) frees seats without each action remembering to.

## Consequences

- Correct under concurrency without Redis: measured on MySQL 8.4, 20 simultaneous requests for one seat gave 1 success and 19 × `409`.
- Redis stays for the queue and cache only; losing it cannot double-book a seat.
- There is no "temporary hold" on a seat. If a future flow needs one again (for example choosing a seat before paying in a public sale), it can be added as a short-lived assignment row with an expiry, still protected by the same unique index.
- Broadcasts (`SeatsChanged`) are dispatched after commit, so clients never see seats from rolled-back transactions.
