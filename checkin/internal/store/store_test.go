package store

import (
	"context"
	"errors"
	"os"
	"testing"
	"time"
)

// Runs against a real PostgreSQL (TEST_DATABASE_URL; CI starts one). The SQL is the
// logic here (ordering by sequence), so a fake would prove nothing.
func openTestStore(t *testing.T) *Store {
	t.Helper()
	url := os.Getenv("TEST_DATABASE_URL")
	if url == "" {
		t.Skip("TEST_DATABASE_URL is not set")
	}
	ctx := context.Background()
	s, err := Open(ctx, url)
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() {
		_, _ = s.pool.Exec(context.Background(), `TRUNCATE admissions, events, check_ins, outbox RESTART IDENTITY`)
		s.Close()
	})
	_, _ = s.pool.Exec(ctx, `TRUNCATE admissions, events, check_ins, outbox RESTART IDENTITY`)

	return s
}

func TestMigrationsRunOnce(t *testing.T) {
	s := openTestStore(t)

	again, err := Open(context.Background(), os.Getenv("TEST_DATABASE_URL"))
	if err != nil {
		t.Fatalf("opening a second time: %v", err)
	}
	again.Close()

	var applied int
	_ = s.pool.QueryRow(context.Background(), `SELECT count(*) FROM schema_migrations`).Scan(&applied)
	if applied != 2 {
		t.Fatalf("want 2 migrations recorded, got %d", applied)
	}
}

func TestTheNewestStateWinsWhateverTheDeliveryOrder(t *testing.T) {
	s := openTestStore(t)
	ctx := context.Background()
	opens := time.Date(2026, 12, 28, 13, 0, 0, 0, time.UTC)
	if _, err := s.SaveEvent(ctx, Event{EventID: 42, OrganizationID: 1, Title: "Graduation", Status: "published", StartsAt: opens, EndsAt: opens.Add(4 * time.Hour), Timezone: "Africa/Cairo", CheckInOpensAt: opens, CheckInClosesAt: opens.Add(4 * time.Hour)}, 1); err != nil {
		t.Fatal(err)
	}
	ahmed := func(status string) Admission {
		return Admission{Reference: "TK-1", RegistrationID: 7, EventID: 42, OrganizationID: 1, Status: status, Name: "Ahmed Ali", TicketType: "Graduate"}
	}

	steps := []struct {
		status   string
		sequence int64
		applied  bool
	}{
		{"confirmed", 10, true},  // first time
		{"confirmed", 10, false}, // the same event delivered again
		{"cancelled", 12, true},  // newer
		{"confirmed", 11, false}, // older, arrived late: must not undo the cancellation
	}
	for _, step := range steps {
		applied, err := s.SaveAdmission(ctx, ahmed(step.status), step.sequence)
		if err != nil || applied != step.applied {
			t.Fatalf("%s #%d: applied=%v err=%v, want applied=%v", step.status, step.sequence, applied, err, step.applied)
		}
	}

	a, e, err := s.FindAdmission(ctx, "TK-1")
	if err != nil || a.Status != "cancelled" || e.Title != "Graduation" {
		t.Fatalf("got %+v %+v %v", a, e, err)
	}
	if _, _, err := s.FindAdmission(ctx, "TK-UNKNOWN"); !errors.Is(err, ErrNotFound) {
		t.Fatalf("unknown reference: %v", err)
	}
}
