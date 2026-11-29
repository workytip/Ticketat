import { useQuery } from '@tanstack/react-query'
import { ArrowLeft, Building, CalendarDays } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Link, NavLink, Outlet, useParams } from 'react-router'
import { Alert } from '@/components/ui/alert'
import { Badge } from '@/components/ui/badge'
import { ApiError } from '@/lib/api'
import { cn } from '@/lib/utils'
import { OrganizationContext } from './organization-context'
import { dashboardKeys, fetchOrganization } from './queries'

/**
 * Shell of one organization's dashboard (/dashboard/{slug}/...): side navigation and the
 * organization (with the user's role) for every page below it.
 */
export function OrganizationLayout() {
  const { organization: slug = '' } = useParams()
  const { t } = useTranslation()
  const organization = useQuery({ queryKey: dashboardKeys.organization(slug), queryFn: ({ signal }) => fetchOrganization(slug, signal) })

  if (organization.isPending) return <div className="h-64 animate-pulse rounded-[var(--radius-card)] bg-[var(--border)]" aria-busy="true" />
  if (organization.isError) {
    // The API answers 404 to non-members too, so this never reveals that an organization exists
    return <Alert>{organization.error instanceof ApiError && organization.error.status === 404 ? t('dashboard.organizationNotFound') : t('errors.generic')}</Alert>
  }

  const org = organization.data
  const link = ({ isActive }: { isActive: boolean }) =>
    cn('flex items-center gap-2 whitespace-nowrap rounded-lg px-3 py-2 text-sm', isActive ? 'bg-navy-800 text-white dark:bg-navy-700' : 'hover:bg-[var(--border)]')

  return (
    <div className="grid gap-8 lg:grid-cols-[220px_1fr]">
      <aside className="space-y-4">
        <div className="space-y-1">
          <Link to="/dashboard" className="inline-flex items-center gap-1 text-xs text-[var(--muted)] hover:text-gold-600">
            <ArrowLeft className="size-3 rtl:rotate-180" aria-hidden />{t('dashboard.allOrganizations')}
          </Link>
          <p className="font-serif text-xl">{org.name}</p>
          <Badge tone={org.role === 'owner' ? 'gold' : 'neutral'}>{t(`dashboard.roles.${org.role}`)}</Badge>
        </div>
        <nav aria-label={t('dashboard.navigation')} className="flex gap-1 overflow-x-auto lg:flex-col">
          <NavLink to="events" className={link}><CalendarDays className="size-4" aria-hidden />{t('dashboard.events')}</NavLink>
          <NavLink to="venues" className={link}><Building className="size-4" aria-hidden />{t('dashboard.venues')}</NavLink>
        </nav>
      </aside>
      <section className="min-w-0">
        <OrganizationContext value={org}>
          <Outlet />
        </OrganizationContext>
      </section>
    </div>
  )
}
