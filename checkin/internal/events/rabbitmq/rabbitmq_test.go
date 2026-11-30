package rabbitmq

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

	amqp "github.com/rabbitmq/amqp091-go"

	"github.com/workytip/Ticketat/checkin/internal/events"
)

// Runs against a real RabbitMQ (TEST_AMQP_URL; CI starts one): routing, confirms, retries
// through the retry queue and dead letters are broker behaviour, not something to fake.
type fixture struct {
	url, exchange, queue string
	admin                *amqp.Channel
}

func setup(t *testing.T) fixture {
	t.Helper()
	url := os.Getenv("TEST_AMQP_URL")
	if url == "" {
		t.Skip("TEST_AMQP_URL is not set")
	}
	conn, err := dial(url)
	if err != nil {
		t.Fatal(err)
	}
	admin, err := conn.Channel()
	if err != nil {
		t.Fatal(err)
	}
	suffix := time.Now().UnixNano()
	f := fixture{url: url, exchange: fmt.Sprintf("test.events.%d", suffix), queue: fmt.Sprintf("test.checkin.%d", suffix), admin: admin}
	// The queue exists before anything is published, as when the service has run once
	if err := declareQueue(admin, f.exchange, f.queue, []string{"registration.*", "event.*"}, 200*time.Millisecond); err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() {
		for _, q := range []string{f.queue, f.queue + ".retry", f.queue + ".dead"} {
			_, _ = admin.QueueDelete(q, false, false, false)
		}
		_ = admin.ExchangeDelete(f.exchange, false, false)
		_ = conn.Close()
	})

	return f
}

func envelope(id, typ string, version int) events.Envelope {
	return events.Envelope{ID: id, Type: typ, Version: version, Sequence: 1, OccurredAt: time.Date(2026, 12, 28, 15, 42, 10, 123456000, time.UTC), Payload: json.RawMessage(`{"name":"` + id + `"}`)}
}

func (f fixture) publish(t *testing.T, publisher *Publisher, id, typ string, version int) {
	t.Helper()
	if err := publisher.Publish(context.Background(), envelope(id, typ, version)); err != nil {
		t.Fatal(err)
	}
}

// run subscribes until stop returns true or 5 seconds pass.
func (f fixture) run(t *testing.T, handle events.Handler, stop func() bool) *Subscriber {
	t.Helper()
	s := New(Options{URL: f.url, Exchange: f.exchange, Queue: f.queue, Bindings: []string{"registration.*", "event.*"}, RetryAfter: 200 * time.Millisecond, MaxDeliveries: 3}, slog.New(slog.NewTextHandler(io.Discard, nil)))
	ctx, cancel := context.WithTimeout(context.Background(), 5*time.Second)
	defer cancel()
	go func() {
		for ctx.Err() == nil && !stop() {
			time.Sleep(10 * time.Millisecond)
		}
		cancel()
	}()
	if err := s.Subscribe(ctx, handle); err != nil {
		t.Fatal(err)
	}

	return s
}

// drain takes every message waiting in a queue.
func (f fixture) drain(t *testing.T, queue string) []amqp.Delivery {
	t.Helper()
	var got []amqp.Delivery
	for {
		d, ok, err := f.admin.Get(queue, true)
		if err != nil {
			t.Fatal(err)
		}
		if !ok {
			return got
		}
		got = append(got, d)
	}
}

type recorder struct {
	mu   sync.Mutex
	seen []events.Envelope
}

func (r *recorder) add(e events.Envelope) {
	r.mu.Lock()
	defer r.mu.Unlock()
	r.seen = append(r.seen, e)
}
func (r *recorder) count() int { r.mu.Lock(); defer r.mu.Unlock(); return len(r.seen) }

