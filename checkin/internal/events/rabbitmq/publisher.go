package rabbitmq

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"sync"
	"time"

	amqp "github.com/rabbitmq/amqp091-go"

	"github.com/workytip/Ticketat/checkin/internal/events"
)

// Publisher sends this service's events (attendee.checked_in) to a topic exchange, the
// routing key being the event type. The outbox relay (internal/outbox) calls Publish for
// each waiting event and marks it published only when Publish returns nil.
//
// Publisher confirms, the key to not losing events: by default a publish just writes to
// the socket, so a message can be lost if the broker crashes right then while the relay
// believes it was sent. With confirm mode on the channel (ch.Confirm), the broker answers
// every message with ack (stored safely: persistent message, durable queue) or nack.
// Publish waits for that answer, like XADD returning an id on Redis.
type Publisher struct {
	url      string
	exchange string
	timeout  time.Duration

	// One connection and channel, kept between events (opening them per event is slow).
	// The mutex: a channel must not be used by two goroutines at once.
	mu   sync.Mutex
	conn *amqp.Connection
	ch   *amqp.Channel
}

var _ events.Publisher = (*Publisher)(nil)

// NewPublisher connects on the first Publish, and again after an error.
func NewPublisher(url, exchange string) *Publisher {
	return &Publisher{url: url, exchange: exchange, timeout: 5 * time.Second}
}

// Publish sends one event, persistent, and waits for RabbitMQ's confirm.
func (p *Publisher) Publish(ctx context.Context, e events.Envelope) error {
	p.mu.Lock()
	defer p.mu.Unlock()

	body, err := json.Marshal(e)
	if err != nil {
		return err
	}
	if err := p.publish(ctx, e, body); err != nil {
		// Broken connection, broker down, or no confirm in time: reconnect next time
		p.closeLocked()
		return fmt.Errorf("publishing %s to %s: %w", e.ID, p.exchange, err)
	}

	return nil
}

func (p *Publisher) publish(ctx context.Context, e events.Envelope, body []byte) error {
	if p.ch == nil || p.ch.IsClosed() {
		if err := p.connectLocked(); err != nil {
			return err
		}
	}
	ctx, cancel := context.WithTimeout(ctx, p.timeout)
	defer cancel()

	// Publish(exchange, routing key, mandatory, immediate, message), returning a handle to
	// wait for this message's confirm
	confirm, err := p.ch.PublishWithDeferredConfirmWithContext(ctx, p.exchange, e.Type, false, false, amqp.Publishing{
		ContentType: "application/json",
		// Written to disk: survives a broker restart (the default is memory only)
		DeliveryMode: amqp.Persistent,
		MessageId:    e.ID,
		Type:         e.Type,
		Body:         body,
	})
	if err != nil {
		return err
	}
	// Blocks until the broker answered ack or nack, or the timeout
	acked, err := confirm.WaitContext(ctx)
	if err != nil {
		return err
	}
	if !acked {
		return errors.New("RabbitMQ refused the message")
	}

	return nil
}

// connectLocked opens the connection and channel, declares the exchange (so publishing
// works even if no consumer ever ran) and turns confirm mode on. p.mu must be held.
func (p *Publisher) connectLocked() error {
	p.closeLocked()
	conn, err := dial(p.url)
	if err != nil {
		return err
	}
	ch, err := conn.Channel()
	if err == nil {
		err = declareExchange(ch, p.exchange)
	}
	if err == nil {
		err = ch.Confirm(false)
	}
	if err != nil {
		_ = conn.Close()
		return err
	}
	p.conn, p.ch = conn, ch

	return nil
}

func (p *Publisher) closeLocked() {
	if p.conn != nil {
		_ = p.conn.Close()
	}
	p.conn, p.ch = nil, nil
}

// Close ends the connection (at shutdown).
func (p *Publisher) Close() {
	p.mu.Lock()
	defer p.mu.Unlock()
	p.closeLocked()
}
