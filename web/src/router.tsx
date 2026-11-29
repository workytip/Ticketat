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
      { path: 'events/:slug', lazy: async () => ({ Component: (await import('@/features/events/EventPage')).EventPage }) },
      { path: 'registrations/:reference', lazy: async () => ({ Component: (await import('@/features/registration/RegistrationPage')).RegistrationPage }) },
      { path: 'registrations/:reference/badges', lazy: async () => ({ Component: (await import('@/features/registration/BadgesPage')).BadgesPage }) },
      { path: 'registrations/:reference/seats', lazy: async () => ({ Component: (await import('@/features/seating/SeatsPage')).SeatsPage }) },
      { path: 'invitations/:token', lazy: async () => ({ Component: (await import('@/features/invitations/InvitationPage')).InvitationPage }) },
      { path: 'checkout/fake/:reference', lazy: async () => ({ Component: (await import('@/features/checkout/FakeCheckoutPage')).FakeCheckoutPage }) },
      {
        path: 'payments/success',
        lazy: async () => {
          const { PaymentReturnPage } = await import('@/features/checkout/PaymentReturnPage')
          return { Component: () => <PaymentReturnPage outcome="success" /> }
        },
      },
      {
        path: 'payments/cancelled',
        lazy: async () => {
          const { PaymentReturnPage } = await import('@/features/checkout/PaymentReturnPage')
          return { Component: () => <PaymentReturnPage outcome="cancelled" /> }
        },
      },
      { path: 'login', lazy: async () => ({ Component: (await import('@/features/auth/LoginPage')).LoginPage }) },
      { path: 'register', lazy: async () => ({ Component: (await import('@/features/auth/RegisterPage')).RegisterPage }) },
    ],
  },
]

export const router = createBrowserRouter(routes)
