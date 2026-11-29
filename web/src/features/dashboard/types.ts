import type { SeatingMode } from '@/features/events/types'

export type Role = 'owner' | 'manager' | 'staff'

/** docs/api/organizations.md: `role` is the signed-in user's role in it. */
export type Organization = { id: number; name: string; slug: string; role: Role; createdAt: string }

/** Owners and managers set events up; staff only look (the API enforces this too). */
export const canManage = (organization: Organization) => organization.role !== 'staff'

/** docs/api/venues.md */
export type VenueSection = { id: number; name: string; rows: string[]; seatsPerRow: number; seatCount: number }
export type Venue = { id: number; name: string; address: string | null; city: string; seatCount: number; sections?: VenueSection[]; createdAt: string }

/** docs/api/events.md: prices in minor units. */
export type TicketType = { id: number; name: string; price: number; isFree: boolean; capacity: number; requiresApproval: boolean; sectionIds: number[] }

export type OrganizerEvent = {
  id: number
  title: string
  slug: string
  description: string | null
  status: 'draft' | 'published'
  accessMode: 'public' | 'invite_only'
  seatingMode: SeatingMode
  currency: string
  startsAt: string
  endsAt: string
  refundDeadline: string | null
  timezone: string
  publishedAt: string | null
  venue: { id: number; name: string; city: string }
  ticketTypeCount?: number
  ticketTypes?: TicketType[]
  createdAt: string
}

export const CURRENCIES = ['EGP', 'USD', 'EUR', 'SAR', 'AED'] as const
