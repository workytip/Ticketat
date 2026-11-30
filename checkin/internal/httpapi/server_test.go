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
	"github.com/workytip/Ticketat/checkin/internal/gatepass"
	"github.com/workytip/Ticketat/checkin/internal/store"
)

// The contracts give real badges and gate passes: badge 0 is TK-7Q2M9XKA for event 42,
// badge 1 is TK-Y625KY8N for event 7; pass 0 is member 12 (Omar Hassan) and pass 1 the
// device "بوابة ٢", both for event 42 of organization 3, valid at checkInTime.
type fixtures struct {
	badges      []string
	memberPass  string
	devicePass  string
	badgeKey    string
	gatePassKey string
}

func loadFixtures(t *testing.T) fixtures {
	t.Helper()
	var badges struct {
		PublicKey string `json:"publicKey"`
		Cases     []struct {
			Payload string `json:"payload"`
		} `json:"cases"`
	}
	var passes struct {
		PublicKey string `json:"publicKey"`
		Cases     []struct {
			Token string `json:"token"`
		} `json:"cases"`
	}
	for file, into := range map[string]any{"badges-v1.json": &badges, "gate-passes-v1.json": &passes} {
		data, err := os.ReadFile("../../../contracts/" + file)
		if err != nil {
			t.Fatal(err)
		}
		if err := json.Unmarshal(data, into); err != nil {
			t.Fatal(err)
		}
	}

	return fixtures{
		badges:      []string{badges.Cases[0].Payload, badges.Cases[1].Payload},
		memberPass:  passes.Cases[0].Token,
		devicePass:  passes.Cases[1].Token,
		badgeKey:    badges.PublicKey,
		gatePassKey: passes.PublicKey,
	}
}

// 14:00 UTC is 16:00 in Cairo, during check-in
var checkInTime = time.Date(2026, 12, 28, 14, 0, 0, 0, time.UTC)

var event42 = store.Event{EventID: 42, OrganizationID: 3, Status: "published", Timezone: "Africa/Cairo", CheckInOpensAt: checkInTime.Add(-time.Hour), CheckInClosesAt: checkInTime.Add(5 * time.Hour)}

// fakeStore is the service's database, in memory
type fakeStore struct {
	admissions map[string]store.Admission
	checkIns   map[int64]store.CheckIn
	recorded   []store.CheckIn
	loseRace   *store.CheckIn // RecordCheckIn finds this one already there
	down       bool
}

func newFakeStore() *fakeStore {
	seat := "VIP · A1"
	return &fakeStore{
		admissions: map[string]store.Admission{
			"TK-7Q2M9XKA": {Reference: "TK-7Q2M9XKA", RegistrationID: 87, EventID: 42, OrganizationID: 3, Status: "confirmed", Name: "Ahmed Ali", TicketType: "Graduate", Seat: &seat},
			"TK-OTHER123": {Reference: "TK-OTHER123", RegistrationID: 88, EventID: 7, OrganizationID: 3, Status: "confirmed", Name: "Elsewhere"},
		},
		checkIns: map[int64]store.CheckIn{},
	}
}

func (f *fakeStore) FindAdmission(_ context.Context, reference string) (store.Admission, store.Event, error) {
	if f.down {
		return store.Admission{}, store.Event{}, errors.New("connection refused")
	}
	a, ok := f.admissions[reference]
	if !ok {
		return store.Admission{}, store.Event{}, store.ErrNotFound
	}

	return a, event42, nil
}

func (f *fakeStore) FindCheckIn(_ context.Context, registrationID int64) (store.CheckIn, error) {
	c, ok := f.checkIns[registrationID]
	if !ok {
		return store.CheckIn{}, store.ErrNotFound
	}

	return c, nil
}

func (f *fakeStore) RecordCheckIn(_ context.Context, c store.CheckIn) (store.CheckIn, bool, error) {
	if f.loseRace != nil {
		return *f.loseRace, false, nil
	}
	c.ID = "check-in-1"
	f.checkIns[c.RegistrationID] = c
	f.recorded = append(f.recorded, c)

	return c, true, nil
}

func (f *fakeStore) Totals(_ context.Context, _ int64) (store.Totals, error) {
	return store.Totals{CheckedIn: int64(len(f.checkIns)), Expected: 420}, nil
}

