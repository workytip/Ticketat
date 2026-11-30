import { useQuery } from '@tanstack/react-query'
import type { GatePass } from '@/features/dashboard/types'
import { api } from '@/lib/api'

/** Passes last a few hours (API config); renewed this often while the API is reachable. */
const RENEW_MS = 30 * 60_000
/** A pass this close to expiring is not used from storage. */
const MARGIN_MS = 60_000

const storageKey = (slug: string, eventId: string) => `ticketat.gatePass.${slug}.${eventId}`

/**
 * The gate pass that lets this scanner check people in at the check-in service (ADR 0007).
 *
 * Kept in sessionStorage too: if the page is reloaded while the API is down, the scanner
 * keeps working with the pass it has, because check-ins do not go through the API.
 */
export function useGatePass(slug: string, eventId: string) {
  return useQuery({
    queryKey: ['gate-pass', slug, eventId],
    queryFn: async () => {
      const pass = (await api<{ data: GatePass }>(`/organizations/${slug}/events/${eventId}/gate-pass`, { method: 'POST' })).data
      write(storageKey(slug, eventId), pass)
      return pass
    },
    // Shown at once, and renewed straight away (updated "long ago")
    initialData: () => read(storageKey(slug, eventId)),
    initialDataUpdatedAt: 0,
    staleTime: RENEW_MS,
    refetchInterval: RENEW_MS,
    refetchOnWindowFocus: false,
  })
}

function read(key: string): GatePass | undefined {
  try {
    const pass = JSON.parse(sessionStorage.getItem(key) ?? 'null') as GatePass | null
    return pass && Date.parse(pass.expiresAt) - Date.now() > MARGIN_MS ? pass : undefined
  } catch {
    return undefined
  }
}

function write(key: string, pass: GatePass) {
  try {
    sessionStorage.setItem(key, JSON.stringify(pass))
  } catch {
    // Without storage the pass lives as long as the page
  }
}
