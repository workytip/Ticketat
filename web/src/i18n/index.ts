import i18n from 'i18next'
import { initReactI18next } from 'react-i18next'
import ar from './ar.json'
import en from './en.json'

export type Language = 'en' | 'ar'

const STORAGE_KEY = 'ticketat.language'

/**
 * ?lang=ar in any link opens the app in that language (shareable links), then the
 * saved choice, then the browser language.
 */
function initialLanguage(): Language {
  const fromUrl = new URLSearchParams(window.location.search).get('lang')
  if (fromUrl === 'ar' || fromUrl === 'en') {
    try {
      localStorage.setItem(STORAGE_KEY, fromUrl)
    } catch {
      // Applies to this visit only
    }

    return fromUrl
  }

  try {
    const value = localStorage.getItem(STORAGE_KEY)
    if (value === 'ar' || value === 'en') return value
  } catch {
    // Storage can be unavailable (private mode): fall back to the browser language
  }

  return navigator.language.startsWith('ar') ? 'ar' : 'en'
}

/**
 * Reflect the language on <html>: lang for fonts and screen readers, dir for RTL layout.
 */
export function applyDocumentLanguage(language: Language): void {
  document.documentElement.lang = language
  document.documentElement.dir = language === 'ar' ? 'rtl' : 'ltr'
}

export async function changeLanguage(language: Language): Promise<void> {
  await i18n.changeLanguage(language)
  applyDocumentLanguage(language)

  try {
    localStorage.setItem(STORAGE_KEY, language)
  } catch {
    // Not persisted; the choice still applies to this visit
  }
}

export function currentLanguage(): Language {
  return i18n.language === 'ar' ? 'ar' : 'en'
}

void i18n.use(initReactI18next).init({
  resources: { en: { translation: en }, ar: { translation: ar } },
  lng: initialLanguage(),
  fallbackLng: 'en',
  interpolation: { escapeValue: false },
})

applyDocumentLanguage(currentLanguage())

export default i18n
