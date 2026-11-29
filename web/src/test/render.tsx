import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { render } from '@testing-library/react'
import { createMemoryRouter, RouterProvider } from 'react-router'
import { AuthProvider } from '@/features/auth/AuthProvider'
import { routes } from '@/router'

/** Render the real app routes at a URL, with fresh providers. */
export function renderRoute(path: string) {
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  const router = createMemoryRouter(routes, { initialEntries: [path] })

  return {
    router,
    ...render(
      <QueryClientProvider client={queryClient}>
        <AuthProvider>
          <RouterProvider router={router} />
        </AuthProvider>
      </QueryClientProvider>,
    ),
  }
}

type FakeResponse = { status?: number; body?: unknown }

/**
 * Replace fetch with canned responses by "METHOD path". Records every call.
 */
export function mockApi(routes: Record<string, FakeResponse | ((init: RequestInit) => FakeResponse)>) {
  const calls: { method: string; url: URL; init: RequestInit }[] = []

  vi.stubGlobal('fetch', vi.fn(async (input: URL | string, init: RequestInit = {}) => {
    const url = new URL(String(input))
    const method = init.method ?? 'GET'
    calls.push({ method, url, init })
    const handler = routes[`${method} ${url.pathname.replace('/api/v1', '')}`]
    const result = typeof handler === 'function' ? handler(init) : handler ?? { status: 404, body: { message: 'Not found.' } }

    return new Response(JSON.stringify(result.body ?? {}), { status: result.status ?? 200, headers: { 'Content-Type': 'application/json' } })
  }))

  return calls
}
