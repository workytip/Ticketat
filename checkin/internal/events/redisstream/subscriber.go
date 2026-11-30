// Package redisstream is the Redis Streams adapter for events.Subscriber (ADR 0006).
//
// Redis Streams in short:
//
//   - A stream is an append-only log. XADD appends an entry with an id like
//     "1764470000000-0" (time in ms, then a counter), so ids are in publishing order.
//     Entries stay after being read; several readers can read the same stream.
//   - A consumer group is a named reader with its own position in the stream. The API
//     reads ticketat.checkin.events as group "api"; this service reads ticketat.events as
//     group "checkin". Each group sees every entry once.
//   - Several consumers (instances) in one group share the work: XREADGROUP gives each
//     new entry to one of them.
//   - The Pending Entries List (PEL): an entry given to a consumer stays "pending" until
//     the consumer acknowledges it (XACK). If the consumer crashes, the entry stays
//     pending, and another consumer can take it over (XCLAIM). That is how nothing is lost.
//
// It reads the API's stream with a consumer group, so several instances of this service
// share the work and each event is handled by one of them. An event is acknowledged only
// after it was handled; one left pending (crash, temporary error) is claimed again after
// ClaimIdle, and after MaxDeliveries attempts it goes to the dead letter stream for a
// person to look at, so one bad event never blocks the others.
package redisstream

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"log/slog"
	"strings"
	"time"

	"github.com/redis/go-redis/v9"

	"github.com/workytip/Ticketat/checkin/internal/events"
)

// Options configure the subscriber. Zero values get sensible defaults.
type Options struct {
	Stream        string        // the API's stream, "ticketat.events"
	Group         string        // this service's consumer group, "checkin"
	Consumer      string        // this instance (host name)
	DeadStream    string        // where failed events go, Stream + ".dead"
	MaxDeliveries int64         // attempts before dead-lettering, 5
	ClaimIdle     time.Duration // how long an event may stay pending before it is retried, 30s
	Block         time.Duration // how long one read waits for new events, 2s
	Batch         int64         // events per read, 100
}

// Subscriber reads a Redis stream through a consumer group.
type Subscriber struct {
	client *redis.Client
	opts   Options
	logger *slog.Logger
}

func New(client *redis.Client, opts Options, logger *slog.Logger) *Subscriber {
	if opts.DeadStream == "" {
		opts.DeadStream = opts.Stream + ".dead"
	}
	if opts.MaxDeliveries == 0 {
		opts.MaxDeliveries = 5
	}
	if opts.ClaimIdle == 0 {
		opts.ClaimIdle = 30 * time.Second
	}
	if opts.Block == 0 {
		opts.Block = 2 * time.Second
	}
	if opts.Batch == 0 {
		opts.Batch = 100
	}

	return &Subscriber{client: client, opts: opts, logger: logger}
}

// Subscribe delivers events to handle until ctx is cancelled.
func (s *Subscriber) Subscribe(ctx context.Context, handle events.Handler) error {
	// "0": a new group starts from the beginning of the stream, so nothing published
	// before this service first ran is missed. MKSTREAM: the API may not have published yet.
	err := s.client.XGroupCreateMkStream(ctx, s.opts.Stream, s.opts.Group, "0").Err()
	if err != nil && !strings.Contains(err.Error(), "BUSYGROUP") {
		return fmt.Errorf("creating consumer group %s: %w", s.opts.Group, err)
	}

	nextClaim := time.Now()
	for ctx.Err() == nil {
		if time.Now().After(nextClaim) {
			if err := s.retryPending(ctx, handle); err != nil && ctx.Err() == nil {
				s.logger.Warn("retrying pending events failed", "error", err)
			}
			nextClaim = time.Now().Add(s.opts.ClaimIdle / 2)
		}

		// ">" means "entries never given to any consumer of this group yet". Block waits up
		// to that long for new entries instead of polling in a tight loop.
		streams, err := s.client.XReadGroup(ctx, &redis.XReadGroupArgs{
			Group: s.opts.Group, Consumer: s.opts.Consumer, Streams: []string{s.opts.Stream, ">"},
			Count: s.opts.Batch, Block: s.opts.Block,
		}).Result()
		if errors.Is(err, redis.Nil) || ctx.Err() != nil {
			continue
		}
		if err != nil {
			s.logger.Warn("reading events failed, retrying", "error", err)
			sleep(ctx, time.Second)
			continue
		}

		for _, stream := range streams {
			for _, message := range stream.Messages {
				s.process(ctx, message, handle)
			}
		}
	}

	return nil
}

