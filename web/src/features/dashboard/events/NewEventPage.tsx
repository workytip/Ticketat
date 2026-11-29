import { useQueryClient } from '@tanstack/react-query'
import { useTranslation } from 'react-i18next'
import { useNavigate } from 'react-router'
import { api } from '@/lib/api'
import { useOrganization } from '../organization-context'
import { dashboardKeys } from '../queries'
import type { OrganizerEvent } from '../types'
import { EventForm } from './EventForm'

export function NewEventPage() {
  const { t } = useTranslation()
  const organization = useOrganization()
  const navigate = useNavigate()
  const queryClient = useQueryClient()

  return (
    <div className="space-y-6">
      <div>
        <h1 className="font-serif text-3xl">{t('eventsAdmin.new')}</h1>
        <p className="text-[var(--muted)]">{t('eventsAdmin.newHelp')}</p>
      </div>
      <EventForm
        submitLabel={t('eventsAdmin.createDraft')}
        onSubmit={async (body) => {
          const { data } = await api<{ data: OrganizerEvent }>(`/organizations/${organization.slug}/events`, { method: 'POST', body })
          queryClient.setQueryData(dashboardKeys.event(organization.slug, data.id), data)
          void queryClient.invalidateQueries({ queryKey: dashboardKeys.events(organization.slug), exact: true })
          navigate(`../${data.id}`, { relative: 'path' })
        }}
      />
    </div>
  )
}
