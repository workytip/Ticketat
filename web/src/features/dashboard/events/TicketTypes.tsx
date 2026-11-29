import { zodResolver } from '@hookform/resolvers/zod'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Pencil, Plus, Trash2 } from 'lucide-react'
import { useState } from 'react'
import { useForm, useWatch } from 'react-hook-form'
import { useTranslation } from 'react-i18next'
import { z } from 'zod'
import { FormField } from '@/components/form-field'
import { Alert } from '@/components/ui/alert'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { currentLanguage } from '@/i18n'
import { api, ApiError } from '@/lib/api'
import { applyApiErrors } from '@/lib/form-errors'
import { formatMoney, toMinorUnits } from '@/lib/format'
import { useOrganization } from '../organization-context'
import { dashboardKeys, fetchVenue } from '../queries'
import type { OrganizerEvent, TicketType, VenueSection } from '../types'

/**
 * Ticket types of an event: price (typed in major units, sent in minor units), capacity,
 * approval, and for seated events the sections their holders sit in.
 */
export function TicketTypes({ event, editable }: { event: OrganizerEvent; editable: boolean }) {
  const { t } = useTranslation()
  const organization = useOrganization()
  const language = currentLanguage()
  const queryClient = useQueryClient()
  const [editing, setEditing] = useState<number | 'new' | null>(null)
  const [deleting, setDeleting] = useState<number | null>(null)
  const seated = event.seatingMode !== 'open'
  const venue = useQuery({
    queryKey: dashboardKeys.venue(organization.slug, event.venue.id),
    queryFn: ({ signal }) => fetchVenue(organization.slug, event.venue.id, signal),
    enabled: seated,
  })
  const sections = venue.data?.sections ?? []
  const ticketTypes = event.ticketTypes ?? []
  const list = new Intl.ListFormat(language, { type: 'conjunction' })
  const refresh = () => Promise.all([
    queryClient.invalidateQueries({ queryKey: dashboardKeys.event(organization.slug, event.id), exact: true }),
    queryClient.invalidateQueries({ queryKey: dashboardKeys.events(organization.slug), exact: true }),
  ])

  const remove = useMutation({
    mutationFn: (id: number) => api(`/organizations/${organization.slug}/events/${event.id}/ticket-types/${id}`, { method: 'DELETE' }),
    onSuccess: async () => {
      setDeleting(null)
      await refresh()
    },
  })

  return (
    <div className="space-y-4">
      {remove.error && <Alert>{remove.error instanceof ApiError && !remove.error.isNetworkError ? remove.error.message : t('errors.network')}</Alert>}
      {ticketTypes.length === 0 && editing !== 'new' && <p className="text-sm text-[var(--muted)]">{t('ticketTypes.empty')}</p>}

      <ul className="space-y-3">
        {ticketTypes.map((type) => (
          <li key={type.id} className="rounded-lg border border-[var(--border)] p-4">
            {editing === type.id ? (
              <TicketTypeForm event={event} sections={sections} ticketType={type} onDone={async (saved) => { if (saved) await refresh(); setEditing(null) }} />
            ) : (
              <div className="flex flex-wrap items-center gap-x-4 gap-y-2">
                <div className="min-w-0 flex-1">
                  <p className="font-medium">{type.name} {type.requiresApproval && <Badge tone="gold" className="ms-1">{t('event.needsApproval')}</Badge>}</p>
                  <p className="text-sm text-[var(--muted)]">
                    {type.isFree ? t('event.free') : formatMoney(type.price, event.currency, language)} · {t('ticketTypes.capacityValue', { count: type.capacity })}
                    {seated && ` · ${list.format(sections.filter((s) => type.sectionIds.includes(s.id)).map((s) => s.name)) || t('ticketTypes.noSections')}`}
                  </p>
                </div>
                {editable && deleting !== type.id && (
                  <div className="flex gap-1">
                    <Button variant="ghost" size="sm" onClick={() => setEditing(type.id)} aria-label={t('ticketTypes.edit', { name: type.name })}><Pencil className="size-4" aria-hidden /></Button>
                    <Button variant="ghost" size="sm" onClick={() => setDeleting(type.id)} aria-label={t('ticketTypes.delete', { name: type.name })}><Trash2 className="size-4" aria-hidden /></Button>
                  </div>
                )}
                {deleting === type.id && (
                  <div role="alertdialog" aria-label={t('ticketTypes.delete', { name: type.name })} className="flex w-full flex-wrap items-center gap-3 border-t border-[var(--border)] pt-3">
                    <span className="flex-1 text-sm">{t('ticketTypes.confirmDelete', { name: type.name })}</span>
                    <Button size="sm" className="bg-[var(--danger)]" disabled={remove.isPending} onClick={() => remove.mutate(type.id)}>{t('dashboard.delete')}</Button>
                    <Button size="sm" variant="ghost" onClick={() => setDeleting(null)}>{t('dashboard.keep')}</Button>
                  </div>
                )}
              </div>
            )}
          </li>
        ))}
      </ul>

      {editable && (editing === 'new' ? (
        <div className="rounded-lg border border-gold-400 p-4">
          <TicketTypeForm event={event} sections={sections} onDone={async (saved) => { if (saved) await refresh(); setEditing(null) }} />
        </div>
      ) : (
        <Button variant="outline" onClick={() => setEditing('new')}><Plus className="size-4" aria-hidden />{t('ticketTypes.add')}</Button>
      ))}
    </div>
  )
}

