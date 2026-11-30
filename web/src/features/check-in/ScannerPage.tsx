import { useMutation, useQuery } from '@tanstack/react-query'
import { ArrowLeft, CheckCircle2, CircleAlert, Keyboard, ScanLine, XCircle } from 'lucide-react'
import { useEffect, useRef, useState } from 'react'
import { useTranslation } from 'react-i18next'
import { Link, useParams } from 'react-router'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { dashboardKeys, fetchEvent } from '@/features/dashboard/queries'
import type { CheckInResult, CheckInTotals } from '@/features/dashboard/types'
import { currentLanguage } from '@/i18n'
import { api, ApiError } from '@/lib/api'
import { cn } from '@/lib/utils'
import { useGatePass } from './gate-pass'
import { useQrScanner } from './useQrScanner'

const GATE_KEY = 'ticketat.gate'
/** The same badge held in front of the camera is read many times a second: ignore repeats for this long. */
const REPEAT_MS = 4000

type Outcome =
  | { kind: 'entered'; result: CheckInResult['data'] }
  | { kind: 'already'; message: string; name?: string }
  | { kind: 'refused'; message: string }

/**
 * The door. Full screen, no site navigation: point the phone at a badge and the result
 * fills the screen (green: in, amber: already in, red: refused), with a vibration so staff
 * do not have to look. Badges that cannot be read are checked in by reference.
 *
 * Check-ins go to the check-in service (Go), not the API, with a gate pass the API gives
 * when the page opens: the door keeps working if the API is down (ADR 0006, 0007).
 */
export function ScannerPage() {
  const { organization: slug = '', eventId = '' } = useParams()
  const { t } = useTranslation()
  const language = currentLanguage()
  const [gate, setGate] = useState(() => readGate())
  const [outcome, setOutcome] = useState<Outcome | null>(null)
  const [totals, setTotals] = useState<CheckInTotals | null>(null)
  const [reference, setReference] = useState('')
  const last = useRef<{ code: string; at: number } | null>(null)
  const clearTimer = useRef<ReturnType<typeof setTimeout>>(undefined)
  const event = useQuery({ queryKey: dashboardKeys.event(slug, eventId), queryFn: ({ signal }) => fetchEvent(slug, eventId, signal) })
  const pass = useGatePass(slug, eventId)

  useEffect(() => () => clearTimeout(clearTimer.current), [])

  const show = (next: Outcome) => {
    setOutcome(next)
    navigator.vibrate?.(next.kind === 'entered' ? 80 : [120, 80, 120])
    clearTimeout(clearTimer.current)
    clearTimer.current = setTimeout(() => setOutcome(null), next.kind === 'entered' ? 2500 : 4500)
  }

  // Straight to the check-in service with the gate pass: works while the API is down
  const checkIn = useMutation({
    mutationFn: (body: { qr: string } | { reference: string }) => {
      if (!pass.data) throw new ApiError(401, t('scanner.noPass'))
      return api<CheckInResult>('/v1/check-ins', { method: 'POST', baseUrl: pass.data.checkInUrl, token: pass.data.token, body: { ...body, ...(gate.trim() ? { gate: gate.trim() } : {}) } })
    },
    onSuccess: (response) => {
      setTotals(response.totals)
      show({ kind: 'entered', result: response.data })
    },
    onError: (error, body) => {
      if (!(error instanceof ApiError) || error.isNetworkError) return show({ kind: 'refused', message: t('errors.network') })
      // 409: when and where they came in, to tell a returning guest from a copied badge
      if (error.status === 409) return show({ kind: 'already', message: error.message, name: (error.body as { checkIn?: { name?: string } } | null)?.checkIn?.name })
      // 401: the pass expired (or the keys changed): get a new one for the next scan
      if (error.status === 401) void pass.refetch()
      // 404 for a typed reference: not a registration of this event
      show({ kind: 'refused', message: error.status === 404 && 'reference' in body ? t('scanner.unknownReference') : error.message })
    },
  })

  const { video, status } = useQrScanner({
    // No pass yet: a badge read now could not be sent anywhere
    paused: outcome !== null || checkIn.isPending || !pass.data,
    onCode: (code) => {
      const now = Date.now()
      if (last.current && last.current.code === code && now - last.current.at < REPEAT_MS) return
      last.current = { code, at: now }
      checkIn.mutate({ qr: code })
    },
  })

  const saveGate = (value: string) => {
    setGate(value)
    try {
      localStorage.setItem(GATE_KEY, value)
    } catch {
      // The gate is only remembered for this page
    }
  }

  return (
    <div className="flex min-h-dvh flex-col bg-navy-950 text-white">
      <header className="flex flex-wrap items-center gap-3 px-4 py-3">
        <Link to={`/dashboard/${slug}/events/${eventId}/check-in`} className="rounded-lg p-2 hover:bg-navy-800" aria-label={t('scanner.back')}>
          <ArrowLeft className="size-5 rtl:rotate-180" aria-hidden />
        </Link>
        <div className="min-w-0 flex-1">
          <p className="truncate font-serif text-lg">{event.data?.title ?? pass.data?.event.title ?? '…'}</p>
          {totals && <p className="text-xs text-navy-200" aria-live="polite">{t('scanner.totals', { checkedIn: format(totals.checkedIn, language), expected: format(totals.expected, language) })}</p>}
        </div>
        <label className="flex items-center gap-2 text-sm text-navy-200">
          {t('scanner.gate')}
          <Input value={gate} onChange={(e) => saveGate(e.target.value)} maxLength={50} placeholder={t('scanner.gatePlaceholder')} className="h-9 w-28 border-navy-700 bg-navy-900 text-white" />
        </label>
      </header>

      <main className="relative flex flex-1 items-center justify-center overflow-hidden">
        <video ref={video} muted playsInline className="absolute inset-0 size-full object-cover" aria-hidden />
        {status === 'scanning' && !outcome && (
          <div className="relative size-64 rounded-3xl border-4 border-gold-400/80 shadow-[0_0_0_100vmax_rgba(10,18,36,0.55)]" aria-hidden />
        )}
        {status !== 'scanning' && !outcome && (
          <div className="relative mx-6 max-w-sm space-y-2 text-center" role="status">
            <ScanLine className="mx-auto size-10 text-gold-400" aria-hidden />
            <p>{t(`scanner.camera.${status}`)}</p>
          </div>
        )}
        {outcome && <OutcomePanel outcome={outcome} />}
        {!pass.data && pass.isError && !outcome && (
          <p className="absolute inset-x-4 top-4 rounded-lg bg-red-700 p-3 text-center text-sm" role="status">
            {pass.error instanceof ApiError && !pass.error.isNetworkError ? pass.error.message : t('scanner.noPass')}
          </p>
        )}
        {status === 'scanning' && !outcome && <p className="absolute bottom-4 text-sm text-navy-100" role="status">{checkIn.isPending ? t('scanner.checking') : t('scanner.point')}</p>}
      </main>

      <form
        className="flex gap-2 bg-navy-900 p-4"
        onSubmit={(e) => {
          e.preventDefault()
          if (!reference.trim()) return
          checkIn.mutate({ reference: reference.trim().toUpperCase() })
          setReference('')
        }}
      >
        <Keyboard className="mt-2.5 size-5 shrink-0 text-navy-200" aria-hidden />
        <Input
          value={reference}
          onChange={(e) => setReference(e.target.value)}
          dir="ltr"
          autoCapitalize="characters"
          autoComplete="off"
          placeholder="TK-7Q2M9XKA"
          aria-label={t('scanner.reference')}
          className="border-navy-700 bg-navy-950 font-mono text-white"
        />
        <Button type="submit" variant="gold" disabled={checkIn.isPending || !reference.trim() || !pass.data}>{t('scanner.checkIn')}</Button>
      </form>
    </div>
  )
}

