import type { AttendeeCheckedIn, CheckInDashboard } from '@/features/dashboard/types'

const RECENT_KEPT = 15

/**
 * Add one live check-in to the dashboard numbers, so the page never refetches per scan.
 * A message seen twice (reconnects) is ignored.
 */
export function applyCheckIn(dashboard: CheckInDashboard, entry: AttendeeCheckedIn): CheckInDashboard {
  if (dashboard.recent.some((r) => r.reference === entry.reference)) return dashboard
  const gate = entry.gate ?? ''

  return {
    ...dashboard,
    totals: entry.totals,
    byTicketType: dashboard.byTicketType.map((type) => (type.name === entry.ticketType ? { ...type, checkedIn: type.checkedIn + 1 } : type)),
    byGate: gate ? { ...dashboard.byGate, [gate]: (dashboard.byGate[gate] ?? 0) + 1 } : dashboard.byGate,
    recent: [{ reference: entry.reference, name: entry.name, ticketType: entry.ticketType, gate: entry.gate, method: 'scan', scannedBy: null, checkedInAt: entry.checkedInAt }, ...dashboard.recent].slice(0, RECENT_KEPT),
  }
}
