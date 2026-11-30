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
	during := opens.Add(time.Hour)

	cases := []struct {
		name  string
		a     store.Admission
		e     store.Event
		badge int64
		now   time.Time
		want  string // refusal code, "" = may enter
	}{
		{"confirmed, during check-in", confirmed, event, 42, during, ""},
		{"exactly when check-in opens", confirmed, event, 42, opens, ""},
		{"badge of another event", confirmed, event, 7, during, "other_event"},
		{"cancelled", store.Admission{EventID: 42, Status: "cancelled"}, event, 42, during, "not_confirmed"},
		{"waiting for payment", store.Admission{EventID: 42, Status: "awaiting_payment"}, event, 42, during, "not_confirmed"},
		{"too early", confirmed, event, 42, opens.Add(-time.Minute), "closed"},
		{"after the end", confirmed, event, 42, closes.Add(time.Minute), "closed"},
		{"event back to draft", confirmed, store.Event{EventID: 42, Status: "draft", CheckInOpensAt: opens, CheckInClosesAt: closes}, 42, during, "closed"},
	}

	for _, tc := range cases {
		t.Run(tc.name, func(t *testing.T) {
			got := Decide(tc.a, tc.e, tc.badge, tc.now)
			if (got == nil && tc.want != "") || (got != nil && got.Code != tc.want) {
				t.Fatalf("want %q, got %+v", tc.want, got)
			}
		})
	}

	if got := Decide(store.Admission{EventID: 42, Status: "awaiting_payment"}, event, 42, during); got.Message != "This registration is awaiting payment and cannot enter." {
		t.Fatalf("message: %q", got.Message)
	}
}
