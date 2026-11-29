import { screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { tokenStore } from '@/lib/api'
import { mockApi, renderRoute } from '@/test/render'

const user = { id: 1, name: 'Sara Ali', email: 'sara@example.com', emailVerifiedAt: null, createdAt: '2026-11-29T10:00:00+00:00' }

describe('login', () => {
  it('signs in, stores the token and goes home', async () => {
    const calls = mockApi({
      'POST /auth/login': { body: { data: { user, token: '1|abc', tokenType: 'Bearer' } } },
      'GET /events': { body: { data: [], meta: { currentPage: 1, lastPage: 1, perPage: 12, from: null, to: null, total: 0 } } },
    })
    const { router } = renderRoute('/login')

    await userEvent.type(await screen.findByLabelText('Email'), 'sara@example.com')
    await userEvent.type(screen.getByLabelText('Password'), 'Secret-Pass-2026')
    await userEvent.click(screen.getByRole('button', { name: 'Sign in' }))

    await waitFor(() => expect(router.state.location.pathname).toBe('/events'))
    expect(tokenStore.get()).toBe('1|abc')
    expect(JSON.parse(String(calls[0].init.body))).toEqual({ email: 'sara@example.com', password: 'Secret-Pass-2026', deviceName: 'web' })
    expect(await screen.findByText('Welcome, Sara Ali')).toBeInTheDocument()
  })

  it('shows the API message for wrong credentials', async () => {
    mockApi({ 'POST /auth/login': { status: 401, body: { message: 'These credentials do not match our records.' } } })
    renderRoute('/login')

    await userEvent.type(await screen.findByLabelText('Email'), 'sara@example.com')
    await userEvent.type(screen.getByLabelText('Password'), 'wrong')
    await userEvent.click(screen.getByRole('button', { name: 'Sign in' }))

    expect(await screen.findByRole('alert')).toHaveTextContent('These credentials do not match our records.')
  })

  it('validates before sending', async () => {
    const calls = mockApi({})
    renderRoute('/login')

    await userEvent.click(await screen.findByRole('button', { name: 'Sign in' }))

    expect(await screen.findByText('Enter a valid email address.')).toBeInTheDocument()
    expect(calls).toHaveLength(0)
  })
})

describe('register', () => {
  it('puts server validation errors on the matching fields', async () => {
    mockApi({ 'POST /auth/register': { status: 422, body: { message: 'The email has already been taken.', errors: { email: ['The email has already been taken.'] } } } })
    renderRoute('/register')

    await userEvent.type(await screen.findByLabelText('Full name'), 'Sara Ali')
    await userEvent.type(screen.getByLabelText('Email'), 'sara@example.com')
    await userEvent.type(screen.getByLabelText('Password'), 'Secret-Pass-2026')
    await userEvent.type(screen.getByLabelText('Confirm password'), 'Secret-Pass-2026')
    await userEvent.click(screen.getByRole('button', { name: 'Create account' }))

    expect(await screen.findByText('The email has already been taken.')).toBeInTheDocument()
    expect(screen.getByLabelText('Email')).toHaveAttribute('aria-invalid', 'true')
    expect(screen.queryByRole('alert')).not.toBeInTheDocument()
  })

  it('checks that passwords match', async () => {
    mockApi({})
    renderRoute('/register')

    await userEvent.type(await screen.findByLabelText('Password'), 'Secret-Pass-2026')
    await userEvent.type(screen.getByLabelText('Confirm password'), 'Other-Pass-2026')
    await userEvent.click(screen.getByRole('button', { name: 'Create account' }))

    expect(await screen.findByText('Passwords do not match.')).toBeInTheDocument()
  })
})

it('forgets a token the API no longer accepts', async () => {
  tokenStore.set('1|expired')
  mockApi({
    'GET /auth/me': { status: 401, body: { message: 'Unauthenticated.' } },
    'GET /events': { body: { data: [], meta: { currentPage: 1, lastPage: 1, perPage: 12, from: null, to: null, total: 0 } } },
  })
  renderRoute('/events')

  await waitFor(() => expect(tokenStore.get()).toBeNull())
  expect(await screen.findByRole('link', { name: 'Sign in' })).toBeInTheDocument()
})