type testServer struct {
	http.Handler
	fixtures
	store    *fakeStore
	notified int
}

func newServer(t *testing.T) *testServer {
	t.Helper()
	fx := loadFixtures(t)
	badges, err := badge.NewVerifier(fx.badgeKey)
	if err != nil {
		t.Fatal(err)
	}
	passes, err := gatepass.NewVerifier(fx.gatePassKey)
	if err != nil {
		t.Fatal(err)
	}
	s := &testServer{fixtures: fx, store: newFakeStore()}
	s.Handler = New(Deps{
		Badges: badges, GatePasses: passes, Store: s.store,
		CheckedIn:      func() { s.notified++ },
		AllowedOrigins: []string{"http://localhost:5173"},
		Now:            func() time.Time { return checkInTime },
		Logger:         slog.New(slog.NewTextHandler(io.Discard, nil)),
	})

	return s
}

// post sends body with the gate pass (none if pass is "") and optional headers (pairs).
func (s *testServer) post(path, pass, body string, headers ...string) *httptest.ResponseRecorder {
	req := httptest.NewRequest(http.MethodPost, path, strings.NewReader(body))
	if pass != "" {
		req.Header.Set("Authorization", "Bearer "+pass)
	}
	for i := 0; i+1 < len(headers); i += 2 {
		req.Header.Set(headers[i], headers[i+1])
	}
	rec := httptest.NewRecorder()
	s.ServeHTTP(rec, req)

	return rec
}

func expect(t *testing.T, rec *httptest.ResponseRecorder, status int, contains ...string) {
	t.Helper()
	if rec.Code != status {
		t.Fatalf("want %d, got %d %s", status, rec.Code, rec.Body)
	}
	for _, text := range contains {
		if !strings.Contains(rec.Body.String(), text) {
			t.Fatalf("want %q in %s", text, rec.Body)
		}
	}
}

func TestCheckInLetsAConfirmedGuestInAndRecordsWhoScanned(t *testing.T) {
	s := newServer(t)

	rec := s.post("/v1/check-ins", s.memberPass, `{"qr":"`+s.badges[0]+`","gate":" Gate 2 "}`)

	expect(t, rec, http.StatusCreated, `"name":"Ahmed Ali"`, `"seat":"VIP · A1"`, `"gate":"Gate 2"`, `"method":"scan"`, `"checkedInAt":"2026-12-28T14:00:00Z"`, `"totals":{"checkedIn":1,"expected":420}`)
	c := s.store.recorded[0]
	if c.RegistrationID != 87 || c.EventID != 42 || c.OrganizationID != 3 || c.Scanner.Type != "member" || c.Scanner.ID != "12" || c.Scanner.Name != "Omar Hassan" || !c.CheckedInAt.Equal(checkInTime) {
		t.Fatalf("recorded %+v", c)
	}
	if s.notified != 1 {
		t.Fatalf("relay not woken: %d", s.notified)
	}
}

func TestCheckInByTypedReferenceAndDeviceGate(t *testing.T) {
	s := newServer(t)

	rec := s.post("/v1/check-ins", s.devicePass, `{"reference":" tk-7q2m9xka "}`)

	expect(t, rec, http.StatusCreated, `"method":"manual"`, `"gate":"بوابة ٢"`)
	if c := s.store.recorded[0]; c.Scanner.Type != "device" || c.Scanner.ID != "019ac0de-7a3e-7cc1-9b55-3f0f6c1e2a10" {
		t.Fatalf("scanner %+v", c.Scanner)
	}
}

func TestCheckInTellsWhenAndWhereABadgeWasUsed(t *testing.T) {
	s := newServer(t)
	s.post("/v1/check-ins", s.memberPass, `{"qr":"`+s.badges[0]+`","gate":"Gate 2"}`)

	// The time is the venue's (Cairo), as on the API
	expect(t, s.post("/v1/check-ins", s.memberPass, `{"qr":"`+s.badges[0]+`","gate":"Gate 1"}`), http.StatusConflict,
		`"message":"Already checked in at 16:00 (Gate 2)."`, `"code":"already"`, `"checkIn":{"checkedInAt":"2026-12-28T14:00:00Z","gate":"Gate 2","name":"Ahmed Ali"}`)
	expect(t, s.post("/v1/check-ins", s.memberPass, `{"reference":"TK-7Q2M9XKA"}`, "Accept-Language", "ar-EG,ar;q=0.9"), http.StatusConflict,
		"تم تسجيل دخوله بالفعل الساعة 16:00 (Gate 2).")
	if len(s.store.recorded) != 1 {
		t.Fatalf("recorded %d check-ins", len(s.store.recorded))
	}
}

