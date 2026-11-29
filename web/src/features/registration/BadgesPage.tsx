import { useQuery } from '@tanstack/react-query'
import { ArrowLeft, Printer } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Link, useParams, useSearchParams } from 'react-router'
import { Alert } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { currentLanguage } from '@/i18n'
import { api, ApiError } from '@/lib/api'
import { formatEventDate } from '@/lib/format'
import { type Badge, registrationPath } from './types'

/**
 * Printable badges of the attendee and their guests. Print hides everything but the badges.
 * The QR SVG comes from our API (bacon-qr-code output), not from users, so it is inserted as is.
 */
export function BadgesPage() {
  const { reference } = useParams()
  const [params] = useSearchParams()
  const token = params.get('token') ?? ''
  const { t } = useTranslation()
  const language = currentLanguage()

  const badges = useQuery({
    queryKey: ['badges', reference, token],
    queryFn: async () => (await api<{ data: Badge[] }>(`/registrations/${reference}/badges`, { query: { token } })).data,
  })

  return (
    <div className="space-y-6">
      <div className="flex flex-wrap items-center justify-between gap-4 print:hidden">
        <div>
          <Link to={registrationPath(reference!, token)} className="inline-flex items-center gap-1 text-sm text-[var(--muted)] hover:text-gold-600">
            <ArrowLeft className="size-4 rtl:rotate-180" aria-hidden />{t('registration.title')}
          </Link>
          <h1 className="font-serif text-3xl">{t('badges.title')}</h1>
        </div>
        {badges.data && <Button variant="gold" onClick={() => window.print()}><Printer className="size-4" aria-hidden />{t('badges.print')}</Button>}
      </div>

      {badges.isError && <Alert>{badges.error instanceof ApiError && badges.error.status === 422 ? t('badges.none') : badges.error.message}</Alert>}

      <ul className="grid gap-6 sm:grid-cols-2 lg:grid-cols-3 print:grid-cols-2 print:gap-4">
        {badges.data?.map((badge) => (
          <li key={badge.reference} className="break-inside-avoid overflow-hidden rounded-[var(--radius-card)] border-2 border-navy-900 bg-white text-navy-950">
            <div className="bg-navy-900 px-4 py-3 text-center text-white">
              <p className="font-serif text-lg leading-tight">{badge.event.title}</p>
              <p className="text-xs text-gold-400">{formatEventDate(badge.event.startsAt, badge.event.timezone, language)}</p>
            </div>
            <div className="space-y-1 px-4 pt-5 text-center">
              <p className="font-serif text-2xl">{badge.name}</p>
              {(badge.jobTitle || badge.company) && <p className="text-sm text-[#5b6577]">{[badge.jobTitle, badge.company].filter(Boolean).join(' · ')}</p>}
              {badge.guestOf && <p className="text-sm text-[#5b6577]">{t('badges.guestOf', { name: badge.guestOf })}</p>}
            </div>
            <div className="mx-auto my-4 size-44 [&_svg]:size-full" role="img" aria-label={`QR ${badge.reference}`} dangerouslySetInnerHTML={{ __html: badge.qr.svg }} />
            <div className="flex items-center justify-between border-t border-navy-100 px-4 py-3 text-sm">
              <span className="rounded-full bg-gold-500 px-3 py-0.5 font-semibold text-navy-950">{badge.ticketType}</span>
              {badge.seat && <span>{t('badges.seat')}: <strong>{badge.seat.section} · {badge.seat.label}</strong></span>}
              <span dir="ltr" className="font-mono text-xs">{badge.reference}</span>
            </div>
          </li>
        ))}
      </ul>
    </div>
  )
}
