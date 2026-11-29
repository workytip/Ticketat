import { useSearchParams } from 'react-router'

/**
 * List filters kept in the URL (?status=&search=&page=), so a filtered list can be shared,
 * reloaded, and the back button works. Changing any filter except the page goes back to page 1.
 */
export function useUrlFilters<K extends string>(keys: readonly K[]) {
  const [params, setParams] = useSearchParams()
  const values = Object.fromEntries(keys.map((key) => [key, params.get(key) ?? ''])) as Record<K, string>
  const page = Math.max(1, Number(params.get('page')) || 1)

  const update = (changes: Partial<Record<K | 'page', string | number>>) => {
    const next = new URLSearchParams(params)
    for (const [key, value] of Object.entries(changes)) {
      if (value === '' || value === undefined || value === null) next.delete(key)
      else next.set(key, String(value))
    }
    if (!('page' in changes)) next.delete('page')
    setParams(next)
  }

  return { values, page, update }
}
