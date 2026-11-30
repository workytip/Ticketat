import { currentLanguage } from '@/i18n'

const BASE_URL = (import.meta.env.VITE_API_URL ?? 'http://localhost:8000/api/v1').replace(/\/$/, '')
const TOKEN_KEY = 'ticketat.token'

/**
 * An API error with what the UI needs: the HTTP status, the server's message
 * (already in the user's language), and per-field validation errors (422).
 */
export class ApiError extends Error {
  readonly status: number
  readonly errors: Record<string, string[]>
  readonly body: unknown

  constructor(status: number, message: string, errors: Record<string, string[]> = {}, body: unknown = null) {
    super(message)
    this.name = 'ApiError'
    this.status = status
    this.errors = errors
    this.body = body
  }

  /** 0 = the request never reached the server (offline, CORS, DNS). */
  get isNetworkError(): boolean {
    return this.status === 0
  }
}

/**
 * The Sanctum token lives in localStorage so the app survives reloads.
 * Trade-off: any XSS could read it; React escapes output and we never inject raw HTML
 * from users. Cookie-based Sanctum SPA auth is the alternative if the API and the web
 * app share a domain.
 */
export const tokenStore = {
  get(): string | null {
    try {
      return localStorage.getItem(TOKEN_KEY)
    } catch {
      return null
    }
  },
  set(token: string | null): void {
    try {
      if (token) localStorage.setItem(TOKEN_KEY, token)
      else localStorage.removeItem(TOKEN_KEY)
    } catch {
      // Without storage the user stays signed in for this page only
    }
  },
}

type RequestOptions = {
  method?: 'GET' | 'POST' | 'PUT' | 'PATCH' | 'DELETE'
  body?: unknown
  query?: Record<string, string | number | undefined | null>
  signal?: AbortSignal
  /** Another service with the same conventions (the check-in service). Default: the API. */
  baseUrl?: string
  /** Bearer token for that service. Default: the signed-in user's API token. */
  token?: string
}

export async function api<T>(path: string, { method = 'GET', body, query, signal, baseUrl = BASE_URL, token = tokenStore.get() ?? undefined }: RequestOptions = {}): Promise<T> {
  const url = new URL(baseUrl.replace(/\/$/, '') + path)
  for (const [key, value] of Object.entries(query ?? {})) {
    if (value !== undefined && value !== null && value !== '') url.searchParams.set(key, String(value))
  }

  const headers: Record<string, string> = { Accept: 'application/json', 'Accept-Language': currentLanguage() }
  if (body !== undefined) headers['Content-Type'] = 'application/json'
  if (token) headers.Authorization = `Bearer ${token}`

  let response: Response
  try {
    response = await fetch(url, { method, headers, body: body === undefined ? undefined : JSON.stringify(body), signal })
  } catch (error) {
    if (error instanceof DOMException && error.name === 'AbortError') throw error
    throw new ApiError(0, 'network')
  }

  const data: unknown = response.status === 204 ? null : await response.json().catch(() => null)

  if (!response.ok) {
    const payload = (data ?? {}) as { message?: string; errors?: Record<string, string[]> }
    throw new ApiError(response.status, payload.message ?? response.statusText, payload.errors ?? {}, data)
  }

  return data as T
}

/** Laravel pagination meta (camelCase, see docs/api/conventions.md). */
export type Paginated<T> = {
  data: T[]
  meta: { currentPage: number; lastPage: number; perPage: number; from: number | null; to: number | null; total: number }
}
