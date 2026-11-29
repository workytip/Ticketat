import { changeLanguage } from '.'

describe('language', () => {
  it('switches the document direction and language', async () => {
    await changeLanguage('ar')
    expect(document.documentElement).toHaveAttribute('dir', 'rtl')
    expect(document.documentElement).toHaveAttribute('lang', 'ar')

    await changeLanguage('en')
    expect(document.documentElement).toHaveAttribute('dir', 'ltr')
  })

  it('remembers the choice', async () => {
    await changeLanguage('ar')

    expect(localStorage.getItem('ticketat.language')).toBe('ar')
  })
})

it('takes the language from ?lang= in the link', async () => {
  window.history.replaceState(null, '', '/events?lang=ar')
  vi.resetModules()

  const { currentLanguage } = await import('.')

  expect(currentLanguage()).toBe('ar')
  window.history.replaceState(null, '', '/')
})
