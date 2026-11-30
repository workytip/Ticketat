import '@testing-library/jest-dom/vitest'
import { cleanup } from '@testing-library/react'
import { changeLanguage } from '@/i18n'

beforeEach(async () => {
  localStorage.clear()
  sessionStorage.clear()
  await changeLanguage('en')
})

afterEach(() => {
  cleanup()
  vi.unstubAllGlobals()
})
