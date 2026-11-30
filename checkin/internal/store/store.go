// Package store is the service's PostgreSQL database: its own, separate from the API's
// MySQL (database per service, ADR 0006).
package store

import (
	"context"
	"embed"
	"errors"
	"fmt"
	"io/fs"
	"sort"
	"strings"
	"time"

	"github.com/jackc/pgx/v5"
	"github.com/jackc/pgx/v5/pgxpool"
)

// The .sql files are compiled into the binary (go:embed): the service carries its own
// schema, and there is no separate migration tool or file to deploy.
//
//go:embed migrations/*.sql
var migrations embed.FS

// ErrNotFound is returned for unknown references and events.
var ErrNotFound = errors.New("not found")

// Store wraps the connection pool.
type Store struct {
	pool *pgxpool.Pool
}

// Open connects and applies migrations.
func Open(ctx context.Context, url string) (*Store, error) {
	pool, err := pgxpool.New(ctx, url)
	if err != nil {
		return nil, fmt.Errorf("connecting to PostgreSQL: %w", err)
	}
	s := &Store{pool: pool}
	if err := s.migrate(ctx); err != nil {
		pool.Close()
		return nil, err
	}

	return s, nil
}

func (s *Store) Close()                         { s.pool.Close() }
func (s *Store) Ping(ctx context.Context) error { return s.pool.Ping(ctx) }

// migrate applies embedded migrations once each, in file name order, under an advisory
// lock so several instances starting together do not race.
func (s *Store) migrate(ctx context.Context) error {
	conn, err := s.pool.Acquire(ctx)
	if err != nil {
		return err
	}
	defer conn.Release()

	// An advisory lock is a lock on a number we choose (727001), not on a table. With two
	// instances starting together, the second waits here until the first has finished
	// migrating, instead of both creating the same tables at once. It is held by this
	// connection, which is why one connection is acquired for the whole function.
	if _, err := conn.Exec(ctx, `SELECT pg_advisory_lock(727001)`); err != nil {
		return err
	}
	defer conn.Exec(context.Background(), `SELECT pg_advisory_unlock(727001)`) //nolint:errcheck

	if _, err := conn.Exec(ctx, `CREATE TABLE IF NOT EXISTS schema_migrations (version text PRIMARY KEY, applied_at timestamptz NOT NULL DEFAULT now())`); err != nil {
		return err
	}

	files, err := fs.Glob(migrations, "migrations/*.sql")
	if err != nil {
		return err
	}
	sort.Strings(files)

	for _, file := range files {
		version := strings.TrimSuffix(strings.TrimPrefix(file, "migrations/"), ".sql")
		var done bool
		if err := conn.QueryRow(ctx, `SELECT EXISTS (SELECT 1 FROM schema_migrations WHERE version = $1)`, version).Scan(&done); err != nil {
			return err
		}
		if done {
			continue
		}
		sql, err := migrations.ReadFile(file)
		if err != nil {
			return err
		}
		// The migration and its "done" row in one transaction: a migration that fails
		// half-way is rolled back and runs again from the start next time
		err = pgx.BeginFunc(ctx, conn, func(tx pgx.Tx) error {
			if _, err := tx.Exec(ctx, string(sql)); err != nil {
				return err
			}
			_, err := tx.Exec(ctx, `INSERT INTO schema_migrations (version) VALUES ($1)`, version)
			return err
		})
		if err != nil {
			return fmt.Errorf("migration %s: %w", version, err)
		}
	}

	return nil
}

// Event is the service's copy of an event.
type Event struct {
	EventID         int64
	OrganizationID  int64
	Title           string
	Status          string
	StartsAt        time.Time
	EndsAt          time.Time
	Timezone        string
	CheckInOpensAt  time.Time
	CheckInClosesAt time.Time
}

// Admission is the service's copy of a registration.
type Admission struct {
	Reference      string
	RegistrationID int64
	EventID        int64
	OrganizationID int64
	Status         string
	Name           string
	Company        *string
	TicketType     string
	Seat           *string
	GuestOf        *string
}

