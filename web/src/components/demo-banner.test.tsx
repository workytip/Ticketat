import { screen } from '@testing-library/react'
import { mockApi, renderRoute } from '@/test/render'

describe('demo banner', () => {
  afterEach(() => vi.unstubAllEnvs())

  it('tells visitors the site is a demo when VITE_DEMO_MODE is on', async () => {
    vi.stubEnv('VITE_DEMO_MODE', 'true')
    mockApi({ 'GET /events': { body: { data: [], meta: { currentPage: 1, lastPage: 1, perPage: 15, from: null, to: null, total: 0 } } } })
    renderRoute('/events')

    expect(await screen.findByRole('note')).toHaveTextContent(/Demo only\..*no card is charged/)
  })

  it('stays hidden on a real deployment', async () => {
    vi.stubEnv('VITE_DEMO_MODE', 'false')
    mockApi({ 'GET /events': { body: { data: [], meta: { currentPage: 1, lastPage: 1, perPage: 15, from: null, to: null, total: 0 } } } })
    renderRoute('/events')

    await screen.findByRole('heading', { level: 1 })
    expect(screen.queryByRole('note')).not.toBeInTheDocument()
  })
})
