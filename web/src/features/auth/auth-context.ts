import { createContext, use } from 'react'

export type User = { id: number; name: string; email: string; emailVerifiedAt: string | null; createdAt: string; isAdmin?: boolean }

export type AuthContextValue = {
  user: User | null
  isLoading: boolean
  login: (input: { email: string; password: string }) => Promise<User>
  register: (input: { name: string; email: string; password: string; passwordConfirmation: string }) => Promise<User>
  logout: () => Promise<void>
}

export const AuthContext = createContext<AuthContextValue | null>(null)

export function useAuth(): AuthContextValue {
  const context = use(AuthContext)
  if (!context) throw new Error('useAuth must be used inside <AuthProvider>')

  return context
}
