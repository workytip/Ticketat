// Package admission decides whether a person may enter, from this service's own copy of
// registrations and events. No database or HTTP here: the rule is easy to test and is
// shared by the checking and, later, the recording of check-ins.
package admission

import (
	"strings"
	"time"

	"github.com/workytip/Ticketat/checkin/internal/store"
)

// Refusal explains why someone may not enter. Messages match the API's, so a scanner
// shows the same text whichever service answered.
type Refusal struct {
	Code    string
	Message string
}

func (r *Refusal) Error() string { return r.Message }

// Decide returns nil when the holder of a valid badge for badgeEventID may enter now.
func Decide(a store.Admission, e store.Event, badgeEventID int64, now time.Time) *Refusal {
	if a.EventID != badgeEventID {
		return &Refusal{Code: "other_event", Message: "This badge is for another event."}
	}
	if a.Status != "confirmed" {
		// Same wording as the API: "This registration is awaiting payment and cannot enter."
		return &Refusal{Code: "not_confirmed", Message: "This registration is " + strings.ReplaceAll(a.Status, "_", " ") + " and cannot enter."}
	}
	if e.Status != "published" || now.Before(e.CheckInOpensAt) || now.After(e.CheckInClosesAt) {
		return &Refusal{Code: "closed", Message: "Check-in is closed for this event."}
	}

	return nil
}
