import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { tokenStore } from '@/lib/api'
import { mockApi, renderRoute } from '@/test/render'
import type { Invitation, Organization, OrganizerEvent, OrganizerRegistration, OrganizerSeatMap } from '../types'

const me = { 'GET /auth/me': { body: { data: { id: 1, name: 'Sara Ali', email: 'sara@example.com', emailVerifiedAt: null, createdAt: '2026-11-01T10:00:00+00:00' } } } }
const org = (role: Organization['role'] = 'owner'): Organization => ({ id: 1, name: 'Cairo University', slug: 'cairo-university', role, createdAt: '2026-11-01T10:00:00+00:00' })
const base = '/organizations/cairo-university/events/7'
const page = (meta: Partial<{ total: number; lastPage: number }> = {}) => ({ links: {}, meta: { currentPage: 1, lastPage: 1, perPage: 25, from: 1, to: 1, total: 0, ...meta } })

const event: OrganizerEvent = {
  id: 7, title: 'Graduation 2026', slug: 'graduation-2026', description: null, status: 'published', accessMode: 'invite_only', seatingMode: 'assigned',
  currency: 'EGP', startsAt: '2026-12-28T16:00:00+00:00', endsAt: '2026-12-28T19:00:00+00:00', refundDeadline: null, timezone: 'Africa/Cairo', publishedAt: '2026-11-20T10:00:00+00:00',
  venue: { id: 3, name: 'Grand Hall', city: 'Giza' }, createdAt: '2026-11-01T10:00:00+00:00',
  ticketTypes: [
    { id: 1, name: 'Graduate', price: 0, isFree: true, capacity: 20, requiresApproval: true, sectionIds: [1] },
    { id: 2, name: 'Guest', price: 15000, isFree: false, capacity: 36, requiresApproval: false, sectionIds: [2] },
  ],
}

const registration = (overrides: Partial<OrganizerRegistration> = {}): OrganizerRegistration => ({
  id: 12, reference: 'TK-7Q2M9XKA', status: 'pending_approval', name: 'Mona Kamal', email: 'mona@example.com', phone: null, company: 'Faculty of Engineering', jobTitle: null,
  ticketType: { id: 1, name: 'Graduate' }, hasAccount: false, source: 'public', guestOf: null, seat: null, checkedInAt: null, expiresAt: null, confirmedAt: null,
  decidedAt: null, rejectionReason: null, cancelledAt: null, createdAt: '2026-11-28T21:05:00+00:00', ...overrides,
})

/** Organization, event and the pending count every event tab loads. */
const eventRoutes = (role: Organization['role'] = 'owner', pending = 0) => ({
  ...me,
  'GET /organizations/cairo-university': { body: { data: org(role) } },
  [`GET ${base}`]: { body: { data: event } },
  [`GET ${base}/registrations`]: { body: { data: [], ...page({ total: pending }) } },
})

const sent = (calls: ReturnType<typeof mockApi>, method: string, path: string) =>
  JSON.parse(calls.find((c) => c.method === method && c.url.pathname.endsWith(path))!.init.body as string)

beforeEach(() => tokenStore.set('1|token'))

describe('event tabs', () => {
  it('show owners every section, with the number waiting for approval', async () => {
    mockApi({ ...eventRoutes('owner', 3), [`GET /organizations/cairo-university/venues/3`]: { body: { data: { id: 3, sections: [] } } } })
    renderRoute('/dashboard/cairo-university/events/7')

    const tabs = within(await screen.findByRole('navigation', { name: 'Event sections' }))
    // The count comes from a second, cheap request (perPage=1)
    expect(await tabs.findByLabelText('3 registrations waiting for approval')).toBeInTheDocument()
    expect(tabs.getAllByRole('link').map((link) => link.textContent)).toEqual(['Setup', 'Attendees3', 'Invitations', 'Seating', 'Payments', 'Check-in'])
  })

  it('show staff only what the API lets them see', async () => {
    mockApi({ ...eventRoutes('staff'), [`GET /organizations/cairo-university/venues/3`]: { body: { data: { id: 3, sections: [] } } } })
    renderRoute('/dashboard/cairo-university/events/7')

    const tabs = within(await screen.findByRole('navigation', { name: 'Event sections' }))
    expect(tabs.getAllByRole('link').map((link) => link.textContent)).toEqual(['Setup', 'Attendees', 'Seating', 'Check-in'])
  })
})

