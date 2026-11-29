import { useQuery } from '@tanstack/react-query'
import { ArrowLeft, Building2, CalendarDays, MapPin, ShieldCheck } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Link, useParams } from 'react-router'
import { Alert } from '@/components/ui/alert'
import { Badge } from '@/components/ui/badge'
import { Card, CardBody } from '@/components/ui/card'
import { currentLanguage } from '@/i18n'
import { api, ApiError } from '@/lib/api'
import { formatEventDate } from '@/lib/format'
import { RegisterForm } from './RegisterForm'
import type { PublicEvent } from './types'

export function EventPage() {
  const { slug } = useParams()
  const { t, i18n } = useTranslation()
  const language = currentLanguage()

  const event = useQuery({
    queryKey: ['event', slug, i18n.language],
    queryFn: async ({ signal }) => (await api<{ data: PublicEvent }>(`/events/${slug}`, { signal })).data,
  })

  if (event.isPending) {
    return <div className="h-96 animate-pulse rounded-[var(--radius-card)] bg-[var(--border)]" aria-busy="true" />
  }

  if (event.isError) {
    return <Alert>{event.error instanceof ApiError && event.error.status === 404 ? t('event.notFound') : t('errors.generic')}</Alert>
  }

  const e = event.data

  return (
    <div className="space-y-8">
      <Link to="/events" className="inline-flex items-center gap-1 text-sm text-[var(--muted)] hover:text-gold-600">
        <ArrowLeft className="size-4 rtl:rotate-180" aria-hidden />
        {t('event.back')}
      </Link>

      <header className="space-y-3 border-b border-[var(--border)] pb-8">
        <Badge tone="gold">{t(`seating.${e.seatingMode}`)}</Badge>
        <h1 className="font-serif text-4xl text-navy-900 md:text-5xl dark:text-white">{e.title}</h1>
        <ul className="flex flex-wrap gap-x-6 gap-y-2 text-[var(--muted)]">
          <li className="flex items-center gap-2"><CalendarDays className="size-4" aria-hidden />{formatEventDate(e.startsAt, e.timezone, language)}</li>
          <li className="flex items-center gap-2"><MapPin className="size-4" aria-hidden />{[e.venue.name, e.venue.address, e.venue.city].filter(Boolean).join(' · ')}</li>
          <li className="flex items-center gap-2"><Building2 className="size-4" aria-hidden />{e.organizer.name}</li>
        </ul>
      </header>

      <div className="grid gap-8 lg:grid-cols-[1fr_420px]">
        <section className="space-y-4">
          <h2 className="font-serif text-2xl">{t('event.about')}</h2>
          <p className="whitespace-pre-line leading-relaxed">{e.description}</p>
          <p className="flex items-center gap-2 text-sm text-[var(--muted)]">
            <ShieldCheck className="size-4 text-[var(--success)]" aria-hidden />
            {e.refundDeadline ? t('event.refundUntil', { date: formatEventDate(e.refundDeadline, e.timezone, language) }) : t('event.noRefund')}
          </p>
        </section>

        <Card className="h-fit lg:sticky lg:top-6">
          <CardBody className="p-6">
            <h2 className="mb-4 font-serif text-2xl">{t('event.register')}</h2>
            <RegisterForm event={e} />
          </CardBody>
        </Card>
      </div>
    </div>
  )
}
