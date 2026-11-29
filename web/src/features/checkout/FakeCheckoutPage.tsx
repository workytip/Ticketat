import { useMutation, useQuery } from '@tanstack/react-query'
import { CreditCard, FlaskConical } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { useNavigate, useParams, useSearchParams } from 'react-router'
import { Alert } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Card, CardBody } from '@/components/ui/card'
import { registrationPath } from '@/features/registration/types'
import { currentLanguage } from '@/i18n'
import { api } from '@/lib/api'
import { formatMoney } from '@/lib/format'

type FakeCheckout = { reference: string; amount: number; currency: string; status: string }

/**
 * Stands in for a provider's hosted checkout page with the API's fake gateway
 * (local development and the demo). Paying sends a signed webhook through the real
 * pipeline; then the attendee goes back to their registration, which waits for it.
 */
export function FakeCheckoutPage() {
  const { reference } = useParams()
  const [params] = useSearchParams()
  const { t } = useTranslation()
  const navigate = useNavigate()
  const back = registrationPath(params.get('registration') ?? '', params.get('token') ?? '')

  const checkout = useQuery({
    queryKey: ['fake-checkout', reference],
    queryFn: async () => (await api<{ data: FakeCheckout }>(`/fake-gateway/${reference}`)).data,
  })

  const send = useMutation({
    mutationFn: (outcome: 'pay' | 'fail') => api(`/fake-gateway/${reference}/${outcome}`, { method: 'POST' }),
    onSuccess: (_, outcome) => navigate(back, { state: { justPaid: outcome === 'pay' } }),
  })

  return (
    <div className="mx-auto max-w-md">
      <Card>
        <CardBody className="space-y-6 p-8">
          <div className="flex items-center gap-3">
            <FlaskConical className="size-6 text-gold-600" aria-hidden />
            <div>
              <h1 className="font-serif text-2xl">{t('checkout.title')}</h1>
              <p className="text-sm text-[var(--muted)]">{t('checkout.subtitle')}</p>
            </div>
          </div>

          {checkout.isError && <Alert>{t('errors.generic')}</Alert>}

          {checkout.data && (
            <>
              <dl className="space-y-3 rounded-lg bg-[var(--background)] p-4">
                <div className="flex justify-between"><dt className="text-[var(--muted)]">{t('checkout.amount')}</dt><dd className="font-semibold">{formatMoney(checkout.data.amount, checkout.data.currency, currentLanguage())}</dd></div>
                <div className="flex justify-between"><dt className="text-[var(--muted)]">{t('checkout.testCard')}</dt><dd dir="ltr" className="font-mono">4242 4242 4242 4242</dd></div>
              </dl>
              <div className="space-y-3">
                <Button variant="gold" size="lg" className="w-full" disabled={send.isPending} onClick={() => send.mutate('pay')}>
                  <CreditCard className="size-4" aria-hidden />{t('checkout.pay')}
                </Button>
                <Button variant="ghost" className="w-full" disabled={send.isPending} onClick={() => send.mutate('fail')}>{t('checkout.fail')}</Button>
              </div>
            </>
          )}
        </CardBody>
      </Card>
    </div>
  )
}
