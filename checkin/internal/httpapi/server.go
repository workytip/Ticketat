// Package httpapi is the service's HTTP interface. JSON shapes follow the API's
// conventions (docs/api/conventions.md): camelCase, {"data": ...} on success and
// {"message": ...} on errors, in the scanner's language.
package httpapi

import (
	"context"
	"encoding/json"
	"errors"
	"log/slog"
	"net/http"
	"slices"
	"strconv"
	"strings"
	"time"
	_ "time/tzdata" // event time zones, without relying on the image having them

	"github.com/workytip/Ticketat/checkin/internal/admission"
	"github.com/workytip/Ticketat/checkin/internal/badge"
	"github.com/workytip/Ticketat/checkin/internal/events"
	"github.com/workytip/Ticketat/checkin/internal/gatepass"
	"github.com/workytip/Ticketat/checkin/internal/store"
)

// maxBody is far more than any request here (a QR payload is about 110 characters).
const maxBody = 4 << 10

// Store is the service's database (PostgreSQL, or a fake in tests).
type Store interface {
	FindAdmission(ctx context.Context, reference string) (store.Admission, store.Event, error)
	FindCheckIn(ctx context.Context, registrationID int64) (store.CheckIn, error)
	RecordCheckIn(ctx context.Context, c store.CheckIn) (store.CheckIn, bool, error)
	Totals(ctx context.Context, eventID int64) (store.Totals, error)
}

// Deps are what the routes need.
type Deps struct {
	Badges     *badge.Verifier
	GatePasses *gatepass.Verifier
	Store      Store
	// CheckedIn is called after a check-in is committed (wakes the outbox relay)
	CheckedIn func()
	// AllowedOrigins may call from a browser (CORS): the web app's origin, or "*"
	AllowedOrigins []string
	// Ready checks dependencies for GET /ready (database, broker)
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
	if deps.CheckedIn == nil {
		deps.CheckedIn = func() {}
	}
	mux := http.NewServeMux()
	mux.HandleFunc("GET /health", health)
	mux.HandleFunc("GET /ready", ready(deps))
	mux.HandleFunc("POST /v1/badges/verify", verify(deps.Badges))
	mux.HandleFunc("POST /v1/admissions/check", withPass(deps, check(deps)))
	mux.HandleFunc("POST /v1/check-ins", withPass(deps, checkIn(deps)))

	// Middleware are functions that wrap a handler with another handler. Read from the
	// inside out: the router, wrapped by CORS, wrapped by the request log, wrapped by
	// panic recovery (outermost, so it catches a panic anywhere inside)
	return recoverPanics(logRequests(cors(mux, deps.AllowedOrigins), deps.Logger), deps.Logger)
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

type passHandler func(w http.ResponseWriter, r *http.Request, pass gatepass.Pass)

// withPass requires a valid gate pass (Authorization: Bearer ...): who scans, for which
// event. 401 otherwise, so the scanner asks the API for a new one.
func withPass(deps Deps, next passHandler) http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		token, ok := strings.CutPrefix(r.Header.Get("Authorization"), "Bearer ")
		pass, err := deps.GatePasses.Verify(strings.TrimSpace(token), deps.Now())
		if !ok || err != nil {
			writeJSON(w, http.StatusUnauthorized, errorBody{Message: t(r, "no_pass")})
			return
		}
		next(w, r, pass)
	}
}

type scanRequest struct {
	QR        string `json:"qr"`
	Reference string `json:"reference"`
	Gate      string `json:"gate"`
}

// readScan reads {"qr"} or {"reference"} (exactly one), and an optional gate.
func readScan(w http.ResponseWriter, r *http.Request, allowReference bool) (scanRequest, bool) {
	var body scanRequest
	if err := json.NewDecoder(http.MaxBytesReader(w, r.Body, maxBody)).Decode(&body); err != nil {
		body = scanRequest{}
	}
	body.QR = strings.TrimSpace(body.QR)
	body.Reference = strings.ToUpper(strings.TrimSpace(body.Reference))
	body.Gate = strings.TrimSpace(body.Gate)
	if !allowReference {
		body.Reference = ""
	}

	errs := map[string][]string{}
	switch {
	case body.QR == "" && body.Reference == "":
		errs["qr"] = []string{t(r, "invalid_body")}
		if allowReference {
			errs["reference"] = []string{t(r, "invalid_body")}
		}
	case body.QR != "" && body.Reference != "":
		errs["qr"] = []string{t(r, "qr_or_reference")}
	}
	for field, max := range map[string]int{"qr": 300, "reference": 20, "gate": 50} {
		value := map[string]string{"qr": body.QR, "reference": body.Reference, "gate": body.Gate}[field]
		if len([]rune(value)) > max {
			errs[field] = append(errs[field], t(r, "too_long", "field", field, "max", strconv.Itoa(max)))
		}
	}
	if len(errs) > 0 {
		writeJSON(w, http.StatusUnprocessableEntity, errorBody{Message: t(r, "invalid_body"), Errors: errs})
		return body, false
	}

	return body, true
}

// found is a registration the gate is looking at.
type found struct {
	admission store.Admission
	event     store.Event
	existing  *store.CheckIn
	method    string
}

