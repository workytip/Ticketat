import { zodResolver } from '@hookform/resolvers/zod'
import { useState } from 'react'
import { useForm } from 'react-hook-form'
import { useTranslation } from 'react-i18next'
import { Link, useNavigate } from 'react-router'
import { z } from 'zod'
import { FormField } from '@/components/form-field'
import { Alert } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Card, CardBody } from '@/components/ui/card'
import { Input } from '@/components/ui/input'
import { applyApiErrors } from '@/lib/form-errors'
import { useAuth } from './auth-context'

/** Mirrors the API rules (RegisterRequest) so most mistakes are caught before sending. */
const schema = z
  .object({
    name: z.string().trim().min(1, 'errors.required').max(255),
    email: z.email('errors.email'),
    password: z.string().min(8, 'errors.passwordMin'),
    passwordConfirmation: z.string(),
  })
  .refine((values) => values.password === values.passwordConfirmation, { path: ['passwordConfirmation'], message: 'errors.passwordMatch' })

type RegisterForm = z.infer<typeof schema>
const fields = ['name', 'email', 'password', 'passwordConfirmation'] as const

export function RegisterPage() {
  const { t } = useTranslation()
  const { register: createAccount } = useAuth()
  const navigate = useNavigate()
  const [formError, setFormError] = useState<string | null>(null)
  const { register, handleSubmit, setError, formState: { errors, isSubmitting } } = useForm<RegisterForm>({ resolver: zodResolver(schema) })

  const onSubmit = handleSubmit(async (values) => {
    setFormError(null)
    try {
      await createAccount(values)
      navigate('/', { replace: true })
    } catch (error) {
      setFormError(applyApiErrors(error, setError, fields))
    }
  })

  const autoComplete: Record<(typeof fields)[number], string> = { name: 'name', email: 'email', password: 'new-password', passwordConfirmation: 'new-password' }

  return (
    <div className="mx-auto max-w-md">
      <Card>
        <CardBody className="space-y-5 p-8">
          <h1 className="font-serif text-3xl text-navy-900 dark:text-white">{t('auth.registerTitle')}</h1>
          {formError && <Alert>{t(formError, formError)}</Alert>}
          <form onSubmit={onSubmit} noValidate className="space-y-4">
            {fields.map((field) => (
              <FormField key={field} id={field} label={t(`auth.${field}`)} error={errors[field]?.message && t(errors[field].message)}>
                <Input
                  id={field}
                  type={field === 'email' ? 'email' : field.startsWith('password') ? 'password' : 'text'}
                  autoComplete={autoComplete[field]}
                  aria-invalid={!!errors[field]}
                  aria-describedby={errors[field] ? `${field}-error` : undefined}
                  {...register(field)}
                />
              </FormField>
            ))}
            <Button type="submit" className="w-full" disabled={isSubmitting}>{t('auth.submitRegister')}</Button>
          </form>
          <p className="text-sm text-[var(--muted)]">
            {t('auth.haveAccount')} <Link to="/login" className="font-medium text-gold-600 hover:underline">{t('nav.login')}</Link>
          </p>
        </CardBody>
      </Card>
    </div>
  )
}
