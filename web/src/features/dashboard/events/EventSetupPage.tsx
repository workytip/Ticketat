import { useMutation, useQueryClient } from '@tanstack/react-query'
import { Trash2 } from 'lucide-react'
import { useState } from 'react'
import { useTranslation } from 'react-i18next'
import { useNavigate } from 'react-router'
import { Alert } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Card, CardBody } from '@/components/ui/card'
import { api, ApiError } from '@/lib/api'
import { useEvent, useOrganization } from '../organization-context'
import { dashboardKeys } from '../queries'
import { canManage } from '../types'
import { EventForm } from './EventForm'
import { TicketTypes } from './TicketTypes'

/** Setup tab: ticket types, event details, and deleting a draft. */
export function EventSetupPage() {
  const { t } = useTranslation()
  const organization = useOrganization()
  const event = useEvent()
  const navigate = useNavigate()
  const queryClient = useQueryClient()
  const [notice, setNotice] = useState<string | null>(null)
  const [confirmingDelete, setConfirmingDelete] = useState(false)
  const key = dashboardKeys.event(organization.slug, event.id)
  const editable = canManage(organization)
  const refreshList = () => queryClient.invalidateQueries({ queryKey: dashboardKeys.events(organization.slug), exact: true })

  const remove = useMutation({
    mutationFn: () => api(`/organizations/${organization.slug}/events/${event.id}`, { method: 'DELETE' }),
    onSuccess: async () => {
      queryClient.removeQueries({ queryKey: key })
      await refreshList()
      navigate('..', { relative: 'path' })
    },
  })

  return (
    <div className="space-y-6">
      {notice && <Alert tone="success">{notice}</Alert>}
      {remove.error && <Alert>{remove.error instanceof ApiError && !remove.error.isNetworkError ? remove.error.message : t('errors.network')}</Alert>}

      <Card>
        <CardBody className="space-y-4 p-6">
          <div>
            <h2 className="font-serif text-xl">{t('ticketTypes.title')}</h2>
            <p className="text-sm text-[var(--muted)]">{t(event.seatingMode === 'open' ? 'ticketTypes.helpOpen' : 'ticketTypes.helpSeated')}</p>
          </div>
          <TicketTypes event={event} editable={editable} />
        </CardBody>
      </Card>

      {editable && (
        <Card>
          <CardBody className="space-y-4 p-6">
            <h2 className="font-serif text-xl">{t('eventsAdmin.details')}</h2>
            <EventForm
              key={event.status}
              event={event}
              submitLabel={t('dashboard.save')}
              onSubmit={async (body) => {
                setNotice(null)
                await api(`/organizations/${organization.slug}/events/${event.id}`, { method: 'PATCH', body })
                await Promise.all([queryClient.invalidateQueries({ queryKey: key, exact: true }), refreshList()])
                setNotice(t('dashboard.saved'))
              }}
            />
          </CardBody>
        </Card>
      )}

      {editable && event.status === 'draft' && (
        <div className="flex justify-end">
          {confirmingDelete ? (
            <div role="alertdialog" aria-labelledby="delete-event" className="w-full space-y-3 rounded-lg border border-[var(--danger)]/30 p-4">
              <p id="delete-event">{t('eventsAdmin.confirmDelete', { title: event.title })}</p>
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
