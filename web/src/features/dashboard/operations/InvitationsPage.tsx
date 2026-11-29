import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Ban, Mail, RefreshCw, Search, Send } from 'lucide-react'
import { useState } from 'react'
import { useTranslation } from 'react-i18next'
import { FormField } from '@/components/form-field'
import { Pagination } from '@/components/pagination'
import { Alert } from '@/components/ui/alert'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardBody } from '@/components/ui/card'
import { Input } from '@/components/ui/input'
import { Select } from '@/components/ui/select'
import { Textarea } from '@/components/ui/textarea'
import { currentLanguage } from '@/i18n'
import { api, ApiError, type Paginated } from '@/lib/api'
import { formatEventDate } from '@/lib/format'
import { wallTimeToUtc } from '@/lib/timezone'
import { useUrlFilters } from '@/lib/use-url-filters'
import { cn } from '@/lib/utils'
import { useEvent, useOrganization } from '../organization-context'
import { dashboardKeys } from '../queries'
import type { Invitation, InvitationStatus } from '../types'
import { parseInvitees } from './parse-invitees'

const STATUSES: InvitationStatus[] = ['pending', 'accepted', 'declined', 'expired', 'revoked']
const tones: Record<InvitationStatus, 'gold' | 'success' | 'neutral'> = { pending: 'gold', accepted: 'success', declined: 'neutral', expired: 'neutral', revoked: 'neutral' }
const MAX_PER_REQUEST = 500

type InvitationList = Paginated<Invitation> & { summary: Record<InvitationStatus, number> }

