package httpapi

import (
	"context"
	"encoding/json"
	"errors"
	"io"
	"log/slog"
	"net/http"
	"net/http/httptest"
	"os"
	"strings"
	"testing"
	"time"

	"github.com/workytip/Ticketat/checkin/internal/badge"
	"github.com/workytip/Ticketat/checkin/internal/store"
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

	return New(Deps{Verifier: verifier, Admissions: admissions, Now: func() time.Time { return checkInTime }, Logger: slog.New(slog.NewTextHandler(io.Discard, nil))}), c.Cases[0].Payload
}

// The contract's first badge is TK-7Q2M9XKA for event 42
var checkInTime = time.Date(2026, 12, 28, 14, 0, 0, 0, time.UTC)

var event42 = store.Event{EventID: 42, Status: "published", CheckInOpensAt: checkInTime.Add(-time.Hour), CheckInClosesAt: checkInTime.Add(5 * time.Hour)}

// fakeAdmissions is the service's copy of registrations, in memory
type fakeAdmissions map[string]store.Admission

var admissions = fakeAdmissions{}

func (f fakeAdmissions) FindAdmission(_ context.Context, reference string) (store.Admission, store.Event, error) {
	a, ok := f[reference]
	if !ok {
		return store.Admission{}, store.Event{}, store.ErrNotFound
	}

	return a, event42, nil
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

func TestCheckLetsAConfirmedGuestIn(t *testing.T) {
	server, valid := newServer(t)
	seat := "VIP · A1"
	admissions["TK-7Q2M9XKA"] = store.Admission{Reference: "TK-7Q2M9XKA", EventID: 42, Status: "confirmed", Name: "Ahmed Ali", TicketType: "Graduate", Seat: &seat}

	rec := post(server, "/v1/admissions/check", `{"qr":"`+valid+`"}`)

	if rec.Code != http.StatusOK || !strings.Contains(rec.Body.String(), `"mayEnter":true`) || !strings.Contains(rec.Body.String(), `"seat":"VIP · A1"`) {
		t.Fatalf("got %d %s", rec.Code, rec.Body)
	}
}

func TestCheckRefusesACancelledRegistrationWithTheAPIsWording(t *testing.T) {
	server, valid := newServer(t)
	admissions["TK-7Q2M9XKA"] = store.Admission{Reference: "TK-7Q2M9XKA", EventID: 42, Status: "cancelled", Name: "Ahmed Ali"}

	rec := post(server, "/v1/admissions/check", `{"qr":"`+valid+`"}`)

	if rec.Code != http.StatusUnprocessableEntity || !strings.Contains(rec.Body.String(), "This registration is cancelled and cannot enter.") || !strings.Contains(rec.Body.String(), `"code":"not_confirmed"`) {
		t.Fatalf("got %d %s", rec.Code, rec.Body)
	}
}

func TestCheckSaysWhenItHasNotHeardOfARealBadge(t *testing.T) {
	server, valid := newServer(t)
	delete(admissions, "TK-7Q2M9XKA")

	rec := post(server, "/v1/admissions/check", `{"qr":"`+valid+`"}`)

	if rec.Code != http.StatusNotFound || !strings.Contains(rec.Body.String(), "not known to the check-in service yet") {
		t.Fatalf("got %d %s", rec.Code, rec.Body)
	}
}

func TestCheckRefusesForgedBadgesBeforeLookingAnythingUp(t *testing.T) {
	server, valid := newServer(t)

	rec := post(server, "/v1/admissions/check", `{"qr":"`+strings.Replace(valid, ".42.", ".43.", 1)+`"}`)

	if rec.Code != http.StatusUnprocessableEntity || !strings.Contains(rec.Body.String(), "not a valid badge") {
		t.Fatalf("got %d %s", rec.Code, rec.Body)
	}
}

func TestReadyReportsDependencies(t *testing.T) {
	verifier, _ := badge.NewVerifier("2s5AtCeyvNACoJbg1k/zXkm17VapCqCV9qHonRoDH2w=")
	logger := slog.New(slog.NewTextHandler(io.Discard, nil))
	get := func(h http.Handler) *httptest.ResponseRecorder {
		rec := httptest.NewRecorder()
		h.ServeHTTP(rec, httptest.NewRequest(http.MethodGet, "/ready", nil))
		return rec
	}

	up := New(Deps{Verifier: verifier, Logger: logger, Ready: map[string]func(context.Context) error{"database": func(context.Context) error { return nil }}, Lag: func(context.Context) (int64, error) { return 3, nil }})
	if rec := get(up); rec.Code != http.StatusOK || !strings.Contains(rec.Body.String(), `"lag":3`) {
		t.Fatalf("up: %d %s", rec.Code, rec.Body)
	}

	down := New(Deps{Verifier: verifier, Logger: logger, Ready: map[string]func(context.Context) error{"database": func(context.Context) error { return errors.New("connection refused") }}})
	if rec := get(down); rec.Code != http.StatusServiceUnavailable || !strings.Contains(rec.Body.String(), "connection refused") {
		t.Fatalf("down: %d %s", rec.Code, rec.Body)
	}
}
