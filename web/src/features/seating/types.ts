import type { RegistrationStatus } from '@/features/registration/types'

export type Seat = { id: number; number: number; label: string; taken: boolean }
export type Section = { id: number; name: string; rows: { row: string; seats: Seat[] }[] }

export type SeatedPerson = {
  reference: string
  name: string
  ticketType: string
  status: RegistrationStatus
  /** Sections this person's ticket type may sit in */
  sectionIds: number[]
  seat: { id: number; label: string; section: string } | null
}

/** GET /registrations/{reference}/seats (docs/api/seating.md) */
export type AttendeeSeatMap = {
  eventId: number
  seatingMode: 'attendee_choice' | 'assigned' | 'open'
  canChoose: boolean
  people: SeatedPerson[]
  sections: Section[]
}

/** Broadcast on events.{eventId}.seats as "seats.changed": seat ids only, never who sits there. */
export type SeatsChanged = { taken?: number[]; released?: number[] }

/** Apply a live change to a seat map, returning a new object (for the query cache). */
// Copies only what changed: untouched seats keep the same object, so React skips them.
// Sets make "is this seat in the list?" a constant-time lookup for every seat.
export function applySeatsChanged<T extends { sections: Section[] }>(map: T, { taken = [], released = [] }: SeatsChanged): T {
  const nowTaken = new Set(taken)
  const nowFree = new Set(released)

  return {
    ...map,
    sections: map.sections.map((section) => ({
      ...section,
      rows: section.rows.map((row) => ({
        ...row,
        seats: row.seats.map((seat) => (nowTaken.has(seat.id) ? { ...seat, taken: true } : nowFree.has(seat.id) ? { ...seat, taken: false } : seat)),
      })),
    })),
  }
}