const schema = z.object({
  name: z.string().trim().min(1, 'errors.required').max(100),
  price: z.coerce.number<string>().min(0, 'ticketTypes.priceMin'),
  capacity: z.coerce.number<string>().int().min(1, 'ticketTypes.capacityRange').max(100_000, 'ticketTypes.capacityRange'),
  requiresApproval: z.boolean(),
  sectionIds: z.array(z.string()),
})

type TicketTypeInput = z.input<typeof schema>
type TicketTypeValues = z.output<typeof schema>

function TicketTypeForm({ event, sections, ticketType, onDone }: { event: OrganizerEvent; sections: VenueSection[]; ticketType?: TicketType; onDone: (saved: boolean) => Promise<void> }) {
  const { t } = useTranslation()
  const organization = useOrganization()
  const [formError, setFormError] = useState<string | null>(null)
  const seated = event.seatingMode !== 'open'
  const id = (field: string) => `${ticketType?.id ?? 'new'}-${field}`
  const { register, control, handleSubmit, setError, formState: { errors, isSubmitting } } = useForm<TicketTypeInput, unknown, TicketTypeValues>({
    resolver: zodResolver(schema),
    defaultValues: ticketType
      ? { name: ticketType.name, price: String(ticketType.price / 100), capacity: String(ticketType.capacity), requiresApproval: ticketType.requiresApproval, sectionIds: ticketType.sectionIds.map(String) }
      : { name: '', price: '0', capacity: '', requiresApproval: false, sectionIds: [] },
  })
  const chosen = useWatch({ control, name: 'sectionIds' })
  const seats = sections.filter((s) => chosen.includes(String(s.id))).reduce((sum, s) => sum + s.seatCount, 0)

  const submit = handleSubmit(async (values) => {
    setFormError(null)
    if (seated && values.sectionIds.length === 0) {
      setError('sectionIds', { message: 'ticketTypes.sectionsRequired' })
      return
    }
    const body = {
      name: values.name,
      price: toMinorUnits(values.price),
      capacity: values.capacity,
      requiresApproval: values.requiresApproval,
      ...(seated ? { sectionIds: values.sectionIds.map(Number) } : {}),
    }
    const base = `/organizations/${organization.slug}/events/${event.id}/ticket-types`
    try {
      await api(ticketType ? `${base}/${ticketType.id}` : base, { method: ticketType ? 'PATCH' : 'POST', body })
      await onDone(true)
    } catch (error) {
      setFormError(applyApiErrors(error, setError, ['name', 'price', 'capacity', 'requiresApproval', 'sectionIds']))
    }
  })

  const message = (key?: string) => (key ? t(key, key) : undefined)

  return (
    <form onSubmit={submit} noValidate className="space-y-4">
      {formError && <Alert>{t(formError, formError)}</Alert>}
      <div className="grid gap-4 sm:grid-cols-3">
        <FormField id={id('name')} label={t('ticketTypes.name')} error={message(errors.name?.message)}>
          <Input id={id('name')} placeholder={t('ticketTypes.namePlaceholder')} aria-invalid={!!errors.name} {...register('name')} />
        </FormField>
        <FormField id={id('price')} label={t('ticketTypes.price', { currency: event.currency })} error={message(errors.price?.message)}>
          <Input id={id('price')} type="number" min={0} step="0.01" inputMode="decimal" aria-invalid={!!errors.price} {...register('price')} />
        </FormField>
        <FormField id={id('capacity')} label={t('ticketTypes.capacity')} error={message(errors.capacity?.message)}>
          <Input id={id('capacity')} type="number" min={1} aria-invalid={!!errors.capacity} aria-describedby={seated ? id('seats') : undefined} {...register('capacity')} />
        </FormField>
      </div>

      {seated && (
        <fieldset className="space-y-2">
          <legend className="text-sm font-medium">{t('ticketTypes.sections')}</legend>
          <div className="flex flex-wrap gap-2">
            {sections.map((section) => (
              <label key={section.id} className="flex cursor-pointer items-center gap-2 rounded-lg border border-[var(--border)] px-3 py-2 text-sm has-checked:border-gold-500 has-checked:bg-gold-100/40 dark:has-checked:bg-gold-500/10">
                <input type="checkbox" value={section.id} className="size-4 accent-[var(--color-gold-600)]" {...register('sectionIds')} />
                {section.name} <span className="text-[var(--muted)]">({section.seatCount})</span>
              </label>
            ))}
          </div>
          <p id={id('seats')} className="text-xs text-[var(--muted)]">{t('ticketTypes.seatsAvailable', { count: seats })}</p>
          {errors.sectionIds?.message && <p className="text-sm text-[var(--danger)]">{message(errors.sectionIds.message)}</p>}
        </fieldset>
      )}

      <label className="flex items-center gap-2 text-sm">
        <input type="checkbox" className="size-4 accent-[var(--color-gold-600)]" {...register('requiresApproval')} />
        {t('ticketTypes.requiresApproval')}
      </label>

      <div className="flex gap-3">
        <Button type="submit" disabled={isSubmitting}>{ticketType ? t('dashboard.save') : t('ticketTypes.add')}</Button>
        <Button type="button" variant="ghost" onClick={() => void onDone(false)}>{t('dashboard.cancel')}</Button>
      </div>
    </form>
  )
}
