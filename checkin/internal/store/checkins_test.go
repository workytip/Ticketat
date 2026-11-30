package store

import (
	"context"
	"encoding/json"
	"errors"
	"os"
	"sync"
	"testing"
	"time"

	"github.com/workytip/Ticketat/checkin/internal/events"
)

func ahmedAtGate(gate string, at time.Time) CheckIn {
	return CheckIn{
		RegistrationID: 87, Reference: "TK-Y625KY8N", EventID: 42, OrganizationID: 3, Gate: &gate, Method: "scan",
		Scanner: events.Scanner{Type: "member", ID: "12", Name: "Omar Hassan"}, CheckedInAt: at,
	}
}

func TestTwoGatesScanningTheSameBadgeAtOnceLetItInOnce(t *testing.T) {
	s := openTestStore(t)
	ctx := context.Background()
	at := time.Date(2026, 12, 28, 15, 42, 10, 123456000, time.UTC)

	const gates = 20
	var wg sync.WaitGroup
	results := make(chan bool, gates)
	for i := range gates {
		wg.Go(func() {
			_, inserted, err := s.RecordCheckIn(ctx, ahmedAtGate("Gate "+string(rune('A'+i)), at))
			if err != nil {
				t.Error(err)
			}
			results <- inserted
		})
	}
	wg.Wait()
	close(results)

	winners := 0
	for inserted := range results {
		if inserted {
			winners++
		}
	}
	var checkIns, outboxed int
	_ = s.pool.QueryRow(ctx, `SELECT (SELECT count(*) FROM check_ins), (SELECT count(*) FROM outbox)`).Scan(&checkIns, &outboxed)
	if winners != 1 || checkIns != 1 || outboxed != 1 {
		t.Fatalf("winners=%d check-ins=%d outbox events=%d, want 1 each", winners, checkIns, outboxed)
	}

	// The losers were told about the winner's check-in
	found, err := s.FindCheckIn(ctx, 87)
	if err != nil || !found.CheckedInAt.Equal(at) || found.Scanner.Name != "Omar Hassan" {
		t.Fatalf("found %+v %v", found, err)
	}
	if _, err := s.FindCheckIn(ctx, 999); !errors.Is(err, ErrNotFound) {
		t.Fatalf("unknown registration: %v", err)
	}
}

func TestTheOutboxEventMatchesTheSharedContract(t *testing.T) {
	s := openTestStore(t)
	ctx := context.Background()
	recorded, _, err := s.RecordCheckIn(ctx, ahmedAtGate("Gate 2", time.Date(2026, 12, 28, 15, 42, 10, 123456000, time.UTC)))
	if err != nil {
		t.Fatal(err)
	}

	var published []events.Envelope
	if _, err := s.PublishPending(ctx, 10, func(_ context.Context, e events.Envelope) error { published = append(published, e); return nil }); err != nil {
		t.Fatal(err)
	}
	example := contractExample(t)
	if len(published) != 1 || published[0].Type != example.Type || published[0].Version != 1 || published[0].Sequence != 1 {
		t.Fatalf("published %+v", published)
	}

	var got, want map[string]any
	_ = json.Unmarshal(published[0].Payload, &got)
	_ = json.Unmarshal(example.Payload, &want)
	if got["checkInId"] != recorded.ID {
		t.Fatalf("checkInId %v, want %s", got["checkInId"], recorded.ID)
	}
	// Same inputs as the contract example: the same payload, but for the generated id
	got["checkInId"], want["checkInId"] = nil, nil
	gotJSON, _ := json.Marshal(got)
	wantJSON, _ := json.Marshal(want)
	if string(gotJSON) != string(wantJSON) {
		t.Fatalf("payload\n got %s\nwant %s", gotJSON, wantJSON)
	}
}

func TestPublishingStopsAtAFailureAndKeepsTheOrder(t *testing.T) {
	s := openTestStore(t)
	ctx := context.Background()
	for i, reference := range []string{"TK-FIRST", "TK-SECOND", "TK-THIRD"} {
		c := ahmedAtGate("Gate 1", time.Now())
		c.RegistrationID, c.Reference = int64(i+1), reference
		if _, _, err := s.RecordCheckIn(ctx, c); err != nil {
			t.Fatal(err)
		}
	}
	var sent []int64
	brokerDown := true
	publish := func(_ context.Context, e events.Envelope) error {
		if brokerDown && e.Sequence == 2 {
			return errors.New("redis: connection refused")
		}
		sent = append(sent, e.Sequence)
		return nil
	}

	n, err := s.PublishPending(ctx, 10, publish)
	var attempts int
	var lastError string
	_ = s.pool.QueryRow(ctx, `SELECT attempts, last_error FROM outbox WHERE id = 2`).Scan(&attempts, &lastError)
	if n != 1 || err == nil || attempts != 1 || lastError != "redis: connection refused" {
		t.Fatalf("n=%d err=%v attempts=%d last_error=%q", n, err, attempts, lastError)
	}

	brokerDown = false
	if n, err := s.PublishPending(ctx, 10, publish); n != 2 || err != nil {
		t.Fatalf("after recovery: n=%d err=%v", n, err)
	}
	if len(sent) != 3 || sent[0] != 1 || sent[1] != 2 || sent[2] != 3 {
		t.Fatalf("sent %v, want [1 2 3]", sent)
	}

	// Pruning removes published events only
	c := ahmedAtGate("Gate 1", time.Now())
	c.RegistrationID, c.Reference = 4, "TK-WAITING"
	_, _, _ = s.RecordCheckIn(ctx, c)
	if deleted, err := s.PrunePublished(ctx, time.Now().Add(time.Minute)); deleted != 3 || err != nil {
		t.Fatalf("pruned %d (%v), want 3", deleted, err)
	}
}

func TestTotalsCountCheckInsAndConfirmedRegistrations(t *testing.T) {
	s := openTestStore(t)
	ctx := context.Background()
	for i, status := range []string{"confirmed", "confirmed", "cancelled"} {
		a := Admission{Reference: "TK-" + string(rune('A'+i)), RegistrationID: int64(i + 1), EventID: 42, OrganizationID: 3, Status: status, Name: "N", TicketType: "T"}
		if _, err := s.SaveAdmission(ctx, a, int64(i+1)); err != nil {
			t.Fatal(err)
		}
	}
	c := ahmedAtGate("Gate 1", time.Now())
	c.RegistrationID = 1
	_, _, _ = s.RecordCheckIn(ctx, c)

	if totals, err := s.Totals(ctx, 42); err != nil || totals != (Totals{CheckedIn: 1, Expected: 2}) {
		t.Fatalf("totals %+v %v", totals, err)
	}
}

func contractExample(t *testing.T) events.Envelope {
	t.Helper()
	var contract struct {
		Examples []events.Envelope `json:"examples"`
	}
	data, err := readContract("check-in-events-v1.json")
	if err != nil {
		t.Fatal(err)
	}
	if err := json.Unmarshal(data, &contract); err != nil {
		t.Fatal(err)
	}

	return contract.Examples[0]
}

func readContract(name string) ([]byte, error) {
	return os.ReadFile("../../../contracts/" + name)
}
