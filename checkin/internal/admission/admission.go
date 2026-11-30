// Package admission decides whether a person may enter, from this service's own copy of
// registrations and events. No database or HTTP here: the rule is easy to test and is
// shared by checking (POST /v1/admissions/check) and recording (POST /v1/check-ins).
package admission

import (
	"time"

	"github.com/workytip/Ticketat/checkin/internal/store"
)

// Refusal codes, in the order they are checked (the API's order before check-in moved here).
const (
	OtherEvent   = "other_event"   // the badge is for another event than the gate pass
	Closed       = "closed"        // the event is not published, or outside the check-in window
	Already      = "already"       // entered before (CheckIn says when and where)
	NotConfirmed = "not_confirmed" // cancelled, unpaid, waiting for approval... (Status)
)

// Refusal explains why someone may not enter. The HTTP layer turns it into a message in
// the scanner's language.
type Refusal struct {
	Code    string
	Status  string         // for NotConfirmed: the registration status
	CheckIn *store.CheckIn // for Already: the earlier entry
}

func (r *Refusal) Error() string { return r.Code }

// Decide returns nil when the holder of a valid badge may enter event gateEventID now.
// existing is the registration's earlier check-in, or nil.
func Decide(a store.Admission, e store.Event, gateEventID int64, existing *store.CheckIn, now time.Time) *Refusal {
	if a.EventID != gateEventID {
		return &Refusal{Code: OtherEvent}
	}
	if e.Status != "published" || now.Before(e.CheckInOpensAt) || now.After(e.CheckInClosesAt) {
		return &Refusal{Code: Closed}
	}
	// Before the status: someone who entered and was cancelled later is "already in"
	if existing != nil {
		return &Refusal{Code: Already, CheckIn: existing}
	}
	if a.Status != "confirmed" {
		return &Refusal{Code: NotConfirmed, Status: a.Status}
	}

	return nil
}
