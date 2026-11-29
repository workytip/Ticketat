import { zodResolver } from '@hookform/resolvers/zod'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { CalendarDays, MapPin, Plus, Trash2, UserRound } from 'lucide-react'
import { useState } from 'react'
import { type Path, useFieldArray, useForm } from 'react-hook-form'
import { useTranslation } from 'react-i18next'
import { useNavigate, useParams } from 'react-router'
import { z } from 'zod'
import { FormField } from '@/components/form-field'
import { Alert } from '@/components/ui/alert'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardBody } from '@/components/ui/card'
import { Input } from '@/components/ui/input'
import { registrationPath, type Registration } from '@/features/registration/types'
import { currentLanguage } from '@/i18n'
import { api, ApiError } from '@/lib/api'
import { applyApiErrors } from '@/lib/form-errors'
import { formatEventDate, formatMoney } from '@/lib/format'
import type { PublicInvitation } from './types'

const schema = z.object({
  name: z.string().trim().min(1, 'errors.required').max(255),
  phone: z.string().max(30).optional(),
  company: z.string().max(255).optional(),
  jobTitle: z.string().max(255).optional(),
  guests: z.array(z.object({
    name: z.string().trim().min(1, 'errors.required').max(255),
    email: z.union([z.literal(''), z.email('errors.email')]),
  })),
})

type AcceptValues = z.infer<typeof schema>

/**
 * The page behind an invitation email link (/invitations/{token}): see the invitation,
 * accept it with guests (each guest gets their own registration and badge), or decline.
 */
export function InvitationPage() {
  const { token = '' } = useParams()
  const { t } = useTranslation()
  const language = currentLanguage()
  const queryKey = ['invitation', token]

  const invitation = useQuery({
    queryKey,
    queryFn: async ({ signal }) => (await api<{ data: PublicInvitation }>(`/invitations/${token}`, { signal })).data,
  })

  if (invitation.isPending) {
    return <div className="mx-auto h-96 max-w-2xl animate-pulse rounded-[var(--radius-card)] bg-[var(--border)]" aria-busy="true" />
  }

  if (invitation.isError) {
    return <Alert className="mx-auto max-w-2xl">{invitation.error instanceof ApiError && invitation.error.status === 404 ? t('invitation.notFound') : t('errors.generic')}</Alert>
  }

  const inv = invitation.data
  const { event } = inv

  return (
    <div className="mx-auto max-w-2xl space-y-6">
      <div className="space-y-3 text-center">
        <p className="text-sm tracking-[0.2em] text-gold-600 uppercase">{t('invitation.kicker', { organizer: event.organizer })}</p>
        <h1 className="font-serif text-4xl">{event.title}</h1>
        <div className="flex flex-wrap justify-center gap-x-5 gap-y-1 text-sm text-[var(--muted)]">
          <span className="inline-flex items-center gap-1.5"><CalendarDays className="size-4" aria-hidden />{formatEventDate(event.startsAt, event.timezone, language)}</span>
          <span className="inline-flex items-center gap-1.5"><MapPin className="size-4" aria-hidden />{event.venue.name}, {event.venue.city}</span>
        </div>
      </div>

      <Card>
        <CardBody className="space-y-6 p-6 sm:p-8">
          <div className="space-y-2 border-b border-[var(--border)] pb-5 text-center">
            <p className="font-serif text-xl">{inv.name ? t('invitation.dear', { name: inv.name }) : t('invitation.dearGuest')}</p>
            <p className="text-[var(--muted)]">
              {t('invitation.body', { ticket: inv.ticketType.name })}
              {inv.guestAllowance > 0 && ' ' + t('invitation.guests', { count: inv.guestAllowance })}
            </p>
            {inv.ticketType.price > 0 && <p className="text-sm">{t('invitation.price', { amount: formatMoney(inv.ticketType.price, inv.ticketType.currency, language) })}</p>}
          </div>

          {inv.status === 'pending' ? (
            <AcceptForm token={token} invitation={inv} queryKey={queryKey} />
          ) : (
            <div className="space-y-2 text-center">
              <Badge tone={inv.status === 'accepted' ? 'success' : 'neutral'} className="text-sm">{t(`invitation.status.${inv.status}`)}</Badge>
              <p className="text-[var(--muted)]">{t(`invitation.statusHelp.${inv.status}`)}</p>
              {inv.registrationReference && <p dir="ltr" className="font-mono text-sm">{inv.registrationReference}</p>}
            </div>
          )}
        </CardBody>
      </Card>
    </div>
  )
}

