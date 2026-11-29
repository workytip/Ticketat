import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Check, RotateCcw, Search, X } from 'lucide-react'
import { useState } from 'react'
import { useTranslation } from 'react-i18next'
import { Pagination } from '@/components/pagination'
import { Alert } from '@/components/ui/alert'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Select } from '@/components/ui/select'
import type { RegistrationStatus } from '@/features/registration/types'
import { currentLanguage } from '@/i18n'
import { api, ApiError, type Paginated } from '@/lib/api'
import { formatEventDate } from '@/lib/format'
import { useUrlFilters } from '@/lib/use-url-filters'
import { useEvent, useOrganization } from '../organization-context'
import { dashboardKeys } from '../queries'
import { canManage, type OrganizerRegistration } from '../types'

const STATUSES: RegistrationStatus[] = ['pending_approval', 'awaiting_payment', 'confirmed', 'rejected', 'expired', 'cancelled']
const tones: Record<RegistrationStatus, 'gold' | 'success' | 'neutral'> = {
  pending_approval: 'gold', awaiting_payment: 'gold', confirmed: 'success', rejected: 'neutral', expired: 'neutral', cancelled: 'neutral',
}

type Pending = { id: number; action: 'reject' | 'refund' }

/**
 * Everyone registered for the event, with filters in the URL. Owners and managers approve
 * or reject pending registrations and refund paid ones; staff (reception) only look.
 */
