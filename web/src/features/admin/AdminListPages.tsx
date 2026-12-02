import { keepPreviousData, useQuery } from '@tanstack/react-query'
import type { ReactNode } from 'react'
import { useTranslation } from 'react-i18next'
import { Link } from 'react-router'
import { Pagination } from '@/components/pagination'
import { Alert } from '@/components/ui/alert'
import { Badge } from '@/components/ui/badge'
import { Input } from '@/components/ui/input'
import { Select } from '@/components/ui/select'
import { currentLanguage } from '@/i18n'
import { api, type Paginated } from '@/lib/api'
import { formatEventDate, formatMoney } from '@/lib/format'
import { useUrlFilters } from '@/lib/use-url-filters'
import type { AdminEvent, AdminOrganization, AdminPayment, AdminUser } from './types'

type Column<T> = { key: string; cell: (row: T) => ReactNode }
type Filter = { key: string; options?: string[] }

/**
 * One table for the four admin lists: it reads its filters from the URL (so a filtered
 * list can be shared or reloaded), pages through the API, and draws the columns it is given.
 */
function AdminTable<T extends { id: number }>({ endpoint, filters, columns }: { endpoint: string; filters: Filter[]; columns: Column<T>[] }) {
  const { t } = useTranslation()
  const { values, page, update } = useUrlFilters(filters.map((filter) => filter.key))
  const rows = useQuery({
    queryKey: ['admin', endpoint, values, page],
    queryFn: ({ signal }) => api<Paginated<T>>(`/admin/${endpoint}`, { query: { ...values, page, perPage: 25 }, signal }),
    placeholderData: keepPreviousData,
  })

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap gap-3">
        {filters.map((filter) => filter.options ? (
          <Select key={filter.key} className="w-auto" aria-label={t(`admin.filters.${filter.key}`)} value={values[filter.key]} onChange={(e) => update({ [filter.key]: e.target.value })}>
            <option value="">{t(`admin.filters.${filter.key}`)}: {t('admin.filters.all')}</option>
            {filter.options.map((option) => <option key={option} value={option}>{t(`admin.values.${option}`, option)}</option>)}
          </Select>
        ) : (
          <Input key={filter.key} type="search" className="max-w-xs" placeholder={t('admin.filters.search')} aria-label={t('admin.filters.search')}
            defaultValue={values[filter.key]} onChange={(e) => update({ [filter.key]: e.target.value })} />
        ))}
      </div>

      {rows.isPending ? <div className="h-48 animate-pulse rounded-[var(--radius-card)] bg-[var(--border)]" aria-busy="true" />
        : rows.isError ? <Alert>{t('errors.generic')}</Alert>
          : rows.data.data.length === 0 ? <p className="rounded-[var(--radius-card)] border border-dashed border-[var(--border)] p-10 text-center text-[var(--muted)]">{t('admin.empty')}</p>
            : (
              <>
                <div className="overflow-x-auto rounded-[var(--radius-card)] border border-[var(--border)] bg-[var(--surface)]">
                  <table className="w-full text-sm">
                    <thead><tr>{columns.map((column) => <th key={column.key} className="p-3 text-start font-medium text-[var(--muted)]">{t(`admin.columns.${column.key}`)}</th>)}</tr></thead>
                    <tbody className="divide-y divide-[var(--border)]">
                      {rows.data.data.map((row) => <tr key={row.id}>{columns.map((column) => <td key={column.key} className="p-3 align-top">{column.cell(row)}</td>)}</tr>)}
                    </tbody>
                  </table>
                </div>
                <Pagination page={page} lastPage={rows.data.meta.lastPage} onChange={(next) => update({ page: next })} />
              </>
            )}
    </div>
  )
}

function useFormat() {
  const language = currentLanguage()
  const number = new Intl.NumberFormat(language === 'ar' ? 'ar-EG' : 'en-GB')

  return { language, n: (value: number) => number.format(value), date: (iso: string) => formatEventDate(iso, 'Africa/Cairo', language) }
}

export function AdminOrganizationsPage() {
  const { n, date } = useFormat()

  return (
    <AdminTable<AdminOrganization> endpoint="organizations" filters={[{ key: 'search' }]} columns={[
      { key: 'name', cell: (o) => <><p className="font-medium">{o.name}</p><p className="text-[var(--muted)]">{o.slug}</p></> },
      { key: 'members', cell: (o) => n(o.members) },
      { key: 'events', cell: (o) => n(o.events) },
      { key: 'venues', cell: (o) => n(o.venues) },
      { key: 'createdAt', cell: (o) => date(o.createdAt) },
    ]} />
  )
}

export function AdminUsersPage() {
  const { t } = useTranslation()
  const { n, date } = useFormat()

  return (
    <AdminTable<AdminUser> endpoint="users" filters={[{ key: 'search' }]} columns={[
      { key: 'name', cell: (u) => <><p className="font-medium">{u.name} {u.isAdmin && <Badge tone="gold">{t('admin.adminBadge')}</Badge>}</p><p className="text-[var(--muted)]">{u.email}</p></> },
      { key: 'organizations', cell: (u) => n(u.organizations) },
      { key: 'createdAt', cell: (u) => date(u.createdAt) },
    ]} />
  )
}

export function AdminEventsPage() {
  const { t } = useTranslation()
  const { n, date } = useFormat()

  return (
    <AdminTable<AdminEvent> endpoint="events" filters={[{ key: 'search' }, { key: 'status', options: ['draft', 'published'] }]} columns={[
      { key: 'title', cell: (e) => <><p className="font-medium">{e.status === 'published' && e.accessMode === 'public' ? <Link className="hover:text-gold-600" to={`/events/${e.slug}`}>{e.title}</Link> : e.title}</p><p className="text-[var(--muted)]">{e.organization.name}</p></> },
      { key: 'status', cell: (e) => <Badge tone={e.status === 'published' ? 'success' : 'neutral'}>{t(`admin.values.${e.status}`)}</Badge> },
      { key: 'startsAt', cell: (e) => date(e.startsAt) },
      { key: 'registrations', cell: (e) => n(e.registrations) },
      { key: 'checkIns', cell: (e) => n(e.checkIns) },
    ]} />
  )
}

const PAYMENT_STATUSES = ['succeeded', 'pending', 'failed', 'partially_refunded', 'refunded']

export function AdminPaymentsPage() {
  const { t } = useTranslation()
  const { language, date } = useFormat()

  return (
    <AdminTable<AdminPayment> endpoint="payments" filters={[{ key: 'status', options: PAYMENT_STATUSES }, { key: 'gateway', options: ['fake', 'paymob', 'kashier', 'stripe'] }]} columns={[
      { key: 'event', cell: (p) => <><p className="font-medium">{p.event}</p><p className="text-[var(--muted)]">{p.organization}</p></> },
      { key: 'amount', cell: (p) => <>{formatMoney(p.amount, p.currency, language)}{p.refundedAmount > 0 && <p className="text-[var(--muted)]">−{formatMoney(p.refundedAmount, p.currency, language)}</p>}</> },
      { key: 'gateway', cell: (p) => t(`paymentsAdmin.gateways.${p.gateway}`, p.gateway) },
      { key: 'status', cell: (p) => <><Badge tone={p.status === 'succeeded' ? 'success' : p.status === 'pending' ? 'gold' : 'neutral'}>{t(`paymentsAdmin.statuses.${p.status}`)}</Badge>{p.failureReason && <p className="mt-1 text-[var(--muted)]">{p.failureReason}</p>}</> },
      { key: 'createdAt', cell: (p) => date(p.paidAt ?? p.createdAt) },
    ]} />
  )
}
