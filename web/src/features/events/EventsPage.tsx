import { keepPreviousData, useQuery } from '@tanstack/react-query'
import { Search } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { useSearchParams } from 'react-router'
import { Alert } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { api, ApiError, type Paginated } from '@/lib/api'
import { EventCard } from './EventCard'
import type { PublicEvent } from './types'

/**
 * Public event list. Filters live in the URL (?search=&city=&page=) so results can be
 * shared and the back button works.
 */
export function EventsPage() {
  const { t, i18n } = useTranslation()
  const [params, setParams] = useSearchParams()
  const search = params.get('search') ?? ''
  const city = params.get('city') ?? ''
  const page = Number(params.get('page') ?? 1)

  const events = useQuery({
    queryKey: ['events', { search, city, page, language: i18n.language }],
    queryFn: ({ signal }) => api<Paginated<PublicEvent>>('/events', { query: { search, city, page, perPage: 12 }, signal }),
    placeholderData: keepPreviousData,
  })

  const update = (changes: Record<string, string>) => {
    const next = new URLSearchParams(params)
    for (const [key, value] of Object.entries(changes)) {
      if (value) next.set(key, value)
      else next.delete(key)
    }
    setParams(next)
  }

  return (
    <div className="space-y-8">
      <header className="space-y-2">
        <h1 className="font-serif text-4xl text-navy-900 dark:text-white">{t('events.title')}</h1>
        <p className="text-[var(--muted)]">{t('events.subtitle')}</p>
      </header>

      <form
        role="search"
        className="grid gap-3 sm:grid-cols-[1fr_200px_auto]"
        onSubmit={(e) => {
          e.preventDefault()
          const form = new FormData(e.currentTarget)
          update({ search: String(form.get('search') ?? ''), city: String(form.get('city') ?? ''), page: '' })
        }}
      >
        <Input name="search" defaultValue={search} placeholder={t('events.search')} aria-label={t('events.search')} />
        <Input name="city" defaultValue={city} placeholder={t('events.city')} aria-label={t('events.city')} />
        <Button type="submit" variant="gold"><Search className="size-4" aria-hidden />{t('events.search')}</Button>
      </form>

      {events.isError && <Alert>{events.error instanceof ApiError && events.error.isNetworkError ? t('errors.network') : t('errors.generic')}</Alert>}

      {events.isPending && (
        <div className="grid gap-4 md:grid-cols-2" aria-busy="true">
          {Array.from({ length: 4 }, (_, i) => <div key={i} className="h-40 animate-pulse rounded-[var(--radius-card)] bg-[var(--border)]" />)}
        </div>
      )}

      {events.data && events.data.data.length === 0 && <p className="py-12 text-center text-[var(--muted)]">{t('events.empty')}</p>}

      {events.data && events.data.data.length > 0 && (
        <>
          <ul className="grid gap-4 md:grid-cols-2">
            {events.data.data.map((event) => <li key={event.slug} className="relative"><EventCard event={event} /></li>)}
          </ul>
          {events.data.meta.lastPage > 1 && (
            <nav className="flex items-center justify-center gap-4" aria-label="pagination">
              <Button variant="outline" size="sm" disabled={page <= 1} onClick={() => update({ page: String(page - 1) })}>{t('events.previous')}</Button>
              <span className="text-sm text-[var(--muted)]">{t('events.page', { page, pages: events.data.meta.lastPage })}</span>
              <Button variant="outline" size="sm" disabled={page >= events.data.meta.lastPage} onClick={() => update({ page: String(page + 1) })}>{t('events.next')}</Button>
            </nav>
          )}
        </>
      )}
    </div>
  )
}
