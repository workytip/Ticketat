import { zodResolver } from '@hookform/resolvers/zod'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { Building2, ChevronRight } from 'lucide-react'
import { useState } from 'react'
import { useForm } from 'react-hook-form'
import { useTranslation } from 'react-i18next'
import { Link, useNavigate } from 'react-router'
import { z } from 'zod'
import { FormField } from '@/components/form-field'
import { Alert } from '@/components/ui/alert'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardBody } from '@/components/ui/card'
import { Input } from '@/components/ui/input'
import { api } from '@/lib/api'
import { applyApiErrors } from '@/lib/form-errors'
import { dashboardKeys } from './queries'
import type { Organization } from './types'

const schema = z.object({ name: z.string().trim().min(1, 'errors.required').max(255) })

/** /dashboard: the organizations the user belongs to, and creating a new one (the creator becomes owner). */
export function DashboardHome() {
  const { t } = useTranslation()
  const navigate = useNavigate()
  const queryClient = useQueryClient()
  const [formError, setFormError] = useState<string | null>(null)
  const organizations = useQuery({
    queryKey: dashboardKeys.organizations,
    queryFn: async ({ signal }) => (await api<{ data: Organization[] }>('/organizations', { signal })).data,
  })
  const { register, handleSubmit, setError, formState: { errors, isSubmitting } } = useForm<z.infer<typeof schema>>({ resolver: zodResolver(schema) })

  const onSubmit = handleSubmit(async (values) => {
    setFormError(null)
    try {
      const { data } = await api<{ data: Organization }>('/organizations', { method: 'POST', body: values })
      queryClient.setQueryData(dashboardKeys.organization(data.slug), data)
      await queryClient.invalidateQueries({ queryKey: dashboardKeys.organizations, exact: true })
      navigate(`/dashboard/${data.slug}`)
    } catch (error) {
      setFormError(applyApiErrors(error, setError, ['name']))
    }
  })

  return (
    <div className="mx-auto max-w-3xl space-y-8">
      <header className="space-y-2">
        <h1 className="font-serif text-4xl">{t('dashboard.title')}</h1>
        <p className="text-[var(--muted)]">{t('dashboard.subtitle')}</p>
      </header>

      {organizations.isPending ? (
        <div className="h-32 animate-pulse rounded-[var(--radius-card)] bg-[var(--border)]" aria-busy="true" />
      ) : organizations.isError ? (
        <Alert>{t('errors.generic')}</Alert>
      ) : organizations.data.length > 0 && (
        <ul className="space-y-3">
          {organizations.data.map((organization) => (
            <li key={organization.id}>
              <Link to={`/dashboard/${organization.slug}`} className="group flex items-center gap-4 rounded-[var(--radius-card)] border border-[var(--border)] bg-[var(--surface)] p-5 hover:border-gold-500">
                <Building2 className="size-6 text-gold-600" aria-hidden />
                <span className="flex-1 font-medium">{organization.name}</span>
                <Badge tone={organization.role === 'owner' ? 'gold' : 'neutral'}>{t(`dashboard.roles.${organization.role}`)}</Badge>
                <ChevronRight className="size-5 text-[var(--muted)] group-hover:text-gold-600 rtl:rotate-180" aria-hidden />
              </Link>
            </li>
          ))}
        </ul>
      )}

      <Card>
        <CardBody className="space-y-4 p-6">
          <div>
            <h2 className="font-serif text-2xl">{organizations.data?.length === 0 ? t('dashboard.firstOrganization') : t('dashboard.newOrganization')}</h2>
            <p className="text-sm text-[var(--muted)]">{t('dashboard.newOrganizationHelp')}</p>
          </div>
          {formError && <Alert>{t(formError, formError)}</Alert>}
          <form onSubmit={onSubmit} noValidate className="flex flex-col gap-3 sm:flex-row sm:items-end">
            <div className="flex-1">
              <FormField id="name" label={t('dashboard.organizationName')} error={errors.name?.message && t(errors.name.message)}>
                <Input id="name" placeholder={t('dashboard.organizationPlaceholder')} aria-invalid={!!errors.name} aria-describedby={errors.name ? 'name-error' : undefined} {...register('name')} />
              </FormField>
            </div>
            <Button type="submit" variant="gold" disabled={isSubmitting}>{t('dashboard.create')}</Button>
          </form>
        </CardBody>
      </Card>
    </div>
  )
}
