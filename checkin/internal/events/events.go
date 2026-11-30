// Package events is the service's side of the integration events contract (ADR 0006).
//
// The rest of the service depends only on Envelope, Handler and Subscriber. The broker is
// an adapter (internal/events/redisstream today), so moving to RabbitMQ means writing
// another adapter, not changing the projection or the HTTP API.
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

// ErrPermanent marks events that can never succeed (unreadable, unsupported version):
// retrying would only delay the events behind them.
var ErrPermanent = errors.New("permanent failure")