// lookUp turns a scan into the registration and its earlier check-in, or answers the
// request itself (invalid badge, unknown reference, store down) and returns false.
func lookUp(deps Deps, w http.ResponseWriter, r *http.Request, pass gatepass.Pass, scan scanRequest) (found, bool) {
	f := found{method: "manual"}
	reference := scan.Reference
	if scan.QR != "" {
		badgeFound, err := deps.Badges.Verify(scan.QR)
		if errors.Is(err, badge.ErrInvalid) {
			writeJSON(w, http.StatusUnprocessableEntity, errorBody{Message: t(r, "invalid_badge"), Code: "invalid_badge"})
			return f, false
		}
		if badgeFound.EventID != pass.EventID {
			writeJSON(w, http.StatusUnprocessableEntity, errorBody{Message: t(r, "other_event"), Code: admission.OtherEvent})
			return f, false
		}
		reference, f.method = badgeFound.Reference, "scan"
	}

	a, e, err := deps.Store.FindAdmission(r.Context(), reference)
	if errors.Is(err, store.ErrNotFound) || (err == nil && scan.QR == "" && a.EventID != pass.EventID) {
		if scan.QR != "" {
			// A real badge this service has not heard of: the event stream is behind, or it
			// started without a snapshot (php artisan outbox:snapshot)
			writeJSON(w, http.StatusNotFound, errorBody{Message: t(r, "unknown_registration")})
		} else {
			// Another event's reference is "not found" too: a typed guess learns nothing
			writeJSON(w, http.StatusNotFound, errorBody{Message: t(r, "unknown_reference")})
		}
		return f, false
	}
	if err != nil {
		unavailable(deps, w, r, "finding admission", err)
		return f, false
	}
	f.admission, f.event = a, e

	existing, err := deps.Store.FindCheckIn(r.Context(), a.RegistrationID)
	switch {
	case err == nil:
		f.existing = &existing
	case !errors.Is(err, store.ErrNotFound):
		unavailable(deps, w, r, "finding check-in", err)
		return f, false
	}

	return f, true
}

// check answers "may this badge holder enter now?" without recording anything.
func check(deps Deps) passHandler {
	return func(w http.ResponseWriter, r *http.Request, pass gatepass.Pass) {
		scan, ok := readScan(w, r, false)
		if !ok {
			return
		}
		f, ok := lookUp(deps, w, r, pass, scan)
		if !ok {
			return
		}

		person := personJSON(f.admission)
		person["status"] = f.admission.Status
		if refusal := admission.Decide(f.admission, f.event, pass.EventID, f.existing, deps.Now()); refusal != nil {
			writeRefusal(w, r, f, refusal, person)
			return
		}
		person["mayEnter"] = true
		writeJSON(w, http.StatusOK, map[string]any{"data": person})
	}
}

// checkIn lets one attendee in, from a scanned QR or a typed reference (when a badge
// cannot be read). 201 with who entered and the totals, 409 when already in, 422 when
// refused. Two gates scanning the same badge at once: one 201, one 409.
func checkIn(deps Deps) passHandler {
	return func(w http.ResponseWriter, r *http.Request, pass gatepass.Pass) {
		scan, ok := readScan(w, r, true)
		if !ok {
			return
		}
		f, ok := lookUp(deps, w, r, pass, scan)
		if !ok {
			return
		}
		now := deps.Now()
		if refusal := admission.Decide(f.admission, f.event, pass.EventID, f.existing, now); refusal != nil {
			writeRefusal(w, r, f, refusal, personJSON(f.admission))
			return
		}

		var gate *string
		if scan.Gate != "" {
			gate = &scan.Gate
		} else if pass.ScannerType == "device" {
			// A device's name is where it stands ("Gate 2 tablet")
			gate = &pass.ScannerName
		}
		recorded, inserted, err := deps.Store.RecordCheckIn(r.Context(), store.CheckIn{
			RegistrationID: f.admission.RegistrationID, Reference: f.admission.Reference,
			EventID: f.admission.EventID, OrganizationID: f.admission.OrganizationID,
			Gate: gate, Method: f.method, CheckedInAt: now.UTC().Truncate(time.Microsecond),
			Scanner: scannerOf(pass),
		})
		if err != nil {
			unavailable(deps, w, r, "recording check-in", err)
			return
		}
		if !inserted {
			// Another gate let this badge in a moment ago
			writeRefusal(w, r, f, &admission.Refusal{Code: admission.Already, CheckIn: &recorded}, nil)
			return
		}
		deps.CheckedIn()

		totals, err := deps.Store.Totals(r.Context(), recorded.EventID)
		if err != nil {
			deps.Logger.Warn("counting check-ins", "error", err) // they are in: answer anyway
		}
		person := personJSON(f.admission)
		person["gate"], person["method"], person["checkedInAt"] = recorded.Gate, recorded.Method, recorded.CheckedInAt.UTC().Format(time.RFC3339)
		writeJSON(w, http.StatusCreated, map[string]any{"data": person, "totals": totals})
	}
}

