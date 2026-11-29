import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import type { PublicEvent } from '@/features/events/types'
import { mockApi, renderRoute } from '@/test/render'
import { pendingCheckout, type Registration } from './types'

const event: PublicEvent = {
  title: 'Cairo Tech Summit',
  slug: 'cairo-tech-summit',
  description: 'Two days of talks.',
  seatingMode: 'open',
  currency: 'EGP',
  startsAt: '2026-12-28T07:00:00+00:00',
  endsAt: '2026-12-28T15:00:00+00:00',
  refundDeadline: '2026-12-21T21:59:00+00:00',
  timezone: 'Africa/Cairo',
  organizer: { name: 'Cairo Events', slug: 'cairo-events' },
  venue: { name: 'Cairo Opera House', address: null, city: 'Cairo' },
  ticketTypes: [
    { id: 1, name: 'VIP', price: 500000, isFree: false, capacity: 10, requiresApproval: false },
    { id: 2, name: 'Press', price: 0, isFree: true, capacity: 10, requiresApproval: true },
  ],
}

const registration = (overrides: Partial<Registration> = {}): Registration => ({
  reference: 'TK-7Q2M9XKA',
  status: 'awaiting_payment',
  attendee: { name: 'Sara Ali', email: 'sara@example.com', phone: null, company: null, jobTitle: null },
  event: { title: event.title, slug: event.slug, startsAt: event.startsAt, endsAt: event.endsAt, refundDeadline: event.refundDeadline, timezone: event.timezone, seatingMode: event.seatingMode },
  ticketType: { name: 'VIP', price: 500000, currency: 'EGP' },
  expiresAt: new Date(Date.now() + 15 * 60_000).toISOString(),
  confirmedAt: null,
  createdAt: '2026-11-29T10:00:00+00:00',
  ...overrides,
})

describe('event page', () => {
  it('shows the event, its tickets and the refund policy', async () => {
    mockApi({ 'GET /events/cairo-tech-summit': { body: { data: event } } })
    renderRoute('/events/cairo-tech-summit')

    expect(await screen.findByRole('heading', { name: 'Cairo Tech Summit' })).toBeInTheDocument()
    expect(screen.getByText(/Free cancellation until/)).toBeInTheDocument()
    expect(screen.getByLabelText(/VIP/)).toBeInTheDocument()
    expect(screen.getByText('Needs approval')).toBeInTheDocument()
  })

  it('registers and opens the registration page with its access token', async () => {
    const calls = mockApi({
      'GET /events/cairo-tech-summit': { body: { data: event } },
      'POST /events/cairo-tech-summit/registrations': { status: 201, body: { data: registration({ manageToken: 'tok-123' }) } },
      'GET /registrations/TK-7Q2M9XKA': { body: { data: registration() } },
    })
    const { router } = renderRoute('/events/cairo-tech-summit')

    await userEvent.click(await screen.findByLabelText(/VIP/))
    await userEvent.type(screen.getByLabelText('Full name'), 'Sara Ali')
    await userEvent.type(screen.getByLabelText('Email'), 'sara@example.com')
    await userEvent.click(screen.getByRole('button', { name: 'Register' }))

    await waitFor(() => expect(router.state.location.pathname).toBe('/registrations/TK-7Q2M9XKA'))
    expect(router.state.location.search).toBe('?token=tok-123')
    expect(JSON.parse(String(calls.find((c) => c.method === 'POST')!.init.body))).toMatchObject({ ticketTypeId: 1, name: 'Sara Ali', email: 'sara@example.com' })
  })

  it('shows business-rule errors from the API', async () => {
    mockApi({
      'GET /events/cairo-tech-summit': { body: { data: event } },
      'POST /events/cairo-tech-summit/registrations': { status: 422, body: { message: 'This email already has an active registration for this event.' } },
    })
    renderRoute('/events/cairo-tech-summit')

    await userEvent.click(await screen.findByLabelText(/VIP/))
    await userEvent.type(screen.getByLabelText('Full name'), 'Sara Ali')
    await userEvent.type(screen.getByLabelText('Email'), 'sara@example.com')
    await userEvent.click(screen.getByRole('button', { name: 'Register' }))

    expect(await screen.findByRole('alert')).toHaveTextContent('This email already has an active registration for this event.')
  })

  it('explains when an event is not public', async () => {
    mockApi({})
    renderRoute('/events/secret')

    expect(await screen.findByRole('alert')).toHaveTextContent('This event does not exist or is not public.')
  })
})

