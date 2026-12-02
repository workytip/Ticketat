import { useQuery } from '@tanstack/react-query'
import { useTranslation } from 'react-i18next'
import { Alert } from '@/components/ui/alert'
import { Card, CardBody } from '@/components/ui/card'
import { currentLanguage } from '@/i18n'
import { api } from '@/lib/api'
import { formatEventDate, formatMoney } from '@/lib/format'
import type { AdminOverview } from './types'

/** Platform numbers, money per gateway and currency, and what needs a person (health). */
export function AdminOverviewPage() {
  const { t } = useTranslation()
  const language = currentLanguage()
  const number = new Intl.NumberFormat(language === 'ar' ? 'ar-EG' : 'en-GB')
  const overview = useQuery({
    queryKey: ['admin', 'overview'],
    queryFn: ({ signal }) => api<AdminOverview>('/admin/overview', { signal }),
    // Health changes on its own (a refund fails, the relay stops): refresh every 30 seconds
    refetchInterval: 30_000,
  })

  if (overview.isPending) return <div className="h-48 animate-pulse rounded-[var(--radius-card)] bg-[var(--border)]" aria-busy="true" />
  if (overview.isError) return <Alert>{t('errors.generic')}</Alert>

  const { totals, money, health } = overview.data
  const cards: [string, number][] = [
    [t('admin.totals.users'), totals.users], [t('admin.totals.organizations'), totals.organizations],
    [t('admin.totals.events'), totals.events], [t('admin.totals.publishedEvents'), totals.publishedEvents],
    [t('admin.totals.registrations'), totals.registrations], [t('admin.totals.confirmedRegistrations'), totals.confirmedRegistrations],
    [t('admin.totals.checkIns'), totals.checkIns],
  ]
  const checkInOk = health.checkIn.status === 'ready' && (health.checkIn.lag ?? 0) === 0
  // Each line is fine at 0; anything else needs a look
  const checks: { label: string; value: string; ok: boolean }[] = [
    { label: t('admin.health.failedRefunds'), value: number.format(health.failedRefunds), ok: health.failedRefunds === 0 },
    { label: t('admin.health.stuckRefunds'), value: number.format(health.stuckRefunds), ok: health.stuckRefunds === 0 },
    {
      label: t('admin.health.unpublishedEvents'),
      value: number.format(health.unpublishedEvents) + (health.oldestUnpublishedAt ? ` · ${t('admin.health.since', { date: formatEventDate(health.oldestUnpublishedAt, 'Africa/Cairo', language) })}` : ''),
      ok: health.unpublishedEvents === 0,
    },
    { label: t('admin.health.checkIn'), value: `${health.checkIn.status}${health.checkIn.lag !== null ? ` · ${t('admin.health.lag', { count: health.checkIn.lag })}` : ''}`, ok: checkInOk },
  ]

  return (
    <div className="space-y-8">
      <dl className="grid grid-cols-2 gap-4 lg:grid-cols-4">
        {cards.map(([label, value]) => (
          <Card key={label}><CardBody><dt className="text-sm text-[var(--muted)]">{label}</dt><dd className="mt-1 font-serif text-2xl">{number.format(value)}</dd></CardBody></Card>
        ))}
      </dl>

      <section className="space-y-3">
        <h2 className="font-serif text-xl">{t('admin.money')}</h2>
        {money.length === 0 ? <p className="text-[var(--muted)]">{t('admin.noMoney')}</p> : (
          <div className="overflow-x-auto rounded-[var(--radius-card)] border border-[var(--border)] bg-[var(--surface)]">
            <table className="w-full text-sm">
              <thead><tr className="text-start text-[var(--muted)]">
                {['gateway', 'payments', 'collected', 'refunded', 'net'].map((key) => <th key={key} className="p-3 text-start font-medium">{t(`admin.columns.${key}`)}</th>)}
              </tr></thead>
              <tbody className="divide-y divide-[var(--border)]">
                {money.map((row) => (
                  <tr key={`${row.gateway}-${row.currency}`}>
                    <td className="p-3">{t(`paymentsAdmin.gateways.${row.gateway}`, row.gateway)} · {row.currency}</td>
                    <td className="p-3">{number.format(row.payments)}</td>
                    <td className="p-3">{formatMoney(row.collected, row.currency, language)}</td>
                    <td className="p-3">{formatMoney(row.refunded, row.currency, language)}</td>
                    <td className="p-3 font-semibold">{formatMoney(row.net, row.currency, language)}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </section>

      <section className="space-y-3">
        <h2 className="font-serif text-xl">{t('admin.healthTitle')}</h2>
        <ul className="divide-y divide-[var(--border)] rounded-[var(--radius-card)] border border-[var(--border)] bg-[var(--surface)]">
          {checks.map((check) => (
            <li key={check.label} className="flex items-center gap-3 p-3 text-sm">
              <span className={`size-2.5 rounded-full ${check.ok ? 'bg-emerald-500' : 'bg-[var(--danger)]'}`} aria-hidden />
              <span className="flex-1">{check.label}</span>
              <span className={check.ok ? 'text-[var(--muted)]' : 'font-semibold text-[var(--danger)]'}>{check.value}</span>
            </li>
          ))}
        </ul>
      </section>
    </div>
  )
}
