// Package projection builds the service's own copy of events and registrations from the
// API's integration events (event-carried state transfer, ADR 0006).
//
// A "projection" is a read model built from events: the API owns registrations, and this
// service keeps a copy shaped for one question, "may this badge enter?". It never asks
// the API; it only listens.
//
// Why each event carries the *whole* current state (not "status changed to cancelled"):
// the consumer does not need earlier events to apply a later one. Combined with the
// sequence check in the store, any delivery order works:
//
//	seq 10 confirmed → stored
//	seq 12 cancelled → stored (newer)
//	seq 11 confirmed → arrives late, ignored (older than 12): the cancellation stays
//	seq 12 again     → ignored (equal): a duplicate changes nothing
package projection

import (
	"context"
	"encoding/json"
	"fmt"
	"log/slog"
	"time"

	"github.com/workytip/Ticketat/checkin/internal/events"
	"github.com/workytip/Ticketat/checkin/internal/store"
)

// Store is what the projector writes to (the PostgreSQL store, or a fake in tests).
type Store interface {
	SaveEvent(ctx context.Context, e store.Event, sequence int64) (bool, error)
	SaveAdmission(ctx context.Context, a store.Admission, sequence int64) (bool, error)
}

// Projector applies integration events to the store. Its Handle method is given to the
// broker's Subscriber in main.go, which calls it once per event.
type Projector struct {
	store  Store
	logger *slog.Logger
}

func New(s Store, logger *slog.Logger) *Projector {
	return &Projector{store: s, logger: logger}
}

// Handle is an events.Handler. Every event carries the full current state, and the store
// keeps the highest sequence, so duplicates and out-of-order delivery are harmless.
func (p *Projector) Handle(ctx context.Context, event events.Envelope) error {
	switch event.Type {
	case "registration.changed":
		return p.registrationChanged(ctx, event)
	case "event.changed":
		return p.eventChanged(ctx, event)
	default:
		// Other services' events, or types added later: not ours to fail on
		p.logger.Debug("event ignored", "type", event.Type, "id", event.ID)
		return nil
	}
}

// registrationV1 is the payload of registration.changed version 1, as in
// contracts/integration-events-v1.json. Pointer fields (*string) can be null.
type registrationV1 struct {
	RegistrationID int64   `json:"registrationId"`
	Reference      string  `json:"reference"`
	EventID        int64   `json:"eventId"`
	OrganizationID int64   `json:"organizationId"`
	Status         string  `json:"status"`
	Name           string  `json:"name"`
	Company        *string `json:"company"`
	TicketType     string  `json:"ticketType"`
	Seat           *string `json:"seat"`
	GuestOf        *string `json:"guestOf"`
}

func (p *Projector) registrationChanged(ctx context.Context, event events.Envelope) error {
	// A version we do not know is never guessed at: ErrPermanent sends it to the dead
	// letters for a person to look at, and the events behind it go on
	if event.Version != 1 {
		return fmt.Errorf("%w: %s version %d is not supported", events.ErrPermanent, event.Type, event.Version)
	}
	var r registrationV1
	if err := json.Unmarshal(event.Payload, &r); err != nil || r.Reference == "" || r.RegistrationID == 0 || r.EventID == 0 {
		return fmt.Errorf("%w: unreadable %s payload: %v", events.ErrPermanent, event.Type, err)
	}

	// applied is false for a duplicate or an older event: not an error, just nothing to do.
	// A database error is returned, so the event is retried later.
	applied, err := p.store.SaveAdmission(ctx, store.Admission{
		Reference: r.Reference, RegistrationID: r.RegistrationID, EventID: r.EventID, OrganizationID: r.OrganizationID, Status: r.Status,
		Name: r.Name, Company: r.Company, TicketType: r.TicketType, Seat: r.Seat, GuestOf: r.GuestOf,
	}, event.Sequence)
	if err != nil {
		return err
	}
	p.logger.Debug("registration projected", "reference", r.Reference, "status", r.Status, "sequence", event.Sequence, "applied", applied)

	return nil
}

type eventV1 struct {
	EventID         int64     `json:"eventId"`
	OrganizationID  int64     `json:"organizationId"`
	Title           string    `json:"title"`
	Status          string    `json:"status"`
	StartsAt        time.Time `json:"startsAt"`
	EndsAt          time.Time `json:"endsAt"`
	Timezone        string    `json:"timezone"`
	CheckInOpensAt  time.Time `json:"checkInOpensAt"`
	CheckInClosesAt time.Time `json:"checkInClosesAt"`
}

func (p *Projector) eventChanged(ctx context.Context, event events.Envelope) error {
	if event.Version != 1 {
		return fmt.Errorf("%w: %s version %d is not supported", events.ErrPermanent, event.Type, event.Version)
	}
	var e eventV1
	if err := json.Unmarshal(event.Payload, &e); err != nil || e.EventID == 0 || e.StartsAt.IsZero() {
		return fmt.Errorf("%w: unreadable %s payload: %v", events.ErrPermanent, event.Type, err)
	}

	_, err := p.store.SaveEvent(ctx, store.Event{
		EventID: e.EventID, OrganizationID: e.OrganizationID, Title: e.Title, Status: e.Status, StartsAt: e.StartsAt, EndsAt: e.EndsAt,
		Timezone: e.Timezone, CheckInOpensAt: e.CheckInOpensAt, CheckInClosesAt: e.CheckInClosesAt,
	}, event.Sequence)

	return err
}
