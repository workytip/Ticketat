import { ApiError } from './api'
import { applyApiErrors } from './form-errors'

describe('applyApiErrors', () => {
  it('puts field errors on fields and shows nothing above the form', () => {
    const setError = vi.fn()

    const message = applyApiErrors(new ApiError(422, 'Invalid.', { email: ['Taken.'] }), setError, ['email'])

    expect(setError).toHaveBeenCalledWith('email', { type: 'server', message: 'Taken.' })
    expect(message).toBeNull()
  })

  it('shows the message of a 422 without field errors (business rule)', () => {
    const message = applyApiErrors(new ApiError(422, 'This email already has an active registration for this event.'), vi.fn(), ['email'])

    expect(message).toBe('This email already has an active registration for this event.')
  })

  it('shows the message when some errors have no matching field', () => {
    expect(applyApiErrors(new ApiError(422, 'Invalid.', { ticketTypeId: ['Gone.'] }), vi.fn(), ['email'])).toBe('Invalid.')
  })

  it('maps network errors to a translation key', () => {
    expect(applyApiErrors(new ApiError(0, 'network'), vi.fn(), [])).toBe('errors.network')
  })
})