/** Invitations of an event: send in bulk, follow answers, resend or withdraw. Owners and managers only. */
export function InvitationsPage() {
  const { t } = useTranslation()
  const organization = useOrganization()
  const event = useEvent()
  const language = currentLanguage()
  const queryClient = useQueryClient()
  const { values, page, update } = useUrlFilters(['status', 'search'] as const)
  const [notice, setNotice] = useState<{ tone: 'success' | 'danger'; text: string } | null>(null)
  const [revoking, setRevoking] = useState<number | null>(null)
  const base = `/organizations/${organization.slug}/events/${event.id}/invitations`
  const listKey = dashboardKeys.invitations(organization.slug, event.id)

  const invitations = useQuery({
    queryKey: [...listKey, values, page],
    queryFn: ({ signal }) => api<InvitationList>(base, { query: { ...values, page, perPage: 25 }, signal }),
    placeholderData: keepPreviousData,
  })

  const act = useMutation({
    mutationFn: ({ id, action }: { id: number; action: 'resend' | 'revoke' }) => api<{ data: Invitation; message?: string }>(`${base}/${id}/${action}`, { method: 'POST' }),
    onSuccess: (response, { action }) => {
      setRevoking(null)
      setNotice({ tone: 'success', text: response.message ?? t(`invitationsAdmin.done.${action}`, { email: response.data.email }) })
      void queryClient.invalidateQueries({ queryKey: listKey })
    },
    onError: (error) => setNotice({ tone: 'danger', text: error instanceof ApiError && !error.isNetworkError ? error.message : t('errors.network') }),
  })

  const summary = invitations.data?.summary

  return (
    <div className="space-y-6">
      <SendInvitations onSent={(text) => { setNotice({ tone: 'success', text }); void queryClient.invalidateQueries({ queryKey: listKey }) }} />

      <section className="space-y-4" aria-labelledby="invitations-heading">
        <h2 id="invitations-heading" className="font-serif text-xl">{t('invitationsAdmin.sent')}</h2>

        {summary && (
          <div className="flex flex-wrap gap-2" role="group" aria-label={t('invitationsAdmin.filterByStatus')}>
            <FilterChip active={!values.status} onClick={() => update({ status: '' })} label={t('invitationsAdmin.all')} count={STATUSES.reduce((sum, s) => sum + (summary[s] ?? 0), 0)} />
            {STATUSES.map((status) => (
              <FilterChip key={status} active={values.status === status} onClick={() => update({ status })} label={t(`invitationsAdmin.status.${status}`)} count={summary[status] ?? 0} />
            ))}
          </div>
        )}

        <form role="search" className="relative max-w-md" onSubmit={(e) => { e.preventDefault(); update({ search: String(new FormData(e.currentTarget).get('search') ?? '') }) }}>
          <Search className="pointer-events-none absolute start-3 top-3 size-4 text-[var(--muted)]" aria-hidden />
          <Input name="search" defaultValue={values.search} className="ps-9" placeholder={t('invitationsAdmin.search')} aria-label={t('invitationsAdmin.search')} />
        </form>

        {notice && <Alert tone={notice.tone}>{notice.text}</Alert>}

        {invitations.isPending ? (
          <div className="h-40 animate-pulse rounded-[var(--radius-card)] bg-[var(--border)]" aria-busy="true" />
        ) : invitations.isError ? (
          <Alert>{t('errors.generic')}</Alert>
        ) : invitations.data.data.length === 0 ? (
          <p className="rounded-[var(--radius-card)] border border-dashed border-[var(--border)] p-8 text-center text-[var(--muted)]">{t('invitationsAdmin.empty')}</p>
        ) : (
          <>
            <ul className="divide-y divide-[var(--border)] rounded-[var(--radius-card)] border border-[var(--border)] bg-[var(--surface)]">
              {invitations.data.data.map((invitation) => (
                <li key={invitation.id} className="space-y-3 p-4">
                  <div className="flex flex-wrap items-center gap-x-4 gap-y-2">
                    <div className="min-w-0 flex-1">
                      <p className="font-medium">{invitation.name ?? invitation.email}</p>
                      <p className="text-sm text-[var(--muted)]">
                        {invitation.name && <span dir="ltr">{invitation.email} · </span>}
                        {t('invitationsAdmin.guests', { count: invitation.guestAllowance })}
                        {invitation.sentAt && ` · ${t('invitationsAdmin.sentAt', { date: formatEventDate(invitation.sentAt, event.timezone, language) })}`}
                        {invitation.registrationReference && <span dir="ltr" className="ms-1 font-mono text-xs"> · {invitation.registrationReference}</span>}
                      </p>
                    </div>
                    <Badge tone={tones[invitation.status]}>{t(`invitationsAdmin.status.${invitation.status}`)}</Badge>
                    {invitation.status === 'pending' && revoking !== invitation.id && (
                      <div className="flex gap-2">
                        <Button size="sm" variant="outline" disabled={act.isPending} onClick={() => { setNotice(null); act.mutate({ id: invitation.id, action: 'resend' }) }} aria-label={t('invitationsAdmin.resendTo', { email: invitation.email })}>
                          <RefreshCw className="size-4" aria-hidden />{t('invitationsAdmin.resend')}
                        </Button>
                        <Button size="sm" variant="ghost" onClick={() => setRevoking(invitation.id)} aria-label={t('invitationsAdmin.revokeFor', { email: invitation.email })}>
                          <Ban className="size-4" aria-hidden />{t('invitationsAdmin.revoke')}
                        </Button>
                      </div>
                    )}
                  </div>
                  {revoking === invitation.id && (
                    <div role="alertdialog" aria-labelledby={`revoke-${invitation.id}`} className="space-y-3 rounded-lg border border-[var(--border)] bg-[var(--background)] p-3">
                      <p id={`revoke-${invitation.id}`} className="text-sm">{t('invitationsAdmin.confirmRevoke', { email: invitation.email })}</p>
                      <div className="flex gap-2">
                        <Button size="sm" className="bg-[var(--danger)]" disabled={act.isPending} onClick={() => { setNotice(null); act.mutate({ id: invitation.id, action: 'revoke' }) }}>{t('invitationsAdmin.revoke')}</Button>
                        <Button size="sm" variant="ghost" onClick={() => setRevoking(null)}>{t('dashboard.keep')}</Button>
                      </div>
                    </div>
                  )}
                </li>
              ))}
            </ul>
            <Pagination page={page} lastPage={invitations.data.meta.lastPage} onChange={(next) => update({ page: next })} />
          </>
        )}
      </section>
    </div>
  )
}

function FilterChip({ active, onClick, label, count }: { active: boolean; onClick: () => void; label: string; count: number }) {
  return (
    <button
      type="button"
      aria-pressed={active}
      onClick={onClick}
      className={cn('rounded-full border px-3 py-1 text-sm transition-colors', active ? 'border-navy-800 bg-navy-800 text-white dark:border-gold-400 dark:bg-gold-400 dark:text-navy-950' : 'border-[var(--border)] hover:border-gold-400')}
    >
      {label} <span className="ms-1 opacity-70">{count}</span>
    </button>
  )
}

/**
 * Bulk sending: paste one person per line, pick the ticket types and guests. People already
 * invited are skipped by the API (with the reason) instead of failing the whole batch.
 */
