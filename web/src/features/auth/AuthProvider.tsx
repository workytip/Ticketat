import { useQuery, useQueryClient } from '@tanstack/react-query'
import { type ReactNode, useCallback, useMemo, useState } from 'react'
import { api, ApiError, tokenStore } from '@/lib/api'
import { AuthContext, type AuthContextValue, type User } from './auth-context'

type AuthResponse = { data: { user: User; token: string; tokenType: 'Bearer' } }

/** Each browser is one "device" for Sanctum tokens. */
const DEVICE_NAME = 'web'

/**
 * Who is signed in, for the whole app (read with useAuth()).
 *
 * The signed-in user is not stored in React state: it is a TanStack Query query,
 * GET /auth/me, keyed by the token. So it is cached, deduplicated, and refetched like any
 * other data, and changing the token (login, logout) switches to another query.
 * The token itself lives in localStorage (tokenStore) so a reload keeps the session.
 */
export function AuthProvider({ children }: { children: ReactNode }) {
  const queryClient = useQueryClient()
  const [token, setToken] = useState(() => tokenStore.get())

  const me = useQuery({
    queryKey: ['me', token],
    enabled: token !== null,
    queryFn: async () => (await api<{ data: User }>('/auth/me')).data,
    // Retry network hiccups, but never a 401: the token is simply not valid any more
    retry: (count, error) => !(error instanceof ApiError && error.status === 401) && count < 2,
  })

  // A token the API no longer accepts (logged out elsewhere, expired) is dropped
  if (me.error instanceof ApiError && me.error.status === 401 && token) {
    tokenStore.set(null)
    setToken(null)
  }

  const signIn = useCallback(
    (response: AuthResponse) => {
      tokenStore.set(response.data.token)
      setToken(response.data.token)
      // The login response already contains the user: put it in the cache, so the app
      // does not wait for a GET /auth/me it does not need
      queryClient.setQueryData(['me', response.data.token], response.data.user)
      // ...then refresh it in the background: only /auth/me says whether the user is a
      // platform admin (the login response is built before Sanctum knows who is signed in)
      void queryClient.invalidateQueries({ queryKey: ['me', response.data.token] })

      return response.data.user
    },
    [queryClient],
  )

  // useMemo: the same object as long as nothing in it changed, so components reading the
  // context do not re-render on every render of the provider
  const value = useMemo<AuthContextValue>(
    () => ({
      user: me.data ?? null,
      isLoading: token !== null && me.isPending,
      login: async (input) => signIn(await api<AuthResponse>('/auth/login', { method: 'POST', body: { ...input, deviceName: DEVICE_NAME } })),
      register: async (input) => signIn(await api<AuthResponse>('/auth/register', { method: 'POST', body: { ...input, deviceName: DEVICE_NAME } })),
      logout: async () => {
        await api('/auth/logout', { method: 'POST' }).catch(() => undefined)
        tokenStore.set(null)
        setToken(null)
        // Forget every cached response: the next person on this browser must not see them
        queryClient.clear()
      },
    }),
    [me.data, me.isPending, token, signIn, queryClient],
  )

  return <AuthContext value={value}>{children}</AuthContext>
}

