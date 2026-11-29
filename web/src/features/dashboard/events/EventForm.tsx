import { zodResolver } from '@hookform/resolvers/zod'
import { useQuery } from '@tanstack/react-query'
import { useState } from 'react'
import { useForm, useWatch } from 'react-hook-form'
import { useTranslation } from 'react-i18next'
import { Link } from 'react-router'
import { z } from 'zod'
import { FormField } from '@/components/form-field'
import { Alert } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Select } from '@/components/ui/select'
import { Textarea } from '@/components/ui/textarea'
import { applyApiErrors } from '@/lib/form-errors'
import { timeZones, utcToWallTime } from '@/lib/timezone'
import { cn } from '@/lib/utils'
import { useOrganization } from '../organization-context'
import { dashboardKeys, fetchVenues } from '../queries'
import { CURRENCIES, type OrganizerEvent } from '../types'
import { toEventBody } from './event-body'

const schema = z
  .object({
    venueId: z.coerce.number<string>().int().positive('errors.required'),
    title: z.string().trim().min(1, 'errors.required').max(255),
    description: z.string().max(5000),
    accessMode: z.enum(['public', 'invite_only']),
    seatingMode: z.enum(['attendee_choice', 'assigned', 'open']),
    currency: z.enum(CURRENCIES),
    timezone: z.string().min(1),
    startsAt: z.string().min(1, 'errors.required'),
    endsAt: z.string().min(1, 'errors.required'),
    refundDeadline: z.string(),
  })
  // Wall times in the same timezone compare correctly as strings (YYYY-MM-DDTHH:mm)
  .refine((v) => !v.startsAt || !v.endsAt || v.endsAt > v.startsAt, { path: ['endsAt'], message: 'eventsAdmin.endsAfterStart' })
  .refine((v) => !v.refundDeadline || !v.startsAt || v.refundDeadline <= v.startsAt, { path: ['refundDeadline'], message: 'eventsAdmin.refundBeforeStart' })

type EventInput = z.input<typeof schema>
export type EventValues = z.output<typeof schema>
const fields = ['venueId', 'title', 'description', 'accessMode', 'seatingMode', 'currency', 'timezone', 'startsAt', 'endsAt', 'refundDeadline'] as const
/**
 * Create or edit an event. Times are typed in the event's own timezone (a Cairo ceremony is
 * entered in Cairo time even by an organizer abroad) and sent to the API in UTC.
 */
