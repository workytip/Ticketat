import { zodResolver } from '@hookform/resolvers/zod'
import { useState } from 'react'
import { useForm, useWatch } from 'react-hook-form'
import { useTranslation } from 'react-i18next'
import { useNavigate } from 'react-router'
import { z } from 'zod'
import { FormField } from '@/components/form-field'
import { Alert } from '@/components/ui/alert'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { useAuth } from '@/features/auth/auth-context'
import { registrationPath, type Registration } from '@/features/registration/types'
import { currentLanguage } from '@/i18n'
import { api } from '@/lib/api'
import { applyApiErrors } from '@/lib/form-errors'
import { formatMoney } from '@/lib/format'
import { cn } from '@/lib/utils'
import type { PublicEvent } from './types'

const schema = z.object({
  ticketTypeId: z.coerce.number<string>().int().positive('errors.required'),
  name: z.string().trim().min(1, 'errors.required').max(255),
  email: z.email('errors.email'),
  phone: z.string().max(30).optional(),
  company: z.string().max(255).optional(),
  jobTitle: z.string().max(255).optional(),
})

type RegisterInput = z.input<typeof schema>
type RegisterValues = z.output<typeof schema>
const fields = ['ticketTypeId', 'name', 'email', 'phone', 'company', 'jobTitle'] as const

/**
 * Registration for a public event. Signed-in users get their name and email filled in;
 * the API links the registration to their account (the token is sent automatically).
 */
export function RegisterForm({ event }: { event: PublicEvent }) {
  const { t } = useTranslation()
  const { user } = useAuth()
  const navigate = useNavigate()
  const language = currentLanguage()
  const [formError, setFormError] = useState<string | null>(null)
  const { register, handleSubmit, setError, control, formState: { errors, isSubmitting } } = useForm<RegisterInput, unknown, RegisterValues>({
    resolver: zodResolver(schema),
    defaultValues: {
      ticketTypeId: event.ticketTypes.length === 1 ? String(event.ticketTypes[0].id) : '',
      name: user?.name ?? '',
      email: user?.email ?? '',
    },
  })
  const selected = useWatch({ control, name: 'ticketTypeId' })

  const onSubmit = handleSubmit(async (values) => {
    setFormError(null)
    try {
      const { data } = await api<{ data: Registration }>(`/events/${event.slug}/registrations`, { method: 'POST', body: values })
      navigate(registrationPath(data.reference, data.manageToken!))
    } catch (error) {
      setFormError(applyApiErrors(error, setError, fields))
    }
  })

  const text = (field: (typeof fields)[number], label: string, type = 'text', autoComplete = 'off') => (
    <FormField id={field} label={label} error={errors[field]?.message && t(errors[field].message)}>
      <Input id={field} type={type} autoComplete={autoComplete} aria-invalid={!!errors[field]} aria-describedby={errors[field] ? `${field}-error` : undefined} {...register(field)} />
    </FormField>
  )

  return (
    <form onSubmit={onSubmit} noValidate className="space-y-6">
      {formError && <Alert>{t(formError, formError)}</Alert>}

      <fieldset className="space-y-3">
        <legend className="mb-2 font-medium">{t('event.chooseTicket')}</legend>
        {event.ticketTypes.map((type) => (
          <label
            key={type.id}
            className={cn(
              'flex cursor-pointer items-center justify-between gap-3 rounded-lg border bg-[var(--surface)] p-4 transition-colors',
              String(type.id) === selected ? 'border-gold-500 ring-1 ring-gold-500' : 'border-[var(--border)] hover:border-gold-400',
            )}
          >
            <span className="flex items-center gap-3">
              <input type="radio" value={type.id} className="size-4 accent-[var(--color-gold-600)]" {...register('ticketTypeId')} />
              <span>
                <span className="block font-medium">{type.name}</span>
                {type.requiresApproval && <Badge tone="gold" className="mt-1">{t('event.needsApproval')}</Badge>}
              </span>
            </span>
            <span className="font-semibold text-navy-800 dark:text-gold-400">
              {type.isFree ? t('event.free') : formatMoney(type.price, event.currency, language)}
            </span>
          </label>
        ))}
        {errors.ticketTypeId?.message && <p className="text-sm text-[var(--danger)]">{t(errors.ticketTypeId.message, errors.ticketTypeId.message)}</p>}
      </fieldset>

      <fieldset className="space-y-4">
        <legend className="mb-2 font-medium">{t('event.yourDetails')}</legend>
        {text('name', t('auth.name'), 'text', 'name')}
        {text('email', t('auth.email'), 'email', 'email')}
        <div className="grid gap-4 sm:grid-cols-2">
          {text('company', t('event.company'), 'text', 'organization')}
          {text('jobTitle', t('event.jobTitle'), 'text', 'organization-title')}
        </div>
        {text('phone', t('event.phone'), 'tel', 'tel')}
      </fieldset>

      <Button type="submit" variant="gold" size="lg" className="w-full" disabled={isSubmitting}>{t('event.submit')}</Button>
    </form>
  )
}
