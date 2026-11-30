package projection

import (
	"context"
	"encoding/json"
	"errors"
	"io"
	"log/slog"
	"os"
	"testing"
	"time"

	"github.com/workytip/Ticketat/checkin/internal/events"
	"github.com/workytip/Ticketat/checkin/internal/store"
)

type fakeStore struct {
	events     []store.Event
	admissions []store.Admission
	sequences  []int64
}

func (f *fakeStore) SaveEvent(_ context.Context, e store.Event, seq int64) (bool, error) {
	f.events = append(f.events, e)
	f.sequences = append(f.sequences, seq)
	return true, nil
}

func (f *fakeStore) SaveAdmission(_ context.Context, a store.Admission, seq int64) (bool, error) {
	f.admissions = append(f.admissions, a)
	f.sequences = append(f.sequences, seq)
	return true, nil
}

// contractExamples reads contracts/integration-events-v1.json: the API checks it produces
// these envelopes (EventContractTest), this test checks the service reads them.
func contractExamples(t *testing.T) map[string]events.Envelope {
	t.Helper()
	data, err := os.ReadFile("../../../contracts/integration-events-v1.json")
	if err != nil {
		t.Fatal(err)
	}
	var c struct {
		Examples []events.Envelope `json:"examples"`
	}
	if err := json.Unmarshal(data, &c); err != nil {
		t.Fatal(err)
	}
	byType := map[string]events.Envelope{}
	for _, e := range c.Examples {
		byType[e.Type] = e
	}

	return byType
}

func newProjector() (*Projector, *fakeStore) {
	s := &fakeStore{}
	return New(s, slog.New(slog.NewTextHandler(io.Discard, nil))), s
}

func TestProjectsTheContractsRegistrationChanged(t *testing.T) {
	p, s := newProjector()

	if err := p.Handle(context.Background(), contractExamples(t)["registration.changed"]); err != nil {
		t.Fatal(err)
	}

	a := s.admissions[0]
	if a.Reference != "TK-Y625KY8N" || a.RegistrationID != 87 || a.EventID != 42 || a.Status != "confirmed" || a.Name != "Mona Ali" ||
		*a.Seat != "Guests · B3" || *a.GuestOf != "TK-82SJX7RT" || *a.Company != "Cairo University" || a.TicketType != "Guest" || s.sequences[0] != 1042 {
		t.Fatalf("got %+v (sequence %d)", a, s.sequences[0])
	}
}

func TestProjectsTheContractsEventChanged(t *testing.T) {
	p, s := newProjector()

	if err := p.Handle(context.Background(), contractExamples(t)["event.changed"]); err != nil {
		t.Fatal(err)
	}

	e := s.events[0]
	if e.EventID != 42 || e.Title != "Graduation 2026" || e.Status != "published" || e.Timezone != "Africa/Cairo" ||
		!e.CheckInOpensAt.Equal(time.Date(2026, 12, 28, 13, 0, 0, 0, time.UTC)) || !e.CheckInClosesAt.Equal(time.Date(2026, 12, 28, 19, 0, 0, 0, time.UTC)) {
		t.Fatalf("got %+v", e)
	}
}

func TestUnsupportedVersionsAreDeadLetteredAndUnknownTypesIgnored(t *testing.T) {
	p, s := newProjector()
	newer := contractExamples(t)["registration.changed"]
	newer.Version = 2

	if err := p.Handle(context.Background(), newer); !errors.Is(err, events.ErrPermanent) {
		t.Fatalf("version 2: want ErrPermanent, got %v", err)
	}
	if err := p.Handle(context.Background(), events.Envelope{ID: "x", Type: "payment.refunded", Version: 1, Payload: json.RawMessage(`{}`)}); err != nil {
		t.Fatalf("unknown type: want nil, got %v", err)
	}
	broken := events.Envelope{ID: "y", Type: "registration.changed", Version: 1, Payload: json.RawMessage(`{"reference":""}`)}
	if err := p.Handle(context.Background(), broken); !errors.Is(err, events.ErrPermanent) {
		t.Fatalf("missing fields: want ErrPermanent, got %v", err)
	}
	if len(s.admissions) != 0 {
		t.Fatalf("nothing should be stored, got %d", len(s.admissions))
	}
}
