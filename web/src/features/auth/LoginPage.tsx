import { zodResolver } from '@hookform/resolvers/zod'
import { useState } from 'react'
import { useForm } from 'react-hook-form'
import { useTranslation } from 'react-i18next'
import { Link, useLocation, useNavigate } from 'react-router'
import { z } from 'zod'
import { FormField } from '@/components/form-field'
import { Alert } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Card, CardBody } from '@/components/ui/card'
import { Input } from '@/components/ui/input'
import { applyApiErrors } from '@/lib/form-errors'
import { useAuth } from './auth-context'

const schema = z.object({
  email: z.email('errors.email'),
  password: z.string().min(1, 'errors.required'),
})

type LoginForm = z.infer<typeof schema>

export function LoginPage() {
  const { t } = useTranslation()
  const { login } = useAuth()
  const navigate = useNavigate()
  const location = useLocation()
  const [formError, setFormError] = useState<string | null>(null)
  const { register, handleSubmit, setError, formState: { errors, isSubmitting } } = useForm<LoginForm>({ resolver: zodResolver(schema) })

  const onSubmit = handleSubmit(async (values) => {
    setFormError(null)
    try {
      await login(values)
      navigate((location.state as { from?: string } | null)?.from ?? '/', { replace: true })
    } catch (error) {
      setFormError(applyApiErrors(error, setError, ['email', 'password']))
    }
  })

  return (
    <div className="mx-auto max-w-md">
      <Card>
        <CardBody className="space-y-5 p-8">
          <h1 className="font-serif text-3xl text-navy-900 dark:text-white">{t('auth.loginTitle')}</h1>
          {formError && <Alert>{t(formError, formError)}</Alert>}
          <form onSubmit={onSubmit} noValidate className="space-y-4">
            <FormField id="email" label={t('auth.email')} error={errors.email?.message && t(errors.email.message)}>
              <Input id="email" type="email" autoComplete="email" aria-invalid={!!errors.email} aria-describedby={errors.email ? 'email-error' : undefined} {...register('email')} />
            </FormField>
            <FormField id="password" label={t('auth.password')} error={errors.password?.message && t(errors.password.message)}>
              <Input id="password" type="password" autoComplete="current-password" aria-invalid={!!errors.password} aria-describedby={errors.password ? 'password-error' : undefined} {...register('password')} />
            </FormField>
            <Button type="submit" className="w-full" disabled={isSubmitting}>{t('auth.submitLogin')}</Button>
          </form>
          <p className="text-sm text-[var(--muted)]">
            {t('auth.noAccount')} <Link to="/register" className="font-medium text-gold-600 hover:underline">{t('nav.register')}</Link>
          </p>
        </CardBody>
      </Card>
    </div>
  )
}
