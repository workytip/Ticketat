// Command checkin is Ticketat's check-in service (ADR 0006): it verifies badges and gate
// passes without the Laravel API, keeps its own copy of who may enter (fed by the API's
// events), records check-ins, and publishes them back to the API.
package main

import (
	"context"
	"errors"
	"fmt"
	"log/slog"
	"net"
	"net/http"
	"os"
	"os/signal"
	"sync"
	"syscall"
	"time"

	"github.com/redis/go-redis/v9"

	"github.com/workytip/Ticketat/checkin/internal/badge"
	"github.com/workytip/Ticketat/checkin/internal/config"
	"github.com/workytip/Ticketat/checkin/internal/events"
	"github.com/workytip/Ticketat/checkin/internal/events/rabbitmq"
	"github.com/workytip/Ticketat/checkin/internal/events/redisstream"
	"github.com/workytip/Ticketat/checkin/internal/gatepass"
	"github.com/workytip/Ticketat/checkin/internal/httpapi"
	"github.com/workytip/Ticketat/checkin/internal/outbox"
	"github.com/workytip/Ticketat/checkin/internal/projection"
	"github.com/workytip/Ticketat/checkin/internal/store"
)

func main() {
	// "checkin healthcheck": used by Docker, since the image has no shell or curl
	if len(os.Args) > 1 && os.Args[1] == "healthcheck" {
		os.Exit(healthcheck())
	}

	if err := run(); err != nil {
		slog.Error("stopped", "error", err)
		os.Exit(1)
	}
}

// run builds everything, starts three things that run at the same time (goroutines), and
// shuts them down cleanly. It returns instead of calling os.Exit so the deferred Close
// calls run.
//
// The order of shutdown matters: stop taking requests, let the ones in progress finish,
// then stop the relay and publish what is left. A check-in answered "201" during shutdown
// is therefore never lost.
func run() error {
	// ctx is cancelled when the process gets Ctrl+C or SIGTERM (what `docker stop` and
	// deploys send). Everything that takes ctx stops when that happens.
	ctx, stop := signal.NotifyContext(context.Background(), os.Interrupt, syscall.SIGTERM)
	defer stop()

	cfg, err := config.Load(ctx, &http.Client{Timeout: 5 * time.Second})
	if err != nil {
		return err
	}
	// JSON logs on stdout: Docker collects them, and a log tool can filter by field
	logger := slog.New(slog.NewJSONHandler(os.Stdout, &slog.HandlerOptions{Level: cfg.LogLevel}))
	slog.SetDefault(logger)

	badges, err := badge.NewVerifier(cfg.BadgeKey)
	if err != nil {
		return err
	}
	passes, err := gatepass.NewVerifier(cfg.GatePassKey)
	if err != nil {
		return err
	}

	db, err := store.Open(ctx, cfg.DatabaseURL)
	if err != nil {
		return err
	}
	defer db.Close()

	// The broker adapters: the only lines that know which broker runs (ADR 0006, 0008)
	brokers, err := connectBroker(cfg, logger)
	if err != nil {
		return err
	}
	defer brokers.close()
	subscriber, publisher := brokers.subscriber, brokers.publisher
	projector := projection.New(db, logger)
	relay := outbox.New(db, publisher, logger)

	server := &http.Server{
		Addr: cfg.HTTPAddr,
		Handler: httpapi.New(httpapi.Deps{
			Badges:         badges,
			GatePasses:     passes,
			Store:          db,
			CheckedIn:      relay.Notify,
			AllowedOrigins: cfg.AllowedOrigins,
			Ready: map[string]func(context.Context) error{
				"database": db.Ping,
				"events":   brokers.ping,
			},
			Lag:    subscriber.Lag,
			Logger: logger,
		}),
		// Timeouts: a slow or malicious client cannot hold a connection open forever
		// (Go's default is no timeout at all)
		ReadHeaderTimeout: 5 * time.Second,
		ReadTimeout:       10 * time.Second,
		WriteTimeout:      10 * time.Second,
		IdleTimeout:       60 * time.Second,
	}

	// wg waits for the three goroutines to end. errs lets any of them report a fatal error
	// (buffered so a goroutine can send even when nobody is reading yet).
	var wg sync.WaitGroup
	errs := make(chan error, 2)
	// The relay has its own context, not ctx: it must keep running while the HTTP server
	// finishes its last requests, and stop only after
	relayCtx, stopRelay := context.WithCancel(context.Background())
	defer stopRelay()

	wg.Go(func() {
		logger.Info("consuming events", "broker", cfg.Broker, "from", cfg.Stream, "as", cfg.Group, "consumer", cfg.Consumer)
		if err := subscriber.Subscribe(ctx, projector.Handle); err != nil {
			errs <- fmt.Errorf("event consumer: %w", err)
		}
	})
	wg.Go(func() {
		logger.Info("publishing check-ins", "broker", cfg.Broker, "to", cfg.PublishStream)
		relay.Run(relayCtx)
	})
	wg.Go(func() {
		logger.Info("listening", "addr", cfg.HTTPAddr)
		if err := server.ListenAndServe(); err != nil && !errors.Is(err, http.ErrServerClosed) {
			errs <- err
		}
	})

	// Wait for whichever comes first: a fatal error from a goroutine, or a stop signal
	select {
	case err = <-errs:
		stop()
	case <-ctx.Done():
	}

	// Let scans in progress finish; the consumer stops at the next read (unacknowledged
	// events are delivered again, so nothing is lost). The relay stops last.
	logger.Info("shutting down")
	shutdownCtx, cancel := context.WithTimeout(context.Background(), 10*time.Second)
	defer cancel()
	// Shutdown stops accepting connections and waits (up to 10 s) for active requests
	_ = server.Shutdown(shutdownCtx)
	stopRelay()
	wg.Wait()
	// The last check-ins answered during shutdown go out now (anything left is published
	// at the next start, never lost)
	relay.Flush(shutdownCtx)

	return err
}

