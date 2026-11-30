import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { ArrowLeft, ExternalLink, Rocket } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Link, NavLink, Outlet, useParams } from 'react-router'
import { Alert } from '@/components/ui/alert'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { currentLanguage } from '@/i18n'
import { api, ApiError, type Paginated } from '@/lib/api'
import { formatEventDate } from '@/lib/format'
import { cn } from '@/lib/utils'
import { EventContext, useOrganization } from '../organization-context'
import { dashboardKeys, fetchEvent } from '../queries'
import { canManage, type OrganizerEvent } from '../types'
import { EventStatus } from './EventStatus'

/**
 * One event in the dashboard: header (status, publish) and tabs. Tabs follow the user's
 * role, like the API: staff see attendees and seating, owners and managers everything.
 */
export function EventLayout() {
  const { eventId = '' } = useParams()
  const { t } = useTranslation()
  const organization = useOrganization()
  const language = currentLanguage()
  const queryClient = useQueryClient()
  const key = dashboardKeys.event(organization.slug, eventId)
  const event = useQuery({ queryKey: key, queryFn: ({ signal }) => fetchEvent(organization.slug, eventId, signal) })
  const manager = canManage(organization)

  // Only the total matters: perPage=1 keeps it cheap
  const pending = useQuery({
    queryKey: [...dashboardKeys.registrations(organization.slug, eventId), 'pending-count'],
    queryFn: async ({ signal }) => (await api<Paginated<unknown>>(`/organizations/${organization.slug}/events/${eventId}/registrations`, { query: { status: 'pending_approval', perPage: 1 }, signal })).meta.total,
    enabled: event.data?.status === 'published',
  })

  const publish = useMutation({
    mutationFn: async () => (await api<{ data: OrganizerEvent }>(`/organizations/${organization.slug}/events/${eventId}/publish`, { method: 'POST' })).data,
    onSuccess: (data) => {
      queryClient.setQueryData(key, data)
      void queryClient.invalidateQueries({ queryKey: dashboardKeys.events(organization.slug), exact: true })
    },
  })

  if (event.isPending) return <div className="h-64 animate-pulse rounded-[var(--radius-card)] bg-[var(--border)]" aria-busy="true" />
  if (event.isError) return <Alert>{event.error instanceof ApiError && event.error.status === 404 ? t('eventsAdmin.notFound') : t('errors.generic')}</Alert>

  const e = event.data
  const published = e.status === 'published'
  // 422 from publish: { message, reasons: [...] }
  const reasons = publish.error instanceof ApiError ? ((publish.error.body as { reasons?: string[] } | null)?.reasons ?? []) : []
  const tab = ({ isActive }: { isActive: boolean }) =>
    cn('-mb-px flex items-center gap-2 whitespace-nowrap border-b-2 px-3 py-2 text-sm', isActive ? 'border-gold-500 font-medium' : 'border-transparent text-[var(--muted)] hover:text-[var(--foreground)]')
  const tabs = [
    { to: '.', label: t('eventTabs.setup'), end: true, show: true },
    { to: 'attendees', label: t('eventTabs.attendees'), count: pending.data, show: published },
    { to: 'invitations', label: t('eventTabs.invitations'), show: published && manager },
    { to: 'seating', label: t('eventTabs.seating'), show: published && e.seatingMode !== 'open' },
    { to: 'payments', label: t('eventTabs.payments'), show: published && manager },
    { to: 'check-in', label: t('eventTabs.checkIn'), show: published },
  ].filter((item) => item.show)

  return (
    <div className="space-y-6">
      <header className="space-y-3">
        <Link to=".." relative="path" className="inline-flex items-center gap-1 text-sm text-[var(--muted)] hover:text-gold-600">
          <ArrowLeft className="size-4 rtl:rotate-180" aria-hidden />{t('dashboard.events')}
        </Link>
        <div className="flex flex-wrap items-start justify-between gap-4">
          <div className="space-y-2">
            <h1 className="font-serif text-3xl">{e.title}</h1>
            <p className="text-sm text-[var(--muted)]">{formatEventDate(e.startsAt, e.timezone, language)} · {e.venue.name}</p>
            <div className="flex flex-wrap gap-2">
              <EventStatus event={e} />
              <Badge>{t(`eventsAdmin.accessMode.${e.accessMode}`)}</Badge>
              <Badge>{t(`eventsAdmin.seatingMode.${e.seatingMode}`)}</Badge>
            </div>
          </div>
          <div className="flex flex-wrap gap-2">
            {published && e.accessMode === 'public' && (
              <Button asChild variant="outline"><Link to={`/events/${e.slug}`}><ExternalLink className="size-4" aria-hidden />{t('eventsAdmin.publicPage')}</Link></Button>
            )}
            {manager && !published && (
              <Button variant="gold" disabled={publish.isPending} onClick={() => publish.mutate()}>
                <Rocket className="size-4" aria-hidden />{t('eventsAdmin.publish')}
              </Button>
            )}
          </div>
        </div>
      </header>

      {publish.isSuccess && <Alert tone="success">{t('eventsAdmin.published')}</Alert>}
      {publish.error instanceof ApiError && (
        <Alert>
          {publish.error.isNetworkError ? t('errors.network') : publish.error.message}
          {reasons.length > 0 && <ul className="mt-2 list-disc space-y-1 ps-5">{reasons.map((reason) => <li key={reason}>{reason}</li>)}</ul>}
        </Alert>
      )}

      {tabs.length > 1 && (
        <nav aria-label={t('eventTabs.label')} className="flex overflow-x-auto border-b border-[var(--border)]">
          {tabs.map((item) => (
            <NavLink key={item.to} to={item.to} end={item.end} className={tab}>
              {item.label}
              {item.count ? <Badge tone="gold" aria-label={t('eventTabs.pending', { count: item.count })}>{item.count}</Badge> : null}
            </NavLink>
          ))}
        </nav>
      )}

      <EventContext value={e}>
        <Outlet />
      </EventContext>
    </div>
  )
}