// SaveEvent stores the event unless a newer state (higher sequence) is already stored.
// It reports whether anything changed: false for duplicates and out-of-order events.
//
// One SQL statement does it all (an "upsert"):
//   - INSERT: the first time this event is seen;
//   - ON CONFLICT (event_id) DO UPDATE: it exists, so update it instead...
//   - ...WHERE events.sequence < EXCLUDED.sequence: but only if the incoming state is
//     newer. EXCLUDED is the row we tried to insert. An older or equal sequence updates
//     nothing, so RowsAffected() is 0.
//
// Being one statement, it is atomic: two copies of the same event processed at once by
// two instances cannot both "win".
func (s *Store) SaveEvent(ctx context.Context, e Event, sequence int64) (bool, error) {
	tag, err := s.pool.Exec(ctx, `
		INSERT INTO events (event_id, organization_id, title, status, starts_at, ends_at, timezone, check_in_opens_at, check_in_closes_at, sequence)
		VALUES ($1, $2, $3, $4, $5, $6, $7, $8, $9, $10)
		ON CONFLICT (event_id) DO UPDATE SET
			organization_id = EXCLUDED.organization_id, title = EXCLUDED.title, status = EXCLUDED.status,
			starts_at = EXCLUDED.starts_at, ends_at = EXCLUDED.ends_at, timezone = EXCLUDED.timezone,
			check_in_opens_at = EXCLUDED.check_in_opens_at, check_in_closes_at = EXCLUDED.check_in_closes_at,
			sequence = EXCLUDED.sequence, updated_at = now()
		WHERE events.sequence < EXCLUDED.sequence`,
		e.EventID, e.OrganizationID, e.Title, e.Status, e.StartsAt, e.EndsAt, e.Timezone, e.CheckInOpensAt, e.CheckInClosesAt, sequence)

	return tag.RowsAffected() == 1, err
}

// SaveAdmission stores the registration unless a newer state is already stored.
func (s *Store) SaveAdmission(ctx context.Context, a Admission, sequence int64) (bool, error) {
	tag, err := s.pool.Exec(ctx, `
		INSERT INTO admissions (reference, registration_id, event_id, organization_id, status, name, company, ticket_type, seat, guest_of, sequence)
		VALUES ($1, $2, $3, $4, $5, $6, $7, $8, $9, $10, $11)
		ON CONFLICT (reference) DO UPDATE SET
			registration_id = EXCLUDED.registration_id, event_id = EXCLUDED.event_id, organization_id = EXCLUDED.organization_id,
			status = EXCLUDED.status, name = EXCLUDED.name, company = EXCLUDED.company, ticket_type = EXCLUDED.ticket_type,
			seat = EXCLUDED.seat, guest_of = EXCLUDED.guest_of, sequence = EXCLUDED.sequence, updated_at = now()
		WHERE admissions.sequence < EXCLUDED.sequence`,
		a.Reference, a.RegistrationID, a.EventID, a.OrganizationID, a.Status, a.Name, a.Company, a.TicketType, a.Seat, a.GuestOf, sequence)

	return tag.RowsAffected() == 1, err
}

// FindAdmission returns the registration with this reference, and its event.
func (s *Store) FindAdmission(ctx context.Context, reference string) (Admission, Event, error) {
	var a Admission
	var e Event
	err := s.pool.QueryRow(ctx, `
		SELECT a.reference, a.registration_id, a.event_id, a.organization_id, a.status, a.name, a.company, a.ticket_type, a.seat, a.guest_of,
		       e.event_id, e.organization_id, e.title, e.status, e.starts_at, e.ends_at, e.timezone, e.check_in_opens_at, e.check_in_closes_at
		FROM admissions a JOIN events e ON e.event_id = a.event_id
		WHERE a.reference = $1`, reference).
		Scan(&a.Reference, &a.RegistrationID, &a.EventID, &a.OrganizationID, &a.Status, &a.Name, &a.Company, &a.TicketType, &a.Seat, &a.GuestOf,
			&e.EventID, &e.OrganizationID, &e.Title, &e.Status, &e.StartsAt, &e.EndsAt, &e.Timezone, &e.CheckInOpensAt, &e.CheckInClosesAt)
	if errors.Is(err, pgx.ErrNoRows) {
		return Admission{}, Event{}, ErrNotFound
	}

	return a, e, err
}
