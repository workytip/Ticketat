package redisstream

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"log/slog"
	"os"
	"sync"
	"testing"
	"time"

	"github.com/redis/go-redis/v9"

	"github.com/workytip/Ticketat/checkin/internal/events"
)

// Runs against a real Redis (TEST_REDIS_URL; CI starts one): acknowledgements,
// redelivery and dead letters are Redis behaviour, not something to fake.
func setup(t *testing.T) (*redis.Client, Options) {
	t.Helper()
	url := os.Getenv("TEST_REDIS_URL")
	if url == "" {
		t.Skip("TEST_REDIS_URL is not set")
	}
	opts, err := redis.ParseURL(url)
	if err != nil {
		t.Fatal(err)
	}
	client := redis.NewClient(opts)
	stream := fmt.Sprintf("test.events.%d", time.Now().UnixNano())
	t.Cleanup(func() {
		client.Del(context.Background(), stream, stream+".dead")
		client.Close()
	})

	return client, Options{Stream: stream, Group: "checkin", Consumer: "test", ClaimIdle: 300 * time.Millisecond, Block: 100 * time.Millisecond, MaxDeliveries: 3}
}

func publish(t *testing.T, client *redis.Client, stream string, sequence int64, payload string) {
	t.Helper()
	envelope, _ := json.Marshal(map[string]any{"id": fmt.Sprintf("id-%d", sequence), "type": "test", "version": 1, "sequence": sequence, "occurredAt": "2026-11-30T10:00:00+00:00", "payload": json.RawMessage(payload)})
	if err := client.XAdd(context.Background(), &redis.XAddArgs{Stream: stream, Values: map[string]any{"type": "test", "envelope": string(envelope)}}).Err(); err != nil {
		t.Fatal(err)
	}
}

// run subscribes until stop returns true or 5 seconds pass.
func run(t *testing.T, client *redis.Client, opts Options, handle events.Handler, stop func() bool) {
	t.Helper()
	ctx, cancel := context.WithTimeout(context.Background(), 5*time.Second)
	defer cancel()
	go func() {
		for ctx.Err() == nil && !stop() {
			time.Sleep(20 * time.Millisecond)
		}
		cancel()
	}()
	if err := New(client, opts, slog.New(slog.NewTextHandler(io.Discard, nil))).Subscribe(ctx, handle); err != nil {
		t.Fatal(err)
	}
}

type recorder struct {
	mu   sync.Mutex
	seen []int64
}

func (r *recorder) add(seq int64) { r.mu.Lock(); r.seen = append(r.seen, seq); r.mu.Unlock() }
func (r *recorder) count() int    { r.mu.Lock(); defer r.mu.Unlock(); return len(r.seen) }

func pending(t *testing.T, client *redis.Client, opts Options) int64 {
	p, err := client.XPending(context.Background(), opts.Stream, opts.Group).Result()
	if err != nil {
		t.Fatal(err)
	}
	return p.Count
}

func deadLetters(client *redis.Client, opts Options) []redis.XMessage {
	m, _ := client.XRange(context.Background(), opts.Stream+".dead", "-", "+").Result()
	return m
}

func TestEventsPublishedBeforeTheServiceStartedAreDeliveredInOrder(t *testing.T) {
	client, opts := setup(t)
	for seq := int64(1); seq <= 3; seq++ {
		publish(t, client, opts.Stream, seq, `{}`)
	}
	var got recorder

	run(t, client, opts, func(_ context.Context, e events.Envelope) error { got.add(e.Sequence); return nil }, func() bool { return got.count() == 3 })

	if fmt.Sprint(got.seen) != "[1 2 3]" || pending(t, client, opts) != 0 {
		t.Fatalf("seen %v, pending %d", got.seen, pending(t, client, opts))
	}
}

func TestAFailedEventIsRetriedAndThenAcknowledged(t *testing.T) {
	client, opts := setup(t)
	publish(t, client, opts.Stream, 1, `{}`)
	var attempts recorder

	run(t, client, opts, func(_ context.Context, e events.Envelope) error {
		attempts.add(e.Sequence)
		if attempts.count() == 1 {
			return errors.New("database restarting")
		}
		return nil
	}, func() bool { return attempts.count() == 2 })

	if attempts.count() != 2 || pending(t, client, opts) != 0 || len(deadLetters(client, opts)) != 0 {
		t.Fatalf("attempts %d, pending %d", attempts.count(), pending(t, client, opts))
	}
}

func TestBadEventsGoToTheDeadLettersWithoutBlockingTheOthers(t *testing.T) {
	client, opts := setup(t)
	publish(t, client, opts.Stream, 1, `{"kind":"permanent"}`) // e.g. unsupported version
	publish(t, client, opts.Stream, 2, `{"kind":"always fails"}`)
	publish(t, client, opts.Stream, 3, `{"kind":"fine"}`)
	_ = client.XAdd(context.Background(), &redis.XAddArgs{Stream: opts.Stream, Values: map[string]any{"envelope": "not json"}}).Err()
	var fine recorder

	run(t, client, opts, func(_ context.Context, e events.Envelope) error {
		switch string(e.Payload) {
		case `{"kind":"permanent"}`:
			return fmt.Errorf("%w: version 9 is not supported", events.ErrPermanent)
		case `{"kind":"always fails"}`:
			return errors.New("still failing")
		}
		fine.add(e.Sequence)
		return nil
	}, func() bool { return len(deadLetters(client, opts)) == 3 })

	dead := deadLetters(client, opts)
	if fine.count() != 1 || len(dead) != 3 || pending(t, client, opts) != 0 {
		t.Fatalf("fine %d, dead %d, pending %d", fine.count(), len(dead), pending(t, client, opts))
	}
	reasons := []string{}
	for _, m := range dead {
		reasons = append(reasons, m.Values["reason"].(string))
	}
	t.Logf("dead-letter reasons: %q", reasons)
}
