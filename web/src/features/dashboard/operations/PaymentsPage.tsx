import { keepPreviousData, useQuery } from '@tanstack/react-query'
import { useTranslation } from 'react-i18next'
import { Pagination } from '@/components/pagination'
import { Alert } from '@/components/ui/alert'
import { Badge } from '@/components/ui/badge'
import { Card, CardBody } from '@/components/ui/card'
import { Select } from '@/components/ui/select'
import { currentLanguage } from '@/i18n'
import { api, type Paginated } from '@/lib/api'
import { formatEventDate, formatMoney } from '@/lib/format'
import { useUrlFilters } from '@/lib/use-url-filters'
import { useEvent, useOrganization } from '../organization-context'
import { dashboardKeys } from '../queries'
import type { MoneySummary, OrganizerPayment } from '../types'

const STATUSES: OrganizerPayment['status'][] = ['succeeded', 'pending', 'failed', 'partially_refunded', 'refunded']
const tones: Record<OrganizerPayment['status'], 'gold' | 'success' | 'neutral'> = {
  succeeded: 'success', pending: 'gold', failed: 'neutral', partially_refunded: 'gold', refunded: 'neutral',
}

/** Money of the event: totals (collected, refunded, net) and every payment with its refunds. */
export function PaymentsPage() {
  const { t } = useTranslation()
  const organization = useOrganization()
  const event = useEvent()
  const language = currentLanguage()
  const { values, page, update } = useUrlFilters(['status'] as const)

  const payments = useQuery({
    queryKey: [...dashboardKeys.payments(organization.slug, event.id), values, page],
    queryFn: ({ signal }) => api<Paginated<OrganizerPayment> & { summary: MoneySummary }>(`/organizations/${organization.slug}/events/${event.id}/payments`, { query: { ...values, page, perPage: 25 }, signal }),
    placeholderData: keepPreviousData,
  })

  if (payments.isPending) return <div className="h-48 animate-pulse rounded-[var(--radius-card)] bg-[var(--border)]" aria-busy="true" />
  if (payments.isError) return <Alert>{t('errors.generic')}</Alert>

  const { summary } = payments.data
  const names = new Intl.ListFormat(language, { type: 'conjunction' })
  const money = (minor: number, currency = summary.currency) => formatMoney(minor, currency, language)
  const totals: [string, string][] = [
    [t('paymentsAdmin.collected'), money(summary.collected)],
    [t('paymentsAdmin.refunded'), money(summary.refunded)],
    [t('paymentsAdmin.net'), money(summary.net)],
    [t('paymentsAdmin.count'), new Intl.NumberFormat(language === 'ar' ? 'ar-EG' : 'en-GB').format(summary.payments)],
  ]

  return (
    <div className="space-y-6">
      <dl className="grid grid-cols-2 gap-4 lg:grid-cols-4">
        {totals.map(([label, value]) => (
          <Card key={label}>
            <CardBody>
              <dt className="text-sm text-[var(--muted)]">{label}</dt>
              <dd className="mt-1 font-serif text-2xl">{value}</dd>
            </CardBody>
          </Card>
        ))}
      </dl>

      <div className="flex justify-end">
        <Select className="w-auto" aria-label={t('paymentsAdmin.status')} value={values.status} onChange={(e) => update({ status: e.target.value })}>
          <option value="">{t('paymentsAdmin.allStatuses')}</option>
          {STATUSES.map((status) => <option key={status} value={status}>{t(`paymentsAdmin.statuses.${status}`)}</option>)}
        </Select>
      </div>

      {payments.data.data.length === 0 ? (
        <p className="rounded-[var(--radius-card)] border border-dashed border-[var(--border)] p-10 text-center text-[var(--muted)]">{t('paymentsAdmin.empty')}</p>
      ) : (
        <>
          <ul className="divide-y divide-[var(--border)] rounded-[var(--radius-card)] border border-[var(--border)] bg-[var(--surface)]">
            {payments.data.data.map((payment) => (
              <li key={payment.id} className="space-y-2 p-4">
                <div className="flex flex-wrap items-center gap-x-4 gap-y-1">
                  <div className="min-w-0 flex-1">
                    <p className="font-medium">{names.format(payment.items.map((item) => item.name))}</p>
                    <p className="text-sm text-[var(--muted)]">
                      {formatEventDate(payment.paidAt ?? payment.createdAt, event.timezone, language)} · {t(`paymentsAdmin.gateways.${payment.gateway}`, payment.gateway)}
                      {payment.failureReason && ` · ${payment.failureReason}`}
                    </p>
                  </div>
                  <p className="font-semibold">{money(payment.amount, payment.currency)}</p>
                  <Badge tone={tones[payment.status]}>{t(`paymentsAdmin.statuses.${payment.status}`)}</Badge>
                </div>
                {payment.refunds.length > 0 && (
                  <ul className="space-y-1 border-s-2 border-[var(--border)] ps-3 text-sm text-[var(--muted)]">
                    {payment.refunds.map((refund, index) => (
                      <li key={index}>
                        {t('paymentsAdmin.refund', { amount: money(refund.amount, payment.currency), reason: t(`paymentsAdmin.refundReasons.${refund.reason}`) })}
                        {' · '}
                        <span className={refund.status === 'failed' ? 'text-[var(--danger)]' : undefined}>{t(`paymentsAdmin.refundStatuses.${refund.status}`)}</span>
                      </li>
                    ))}
                  </ul>
                )}
              </li>
            ))}
          </ul>
          <Pagination page={page} lastPage={payments.data.meta.lastPage} onChange={(next) => update({ page: next })} />
        </>
      )}
    </div>
  )
}
