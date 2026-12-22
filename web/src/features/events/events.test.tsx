import { screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { changeLanguage } from '@/i18n'
import { mockApi, renderRoute } from '@/test/render'
import type { PublicEvent } from './types'
import { cardPrice } from './card-price'
import type { TicketType } from './types'

const event: PublicEvent = {
  title: 'Cairo Tech Summit',
  slug: 'cairo-tech-summit',
  description: null,
  seatingMode: 'open',
  currency: 'EGP',
  startsAt: '2026-12-28T07:00:00+00:00',
  endsAt: '2026-12-28T15:00:00+00:00',
  refundDeadline: null,
  timezone: 'Africa/Cairo',
  organizer: { name: 'Cairo Events', slug: 'cairo-events' },
  venue: { name: 'Cairo Opera House', address: null, city: 'Cairo' },
  ticketTypes: [
    { id: 1, name: 'VIP', price: 500000, isFree: false, capacity: 10, requiresApproval: false },
    { id: 2, name: 'Student', price: 40000, isFree: false, capacity: 100, requiresApproval: true },
  ],
}

const page = (events: PublicEvent[], meta = {}) => ({
  body: { data: events, meta: { currentPage: 1, lastPage: 1, perPage: 12, from: 1, to: events.length, total: events.length, ...meta } },
})

describe('events page', () => {
  it('lists events with the lowest price you can buy, and local time', async () => {
    mockApi({ 'GET /events': page([event]) })
    renderRoute('/events')

    const card = (await screen.findByRole('link', { name: 'Cairo Tech Summit' })).closest('li')!
    // Student (EGP 400) needs approval, so the card shows VIP, the cheapest open ticket
    expect(within(card).getByText(/^From EGP 5,000/)).toBeInTheDocument()
    expect(within(card).getByText(/09:00/)).toBeInTheDocument()
    expect(within(card).getByText('Open seating')).toBeInTheDocument()
  })

  it('keeps filters in the URL and sends them to the API', async () => {
    const calls = mockApi({ 'GET /events': page([]) })
    const { router } = renderRoute('/events')

    await userEvent.type(await screen.findByLabelText('City'), 'Giza')
    await userEvent.click(screen.getByRole('button', { name: 'Search events' }))

    expect(await screen.findByText('No events match your search.')).toBeInTheDocument()
    expect(router.state.location.search).toBe('?city=Giza')
    expect(calls.at(-1)!.url.searchParams.get('city')).toBe('Giza')
  })

  it('pages through results', async () => {
    const calls = mockApi({ 'GET /events': page([event], { lastPage: 3, total: 30 }) })
    renderRoute('/events')

    await userEvent.click(await screen.findByRole('button', { name: 'Next' }))

    expect(await screen.findByText('Page 2 of 3')).toBeInTheDocument()
    expect(calls.at(-1)!.url.searchParams.get('page')).toBe('2')
  })

  it('renders in Arabic', async () => {
    await changeLanguage('ar')
    mockApi({ 'GET /events': page([event]) })
    renderRoute('/events')

    expect(await screen.findByRole('heading', { name: 'الفعاليات القادمة' })).toBeInTheDocument()
    expect(document.documentElement).toHaveAttribute('dir', 'rtl')
  })
})

describe('the price on an event card', () => {
  const type = (price: number, extra: Partial<TicketType> = {}): TicketType =>
    ({ id: price, name: `T${price}`, price, isFree: price === 0, capacity: 10, requiresApproval: false, soldOut: false, ...extra })

  it('skips a free ticket that needs approval, so a paid conference does not look free', () => {
    expect(cardPrice([type(0, { requiresApproval: true }), type(75000), type(25000, { requiresApproval: true })])).toBe(75000)
  })

  it('skips sold-out tickets', () => {
    expect(cardPrice([type(20000, { soldOut: true }), type(35000)])).toBe(35000)
  })

  it('shows the cheapest approval ticket when only those are left', () => {
    expect(cardPrice([type(0, { requiresApproval: true }), type(50000, { soldOut: true })])).toBe(0)
  })

  it('says sold out when every ticket is', () => {
    expect(cardPrice([type(45000, { soldOut: true })])).toBe('soldOut')
    expect(cardPrice([])).toBeNull()
  })
})
