package config

import (
	"context"
	"net/http"
	"net/http/httptest"
	"strings"
	"sync/atomic"
	"testing"
)

// withStores sets the two required connections.
func withStores(t *testing.T) {
	t.Setenv("DATABASE_URL", "postgres://localhost/checkin")
	t.Setenv("REDIS_URL", "redis://localhost:6379/0")
	t.Setenv("GATE_PASS_PUBLIC_KEY", "pass-key-from-env")
}

func TestLoadUsesTheKeyFromTheEnvironment(t *testing.T) {
	withStores(t)
	t.Setenv("BADGE_PUBLIC_KEY", "key-from-env")
	t.Setenv("HTTP_ADDR", ":9999")

	t.Setenv("ALLOWED_ORIGINS", " http://localhost:5173/ , https://ticketat.example ")

	cfg, err := Load(context.Background(), http.DefaultClient)
	if err != nil || cfg.BadgeKey != "key-from-env" || cfg.GatePassKey != "pass-key-from-env" || cfg.HTTPAddr != ":9999" || cfg.Stream != "ticketat.events" || cfg.Group != "checkin" || cfg.PublishStream != "ticketat.checkin.events" {
		t.Fatalf("got %+v, %v", cfg, err)
	}
	if len(cfg.AllowedOrigins) != 2 || cfg.AllowedOrigins[0] != "http://localhost:5173" || cfg.AllowedOrigins[1] != "https://ticketat.example" {
		t.Fatalf("origins %q", cfg.AllowedOrigins)
	}
}

func TestLoadFetchesTheKeyFromTheAPIWhenItIsReady(t *testing.T) {
	var calls atomic.Int32
	api := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		// The API is still starting on the first call
		if calls.Add(1) == 1 {
			w.WriteHeader(http.StatusServiceUnavailable)
			return
		}
		_, _ = w.Write([]byte(`{"data":{"algorithm":"Ed25519","publicKey":"key-from-api","format":"TK1..."}}`))
	}))
	defer api.Close()
	withStores(t)
	t.Setenv("BADGE_PUBLIC_KEY", "")
	t.Setenv("BADGE_PUBLIC_KEY_URL", api.URL)

	cfg, err := Load(context.Background(), api.Client())
	if err != nil || cfg.BadgeKey != "key-from-api" {
		t.Fatalf("got %+v, %v", cfg, err)
	}
	if calls.Load() != 2 {
		t.Fatalf("want a retry, got %d calls", calls.Load())
	}
}

func TestLoadNeedsASourceForEachKey(t *testing.T) {
	withStores(t)
	t.Setenv("BADGE_PUBLIC_KEY", "")
	t.Setenv("BADGE_PUBLIC_KEY_URL", "")

	if _, err := Load(context.Background(), http.DefaultClient); err == nil {
		t.Fatal("want an error without a badge key")
	}

	t.Setenv("BADGE_PUBLIC_KEY", "key")
	t.Setenv("GATE_PASS_PUBLIC_KEY", "")
	t.Setenv("GATE_PASS_PUBLIC_KEY_URL", "")
	if _, err := Load(context.Background(), http.DefaultClient); err == nil || !strings.Contains(err.Error(), "GATE_PASS_PUBLIC_KEY") {
		t.Fatalf("want an error naming the gate pass key, got %v", err)
	}
}

func TestLoadNeedsItsDatabaseAndTheEventStream(t *testing.T) {
	t.Setenv("BADGE_PUBLIC_KEY", "key")
	t.Setenv("DATABASE_URL", "")
	t.Setenv("REDIS_URL", "redis://localhost:6379/0")

	if _, err := Load(context.Background(), http.DefaultClient); err == nil {
		t.Fatal("want an error")
	}
}

func TestLoadChoosesTheBroker(t *testing.T) {
	withStores(t)
	t.Setenv("BADGE_PUBLIC_KEY", "key")

	cfg, err := Load(context.Background(), http.DefaultClient)
	if err != nil || cfg.Broker != "redis" {
		t.Fatalf("default: %+v %v", cfg, err)
	}

	t.Setenv("BROKER", "rabbitmq")
	t.Setenv("REDIS_URL", "")
	if _, err := Load(context.Background(), http.DefaultClient); err == nil || !strings.Contains(err.Error(), "AMQP_URL") {
		t.Fatalf("rabbitmq without AMQP_URL: %v", err)
	}
	t.Setenv("AMQP_URL", "amqps://user:secret@rabbit.example/vhost")
	if cfg, err := Load(context.Background(), http.DefaultClient); err != nil || cfg.AMQPURL != "amqps://user:secret@rabbit.example/vhost" {
		t.Fatalf("rabbitmq: %+v %v", cfg, err)
	}

	t.Setenv("BROKER", "kafka")
	if _, err := Load(context.Background(), http.DefaultClient); err == nil {
		t.Fatal("want an error for an unknown broker")
	}
}