describe('attendees', () => {
  it('approves a pending registration', async () => {
    const calls = mockApi({
      ...eventRoutes(),
      [`GET ${base}/registrations`]: { body: { data: [registration()], ...page({ total: 1 }) } },
      [`POST ${base}/registrations/12/approve`]: { body: { data: registration({ status: 'confirmed' }) } },
    })
    renderRoute('/dashboard/cairo-university/events/7/attendees')

    await userEvent.click(await screen.findByRole('button', { name: 'Approve Mona Kamal' }))

    expect(await screen.findByText('Mona Kamal is approved.')).toBeInTheDocument()
    expect(calls.some((c) => c.method === 'POST' && c.url.pathname.endsWith('/registrations/12/approve'))).toBe(true)
  })

  it('rejects with a reason after confirming', async () => {
    const calls = mockApi({
      ...eventRoutes(),
      [`GET ${base}/registrations`]: { body: { data: [registration()], ...page({ total: 1 }) } },
      [`POST ${base}/registrations/12/reject`]: { body: { data: registration({ status: 'rejected' }) } },
    })
    renderRoute('/dashboard/cairo-university/events/7/attendees')

    await userEvent.click(await screen.findByRole('button', { name: 'Reject Mona Kamal' }))
    const dialog = screen.getByRole('alertdialog')
    await userEvent.type(within(dialog).getByLabelText(/Reason/), 'The ceremony is for graduates only.')
    await userEvent.click(within(dialog).getByRole('button', { name: 'Reject' }))

    expect(await screen.findByText('Mona Kamal was rejected.')).toBeInTheDocument()
    expect(sent(calls, 'POST', '/reject')).toEqual({ reason: 'The ceremony is for graduates only.' })
  })

  it('filters by status through the URL', async () => {
    const calls = mockApi({ ...eventRoutes(), [`GET ${base}/registrations`]: { body: { data: [registration()], ...page({ total: 1 }) } } })
    const { router } = renderRoute('/dashboard/cairo-university/events/7/attendees')

    await userEvent.selectOptions(await screen.findByLabelText('Status'), 'confirmed')

    expect(router.state.location.search).toBe('?status=confirmed')
    await waitFor(() => expect(calls.some((c) => c.url.searchParams.get('status') === 'confirmed' && c.url.searchParams.get('perPage') === '25')).toBe(true))
  })

  it('offers refunds for paid tickets only, and never to staff', async () => {
    const rows = [registration({ status: 'confirmed' }), registration({ id: 13, name: 'Omar Hassan', status: 'confirmed', ticketType: { id: 2, name: 'Guest' } })]
    mockApi({ ...eventRoutes(), [`GET ${base}/registrations`]: { body: { data: rows, ...page({ total: 2 }) } } })
    renderRoute('/dashboard/cairo-university/events/7/attendees')

    expect(await screen.findByRole('button', { name: 'Refund Omar Hassan' })).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Refund Mona Kamal' })).not.toBeInTheDocument()
  })
})

