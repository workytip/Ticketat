export type SeatingMode = 'attendee_choice' | 'assigned' | 'open'

export type TicketType = {
  id: number
  name: string
  price: number
  isFree: boolean
  capacity: number
  requiresApproval: boolean
  /** Sent by the public pages only: every spot is taken */
  soldOut?: boolean
  sectionIds?: number[]
}

/** GET /events and /events/{slug} (docs/api/events.md#public-events). */
export type PublicEvent = {
  title: string
  slug: string
  description: string | null
  seatingMode: SeatingMode
  currency: string
  startsAt: string
  endsAt: string
  refundDeadline: string | null
  timezone: string
  organizer: { name: string; slug: string }
  venue: { name: string; address: string | null; city: string; sections?: { id: number; name: string }[] }
  ticketTypes: TicketType[]
}
