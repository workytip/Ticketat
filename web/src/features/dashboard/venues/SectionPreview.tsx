import { useTranslation } from 'react-i18next'

const MAX_SEATS_DRAWN = 40

/**
 * A small picture of a section's seat grid (rows A, B, C... facing the stage). Drawn with
 * plain elements and hidden from screen readers: the text summary says the same thing.
 * Very wide rows are cut at 40 seats to keep the page light.
 */
export function SectionPreview({ name, rows, seatsPerRow }: { name: string; rows: number; seatsPerRow: number }) {
  const { t } = useTranslation()
  const letters = Array.from({ length: Math.min(Math.max(rows, 0), 26) }, (_, i) => String.fromCharCode(65 + i))
  const drawn = Math.min(Math.max(seatsPerRow, 0), MAX_SEATS_DRAWN)

  return (
    <figure className="space-y-2">
      <figcaption className="flex justify-between gap-2 text-sm">
        <span className="font-medium">{name || t('venues.unnamedSection')}</span>
        <span className="text-[var(--muted)]">{t('venues.sectionSummary', { rows: letters.length, seats: Math.max(seatsPerRow, 0), total: letters.length * Math.max(seatsPerRow, 0) })}</span>
      </figcaption>
      <div dir="ltr" className="overflow-x-auto" aria-hidden>
        <div className="w-max space-y-1">
          {letters.map((letter) => (
            <div key={letter} className="flex items-center gap-1">
              <span className="w-4 text-[10px] text-[var(--muted)]">{letter}</span>
              {Array.from({ length: drawn }, (_, i) => <span key={i} className="size-2.5 rounded-t-sm bg-navy-300 dark:bg-navy-500" />)}
              {seatsPerRow > drawn && <span className="ps-1 text-[10px] text-[var(--muted)]">+{seatsPerRow - drawn}</span>}
            </div>
          ))}
        </div>
      </div>
    </figure>
  )
}
