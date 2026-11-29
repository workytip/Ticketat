import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { tokenStore } from '@/lib/api'
import { mockApi, renderRoute } from '@/test/render'
import type { Organization, OrganizerEvent, Venue } from './types'

const me = { 'GET /auth/me': { body: { data: { id: 1, name: 'Sara Ali', email: 'sara@example.com', emailVerifiedAt: null, createdAt: '2026-11-01T10:00:00+00:00' } } } }
const org = (role: Organization['role'] = 'owner'): Organization => ({ id: 1, name: 'Cairo University', slug: 'cairo-university', role, createdAt: '2026-11-01T10:00:00+00:00' })
const base = '/organizations/cairo-university'

const venue: Venue = {
  id: 3, name: 'Grand Hall', address: null, city: 'Giza', seatCount: 56, createdAt: '2026-11-01T10:00:00+00:00',
  sections: [
    { id: 1, name: 'Graduates', rows: ['A', 'B'], seatsPerRow: 10, seatCount: 20 },
    { id: 2, name: 'Guests', rows: ['A', 'B', 'C'], seatsPerRow: 12, seatCount: 36 },
  ],
}

const event = (overrides: Partial<OrganizerEvent> = {}): OrganizerEvent => ({
  id: 7, title: 'Graduation 2026', slug: 'graduation-2026', description: null, status: 'draft', accessMode: 'invite_only', seatingMode: 'attendee_choice',
  currency: 'EGP', startsAt: '2026-12-28T16:00:00+00:00', endsAt: '2026-12-28T19:00:00+00:00', refundDeadline: null, timezone: 'Africa/Cairo', publishedAt: null,
  venue: { id: 3, name: 'Grand Hall', city: 'Giza' }, ticketTypes: [], createdAt: '2026-11-01T10:00:00+00:00', ...overrides,
})

const body = (calls: ReturnType<typeof mockApi>, method: string, path: string) =>
  JSON.parse(calls.find((c) => c.method === method && c.url.pathname.endsWith(path))!.init.body as string)

beforeEach(() => tokenStore.set('1|token'))

describe('dashboard access', () => {
  it('sends signed-out visitors to sign in', async () => {
    tokenStore.set(null)
    const { router } = renderRoute('/dashboard/cairo-university/events')

    await waitFor(() => expect(router.state.location.pathname).toBe('/login'))
    expect(router.state.location.state).toEqual({ from: '/dashboard/cairo-university/events' })
  })

  it('creates a first organization and opens it', async () => {
    const calls = mockApi({
      ...me,
      'GET /organizations': { body: { data: [] } },
      'POST /organizations': { status: 201, body: { data: org() } },
      [`GET ${base}`]: { body: { data: org() } },
      [`GET ${base}/events`]: { body: { data: [] } },
    })
    const { router } = renderRoute('/dashboard')

    await userEvent.type(await screen.findByLabelText('Organization name'), 'Cairo University')
    await userEvent.click(screen.getByRole('button', { name: 'Create' }))

    await waitFor(() => expect(router.state.location.pathname).toBe('/dashboard/cairo-university/events'))
    expect(await screen.findByText('No events yet.')).toBeInTheDocument()
    expect(body(calls, 'POST', '/organizations')).toEqual({ name: 'Cairo University' })
  })

  it('hides setup actions from staff', async () => {
    mockApi({ ...me, [`GET ${base}`]: { body: { data: org('staff') } }, [`GET ${base}/events`]: { body: { data: [event()] } } })
    renderRoute('/dashboard/cairo-university/events')

    expect(await screen.findByText('Graduation 2026')).toBeInTheDocument()
    expect(screen.getByText('Staff')).toBeInTheDocument()
    expect(screen.queryByRole('link', { name: 'New event' })).not.toBeInTheDocument()
  })
})