function AcceptForm({ token, invitation, queryKey }: { token: string; invitation: PublicInvitation; queryKey: string[] }) {
  const { t } = useTranslation()
  const navigate = useNavigate()
  const queryClient = useQueryClient()
  const [formError, setFormError] = useState<string | null>(null)
  const [confirmingDecline, setConfirmingDecline] = useState(false)
  const { register, handleSubmit, setError, control, formState: { errors, isSubmitting } } = useForm<AcceptValues>({
    resolver: zodResolver(schema),
    defaultValues: { name: invitation.name ?? '', guests: [] },
  })
  const guests = useFieldArray({ control, name: 'guests' })

  const decline = useMutation({
    mutationFn: async () => api<{ data: PublicInvitation }>(`/invitations/${token}/decline`, { method: 'POST' }),
    onSuccess: (response) => queryClient.setQueryData(queryKey, response.data),
  })

  const onSubmit = handleSubmit(async ({ guests: guestList, ...values }) => {
    setFormError(null)
    try {
      const { data } = await api<{ data: Registration }>(`/invitations/${token}/accept`, {
        method: 'POST',
        body: { ...values, guests: guestList.map(({ name, email }) => (email ? { name, email } : { name })) },
      })
      navigate(registrationPath(data.reference, data.manageToken!))
    } catch (error) {
      const fields: Path<AcceptValues>[] = ['name', 'phone', 'company', 'jobTitle', ...guestList.flatMap((_, i) => [`guests.${i}.name`, `guests.${i}.email`] as const)]
      setFormError(applyApiErrors(error, setError, fields))
    }
  })

  const error = (message?: string) => (message ? t(message) : undefined)
  const text = (field: 'name' | 'phone' | 'company' | 'jobTitle', label: string, type = 'text', autoComplete = 'off') => (
    <FormField id={field} label={label} error={error(errors[field]?.message)}>
      <Input id={field} type={type} autoComplete={autoComplete} aria-invalid={!!errors[field]} aria-describedby={errors[field] ? `${field}-error` : undefined} {...register(field)} />
    </FormField>
  )

  return (
    <form onSubmit={onSubmit} noValidate className="space-y-6">
      {(formError || decline.error) && <Alert>{formError ? t(formError, formError) : (decline.error as ApiError).message}</Alert>}

      <fieldset className="space-y-4">
        <legend className="mb-2 font-medium">{t('event.yourDetails')}</legend>
        {text('name', t('auth.name'), 'text', 'name')}
        <FormField id="email" label={t('auth.email')}>
          <Input id="email" value={invitation.email} readOnly disabled aria-describedby="email-help" />
        </FormField>
        <p id="email-help" className="-mt-2 text-xs text-[var(--muted)]">{t('invitation.emailFixed')}</p>
        <div className="grid gap-4 sm:grid-cols-2">
          {text('company', t('event.company'), 'text', 'organization')}
          {text('jobTitle', t('event.jobTitle'), 'text', 'organization-title')}
        </div>
        {text('phone', t('event.phone'), 'tel', 'tel')}
      </fieldset>

      {invitation.guestAllowance > 0 && (
        <fieldset className="space-y-4">
          <legend className="mb-1 font-medium">{t('invitation.yourGuests', { used: guests.fields.length, max: invitation.guestAllowance })}</legend>
          <p className="text-sm text-[var(--muted)]">{t('invitation.guestsHelp', { ticket: invitation.guestTicketType.name })}</p>
          {guests.fields.map((field, index) => (
            <div key={field.id} className="grid gap-3 rounded-lg border border-[var(--border)] p-4 sm:grid-cols-[1fr_1fr_auto] sm:items-start">
              <FormField id={`guests.${index}.name`} label={t('invitation.guestName', { number: index + 1 })} error={error(errors.guests?.[index]?.name?.message)}>
                <Input id={`guests.${index}.name`} aria-invalid={!!errors.guests?.[index]?.name} {...register(`guests.${index}.name`)} />
              </FormField>
              <FormField id={`guests.${index}.email`} label={t('invitation.guestEmail')} error={error(errors.guests?.[index]?.email?.message)}>
                <Input id={`guests.${index}.email`} type="email" aria-invalid={!!errors.guests?.[index]?.email} {...register(`guests.${index}.email`)} />
              </FormField>
              <Button type="button" variant="ghost" size="sm" className="sm:mt-7" onClick={() => guests.remove(index)} aria-label={t('invitation.removeGuest', { number: index + 1 })}>
                <Trash2 className="size-4" aria-hidden />
              </Button>
            </div>
          ))}
          {guests.fields.length < invitation.guestAllowance && (
            <Button type="button" variant="outline" onClick={() => guests.append({ name: '', email: '' })}>
              <Plus className="size-4" aria-hidden />{t('invitation.addGuest')}
            </Button>
          )}
        </fieldset>
      )}

      <div className="flex flex-col gap-3 sm:flex-row-reverse">
        <Button type="submit" variant="gold" size="lg" className="sm:flex-1" disabled={isSubmitting || decline.isPending}>
          <UserRound className="size-4" aria-hidden />{t('invitation.accept')}
        </Button>
        {!confirmingDecline && <Button type="button" variant="ghost" size="lg" onClick={() => setConfirmingDecline(true)}>{t('invitation.decline')}</Button>}
      </div>

      {confirmingDecline && (
        <div role="alertdialog" aria-labelledby="decline-question" className="space-y-3 rounded-lg border border-[var(--border)] p-4">
          <p id="decline-question">{t('invitation.confirmDecline')}</p>
          <div className="flex gap-3">
            <Button type="button" disabled={decline.isPending} onClick={() => decline.mutate()}>{t('invitation.decline')}</Button>
            <Button type="button" variant="ghost" onClick={() => setConfirmingDecline(false)}>{t('registration.keep')}</Button>
          </div>
        </div>
      )}
    </form>
  )
}
