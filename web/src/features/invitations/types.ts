import type { SeatingMode } from '@/features/events/types'

/** GET /invitations/{token} (docs/api/invitations.md#view-an-invitation) */
export type PublicInvitation = {
  status: 'pending' | 'accepted' | 'declined' | 'revoked' | 'expired'
  name: string | null
  email: string
  guestAllowance: number
  expiresAt: string
  event: {
    title: string
    description: string | null
    seatingMode: SeatingMode
    startsAt: string
    endsAt: string
    timezone: string
    organizer: string
    venue: { name: string; address: string | null; city: string }
  }
  ticketType: { name: string; price: number; currency: string }
  guestTicketType: { name: string }
  registrationReference: string | null
}