describe('venues', () => {
  it('creates a venue with its seat layout', async () => {
    const calls = mockApi({
      ...me,
      [`GET ${base}`]: { body: { data: org() } },
      [`POST ${base}/venues`]: { status: 201, body: { data: venue } },
      [`GET ${base}/venues`]: { body: { data: [venue] } },
    })
    const { router } = renderRoute('/dashboard/cairo-university/venues/new')

    await userEvent.type(await screen.findByLabelText('Venue name'), 'Grand Hall')
    await userEvent.type(screen.getByLabelText('City'), 'Giza')
    await userEvent.type(screen.getByLabelText('Section'), 'Graduates')
    await userEvent.clear(screen.getByLabelText('Rows'))
    await userEvent.type(screen.getByLabelText('Rows'), '2')
    await userEvent.click(screen.getByRole('button', { name: 'Add a section' }))
    const second = screen.getAllByRole('group', { name: /Section 2/ })[0]
    await userEvent.type(within(second).getByLabelText('Section'), 'Guests')
    await userEvent.clear(within(second).getByLabelText('Seats per row'))
    await userEvent.type(within(second).getByLabelText('Seats per row'), '12')

    // 2×10 + 5×12, updated while typing
    expect(screen.getByText('80 seats')).toBeInTheDocument()
    await userEvent.click(screen.getByRole('button', { name: 'Create venue' }))

    await waitFor(() => expect(router.state.location.pathname).toBe('/dashboard/cairo-university/venues/3'))
    expect(body(calls, 'POST', '/venues')).toEqual({
      name: 'Grand Hall', address: '', city: 'Giza',
      sections: [{ name: 'Graduates', rows: 2, seatsPerRow: 10 }, { name: 'Guests', rows: 5, seatsPerRow: 12 }],
    })
  })
})