func TestPublishedEventsArriveInOrderRoutedByTypeAndAcknowledged(t *testing.T) {
	f := setup(t)
	publisher := NewPublisher(f.url, f.exchange)
	defer publisher.Close()
	f.publish(t, publisher, "first", "registration.changed", 1)
	f.publish(t, publisher, "second", "event.changed", 1)
	f.publish(t, publisher, "not for us", "attendee.checked_in", 1) // no binding: unrouted

	var r recorder
	s := f.run(t, func(_ context.Context, e events.Envelope) error { r.add(e); return nil }, func() bool { return r.count() == 2 })

	if r.count() != 2 || r.seen[0].ID != "first" || r.seen[1].ID != "second" || !r.seen[0].OccurredAt.Equal(envelope("", "", 1).OccurredAt) || string(r.seen[0].Payload) != `{"name":"first"}` {
		t.Fatalf("seen %+v", r.seen)
	}
	if lag, err := s.Lag(context.Background()); err != nil || lag != 0 {
		t.Fatalf("lag %d %v", lag, err)
	}
}

func TestEventsNoQueueIsBoundForAreKeptInUnrouted(t *testing.T) {
	f := setup(t)
	f.drain(t, Unrouted)
	publisher := NewPublisher(f.url, f.exchange)
	defer publisher.Close()

	f.publish(t, publisher, "nobody listens", "attendee.checked_in", 1)

	kept := f.drain(t, Unrouted)
	if len(kept) != 1 || kept[0].RoutingKey != "attendee.checked_in" || kept[0].MessageId != "nobody listens" {
		t.Fatalf("unrouted %+v", kept)
	}
}

func TestAFailedEventIsRetriedThenDeadLettered(t *testing.T) {
	f := setup(t)
	publisher := NewPublisher(f.url, f.exchange)
	defer publisher.Close()
	f.publish(t, publisher, "flaky", "registration.changed", 1)

	var attempts int
	var mu sync.Mutex
	var dead []amqp.Delivery
	f.run(t, func(context.Context, events.Envelope) error {
		mu.Lock()
		defer mu.Unlock()
		attempts++
		return errors.New("database is down")
	}, func() bool {
		dead = append(dead, f.drain(t, f.queue+".dead")...)
		return len(dead) > 0
	})

	if attempts != 3 || len(dead) != 1 || dead[0].Headers["x-reason"] != "failed 3 times: database is down" || dead[0].Headers["x-original-queue"] != f.queue {
		t.Fatalf("attempts=%d dead=%v", attempts, dead)
	}
}

func TestARetriedEventThatSucceedsIsNotDeadLettered(t *testing.T) {
	f := setup(t)
	publisher := NewPublisher(f.url, f.exchange)
	defer publisher.Close()
	f.publish(t, publisher, "lucky", "registration.changed", 1)

	var attempts int
	var mu sync.Mutex
	f.run(t, func(context.Context, events.Envelope) error {
		mu.Lock()
		defer mu.Unlock()
		attempts++
		if attempts == 1 {
			return errors.New("deadlock")
		}
		return nil
	}, func() bool { mu.Lock(); defer mu.Unlock(); return attempts == 2 })

	if attempts != 2 || len(f.drain(t, f.queue+".dead")) != 0 {
		t.Fatalf("attempts=%d", attempts)
	}
}

func TestPermanentFailuresAreDeadLetteredAtOnce(t *testing.T) {
	f := setup(t)
	publisher := NewPublisher(f.url, f.exchange)
	defer publisher.Close()
	f.publish(t, publisher, "from the future", "registration.changed", 2)
	f.publish(t, publisher, "fine", "registration.changed", 1)

	var r recorder
	f.run(t, func(_ context.Context, e events.Envelope) error {
		if e.Version != 1 {
			return fmt.Errorf("version %d: %w", e.Version, events.ErrPermanent)
		}
		r.add(e)
		return nil
	}, func() bool { return r.count() == 1 })

	dead := f.drain(t, f.queue+".dead")
	if r.count() != 1 || len(dead) != 1 || dead[0].Headers["x-reason"] != "version 2: permanent failure" {
		t.Fatalf("seen=%d dead=%v", r.count(), dead)
	}
}

func TestPublishFailsWhenRabbitMQIsUnreachable(t *testing.T) {
	publisher := NewPublisher("amqp://guest:guest@127.0.0.1:1/", "test")
	if err := publisher.Publish(context.Background(), envelope("x", "t", 1)); err == nil {
		t.Fatal("want an error")
	}
}