describe('registration page', () => {
  it('pays through the fake gateway and waits for the confirmation', async () => {
    let paid = false
    const calls = mockApi({
      'GET /registrations/TK-7Q2M9XKA': () => ({ body: { data: registration(paid ? { status: 'confirmed', expiresAt: null } : {}) } }),
      'POST /registrations/TK-7Q2M9XKA/checkout': { status: 201, body: { data: { id: 1, gateway: 'fake', status: 'pending', amount: 500000, currency: 'EGP', checkoutUrl: 'http://localhost:8000/api/v1/fake-gateway/fake_abc' } } },
      'GET /fake-gateway/fake_abc': { body: { data: { reference: 'fake_abc', amount: 500000, currency: 'EGP', status: 'pending' } } },
      'POST /fake-gateway/fake_abc/pay': () => {
        paid = true

        return { body: { data: { result: 'processed', payment: 'succeeded' } } }
      },
    })
    const { router } = renderRoute('/registrations/TK-7Q2M9XKA?token=tok')

    expect(await screen.findByText('Waiting for payment')).toBeInTheDocument()
    expect(screen.getByRole('time')).toHaveTextContent(/1[45]:\d\d/)

    await userEvent.click(screen.getByRole('button', { name: /Pay/ }))
    await waitFor(() => expect(router.state.location.pathname).toBe('/checkout/fake/fake_abc'))
    expect(await screen.findByText('Test payment')).toBeInTheDocument()

    await userEvent.click(await screen.findByRole('button', { name: 'Pay' }))

    expect(await screen.findByText('Confirmed')).toBeInTheDocument()
    expect(router.state.location.pathname).toBe('/registrations/TK-7Q2M9XKA')
    expect(screen.getByRole('link', { name: 'Badges' })).toBeInTheDocument()
    expect(calls.find((c) => c.url.pathname.endsWith('/checkout'))!.url.searchParams.get('token')).toBe('tok')
  })

  it('cancels after confirmation and shows the refund message', async () => {
    mockApi({
      'GET /registrations/TK-7Q2M9XKA': { body: { data: registration({ status: 'confirmed', expiresAt: null }) } },
      'POST /registrations/TK-7Q2M9XKA/cancel': { body: { data: registration({ status: 'cancelled', expiresAt: null }), message: 'Registration cancelled. A refund of 5,000.00 EGP is on its way.' } },
    })
    renderRoute('/registrations/TK-7Q2M9XKA?token=tok')

    await userEvent.click(await screen.findByRole('button', { name: 'Cancel registration' }))
    const dialog = screen.getByRole('alertdialog')
    await userEvent.click(within(dialog).getByRole('button', { name: 'Cancel registration' }))

    expect(await screen.findByRole('status')).toHaveTextContent('A refund of 5,000.00 EGP is on its way.')
    expect(screen.getByText('Cancelled')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Cancel registration' })).not.toBeInTheDocument()
  })

  it('explains an invalid link', async () => {
    mockApi({ 'GET /registrations/TK-7Q2M9XKA': { status: 404, body: { message: 'Not found.' } } })
    renderRoute('/registrations/TK-7Q2M9XKA?token=wrong')

    expect(await screen.findByRole('alert')).toHaveTextContent('This registration link is not valid.')
  })
})

describe('after a real provider', () => {
  it('goes back to the registration that started the checkout', async () => {
    pendingCheckout.save('TK-7Q2M9XKA', 'tok')
    mockApi({ 'GET /registrations/TK-7Q2M9XKA': { body: { data: registration({ status: 'confirmed', expiresAt: null }) } } })
    const { router } = renderRoute('/payments/success?payment=1')

    await waitFor(() => expect(router.state.location.pathname).toBe('/registrations/TK-7Q2M9XKA'))
    expect(await screen.findByText('Confirmed')).toBeInTheDocument()
  })
})

describe('badges', () => {
  it('shows printable badges with their QR codes', async () => {
    const print = vi.fn()
    vi.stubGlobal('print', print)
    mockApi({
      'GET /registrations/TK-7Q2M9XKA/badges': {
        body: {
          data: [
            { reference: 'TK-7Q2M9XKA', name: 'Sara Ali', company: 'Vodafone', jobTitle: 'Engineer', ticketType: 'VIP', seat: { section: 'Hall', label: 'B7' }, guestOf: null,
              event: { title: 'Cairo Tech Summit', startsAt: event.startsAt, timezone: event.timezone, venue: 'Cairo Opera House' }, qr: { payload: 'TK1.TK-7Q2M9XKA.1.sig', svg: '<svg data-testid="qr"></svg>' } },
            { reference: 'TK-GUEST001', name: 'Mona Ali', company: null, jobTitle: null, ticketType: 'Guest', seat: null, guestOf: 'Sara Ali',
              event: { title: 'Cairo Tech Summit', startsAt: event.startsAt, timezone: event.timezone, venue: 'Cairo Opera House' }, qr: { payload: 'x', svg: '<svg></svg>' } },
          ],
        },
      },
    })
    renderRoute('/registrations/TK-7Q2M9XKA/badges?token=tok')

    expect(await screen.findByText('Sara Ali')).toBeInTheDocument()
    expect(screen.getByText('Guest of Sara Ali')).toBeInTheDocument()
    expect(screen.getByTestId('qr')).toBeInTheDocument()
    expect(screen.getByText('Hall · B7')).toBeInTheDocument()

    await userEvent.click(screen.getByRole('button', { name: 'Print badges' }))
    expect(print).toHaveBeenCalled()
  })
})
