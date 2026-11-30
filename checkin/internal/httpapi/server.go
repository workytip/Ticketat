// Package httpapi is the service's HTTP interface. JSON shapes follow the API's
// conventions (docs/api/conventions.md): camelCase, {"data": ...} on success and
// {"message": ...} on errors.
package httpapi

import (
	"encoding/json"
	"errors"
	"log/slog"
	"net/http"
	"time"

	"github.com/workytip/Ticketat/checkin/internal/badge"
)

// maxBody is far more than any QR payload (about 110 characters).
const maxBody = 4 << 10

// New returns the HTTP handler with every route and the middleware around it.
func New(verifier *badge.Verifier, logger *slog.Logger) http.Handler {
	mux := http.NewServeMux()
	mux.HandleFunc("GET /health", health)
	mux.HandleFunc("POST /v1/badges/verify", verify(verifier))

	return recoverPanics(logRequests(mux, logger), logger)
}

func health(w http.ResponseWriter, _ *http.Request) {
	writeJSON(w, http.StatusOK, map[string]string{"status": "ok"})
}

// verify checks a scanned QR code offline: 200 with the badge, or 422 when it is not a
// valid badge. Check-in itself (who may enter, only once) comes with the event stream.
func verify(verifier *badge.Verifier) http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		var body struct {
			QR string `json:"qr"`
		}
		if err := json.NewDecoder(http.MaxBytesReader(w, r.Body, maxBody)).Decode(&body); err != nil || body.QR == "" {
			writeJSON(w, http.StatusUnprocessableEntity, errorBody{Message: "Send the scanned QR code as \"qr\".", Errors: map[string][]string{"qr": {"The qr field is required."}}})
			return
		}

		found, err := verifier.Verify(body.QR)
		if errors.Is(err, badge.ErrInvalid) {
			// Same message as the API, so scanners show one text whichever service answered
			writeJSON(w, http.StatusUnprocessableEntity, errorBody{Message: "This is not a valid badge. It may be damaged or forged."})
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
