package config

import (
	"context"
	"net/http"
	"net/http/httptest"
	"sync/atomic"
	"testing"
)

func TestLoadUsesTheKeyFromTheEnvironment(t *testing.T) {
	t.Setenv("BADGE_PUBLIC_KEY", "key-from-env")
	t.Setenv("HTTP_ADDR", ":9999")

	cfg, err := Load(context.Background(), http.DefaultClient)
	if err != nil || cfg.PublicKey != "key-from-env" || cfg.HTTPAddr != ":9999" {
		t.Fatalf("got %+v, %v", cfg, err)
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
	t.Setenv("BADGE_PUBLIC_KEY", "")
	t.Setenv("BADGE_PUBLIC_KEY_URL", api.URL)

	cfg, err := Load(context.Background(), api.Client())
	if err != nil || cfg.PublicKey != "key-from-api" {
		t.Fatalf("got %+v, %v", cfg, err)
	}
	if calls.Load() != 2 {
		t.Fatalf("want a retry, got %d calls", calls.Load())
	}
}

func TestLoadNeedsAKeySource(t *testing.T) {
	t.Setenv("BADGE_PUBLIC_KEY", "")
	t.Setenv("BADGE_PUBLIC_KEY_URL", "")

	if _, err := Load(context.Background(), http.DefaultClient); err == nil {
		t.Fatal("want an error")
	}
}
