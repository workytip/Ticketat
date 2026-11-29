import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { ArrowLeft, ExternalLink, Rocket, Trash2 } from 'lucide-react'
import { useState } from 'react'
import { useTranslation } from 'react-i18next'
import { Link, useNavigate, useParams } from 'react-router'
import { Alert } from '@/components/ui/alert'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardBody } from '@/components/ui/card'
import { currentLanguage } from '@/i18n'
import { api, ApiError } from '@/lib/api'
import { formatEventDate } from '@/lib/format'
import { useOrganization } from '../organization-context'
import { dashboardKeys, fetchEvent } from '../queries'
import { canManage, type OrganizerEvent } from '../types'
import { EventForm } from './EventForm'
import { EventStatus } from './EventStatus'
import { TicketTypes } from './TicketTypes'

/**
 * One event in the dashboard: ticket types, details, publishing and deleting drafts.
 * Publishing explains every missing requirement at once (the API returns them all).
 */
export function ManageEventPage() {
  const { eventId = '' } = useParams()
  const { t } = useTranslation()
  const organization = useOrganization()
  const language = currentLanguage()
  const navigate = useNavigate()
  const queryClient = useQueryClient()
  const [notice, setNotice] = useState<string | null>(null)
  const [confirmingDelete, setConfirmingDelete] = useState(false)
  const key = dashboardKeys.event(organization.slug, eventId)
  const event = useQuery({ queryKey: key, queryFn: ({ signal }) => fetchEvent(organization.slug, eventId, signal) })
  const editable = canManage(organization)
  const refreshList = () => queryClient.invalidateQueries({ queryKey: dashboardKeys.events(organization.slug), exact: true })

  const publish = useMutation({
    mutationFn: async () => (await api<{ data: OrganizerEvent }>(`/organizations/${organization.slug}/events/${eventId}/publish`, { method: 'POST' })).data,
    onSuccess: (data) => {
      queryClient.setQueryData(key, data)
      void refreshList()
      setNotice(t('eventsAdmin.published'))
    },
  })

  const remove = useMutation({
    mutationFn: () => api(`/organizations/${organization.slug}/events/${eventId}`, { method: 'DELETE' }),
    onSuccess: async () => {
      queryClient.removeQueries({ queryKey: key })
      await refreshList()
      navigate('..', { relative: 'path' })
    },
  })

  if (event.isPending) return <div className="h-64 animate-pulse rounded-[var(--radius-card)] bg-[var(--border)]" aria-busy="true" />
  if (event.isError) return <Alert>{event.error instanceof ApiError && event.error.status === 404 ? t('eventsAdmin.notFound') : t('errors.generic')}</Alert>

  const e = event.data
  const draft = e.status === 'draft'
  // 422 from publish: { message, reasons: [...] }
  const reasons = publish.error instanceof ApiError ? ((publish.error.body as { reasons?: string[] } | null)?.reasons ?? []) : []
  const actionError = (publish.error ?? remove.error) as ApiError | null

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
            {e.status === 'published' && e.accessMode === 'public' && (
              <Button asChild variant="outline"><Link to={`/events/${e.slug}`}><ExternalLink className="size-4" aria-hidden />{t('eventsAdmin.publicPage')}</Link></Button>
            )}
            {editable && draft && (
              <Button variant="gold" disabled={publish.isPending} onClick={() => { setNotice(null); publish.mutate() }}>
                <Rocket className="size-4" aria-hidden />{t('eventsAdmin.publish')}
              </Button>
            )}
          </div>
        </div>
      </header>

      {notice && <Alert tone="success">{notice}</Alert>}
      {actionError && (
        <Alert>
          {actionError.isNetworkError ? t('errors.network') : actionError.message}
          {reasons.length > 0 && <ul className="mt-2 list-disc space-y-1 ps-5">{reasons.map((reason) => <li key={reason}>{reason}</li>)}</ul>}
        </Alert>
      )}

      <Card>
        <CardBody className="space-y-4 p-6">
          <div>
            <h2 className="font-serif text-xl">{t('ticketTypes.title')}</h2>
            <p className="text-sm text-[var(--muted)]">{t(e.seatingMode === 'open' ? 'ticketTypes.helpOpen' : 'ticketTypes.helpSeated')}</p>
          </div>
          <TicketTypes event={e} editable={editable} />
        </CardBody>
      </Card>

      {editable && (
        <Card>
          <CardBody className="space-y-4 p-6">
            <h2 className="font-serif text-xl">{t('eventsAdmin.details')}</h2>
            <EventForm
              key={e.status}
              event={e}
              submitLabel={t('dashboard.save')}
              onSubmit={async (body) => {
                setNotice(null)
                await api(`/organizations/${organization.slug}/events/${e.id}`, { method: 'PATCH', body })
                await Promise.all([queryClient.invalidateQueries({ queryKey: key, exact: true }), refreshList()])
                setNotice(t('dashboard.saved'))
              }}
            />
          </CardBody>
        </Card>
      )}

      {editable && draft && (
        <div className="flex justify-end">
          {confirmingDelete ? (
            <div role="alertdialog" aria-labelledby="delete-event" className="w-full space-y-3 rounded-lg border border-[var(--danger)]/30 p-4">
              <p id="delete-event">{t('eventsAdmin.confirmDelete', { title: e.title })}</p>
              <div className="flex gap-3">
                <Button className="bg-[var(--danger)]" disabled={remove.isPending} onClick={() => remove.mutate()}>{t('eventsAdmin.delete')}</Button>
                <Button variant="ghost" onClick={() => setConfirmingDelete(false)}>{t('dashboard.keep')}</Button>
              </div>
            </div>
          ) : (
            <Button variant="ghost" className="text-[var(--danger)]" onClick={() => setConfirmingDelete(true)}><Trash2 className="size-4" aria-hidden />{t('eventsAdmin.delete')}</Button>
          )}
        </div>
      )}
    </div>
  )
}
