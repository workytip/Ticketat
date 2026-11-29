import { useTranslation } from 'react-i18next'
import { Button } from '@/components/ui/button'

/** Previous / next for Laravel paginated lists. Renders nothing for a single page. */
export function Pagination({ page, lastPage, onChange }: { page: number; lastPage: number; onChange: (page: number) => void }) {
  const { t } = useTranslation()
  if (lastPage <= 1) return null

  return (
    <nav className="flex items-center justify-center gap-4" aria-label={t('events.pagination')}>
      <Button variant="outline" size="sm" disabled={page <= 1} onClick={() => onChange(page - 1)}>{t('events.previous')}</Button>
      <span className="text-sm text-[var(--muted)]">{t('events.page', { page, pages: lastPage })}</span>
      <Button variant="outline" size="sm" disabled={page >= lastPage} onClick={() => onChange(page + 1)}>{t('events.next')}</Button>
    </nav>
  )
}