describe('invitations', () => {
  const invitation = (overrides: Partial<Invitation> = {}): Invitation => ({
    id: 1, email: 'ahmed@example.com', name: 'Ahmed Ali', status: 'pending', ticketTypeId: 1, guestTicketTypeId: 2, guestAllowance: 2,
    expiresAt: '2026-12-28T16:00:00+00:00', sentAt: '2026-11-28T21:18:09+00:00', respondedAt: null, ...overrides,
  })
  const summary = { pending: 1, accepted: 0, declined: 0, revoked: 0, expired: 0 }

  it('sends a pasted list with guests and reports who was skipped', async () => {
    const calls = mockApi({
      ...eventRoutes(),
      [`GET ${base}/invitations`]: { body: { data: [invitation()], ...page({ total: 1 }), summary } },
      [`POST ${base}/invitations`]: { status: 201, body: { data: [invitation({ id: 2, email: 'mona@example.com' })], skipped: [{ email: 'ahmed@example.com', reason: 'Already has a live invitation for this event.' }] } },
    })
    renderRoute('/dashboard/cairo-university/events/7/invitations')

    await userEvent.type(await screen.findByLabelText('People to invite'), 'ahmed@example.com, Ahmed Ali\nMona Kamal <mona@example.com>\nnot an email')
    expect(screen.getByText(/2 people · 1 line has no valid email/)).toBeInTheDocument()

    await userEvent.selectOptions(screen.getByLabelText('Their ticket'), '1')
    await userEvent.clear(screen.getByLabelText('Guests each'))
    await userEvent.type(screen.getByLabelText('Guests each'), '2')
    await userEvent.selectOptions(screen.getByLabelText("Guests' ticket"), '2')
    await userEvent.type(screen.getByLabelText('Answer by (optional)'), '2026-12-20T23:59')
    await userEvent.click(screen.getByRole('button', { name: 'Send 2 invitations' }))

    expect(await screen.findByText('1 invitation sent.')).toBeInTheDocument()
    expect(screen.getByText(/Already has a live invitation/)).toBeInTheDocument()
    expect(sent(calls, 'POST', '/invitations')).toEqual({
      ticketTypeId: 1, guestTicketTypeId: 2, guestAllowance: 2, expiresAt: '2026-12-20T21:59:00Z',
      invitations: [{ email: 'ahmed@example.com', name: 'Ahmed Ali' }, { email: 'mona@example.com', name: 'Mona Kamal' }],
    })
  })

  it('withdraws a pending invitation after confirming', async () => {
    const calls = mockApi({
      ...eventRoutes(),
      [`GET ${base}/invitations`]: { body: { data: [invitation()], ...page({ total: 1 }), summary } },
      [`POST ${base}/invitations/1/revoke`]: { body: { data: invitation({ status: 'revoked' }) } },
    })
    renderRoute('/dashboard/cairo-university/events/7/invitations')

    await userEvent.click(await screen.findByRole('button', { name: 'Withdraw the invitation of ahmed@example.com' }))
    await userEvent.click(within(screen.getByRole('alertdialog')).getByRole('button', { name: 'Withdraw' }))

    expect(await screen.findByText('The invitation of ahmed@example.com was withdrawn.')).toBeInTheDocument()
    expect(calls.some((c) => c.method === 'POST' && c.url.pathname.endsWith('/invitations/1/revoke'))).toBe(true)
  })
})

