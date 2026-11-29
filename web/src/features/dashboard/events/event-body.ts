import { wallTimeToUtc } from '@/lib/timezone'
import type { EventValues } from './EventForm'

/** Registrations depend on these, so the API refuses them once the event is published. */
const LOCKED = ['venueId', 'accessMode', 'seatingMode', 'currency'] as const

/** The body the API expects: times converted from the event's timezone to UTC, locked fields left out when published. */
export function toEventBody(values: EventValues, published: boolean): Record<string, unknown> {
  const body: Record<string, unknown> = {
    ...values,
    description: values.description || null,
    startsAt: wallTimeToUtc(values.startsAt, values.timezone),
    endsAt: wallTimeToUtc(values.endsAt, values.timezone),
    refundDeadline: values.refundDeadline ? wallTimeToUtc(values.refundDeadline, values.timezone) : null,
  }
  if (published) for (const field of LOCKED) delete body[field]

  return body
}
