import { createBrowserRouter, Navigate, type RouteObject } from 'react-router'
import { AppLayout } from '@/components/layout/AppLayout'
import { EventsPage } from '@/features/events/EventsPage'

/**
 * The event list (landing page) is in the main bundle; other pages are loaded on demand,
 * so the first visit downloads less JavaScript.
 */
export const routes: RouteObject[] = [
  {
    element: <AppLayout />,
    children: [
      { index: true, element: <Navigate to="/events" replace /> },
      { path: 'events', element: <EventsPage /> },
      { path: 'login', lazy: async () => ({ Component: (await import('@/features/auth/LoginPage')).LoginPage }) },
      { path: 'register', lazy: async () => ({ Component: (await import('@/features/auth/RegisterPage')).RegisterPage }) },
    ],
  },
]

export const router = createBrowserRouter(routes)
