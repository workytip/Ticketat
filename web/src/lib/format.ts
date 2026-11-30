import type { Language } from '@/i18n'

const locales: Record<Language, string> = { en: 'en-GB', ar: 'ar-EG' }

/**
 * Amounts come in minor units (150000 = EGP 1,500.00): integers, because floats cannot
 * store most decimals exactly (0.1 + 0.2 = 0.30000000000000004). The API and the database
 * only ever see integers; dividing by 100 happens here, for display only. Whole amounts
 * are shown without ".00".
 */
export function formatMoney(minor: number, currency: string, language: Language): string {
  return new Intl.NumberFormat(locales[language], { style: 'currency', currency, maximumFractionDigits: minor % 100 === 0 ? 0 : 2 }).format(minor / 100)
}

/** 5000.5 (EGP typed in a form) → 500050 piastres. Rounded so float noise (0.1 + 0.2) never reaches the API. */
export function toMinorUnits(major: number): number {
  return Math.round(major * 100)
}

/** Dates come in UTC; events are shown in their own timezone, not the visitor's. */
export function formatEventDate(iso: string, timeZone: string, language: Language): string {
  return new Intl.DateTimeFormat(locales[language], { dateStyle: 'full', timeStyle: 'short', timeZone }).format(new Date(iso))
}

export function formatShortDate(iso: string, timeZone: string, language: Language): { day: string; month: string } {
  const date = new Date(iso)

  return {
    day: new Intl.DateTimeFormat(locales[language], { day: 'numeric', timeZone }).format(date),
    month: new Intl.DateTimeFormat(locales[language], { month: 'short', timeZone }).format(date),
  }
}

/** "17:42" in the event's timezone (check-in times at the door). */
export function formatTime(iso: string, timeZone: string, language: Language): string {
  return new Intl.DateTimeFormat(locales[language], { timeStyle: 'short', timeZone }).format(new Date(iso))
}
