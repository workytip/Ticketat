import { screen } from '@testing-library/react'
import { tokenStore } from '@/lib/api'
import { mockApi, renderRoute } from '@/test/render'
import type { AdminOverview } from './types'

const user = (isAdmin: boolean) => ({
  'GET /auth/me': { body: { data: { id: 1, name: 'Marwa', email: 'marwa@example.com', emailVerifiedAt: null, createdAt: '2026-11-01T10:00:00+00:00', isAdmin } } },
})

const overview: AdminOverview = {
  totals: { users: 12, organizations: 3, events: 9, publishedEvents: 7, registrations: 140, confirmedRegistrations: 120, checkIns: 31 },
  money: [{ gateway: 'kashier', currency: 'EGP', payments: 4, collected: 400000, refunded: 100000, net: 300000 }],
  health: { failedRefunds: 1, stuckRefunds: 0, unpublishedEvents: 0, oldestUnpublishedAt: null, checkIn: { status: 'ready', lag: 0 } },
}

beforeEach(() => tokenStore.set('1|token'))

describe('platform admin', () => {
  it('shows the totals, the money per gateway, and flags what needs a person', async () => {
    mockApi({ ...user(true), 'GET /admin/overview': { body: overview } })
    renderRoute('/admin')

    expect(await screen.findByText('140')).toBeInTheDocument()
    expect(screen.getByRole('link', { name: 'Admin' })).toBeInTheDocument()
    expect(screen.getByText(/Kashier · EGP/)).toBeInTheDocument()
    // The one non-zero health line stands out
    expect(screen.getByText('Failed refunds (need a person)').nextSibling).toHaveClass('text-[var(--danger)]')
  })

  it('shows nothing to a user who is not an admin, and no admin link', async () => {
    mockApi(user(false))
    renderRoute('/admin')

    expect(await screen.findByText('Page not found.')).toBeInTheDocument()
    expect(screen.queryByRole('link', { name: 'Admin' })).not.toBeInTheDocument()
  })
})
