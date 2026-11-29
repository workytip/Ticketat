import { useOutletContext } from 'react-router'
import type { Organization } from './types'

/** The organization of the current dashboard page (provided by OrganizationLayout). */
export function useOrganization(): Organization {
  return useOutletContext<Organization>()
}
