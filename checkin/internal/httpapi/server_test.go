package httpapi

import (
	"encoding/json"
	"io"
	"log/slog"
	"net/http"
	"net/http/httptest"
	"os"
	"strings"
	"testing"

	"github.com/workytip/Ticketat/checkin/internal/badge"
)

func newServer(t *testing.T) (http.Handler, string) {
	t.Helper()
	data, err := os.ReadFile("../../../contracts/badges-v1.json")
	if err != nil {
		t.Fatal(err)
	}
	var c struct {
		PublicKey string `json:"publicKey"`
		Cases     []struct {
			Payload string `json:"payload"`
		} `json:"cases"`
	}
	if err := json.Unmarshal(data, &c); err != nil {
		t.Fatal(err)
	}
	verifier, err := badge.NewVerifier(c.PublicKey)
	if err != nil {
		t.Fatal(err)
	}

	return New(verifier, slog.New(slog.NewTextHandler(io.Discard, nil))), c.Cases[0].Payload
}

func post(handler http.Handler, path, body string) *httptest.ResponseRecorder {
	rec := httptest.NewRecorder()
	handler.ServeHTTP(rec, httptest.NewRequest(http.MethodPost, path, strings.NewReader(body)))

	return rec
}

func TestVerifyAcceptsAValidBadge(t *testing.T) {
	server, valid := newServer(t)

	rec := post(server, "/v1/badges/verify", `{"qr":"`+valid+`"}`)

	if rec.Code != http.StatusOK || rec.Body.String() != "{\"data\":{\"eventId\":42,\"reference\":\"TK-7Q2M9XKA\"}}\n" {
		t.Fatalf("got %d %s", rec.Code, rec.Body)
	}
}

func TestVerifyRefusesForgedBadgesWithTheAPIsMessage(t *testing.T) {
	server, valid := newServer(t)
	forged := strings.Replace(valid, ".42.", ".43.", 1)

	rec := post(server, "/v1/badges/verify", `{"qr":"`+forged+`"}`)

	if rec.Code != http.StatusUnprocessableEntity || !strings.Contains(rec.Body.String(), "not a valid badge") {
		t.Fatalf("got %d %s", rec.Code, rec.Body)
	}
}

func TestVerifyNeedsAQRCode(t *testing.T) {
	server, _ := newServer(t)

	for _, body := range []string{``, `{}`, `not json`, `{"qr":""}`} {
		rec := post(server, "/v1/badges/verify", body)
		if rec.Code != http.StatusUnprocessableEntity || !strings.Contains(rec.Body.String(), `"qr"`) {
			t.Errorf("body %q: got %d %s", body, rec.Code, rec.Body)
		}
	}
}

func TestHealthAndUnknownRoutes(t *testing.T) {
	server, _ := newServer(t)

	rec := httptest.NewRecorder()
	server.ServeHTTP(rec, httptest.NewRequest(http.MethodGet, "/health", nil))
	if rec.Code != http.StatusOK {
		t.Fatalf("health: %d", rec.Code)
	}

	rec = httptest.NewRecorder()
	server.ServeHTTP(rec, httptest.NewRequest(http.MethodGet, "/v1/badges/verify", nil))
	if rec.Code != http.StatusMethodNotAllowed {
		t.Fatalf("GET verify: want 405, got %d", rec.Code)
	}
}