describe('protocol seating', () => {
  const seat = (id: number, number: number, occupant: OrganizerSeatMap['sections'][0]['rows'][0]['seats'][0]['occupant'] = null) =>
    ({ id, number, label: `A${number}`, taken: occupant !== null, occupant })
  const map: OrganizerSeatMap = {
    seatingMode: 'assigned',
    sections: [
      { id: 1, name: 'Graduates', rows: [{ row: 'A', seats: [seat(1, 1, { registrationId: 20, reference: 'TK-A', name: 'Dr. Ahmed Sami', ticketType: 'Graduate' }), seat(2, 2), seat(3, 3)] }] },
      { id: 2, name: 'Guests', rows: [{ row: 'A', seats: [seat(11, 1), seat(12, 2)] }] },
    ],
    unassigned: [
      { registrationId: 21, reference: 'TK-B', name: 'Eng. Hoda Fouad', ticketType: 'Graduate', status: 'confirmed' },
      { registrationId: 22, reference: 'TK-C', name: 'Nour Hassan', ticketType: 'Graduate', status: 'confirmed' },
      { registrationId: 23, reference: 'TK-D', name: 'Mona Ali', ticketType: 'Guest', status: 'pending_approval' },
    ],
  }
  const graduates = () => within(screen.getByRole('region', { name: 'Graduates' }))

  it('seats people one after another and saves them together', async () => {
    const calls = mockApi({ ...eventRoutes(), [`GET ${base}/seat-map`]: { body: { data: map } }, [`PUT ${base}/seat-assignments`]: { body: { data: map } } })
    renderRoute('/dashboard/cairo-university/events/7/seating')

    expect(await screen.findByText('3 people without a seat')).toBeInTheDocument()
    await userEvent.click(screen.getByRole('button', { name: /Eng. Hoda Fouad/ }))
    // Graduates sit in the graduates section only
    expect(within(screen.getByRole('region', { name: 'Guests' })).getByRole('button', { name: 'Seat A1, Not for this ticket' })).toBeDisabled()
    await userEvent.click(graduates().getByRole('button', { name: 'Seat A2, Available' }))
    // The next person without a seat is picked automatically
    expect(screen.getByRole('button', { name: /Nour Hassan/ })).toHaveAttribute('aria-pressed', 'true')
    await userEvent.click(graduates().getByRole('button', { name: 'Seat A3, Available' }))

    expect(screen.getByText('2 changes not saved yet')).toBeInTheDocument()
    await userEvent.click(screen.getByRole('button', { name: 'Save seats' }))

    expect(await screen.findByText('Your seats are saved.')).toBeInTheDocument()
    expect(sent(calls, 'PUT', '/seat-assignments')).toEqual({ assignments: [{ registrationId: 21, seatId: 2 }, { registrationId: 22, seatId: 3 }] })
  })

  it('moves a seated person and gives their old seat to someone else in one save', async () => {
    const calls = mockApi({ ...eventRoutes(), [`GET ${base}/seat-map`]: { body: { data: map } }, [`PUT ${base}/seat-assignments`]: { body: { data: map } } })
    renderRoute('/dashboard/cairo-university/events/7/seating')

    await userEvent.click(await screen.findByRole('button', { name: 'Seat A1, Dr. Ahmed Sami' }))
    await userEvent.click(graduates().getByRole('button', { name: 'Seat A3, Available' }))
    await userEvent.click(screen.getByRole('button', { name: /Eng. Hoda Fouad/ }))
    await userEvent.click(graduates().getByRole('button', { name: 'Seat A1, Available' }))
    await userEvent.click(screen.getByRole('button', { name: 'Save seats' }))

    await screen.findByText('Your seats are saved.')
    expect(sent(calls, 'PUT', '/seat-assignments').assignments).toEqual(expect.arrayContaining([{ registrationId: 20, seatId: 3 }, { registrationId: 21, seatId: 1 }]))
  })

  it('cannot seat someone still waiting for approval', async () => {
    mockApi({ ...eventRoutes(), [`GET ${base}/seat-map`]: { body: { data: map } } })
    renderRoute('/dashboard/cairo-university/events/7/seating')

    expect(await screen.findByRole('button', { name: /Mona Ali/ })).toBeDisabled()
  })
})

describe('payments', () => {
  it('shows the money summary and refunds', async () => {
    mockApi({
      ...eventRoutes(),
      [`GET ${base}/payments`]: {
        body: {
          data: [{
            id: 1, gateway: 'stripe', status: 'partially_refunded', amount: 30000, refundedAmount: 15000, currency: 'EGP', paidAt: '2026-11-29T10:00:00+00:00', failureReason: null,
            items: [{ reference: 'TK-A', name: 'Ahmed Ali', amount: 15000, refunded: true }, { reference: 'TK-B', name: 'Mona Ali', amount: 15000, refunded: false }],
            refunds: [{ amount: 15000, reason: 'organizer', status: 'succeeded', completedAt: '2026-11-29T12:00:00+00:00' }],
            createdAt: '2026-11-29T09:58:00+00:00',
          }],
          ...page({ total: 1 }),
          summary: { currency: 'EGP', collected: 30000, refunded: 15000, net: 15000, payments: 1 },
        },
      },
    })
    renderRoute('/dashboard/cairo-university/events/7/payments')

    expect(await screen.findByText('Ahmed Ali and Mona Ali')).toBeInTheDocument()
    expect(screen.getByText('Collected').nextSibling).toHaveTextContent('EGP 300')
    expect(screen.getByText('Net').nextSibling).toHaveTextContent('EGP 150')
    expect(screen.getByText(/Refund EGP 150 \(by the organizer\)/)).toBeInTheDocument()
  })
})