func TestCheckInLosingARaceAnswersAlreadyIn(t *testing.T) {
	s := newServer(t)
	s.store.loseRace = &store.CheckIn{RegistrationID: 87, CheckedInAt: checkInTime.Add(-time.Second)}

	expect(t, s.post("/v1/check-ins", s.memberPass, `{"qr":"`+s.badges[0]+`"}`), http.StatusConflict, `"message":"Already checked in at 15:59."`)
	if s.notified != 0 {
		t.Fatal("the loser must not publish anything")
	}
}

func TestCheckInRefusals(t *testing.T) {
	cases := []struct {
		name   string
		change func(s *testServer)
		body   func(s *testServer) string
		status int
		want   string
	}{
		{"forged badge", nil, func(s *testServer) string { return `{"qr":"` + strings.Replace(s.badges[0], ".42.", ".43.", 1) + `"}` }, 422, "This is not a valid badge. It may be damaged or forged."},
		{"badge of another event", nil, func(s *testServer) string { return `{"qr":"` + s.badges[1] + `"}` }, 422, "This badge is for another event."},
		{"cancelled", func(s *testServer) {
			a := s.store.admissions["TK-7Q2M9XKA"]
			a.Status = "cancelled"
			s.store.admissions["TK-7Q2M9XKA"] = a
		}, func(s *testServer) string { return `{"qr":"` + s.badges[0] + `"}` }, 422, "This registration is cancelled and cannot enter."},
		{"unknown reference", nil, func(*testServer) string { return `{"reference":"TK-NOPE"}` }, 404, "No registration with this reference for this event."},
		{"another event's reference", nil, func(*testServer) string { return `{"reference":"TK-OTHER123"}` }, 404, "No registration with this reference for this event."},
		{"real badge not received yet", func(s *testServer) { delete(s.store.admissions, "TK-7Q2M9XKA") }, func(s *testServer) string { return `{"qr":"` + s.badges[0] + `"}` }, 404, "not known to the check-in service yet"},
		{"neither qr nor reference", nil, func(*testServer) string { return `{}` }, 422, `"reference":[`},
		{"both", nil, func(s *testServer) string { return `{"qr":"` + s.badges[0] + `","reference":"TK-7Q2M9XKA"}` }, 422, "Send either qr or reference."},
		{"not json", nil, func(*testServer) string { return `gate 2` }, 422, `"qr":[`},
		{"gate too long", nil, func(s *testServer) string {
			return `{"qr":"` + s.badges[0] + `","gate":"` + strings.Repeat("ب", 51) + `"}`
		}, 422, "The gate may not be greater than 50 characters."},
		{"database down", func(s *testServer) { s.store.down = true }, func(s *testServer) string { return `{"qr":"` + s.badges[0] + `"}` }, 503, "temporarily unavailable"},
	}

	for _, tc := range cases {
		t.Run(tc.name, func(t *testing.T) {
			s := newServer(t)
			if tc.change != nil {
				tc.change(s)
			}
			expect(t, s.post("/v1/check-ins", s.memberPass, tc.body(s)), tc.status, tc.want)
			if len(s.store.recorded) != 0 {
				t.Fatal("recorded a refused check-in")
			}
		})
	}
}

func TestCheckInIsClosedOutsideTheWindow(t *testing.T) {
	s := newServer(t)
	event42.Status = "draft"
	t.Cleanup(func() { event42.Status = "published" })

	expect(t, s.post("/v1/check-ins", s.memberPass, `{"qr":"`+s.badges[0]+`"}`), 422, "Check-in is closed for this event.", `"code":"closed"`)
}

