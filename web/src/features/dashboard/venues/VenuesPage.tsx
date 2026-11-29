import { useQuery } from '@tanstack/react-query'
import { MapPin, Plus } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Link } from 'react-router'
import { Alert } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { useOrganization } from '../organization-context'
import { dashboardKeys, fetchVenues } from '../queries'
import { canManage } from '../types'

export function VenuesPage() {
  const { t } = useTranslation()
  const organization = useOrganization()
  const venues = useQuery({ queryKey: dashboardKeys.venues(organization.slug), queryFn: ({ signal }) => fetchVenues(organization.slug, signal) })

  return (
    <div className="space-y-6">
      <div className="flex flex-wrap items-center justify-between gap-4">
        <h1 className="font-serif text-3xl">{t('dashboard.venues')}</h1>
        {canManage(organization) && (
          <Button asChild variant="gold"><Link to="new"><Plus className="size-4" aria-hidden />{t('venues.new')}</Link></Button>
        )}
      </div>

      {venues.isPending ? (
        <div className="h-40 animate-pulse rounded-[var(--radius-card)] bg-[var(--border)]" aria-busy="true" />
      ) : venues.isError ? (
        <Alert>{t('errors.generic')}</Alert>
      ) : venues.data.length === 0 ? (
        <p className="rounded-[var(--radius-card)] border border-dashed border-[var(--border)] p-10 text-center text-[var(--muted)]">{t('venues.empty')}</p>
      ) : (
        <ul className="grid gap-4 sm:grid-cols-2">
          {venues.data.map((venue) => (
            <li key={venue.id}>
              <Link to={String(venue.id)} className="block space-y-2 rounded-[var(--radius-card)] border border-[var(--border)] bg-[var(--surface)] p-5 hover:border-gold-500">
                <p className="font-serif text-xl">{venue.name}</p>
                <p className="flex items-center gap-1.5 text-sm text-[var(--muted)]"><MapPin className="size-4" aria-hidden />{[venue.address, venue.city].filter(Boolean).join(', ')}</p>
                <p className="text-sm">{t('venues.seatCount', { count: venue.seatCount })}</p>
              </Link>
            </li>
          ))}
        </ul>
      )}
    </div>
  )
}
