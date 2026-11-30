package outbox

import (
	"context"
	"errors"
	"io"
	"log/slog"
	"sync"
	"testing"
	"time"

	"github.com/workytip/Ticketat/checkin/internal/events"
)

// fakeOutbox holds waiting events; PublishPending behaves like the store's (stops at the
// first failure, keeps it waiting).
type fakeOutbox struct {
	mu      sync.Mutex
	waiting []events.Envelope
}

func (f *fakeOutbox) add(sequence int64) {
	f.mu.Lock()
	defer f.mu.Unlock()
	f.waiting = append(f.waiting, events.Envelope{Sequence: sequence})
}

func (f *fakeOutbox) PublishPending(ctx context.Context, limit int, publish func(context.Context, events.Envelope) error) (int, error) {
	f.mu.Lock()
	defer f.mu.Unlock()
	n := 0
	for len(f.waiting) > 0 && n < limit {
		if err := publish(ctx, f.waiting[0]); err != nil {
			return n, err
		}
		f.waiting = f.waiting[1:]
		n++
	}
	return n, nil
}

func (f *fakeOutbox) PrunePublished(context.Context, time.Time) (int64, error) { return 0, nil }

type fakeBroker struct {
	mu        sync.Mutex
	sent      []int64
	failsLeft int
}

func (b *fakeBroker) Publish(_ context.Context, e events.Envelope) error {
	b.mu.Lock()
	defer b.mu.Unlock()
	if b.failsLeft > 0 {
		b.failsLeft--
		return errors.New("broker down")
	}
	b.sent = append(b.sent, e.Sequence)
	return nil
}

func (b *fakeBroker) count() int {
	b.mu.Lock()
	defer b.mu.Unlock()
	return len(b.sent)
}

func waitFor(t *testing.T, what string, cond func() bool) time.Duration {
	t.Helper()
	started := time.Now()
	for !cond() {
		if time.Since(started) > 3*time.Second {
			t.Fatalf("timed out waiting for %s", what)
		}
		time.Sleep(time.Millisecond)
	}
	return time.Since(started)
}

func TestNotifyPublishesAtOnceInsteadOfAtTheNextPoll(t *testing.T) {
	store, broker := &fakeOutbox{}, &fakeBroker{}
	relay := New(store, broker, slog.New(slog.NewTextHandler(io.Discard, nil)))
	relay.Poll = time.Hour
	ctx, cancel := context.WithCancel(context.Background())
	defer cancel()
	go relay.Run(ctx)
	time.Sleep(20 * time.Millisecond) // first round done, now waiting

	store.add(1)
	relay.Notify()
	relay.Notify() // never blocks, even when nobody is listening yet

	if took := waitFor(t, "the event", func() bool { return broker.count() == 1 }); took > 500*time.Millisecond {
		t.Fatalf("took %v", took)
	}
}

func TestKeepsTheOrderThroughABrokerOutage(t *testing.T) {
	store, broker := &fakeOutbox{}, &fakeBroker{failsLeft: 2}
	for sequence := int64(1); sequence <= 250; sequence++ {
		store.add(sequence)
	}
	relay := New(store, broker, slog.New(slog.NewTextHandler(io.Discard, nil)))
	relay.RetryAfter = 10 * time.Millisecond
	ctx, cancel := context.WithCancel(context.Background())
	defer cancel()
	go relay.Run(ctx)

	waitFor(t, "every event", func() bool { return broker.count() == 250 })
	broker.mu.Lock()
	defer broker.mu.Unlock()
	for i, sequence := range broker.sent {
		if sequence != int64(i+1) {
			t.Fatalf("out of order at %d: %v", i, broker.sent[:i+1])
		}
	}
}
