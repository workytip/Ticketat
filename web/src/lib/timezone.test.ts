import { utcToWallTime, wallTimeToUtc } from './timezone'

describe('event timezone conversion', () => {
  it('reads a wall time in the event timezone, whatever the browser timezone', () => {
    expect(wallTimeToUtc('2026-12-28T19:00', 'Africa/Cairo')).toBe('2026-12-28T17:00:00Z') // UTC+2 in winter
    expect(wallTimeToUtc('2026-12-28T19:00', 'Asia/Riyadh')).toBe('2026-12-28T16:00:00Z')
    expect(wallTimeToUtc('2026-12-28T19:00', 'UTC')).toBe('2026-12-28T19:00:00Z')
  })

  it('follows daylight saving time', () => {
    expect(wallTimeToUtc('2026-07-10T19:00', 'Europe/London')).toBe('2026-07-10T18:00:00Z')
    expect(wallTimeToUtc('2026-01-10T19:00', 'Europe/London')).toBe('2026-01-10T19:00:00Z')
  })

  it('round trips for editing', () => {
    expect(utcToWallTime('2026-12-28T17:00:00+00:00', 'Africa/Cairo')).toBe('2026-12-28T19:00')
    expect(utcToWallTime(wallTimeToUtc('2026-07-10T09:30', 'America/New_York'), 'America/New_York')).toBe('2026-07-10T09:30')
  })
})
