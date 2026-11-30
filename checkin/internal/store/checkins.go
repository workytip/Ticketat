package store

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"time"

	"github.com/jackc/pgx/v5"

	"github.com/workytip/Ticketat/checkin/internal/events"
)

// CheckIn is one entry at the door.
type CheckIn struct {
	ID             string
	RegistrationID int64
	Reference      string
	EventID        int64
	OrganizationID int64
	Gate           *string
	Method         string
	Scanner        events.Scanner
	CheckedInAt    time.Time
}

// Totals is who has entered, out of the confirmed registrations.
type Totals struct {
	CheckedIn int64 `json:"checkedIn"`
	Expected  int64 `json:"expected"`
}

const checkInColumns = `check_in_id, registration_id, reference, event_id, organization_id, gate, method, scanner_type, scanner_id, scanner_name, checked_in_at`

func scanCheckIn(row pgx.Row) (CheckIn, error) {
	var c CheckIn
	err := row.Scan(&c.ID, &c.RegistrationID, &c.Reference, &c.EventID, &c.OrganizationID, &c.Gate, &c.Method, &c.Scanner.Type, &c.Scanner.ID, &c.Scanner.Name, &c.CheckedInAt)

	return c, err
}

// FindCheckIn returns the registration's check-in, or ErrNotFound if it has not entered.
func (s *Store) FindCheckIn(ctx context.Context, registrationID int64) (CheckIn, error) {
	c, err := scanCheckIn(s.pool.QueryRow(ctx, `SELECT `+checkInColumns+` FROM check_ins WHERE registration_id = $1`, registrationID))
	if errors.Is(err, pgx.ErrNoRows) {
		return CheckIn{}, ErrNotFound
	}

	return c, err
}

// RecordCheckIn lets the registration in, and writes attendee.checked_in to the outbox in
// the same transaction: the event exists if and only if the check-in does.
//
// The unique registration_id decides between two gates scanning the same badge at once:
// the second one gets the first one's check-in and inserted == false.
func (s *Store) RecordCheckIn(ctx context.Context, c CheckIn) (recorded CheckIn, inserted bool, err error) {
	err = pgx.BeginFunc(ctx, s.pool, func(tx pgx.Tx) error {
		recorded, err = scanCheckIn(tx.QueryRow(ctx, `
			INSERT INTO check_ins (registration_id, reference, event_id, organization_id, gate, method, scanner_type, scanner_id, scanner_name, checked_in_at)
			VALUES ($1, $2, $3, $4, $5, $6, $7, $8, $9, $10)
			ON CONFLICT (registration_id) DO NOTHING
			RETURNING `+checkInColumns,
			c.RegistrationID, c.Reference, c.EventID, c.OrganizationID, c.Gate, c.Method, c.Scanner.Type, c.Scanner.ID, c.Scanner.Name, c.CheckedInAt))
		if errors.Is(err, pgx.ErrNoRows) {
			return nil
		}
		if err != nil {
			return err
		}
		inserted = true

		payload, err := json.Marshal(events.AttendeeCheckedIn{
			CheckInID: recorded.ID, RegistrationID: recorded.RegistrationID, Reference: recorded.Reference,
			EventID: recorded.EventID, OrganizationID: recorded.OrganizationID, Gate: recorded.Gate,
			Method: recorded.Method, ScannedBy: recorded.Scanner, CheckedInAt: recorded.CheckedInAt.UTC(),
		})
		if err != nil {
			return err
		}
		_, err = tx.Exec(ctx, `INSERT INTO outbox (type, version, payload, occurred_at) VALUES ($1, 1, $2, $3)`, events.AttendeeCheckedInType, payload, recorded.CheckedInAt)

		return err
	})
	if err != nil {
		return CheckIn{}, false, fmt.Errorf("recording check-in: %w", err)
	}
	if !inserted {
		// Another gate was a moment faster: committed before our insert, so visible now
		recorded, err = s.FindCheckIn(ctx, c.RegistrationID)
	}

	return recorded, inserted, err
}

// Totals counts check-ins and confirmed registrations for the event.
func (s *Store) Totals(ctx context.Context, eventID int64) (Totals, error) {
	var t Totals
	err := s.pool.QueryRow(ctx, `
		SELECT (SELECT count(*) FROM check_ins WHERE event_id = $1),
		       (SELECT count(*) FROM admissions WHERE event_id = $1 AND status = 'confirmed')`, eventID).Scan(&t.CheckedIn, &t.Expected)

	return t, err
}

// PublishPending hands waiting outbox events to publish, oldest first, and marks the ones
// it accepted as published. It stops at the first refusal (recorded on that event) so the
// order is kept; FOR UPDATE SKIP LOCKED lets several instances relay without waiting.
func (s *Store) PublishPending(ctx context.Context, limit int, publish func(context.Context, events.Envelope) error) (int, error) {
	published := 0
	var publishErr error

	err := pgx.BeginFunc(ctx, s.pool, func(tx pgx.Tx) error {
		rows, err := tx.Query(ctx, `
			SELECT id, event_id::text, type, version, payload, occurred_at FROM outbox
			WHERE published_at IS NULL ORDER BY id LIMIT $1 FOR UPDATE SKIP LOCKED`, limit)
		if err != nil {
			return err
		}
		pending, err := pgx.CollectRows(rows, func(row pgx.CollectableRow) (events.Envelope, error) {
			var e events.Envelope
			var payload []byte
			err := row.Scan(&e.Sequence, &e.ID, &e.Type, &e.Version, &payload, &e.OccurredAt)
			e.Payload = payload
			e.OccurredAt = e.OccurredAt.UTC()
			return e, err
		})
		if err != nil {
			return err
		}

		ids := make([]int64, 0, len(pending))
		for _, e := range pending {
			if publishErr = publish(ctx, e); publishErr != nil {
				if _, err := tx.Exec(ctx, `UPDATE outbox SET attempts = attempts + 1, last_error = left($2, 1000) WHERE id = $1`, e.Sequence, publishErr.Error()); err != nil {
					return err
				}
				break
			}
			ids = append(ids, e.Sequence)
		}
		published = len(ids)
		if published == 0 {
			return nil
		}
		_, err = tx.Exec(ctx, `UPDATE outbox SET published_at = now(), last_error = NULL WHERE id = ANY($1)`, ids)

		return err
	})
	if err != nil {
		return 0, err
	}

	return published, publishErr
}

// PrunePublished deletes events published before the given time; waiting ones are kept.
func (s *Store) PrunePublished(ctx context.Context, before time.Time) (int64, error) {
	tag, err := s.pool.Exec(ctx, `DELETE FROM outbox WHERE published_at < $1`, before)

	return tag.RowsAffected(), err
}