func TestCheckInNeedsAValidGatePass(t *testing.T) {
	s := newServer(t)
	body := `{"qr":"` + s.badges[0] + `"}`

	for name, pass := range map[string]string{"none": "", "garbage": "abc.def.ghi", "tampered": s.memberPass[:len(s.memberPass)-4] + "AAAA"} {
		t.Run(name, func(t *testing.T) {
			expect(t, s.post("/v1/check-ins", pass, body), http.StatusUnauthorized, "Your gate pass is missing or has expired.")
		})
	}
	expect(t, s.post("/v1/check-ins", "", body, "Accept-Language", "ar"), http.StatusUnauthorized, "تصريح البوابة")
}

func TestCheckSaysWhetherSomeoneMayEnterWithoutRecording(t *testing.T) {
	s := newServer(t)

	expect(t, s.post("/v1/admissions/check", s.memberPass, `{"qr":"`+s.badges[0]+`"}`), http.StatusOK, `"mayEnter":true`, `"status":"confirmed"`)
	expect(t, s.post("/v1/admissions/check", "", `{"qr":"`+s.badges[0]+`"}`), http.StatusUnauthorized)
	if len(s.store.recorded) != 0 {
		t.Fatal("check recorded a check-in")
	}

	s.post("/v1/check-ins", s.memberPass, `{"qr":"`+s.badges[0]+`"}`)
	expect(t, s.post("/v1/admissions/check", s.memberPass, `{"qr":"`+s.badges[0]+`"}`), http.StatusConflict, `"code":"already"`)
}

func TestVerifyNeedsNoPassAndSaysNothingPersonal(t *testing.T) {
	s := newServer(t)

	rec := s.post("/v1/badges/verify", "", `{"qr":"`+s.badges[0]+`"}`)
	if rec.Code != http.StatusOK || rec.Body.String() != "{\"data\":{\"eventId\":42,\"reference\":\"TK-7Q2M9XKA\"}}\n" {
		t.Fatalf("got %d %s", rec.Code, rec.Body)
	}
	expect(t, s.post("/v1/badges/verify", "", `{"qr":"`+strings.Replace(s.badges[0], ".42.", ".43.", 1)+`"}`), 422, "not a valid badge")
	for _, body := range []string{``, `{}`, `not json`, `{"qr":""}`} {
		expect(t, s.post("/v1/badges/verify", "", body), 422, `"qr"`)
	}
}

func TestCORSAllowsOnlyTheWebApp(t *testing.T) {
	s := newServer(t)
	preflight := func(origin string) *httptest.ResponseRecorder {
		req := httptest.NewRequest(http.MethodOptions, "/v1/check-ins", nil)
		req.Header.Set("Origin", origin)
		req.Header.Set("Access-Control-Request-Method", "POST")
		rec := httptest.NewRecorder()
		s.ServeHTTP(rec, req)
		return rec
	}

	ok := preflight("http://localhost:5173")
	if ok.Code != http.StatusNoContent || ok.Header().Get("Access-Control-Allow-Origin") != "http://localhost:5173" || !strings.Contains(ok.Header().Get("Access-Control-Allow-Headers"), "Authorization") {
		t.Fatalf("allowed origin: %d %v", ok.Code, ok.Header())
	}
	if other := preflight("https://evil.example"); other.Header().Get("Access-Control-Allow-Origin") != "" {
		t.Fatalf("other origin allowed: %v", other.Header())
	}
}

func TestHealthReadyAndUnknownRoutes(t *testing.T) {
	logger := slog.New(slog.NewTextHandler(io.Discard, nil))
	get := func(h http.Handler, path string) *httptest.ResponseRecorder {
		rec := httptest.NewRecorder()
		h.ServeHTTP(rec, httptest.NewRequest(http.MethodGet, path, nil))
		return rec
	}

	up := New(Deps{Logger: logger, Ready: map[string]func(context.Context) error{"database": func(context.Context) error { return nil }}, Lag: func(context.Context) (int64, error) { return 3, nil }})
	expect(t, get(up, "/health"), http.StatusOK)
	expect(t, get(up, "/ready"), http.StatusOK, `"lag":3`)
	expect(t, get(up, "/v1/check-ins"), http.StatusMethodNotAllowed)

	down := New(Deps{Logger: logger, Ready: map[string]func(context.Context) error{"database": func(context.Context) error { return errors.New("connection refused") }}})
	expect(t, get(down, "/ready"), http.StatusServiceUnavailable, "connection refused")
}
