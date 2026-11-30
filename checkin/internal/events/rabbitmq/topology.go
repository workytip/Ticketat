// Package rabbitmq is the RabbitMQ adapter for events.Subscriber and events.Publisher
// (ADR 0008), next to redisstream. main.go picks one of the two with BROKER; the rest of
// the service (projection, outbox relay, HTTP) does not know which broker runs.
//
// How RabbitMQ moves a message, like a post office:
//
//   - A producer never writes to a queue. It hands the message to an exchange (the
//     sorting desk) with a routing key (the address); here the key is the event type,
//     "registration.changed".
//   - A queue is a mailbox that keeps messages until a consumer takes them. This service
//     has the queue "checkin"; the API has "api".
//   - A binding is a rule "copy messages whose key matches this pattern into this queue".
//     A topic exchange matches by dot-separated words: "registration.*" matches
//     "registration.changed".
//
// The producer does not know who listens: a new consumer is just a new queue bound to the
// same exchange. One message matching several bindings is copied to each queue (fan-out).
//
// Both services declare the same topology at start-up (declaring is idempotent: "create
// it if missing"), so the order in which they start does not matter. PHP has the same in
// api/app/Services/Integration/RabbitMq/Topology.php; the arguments must match exactly, or
// RabbitMQ refuses the second declaration with PRECONDITION_FAILED.
//
//	producer ──▶ exchange (topic, routing key = event type) ──binding──▶ {queue} ──▶ consumer
//	                │ no queue bound for that key                           │ failed (nack)
//	                ▼                                                       ▼
//	            ticketat.unrouted (nothing is silently dropped)       {queue}.retry ──TTL──▶ back to {queue}
//	                                                                  {queue}.dead (with the reason)
package rabbitmq

import (
	"fmt"
	"time"

	amqp "github.com/rabbitmq/amqp091-go"
)

// Unrouted keeps messages published while no queue is bound for their type. By default
// RabbitMQ drops such a message without any error; the exchanges name this one as their
// "alternate-exchange" so nothing is lost before a consumer has declared its queue.
const Unrouted = "ticketat.unrouted"

// dial opens one connection (one TCP connection, slow to open, so kept). Work happens on
// channels: light "virtual connections" inside it (conn.Channel()).
//
// The URL is amqp://user:password@host:5672/vhost, or amqps:// for TLS (CloudAMQP). A vhost
// is a separate space inside one RabbitMQ, like a database inside a database server.
func dial(url string) (*amqp.Connection, error) {
	// Heartbeat: both sides send a small frame every 30 s; when the other side goes quiet
	// the connection is known to be dead, instead of waiting forever on a dead socket
	conn, err := amqp.DialConfig(url, amqp.Config{Heartbeat: 30 * time.Second, Locale: "en_US", Properties: amqp.Table{"connection_name": "ticketat-checkin"}})
	if err != nil {
		return nil, fmt.Errorf("connecting to RabbitMQ: %w", err)
	}

	return conn, nil
}

// quorum returns queue arguments for a quorum queue: the queue type RabbitMQ recommends
// for data that must not be lost. Quorum queues are copied to several nodes of a cluster
// and agree on every change (the Raft algorithm); with one node they behave like a normal
// durable queue.
func quorum(extra amqp.Table) amqp.Table {
	args := amqp.Table{"x-queue-type": "quorum"}
	for k, v := range extra {
		args[k] = v
	}

	return args
}

// declareExchange declares a producer's topic exchange and its alternate exchange.
// Everything is durable: it survives a broker restart.
func declareExchange(ch *amqp.Channel, exchange string) error {
	// ExchangeDeclare(name, kind, durable, autoDelete, internal, noWait, args).
	// "fanout" ignores the routing key and copies to every bound queue: one queue here.
	if err := ch.ExchangeDeclare(Unrouted, "fanout", true, false, false, false, nil); err != nil {
		return err
	}
	// QueueDeclare(name, durable, autoDelete, exclusive, noWait, args)
	if _, err := ch.QueueDeclare(Unrouted, true, false, false, false, quorum(nil)); err != nil {
		return err
	}
	if err := ch.QueueBind(Unrouted, "", Unrouted, false, nil); err != nil {
		return err
	}

	return ch.ExchangeDeclare(exchange, "topic", true, false, false, false, amqp.Table{"alternate-exchange": Unrouted})
}

// declareQueue declares a consumer's queue with its retry and dead letter queues, bound
// to the exchange for these routing keys.
//
// Retrying later without writing a timer, with two RabbitMQ features:
//
//   - A dead letter exchange (DLX): when a consumer rejects a message, or it expires,
//     RabbitMQ re-publishes it to the DLX instead of deleting it. The DLX "" is the
//     default exchange, which delivers to the queue named by the routing key, so
//     "x-dead-letter-routing-key: checkin.retry" means "move it to checkin.retry".
//   - A TTL ("x-message-ttl"): a message older than this expires.
//
// Combined: "checkin" rejects a message → it moves to "checkin.retry", which nobody
// consumes → after the TTL it expires → its DLX moves it back to "checkin", and the
// consumer gets it again. Each time RabbitMQ adds to the "x-death" header, which the
// subscriber reads to count attempts. "checkin.dead" is where the subscriber copies a
// message when it gives up; a person looks at it.
func declareQueue(ch *amqp.Channel, exchange, queue string, bindings []string, retryAfter time.Duration) error {
	if err := declareExchange(ch, exchange); err != nil {
		return err
	}
	declarations := []struct {
		name string
		args amqp.Table
	}{
		// Rejected messages go to {queue}.retry
		{queue, quorum(amqp.Table{"x-dead-letter-exchange": "", "x-dead-letter-routing-key": queue + ".retry"})},
		// Expired messages go back to {queue}. int32: the same AMQP number type PHP sends,
		// so both services' declarations are equivalent
		{queue + ".retry", quorum(amqp.Table{"x-message-ttl": int32(retryAfter.Milliseconds()), "x-dead-letter-exchange": "", "x-dead-letter-routing-key": queue})},
		{queue + ".dead", quorum(nil)},
	}
	for _, d := range declarations {
		if _, err := ch.QueueDeclare(d.name, true, false, false, false, d.args); err != nil {
			return fmt.Errorf("declaring queue %s: %w", d.name, err)
		}
	}
	// The bindings: which event types this queue receives
	for _, key := range bindings {
		if err := ch.QueueBind(queue, key, exchange, false, nil); err != nil {
			return err
		}
	}

	return nil
}
