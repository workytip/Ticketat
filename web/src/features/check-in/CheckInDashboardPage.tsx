import { useQuery, useQueryClient } from '@tanstack/react-query'
import { ScanLine, Users } from 'lucide-react'
import { useEffect, useEffectEvent, useState } from 'react'
import { useTranslation } from 'react-i18next'
import { Link } from 'react-router'
import { Alert } from '@/components/ui/alert'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardBody } from '@/components/ui/card'
import { useEvent, useOrganization } from '@/features/dashboard/organization-context'
import { dashboardKeys } from '@/features/dashboard/queries'
import type { AttendeeCheckedIn, CheckInDashboard } from '@/features/dashboard/types'
import { currentLanguage } from '@/i18n'
import { api } from '@/lib/api'
import { getEcho } from '@/lib/echo'
import { formatTime } from '@/lib/format'
import { applyCheckIn } from './apply-check-in'

/** Without a live connection the numbers are refreshed this often instead. */
const POLL_MS = 10_000

type StaffMember = { id: number; name: string }

/**
 * Check-in tab: who has arrived, by ticket type and gate, updating live from the private
 * presence channel (which also shows the staff connected at the gates).
 */
export function CheckInDashboardPage() {
  const { t } = useTranslation()
  const organization = useOrganization()
  const event = useEvent()
  const language = currentLanguage()
  const queryClient = useQueryClient()
  const key = [...dashboardKeys.event(organization.slug, event.id), 'check-ins']
  const [live, setLive] = useState(false)
  const [staff, setStaff] = useState<StaffMember[]>([])

  const dashboard = useQuery({
    queryKey: key,
    queryFn: async ({ signal }) => (await api<{ data: CheckInDashboard }>(`/organizations/${organization.slug}/events/${event.id}/check-ins`, { signal })).data,
    refetchInterval: live ? false : POLL_MS,
  })

  const received = useEffectEvent((entry: AttendeeCheckedIn) => {
    queryClient.setQueryData(key, (current: CheckInDashboard | undefined) => (current ? applyCheckIn(current, entry) : current))
  })

  useEffect(() => {
    const echo = getEcho()
    if (!echo) return
    const name = `check-ins.${event.id}`

    echo.join(name)
      .here((members: StaffMember[]) => { setStaff(members); setLive(true) })
      .joining((member: StaffMember) => setStaff((current) => [...current.filter((m) => m.id !== member.id), member]))
      .leaving((member: StaffMember) => setStaff((current) => current.filter((m) => m.id !== member.id)))
      .listen('.attendee.checked-in', received)
      // Refused by the API (403) or no server: keep polling
      .error(() => setLive(false))

    return () => {
      echo.leave(name)
      setLive(false)
    }
  }, [event.id])

  if (dashboard.isPending) return <div className="h-64 animate-pulse rounded-[var(--radius-card)] bg-[var(--border)]" aria-busy="true" />
  if (dashboard.isError) return <Alert>{t('errors.generic')}</Alert>

  const d = dashboard.data
  const number = (value: number) => new Intl.NumberFormat(language === 'ar' ? 'ar-EG' : 'en-GB').format(value)
  const percent = (part: number, whole: number) => (whole === 0 ? 0 : Math.round((part / whole) * 100))
  const gates = Object.entries(d.byGate).sort(([, a], [, b]) => b - a)

  return (
    <div className="space-y-6">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div className="flex flex-wrap items-center gap-2">
          <Badge tone={d.isOpen ? 'success' : 'neutral'}>{d.isOpen ? t('checkIn.open') : t('checkIn.closed')}</Badge>
          <span className="inline-flex items-center gap-2 text-xs text-[var(--muted)]" role="status">
            <span className={live ? 'size-2 animate-pulse rounded-full bg-[var(--success)]' : 'size-2 rounded-full bg-gold-500'} aria-hidden />
            {live ? t('seats.live') : t('checkIn.refreshing')}
          </span>
        </div>
        <Button asChild variant="gold"><Link to={`/scan/${organization.slug}/${event.id}`}><ScanLine className="size-4" aria-hidden />{t('checkIn.openScanner')}</Link></Button>
      </div>

      <Card>
        <CardBody className="space-y-3 p-6">
          <p className="text-sm text-[var(--muted)]">{t('checkIn.arrived')}</p>
          <p className="font-serif text-5xl" aria-live="polite">
            {number(d.totals.checkedIn)} <span className="text-2xl text-[var(--muted)]">/ {number(d.totals.expected)}</span>
          </p>
          <Progress value={percent(d.totals.checkedIn, d.totals.expected)} label={t('checkIn.arrived')} />
        </CardBody>
      </Card>

      <div className="grid gap-6 md:grid-cols-2">
        <Card>
          <CardBody className="space-y-4 p-6">
            <h2 className="font-medium">{t('checkIn.byTicketType')}</h2>
            {d.byTicketType.map((type) => (
              <div key={type.name} className="space-y-1">
                <p className="flex justify-between text-sm"><span>{type.name}</span><span className="text-[var(--muted)]">{number(type.checkedIn)} / {number(type.expected)}</span></p>
                <Progress value={percent(type.checkedIn, type.expected)} label={type.name} />
              </div>
            ))}
          </CardBody>
        </Card>

        <Card>
          <CardBody className="space-y-4 p-6">
            <h2 className="font-medium">{t('checkIn.byGate')}</h2>
            {gates.length === 0 ? (
              <p className="text-sm text-[var(--muted)]">{t('checkIn.noGates')}</p>
            ) : (
              <ul className="space-y-1 text-sm">{gates.map(([gate, count]) => <li key={gate} className="flex justify-between"><span>{gate}</span><span>{number(count)}</span></li>)}</ul>
            )}
            {staff.length > 0 && (
              <div className="space-y-2 border-t border-[var(--border)] pt-4">
                <h3 className="flex items-center gap-2 text-sm font-medium"><Users className="size-4" aria-hidden />{t('checkIn.staffOnline', { count: staff.length })}</h3>
                <ul className="flex flex-wrap gap-2">{staff.map((member) => <li key={member.id}><Badge>{member.name}</Badge></li>)}</ul>
              </div>
            )}
          </CardBody>
        </Card>
      </div>

      <Card>
        <CardBody className="space-y-3 p-6">
          <h2 className="font-medium">{t('checkIn.recent')}</h2>
          {d.recent.length === 0 ? (
            <p className="text-sm text-[var(--muted)]">{t('checkIn.nobodyYet')}</p>
          ) : (
            <ul className="divide-y divide-[var(--border)]" aria-live="polite">
              {d.recent.map((entry) => (
                <li key={entry.reference} className="flex flex-wrap items-center gap-x-3 py-2 text-sm">
                  <span className="flex-1 font-medium">{entry.name}</span>
                  <span className="text-[var(--muted)]">{entry.ticketType}{entry.gate && ` · ${entry.gate}`}</span>
                  <time className="text-[var(--muted)]" dateTime={entry.checkedInAt}>{formatTime(entry.checkedInAt, event.timezone, language)}</time>
                </li>
              ))}
            </ul>
          )}
        </CardBody>
      </Card>
    </div>
  )
}

function Progress({ value, label }: { value: number; label: string }) {
  return (
    <div role="progressbar" aria-label={label} aria-valuenow={value} aria-valuemin={0} aria-valuemax={100} className="h-2 overflow-hidden rounded-full bg-[var(--border)]">
      <div className="h-full rounded-full bg-gold-500 transition-[width]" style={{ width: `${value}%` }} />
    </div>
  )
}