// broker is the chosen adapters, behind the events ports.
type broker struct {
	subscriber interface {
		events.Subscriber
		Lag(context.Context) (int64, error)
	}
	publisher events.Publisher
	ping      func(context.Context) error
	close     func()
}

func connectBroker(cfg config.Config, logger *slog.Logger) (broker, error) {
	if cfg.Broker == "rabbitmq" {
		subscriber := rabbitmq.New(rabbitmq.Options{
			URL: cfg.AMQPURL, Exchange: cfg.Stream, Queue: cfg.Group,
			Bindings: []string{"registration.*", "event.*"},
		}, logger)
		publisher := rabbitmq.NewPublisher(cfg.AMQPURL, cfg.PublishStream)
		return broker{
			subscriber: subscriber,
			publisher:  publisher,
			ping:       func(ctx context.Context) error { _, err := subscriber.Lag(ctx); return err },
			close:      publisher.Close,
		}, nil
	}

	options, err := redis.ParseURL(cfg.RedisURL)
	if err != nil {
		return broker{}, fmt.Errorf("REDIS_URL: %w", err)
	}
	rdb := redis.NewClient(options)
	return broker{
		subscriber: redisstream.New(rdb, redisstream.Options{Stream: cfg.Stream, Group: cfg.Group, Consumer: cfg.Consumer}, logger),
		publisher:  redisstream.NewPublisher(rdb, cfg.PublishStream, 100_000),
		ping:       func(ctx context.Context) error { return rdb.Ping(ctx).Err() },
		close:      func() { _ = rdb.Close() },
	}, nil
}

func healthcheck() int {
	addr := os.Getenv("HTTP_ADDR")
	if addr == "" {
		addr = ":8090"
	}
	// Only the port matters: HTTP_ADDR may be ":8090" or "0.0.0.0:8090"
	_, port, err := net.SplitHostPort(addr)
	if err != nil {
		return 1
	}
	client := http.Client{Timeout: 2 * time.Second}
	res, err := client.Get(fmt.Sprintf("http://127.0.0.1:%s/health", port))
	if err != nil || res.StatusCode != http.StatusOK {
		return 1
	}

	return 0
}
