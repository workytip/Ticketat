// Package httpapi is the service's HTTP interface. JSON shapes follow the API's
// conventions (docs/api/conventions.md): camelCase, {"data": ...} on success and
// {"message": ...} on errors.
package httpapi

import (
	"context"
	"encoding/json"
	"errors"
	"log/slog"
	"net/http"
	"time"

	"github.com/workytip/Ticketat/checkin/internal/admission"
	"github.com/workytip/Ticketat/checkin/internal/badge"
	"github.com/workytip/Ticketat/checkin/internal/store"
)

// maxBody is far more than any QR payload (about 110 characters).
const maxBody = 4 << 10

// Admissions is the service's copy of registrations (the PostgreSQL store, or a fake).
type Admissions interface {
	FindAdmission(ctx context.Context, reference string) (store.Admission, store.Event, error)
}

// Deps are what the routes need.
type Deps struct {
	Verifier   *badge.Verifier
	Admissions Admissions
	// Ready checks dependencies for GET /ready (database, broker); nil checks are skipped
	Ready  map[string]func(context.Context) error
	Lag    func(context.Context) (int64, error)
	Now    func() time.Time
	Logger *slog.Logger
}

// New returns the HTTP handler with every route and the middleware around it.
func New(deps Deps) http.Handler {
	if deps.Now == nil {
		deps.Now = time.Now
	}
	mux := http.NewServeMux()
	mux.HandleFunc("GET /health", health)
	mux.HandleFunc("GET /ready", ready(deps))
	mux.HandleFunc("POST /v1/badges/verify", verify(deps.Verifier))
	mux.HandleFunc("POST /v1/admissions/check", check(deps))

	return recoverPanics(logRequests(mux, deps.Logger), deps.Logger)
}

// health: the process is alive (restart it if not).
func health(w http.ResponseWriter, _ *http.Request) {
	writeJSON(w, http.StatusOK, map[string]string{"status": "ok"})
}

// ready: the service can do its job (send it traffic if so). 503 when a dependency is
// down. "lag" is how many published events it has not read yet.
func ready(deps Deps) http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		ctx, cancel := context.WithTimeout(r.Context(), 2*time.Second)
		defer cancel()

		checks := map[string]string{}
		status := http.StatusOK
		for name, check := range deps.Ready {
			if err := check(ctx); err != nil {
				checks[name] = err.Error()
				status = http.StatusServiceUnavailable
			} else {
				checks[name] = "ok"
			}
		}
		body := map[string]any{"status": map[bool]string{true: "ready", false: "not ready"}[status == http.StatusOK], "checks": checks}
		if deps.Lag != nil {
			if lag, err := deps.Lag(ctx); err == nil {
				body["lag"] = lag
			}
		}
		writeJSON(w, status, body)
	}
}

// check answers "may this badge holder enter now?" from the service's own copy of
// registrations, without the API. It does not record anything (check-in comes next).
func check(deps Deps) http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		qr, ok := readQR(w, r)
		if !ok {
			return
		}
		found, err := deps.Verifier.Verify(qr)
		if errors.Is(err, badge.ErrInvalid) {
			writeJSON(w, http.StatusUnprocessableEntity, errorBody{Message: invalidBadge})
			return
		}

		a, e, err := deps.Admissions.FindAdmission(r.Context(), found.Reference)
		if errors.Is(err, store.ErrNotFound) {
			// A real badge this service has not heard of: the event stream is behind,
			// or it started without a snapshot (php artisan outbox:snapshot)
			writeJSON(w, http.StatusNotFound, errorBody{Message: "This registration is not known to the check-in service yet."})
			return
		}
		if err != nil {
			deps.Logger.Error("finding admission", "error", err)
			writeJSON(w, http.StatusServiceUnavailable, errorBody{Message: "Check-in is temporarily unavailable. Try again."})
			return
		}

		person := map[string]any{
			"reference": a.Reference, "eventId": a.EventID, "name": a.Name, "company": a.Company,
			"ticketType": a.TicketType, "seat": a.Seat, "guestOf": a.GuestOf, "status": a.Status,
		}
		if refusal := admission.Decide(a, e, found.EventID, deps.Now()); refusal != nil {
			writeJSON(w, http.StatusUnprocessableEntity, map[string]any{"message": refusal.Message, "code": refusal.Code, "data": person})
			return
		}
		person["mayEnter"] = true
		writeJSON(w, http.StatusOK, map[string]any{"data": person})
	}
}

const invalidBadge = "This is not a valid badge. It may be damaged or forged."

func readQR(w http.ResponseWriter, r *http.Request) (string, bool) {
	var body struct {
		QR string `json:"qr"`
	}
	if err := json.NewDecoder(http.MaxBytesReader(w, r.Body, maxBody)).Decode(&body); err != nil || body.QR == "" {
		writeJSON(w, http.StatusUnprocessableEntity, errorBody{Message: "Send the scanned QR code as \"qr\".", Errors: map[string][]string{"qr": {"The qr field is required."}}})
		return "", false
	}

	return body.QR, true
}

// verify checks a scanned QR code offline: 200 with the badge, or 422 when it is not a
// valid badge. It says nothing about whether the holder may enter (see check).
func verify(verifier *badge.Verifier) http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		qr, ok := readQR(w, r)
		if !ok {
			return
		}
		found, err := verifier.Verify(qr)
		if errors.Is(err, badge.ErrInvalid) {
			// Same message as the API, so scanners show one text whichever service answered
			writeJSON(w, http.StatusUnprocessableEntity, errorBody{Message: invalidBadge})
			return
		}

		writeJSON(w, http.StatusOK, map[string]any{"data": map[string]any{"reference": found.Reference, "eventId": found.EventID}})
	}
}

type errorBody struct {
	Message string              `json:"message"`
	Errors  map[string][]string `json:"errors,omitempty"`
}

func writeJSON(w http.ResponseWriter, status int, body any) {
	w.Header().Set("Content-Type", "application/json")
	w.WriteHeader(status)
	_ = json.NewEncoder(w).Encode(body)
}

// statusRecorder remembers the status code for the request log.
type statusRecorder struct {
	http.ResponseWriter
	status int
}

func (r *statusRecorder) WriteHeader(status int) {
	r.status = status
	r.ResponseWriter.WriteHeader(status)
}

func logRequests(next http.Handler, logger *slog.Logger) http.Handler {
	return http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		started := time.Now()
		recorder := &statusRecorder{ResponseWriter: w, status: http.StatusOK}
		next.ServeHTTP(recorder, r)
		// Payloads are never logged: a QR code is a ticket
		logger.Info("request", "method", r.Method, "path", r.URL.Path, "status", recorder.status, "durationMs", float64(time.Since(started).Microseconds())/1000)
	})
}

func recoverPanics(next http.Handler, logger *slog.Logger) http.Handler {
	return http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		defer func() {
			if err := recover(); err != nil {
				logger.Error("panic", "error", err, "path", r.URL.Path)
				writeJSON(w, http.StatusInternalServerError, errorBody{Message: "Something went wrong."})
			}
		}()
		next.ServeHTTP(w, r)
	})
}
