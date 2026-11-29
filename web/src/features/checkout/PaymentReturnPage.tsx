import { useEffect } from 'react'
import { useTranslation } from 'react-i18next'
import { Navigate } from 'react-router'
import { Alert } from '@/components/ui/alert'
import { pendingCheckout, registrationPath } from '@/features/registration/types'

/**
 * Real providers (Stripe, Paymob) redirect here. The redirect is not proof of payment:
 * the registration page waits for the webhook before showing "confirmed".
 */
export function PaymentReturnPage({ outcome }: { outcome: 'success' | 'cancelled' }) {
  const { t } = useTranslation()
  const pending = pendingCheckout.take()

  useEffect(() => {
    document.title = 'Ticketat'
  }, [])

  if (pending) {
    return <Navigate to={registrationPath(pending.reference, pending.token)} replace state={{ justPaid: outcome === 'success' }} />
  }

  return <Alert tone={outcome === 'success' ? 'success' : 'danger'} className="mx-auto max-w-xl">{t(outcome === 'success' ? 'payment.returned' : 'payment.cancelled')}</Alert>
}
