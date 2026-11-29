import type { SeatingMode } from '@/features/events/types'

export type RegistrationStatus = 'pending_approval' | 'awaiting_payment' | 'confirmed' | 'rejected' | 'expired' | 'cancelled'

/** GET /registrations/{reference} (docs/api/registrations.md). Prices in minor units. */
export type Registration = {
  reference: string
  status: RegistrationStatus
  attendee: { name: string; email: string | null; phone: string | null; company: string | null; jobTitle: string | null }
  event: { title: string; slug: string; startsAt: string; endsAt: string; refundDeadline: string | null; timezone: string; seatingMode: SeatingMode }
  ticketType: { name: string; price: number; currency: string }
  guests?: { reference: string; name: string; email: string | null; status: RegistrationStatus }[]
  expiresAt: string | null
  confirmedAt: string | null
  manageToken?: string
  createdAt: string
}

export type Payment = {
  id: number
  gateway: string
  status: 'pending' | 'succeeded' | 'failed' | 'partially_refunded' | 'refunded'
  amount: number
  currency: string
  checkoutUrl?: string
}

export type Badge = {
  reference: string
  name: string
  company: string | null
  jobTitle: string | null
  ticketType: string
  seat: { section: string; label: string } | null
  guestOf: string | null
  event: { title: string; startsAt: string; timezone: string; venue: string }
  qr: { payload: string; svg: string }
}

/** Where to come back after a provider's hosted checkout (it only knows the payment id). */
export const pendingCheckout = {
  key: 'ticketat.checkout',
  save(reference: string, token: string): void {
    try {
      sessionStorage.setItem(this.key, JSON.stringify({ reference, token }))
    } catch {
      // The success page then asks the attendee to use the email link
    }
  },
  take(): { reference: string; token: string } | null {
    try {
      const value = sessionStorage.getItem(this.key)
      sessionStorage.removeItem(this.key)

      return value ? (JSON.parse(value) as { reference: string; token: string }) : null
    } catch {
      return null
    }
  },
}

export function registrationPath(reference: string, token: string): string {
  return `/registrations/${reference}?token=${encodeURIComponent(token)}`
}
