import { Languages, LogOut, Ticket } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Link, NavLink, Outlet } from 'react-router'
import { DemoBanner } from '@/components/demo-banner'
import { Button } from '@/components/ui/button'
import { useAuth } from '@/features/auth/auth-context'
import { changeLanguage, currentLanguage } from '@/i18n'

export function AppLayout() {
  const { t } = useTranslation()
  const { user, logout } = useAuth()

  return (
    <div className="flex min-h-dvh flex-col">
      <a href="#main" className="sr-only focus:not-sr-only focus:absolute focus:start-4 focus:top-4 focus:z-50 focus:rounded focus:bg-white focus:px-3 focus:py-2 focus:text-navy-900">
        Skip to content
      </a>
      <DemoBanner />
      <header className="bg-navy-900 text-white print:hidden">
        <div className="mx-auto flex h-16 max-w-6xl items-center gap-3 px-4 sm:gap-6">
          <Link to="/" className="flex items-center gap-2 font-serif text-2xl" aria-label={t('app.name')}>
            <Ticket className="size-6 text-gold-400" aria-hidden />
            {/* Phones show the icon only, so the navigation fits */}
            <span className="hidden sm:inline">{t('app.name')}</span>
          </Link>
          <nav className="flex-1">
            <ul className="flex gap-4 sm:gap-6">
              <li><NavLink to="/events" className={({ isActive }) => (isActive ? 'text-gold-400' : 'text-navy-100 hover:text-white')}>{t('nav.events')}</NavLink></li>
              {user && <li><NavLink to="/dashboard" className={({ isActive }) => (isActive ? 'text-gold-400' : 'text-navy-100 hover:text-white')}>{t('nav.dashboard')}</NavLink></li>}
              {user?.isAdmin && <li><NavLink to="/admin" className={({ isActive }) => (isActive ? 'text-gold-400' : 'text-navy-100 hover:text-white')}>{t('nav.admin')}</NavLink></li>}
            </ul>
          </nav>
          <Button
            variant="ghost"
            size="sm"
            className="text-navy-100 hover:bg-navy-800 hover:text-white"
            aria-label={t('nav.language')}
            onClick={() => void changeLanguage(currentLanguage() === 'ar' ? 'en' : 'ar')}
          >
            <Languages className="size-4" aria-hidden />
            <span className="hidden sm:inline">{t('nav.language')}</span>
          </Button>
          {user ? (
            <div className="flex items-center gap-3 text-sm">
              <span className="hidden text-navy-100 sm:inline">{t('auth.welcome', { name: user.name })}</span>
              <Button variant="gold" size="sm" aria-label={t('nav.logout')} onClick={() => void logout()}>
                <LogOut className="size-4 sm:hidden" aria-hidden />
                <span className="hidden sm:inline">{t('nav.logout')}</span>
              </Button>
            </div>
          ) : (
            <Button asChild variant="gold" size="sm"><Link to="/login">{t('nav.login')}</Link></Button>
          )}
        </div>
      </header>
      <main id="main" className="mx-auto w-full max-w-6xl flex-1 px-4 py-10">
        <Outlet />
      </main>
      <footer className="border-t print:hidden border-[var(--border)] py-6 text-center text-sm text-[var(--muted)]">
        {t('app.name')} · {t('app.tagline')}
      </footer>
    </div>
  )
}