describe('events', () => {
  it('creates a draft with times in the event timezone', async () => {
    const calls = mockApi({
      ...me,
      [`GET ${base}`]: { body: { data: org() } },
      [`GET ${base}/venues`]: { body: { data: [venue] } },
      [`POST ${base}/events`]: { status: 201, body: { data: event() } },
      [`GET ${base}/venues/3`]: { body: { data: venue } },
    })
    const { router } = renderRoute('/dashboard/cairo-university/events/new')

    await userEvent.type(await screen.findByLabelText('Title'), 'Graduation 2026')
    await userEvent.selectOptions(await screen.findByLabelText('Venue'), '3')
    await userEvent.click(screen.getByLabelText(/Invitation only/))
    await userEvent.click(screen.getByLabelText(/Attendees choose seats/))
    await userEvent.type(screen.getByLabelText('Starts'), '2026-12-28T18:00')
    await userEvent.type(screen.getByLabelText('Ends'), '2026-12-28T21:00')
    await userEvent.click(screen.getByRole('button', { name: 'Create draft' }))

    await waitFor(() => expect(router.state.location.pathname).toBe('/dashboard/cairo-university/events/7'))
    expect(body(calls, 'POST', '/events')).toMatchObject({
      venueId: 3, accessMode: 'invite_only', seatingMode: 'attendee_choice', timezone: 'Africa/Cairo',
      startsAt: '2026-12-28T16:00:00Z', endsAt: '2026-12-28T19:00:00Z', refundDeadline: null,
    })
  })

  it('checks that the end is after the start before sending', async () => {
    const calls = mockApi({ ...me, [`GET ${base}`]: { body: { data: org() } }, [`GET ${base}/venues`]: { body: { data: [venue] } } })
    renderRoute('/dashboard/cairo-university/events/new')

    await userEvent.type(await screen.findByLabelText('Title'), 'Graduation 2026')
    await userEvent.selectOptions(await screen.findByLabelText('Venue'), '3')
    await userEvent.type(screen.getByLabelText('Starts'), '2026-12-28T18:00')
    await userEvent.type(screen.getByLabelText('Ends'), '2026-12-28T17:00')
    await userEvent.click(screen.getByRole('button', { name: 'Create draft' }))

    expect(await screen.findByText('The end must be after the start.')).toBeInTheDocument()
    expect(calls.some((c) => c.method === 'POST')).toBe(false)
  })

  it('lists every reason an event cannot be published yet', async () => {
    mockApi({
      ...me,
      [`GET ${base}`]: { body: { data: org() } },
      [`GET ${base}/events/7`]: { body: { data: event() } },
      [`GET ${base}/venues/3`]: { body: { data: venue } },
      [`GET ${base}/venues`]: { body: { data: [venue] } },
      [`POST ${base}/events/7/publish`]: { status: 422, body: { message: 'The event cannot be published yet.', reasons: ['Add at least one ticket type.', 'The start time has already passed.'] } },
    })
    renderRoute('/dashboard/cairo-university/events/7')

    await userEvent.click(await screen.findByRole('button', { name: 'Publish' }))

    const alert = await screen.findByRole('alert')
    expect(alert).toHaveTextContent('The event cannot be published yet.')
    expect(within(alert).getAllByRole('listitem').map((li) => li.textContent)).toEqual(['Add at least one ticket type.', 'The start time has already passed.'])
  })

  it('adds a seated ticket type with its sections, price in minor units', async () => {
    const calls = mockApi({
      ...me,
      [`GET ${base}`]: { body: { data: org() } },
      [`GET ${base}/events/7`]: { body: { data: event() } },
      [`GET ${base}/venues/3`]: { body: { data: venue } },
      [`GET ${base}/venues`]: { body: { data: [venue] } },
      [`POST ${base}/events/7/ticket-types`]: { status: 201, body: { data: { id: 1 } } },
      [`GET ${base}/events`]: { body: { data: [] } },
    })
    renderRoute('/dashboard/cairo-university/events/7')

    await userEvent.click(await screen.findByRole('button', { name: 'Add ticket type' }))
    await userEvent.type(screen.getByLabelText('Name'), 'Graduate')
    await userEvent.clear(screen.getByLabelText(/Price/))
    await userEvent.type(screen.getByLabelText(/Price/), '1500.5')
    await userEvent.type(screen.getByLabelText('Capacity'), '20')
    await userEvent.click(screen.getAllByRole('button', { name: 'Add ticket type' }).at(-1)!)

    // Seated events need sections: caught before calling the API
    expect(await screen.findByText('Choose at least one section.')).toBeInTheDocument()

    await userEvent.click(screen.getByLabelText(/Graduates/))
    expect(screen.getByText('20 seats in the selected sections')).toBeInTheDocument()
    await userEvent.click(screen.getAllByRole('button', { name: 'Add ticket type' }).at(-1)!)

    await waitFor(() => expect(calls.some((c) => c.method === 'POST')).toBe(true))
    expect(body(calls, 'POST', '/ticket-types')).toEqual({ name: 'Graduate', price: 150050, capacity: 20, requiresApproval: false, sectionIds: [1] })
  })

  it('does not send locked settings when editing a published event', async () => {
    const published = event({ status: 'published', publishedAt: '2026-11-20T10:00:00+00:00' })
    const calls = mockApi({
      ...me,
      [`GET ${base}`]: { body: { data: org() } },
      [`GET ${base}/events/7`]: { body: { data: published } },
      [`GET ${base}/venues/3`]: { body: { data: venue } },
      [`GET ${base}/venues`]: { body: { data: [venue] } },
      [`PATCH ${base}/events/7`]: { body: { data: published } },
      [`GET ${base}/events`]: { body: { data: [] } },
    })
    renderRoute('/dashboard/cairo-university/events/7')

    expect(await screen.findByText(/its venue, access, seating and currency can no longer change/)).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Publish' })).not.toBeInTheDocument()
    await userEvent.clear(screen.getByLabelText('Title'))
    await userEvent.type(screen.getByLabelText('Title'), 'Graduation Ceremony 2026')
    await userEvent.click(screen.getByRole('button', { name: 'Save changes' }))

    expect(await screen.findByText('Changes saved.')).toBeInTheDocument()
    const sent = body(calls, 'PATCH', '/events/7')
    expect(sent).toMatchObject({ title: 'Graduation Ceremony 2026', startsAt: '2026-12-28T16:00:00Z' })
    expect(sent).not.toHaveProperty('venueId')
    expect(sent).not.toHaveProperty('seatingMode')
  })
})
