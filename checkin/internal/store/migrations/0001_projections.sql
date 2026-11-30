-- This service's own copy of what the API publishes (ADR 0006). Never written by the API.

-- event.changed
CREATE TABLE events (
    event_id            bigint PRIMARY KEY,
    organization_id     bigint NOT NULL,
    title               text NOT NULL,
    status              text NOT NULL,
    starts_at           timestamptz NOT NULL,
    ends_at             timestamptz NOT NULL,
    timezone            text NOT NULL,
    check_in_opens_at   timestamptz NOT NULL,
    check_in_closes_at  timestamptz NOT NULL,
    -- Outbox sequence of the state stored here: older or repeated events are ignored
    sequence            bigint NOT NULL,
    updated_at          timestamptz NOT NULL DEFAULT now()
);

-- registration.changed: who may enter, and what the door shows
CREATE TABLE admissions (
    reference           text PRIMARY KEY,
    registration_id     bigint NOT NULL UNIQUE,
    event_id            bigint NOT NULL,
    organization_id     bigint NOT NULL,
    status              text NOT NULL,
    name                text NOT NULL,
    company             text,
    ticket_type         text NOT NULL,
    seat                text,
    guest_of            text,
    sequence            bigint NOT NULL,
    updated_at          timestamptz NOT NULL DEFAULT now()
);

CREATE INDEX admissions_event ON admissions (event_id, status);