export function AttendeesPage() {
  const { t } = useTranslation()
  const organization = useOrganization()
  const event = useEvent()
  const language = currentLanguage()
  const queryClient = useQueryClient()
  const manager = canManage(organization)
  const { values, page, update } = useUrlFilters(['status', 'ticketTypeId', 'search'] as const)
  const [confirming, setConfirming] = useState<Pending | null>(null)
  const [reason, setReason] = useState('')
  const [notice, setNotice] = useState<{ tone: 'success' | 'danger'; text: string } | null>(null)
  const base = `/organizations/${organization.slug}/events/${event.id}/registrations`
  const listKey = dashboardKeys.registrations(organization.slug, event.id)
  const paidTypes = new Set((event.ticketTypes ?? []).filter((type) => type.price > 0).map((type) => type.id))

  const registrations = useQuery({
    queryKey: [...listKey, values, page],
    queryFn: ({ signal }) => api<Paginated<OrganizerRegistration>>(base, { query: { ...values, page, perPage: 25 }, signal }),
    placeholderData: keepPreviousData,
  })

  const act = useMutation({
    mutationFn: ({ id, action, body }: { id: number; action: 'approve' | 'reject' | 'refund'; body?: unknown }) =>
      api<{ data: OrganizerRegistration; message?: string }>(`${base}/${id}/${action}`, { method: 'POST', body }),
    onSuccess: (response, { action }) => {
      setConfirming(null)
      setReason('')
      setNotice({ tone: 'success', text: response.message ?? t(`attendees.done.${action}`, { name: response.data.name }) })
      // Every page, filter and the pending count of the tab
      void queryClient.invalidateQueries({ queryKey: listKey })
      if (action === 'refund') void queryClient.invalidateQueries({ queryKey: dashboardKeys.payments(organization.slug, event.id) })
    },
    onError: (error) => setNotice({ tone: 'danger', text: error instanceof ApiError && !error.isNetworkError ? error.message : t('errors.network') }),
  })

  return (
    <div className="space-y-5">
      <form
        role="search"
        className="grid gap-3 sm:grid-cols-[1fr_180px_180px]"
        onSubmit={(e) => {
          e.preventDefault()
          update({ search: String(new FormData(e.currentTarget).get('search') ?? '') })
        }}
      >
        <div className="relative">
          <Search className="pointer-events-none absolute start-3 top-3 size-4 text-[var(--muted)]" aria-hidden />
          <Input name="search" defaultValue={values.search} className="ps-9" placeholder={t('attendees.search')} aria-label={t('attendees.search')} />
        </div>
        <Select aria-label={t('attendees.status')} value={values.status} onChange={(e) => update({ status: e.target.value })}>
          <option value="">{t('attendees.allStatuses')}</option>
          {STATUSES.map((status) => <option key={status} value={status}>{t(`registration.status.${status}`)}</option>)}
        </Select>
        <Select aria-label={t('attendees.ticketType')} value={values.ticketTypeId} onChange={(e) => update({ ticketTypeId: e.target.value })}>
          <option value="">{t('attendees.allTickets')}</option>
          {event.ticketTypes?.map((type) => <option key={type.id} value={type.id}>{type.name}</option>)}
        </Select>
      </form>

      {notice && <Alert tone={notice.tone}>{notice.text}</Alert>}

      {registrations.isPending ? (
        <div className="h-48 animate-pulse rounded-[var(--radius-card)] bg-[var(--border)]" aria-busy="true" />
      ) : registrations.isError ? (
        <Alert>{t('errors.generic')}</Alert>
      ) : registrations.data.data.length === 0 ? (
        <p className="rounded-[var(--radius-card)] border border-dashed border-[var(--border)] p-10 text-center text-[var(--muted)]">{t('attendees.empty')}</p>
      ) : (
        <>
          <p className="text-sm text-[var(--muted)]" aria-live="polite">{t('attendees.total', { count: registrations.data.meta.total })}</p>
          <ul className="divide-y divide-[var(--border)] rounded-[var(--radius-card)] border border-[var(--border)] bg-[var(--surface)]">
            {registrations.data.data.map((r) => {
              const refundable = manager && paidTypes.has(r.ticketType.id) && ['confirmed', 'cancelled'].includes(r.status)
              const isConfirming = confirming?.id === r.id

              return (
                <li key={r.id} className="space-y-3 p-4">
                  <div className="flex flex-wrap items-start gap-x-4 gap-y-2">
                    <div className="min-w-0 flex-1">
                      <p className="font-medium">{r.name} <span dir="ltr" className="ms-1 whitespace-nowrap font-mono text-xs text-[var(--muted)]">{r.reference}</span></p>
                      <p className="truncate text-sm text-[var(--muted)]">{[r.email, r.company, r.jobTitle].filter(Boolean).join(' · ')}</p>
                      <p className="mt-1 flex flex-wrap gap-x-3 text-xs text-[var(--muted)]">
                        <span>{r.ticketType.name}</span>
                        {r.source !== 'public' && <span>{r.guestOf ? t('attendees.guestOf', { reference: r.guestOf }) : t(`attendees.source.${r.source}`)}</span>}
                        {r.seat && <span>{t('attendees.seat', { seat: r.seat })}</span>}
                        {r.checkedInAt && <span className="text-[var(--success)]">{t('attendees.checkedIn', { time: formatEventDate(r.checkedInAt, event.timezone, language) })}</span>}
                        {r.rejectionReason && <span>{t('attendees.reason', { reason: r.rejectionReason })}</span>}
                      </p>
                    </div>
                    <Badge tone={tones[r.status]}>{t(`registration.status.${r.status}`)}</Badge>
                    {manager && !isConfirming && (
                      <div className="flex gap-2">
                        {r.status === 'pending_approval' && (
                          <>
                            <Button size="sm" disabled={act.isPending} onClick={() => { setNotice(null); act.mutate({ id: r.id, action: 'approve' }) }} aria-label={t('attendees.approveName', { name: r.name })}>
                              <Check className="size-4" aria-hidden />{t('attendees.approve')}
                            </Button>
                            <Button size="sm" variant="outline" onClick={() => setConfirming({ id: r.id, action: 'reject' })} aria-label={t('attendees.rejectName', { name: r.name })}>
                              <X className="size-4" aria-hidden />{t('attendees.reject')}
                            </Button>
                          </>
                        )}
                        {refundable && (
                          <Button size="sm" variant="outline" onClick={() => setConfirming({ id: r.id, action: 'refund' })} aria-label={t('attendees.refundName', { name: r.name })}>
                            <RotateCcw className="size-4" aria-hidden />{t('attendees.refund')}
                          </Button>
                        )}
                      </div>
                    )}
                  </div>

                  {isConfirming && (
                    <form
                      role="alertdialog"
                      aria-labelledby={`confirm-${r.id}`}
                      className="space-y-3 rounded-lg border border-[var(--border)] bg-[var(--background)] p-3"
                      onSubmit={(e) => {
                        e.preventDefault()
                        setNotice(null)
                        act.mutate({ id: r.id, action: confirming.action, body: confirming.action === 'reject' && reason.trim() ? { reason: reason.trim() } : undefined })
                      }}
                    >
                      <p id={`confirm-${r.id}`} className="text-sm">{t(`attendees.confirm.${confirming.action}`, { name: r.name })}</p>
                      {confirming.action === 'reject' && (
                        <Input value={reason} maxLength={500} onChange={(e) => setReason(e.target.value)} placeholder={t('attendees.reasonPlaceholder')} aria-label={t('attendees.reasonLabel')} />
                      )}
                      <div className="flex gap-2">
                        <Button type="submit" size="sm" className="bg-[var(--danger)]" disabled={act.isPending}>{t(`attendees.${confirming.action}`)}</Button>
                        <Button type="button" size="sm" variant="ghost" onClick={() => { setConfirming(null); setReason('') }}>{t('dashboard.keep')}</Button>
                      </div>
                    </form>
                  )}
                </li>
              )
            })}
          </ul>
          <Pagination page={page} lastPage={registrations.data.meta.lastPage} onChange={(next) => update({ page: next })} />
        </>
      )}
    </div>
  )
}
