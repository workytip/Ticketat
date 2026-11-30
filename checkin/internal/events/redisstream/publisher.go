package redisstream

import (
	"context"
	"encoding/json"
	"fmt"

	"github.com/redis/go-redis/v9"

	"github.com/workytip/Ticketat/checkin/internal/events"
)

// Publisher appends this service's events to one stream, in the format the API's
// RedisStreamsBus uses (fields "type" and "envelope"), so one consumer adapter reads both.
type Publisher struct {
	rdb       *redis.Client
	stream    string
	maxLength int64
}

// NewPublisher trims the stream to about maxLength entries (MAXLEN ~).
func NewPublisher(rdb *redis.Client, stream string, maxLength int64) *Publisher {
	return &Publisher{rdb: rdb, stream: stream, maxLength: maxLength}
}

var _ events.Publisher = (*Publisher)(nil)

// Publish returns once Redis accepted the event.
func (p *Publisher) Publish(ctx context.Context, e events.Envelope) error {
	body, err := json.Marshal(e)
	if err != nil {
		return err
	}
	err = p.rdb.XAdd(ctx, &redis.XAddArgs{Stream: p.stream, MaxLen: p.maxLength, Approx: true, Values: map[string]any{"type": e.Type, "envelope": body}}).Err()
	if err != nil {
		return fmt.Errorf("publishing %s to %s: %w", e.ID, p.stream, err)
	}

	return nil
}
