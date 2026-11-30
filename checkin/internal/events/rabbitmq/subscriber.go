package rabbitmq

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"log/slog"
	"sync"
	"time"

	amqp "github.com/rabbitmq/amqp091-go"

	"github.com/workytip/Ticketat/checkin/internal/events"
)

// Options configure the subscriber. Zero values get sensible defaults.
type Options struct {
	URL           string
	Exchange      string        // the API's exchange, "ticketat.events"
	Queue         string        // this service's queue, "checkin" (shared by all its instances)
	Bindings      []string      // event types to receive, "registration.*", "event.*"
	RetryAfter    time.Duration // how long a failed event waits before it is delivered again, 30s
	MaxDeliveries int           // attempts before dead-lettering, 5
	Prefetch      int           // unacknowledged messages in hand at most, 50 (without a limit RabbitMQ pushes the whole queue into memory)
}

// Subscriber consumes one queue, with the same guarantees as the Redis adapter.
//
// The life of one message:
//
//  1. RabbitMQ delivers it and marks it "unacknowledged": it stays in the queue, reserved
//     for us, until we answer.
//  2. The handler runs (projection.Handle stores the registration or event), then we
//     answer:
//     - Ack (success): RabbitMQ deletes it.
//     - Nack without requeue (failed, try later): RabbitMQ dead-letters it to
//     {queue}.retry, and it comes back after RetryAfter (see declareQueue).
//     - Copy to {queue}.dead, then Ack (give up): after MaxDeliveries attempts, or at
//     once for events.ErrPermanent (unknown version, unreadable).
//  3. If the process dies before answering, RabbitMQ sees the closed connection and
//     delivers the message again. So a message is processed at least once; the
//     projection ignores repeats by sequence.
//
// Why not "nack with requeue"? It puts the message straight back at the head of the
// queue: while the database is down it would be retried thousands of times a second.
// The retry queue adds a pause between attempts.
//
// Several instances of this service consume the same queue: RabbitMQ shares the messages
// out between them, like a Redis consumer group.
type Subscriber struct {
	opts   Options
	logger *slog.Logger

	mu      sync.Mutex
	inspect *amqp.Connection // for Lag
}

func New(opts Options, logger *slog.Logger) *Subscriber {
	if opts.RetryAfter == 0 {
		opts.RetryAfter = 30 * time.Second
	}
	if opts.MaxDeliveries == 0 {
		opts.MaxDeliveries = 5
	}
	if opts.Prefetch == 0 {
		opts.Prefetch = 50
	}

	return &Subscriber{opts: opts, logger: logger}
}

var _ events.Subscriber = (*Subscriber)(nil)

// Subscribe delivers events to handle until ctx is cancelled, reconnecting when the
// broker restarts or the network drops (unacknowledged messages are redelivered).
func (s *Subscriber) Subscribe(ctx context.Context, handle events.Handler) error {
	defer s.closeInspect()
	for ctx.Err() == nil {
		err := s.consume(ctx, handle)
		if ctx.Err() != nil {
			return nil
		}
		s.logger.Warn("RabbitMQ consumer disconnected, reconnecting", "queue", s.opts.Queue, "error", err)
		select {
		case <-ctx.Done():
		case <-time.After(time.Second):
		}
	}

	return nil
}

func (s *Subscriber) consume(ctx context.Context, handle events.Handler) error {
	conn, err := dial(s.opts.URL)
	if err != nil {
		return err
	}
	defer conn.Close()
	// Receives an error when the connection drops (broker restart, network): then we
	// return, and Subscribe reconnects
	closed := conn.NotifyClose(make(chan *amqp.Error, 1))

	ch, err := conn.Channel()
	if err != nil {
		return err
	}
	if err := declareQueue(ch, s.opts.Exchange, s.opts.Queue, s.opts.Bindings, s.opts.RetryAfter); err != nil {
		return err
	}
	// Qos(prefetch count, prefetch size in bytes (0 = no limit), global)
	if err := ch.Qos(s.opts.Prefetch, 0, false); err != nil {
		return err
	}
	// Consume(queue, consumer tag ("" = let RabbitMQ choose), autoAck = false: we
	// acknowledge ourselves, exclusive, noLocal, noWait, args). Deliveries arrive on a Go
	// channel, one at a time, in queue order.
	deliveries, err := ch.ConsumeWithContext(ctx, s.opts.Queue, "", false, false, false, false, nil)
	if err != nil {
		return err
	}
	// A second channel, in confirm mode, to publish dead letters safely
	dead, err := conn.Channel()
	if err == nil {
		err = dead.Confirm(false)
	}
	if err != nil {
		return err
	}

	for {
		select {
		case <-ctx.Done():
			return nil
		case err := <-closed:
			return err
		case d, ok := <-deliveries:
			if !ok {
				return errors.New("delivery channel closed")
			}
			s.process(ctx, d, handle, dead)
		}
	}
}

