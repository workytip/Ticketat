// Package config reads the service settings from environment variables (12-factor).
package config

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"log/slog"
	"net/http"
	"os"
	"time"
)

// Config is everything the service needs to start.
type Config struct {
	HTTPAddr    string
	PublicKey   string
	LogLevel    slog.Level
	DatabaseURL string // this service's own PostgreSQL
	RedisURL    string // where the API publishes integration events
	Stream      string // the API's event stream
	Group       string // this service's consumer group (shared by all its instances)
	Consumer    string // this instance's name in the group
}

// Load reads the environment. The badge public key comes from BADGE_PUBLIC_KEY, or is
// fetched once from the API (BADGE_PUBLIC_KEY_URL) at start-up; after that, badges are
// verified without the API.
func Load(ctx context.Context, client *http.Client) (Config, error) {
	host, _ := os.Hostname()
	cfg := Config{
		HTTPAddr:    env("HTTP_ADDR", ":8090"),
		PublicKey:   os.Getenv("BADGE_PUBLIC_KEY"),
		DatabaseURL: os.Getenv("DATABASE_URL"),
		RedisURL:    os.Getenv("REDIS_URL"),
		Stream:      env("EVENTS_STREAM", "ticketat.events"),
		Group:       env("EVENTS_GROUP", "checkin"),
		Consumer:    env("EVENTS_CONSUMER", host),
	}
	if cfg.DatabaseURL == "" || cfg.RedisURL == "" {
		return Config{}, errors.New("set DATABASE_URL (this service's PostgreSQL) and REDIS_URL (the API's event stream)")
	}

	if err := cfg.LogLevel.UnmarshalText([]byte(env("LOG_LEVEL", "info"))); err != nil {
		return Config{}, fmt.Errorf("LOG_LEVEL: %w", err)
	}

	if cfg.PublicKey == "" {
		url := os.Getenv("BADGE_PUBLIC_KEY_URL")
		if url == "" {
			return Config{}, errors.New("set BADGE_PUBLIC_KEY, or BADGE_PUBLIC_KEY_URL (the API's /api/v1/badges/public-key)")
		}
		key, err := fetchPublicKey(ctx, client, url)
		if err != nil {
			return Config{}, err
		}
		cfg.PublicKey = key
	}

	return cfg, nil
}

// fetchPublicKey asks the API for its public key, retrying while the API starts
// (containers start in any order): 1s, 2s, 4s... for about a minute.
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