func scannerOf(pass gatepass.Pass) events.Scanner {
	return events.Scanner{Type: pass.ScannerType, ID: pass.ScannerID, Name: pass.ScannerName}
}

func personJSON(a store.Admission) map[string]any {
	return map[string]any{
		"reference": a.Reference, "eventId": a.EventID, "name": a.Name, "company": a.Company,
		"ticketType": a.TicketType, "seat": a.Seat, "guestOf": a.GuestOf,
	}
}

// writeRefusal: 409 for "already in" (with when and where, to tell a returning guest from
// a copied badge), 422 for everything else.
func writeRefusal(w http.ResponseWriter, r *http.Request, f found, refusal *admission.Refusal, person map[string]any) {
	switch refusal.Code {
	case admission.Already:
		c := refusal.CheckIn
		at := ""
		if c.Gate != nil {
			at = t(r, "at_gate", "gate", *c.Gate)
		}
		writeJSON(w, http.StatusConflict, map[string]any{
			"message": t(r, "already", "time", localTime(c.CheckedInAt, f.event.Timezone), "gate", at),
			"code":    refusal.Code,
			"checkIn": map[string]any{"checkedInAt": c.CheckedInAt.UTC().Format(time.RFC3339), "gate": c.Gate, "name": f.admission.Name},
		})
	case admission.NotConfirmed:
		writeJSON(w, http.StatusUnprocessableEntity, map[string]any{"message": t(r, "not_confirmed", "status", strings.ReplaceAll(refusal.Status, "_", " ")), "code": refusal.Code, "data": person})
	default:
		writeJSON(w, http.StatusUnprocessableEntity, map[string]any{"message": t(r, refusal.Code), "code": refusal.Code, "data": person})
	}
}

// localTime is the time at the venue (the event's time zone), as the API wrote it.
func localTime(at time.Time, timezone string) string {
	if location, err := time.LoadLocation(timezone); err == nil {
		at = at.In(location)
	}

	return at.Format("15:04")
}

func unavailable(deps Deps, w http.ResponseWriter, r *http.Request, doing string, err error) {
	deps.Logger.Error(doing, "error", err)
	writeJSON(w, http.StatusServiceUnavailable, errorBody{Message: t(r, "unavailable")})
}

// verify checks a scanned QR code offline: 200 with the badge, or 422 when it is not a
// valid badge. It says nothing about whether the holder may enter (see check), so it
// needs no gate pass.
func verify(verifier *badge.Verifier) http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		scan, ok := readScan(w, r, false)
		if !ok {
			return
		}
		found, err := verifier.Verify(scan.QR)
		if errors.Is(err, badge.ErrInvalid) {
			writeJSON(w, http.StatusUnprocessableEntity, errorBody{Message: t(r, "invalid_badge"), Code: "invalid_badge"})
			return
		}

		writeJSON(w, http.StatusOK, map[string]any{"data": map[string]any{"reference": found.Reference, "eventId": found.EventID}})
	}
}

type errorBody struct {
	Message string              `json:"message"`
	Code    string              `json:"code,omitempty"`
	Errors  map[string][]string `json:"errors,omitempty"`
}

func writeJSON(w http.ResponseWriter, status int, body any) {
	w.Header().Set("Content-Type", "application/json")
	w.WriteHeader(status)
	_ = json.NewEncoder(w).Encode(body)
}

// cors lets the web app's scanner page call this service from the browser.
//
// The browser blocks a page from reading responses from another origin (localhost:5173 →
// localhost:8090) unless the server allows it with Access-Control-Allow-Origin. For a
// request with an Authorization header it first sends a "preflight" OPTIONS request to
// ask; it is answered here with 204 and the allowed methods and headers. Passes are
// sent as a header, never as cookies, so no credentials mode is needed.
func cors(next http.Handler, allowed []string) http.Handler {
	return http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		origin := r.Header.Get("Origin")
		if origin != "" && (slices.Contains(allowed, "*") || slices.Contains(allowed, origin)) {
			h := w.Header()
			h.Set("Access-Control-Allow-Origin", origin)
			h.Add("Vary", "Origin")
			h.Set("Access-Control-Allow-Methods", "GET, POST")
			h.Set("Access-Control-Allow-Headers", "Authorization, Content-Type, Accept, Accept-Language")
			h.Set("Access-Control-Max-Age", "600")
		}
		if r.Method == http.MethodOptions && r.Header.Get("Access-Control-Request-Method") != "" {
			w.WriteHeader(http.StatusNoContent)
			return
		}
		next.ServeHTTP(w, r)
	})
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
		// Payloads and passes are never logged: a QR code is a ticket
		logger.Info("request", "method", r.Method, "path", r.URL.Path, "status", recorder.status, "durationMs", float64(time.Since(started).Microseconds())/1000)
	})
}

func recoverPanics(next http.Handler, logger *slog.Logger) http.Handler {
	return http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		defer func() {
			if err := recover(); err != nil {
				logger.Error("panic", "error", err, "path", r.URL.Path)
				writeJSON(w, http.StatusInternalServerError, errorBody{Message: t(r, "server_error")})
			}
		}()
		next.ServeHTTP(w, r)
	})
}
