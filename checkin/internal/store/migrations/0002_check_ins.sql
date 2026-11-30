-- Check-ins: recorded here, and only here (ADR 0006). The API keeps a copy, fed by the
-- attendee.checked_in events this service publishes from its outbox.

-- unique(registration_id): a badge enters once. When two gates scan the same badge at
-- the same moment, the database accepts one and the other gets "already checked in".
CREATE TABLE check_ins (
    check_in_id      uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    registration_id  bigint NOT NULL UNIQUE,
    reference        text NOT NULL,
    event_id         bigint NOT NULL,
    organization_id  bigint NOT NULL,
    gate             text,
    -- scan | manual (typed reference when a badge cannot be read)
    method           text NOT NULL,
    -- member | device, with their id and name at the time
    scanner_type     text NOT NULL,
    scanner_id       text NOT NULL,
    scanner_name     text NOT NULL,
    checked_in_at    timestamptz NOT NULL
);

CREATE INDEX check_ins_event ON check_ins (event_id);

-- Transactional outbox: written in the same transaction as the check-in, published by
-- the relay. The id is the envelope's sequence.
CREATE TABLE outbox (
    id            bigserial PRIMARY KEY,
    event_id      uuid NOT NULL UNIQUE DEFAULT gen_random_uuid(),
    type          text NOT NULL,
    version       int NOT NULL,
    -- json, not jsonb: published exactly as written (jsonb reorders keys)
    payload       json NOT NULL,
    occurred_at   timestamptz NOT NULL,
    published_at  timestamptz,
    attempts      int NOT NULL DEFAULT 0,
    last_error    text
);

-- Waiting events, oldest first
CREATE INDEX outbox_unpublished ON outbox (id) WHERE published_at IS NULL;
