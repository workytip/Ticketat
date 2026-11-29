import { useQuery } from '@tanstack/react-query'
import { Plus } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Link } from 'react-router'
import { Alert } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { currentLanguage } from '@/i18n'
import { api } from '@/lib/api'
import { formatEventDate } from '@/lib/format'
import { useOrganization } from '../organization-context'
import { dashboardKeys } from '../queries'
import { canManage, type OrganizerEvent } from '../types'
import { EventStatus } from './EventStatus'

/** All the organization's events, drafts included, by start time. */
export function OrganizerEventsPage() {
  const { t } = useTranslation()
  const organization = useOrganization()
  const language = currentLanguage()
  const events = useQuery({
    queryKey: dashboardKeys.events(organization.slug),
    queryFn: async ({ signal }) => (await api<{ data: OrganizerEvent[] }>(`/organizations/${organization.slug}/events`, { signal })).data,
  })

  return (
    <div className="space-y-6">
      <div className="flex flex-wrap items-center justify-between gap-4">
        <h1 className="font-serif text-3xl">{t('dashboard.events')}</h1>
        {canManage(organization) && <Button asChild variant="gold"><Link to="new"><Plus className="size-4" aria-hidden />{t('eventsAdmin.new')}</Link></Button>}
      </div>

      {events.isPending ? (
        <div className="h-40 animate-pulse rounded-[var(--radius-card)] bg-[var(--border)]" aria-busy="true" />
      ) : events.isError ? (
        <Alert>{t('errors.generic')}</Alert>
      ) : events.data.length === 0 ? (
        <p className="rounded-[var(--radius-card)] border border-dashed border-[var(--border)] p-10 text-center text-[var(--muted)]">{t('eventsAdmin.empty')}</p>
      ) : (
        <ul className="divide-y divide-[var(--border)] rounded-[var(--radius-card)] border border-[var(--border)] bg-[var(--surface)]">
          {events.data.map((event) => (
            <li key={event.id}>
              <Link to={String(event.id)} className="flex flex-wrap items-center gap-x-4 gap-y-1 p-5 hover:bg-[var(--background)]">
                <span className="min-w-0 flex-1">
                  <span className="block truncate font-medium">{event.title}</span>
                  <span className="block text-sm text-[var(--muted)]">{formatEventDate(event.startsAt, event.timezone, language)} · {event.venue.name}</span>
                </span>
                <span className="text-sm text-[var(--muted)]">{t('eventsAdmin.ticketTypeCount', { count: event.ticketTypeCount ?? 0 })}</span>
                <EventStatus event={event} />
              </Link>
            </li>
          ))}
        </ul>
      )}
    </div>
  )
}
