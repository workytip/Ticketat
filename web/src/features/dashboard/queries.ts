import { api } from '@/lib/api'
import type { Organization, OrganizerEvent, Venue } from './types'

/** Query keys and fetchers shared by dashboard pages, so mutations can update the same cache entries. */
export const dashboardKeys = {
  organizations: ['organizations'] as const,
  organization: (slug: string) => ['organizations', slug] as const,
  venues: (slug: string) => ['organizations', slug, 'venues'] as const,
  venue: (slug: string, id: number | string) => ['organizations', slug, 'venues', String(id)] as const,
  events: (slug: string) => ['organizations', slug, 'events'] as const,
  event: (slug: string, id: number | string) => ['organizations', slug, 'events', String(id)] as const,
  registrations: (slug: string, eventId: number | string) => ['organizations', slug, 'events', String(eventId), 'registrations'] as const,
  invitations: (slug: string, eventId: number | string) => ['organizations', slug, 'events', String(eventId), 'invitations'] as const,
  seatMap: (slug: string, eventId: number | string) => ['organizations', slug, 'events', String(eventId), 'seat-map'] as const,
  payments: (slug: string, eventId: number | string) => ['organizations', slug, 'events', String(eventId), 'payments'] as const,
}

export const fetchVenues = async (slug: string, signal?: AbortSignal) => (await api<{ data: Venue[] }>(`/organizations/${slug}/venues`, { signal })).data
export const fetchVenue = async (slug: string, id: number | string, signal?: AbortSignal) => (await api<{ data: Venue }>(`/organizations/${slug}/venues/${id}`, { signal })).data
export const fetchEvent = async (slug: string, id: number | string, signal?: AbortSignal) => (await api<{ data: OrganizerEvent }>(`/organizations/${slug}/events/${id}`, { signal })).data
export const fetchOrganization = async (slug: string, signal?: AbortSignal) => (await api<{ data: Organization }>(`/organizations/${slug}`, { signal })).data