function SendInvitations({ onSent }: { onSent: (message: string) => void }) {
  const { t } = useTranslation()
  const organization = useOrganization()
  const event = useEvent()
  const ticketTypes = event.ticketTypes ?? []
  const [list, setList] = useState('')
  const [ticketTypeId, setTicketTypeId] = useState(ticketTypes.length === 1 ? String(ticketTypes[0].id) : '')
  const [guestTicketTypeId, setGuestTicketTypeId] = useState('')
  const [guestAllowance, setGuestAllowance] = useState('0')
  const [expiresAt, setExpiresAt] = useState('')
  const [skipped, setSkipped] = useState<{ email: string; reason: string }[]>([])
  const { invitees, invalid } = parseInvitees(list)
  const tooMany = invitees.length > MAX_PER_REQUEST

  const send = useMutation({
    mutationFn: () => api<{ data: Invitation[]; skipped: { email: string; reason: string }[] }>(`/organizations/${organization.slug}/events/${event.id}/invitations`, {
      method: 'POST',
      body: {
        ticketTypeId: Number(ticketTypeId),
        ...(guestTicketTypeId ? { guestTicketTypeId: Number(guestTicketTypeId) } : {}),
        guestAllowance: Number(guestAllowance),
        ...(expiresAt ? { expiresAt: wallTimeToUtc(expiresAt, event.timezone) } : {}),
        invitations: invitees,
      },
    }),
    onSuccess: (response) => {
      setSkipped(response.skipped)
      setList('')
      onSent(t('invitationsAdmin.sentCount', { count: response.data.length }))
    },
  })

  const error = send.error instanceof ApiError ? send.error : null

  return (
    <Card>
      <CardBody className="space-y-4 p-6">
        <div>
          <h2 className="flex items-center gap-2 font-serif text-xl"><Mail className="size-5 text-gold-600" aria-hidden />{t('invitationsAdmin.sendTitle')}</h2>
          <p className="text-sm text-[var(--muted)]">{t('invitationsAdmin.sendHelp')}</p>
        </div>

        {error && <Alert>{error.isNetworkError ? t('errors.network') : error.message}</Alert>}
        {skipped.length > 0 && (
          <Alert>
            {t('invitationsAdmin.skipped', { count: skipped.length })}
            <ul className="mt-2 list-disc space-y-1 ps-5">{skipped.map((s) => <li key={s.email}><span dir="ltr">{s.email}</span>: {s.reason}</li>)}</ul>
          </Alert>
        )}

        <form
          className="space-y-4"
          onSubmit={(e) => {
            e.preventDefault()
            setSkipped([])
            send.mutate()
          }}
        >
          <FormField id="invitees" label={t('invitationsAdmin.list')}>
            <Textarea id="invitees" dir="ltr" rows={6} value={list} onChange={(e) => setList(e.target.value)} placeholder={'ahmed@example.com, Ahmed Ali\nMona Kamal <mona@example.com>'} aria-describedby="invitees-help" className="font-mono" />
          </FormField>
          <p id="invitees-help" className={cn('text-xs', invalid.length || tooMany ? 'text-[var(--danger)]' : 'text-[var(--muted)]')} aria-live="polite">
            {t('invitationsAdmin.parsed', { count: invitees.length })}
            {invalid.length > 0 && ` · ${t('invitationsAdmin.invalidLines', { count: invalid.length, first: invalid[0] })}`}
            {tooMany && ` · ${t('invitationsAdmin.tooMany', { max: MAX_PER_REQUEST })}`}
          </p>

          <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
            <FormField id="ticketTypeId" label={t('invitationsAdmin.ticketType')}>
              <Select id="ticketTypeId" required value={ticketTypeId} onChange={(e) => setTicketTypeId(e.target.value)}>
                <option value="">{t('invitationsAdmin.choose')}</option>
                {ticketTypes.map((type) => <option key={type.id} value={type.id}>{type.name}</option>)}
              </Select>
            </FormField>
            <FormField id="guestAllowance" label={t('invitationsAdmin.guestAllowance')}>
              <Input id="guestAllowance" type="number" min={0} max={10} value={guestAllowance} onChange={(e) => setGuestAllowance(e.target.value)} />
            </FormField>
            <FormField id="guestTicketTypeId" label={t('invitationsAdmin.guestTicketType')}>
              <Select id="guestTicketTypeId" value={guestTicketTypeId} disabled={guestAllowance === '0'} onChange={(e) => setGuestTicketTypeId(e.target.value)}>
                <option value="">{t('invitationsAdmin.sameTicket')}</option>
                {ticketTypes.map((type) => <option key={type.id} value={type.id}>{type.name}</option>)}
              </Select>
            </FormField>
            <FormField id="expiresAt" label={t('invitationsAdmin.answerBy')}>
              <Input id="expiresAt" type="datetime-local" value={expiresAt} onChange={(e) => setExpiresAt(e.target.value)} aria-describedby="expires-help" />
            </FormField>
          </div>
          <p id="expires-help" className="-mt-2 text-xs text-[var(--muted)]">{t('invitationsAdmin.answerByHelp', { timezone: event.timezone })}</p>

          <Button type="submit" variant="gold" disabled={send.isPending || invitees.length === 0 || tooMany || !ticketTypeId}>
            <Send className="size-4" aria-hidden />{t('invitationsAdmin.send', { count: invitees.length })}
          </Button>
        </form>
      </CardBody>
    </Card>
  )
}
