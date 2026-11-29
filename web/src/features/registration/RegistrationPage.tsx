import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Armchair, CalendarDays, CreditCard, IdCard, XCircle } from 'lucide-react'
import { useEffect, useState } from 'react'
import { useTranslation } from 'react-i18next'
import { Link, useLocation, useNavigate, useParams, useSearchParams } from 'react-router'
import { Alert } from '@/components/ui/alert'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardBody } from '@/components/ui/card'
import { currentLanguage } from '@/i18n'
import { api, ApiError } from '@/lib/api'
import { formatEventDate, formatMoney } from '@/lib/format'
import { Countdown } from './Countdown'
import { type Payment, pendingCheckout, type Registration, type RegistrationStatus } from './types'

const tones: Record<RegistrationStatus, 'gold' | 'success' | 'neutral'> = {
  pending_approval: 'gold', awaiting_payment: 'gold', confirmed: 'success', rejected: 'neutral', expired: 'neutral', cancelled: 'neutral',
}

/**
 * The attendee's page for one registration, opened from the email link
 * (/registrations/{reference}?token=...) or right after registering.
 */
export function RegistrationPage() {
  const { reference } = useParams()
  const [params] = useSearchParams()
  const token = params.get('token') ?? ''
  const { t, i18n } = useTranslation()
  const language = currentLanguage()
  const navigate = useNavigate()
  const location = useLocation()
  const queryClient = useQueryClient()
  const [confirmingCancel, setConfirmingCancel] = useState(false)
  const [notice, setNotice] = useState<string | null>(null)
  // Just back from paying: the webhook may take a moment, so check again for ~30 seconds
  const justPaid = Boolean((location.state as { justPaid?: boolean } | null)?.justPaid)
  const [gaveUp, setGaveUp] = useState(false)
  const queryKey = ['registration', reference, token, i18n.language]

  const registration = useQuery({
    queryKey,
    queryFn: async ({ signal }) => (await api<{ data: Registration }>(`/registrations/${reference}`, { query: { token }, signal })).data,
    refetchInterval: (query) => (justPaid && !gaveUp && query.state.data?.status === 'awaiting_payment' ? 2000 : false),
  })

  const waitingForPayment = justPaid && !gaveUp && registration.data?.status === 'awaiting_payment'

  useEffect(() => {
    if (!justPaid) return
    const timer = setTimeout(() => setGaveUp(true), 30_000)

    return () => clearTimeout(timer)
  }, [justPaid])

  const pay = useMutation({
    mutationFn: async () => (await api<{ data: Payment }>(`/registrations/${reference}/checkout`, { method: 'POST', query: { token }, body: {} })).data,
    onSuccess: (payment) => {
      const url = new URL(payment.checkoutUrl!)
      const fake = url.pathname.match(/\/fake-gateway\/([^/]+)$/)

      if (fake) {
        navigate(`/checkout/fake/${fake[1]}?registration=${reference}&token=${encodeURIComponent(token)}`)
      } else {
        pendingCheckout.save(reference!, token)
        window.location.assign(url.toString())
      }
    },
  })

  const cancel = useMutation({
    mutationFn: async () => api<{ data: Registration; message: string }>(`/registrations/${reference}/cancel`, { method: 'POST', query: { token } }),
    onSuccess: (response) => {
      setConfirmingCancel(false)
      setNotice(response.message)
      queryClient.setQueryData(queryKey, response.data)
    },
  })

  if (registration.isPending) {
    return <div className="mx-auto h-80 max-w-2xl animate-pulse rounded-[var(--radius-card)] bg-[var(--border)]" aria-busy="true" />
  }

  if (registration.isError) {
    return <Alert className="mx-auto max-w-2xl">{registration.error instanceof ApiError && registration.error.status === 404 ? t('registration.notFound') : t('errors.generic')}</Alert>
  }

  const r = registration.data
  const mutationError = (pay.error ?? cancel.error) as ApiError | null

  return (
    <div className="mx-auto max-w-2xl space-y-6">
      <h1 className="font-serif text-3xl">{t('registration.title')}</h1>

      {notice && <Alert tone="success">{notice}</Alert>}
      {mutationError && <Alert>{mutationError.isNetworkError ? t('errors.network') : mutationError.message}</Alert>}

      <Card>
        <CardBody className="space-y-6 p-6">
          <div className="flex flex-wrap items-start justify-between gap-4">
            <div>
              <Link to={`/events/${r.event.slug}`} className="font-serif text-2xl hover:text-gold-600">{r.event.title}</Link>
              <p className="mt-1 flex items-center gap-2 text-sm text-[var(--muted)]">
                <CalendarDays className="size-4" aria-hidden />{formatEventDate(r.event.startsAt, r.event.timezone, language)}
              </p>
            </div>
            <Badge tone={tones[r.status]} className="text-sm">{t(`registration.status.${r.status}`)}</Badge>
          </div>

          <p className="text-[var(--muted)]">{waitingForPayment ? t('registration.checkingPayment') : t(`registration.statusHelp.${r.status}`)}</p>

          <dl className="grid gap-4 rounded-lg bg-[var(--background)] p-4 sm:grid-cols-3">
            <div><dt className="text-xs text-[var(--muted)]">{t('registration.reference')}</dt><dd dir="ltr" className="text-start font-mono font-semibold">{r.reference}</dd></div>
            <div><dt className="text-xs text-[var(--muted)]">{t('auth.name')}</dt><dd className="font-medium">{r.attendee.name}</dd></div>
            <div>
              <dt className="text-xs text-[var(--muted)]">{t('registration.ticket')}</dt>
              <dd className="font-medium">{r.ticketType.name} · {r.ticketType.price === 0 ? t('event.free') : formatMoney(r.ticketType.price, r.ticketType.currency, language)}</dd>
            </div>
          </dl>

          {r.guests && r.guests.length > 0 && (
            <div>
              <h2 className="mb-2 font-medium">{t('registration.guests')}</h2>
              <ul className="space-y-1 text-sm">
                {r.guests.map((guest) => <li key={guest.reference}>{guest.name} · {t(`registration.status.${guest.status}`)}</li>)}
              </ul>
            </div>
          )}

          {r.status === 'awaiting_payment' && r.expiresAt && !waitingForPayment && (
            <div className="flex flex-wrap items-center justify-between gap-4 rounded-lg border border-gold-400 bg-gold-100/40 p-4">
              <div>
                <p className="text-sm text-[var(--muted)]">{t('registration.timeLeft')}</p>
                <Countdown until={r.expiresAt} onExpire={() => void registration.refetch()} />
              </div>
              <Button variant="gold" size="lg" disabled={pay.isPending} onClick={() => pay.mutate()}>
                <CreditCard className="size-4" aria-hidden />
                {t('registration.pay', { amount: formatMoney(r.ticketType.price, r.ticketType.currency, language) })}
              </Button>
            </div>
          )}

          <div className="flex flex-wrap gap-3 border-t border-[var(--border)] pt-5">
            {r.status === 'confirmed' && (
              <Button asChild>
                <Link to={`/registrations/${r.reference}/badges?token=${encodeURIComponent(token)}`}><IdCard className="size-4" aria-hidden />{t('registration.badges')}</Link>
              </Button>
            )}
            {r.event.seatingMode !== 'open' && ['awaiting_payment', 'confirmed'].includes(r.status) && (
              <Button asChild variant={r.status === 'confirmed' ? 'outline' : 'primary'}>
                <Link to={`/registrations/${r.reference}/seats?token=${encodeURIComponent(token)}`}>
                  <Armchair className="size-4" aria-hidden />{t(r.event.seatingMode === 'attendee_choice' ? 'registration.chooseSeats' : 'registration.viewSeats')}
                </Link>
              </Button>
            )}
            {['pending_approval', 'awaiting_payment', 'confirmed'].includes(r.status) && !confirmingCancel && (
              <Button variant="outline" onClick={() => setConfirmingCancel(true)}><XCircle className="size-4" aria-hidden />{t('registration.cancel')}</Button>
            )}
          </div>

          {confirmingCancel && (
            <div role="alertdialog" aria-labelledby="cancel-question" className="space-y-3 rounded-lg border border-[var(--danger)]/30 p-4">
              <p id="cancel-question">{t('registration.confirmCancel')}</p>
              <div className="flex gap-3">
                <Button variant="primary" className="bg-[var(--danger)]" disabled={cancel.isPending} onClick={() => cancel.mutate()}>{t('registration.cancel')}</Button>
                <Button variant="ghost" onClick={() => setConfirmingCancel(false)}>{t('registration.keep')}</Button>
              </div>
            </div>
          )}
        </CardBody>
      </Card>

      <p className="text-center text-xs text-[var(--muted)]">{t('registration.saveLink')}</p>
    </div>
  )
}
