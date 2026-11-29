import { screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import type { Registration } from '@/features/registration/types'
import { mockApi, renderRoute } from '@/test/render'
import type { PublicInvitation } from './types'

const invitation = (overrides: Partial<PublicInvitation> = {}): PublicInvitation => ({
  status: 'pending',
  name: 'Ahmed Ali',
  email: 'ahmed@example.com',
  guestAllowance: 2,
  expiresAt: '2026-12-28T16:00:00+00:00',
  event: {
    title: 'Graduation 2026',
    description: null,
    seatingMode: 'attendee_choice',
    startsAt: '2026-12-28T16:00:00+00:00',
    endsAt: '2026-12-28T19:00:00+00:00',
    timezone: 'Africa/Cairo',
    organizer: 'Cairo University',
    venue: { name: 'Grand Hall', address: null, city: 'Giza' },
  },
  ticketType: { name: 'Graduate', price: 0, currency: 'EGP' },
  guestTicketType: { name: 'Guest' },
  registrationReference: null,
  ...overrides,
})

const accepted: Registration = {
  reference: 'TK-82SJX7RT',
  status: 'confirmed',
  attendee: { name: 'Ahmed Ali', email: 'ahmed@example.com', phone: null, company: null, jobTitle: null },
  event: { title: 'Graduation 2026', slug: 'graduation-2026', startsAt: '2026-12-28T16:00:00+00:00', endsAt: '2026-12-28T19:00:00+00:00', refundDeadline: null, timezone: 'Africa/Cairo', seatingMode: 'attendee_choice' },
  ticketType: { name: 'Graduate', price: 0, currency: 'EGP' },
  guests: [{ reference: 'TK-Y625KY8N', name: 'Mona Ali', email: null, status: 'confirmed' }],
  expiresAt: null,
  confirmedAt: '2026-11-29T10:00:00+00:00',
  manageToken: 'tok-123',
  createdAt: '2026-11-29T10:00:00+00:00',
}

describe('invitation page', () => {
  it('accepts with a guest and opens the registration, which offers seat choice', async () => {
    const calls = mockApi({
      'GET /invitations/secret': { body: { data: invitation() } },
      'POST /invitations/secret/accept': { status: 201, body: { data: accepted } },
      'GET /registrations/TK-82SJX7RT': { body: { data: accepted } },
    })
    const { router } = renderRoute('/invitations/secret')

    expect(await screen.findByRole('heading', { name: 'Graduation 2026' })).toBeInTheDocument()
    expect(screen.getByText('Dear Ahmed Ali,')).toBeInTheDocument()
    expect(screen.getByText(/You may bring up to 2 guests/)).toBeInTheDocument()
    expect(screen.getByLabelText('Email')).toHaveValue('ahmed@example.com')

    await userEvent.click(screen.getByRole('button', { name: 'Add a guest' }))
    await userEvent.type(screen.getByLabelText('Guest 1 name'), 'Mona Ali')
    await userEvent.click(screen.getByRole('button', { name: 'Accept invitation' }))

    expect(await screen.findByRole('link', { name: 'Choose seats' })).toHaveAttribute('href', '/registrations/TK-82SJX7RT/seats?token=tok-123')
    expect(router.state.location.search).toBe('?token=tok-123')
    const accept = calls.find((call) => call.method === 'POST')!
    expect(JSON.parse(accept.init.body as string)).toMatchObject({ name: 'Ahmed Ali', guests: [{ name: 'Mona Ali' }] })
  })

  it('stops adding guests at the allowance', async () => {
    mockApi({ 'GET /invitations/secret': { body: { data: invitation({ guestAllowance: 1 }) } } })
    renderRoute('/invitations/secret')

    await userEvent.click(await screen.findByRole('button', { name: 'Add a guest' }))

    expect(screen.getByText('Your guests (1 of 1)')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Add a guest' })).not.toBeInTheDocument()
  })

  it('puts API errors on the guest fields', async () => {
    mockApi({
      'GET /invitations/secret': { body: { data: invitation() } },
      'POST /invitations/secret/accept': { status: 422, body: { message: 'Invalid.', errors: { 'guests.0.email': ['This email is already registered for the event.'] } } },
    })
    renderRoute('/invitations/secret')

    await userEvent.click(await screen.findByRole('button', { name: 'Add a guest' }))
    await userEvent.type(screen.getByLabelText('Guest 1 name'), 'Mona Ali')
    await userEvent.type(screen.getByLabelText('Email (optional)'), 'mona@example.com')
    await userEvent.click(screen.getByRole('button', { name: 'Accept invitation' }))

    expect(await screen.findByText('This email is already registered for the event.')).toBeInTheDocument()
    expect(screen.getByLabelText('Email (optional)')).toHaveAttribute('aria-invalid', 'true')
  })

  it('declines after confirming', async () => {
    mockApi({
      'GET /invitations/secret': { body: { data: invitation() } },
      'POST /invitations/secret/decline': { body: { data: invitation({ status: 'declined' }), message: 'Invitation declined.' } },
    })
    renderRoute('/invitations/secret')

    await userEvent.click(await screen.findByRole('button', { name: 'Decline' }))
    await userEvent.click(screen.getByRole('button', { name: 'Decline' }))

    expect(await screen.findByText(/You declined this invitation/)).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Accept invitation' })).not.toBeInTheDocument()
  })

  it('explains a link that no longer works', async () => {
    mockApi({ 'GET /invitations/old': { status: 404, body: { message: 'Not found.' } } })
    renderRoute('/invitations/old')

    expect(await screen.findByText(/This invitation link is not valid/)).toBeInTheDocument()
  })
})
