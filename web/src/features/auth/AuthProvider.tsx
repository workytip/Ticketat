import { useQuery, useQueryClient } from '@tanstack/react-query'
import { type ReactNode, useCallback, useMemo, useState } from 'react'
import { api, ApiError, tokenStore } from '@/lib/api'
import { AuthContext, type AuthContextValue, type User } from './auth-context'

type AuthResponse = { data: { user: User; token: string; tokenType: 'Bearer' } }

/** Each browser is one "device" for Sanctum tokens. */
const DEVICE_NAME = 'web'

export function AuthProvider({ children }: { children: ReactNode }) {
  const queryClient = useQueryClient()
  const [token, setToken] = useState(() => tokenStore.get())

  const me = useQuery({
    queryKey: ['me', token],
    enabled: token !== null,
    queryFn: async () => (await api<{ data: User }>('/auth/me')).data,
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
      queryClient.setQueryData(['me', response.data.token], response.data.user)

      return response.data.user
    },
    [queryClient],
  )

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
        queryClient.clear()
      },
    }),
    [me.data, me.isPending, token, signIn, queryClient],
  )

  return <AuthContext value={value}>{children}</AuthContext>
}

