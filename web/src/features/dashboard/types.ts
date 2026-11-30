import type { SeatingMode } from '@/features/events/types'
import type { RegistrationStatus } from '@/features/registration/types'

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

/** Attendee list row (docs/api/registrations.md#attendee-list). */
export type OrganizerRegistration = {
  id: number
  reference: string
  status: RegistrationStatus
  name: string
  email: string | null
  phone: string | null
  company: string | null
  jobTitle: string | null
  ticketType: { id: number; name: string }
  hasAccount: boolean
  source: 'public' | 'invitation' | 'guest'
  guestOf: string | null
  seat: string | null
  checkedInAt: string | null
  expiresAt: string | null
  confirmedAt: string | null
  decidedAt: string | null
  rejectionReason: string | null
  cancelledAt: string | null
  createdAt: string
}

export type InvitationStatus = 'pending' | 'accepted' | 'declined' | 'revoked' | 'expired'

/** docs/api/invitations.md */
export type Invitation = {
  id: number
  email: string
  name: string | null
  status: InvitationStatus
  ticketTypeId: number
  guestTicketTypeId: number
  guestAllowance: number
  registrationReference?: string | null
  expiresAt: string
  sentAt: string | null
  respondedAt: string | null
}

/** Organizer seat map (docs/api/seating.md#organizer-seat-map). */
export type Occupant = { registrationId: number; reference: string; name: string; ticketType: string }
export type OrganizerSeatMap = {
  seatingMode: SeatingMode
  sections: { id: number; name: string; rows: { row: string; seats: { id: number; number: number; label: string; taken: boolean; occupant: Occupant | null }[] }[] }[]
  unassigned: (Occupant & { status: RegistrationStatus })[]
}

/** docs/api/payments.md#organizer */
export type OrganizerPayment = {
  id: number
  gateway: string
  status: 'pending' | 'succeeded' | 'failed' | 'partially_refunded' | 'refunded'
  amount: number
  refundedAmount: number
  currency: string
  paidAt: string | null
  failureReason: string | null
  items: { reference: string; name: string; amount: number; refunded: boolean }[]
  refunds: { amount: number; reason: 'late_payment' | 'attendee_cancelled' | 'organizer'; status: 'pending' | 'succeeded' | 'failed'; completedAt: string | null }[]
  createdAt: string
}
export type MoneySummary = { currency: string; collected: number; refunded: number; net: number; payments: number }

/** POST .../gate-pass 201 (docs/api/check-in.md#gate-pass): lets this scanner check people in at the check-in service */
export type GatePass = { token: string; expiresAt: string; checkInUrl: string; event: { id: number; title: string } }

/** Check-in service POST /v1/check-ins 201 (docs/api/check-in.md#check-in) */
export type CheckInResult = {
  data: { reference: string; name: string; company: string | null; ticketType: string; seat: string | null; guestOf: string | null; gate: string | null; method: 'scan' | 'manual'; checkedInAt: string }
  totals: CheckInTotals
}
export type CheckInTotals = { checkedIn: number; expected: number }

/** GET check-ins (docs/api/check-in.md#dashboard) */
export type CheckInDashboard = {
  isOpen: boolean
  totals: CheckInTotals
  byTicketType: { name: string; expected: number; checkedIn: number }[]
  byGate: Record<string, number>
  recent: { reference: string; name: string; ticketType: string; gate: string | null; method: string; scannedBy: string | null; checkedInAt: string }[]
}

/** Broadcast on presence-check-ins.{eventId} as "attendee.checked-in" */
export type AttendeeCheckedIn = { reference: string; name: string; company: string | null; ticketType: string; gate: string | null; checkedInAt: string; totals: CheckInTotals }