// process runs the handler on one delivery and answers RabbitMQ: ack, retry later, or
// give up.
func (s *Subscriber) process(ctx context.Context, d amqp.Delivery, handle events.Handler, dead *amqp.Channel) {
	var envelope events.Envelope
	if err := json.Unmarshal(d.Body, &envelope); err != nil || envelope.Type == "" || envelope.Version == 0 {
		s.deadLetter(ctx, d, dead, "not an envelope")
		return
	}

	err := handle(ctx, envelope)
	switch {
	case err == nil:
		_ = d.Ack(false)
	case errors.Is(err, events.ErrPermanent):
		s.deadLetter(ctx, d, dead, err.Error())
	default:
		attempt := s.failedAttempts(d) + 1
		if attempt >= s.opts.MaxDeliveries {
			s.deadLetter(ctx, d, dead, fmt.Sprintf("failed %d times: %v", attempt, err))
			return
		}
		s.logger.Warn("event failed, will retry", "queue", s.opts.Queue, "type", envelope.Type, "attempt", attempt, "error", err)
		// To {queue}.retry (the queue's dead letter route), back here after RetryAfter
		_ = d.Nack(false, false)
	}
}

// failedAttempts is how many times this message was rejected from this queue before.
//
// Every time RabbitMQ dead-letters a message it updates the "x-death" header: a list with
// one entry per (queue, reason), each with a count. After two failures it looks like:
//
//	[{queue: "checkin", reason: "rejected", count: 2}, {queue: "checkin.retry", reason: "expired", count: 2}]
//
// Only our queue's entries are failures; the "expired" ones are the waits in the retry
// queue.
func (s *Subscriber) failedAttempts(d amqp.Delivery) int {
	deaths, _ := d.Headers["x-death"].([]any)
	total := 0
	for _, death := range deaths {
		table, ok := death.(amqp.Table)
		if !ok || table["queue"] != s.opts.Queue {
			continue
		}
		if count, ok := table["count"].(int64); ok {
			total += int(count)
		}
	}

	return total
}

// deadLetter gives up on a message: copies it to {queue}.dead with the reason, then
// acknowledges the original so it leaves the queue. The copy is confirmed by the broker
// before the ack; acknowledging first could lose the message if the copy failed.
func (s *Subscriber) deadLetter(ctx context.Context, d amqp.Delivery, dead *amqp.Channel, reason string) {
	if len(reason) > 1000 {
		reason = reason[:1000]
	}
	ctx, cancel := context.WithTimeout(ctx, 5*time.Second)
	defer cancel()
	// The default exchange ("") delivers to the queue named by the routing key
	confirm, err := dead.PublishWithDeferredConfirmWithContext(ctx, "", s.opts.Queue+".dead", false, false, amqp.Publishing{
		ContentType:  "application/json",
		DeliveryMode: amqp.Persistent,
		Headers:      amqp.Table{"x-reason": reason, "x-original-queue": s.opts.Queue, "x-original-routing-key": d.RoutingKey},
		Body:         d.Body,
	})
	if err == nil {
		var acked bool
		acked, err = confirm.WaitContext(ctx)
		if err == nil && !acked {
			err = errors.New("RabbitMQ refused the dead letter")
		}
	}
	if err != nil {
		// Not stored as a dead letter: leave it to come back through the retry queue
		s.logger.Error("dead-lettering failed", "queue", s.opts.Queue, "error", err)
		_ = d.Nack(false, false)
		return
	}
	// Acknowledged only once the dead letter is safely stored
	_ = d.Ack(false)
	s.logger.Error("event dead-lettered", "queue", s.opts.Queue, "reason", reason)
}

// Lag is how many events wait for this service: in its queue, and waiting to be retried.
// GET /ready reports it, like the Redis consumer group's lag.
func (s *Subscriber) Lag(ctx context.Context) (int64, error) {
	s.mu.Lock()
	defer s.mu.Unlock()
	if s.inspect == nil || s.inspect.IsClosed() {
		conn, err := dial(s.opts.URL)
		if err != nil {
			return 0, err
		}
		s.inspect = conn
	}
	// A passive declaration of a missing queue closes the channel: one channel per call
	ch, err := s.inspect.Channel()
	if err != nil {
		return 0, err
	}
	defer ch.Close()

	var lag int64
	for _, name := range []string{s.opts.Queue, s.opts.Queue + ".retry"} {
		q, err := ch.QueueDeclarePassive(name, true, false, false, false, nil)
		if err != nil {
			return 0, fmt.Errorf("queue %s: %w", name, err)
		}
		lag += int64(q.Messages)
	}

	return lag, nil
}

func (s *Subscriber) closeInspect() {
	s.mu.Lock()
	defer s.mu.Unlock()
	if s.inspect != nil {
		_ = s.inspect.Close()
		s.inspect = nil
	}
}
