import { screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { changeLanguage } from '@/i18n'
import { mockApi, renderRoute } from '@/test/render'
import type { PublicEvent } from './types'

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
  it('lists events with the lowest price and local time', async () => {
    mockApi({ 'GET /events': page([event]) })
    renderRoute('/events')

    const card = (await screen.findByRole('link', { name: 'Cairo Tech Summit' })).closest('li')!
    expect(within(card).getByText('From EGP 400')).toBeInTheDocument()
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
