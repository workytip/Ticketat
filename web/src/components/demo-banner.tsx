import { FlaskConical } from 'lucide-react'
import { useTranslation } from 'react-i18next'

/**
 * A strip above the header on every page of the demo site: it is not a real ticketing
 * service yet, payments are simulated, and the events are sample data. So nobody tries to
 * buy a real ticket, and an interviewer knows at a glance what they are looking at.
 *
 * VITE_DEMO_MODE is read at build time (Vite replaces it in the bundle), like the API URL;
 * deploy.sh turns it on when the server runs the fake payment gateway.
 */
export function DemoBanner() {
  const { t } = useTranslation()
  if (import.meta.env.VITE_DEMO_MODE !== 'true') return null

  return (
    <div role="note" className="bg-gold-400 px-4 py-2 text-center text-sm text-navy-900 print:hidden">
      <FlaskConical className="me-1.5 inline size-4 align-[-3px]" aria-hidden />
      <strong>{t('demo.title')}</strong> {t('demo.body')}
    </div>
  )
}
