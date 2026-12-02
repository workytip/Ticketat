/** Shapes of the platform admin API (docs/api/admin.md). Amounts are minor units. */
export type AdminOverview = {
  totals: { users: number; organizations: number; events: number; publishedEvents: number; registrations: number; confirmedRegistrations: number; checkIns: number }
  money: { gateway: string; currency: string; payments: number; collected: number; refunded: number; net: number }[]
  health: {
    failedRefunds: number
    stuckRefunds: number
    unpublishedEvents: number
    oldestUnpublishedAt: string | null
    checkIn: { status: string; lag: number | null }
  }
}

export type AdminOrganization = { id: number; name: string; slug: string; members: number; events: number; venues: number; createdAt: string }
export type AdminUser = { id: number; name: string; email: string; isAdmin: boolean; organizations: number; createdAt: string }
export type AdminEvent = {
  id: number; title: string; slug: string; status: 'draft' | 'published'; accessMode: string; seatingMode: string
  organization: { name: string | null; slug: string | null }; registrations: number; checkIns: number; startsAt: string
}
export type AdminPayment = {
  id: number; gateway: string; status: string; amount: number; refundedAmount: number; currency: string
  event: string | null; organization: string | null; failureReason: string | null; paidAt: string | null; createdAt: string
}