export function EventForm({ event, submitLabel, onSubmit }: { event?: OrganizerEvent; submitLabel: string; onSubmit: (body: Record<string, unknown>) => Promise<void> }) {
  const { t } = useTranslation()
  const organization = useOrganization()
  const [formError, setFormError] = useState<string | null>(null)
  const published = event?.status === 'published'
  const venues = useQuery({ queryKey: dashboardKeys.venues(organization.slug), queryFn: ({ signal }) => fetchVenues(organization.slug, signal) })
  const tz = event?.timezone ?? 'Africa/Cairo'
  const { register, control, handleSubmit, setError, formState: { errors, isSubmitting } } = useForm<EventInput, unknown, EventValues>({
    resolver: zodResolver(schema),
    defaultValues: event
      ? {
          venueId: String(event.venue.id), title: event.title, description: event.description ?? '', accessMode: event.accessMode, seatingMode: event.seatingMode,
          currency: event.currency as EventValues['currency'], timezone: tz, startsAt: utcToWallTime(event.startsAt, tz), endsAt: utcToWallTime(event.endsAt, tz),
          refundDeadline: event.refundDeadline ? utcToWallTime(event.refundDeadline, tz) : '',
        }
      : { venueId: '', title: '', description: '', accessMode: 'public', seatingMode: 'open', currency: 'EGP', timezone: 'Africa/Cairo', startsAt: '', endsAt: '', refundDeadline: '' },
  })
  const [accessMode, seatingMode, timezone] = useWatch({ control, name: ['accessMode', 'seatingMode', 'timezone'] })

  const submit = handleSubmit(async (values) => {
    setFormError(null)
    try {
      await onSubmit(toEventBody(values, published))
    } catch (error) {
      setFormError(applyApiErrors(error, setError, fields))
    }
  })

  const message = (key?: string) => (key ? t(key, key) : undefined)
  const choice = (name: 'accessMode' | 'seatingMode', value: string, selected: string) => (
    <label key={value} className={cn('flex cursor-pointer gap-3 rounded-lg border p-4 transition-colors', value === selected ? 'border-gold-500 ring-1 ring-gold-500' : 'border-[var(--border)] hover:border-gold-400')}>
      <input type="radio" value={value} className="mt-1 size-4 accent-[var(--color-gold-600)]" {...register(name)} />
      <span>
        <span className="block font-medium">{t(`eventsAdmin.${name}.${value}`)}</span>
        <span className="block text-sm text-[var(--muted)]">{t(`eventsAdmin.${name}Help.${value}`)}</span>
      </span>
    </label>
  )

  if (venues.data?.length === 0) {
    return (
      <p className="rounded-[var(--radius-card)] border border-dashed border-[var(--border)] p-8 text-center">
        {t('eventsAdmin.needsVenue')} <Link to="../../venues/new" relative="path" className="font-medium text-gold-600 hover:underline">{t('venues.new')}</Link>
      </p>
    )
  }

  return (
    <form onSubmit={submit} noValidate className="space-y-8">
      {formError && <Alert>{t(formError, formError)}</Alert>}
      {published && <p className="rounded-lg border border-gold-400 bg-gold-100/40 px-4 py-3 text-sm dark:bg-gold-500/10">{t('eventsAdmin.lockedHelp')}</p>}

      <div className="grid gap-4 sm:grid-cols-2">
        <div className="sm:col-span-2">
          <FormField id="title" label={t('eventsAdmin.eventTitle')} error={message(errors.title?.message)}>
            <Input id="title" aria-invalid={!!errors.title} {...register('title')} />
          </FormField>
        </div>
        <div className="sm:col-span-2">
          <FormField id="description" label={t('eventsAdmin.description')} error={message(errors.description?.message)}>
            <Textarea id="description" rows={4} {...register('description')} />
          </FormField>
        </div>
        {!published && (
          <>
            <FormField id="venueId" label={t('eventsAdmin.venue')} error={message(errors.venueId?.message)}>
              <Select id="venueId" aria-invalid={!!errors.venueId} {...register('venueId')}>
                <option value="">{t('eventsAdmin.chooseVenue')}</option>
                {venues.data?.map((venue) => <option key={venue.id} value={venue.id}>{venue.name} · {venue.city}</option>)}
              </Select>
            </FormField>
            <FormField id="currency" label={t('eventsAdmin.currency')} error={message(errors.currency?.message)}>
              <Select id="currency" {...register('currency')}>
                {CURRENCIES.map((code) => <option key={code} value={code}>{code}</option>)}
              </Select>
            </FormField>
          </>
        )}
      </div>

      {published && event ? (
        // Locked after publishing: shown, not editable (not registered, so their saved values are kept)
        <dl className="grid gap-4 rounded-lg border border-[var(--border)] p-4 text-sm sm:grid-cols-4">
          <div><dt className="text-xs text-[var(--muted)]">{t('eventsAdmin.venue')}</dt><dd>{event.venue.name}</dd></div>
          <div><dt className="text-xs text-[var(--muted)]">{t('eventsAdmin.whoCanAttend')}</dt><dd>{t(`eventsAdmin.accessMode.${event.accessMode}`)}</dd></div>
          <div><dt className="text-xs text-[var(--muted)]">{t('eventsAdmin.seating')}</dt><dd>{t(`eventsAdmin.seatingMode.${event.seatingMode}`)}</dd></div>
          <div><dt className="text-xs text-[var(--muted)]">{t('eventsAdmin.currency')}</dt><dd>{event.currency}</dd></div>
        </dl>
      ) : (
        <>
          <fieldset className="space-y-3">
            <legend className="mb-2 font-medium">{t('eventsAdmin.whoCanAttend')}</legend>
            <div className="grid gap-3 sm:grid-cols-2">{(['public', 'invite_only'] as const).map((value) => choice('accessMode', value, accessMode))}</div>
          </fieldset>

          <fieldset className="space-y-3">
            <legend className="mb-2 font-medium">{t('eventsAdmin.seating')}</legend>
            <div className="grid gap-3 sm:grid-cols-3">{(['open', 'attendee_choice', 'assigned'] as const).map((value) => choice('seatingMode', value, seatingMode))}</div>
          </fieldset>
        </>
      )}

      <fieldset className="grid gap-4 sm:grid-cols-2">
        <legend className="mb-2 font-medium">{t('eventsAdmin.when')}</legend>
        <div className="sm:col-span-2">
          <FormField id="timezone" label={t('eventsAdmin.timezone')} error={message(errors.timezone?.message)}>
            <Select id="timezone" aria-describedby="timezone-help" {...register('timezone')}>
              {timeZones().map((zone) => <option key={zone} value={zone}>{zone}</option>)}
            </Select>
          </FormField>
          <p id="timezone-help" className="mt-1 text-xs text-[var(--muted)]">{t('eventsAdmin.timezoneHelp', { timezone })}</p>
        </div>
        <FormField id="startsAt" label={t('eventsAdmin.startsAt')} error={message(errors.startsAt?.message)}>
          <Input id="startsAt" type="datetime-local" aria-invalid={!!errors.startsAt} {...register('startsAt')} />
        </FormField>
        <FormField id="endsAt" label={t('eventsAdmin.endsAt')} error={message(errors.endsAt?.message)}>
          <Input id="endsAt" type="datetime-local" aria-invalid={!!errors.endsAt} {...register('endsAt')} />
        </FormField>
        <div className="sm:col-span-2">
          <FormField id="refundDeadline" label={t('eventsAdmin.refundDeadline')} error={message(errors.refundDeadline?.message)}>
            <Input id="refundDeadline" type="datetime-local" aria-describedby="refund-help" aria-invalid={!!errors.refundDeadline} {...register('refundDeadline')} />
          </FormField>
          <p id="refund-help" className="mt-1 text-xs text-[var(--muted)]">{t('eventsAdmin.refundHelp')}</p>
        </div>
      </fieldset>

      <Button type="submit" variant="gold" size="lg" disabled={isSubmitting}>{submitLabel}</Button>
    </form>
  )
}
