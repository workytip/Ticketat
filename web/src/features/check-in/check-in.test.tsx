import { act, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import type { AttendeeCheckedIn, CheckInDashboard, OrganizerEvent } from '@/features/dashboard/types'
import { tokenStore } from '@/lib/api'
import { mockApi, renderRoute } from '@/test/render'
import { applyCheckIn } from './apply-check-in'
import type { CameraStatus } from './useQrScanner'

/** The camera, replaced: tests "show" a QR code by calling the page's onCode. */
const camera = vi.hoisted(() => ({ status: 'scanning' as CameraStatus, onCode: (_code: string) => {} }))
vi.mock('./useQrScanner', () => ({
  useQrScanner: ({ onCode }: { onCode: (code: string) => void }) => {
    camera.onCode = onCode
    return { video: { current: null }, status: camera.status }
  },
}))

/** The presence channel, replaced: tests push members and check-ins. */
const presence = vi.hoisted(() => ({
  here: (_members: { id: number; name: string }[]) => {},
  joining: (_member: { id: number; name: string }) => {},
  checkedIn: (_entry: AttendeeCheckedIn) => {},
}))
vi.mock('@/lib/echo', () => ({
  getEcho: () => ({
    join: () => {
      const channel = {
        here: (cb: typeof presence.here) => ((presence.here = cb), channel),
        joining: (cb: typeof presence.joining) => ((presence.joining = cb), channel),
        leaving: () => channel,
        listen: (_event: string, cb: typeof presence.checkedIn) => ((presence.checkedIn = cb), channel),
        error: () => channel,
      }
      return channel
    },
    leave: () => {},
  }),
  useConnectionStatus: () => 'connected',
}))

const me = { 'GET /auth/me': { body: { data: { id: 1, name: 'Omar Hassan', email: 'omar@example.com', emailVerifiedAt: null, createdAt: '2026-11-01T10:00:00+00:00' } } } }
const base = '/organizations/cairo-university/events/7'
const event = {
  id: 7, title: 'Graduation 2026', slug: 'graduation-2026', description: null, status: 'published', accessMode: 'invite_only', seatingMode: 'assigned', currency: 'EGP',
  startsAt: '2026-12-28T16:00:00+00:00', endsAt: '2026-12-28T19:00:00+00:00', refundDeadline: null, timezone: 'Africa/Cairo', publishedAt: '2026-11-20T10:00:00+00:00',
  venue: { id: 3, name: 'Grand Hall', city: 'Giza' }, ticketTypes: [], createdAt: '2026-11-01T10:00:00+00:00',
} satisfies OrganizerEvent
const entered = {
  data: { reference: 'TK-7Q2M9XKA', name: 'Ahmed Ali', company: 'Faculty of Engineering', ticketType: 'Graduate', seat: 'Graduates · A1', guestOf: null, gate: 'Gate 2', method: 'scan', checkedInAt: '2026-12-28T15:42:10+00:00' },
  totals: { checkedIn: 1, expected: 420 },
}

beforeEach(() => {
  tokenStore.set('1|token')
  camera.status = 'scanning'
})

describe('scanner', () => {
  it('checks a scanned badge in at this gate and greets the guest', async () => {
    localStorage.setItem('ticketat.gate', 'Gate 2')
    const calls = mockApi({ ...me, [`GET ${base}`]: { body: { data: event } }, [`POST ${base}/check-ins`]: { status: 201, body: entered } })
    renderRoute('/scan/cairo-university/7')

    expect(await screen.findByText('Graduation 2026')).toBeInTheDocument()
    expect(screen.getByLabelText('Gate')).toHaveValue('Gate 2')
    act(() => camera.onCode('TK1.TK-7Q2M9XKA.7.signature'))

    const result = await screen.findByRole('alert')
    expect(result).toHaveTextContent('Welcome')
    expect(result).toHaveTextContent('Ahmed Ali')
    expect(result).toHaveTextContent('Seat Graduates · A1')
    expect(screen.getByText('1 of 420 arrived')).toBeInTheDocument()
    expect(JSON.parse(calls.find((c) => c.method === 'POST')!.init.body as string)).toEqual({ qr: 'TK1.TK-7Q2M9XKA.7.signature', gate: 'Gate 2' })
  })

  it('reads a badge held in front of the camera only once', async () => {
    const calls = mockApi({ ...me, [`GET ${base}`]: { body: { data: event } }, [`POST ${base}/check-ins`]: { status: 201, body: entered } })
    renderRoute('/scan/cairo-university/7')

    await screen.findByText('Graduation 2026')
    act(() => {
      camera.onCode('TK1.same')
      camera.onCode('TK1.same')
    })

    await screen.findByRole('alert')
    expect(calls.filter((c) => c.method === 'POST')).toHaveLength(1)
  })

  it('tells a returning guest from a copied badge (409), and refuses invalid ones', async () => {
    let attempt = 0
    mockApi({
      ...me,
      [`GET ${base}`]: { body: { data: event } },
      [`POST ${base}/check-ins`]: () => (attempt++ === 0
        ? { status: 409, body: { message: 'Already checked in at 17:42 (Gate 2).', checkIn: { checkedInAt: '2026-12-28T15:42:10+00:00', gate: 'Gate 2', name: 'Ahmed Ali' } } }
        : { status: 422, body: { message: 'This is not a valid badge. It may be damaged or forged.' } }),
    })
    renderRoute('/scan/cairo-university/7')

    await screen.findByText('Graduation 2026')
    act(() => camera.onCode('TK1.first'))
    const already = await screen.findByRole('alert')
    expect(already).toHaveTextContent('Already checked in')
    expect(already).toHaveTextContent('Ahmed Ali')
    expect(already).toHaveTextContent('17:42 (Gate 2)')

    act(() => camera.onCode('TK1.forged'))
    await waitFor(() => expect(screen.getByRole('alert')).toHaveTextContent('Cannot enter'))
    expect(screen.getByRole('alert')).toHaveTextContent('damaged or forged')
  })

  it('checks in by reference when a badge cannot be read, and says why the camera is off', async () => {
    camera.status = 'denied'
    const calls = mockApi({ ...me, [`GET ${base}`]: { body: { data: event } }, [`POST ${base}/check-ins`]: { status: 201, body: entered } })
    renderRoute('/scan/cairo-university/7')

    expect(await screen.findByText(/Camera access was refused/)).toBeInTheDocument()
    await userEvent.type(screen.getByLabelText(/Reference/), 'tk-7q2m9xka')
    await userEvent.click(screen.getByRole('button', { name: 'Check in' }))

    expect(await screen.findByRole('alert')).toHaveTextContent('Ahmed Ali')
    expect(JSON.parse(calls.find((c) => c.method === 'POST')!.init.body as string)).toEqual({ reference: 'TK-7Q2M9XKA' })
  })
})

describe('scanner, typed references', () => {
  it('explains a reference that is not registered for this event', async () => {
    camera.status = 'unavailable'
    mockApi({ ...me, [`GET ${base}`]: { body: { data: event } }, [`POST ${base}/check-ins`]: { status: 404, body: { message: 'Not found.' } } })
    renderRoute('/scan/cairo-university/7')

    await userEvent.type(await screen.findByLabelText(/Reference/), 'TK-NOTREAL1')
    await userEvent.click(screen.getByRole('button', { name: 'Check in' }))

    expect(await screen.findByRole('alert')).toHaveTextContent('No registration with this reference for this event.')
  })
})

describe('check-in dashboard', () => {
  const dashboard: CheckInDashboard = {
    isOpen: true,
    totals: { checkedIn: 312, expected: 420 },
    byTicketType: [{ name: 'Graduate', expected: 120, checkedIn: 118 }, { name: 'Guest', expected: 300, checkedIn: 194 }],
    byGate: { 'Gate 1': 140, 'Gate 2': 172 },
    recent: [],
  }

  it('updates live from the presence channel, and shows the staff at the gates', async () => {
    mockApi({
      ...me,
      'GET /organizations/cairo-university': { body: { data: { id: 1, name: 'Cairo University', slug: 'cairo-university', role: 'staff', createdAt: '2026-11-01T10:00:00+00:00' } } },
      [`GET ${base}`]: { body: { data: event } },
      [`GET ${base}/registrations`]: { body: { data: [], links: {}, meta: { currentPage: 1, lastPage: 1, perPage: 1, from: null, to: null, total: 0 } } },
      [`GET ${base}/check-ins`]: { body: { data: dashboard } },
    })
    renderRoute('/dashboard/cairo-university/events/7/check-in')

    expect(await screen.findByText('312')).toBeInTheDocument()
    act(() => presence.here([{ id: 1, name: 'Omar Hassan' }, { id: 2, name: 'Sara Ali' }]))
    expect(await screen.findByText('2 people at the gates')).toBeInTheDocument()

    act(() => presence.checkedIn({ reference: 'TK-NEW', name: 'Mona Kamal', company: null, ticketType: 'Guest', gate: 'Gate 2', checkedInAt: '2026-12-28T15:50:00+00:00', totals: { checkedIn: 313, expected: 420 } }))

    expect(await screen.findByText('313')).toBeInTheDocument()
    const latest = within(screen.getByRole('heading', { name: 'Latest arrivals' }).parentElement!)
    expect(latest.getByText('Mona Kamal')).toBeInTheDocument()
    expect(latest.getByText('17:50')).toBeInTheDocument()
    expect(screen.getByText('173')).toBeInTheDocument() // Gate 2: 172 + 1
  })

  it('counts a check-in once even if the message arrives twice', () => {
    const entry: AttendeeCheckedIn = { reference: 'TK-NEW', name: 'Mona Kamal', company: null, ticketType: 'Guest', gate: 'Gate 2', checkedInAt: '2026-12-28T15:50:00+00:00', totals: { checkedIn: 313, expected: 420 } }
    const once = applyCheckIn(dashboard, entry)

    expect(applyCheckIn(once, entry)).toBe(once)
    expect(once.byTicketType[1].checkedIn).toBe(195)
    expect(once.byGate['Gate 2']).toBe(173)
  })
})
