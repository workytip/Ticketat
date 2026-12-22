import { CalendarDays, MapPin } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Link } from 'react-router'
import { Badge } from '@/components/ui/badge'
import { Card } from '@/components/ui/card'
import { currentLanguage } from '@/i18n'
import { formatEventDate, formatMoney, formatShortDate } from '@/lib/format'
import { cardPrice } from './card-price'
import type { PublicEvent } from './types'

export function EventCard({ event }: { event: PublicEvent }) {
  const { t } = useTranslation()
  const language = currentLanguage()
  const date = formatShortDate(event.startsAt, event.timezone, language)
  const price = cardPrice(event.ticketTypes)

  return (
    <Card className="group flex overflow-hidden transition-shadow hover:shadow-lg">
      <div className="flex w-20 shrink-0 flex-col items-center justify-center bg-navy-900 text-white">
        <span className="font-serif text-3xl leading-none">{date.day}</span>
        <span className="mt-1 text-xs uppercase tracking-wider text-gold-400">{date.month}</span>
      </div>
      <div className="min-w-0 flex-1 space-y-2 p-5">
        <div className="flex flex-wrap items-center gap-2">
          <Badge tone="gold">{t(`seating.${event.seatingMode}`)}</Badge>
          <span className="text-xs text-[var(--muted)]">{t('events.by', { organizer: event.organizer.name })}</span>
        </div>
        <h2 className="font-serif text-xl text-navy-900 dark:text-white">
          <Link to={`/events/${event.slug}`} className="after:absolute after:inset-0 hover:text-gold-600">{event.title}</Link>
        </h2>
        <ul className="space-y-1 text-sm text-[var(--muted)]">
          <li className="flex items-center gap-2"><CalendarDays className="size-4 shrink-0" aria-hidden />{formatEventDate(event.startsAt, event.timezone, language)}</li>
          <li className="flex items-center gap-2"><MapPin className="size-4 shrink-0" aria-hidden />{event.venue.name} · {event.venue.city}</li>
        </ul>
        {price !== null && (
          <p className="text-sm font-medium text-gold-700 dark:text-gold-400">
            {price === 'soldOut' ? t('events.soldOut') : price === 0 ? t('events.free') : t('events.from', { price: formatMoney(price, event.currency, language) })}
          </p>
        )}
      </div>
    </Card>
  )
}
