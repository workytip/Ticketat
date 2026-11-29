import { zodResolver } from '@hookform/resolvers/zod'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { MapPin, Trash2 } from 'lucide-react'
import { useState } from 'react'
import { useForm } from 'react-hook-form'
import { useTranslation } from 'react-i18next'
import { useNavigate, useParams } from 'react-router'
import { z } from 'zod'
import { FormField } from '@/components/form-field'
import { Alert } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Card, CardBody } from '@/components/ui/card'
import { Input } from '@/components/ui/input'
import { api, ApiError } from '@/lib/api'
import { applyApiErrors } from '@/lib/form-errors'
import { useOrganization } from '../organization-context'
import { dashboardKeys, fetchVenue } from '../queries'
import { canManage, type Venue } from '../types'
import { SectionPreview } from './SectionPreview'

const schema = z.object({
  name: z.string().trim().min(1, 'errors.required').max(255),
  address: z.string().max(255),
  city: z.string().trim().min(1, 'errors.required').max(100),
})

/** One venue: its fixed seat layout, editable name and address, and deleting it (refused while events use it). */
export function VenuePage() {
  const { venueId = '' } = useParams()
  const { t } = useTranslation()
  const organization = useOrganization()
  const venue = useQuery({ queryKey: dashboardKeys.venue(organization.slug, venueId), queryFn: ({ signal }) => fetchVenue(organization.slug, venueId, signal) })

  if (venue.isPending) return <div className="h-64 animate-pulse rounded-[var(--radius-card)] bg-[var(--border)]" aria-busy="true" />
  if (venue.isError) return <Alert>{venue.error instanceof ApiError && venue.error.status === 404 ? t('venues.notFound') : t('errors.generic')}</Alert>

  const v = venue.data

  return (
    <div className="space-y-6">
      <header className="space-y-1">
        <h1 className="font-serif text-3xl">{v.name}</h1>
        <p className="flex items-center gap-1.5 text-[var(--muted)]"><MapPin className="size-4" aria-hidden />{[v.address, v.city].filter(Boolean).join(', ')} · {t('venues.seatCount', { count: v.seatCount })}</p>
      </header>

      <Card>
        <CardBody className="space-y-5 p-6">
          <h2 className="font-serif text-xl">{t('venues.sections')}</h2>
          <div className="grid gap-6 md:grid-cols-2">
            {v.sections?.map((section) => <SectionPreview key={section.id} name={section.name} rows={section.rows.length} seatsPerRow={section.seatsPerRow} />)}
          </div>
        </CardBody>
      </Card>

      {canManage(organization) && <EditVenue venue={v} />}
    </div>
  )
}

function EditVenue({ venue }: { venue: Venue }) {
  const { t } = useTranslation()
  const organization = useOrganization()
  const navigate = useNavigate()
  const queryClient = useQueryClient()
  const [notice, setNotice] = useState<{ tone: 'success' | 'danger'; text: string } | null>(null)
  const [confirmingDelete, setConfirmingDelete] = useState(false)
  const { register, handleSubmit, setError, formState: { errors, isSubmitting, isDirty }, reset } = useForm<z.infer<typeof schema>>({
    resolver: zodResolver(schema),
    defaultValues: { name: venue.name, address: venue.address ?? '', city: venue.city },
  })

  const onSubmit = handleSubmit(async (values) => {
    setNotice(null)
    try {
      const { data } = await api<{ data: Venue }>(`/organizations/${organization.slug}/venues/${venue.id}`, { method: 'PATCH', body: { ...values, address: values.address || null } })
      queryClient.setQueryData(dashboardKeys.venue(organization.slug, venue.id), data)
      void queryClient.invalidateQueries({ queryKey: dashboardKeys.venues(organization.slug), exact: true })
      reset({ name: data.name, address: data.address ?? '', city: data.city })
      setNotice({ tone: 'success', text: t('dashboard.saved') })
    } catch (error) {
      const message = applyApiErrors(error, setError, ['name', 'address', 'city'])
      if (message) setNotice({ tone: 'danger', text: t(message, message) })
    }
  })

  const remove = useMutation({
    mutationFn: () => api<{ message: string }>(`/organizations/${organization.slug}/venues/${venue.id}`, { method: 'DELETE' }),
    onSuccess: () => {
      queryClient.removeQueries({ queryKey: dashboardKeys.venue(organization.slug, venue.id) })
      void queryClient.invalidateQueries({ queryKey: dashboardKeys.venues(organization.slug), exact: true })
      navigate('..', { relative: 'path' })
    },
    // 422 "The venue has events and cannot be deleted."
    onError: (error) => {
      setConfirmingDelete(false)
      setNotice({ tone: 'danger', text: error instanceof ApiError && !error.isNetworkError ? error.message : t('errors.network') })
    },
  })

  return (
    <Card>
      <CardBody className="space-y-5 p-6">
        <h2 className="font-serif text-xl">{t('venues.details')}</h2>
        {notice && <Alert tone={notice.tone}>{notice.text}</Alert>}
        <form onSubmit={onSubmit} noValidate className="grid gap-4 sm:grid-cols-2">
          <div className="sm:col-span-2">
            <FormField id="name" label={t('venues.name')} error={errors.name?.message && t(errors.name.message)}>
              <Input id="name" aria-invalid={!!errors.name} {...register('name')} />
            </FormField>
          </div>
          <FormField id="address" label={t('venues.address')} error={errors.address?.message && t(errors.address.message)}>
            <Input id="address" {...register('address')} />
          </FormField>
          <FormField id="city" label={t('venues.city')} error={errors.city?.message && t(errors.city.message)}>
            <Input id="city" aria-invalid={!!errors.city} {...register('city')} />
          </FormField>
          <div className="flex flex-wrap gap-3 sm:col-span-2">
            <Button type="submit" disabled={isSubmitting || !isDirty}>{t('dashboard.save')}</Button>
            {!confirmingDelete && (
              <Button type="button" variant="ghost" className="ms-auto text-[var(--danger)]" onClick={() => setConfirmingDelete(true)}>
                <Trash2 className="size-4" aria-hidden />{t('venues.delete')}
              </Button>
            )}
          </div>
        </form>
        {confirmingDelete && (
          <div role="alertdialog" aria-labelledby="delete-venue" className="space-y-3 rounded-lg border border-[var(--danger)]/30 p-4">
            <p id="delete-venue">{t('venues.confirmDelete', { name: venue.name })}</p>
            <div className="flex gap-3">
              <Button className="bg-[var(--danger)]" disabled={remove.isPending} onClick={() => remove.mutate()}>{t('venues.delete')}</Button>
              <Button variant="ghost" onClick={() => setConfirmingDelete(false)}>{t('dashboard.keep')}</Button>
            </div>
          </div>
        )}
      </CardBody>
    </Card>
  )
}
