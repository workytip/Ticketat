// Package config reads the service settings from environment variables (12-factor).
//
// "12-factor" is a set of rules for services that run in containers; one of them is to keep
// configuration in the environment, not in files baked into the image. The same image
// then runs locally, in CI and in production, with different variables (docker-compose
// sets them in its environment: section). Missing required variables fail at start-up,
// with a message saying what to set, rather than later at the first request.
package config

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"log/slog"
	"net/http"
	"os"
	"strings"
	"time"
)

// Config is everything the service needs to start.
type Config struct {
	HTTPAddr       string
	BadgeKey       string // verifies badges (the API's badge public key)
	GatePassKey    string // verifies gate passes (the API's gate pass public key)
	AllowedOrigins []string
	LogLevel       slog.Level
	DatabaseURL    string // this service's own PostgreSQL
	Broker         string // "redis" (default) or "rabbitmq", the same as the API's INTEGRATION_BUS
	RedisURL       string // where the API publishes integration events (Redis)
	AMQPURL        string // where the API publishes integration events (RabbitMQ)
	Stream         string // the API's event stream (RabbitMQ: its exchange)
	Group          string // this service's consumer group, shared by all its instances (RabbitMQ: its queue)
	Consumer       string // this instance's name in the group
	PublishStream  string // where this service publishes its own events, check-ins (RabbitMQ: its exchange)
}

// Load reads the environment. Each public key comes from its variable (BADGE_PUBLIC_KEY,
// GATE_PASS_PUBLIC_KEY), or is fetched once from the API (..._URL) at start-up; after
// that, badges and passes are verified without the API.
func Load(ctx context.Context, client *http.Client) (Config, error) {
	host, _ := os.Hostname()
	cfg := Config{
		HTTPAddr:    env("HTTP_ADDR", ":8090"),
		DatabaseURL: os.Getenv("DATABASE_URL"),
		Broker:      env("BROKER", "redis"),
		RedisURL:    os.Getenv("REDIS_URL"),
		AMQPURL:     os.Getenv("AMQP_URL"),
		Stream:      env("EVENTS_STREAM", "ticketat.events"),
		Group:       env("EVENTS_GROUP", "checkin"),
		Consumer:    env("EVENTS_CONSUMER", host),
		// Its own stream: the API's consumer group reads it, this service's group never does
		PublishStream: env("PUBLISH_STREAM", "ticketat.checkin.events"),
	}
	for _, origin := range strings.Split(os.Getenv("ALLOWED_ORIGINS"), ",") {
		if origin = strings.TrimSpace(origin); origin != "" {
			cfg.AllowedOrigins = append(cfg.AllowedOrigins, strings.TrimRight(origin, "/"))
		}
	}
	if cfg.DatabaseURL == "" {
		return Config{}, errors.New("set DATABASE_URL (this service's PostgreSQL)")
	}
	switch {
	case cfg.Broker == "redis" && cfg.RedisURL == "":
		return Config{}, errors.New("set REDIS_URL (the API's event stream), or BROKER=rabbitmq and AMQP_URL")
	case cfg.Broker == "rabbitmq" && cfg.AMQPURL == "":
		return Config{}, errors.New("BROKER=rabbitmq needs AMQP_URL (amqp://user:password@host:5672/vhost)")
	case cfg.Broker != "redis" && cfg.Broker != "rabbitmq":
		return Config{}, fmt.Errorf("BROKER must be redis or rabbitmq, not %q", cfg.Broker)
	}

	if err := cfg.LogLevel.UnmarshalText([]byte(env("LOG_LEVEL", "info"))); err != nil {
		return Config{}, fmt.Errorf("LOG_LEVEL: %w", err)
	}

	var err error
	if cfg.BadgeKey, err = publicKey(ctx, client, "BADGE_PUBLIC_KEY", "/api/v1/badges/public-key"); err != nil {
		return Config{}, err
	}
	if cfg.GatePassKey, err = publicKey(ctx, client, "GATE_PASS_PUBLIC_KEY", "/api/v1/gate-passes/public-key"); err != nil {
		return Config{}, err
	}

	return cfg, nil
}

// publicKey reads NAME, or fetches it from NAME_URL (the API's endpoint at path).
func publicKey(ctx context.Context, client *http.Client, name, path string) (string, error) {
	if key := os.Getenv(name); key != "" {
		return key, nil
	}
	url := os.Getenv(name + "_URL")
	if url == "" {
		return "", fmt.Errorf("set %s, or %s_URL (the API's %s)", name, name, path)
	}

	return fetchPublicKey(ctx, client, url)
}

// fetchPublicKey asks the API for its public key, retrying while the API starts
// (containers start in any order): 1s, 2s, 4s... for about a minute.
//
// Exponential backoff: each wait doubles, so a quick restart is caught quickly while a
// long outage is not hammered with requests.
func fetchPublicKey(ctx context.Context, client *http.Client, url string) (string, error) {
	var lastErr error
	for attempt, wait := 1, time.Second; attempt <= 7; attempt, wait = attempt+1, wait*2 {
		key, err := getPublicKey(ctx, client, url)
		if err == nil {
			return key, nil
		}
		lastErr = err
		slog.Warn("public key not available yet", "url", url, "attempt", attempt, "error", err)

		select {
		case <-ctx.Done():
			return "", ctx.Err()
		case <-time.After(wait):
		}
	}

	return "", fmt.Errorf("fetching the badge public key from %s: %w", url, lastErr)
}

func getPublicKey(ctx context.Context, client *http.Client, url string) (string, error) {
	req, err := http.NewRequestWithContext(ctx, http.MethodGet, url, nil)
	if err != nil {
		return "", err
	}
	req.Header.Set("Accept", "application/json")

	res, err := client.Do(req)
	if err != nil {
		return "", err
	}
	defer res.Body.Close()
	if res.StatusCode != http.StatusOK {
		return "", fmt.Errorf("status %d", res.StatusCode)
	}

	var body struct {
		Data struct {
			Algorithm string `json:"algorithm"`
			PublicKey string `json:"publicKey"`
		} `json:"data"`
	}
	if err := json.NewDecoder(res.Body).Decode(&body); err != nil {
		return "", err
	}
	if body.Data.Algorithm != "Ed25519" || body.Data.PublicKey == "" {
		return "", fmt.Errorf("unexpected key %q", body.Data.Algorithm)
	}

	return body.Data.PublicKey, nil
}

func env(name, fallback string) string {
	if value := os.Getenv(name); value != "" {
		return value
	}

	return fallback
}
