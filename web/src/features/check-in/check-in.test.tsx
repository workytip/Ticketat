import { act, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import type { AttendeeCheckedIn, CheckInDashboard, OrganizerEvent } from '@/features/dashboard/types'
import { tokenStore } from '@/lib/api'
import { mockApi, renderRoute } from '@/test/render'
import { applyCheckIn } from './apply-check-in'
import type { CameraStatus } from './useQrScanner'

/** The camera, replaced: tests "show" a QR code by calling the page's onCode. */
const camera = vi.hoisted(() => ({ status: 'scanning' as CameraStatus, paused: true, onCode: (_code: string) => {} }))
vi.mock('./useQrScanner', () => ({
  useQrScanner: ({ onCode, paused }: { onCode: (code: string) => void; paused: boolean }) => {
    camera.onCode = onCode
    camera.paused = paused
    return { video: { current: null }, status: camera.status }
  },
}))

/** The scanner reads badges once it has a gate pass. */
const cameraReady = () => waitFor(() => expect(camera.paused).toBe(false))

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
const gatePass = { token: 'pass.for.gate', expiresAt: '2099-01-01T00:00:00+00:00', checkInUrl: 'http://localhost:8090', event: { id: 7, title: 'Graduation 2026' } }
/** The API gives the scanner a gate pass; check-ins go to the check-in service with it. */
const scannerRoutes = { ...me, [`GET ${base}`]: { body: { data: event } }, [`POST ${base}/gate-pass`]: { status: 201, body: { data: gatePass } } }
const checkIns = 'POST /v1/check-ins'
const entered = {
  data: { reference: 'TK-7Q2M9XKA', name: 'Ahmed Ali', company: 'Faculty of Engineering', ticketType: 'Graduate', seat: 'Graduates · A1', guestOf: null, gate: 'Gate 2', method: 'scan', checkedInAt: '2026-12-28T15:42:10+00:00' },
  totals: { checkedIn: 1, expected: 420 },
}

beforeEach(() => {
  tokenStore.set('1|token')
  camera.status = 'scanning'
})

describe('scanner', () => {
  it('checks a scanned badge in at the check-in service, with the gate pass, and greets the guest', async () => {
    localStorage.setItem('ticketat.gate', 'Gate 2')
    const calls = mockApi({ ...scannerRoutes, [checkIns]: { status: 201, body: entered } })
    renderRoute('/scan/cairo-university/7')

    expect(await screen.findByText('Graduation 2026')).toBeInTheDocument()
    expect(screen.getByLabelText('Gate')).toHaveValue('Gate 2')
    await cameraReady()
    act(() => camera.onCode('TK1.TK-7Q2M9XKA.7.signature'))

    const result = await screen.findByRole('alert')
    expect(result).toHaveTextContent('Welcome')
    expect(result).toHaveTextContent('Ahmed Ali')
    expect(result).toHaveTextContent('Seat Graduates · A1')
    expect(screen.getByText('1 of 420 arrived')).toBeInTheDocument()
    const sent = calls.find((c) => c.url.pathname === '/v1/check-ins')!
    expect(sent.url.origin).toBe('http://localhost:8090')
    expect((sent.init.headers as Record<string, string>).Authorization).toBe('Bearer pass.for.gate')
    expect(JSON.parse(sent.init.body as string)).toEqual({ qr: 'TK1.TK-7Q2M9XKA.7.signature', gate: 'Gate 2' })
  })

  it('keeps scanning with the pass it has when the API is down', async () => {
    sessionStorage.setItem('ticketat.gatePass.cairo-university.7', JSON.stringify(gatePass))
    const calls = mockApi({ ...me, [`GET ${base}`]: { status: 503 }, [`POST ${base}/gate-pass`]: { status: 503 }, [checkIns]: { status: 201, body: entered } })
    renderRoute('/scan/cairo-university/7')

    expect(await screen.findByText('Graduation 2026')).toBeInTheDocument() // from the pass
    await cameraReady()
    act(() => camera.onCode('TK1.TK-7Q2M9XKA.7.signature'))

    expect(await screen.findByRole('alert')).toHaveTextContent('Ahmed Ali')
    expect(calls.filter((c) => c.url.pathname === '/v1/check-ins')).toHaveLength(1)
  })

  it('gets a new pass when the check-in service says it expired', async () => {
    let passes = 0
    mockApi({
      ...scannerRoutes,
      [`POST ${base}/gate-pass`]: () => ({ status: 201, body: { data: { ...gatePass, token: `pass-${++passes}` } } }),
      [checkIns]: { status: 401, body: { message: 'Your gate pass is missing or has expired. Open the scanner again.' } },
    })
    renderRoute('/scan/cairo-university/7')

    await cameraReady()
    act(() => camera.onCode('TK1.any'))

    expect(await screen.findByRole('alert')).toHaveTextContent('gate pass is missing or has expired')
    await waitFor(() => expect(passes).toBe(2))
  })

  it('says why it cannot scan when the API refuses a pass', async () => {
    mockApi({ ...scannerRoutes, [`POST ${base}/gate-pass`]: { status: 422, body: { message: 'Check-in is closed for this event.' } } })
    renderRoute('/scan/cairo-university/7')

    expect(await screen.findByText('Check-in is closed for this event.')).toBeInTheDocument()
    expect(camera.paused).toBe(true)
  })

  it('reads a badge held in front of the camera only once', async () => {
    const calls = mockApi({ ...scannerRoutes, [checkIns]: { status: 201, body: entered } })
    renderRoute('/scan/cairo-university/7')

    await screen.findByText('Graduation 2026')
    await cameraReady()
    act(() => {
      camera.onCode('TK1.same')
      camera.onCode('TK1.same')
    })

    await screen.findByRole('alert')
    expect(calls.filter((c) => c.url.pathname === '/v1/check-ins')).toHaveLength(1)
  })

  it('tells a returning guest from a copied badge (409), and refuses invalid ones', async () => {
    let attempt = 0
    mockApi({
      ...scannerRoutes,
      [checkIns]: () => (attempt++ === 0
        ? { status: 409, body: { message: 'Already checked in at 17:42 (Gate 2).', checkIn: { checkedInAt: '2026-12-28T15:42:10+00:00', gate: 'Gate 2', name: 'Ahmed Ali' } } }
        : { status: 422, body: { message: 'This is not a valid badge. It may be damaged or forged.' } }),
    })
    renderRoute('/scan/cairo-university/7')

    await screen.findByText('Graduation 2026')
    await cameraReady()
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
    const calls = mockApi({ ...scannerRoutes, [checkIns]: { status: 201, body: entered } })
    renderRoute('/scan/cairo-university/7')

    expect(await screen.findByText(/Camera access was refused/)).toBeInTheDocument()
    await cameraReady()
    await userEvent.type(screen.getByLabelText(/Reference/), 'tk-7q2m9xka')
    await userEvent.click(screen.getByRole('button', { name: 'Check in' }))

    expect(await screen.findByRole('alert')).toHaveTextContent('Ahmed Ali')
    expect(JSON.parse(calls.find((c) => c.url.pathname === '/v1/check-ins')!.init.body as string)).toEqual({ reference: 'TK-7Q2M9XKA' })
  })
})

describe('scanner, typed references', () => {
  it('explains a reference that is not registered for this event', async () => {
    camera.status = 'unavailable'
    mockApi({ ...scannerRoutes, [checkIns]: { status: 404, body: { message: 'No registration with this reference for this event.' } } })
    renderRoute('/scan/cairo-university/7')

    await cameraReady()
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
