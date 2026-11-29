import { zodResolver } from '@hookform/resolvers/zod'
import { useQueryClient } from '@tanstack/react-query'
import { Plus, Trash2 } from 'lucide-react'
import { useState } from 'react'
import { type Path, useFieldArray, useForm, useWatch } from 'react-hook-form'
import { useTranslation } from 'react-i18next'
import { useNavigate } from 'react-router'
import { z } from 'zod'
import { FormField } from '@/components/form-field'
import { Alert } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Card, CardBody } from '@/components/ui/card'
import { Input } from '@/components/ui/input'
import { api } from '@/lib/api'
import { applyApiErrors } from '@/lib/form-errors'
import { useOrganization } from '../organization-context'
import { dashboardKeys } from '../queries'
import type { Venue } from '../types'
import { SectionPreview } from './SectionPreview'

/** Rules mirror the API (docs/api/venues.md#create-a-venue). */
const schema = z.object({
  name: z.string().trim().min(1, 'errors.required').max(255),
  address: z.string().max(255).optional(),
  city: z.string().trim().min(1, 'errors.required').max(100),
  sections: z.array(z.object({
    name: z.string().trim().min(1, 'errors.required').max(100),
    rows: z.coerce.number<string>().int().min(1, 'venues.rowsRange').max(26, 'venues.rowsRange'),
    seatsPerRow: z.coerce.number<string>().int().min(1, 'venues.seatsRange').max(100, 'venues.seatsRange'),
  })).min(1).max(20),
})

type VenueInput = z.input<typeof schema>
type VenueValues = z.output<typeof schema>

/**
 * Create a venue and its seat layout. The layout cannot change later (tickets point at
 * exact seats), so the page draws it as it is typed.
 */
export function NewVenuePage() {
  const { t } = useTranslation()
  const organization = useOrganization()
  const navigate = useNavigate()
  const queryClient = useQueryClient()
  const [formError, setFormError] = useState<string | null>(null)
  const { register, control, handleSubmit, setError, formState: { errors, isSubmitting } } = useForm<VenueInput, unknown, VenueValues>({
    resolver: zodResolver(schema),
    defaultValues: { name: '', address: '', city: '', sections: [{ name: '', rows: '5', seatsPerRow: '10' }] },
  })
  const sections = useFieldArray({ control, name: 'sections' })
  const typed = useWatch({ control, name: 'sections' })
  const total = typed.reduce((sum, s) => sum + (Number(s.rows) || 0) * (Number(s.seatsPerRow) || 0), 0)

  const onSubmit = handleSubmit(async (values) => {
    setFormError(null)
    try {
      const { data } = await api<{ data: Venue }>(`/organizations/${organization.slug}/venues`, { method: 'POST', body: values })
      queryClient.setQueryData(dashboardKeys.venue(organization.slug, data.id), data)
      await queryClient.invalidateQueries({ queryKey: dashboardKeys.venues(organization.slug), exact: true })
      navigate(`../${data.id}`, { relative: 'path' })
    } catch (error) {
      const fields: Path<VenueInput>[] = ['name', 'address', 'city', ...values.sections.flatMap((_, i) => [`sections.${i}.name`, `sections.${i}.rows`, `sections.${i}.seatsPerRow`] as const)]
      setFormError(applyApiErrors(error, setError, fields))
    }
  })

  const message = (key?: string) => (key ? t(key) : undefined)

  return (
    <form onSubmit={onSubmit} noValidate className="space-y-6">
      <h1 className="font-serif text-3xl">{t('venues.new')}</h1>
      {formError && <Alert>{t(formError, formError)}</Alert>}

      <Card>
        <CardBody className="grid gap-4 p-6 sm:grid-cols-2">
          <div className="sm:col-span-2">
            <FormField id="name" label={t('venues.name')} error={message(errors.name?.message)}>
              <Input id="name" aria-invalid={!!errors.name} {...register('name')} />
            </FormField>
          </div>
          <FormField id="address" label={t('venues.address')} error={message(errors.address?.message)}>
            <Input id="address" {...register('address')} />
          </FormField>
          <FormField id="city" label={t('venues.city')} error={message(errors.city?.message)}>
            <Input id="city" aria-invalid={!!errors.city} {...register('city')} />
          </FormField>
        </CardBody>
      </Card>

      <Card>
        <CardBody className="space-y-5 p-6">
          <div>
            <h2 className="font-serif text-xl">{t('venues.sections')}</h2>
            <p className="text-sm text-[var(--muted)]">{t('venues.sectionsHelp')}</p>
          </div>

          {sections.fields.map((field, index) => (
            <fieldset key={field.id} className="grid gap-4 rounded-lg border border-[var(--border)] p-4 lg:grid-cols-[1fr_1fr]">
              <legend className="sr-only">{t('venues.sectionNumber', { number: index + 1 })}</legend>
              <div className="grid grid-cols-[1fr_5rem_6rem_auto] items-start gap-3">
                <FormField id={`sections.${index}.name`} label={t('venues.sectionName')} error={message(errors.sections?.[index]?.name?.message)}>
                  <Input id={`sections.${index}.name`} placeholder={t('venues.sectionPlaceholder')} aria-invalid={!!errors.sections?.[index]?.name} {...register(`sections.${index}.name`)} />
                </FormField>
                <FormField id={`sections.${index}.rows`} label={t('venues.rows')} error={message(errors.sections?.[index]?.rows?.message)}>
                  <Input id={`sections.${index}.rows`} type="number" min={1} max={26} aria-invalid={!!errors.sections?.[index]?.rows} {...register(`sections.${index}.rows`)} />
                </FormField>
                <FormField id={`sections.${index}.seatsPerRow`} label={t('venues.seatsPerRow')} error={message(errors.sections?.[index]?.seatsPerRow?.message)}>
                  <Input id={`sections.${index}.seatsPerRow`} type="number" min={1} max={100} aria-invalid={!!errors.sections?.[index]?.seatsPerRow} {...register(`sections.${index}.seatsPerRow`)} />
                </FormField>
                <Button type="button" variant="ghost" size="sm" className="mt-7" disabled={sections.fields.length === 1} onClick={() => sections.remove(index)} aria-label={t('venues.removeSection', { number: index + 1 })}>
                  <Trash2 className="size-4" aria-hidden />
                </Button>
              </div>
              <SectionPreview name={typed[index]?.name ?? ''} rows={Number(typed[index]?.rows) || 0} seatsPerRow={Number(typed[index]?.seatsPerRow) || 0} />
            </fieldset>
          ))}

          <div className="flex flex-wrap items-center justify-between gap-3">
            {sections.fields.length < 20 && (
              <Button type="button" variant="outline" onClick={() => sections.append({ name: '', rows: '5', seatsPerRow: '10' })}>
                <Plus className="size-4" aria-hidden />{t('venues.addSection')}
              </Button>
            )}
            <p className="text-sm font-medium" aria-live="polite">{t('venues.seatCount', { count: total })}</p>
          </div>
          <p className="rounded-lg border border-gold-400 bg-gold-100/40 px-4 py-3 text-sm dark:bg-gold-500/10">{t('venues.layoutFixed')}</p>
        </CardBody>
      </Card>

      <Button type="submit" variant="gold" size="lg" disabled={isSubmitting}>{t('venues.create')}</Button>
    </form>
  )
}
