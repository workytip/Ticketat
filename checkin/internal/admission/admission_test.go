package admission

import (
	"testing"
	"time"

	"github.com/workytip/Ticketat/checkin/internal/store"
)

func TestDecide(t *testing.T) {
	opens := time.Date(2026, 12, 28, 13, 0, 0, 0, time.UTC)
	closes := opens.Add(6 * time.Hour)
	event := store.Event{EventID: 42, Status: "published", CheckInOpensAt: opens, CheckInClosesAt: closes}
	confirmed := store.Admission{Reference: "TK-1", EventID: 42, Status: "confirmed"}
	cancelled := store.Admission{Reference: "TK-1", EventID: 42, Status: "cancelled"}
	entered := &store.CheckIn{RegistrationID: 1}
	during := opens.Add(time.Hour)

	cases := []struct {
		name     string
		a        store.Admission
		e        store.Event
		gate     int64
		existing *store.CheckIn
		now      time.Time
		want     string // refusal code, "" = may enter
	}{
		{"confirmed, during check-in", confirmed, event, 42, nil, during, ""},
		{"exactly when check-in opens", confirmed, event, 42, nil, opens, ""},
		{"badge of another event", confirmed, event, 7, nil, during, OtherEvent},
		{"cancelled", cancelled, event, 42, nil, during, NotConfirmed},
		{"waiting for payment", store.Admission{EventID: 42, Status: "awaiting_payment"}, event, 42, nil, during, NotConfirmed},
		{"too early", confirmed, event, 42, nil, opens.Add(-time.Minute), Closed},
		{"after the end", confirmed, event, 42, nil, closes.Add(time.Minute), Closed},
		{"event back to draft", confirmed, store.Event{EventID: 42, Status: "draft", CheckInOpensAt: opens, CheckInClosesAt: closes}, 42, nil, during, Closed},
		{"already in", confirmed, event, 42, entered, during, Already},
		{"entered, then cancelled: still already in", cancelled, event, 42, entered, during, Already},
		{"already in, but check-in is over: closed", confirmed, event, 42, entered, closes.Add(time.Minute), Closed},
	}

	for _, tc := range cases {
		t.Run(tc.name, func(t *testing.T) {
			got := Decide(tc.a, tc.e, tc.gate, tc.existing, tc.now)
			if (got == nil && tc.want != "") || (got != nil && got.Code != tc.want) {
				t.Fatalf("want %q, got %+v", tc.want, got)
			}
		})
	}

	if got := Decide(store.Admission{EventID: 42, Status: "awaiting_payment"}, event, 42, nil, during); got.Status != "awaiting_payment" {
		t.Fatalf("status: %q", got.Status)
	}
	if got := Decide(confirmed, event, 42, entered, during); got.CheckIn != entered {
		t.Fatalf("check-in: %+v", got.CheckIn)
	}
}
