import { changeLanguage } from '@/i18n'
import { mockApi } from '@/test/render'
import { api, ApiError, tokenStore } from './api'

describe('api client', () => {
  it('sends the language and the token, and returns the JSON body', async () => {
    const calls = mockApi({ 'GET /auth/me': { body: { data: { id: 1 } } } })
    tokenStore.set('1|secret')
    await changeLanguage('ar')

    await expect(api('/auth/me')).resolves.toEqual({ data: { id: 1 } })

    const headers = calls[0].init.headers as Record<string, string>
    expect(headers['Accept-Language']).toBe('ar')
    expect(headers.Authorization).toBe('Bearer 1|secret')
  })

  it('drops empty query values', async () => {
    const calls = mockApi({ 'GET /events': { body: { data: [] } } })

    await api('/events', { query: { search: '', city: 'Cairo', page: 2, x: undefined } })

    expect(calls[0].url.search).toBe('?city=Cairo&page=2')
  })

  it('turns API errors into ApiError with message and field errors', async () => {
    mockApi({ 'POST /auth/register': { status: 422, body: { message: 'The email has already been taken.', errors: { email: ['The email has already been taken.'] } } } })

    const error = await api('/auth/register', { method: 'POST', body: {} }).catch((e: unknown) => e)

    expect(error).toBeInstanceOf(ApiError)
    expect(error).toMatchObject({ status: 422, message: 'The email has already been taken.', errors: { email: ['The email has already been taken.'] } })
  })

  it('reports network failures as status 0', async () => {
    vi.stubGlobal('fetch', vi.fn().mockRejectedValue(new TypeError('Failed to fetch')))

    const error = (await api('/events').catch((e: unknown) => e)) as ApiError

    expect(error.isNetworkError).toBe(true)
  })
})
