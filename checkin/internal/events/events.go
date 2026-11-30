// Package events is the service's side of the integration events contract (ADR 0006).
//
// The rest of the service depends only on Envelope, Handler, Subscriber and Publisher. The broker is
// an adapter (internal/events/redisstream today), so moving to RabbitMQ means writing
// another adapter, not changing the projection or the HTTP API.
//
// This is the "ports and adapters" (hexagonal) idea: the core of the service defines the
// interfaces it needs (the ports: Subscriber, Publisher), and each technology plugs in
// behind them (the adapters). In Go, a type satisfies an interface just by having its
// methods; the adapters never mention this package's interfaces to implement them.
package events

import (
	"context"
	"encoding/json"
	"errors"
	"time"
)

// Envelope is the broker-independent message the API publishes from its outbox.
type Envelope struct {
	ID         string          `json:"id"`
	Type       string          `json:"type"`
	Version    int             `json:"version"`
	Sequence   int64           `json:"sequence"`
	OccurredAt time.Time       `json:"occurredAt"`
	Payload    json.RawMessage `json:"payload"`
}

// Handler processes one event. Returning nil acknowledges it. Any other error means
// "try again later", except ErrPermanent, which sends it straight to the dead letters.
type Handler func(ctx context.Context, event Envelope) error

// Subscriber delivers events to a handler until ctx is cancelled.
type Subscriber interface {
	Subscribe(ctx context.Context, handle Handler) error
}

// Publisher sends this service's own events (from its outbox) to the broker.
type Publisher interface {
	Publish(ctx context.Context, event Envelope) error
}

// AttendeeCheckedInType is published by this service when someone enters.
const AttendeeCheckedInType = "attendee.checked_in"

// AttendeeCheckedIn is the payload of attendee.checked_in v1
// (contracts/check-in-events-v1.json). A fact that never changes: consumers record it
// once per registration.
type AttendeeCheckedIn struct {
	CheckInID      string    `json:"checkInId"`
	RegistrationID int64     `json:"registrationId"`
	Reference      string    `json:"reference"`
	EventID        int64     `json:"eventId"`
	OrganizationID int64     `json:"organizationId"`
	Gate           *string   `json:"gate"`
	Method         string    `json:"method"` // "scan" or "manual" (typed reference)
	ScannedBy      Scanner   `json:"scannedBy"`
	CheckedInAt    time.Time `json:"checkedInAt"`
}

// Scanner is who let the attendee in: a gate member or a scanner device.
type Scanner struct {
	Type string `json:"type"` // "member" or "device"
	ID   string `json:"id"`
	Name string `json:"name"`
}

// ErrPermanent marks events that can never succeed (unreadable, unsupported version):
// retrying would only delay the events behind them.
var ErrPermanent = errors.New("permanent failure")
