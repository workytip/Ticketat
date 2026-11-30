import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { ArrowLeft, Armchair } from 'lucide-react'
import { useState } from 'react'
import { useTranslation } from 'react-i18next'
import { Link, useParams, useSearchParams } from 'react-router'
import { Alert } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Card, CardBody } from '@/components/ui/card'
import { registrationPath } from '@/features/registration/types'
import { api, ApiError } from '@/lib/api'
import { useConnectionStatus } from '@/lib/echo'
import { cn } from '@/lib/utils'
import { SeatLegend, SeatMap, type SeatState } from './SeatMap'
import type { AttendeeSeatMap, Seat, SeatedPerson, SeatsChanged } from './types'
import { useLiveSeats } from './useLiveSeats'

/** Only these statuses can hold a seat (docs/api/seating.md). */
const canSit = (person: SeatedPerson) => person.status === 'confirmed' || person.status === 'awaiting_payment'

/**
 * Choose seats for the attendee and their guests, on a map that updates live
 * while other people choose (events.{eventId}.seats).
 *
 * Choices are a local draft until "Save": one request for the whole group, so moving
 * people around (even swapping two seats) succeeds or fails as a whole.
 */
export function SeatsPage() {
  const { reference = '' } = useParams()
  const [params] = useSearchParams()
  const token = params.get('token') ?? ''
  const { t } = useTranslation()
  const queryClient = useQueryClient()
  const queryKey = ['seats', reference, token]

  /** reference → chosen seat id (null = no seat); people not in here keep their saved seat */
  const [draft, setDraft] = useState<Record<string, number | null>>({})
  const [activeReference, setActiveReference] = useState<string | null>(null)
  const [notice, setNotice] = useState<{ tone: 'success' | 'danger'; text: string } | null>(null)

  const map = useQuery({
    queryKey,
    queryFn: async ({ signal }) => (await api<{ data: AttendeeSeatMap }>(`/registrations/${reference}/seats`, { query: { token }, signal })).data,
  })

  const save = useMutation({
    mutationFn: async (assignments: { reference: string; seatId: number | null }[]) =>
      (await api<{ data: AttendeeSeatMap }>(`/registrations/${reference}/seats`, { method: 'PUT', query: { token }, body: { assignments } })).data,
    onSuccess: (data) => {
      queryClient.setQueryData(queryKey, data)
      setDraft({})
      setNotice({ tone: 'success', text: t('seats.saved') })
    },
    onError: (error) => {
      // 409: someone took a seat between the last update and the save. Start again from the server's map.
      if (error instanceof ApiError && error.status === 409) {
        setDraft({})
        void queryClient.invalidateQueries({ queryKey })
      }
      setNotice({ tone: 'danger', text: error instanceof ApiError && !error.isNetworkError ? error.message : t('errors.network') })
    },
  })

  // Live updates keep the map current (useLiveSeats). This callback handles the hard case:
  // a seat in *our unsaved draft* was just taken by someone else. Drop it from the draft
  // and say so now, instead of letting the save fail with a 409 later.
  useLiveSeats(map.data?.eventId, queryKey, ({ taken = [] }: SeatsChanged) => {
    // Our own save is broadcast too; while it is in flight its seats are not "someone else's"
    if (save.isPending || !map.data) return
    // A seat we already hold (saved) is not "lost" when the broadcast mentions it
    const saved = new Set(map.data.people.map((person) => person.seat?.id))
    const lost = Object.entries(draft).filter(([, seatId]) => seatId !== null && taken.includes(seatId) && !saved.has(seatId))
    if (lost.length === 0) return

    setDraft((current) => Object.fromEntries(Object.entries(current).filter(([ref]) => !lost.some(([lostRef]) => lostRef === ref))))
    setNotice({ tone: 'danger', text: t('seats.justTaken', { count: lost.length }) })
  })

  if (map.isPending) {
    return <div className="mx-auto h-96 max-w-4xl animate-pulse rounded-[var(--radius-card)] bg-[var(--border)]" aria-busy="true" />
  }

  if (map.isError) {
    const status = map.error instanceof ApiError ? map.error.status : 0
    return (
      <Alert className="mx-auto max-w-2xl">
        {status === 404 ? t('registration.notFound') : status === 422 ? map.error.message : t('errors.generic')}
      </Alert>
    )
  }

  const { people, sections, canChoose, seatingMode } = map.data
  // The seat to show for a person: their draft choice if they have one (even "no seat",
  // null), otherwise the saved seat. `in` distinguishes "chose no seat" from "not changed".
  const seatOf = (person: SeatedPerson): number | null => (person.reference in draft ? draft[person.reference] : (person.seat?.id ?? null))
  const choosers = people.filter(canSit)
  const active = canChoose ? (choosers.find((p) => p.reference === activeReference) ?? choosers[0]) : undefined
  const savedSeats = new Set(people.map((person) => person.seat?.id).filter((id) => id !== undefined))
  const changed = people.filter((person) => seatOf(person) !== (person.seat?.id ?? null))

  const stateOf = (seat: Seat, section: { id: number }): SeatState => {
    const holder = people.find((person) => seatOf(person) === seat.id)
    if (holder) return { kind: 'group', name: holder.name, active: holder.reference === active?.reference }
    // A seat the group is giving up in this draft is not someone else's yet
    if (seat.taken && !savedSeats.has(seat.id)) return { kind: 'taken' }
    if (canChoose && active && !active.sectionIds.includes(section.id)) return { kind: 'unavailable' }

    return { kind: 'free' }
  }

  const select = (seat: Seat) => {
    if (!active) return
    setNotice(null)
    const holder = people.find((person) => seatOf(person) === seat.id)
    // Clicking your own seat gives it up; clicking a group member's seat takes it from them
    const next = { ...draft, [active.reference]: holder?.reference === active.reference ? null : seat.id }
    if (holder && holder.reference !== active.reference) next[holder.reference] = null
    setDraft(next)
  }

  return (
    <div className="mx-auto max-w-4xl space-y-6">
      <div className="flex flex-wrap items-end justify-between gap-4">
        <div>
          <Link to={registrationPath(reference, token)} className="inline-flex items-center gap-1 text-sm text-[var(--muted)] hover:text-gold-600">
            <ArrowLeft className="size-4 rtl:rotate-180" aria-hidden />{t('seats.back')}
          </Link>
          <h1 className="mt-2 font-serif text-3xl">{canChoose ? t('seats.title') : t('seats.yourSeats')}</h1>
        </div>
        <LiveIndicator />
      </div>

      {notice && <Alert tone={notice.tone}>{notice.text}</Alert>}

      {seatingMode === 'open' ? (
        <Alert tone="success">{t('seats.openSeating')}</Alert>
      ) : (
        <>
          {!canChoose && <p className="text-[var(--muted)]">{seatingMode === 'assigned' ? t('seats.assignedByOrganizer') : t('seats.closed')}</p>}

          <Card>
            <CardBody className="space-y-3 p-5">
              <h2 className="text-sm font-medium text-[var(--muted)]">{canChoose ? t('seats.choosingFor') : t('seats.people')}</h2>
              <div className="flex flex-wrap gap-2" role={canChoose ? 'radiogroup' : undefined} aria-label={t('seats.choosingFor')}>
                {people.map((person) => {
                  const seatId = seatOf(person)
                  const label = seatId === null ? t('seats.noSeat') : seatLabel(sections, seatId)
                  const selectable = canChoose && canSit(person)
                  const isActive = person.reference === active?.reference
                  const content = (
                    <>
                      <span className="font-medium">{person.name}</span>
                      <span className="text-xs text-[var(--muted)]">{person.ticketType} · {selectable || canSit(person) ? label : t('seats.afterApproval')}</span>
                    </>
                  )

                  return selectable ? (
                    <button
                      key={person.reference}
                      type="button"
                      role="radio"
                      aria-checked={isActive}
                      onClick={() => setActiveReference(person.reference)}
                      className={cn('flex flex-col items-start rounded-lg border px-4 py-2 text-start transition-colors', isActive ? 'border-gold-500 bg-gold-100/50 dark:bg-gold-500/10' : 'border-[var(--border)] hover:border-gold-400')}
                    >
                      {content}
                    </button>
                  ) : (
                    <div key={person.reference} className="flex flex-col rounded-lg border border-[var(--border)] px-4 py-2">{content}</div>
                  )
                })}
              </div>
            </CardBody>
          </Card>

          <Card>
            <CardBody className="space-y-6 p-5 sm:p-8">
              {sections.length === 0 ? <p className="text-center text-[var(--muted)]">{t('seats.noSections')}</p> : <SeatMap sections={sections} stateOf={stateOf} onSelect={active ? select : undefined} />}
              <SeatLegend />
            </CardBody>
          </Card>

          {canChoose && (
            <div className="sticky bottom-4 flex flex-wrap items-center justify-end gap-3 rounded-lg border border-[var(--border)] bg-[var(--surface)] p-3 shadow-lg">
              <p className="me-auto text-sm text-[var(--muted)]">{changed.length > 0 ? t('seats.unsaved', { count: changed.length }) : t('seats.pickHint')}</p>
              {changed.length > 0 && <Button variant="ghost" onClick={() => setDraft({})}>{t('seats.discard')}</Button>}
              <Button
                variant="gold"
                disabled={changed.length === 0 || save.isPending}
                onClick={() => save.mutate(changed.map((person) => ({ reference: person.reference, seatId: seatOf(person) })))}
              >
                <Armchair className="size-4" aria-hidden />{t('seats.save')}
              </Button>
            </div>
          )}
        </>
      )}
    </div>
  )
}

function seatLabel(sections: AttendeeSeatMap['sections'], seatId: number): string {
  for (const section of sections) {
    for (const row of section.rows) {
      const seat = row.seats.find((s) => s.id === seatId)
      if (seat) return `${section.name} · ${seat.label}`
    }
  }

  return ''
}

function LiveIndicator() {
  const { t } = useTranslation()
  const status = useConnectionStatus()
  if (status === 'disabled') return null
  const live = status === 'connected'

  return (
    <span className="inline-flex items-center gap-2 text-xs text-[var(--muted)]" role="status">
      <span className={cn('size-2 rounded-full', live ? 'animate-pulse bg-[var(--success)]' : 'bg-gold-500')} aria-hidden />
      {live ? t('seats.live') : t('seats.connecting')}
    </span>
  )
}
