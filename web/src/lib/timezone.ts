/**
 * Event times are entered in the event's own timezone (a ceremony in Cairo is typed as
 * Cairo time, even by an organizer abroad). <input type="datetime-local"> has no timezone,
 * so these convert between its "YYYY-MM-DDTHH:mm" value and UTC ISO strings for the API.
 */

/**
 * Minutes to add to UTC to get the wall clock in `timeZone` at that instant.
 *
 * JavaScript has no "offset of a time zone" function, so: ask Intl to format the instant
 * in that zone ("12/28/2026, 19:00:00"), read the parts back as if they were UTC, and the
 * difference with the real instant is the offset (+120 for Cairo in winter). It depends
 * on the instant because of daylight saving time.
 */
function offsetMinutes(utcMs: number, timeZone: string): number {
  const parts = Object.fromEntries(
    new Intl.DateTimeFormat('en-US', { timeZone, hourCycle: 'h23', year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', second: '2-digit' })
      .formatToParts(new Date(utcMs))
      .map((part) => [part.type, part.value]),
  )
  const wall = Date.UTC(+parts.year, +parts.month - 1, +parts.day, +parts.hour, +parts.minute, +parts.second)

  return Math.round((wall - utcMs) / 60_000)
}

/** "2026-12-28T19:00" in Africa/Cairo → "2026-12-28T17:00:00Z" */
export function wallTimeToUtc(local: string, timeZone: string): string {
  const [date, time] = local.split('T')
  const [year, month, day] = date.split('-').map(Number)
  const [hour, minute] = time.split(':').map(Number)
  // Pretend the typed time is UTC, then shift it by the zone's offset
  const asIfUtc = Date.UTC(year, month - 1, day, hour, minute)
  // Twice: the offset depends on the instant, and the first guess can land on the other
  // side of a daylight saving change; the second uses the offset of the corrected instant
  let utc = asIfUtc - offsetMinutes(asIfUtc, timeZone) * 60_000
  utc = asIfUtc - offsetMinutes(utc, timeZone) * 60_000

  return new Date(utc).toISOString().replace('.000Z', 'Z')
}

/** "2026-12-28T17:00:00+00:00" shown in Africa/Cairo → "2026-12-28T19:00" */
export function utcToWallTime(iso: string, timeZone: string): string {
  const utc = new Date(iso).getTime()

  return new Date(utc + offsetMinutes(utc, timeZone) * 60_000).toISOString().slice(0, 16)
}

/** All IANA timezones the browser knows, for the event form. */
export function timeZones(): string[] {
  return typeof Intl.supportedValuesOf === 'function' ? Intl.supportedValuesOf('timeZone') : ['Africa/Cairo', 'UTC']
}
