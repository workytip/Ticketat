import { useTranslation } from 'react-i18next'
import { cn } from '@/lib/utils'
import type { Seat, Section } from './types'

export type SeatState =
  | { kind: 'free' }
  | { kind: 'taken' }
  | { kind: 'unavailable' }
  /** Held (or about to be) by someone in the attendee's group */
  | { kind: 'group'; name: string; active: boolean }

type SeatMapProps = {
  sections: Section[]
  stateOf: (seat: Seat, section: Section) => SeatState
  onSelect?: (seat: Seat) => void
}

const styles: Record<SeatState['kind'], string> = {
  free: 'border-navy-300 bg-[var(--surface)] hover:border-gold-500 hover:bg-gold-100 dark:border-navy-500',
  taken: 'border-transparent bg-[var(--border)] text-transparent',
  unavailable: 'border-dashed border-[var(--border)] bg-transparent text-[var(--muted)] opacity-40',
  group: 'border-navy-800 bg-navy-800 text-white dark:border-navy-200 dark:bg-navy-200 dark:text-navy-950',
}

/**
 * A venue's sections drawn as rows of seats, facing the stage.
 *
 * The map is always laid out left to right, also in Arabic: it is a picture of the hall,
 * and mirroring it would put seat A1 on the wrong side of the room.
 */
export function SeatMap({ sections, stateOf, onSelect }: SeatMapProps) {
  const { t } = useTranslation()

  return (
    <div className="space-y-8">
      <div dir="ltr" className="mx-auto w-2/3 rounded-b-3xl bg-navy-900 py-2 text-center text-xs tracking-[0.3em] text-gold-400 uppercase dark:bg-navy-700">
        {t('seats.stage')}
      </div>

      {sections.map((section) => (
        <section key={section.id} aria-labelledby={`section-${section.id}`}>
          <h3 id={`section-${section.id}`} className="mb-3 text-center font-serif text-lg">{section.name}</h3>
          <div dir="ltr" className="overflow-x-auto pb-2">
            <div className="mx-auto w-max space-y-1.5">
              {section.rows.map((row) => (
                <div key={row.row} className="flex items-center gap-1.5">
                  <span className="w-6 text-center text-xs text-[var(--muted)]" aria-hidden>{row.row}</span>
                  {row.seats.map((seat) => {
                    const state = stateOf(seat, section)
                    const disabled = !onSelect || state.kind === 'taken' || state.kind === 'unavailable'

                    return (
                      <button
                        key={seat.id}
                        type="button"
                        disabled={disabled}
                        aria-pressed={state.kind === 'group' ? true : undefined}
                        aria-label={t('seats.seatLabel', { label: seat.label, state: state.kind === 'group' ? t('seats.state.group', { name: state.name }) : t(`seats.state.${state.kind}`) })}
                        title={seat.label}
                        onClick={() => onSelect?.(seat)}
                        className={cn(
                          'grid size-8 place-items-center rounded-t-lg rounded-b-sm border text-[11px] font-medium transition-colors disabled:cursor-default',
                          styles[state.kind],
                          state.kind === 'group' && state.active && 'border-gold-500 bg-gold-500 text-navy-950 dark:border-gold-400 dark:bg-gold-400',
                        )}
                      >
                        {state.kind === 'group' ? initials(state.name) : seat.number}
                      </button>
                    )
                  })}
                  <span className="w-6 text-center text-xs text-[var(--muted)]" aria-hidden>{row.row}</span>
                </div>
              ))}
            </div>
          </div>
        </section>
      ))}
    </div>
  )
}

/** `groupLabel`: what a seat held by "your" people means on this page (your group, or seated guests for organizers). */
export function SeatLegend({ groupLabel }: { groupLabel?: string } = {}) {
  const { t } = useTranslation()
  const items: [string, string][] = [
    [styles.free, t('seats.state.free')],
    [styles.taken, t('seats.state.taken')],
    ['border-gold-500 bg-gold-500', t('seats.legendChoosing')],
    [styles.group, groupLabel ?? t('seats.legendGroup')],
    [styles.unavailable, t('seats.state.unavailable')],
  ]

  return (
    <ul className="flex flex-wrap gap-x-5 gap-y-2 text-xs text-[var(--muted)]">
      {items.map(([style, label]) => (
        <li key={label} className="flex items-center gap-2">
          <span className={cn('inline-block size-4 rounded-t-md rounded-b-sm border', style)} aria-hidden />
          {label}
        </li>
      ))}
    </ul>
  )
}

function initials(name: string): string {
  return name.split(/\s+/).filter(Boolean).slice(0, 2).map((part) => part[0]).join('').toUpperCase()
}
