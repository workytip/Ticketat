// Package outbox publishes the events this service writes to its outbox table, like the
// API's `outbox:relay` (ADR 0006): at least once, oldest first, surviving broker and
// database outages.
package outbox

import (
	"context"
	"log/slog"
	"time"

	"github.com/workytip/Ticketat/checkin/internal/events"
)

// Store is the outbox table (the PostgreSQL store, or a fake).
type Store interface {
	PublishPending(ctx context.Context, limit int, publish func(context.Context, events.Envelope) error) (int, error)
	PrunePublished(ctx context.Context, before time.Time) (int64, error)
}

// Relay moves outbox events to the broker.
type Relay struct {
	store     Store
	publisher events.Publisher
	logger    *slog.Logger
	wake      chan struct{}

	Batch         int           // events per transaction
	Poll          time.Duration // how often to look when nobody called Notify
	RetryAfter    time.Duration // wait after a failure
	KeepPublished time.Duration // published events are deleted after this long
}

// New returns a relay with sensible defaults.
func New(store Store, publisher events.Publisher, logger *slog.Logger) *Relay {
	return &Relay{
		store: store, publisher: publisher, logger: logger, wake: make(chan struct{}, 1),
		Batch: 100, Poll: time.Second, RetryAfter: time.Second, KeepPublished: 7 * 24 * time.Hour,
	}
}

// Notify says an event was just committed, so it is published now rather than at the
// next poll: the dashboard sees a check-in within milliseconds. It never blocks.
func (r *Relay) Notify() {
	// wake has room for one signal. select with a default case is a non-blocking send:
	// if a signal is already waiting, this one is dropped (one is enough to wake the
	// relay), and the HTTP handler never waits on the relay.
	select {
	case r.wake <- struct{}{}:
	default:
	}
}

// Run publishes until ctx is cancelled.
func (r *Relay) Run(ctx context.Context) {
	prune := time.NewTicker(time.Hour)
	defer prune.Stop()
	poll := time.NewTicker(r.Poll)
	defer poll.Stop()

	// The loop: publish what is waiting, then sleep until something wakes it (a check-in,
	// the poll ticker, the hourly prune, or shutdown via ctx)
	for {
		published, err := r.store.PublishPending(ctx, r.Batch, r.publisher.Publish)
		wait := time.Duration(0)
		switch {
		case ctx.Err() != nil:
			return
		case err != nil:
			// Broker or database down: the event stays waiting and the order is kept
			r.logger.Warn("outbox event not published, will retry", "error", err)
			wait = r.RetryAfter
		case published == r.Batch:
			continue // more are waiting
		}
		if published > 0 {
			r.logger.Debug("outbox events published", "count", published)
		}

		if wait > 0 {
			select {
			case <-ctx.Done():
				return
			case <-time.After(wait):
			}
			continue
		}

		select {
		case <-ctx.Done():
			return
		case <-r.wake:
		case <-poll.C:
		case <-prune.C:
			if n, err := r.store.PrunePublished(ctx, time.Now().Add(-r.KeepPublished)); err != nil {
				r.logger.Warn("pruning the outbox", "error", err)
			} else if n > 0 {
				r.logger.Info("outbox pruned", "deleted", n)
			}
		}
	}
}

// Flush publishes what is waiting once, without looping (for shutdown).
func (r *Relay) Flush(ctx context.Context) {
	if _, err := r.store.PublishPending(ctx, r.Batch, r.publisher.Publish); err != nil {
		r.logger.Warn("outbox not flushed, will be published at the next start", "error", err)
	}
}