function OutcomePanel({ outcome }: { outcome: Outcome }) {
  const { t } = useTranslation()
  const style = {
    entered: 'bg-emerald-700',
    already: 'bg-gold-500 text-navy-950',
    refused: 'bg-red-700',
  }[outcome.kind]
  const Icon = { entered: CheckCircle2, already: CircleAlert, refused: XCircle }[outcome.kind]

  return (
    <div role="alert" className={cn('absolute inset-0 flex flex-col items-center justify-center gap-3 p-8 text-center', style)}>
      <Icon className="size-20" aria-hidden />
      {outcome.kind === 'entered' ? (
        <>
          <p className="text-sm tracking-widest uppercase">{t('scanner.welcome')}</p>
          <p className="font-serif text-4xl">{outcome.result.name}</p>
          <p className="text-lg">{[outcome.result.ticketType, outcome.result.company].filter(Boolean).join(' · ')}</p>
          {outcome.result.seat && <p className="rounded-full bg-white/20 px-4 py-1 text-xl font-semibold">{t('scanner.seat', { seat: outcome.result.seat })}</p>}
          {outcome.result.guestOf && <p className="text-sm">{t('scanner.guestOf', { reference: outcome.result.guestOf })}</p>}
        </>
      ) : (
        <>
          <p className="font-serif text-3xl">{outcome.kind === 'already' ? t('scanner.alreadyIn') : t('scanner.refused')}</p>
          {outcome.kind === 'already' && outcome.name && <p className="text-xl">{outcome.name}</p>}
          <p className="max-w-md text-lg">{outcome.message}</p>
        </>
      )}
    </div>
  )
}

function readGate(): string {
  try {
    return localStorage.getItem(GATE_KEY) ?? ''
  } catch {
    return ''
  }
}

function format(value: number, language: string): string {
  return new Intl.NumberFormat(language === 'ar' ? 'ar-EG' : 'en-GB').format(value)
}
