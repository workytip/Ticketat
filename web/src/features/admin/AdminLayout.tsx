import { useTranslation } from 'react-i18next'
import { NavLink, Outlet } from 'react-router'
import { Alert } from '@/components/ui/alert'
import { useAuth } from '@/features/auth/auth-context'
import { cn } from '@/lib/utils'

/**
 * The platform admin area: tabs over every organization's data, read-only.
 *
 * The check here only decides what to show. The real protection is on the API: every
 * /admin endpoint answers 404 to anyone who is not a platform admin, so hiding the page is
 * a convenience, not the security.
 */
export function AdminLayout() {
  const { t } = useTranslation()
  const { user } = useAuth()

  if (!user?.isAdmin) return <Alert>{t('admin.notFound')}</Alert>

  const tab = ({ isActive }: { isActive: boolean }) =>
    cn('-mb-px whitespace-nowrap border-b-2 px-3 py-2 text-sm', isActive ? 'border-gold-500 font-medium' : 'border-transparent text-[var(--muted)] hover:text-[var(--foreground)]')
  const tabs = [
    { to: '.', label: t('admin.tabs.overview'), end: true },
    { to: 'organizations', label: t('admin.tabs.organizations') },
    { to: 'users', label: t('admin.tabs.users') },
    { to: 'events', label: t('admin.tabs.events') },
    { to: 'payments', label: t('admin.tabs.payments') },
  ]

  return (
    <div className="space-y-6">
      <header className="space-y-1">
        <h1 className="font-serif text-3xl">{t('admin.title')}</h1>
        <p className="text-sm text-[var(--muted)]">{t('admin.subtitle')}</p>
      </header>
      <nav className="overflow-x-auto border-b border-[var(--border)]" aria-label={t('admin.title')}>
        <ul className="flex">{tabs.map((item) => <li key={item.to}><NavLink to={item.to} end={item.end} className={tab}>{item.label}</NavLink></li>)}</ul>
      </nav>
      <Outlet />
    </div>
  )
}