// process handles one message: acknowledge on success or permanent failure (after
// dead-lettering it), leave it pending on a temporary failure.
func (s *Subscriber) process(ctx context.Context, message redis.XMessage, handle events.Handler) {
	raw, _ := message.Values["envelope"].(string)
	var event events.Envelope
	if err := json.Unmarshal([]byte(raw), &event); err != nil || event.ID == "" {
		s.deadLetter(ctx, message, fmt.Sprintf("unreadable envelope: %v", err))
		return
	}

	err := handle(ctx, event)
	switch {
	case err == nil:
		s.ack(ctx, message.ID)
	case errors.Is(err, events.ErrPermanent):
		s.deadLetter(ctx, message, err.Error())
	default:
		// Stays pending: retried after ClaimIdle, by this or another instance
		s.logger.Warn("event failed, will retry", "id", event.ID, "type", event.Type, "error", err)
	}
}

// retryPending takes over events pending for longer than ClaimIdle (failed, or their
// instance stopped) and handles them again; too many attempts go to the dead letters.
func (s *Subscriber) retryPending(ctx context.Context, handle events.Handler) error {
	// Pending entries idle for at least ClaimIdle: given to a consumer that failed on them
	// or died. RetryCount counts how many times each was delivered.
	pending, err := s.client.XPendingExt(ctx, &redis.XPendingExtArgs{
		Stream: s.opts.Stream, Group: s.opts.Group, Idle: s.opts.ClaimIdle, Start: "-", End: "+", Count: s.opts.Batch,
	}).Result()
	if err != nil {
		return err
	}

	for _, entry := range pending {
		// XClaim moves the entry to this consumer. MinIdle again: if another instance
		// claimed it a moment ago (it is no longer idle), Redis gives us nothing.
		claimed, err := s.client.XClaim(ctx, &redis.XClaimArgs{
			Stream: s.opts.Stream, Group: s.opts.Group, Consumer: s.opts.Consumer, MinIdle: s.opts.ClaimIdle, Messages: []string{entry.ID},
		}).Result()
		if err != nil || len(claimed) == 0 {
			continue // another instance took it first
		}
		// RetryCount is the number of deliveries before this claim
		if entry.RetryCount >= s.opts.MaxDeliveries {
			s.deadLetter(ctx, claimed[0], fmt.Sprintf("failed %d times", entry.RetryCount))
			continue
		}
		s.process(ctx, claimed[0], handle)
	}

	return nil
}

// deadLetter copies the entry to the dead letter stream (Stream + ".dead") with the
// reason, then acknowledges the original so it stops being retried. Read the dead letters
// with: redis-cli XRANGE ticketat.events.dead - +
func (s *Subscriber) deadLetter(ctx context.Context, message redis.XMessage, reason string) {
	err := s.client.XAdd(ctx, &redis.XAddArgs{Stream: s.opts.DeadStream, Values: map[string]any{
		"stream": s.opts.Stream, "originalId": message.ID, "group": s.opts.Group, "reason": reason, "envelope": message.Values["envelope"],
	}}).Err()
	if err != nil {
		// Not acknowledged: it will be tried again rather than lost
		s.logger.Error("could not dead-letter event", "id", message.ID, "error", err)
		return
	}
	s.logger.Error("event dead-lettered", "id", message.ID, "reason", reason, "deadStream", s.opts.DeadStream)
	s.ack(ctx, message.ID)
}

// ack removes the entry from the group's pending list: handled, never delivered again.
func (s *Subscriber) ack(ctx context.Context, id string) {
	if err := s.client.XAck(ctx, s.opts.Stream, s.opts.Group, id).Err(); err != nil {
		s.logger.Warn("acknowledging failed, the event may be delivered again", "id", id, "error", err)
	}
}

// Lag is how many events in the stream this group has not read yet (Redis 7+), for /ready.
func (s *Subscriber) Lag(ctx context.Context) (int64, error) {
	groups, err := s.client.XInfoGroups(ctx, s.opts.Stream).Result()
	if err != nil {
		return 0, err
	}
	for _, group := range groups {
		if group.Name == s.opts.Group {
			return group.Lag, nil
		}
	}

	return 0, fmt.Errorf("consumer group %s not found", s.opts.Group)
}

func sleep(ctx context.Context, d time.Duration) {
	select {
	case <-ctx.Done():
	case <-time.After(d):
	}
}
