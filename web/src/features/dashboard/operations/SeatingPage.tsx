import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Armchair, UserMinus } from 'lucide-react'
import { useState } from 'react'
import { useTranslation } from 'react-i18next'
import { Alert } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Card, CardBody } from '@/components/ui/card'
import { SeatLegend, SeatMap, type SeatState } from '@/features/seating/SeatMap'
import type { SeatsChanged } from '@/features/seating/types'
import { useLiveSeats } from '@/features/seating/useLiveSeats'
import { api, ApiError } from '@/lib/api'
import { cn } from '@/lib/utils'
import { useEvent, useOrganization } from '../organization-context'
import { dashboardKeys } from '../queries'
import { canManage, type OrganizerSeatMap } from '../types'

type Person = { registrationId: number; name: string; ticketType: string; canSit: boolean; savedSeat: number | null }

/**
 * Protocol seating: everyone who holds a spot, with or without a seat, on the hall map.
 * Pick a person, then a seat; the next unseated person is picked automatically, so a
 * protocol officer can seat a list quickly. Changes are a draft saved in one request.
 */
export function SeatingPage() {
  const { t } = useTranslation()
  const organization = useOrganization()
  const event = useEvent()
  const queryClient = useQueryClient()
  const key = dashboardKeys.seatMap(organization.slug, event.id)
  const editable = canManage(organization)
  /** registrationId → seat id (null = remove the seat); people not in here keep their saved seat */
  const [draft, setDraft] = useState<Record<number, number | null>>({})
  const [activeId, setActiveId] = useState<number | null>(null)
  const [notice, setNotice] = useState<{ tone: 'success' | 'danger'; text: string } | null>(null)

  const map = useQuery({
    queryKey: key,
    queryFn: async ({ signal }) => (await api<{ data: OrganizerSeatMap }>(`/organizations/${organization.slug}/events/${event.id}/seat-map`, { signal })).data,
  })

  const save = useMutation({
    mutationFn: async (assignments: { registrationId: number; seatId: number | null }[]) =>
      (await api<{ data: OrganizerSeatMap }>(`/organizations/${organization.slug}/events/${event.id}/seat-assignments`, { method: 'PUT', body: { assignments } })).data,
    onSuccess: (data) => {
      queryClient.setQueryData(key, data)
      setDraft({})
      setActiveId(null)
      setNotice({ tone: 'success', text: t('seats.saved') })
      void queryClient.invalidateQueries({ queryKey: dashboardKeys.registrations(organization.slug, event.id) })
    },
    onError: (error) => {
      if (error instanceof ApiError && error.status === 409) {
        setDraft({})
        void queryClient.invalidateQueries({ queryKey: key, exact: true })
      }
      setNotice({ tone: 'danger', text: error instanceof ApiError && !error.isNetworkError ? error.message : t('errors.network') })
    },
  })

  // Attendees may be choosing seats at the same time. The message has seat ids only, so the
  // map is reloaded to get the names; a seat drafted here and taken elsewhere is dropped.
  useLiveSeats(event.id, key, ({ taken = [] }: SeatsChanged) => {
    if (save.isPending) return
    void queryClient.invalidateQueries({ queryKey: key, exact: true })
    const lost = Object.entries(draft).filter(([, seatId]) => seatId !== null && taken.includes(seatId))
    if (lost.length === 0) return
    setDraft((current) => Object.fromEntries(Object.entries(current).filter(([id]) => !lost.some(([lostId]) => lostId === id))))
    setNotice({ tone: 'danger', text: t('seats.justTaken', { count: lost.length }) })
  })

  if (map.isPending) return <div className="h-96 animate-pulse rounded-[var(--radius-card)] bg-[var(--border)]" aria-busy="true" />
  if (map.isError) return <Alert>{map.error instanceof ApiError && !map.error.isNetworkError ? map.error.message : t('errors.generic')}</Alert>

  const { sections, unassigned } = map.data
  const labels = new Map<number, string>()
  const people: Person[] = []
  for (const section of sections) {
    for (const row of section.rows) {
      for (const seat of row.seats) {
        labels.set(seat.id, `${section.name} · ${seat.label}`)
        if (seat.occupant) people.push({ ...seat.occupant, canSit: true, savedSeat: seat.id })
      }
    }
  }
  for (const person of unassigned) {
    people.push({ ...person, canSit: person.status === 'confirmed' || person.status === 'awaiting_payment', savedSeat: null })
  }

  const seatOf = (person: Person) => (person.registrationId in draft ? draft[person.registrationId] : person.savedSeat)
  const holderOf = (seatId: number) => people.find((person) => seatOf(person) === seatId)
  const active = people.find((person) => person.registrationId === activeId)
  const allowedSections = (person: Person) => event.ticketTypes?.find((type) => type.name === person.ticketType)?.sectionIds ?? []
  const waiting = people.filter((person) => seatOf(person) === null)
  const changed = people.filter((person) => seatOf(person) !== person.savedSeat)

  const stateOf = (seat: { id: number; taken: boolean; occupant?: unknown }, section: { id: number }): SeatState => {
    const holder = holderOf(seat.id)
    if (holder) return { kind: 'group', name: holder.name, active: holder.registrationId === activeId }
    // A seat whose occupant was moved in this draft is free here: the API releases the old
    // seats of everyone in the request before seating them (so moves and swaps work)
    if (seat.taken && !seat.occupant) return { kind: 'taken' }
    if (active && !allowedSections(active).includes(section.id)) return { kind: 'unavailable' }

    return { kind: 'free' }
  }

  const select = (seat: { id: number }) => {
    setNotice(null)
    const holder = holderOf(seat.id)
    // A seated person's seat selects them (to move or remove them)
    if (holder) {
      setActiveId(holder.registrationId === activeId ? null : holder.registrationId)
      return
    }
    if (!active) return
    setDraft({ ...draft, [active.registrationId]: seat.id })
    // Next person without a seat, so a list can be seated click after click
    const next = waiting.find((person) => person.canSit && person.registrationId !== active.registrationId)
    setActiveId(next?.registrationId ?? null)
  }

  return (
    <div className="grid gap-6 2xl:grid-cols-[280px_1fr]">
      <aside className="space-y-4">
        {active && editable && (
          <Card className="border-gold-500">
            <CardBody className="space-y-2">
              <p className="text-xs text-[var(--muted)]">{t('protocol.selected')}</p>
              <p className="font-medium">{active.name}</p>
              <p className="text-sm text-[var(--muted)]">{active.ticketType} · {seatOf(active) ? labels.get(seatOf(active)!) : t('seats.noSeat')}</p>
              <p className="text-xs text-[var(--muted)]">{t('protocol.pickSeat')}</p>
              {seatOf(active) !== null && (
                <Button size="sm" variant="outline" onClick={() => setDraft({ ...draft, [active.registrationId]: null })}>
                  <UserMinus className="size-4" aria-hidden />{t('protocol.removeSeat')}
                </Button>
              )}
            </CardBody>
          </Card>
        )}

        <Card>
          <CardBody className="space-y-3">
            <h2 className="font-medium">{waiting.length === 0 ? t('protocol.allSeated') : t('protocol.waiting', { count: waiting.length })}</h2>
            {waiting.length > 0 && (
              <ul className="grid max-h-96 gap-1 overflow-y-auto sm:grid-cols-2 2xl:grid-cols-1" aria-label={t('protocol.waitingList')}>
                {waiting.map((person) => (
                  <li key={person.registrationId}>
                    <button
                      type="button"
                      disabled={!editable || !person.canSit}
                      aria-pressed={person.registrationId === activeId}
                      onClick={() => setActiveId(person.registrationId)}
                      className={cn('w-full rounded-lg border px-3 py-2 text-start text-sm transition-colors disabled:cursor-default disabled:opacity-60', person.registrationId === activeId ? 'border-gold-500 bg-gold-100/50 dark:bg-gold-500/10' : 'border-transparent hover:border-[var(--border)]')}
                    >
                      <span className="block font-medium">{person.name}</span>
                      <span className="block text-xs text-[var(--muted)]">{person.ticketType}{!person.canSit && ` · ${t('seats.afterApproval')}`}</span>
                    </button>
                  </li>
                ))}
              </ul>
            )}
          </CardBody>
        </Card>
      </aside>

      <div className="min-w-0 space-y-4">
        {notice && <Alert tone={notice.tone}>{notice.text}</Alert>}
        <Card>
          <CardBody className="space-y-6 p-5 sm:p-8">
            <SeatMap sections={sections} stateOf={stateOf} onSelect={editable ? select : undefined} />
            <SeatLegend groupLabel={t('protocol.seated')} />
          </CardBody>
        </Card>

        {editable && (
          <div className="sticky bottom-4 flex flex-wrap items-center justify-end gap-3 rounded-lg border border-[var(--border)] bg-[var(--surface)] p-3 shadow-lg">
            <p className="me-auto text-sm text-[var(--muted)]">{changed.length > 0 ? t('seats.unsaved', { count: changed.length }) : t('protocol.hint')}</p>
            {changed.length > 0 && <Button variant="ghost" onClick={() => { setDraft({}); setActiveId(null) }}>{t('seats.discard')}</Button>}
            <Button variant="gold" disabled={changed.length === 0 || save.isPending} onClick={() => save.mutate(changed.map((person) => ({ registrationId: person.registrationId, seatId: seatOf(person) })))}>
              <Armchair className="size-4" aria-hidden />{t('seats.save')}
            </Button>
          </div>
        )}
      </div>
    </div>
  )
}
