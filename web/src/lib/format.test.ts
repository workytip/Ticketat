import { formatEventDate, formatMoney } from './format'

/** Intl puts a no-break space between currency and amount (keeps them on one line). */
const plain = (text: string) => text.replace(/\u00a0/g, ' ')

describe('format', () => {
  it('formats minor units as money in both languages', () => {
    expect(plain(formatMoney(150000, 'EGP', 'en'))).toBe('EGP 1,500')
    expect(plain(formatMoney(150050, 'EGP', 'en'))).toBe('EGP 1,500.50')
    expect(formatMoney(150000, 'EGP', 'ar')).toContain('١٬٥٠٠')
  })

  it('shows event times in the event timezone, not the visitor\'s', () => {
    // 17:00 UTC is 19:00 in Cairo (winter, UTC+2)
    expect(formatEventDate('2026-12-28T17:00:00+00:00', 'Africa/Cairo', 'en')).toContain('19:00')
  })
})
