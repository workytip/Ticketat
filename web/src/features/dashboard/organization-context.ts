import { createContext, use } from 'react'
import type { Organization, OrganizerEvent } from './types'

/**
 * React contexts rather than router outlet context: dashboard layouts are nested
 * (organization → event), and an outlet context only reaches the nearest level.
 */
export const OrganizationContext = createContext<Organization | null>(null)
export const EventContext = createContext<OrganizerEvent | null>(null)

/** The organization of the current dashboard page (provided by OrganizationLayout). */
export function useOrganization(): Organization {
  const organization = use(OrganizationContext)
  if (!organization) throw new Error('useOrganization must be used inside OrganizationLayout')

  return organization
}

/** The event of the current event tab (provided by EventLayout). */
export function useEvent(): OrganizerEvent {
  const event = use(EventContext)
  if (!event) throw new Error('useEvent must be used inside EventLayout')

  return event
}
