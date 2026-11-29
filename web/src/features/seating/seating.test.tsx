import { act, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { mockApi, renderRoute } from '@/test/render'
import type { AttendeeSeatMap, SeatsChanged } from './types'

/** A stand-in for the Reverb connection: tests push "seats.changed" messages by hand. */
const live = vi.hoisted(() => ({
  listeners: new Map<string, (change: SeatsChanged) => void>(),
  push(channel: string, change: SeatsChanged) {
    live.listeners.get(channel)?.(change)
  },
}))

vi.mock('@/lib/echo', () => ({
  getEcho: () => ({
    channel: (name: string) => ({ listen: (_event: string, callback: (change: SeatsChanged) => void) => live.listeners.set(name, callback) }),
    leaveChannel: (name: string) => live.listeners.delete(name),
    connectionStatus: () => 'connected',
    connector: { onConnectionChange: () => () => {} },
  }),
  useConnectionStatus: () => 'connected',
}))

const seat = (id: number, number: number, row = 'A', taken = false) => ({ id, number, label: `${row}${number}`, taken })

const seatMap = (overrides: Partial<AttendeeSeatMap> = {}): AttendeeSeatMap => ({
  eventId: 42,
  seatingMode: 'attendee_choice',
  canChoose: true,
  people: [
    { reference: 'TK-HOST', name: 'Ahmed Ali', ticketType: 'Graduate', status: 'confirmed', sectionIds: [1], seat: null },
    { reference: 'TK-GUEST', name: 'Mona Ali', ticketType: 'Guest', status: 'confirmed', sectionIds: [2], seat: null },
  ],
  sections: [
    { id: 1, name: 'Graduates', rows: [{ row: 'A', seats: [seat(1, 1), seat(2, 2), seat(3, 3, 'A', true)] }] },
    { id: 2, name: 'Guests', rows: [{ row: 'A', seats: [seat(11, 1), seat(12, 2)] }] },
  ],
  ...overrides,
})

const url = '/registrations/TK-HOST/seats?token=tok'
const graduates = () => within(screen.getByRole('region', { name: 'Graduates' }))
const guests = () => within(screen.getByRole('region', { name: 'Guests' }))
const mapLoaded = () => screen.findByRole('region', { name: 'Graduates' })

afterEach(() => live.listeners.clear())

describe('seat map', () => {
  it('only lets each person pick seats in their own sections', async () => {
    mockApi({ 'GET /registrations/TK-HOST/seats': { body: { data: seatMap() } } })
    renderRoute(url)
    await mapLoaded()

    // Ahmed (graduate) is selected first: guest seats are not for him, A3 is taken by someone else
    expect(graduates().getByRole('button', { name: 'Seat A1, Available' })).toBeEnabled()
    expect(graduates().getByRole('button', { name: 'Seat A3, Taken' })).toBeDisabled()
    expect(guests().getByRole('button', { name: 'Seat A1, Not for this ticket' })).toBeDisabled()

    await userEvent.click(screen.getByRole('radio', { name: /Mona Ali/ }))
    expect(guests().getByRole('button', { name: 'Seat A1, Available' })).toBeEnabled()
    expect(graduates().getByRole('button', { name: 'Seat A1, Not for this ticket' })).toBeDisabled()
  })

  it('saves the whole group in one request', async () => {
    const calls = mockApi({
      'GET /registrations/TK-HOST/seats': { body: { data: seatMap() } },
      'PUT /registrations/TK-HOST/seats': { body: { data: seatMap() } },
    })
    renderRoute(url)
    await mapLoaded()

    await userEvent.click(graduates().getByRole('button', { name: 'Seat A2, Available' }))
    await userEvent.click(screen.getByRole('radio', { name: /Mona Ali/ }))
    await userEvent.click(guests().getByRole('button', { name: 'Seat A1, Available' }))

    expect(graduates().getByRole('button', { name: 'Seat A2, Ahmed Ali' })).toHaveAttribute('aria-pressed', 'true')
    expect(screen.getByText('2 changes not saved yet')).toBeInTheDocument()

    await userEvent.click(screen.getByRole('button', { name: 'Save seats' }))

    expect(await screen.findByText('Your seats are saved.')).toBeInTheDocument()
    const put = calls.find((call) => call.method === 'PUT')!
    expect(put.url.searchParams.get('token')).toBe('tok')
    expect(JSON.parse(put.init.body as string)).toEqual({ assignments: [{ reference: 'TK-HOST', seatId: 2 }, { reference: 'TK-GUEST', seatId: 11 }] })
  })

  it('updates live when other people take or free seats', async () => {
    mockApi({ 'GET /registrations/TK-HOST/seats': { body: { data: seatMap() } } })
    renderRoute(url)
    await mapLoaded()

    graduates().getByRole('button', { name: 'Seat A1, Available' })
    await waitFor(() => expect(live.listeners.has('events.42.seats')).toBe(true))
    act(() => live.push('events.42.seats', { taken: [1], released: [3] }))

    // TanStack Query notifies components on the next tick
    expect(await graduates().findByRole('button', { name: 'Seat A1, Taken' })).toBeDisabled()
    expect(graduates().getByRole('button', { name: 'Seat A3, Available' })).toBeEnabled()
  })

  it('drops a picked seat that someone else takes before saving, and says so', async () => {
    mockApi({ 'GET /registrations/TK-HOST/seats': { body: { data: seatMap() } } })
    renderRoute(url)
    await mapLoaded()

    await userEvent.click(graduates().getByRole('button', { name: 'Seat A2, Available' }))
    act(() => live.push('events.42.seats', { taken: [2] }))

    expect(await screen.findByText(/A seat you picked was just taken/)).toBeInTheDocument()
    expect(await graduates().findByRole('button', { name: 'Seat A2, Taken' })).toBeDisabled()
    expect(screen.queryByRole('button', { name: 'Discard' })).not.toBeInTheDocument()
  })

  it('reloads the map when the seat was taken at the moment of saving (409)', async () => {
    let loads = 0
    mockApi({
      'GET /registrations/TK-HOST/seats': () => ({ body: { data: loads++ === 0 ? seatMap() : seatMap({ sections: [{ ...seatMap().sections[0], rows: [{ row: 'A', seats: [seat(1, 1), seat(2, 2, 'A', true), seat(3, 3, 'A', true)] }] }, seatMap().sections[1]] }) } }),
      'PUT /registrations/TK-HOST/seats': { status: 409, body: { message: 'One of the seats was just taken by someone else. Refresh the map and choose again.' } },
    })
    renderRoute(url)
    await mapLoaded()

    await userEvent.click(graduates().getByRole('button', { name: 'Seat A2, Available' }))
    await userEvent.click(screen.getByRole('button', { name: 'Save seats' }))

    expect(await screen.findByText(/One of the seats was just taken/)).toBeInTheDocument()
    await waitFor(() => expect(graduates().getByRole('button', { name: 'Seat A2, Taken' })).toBeDisabled())
  })

  it('is read only when the organizer assigns seats', async () => {
    mockApi({
      'GET /registrations/TK-HOST/seats': {
        body: { data: seatMap({ seatingMode: 'assigned', canChoose: false, people: [{ ...seatMap().people[0], seat: { id: 1, label: 'A1', section: 'Graduates' } }] }) },
      },
    })
    renderRoute(url)
    await mapLoaded()

    expect(await screen.findByText(/The organizer assigns seats/)).toBeInTheDocument()
    expect(screen.getByText(/Graduates · A1/)).toBeInTheDocument()
    expect(graduates().getByRole('button', { name: 'Seat A1, Ahmed Ali' })).toBeDisabled()
    expect(screen.queryByRole('button', { name: 'Save seats' })).not.toBeInTheDocument()
  })
})
