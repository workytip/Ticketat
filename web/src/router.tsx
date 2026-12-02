import { createBrowserRouter, Navigate, type RouteObject } from 'react-router'
import { AppLayout } from '@/components/layout/AppLayout'
import { RequireAuth } from '@/features/dashboard/RequireAuth'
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
      {
        // Organizer dashboard: signed-in users only, one organization at a time
        path: 'dashboard',
        element: <RequireAuth />,
        children: [
          { index: true, lazy: async () => ({ Component: (await import('@/features/dashboard/DashboardHome')).DashboardHome }) },
          {
            path: ':organization',
            lazy: async () => ({ Component: (await import('@/features/dashboard/OrganizationLayout')).OrganizationLayout }),
            children: [
              { index: true, element: <Navigate to="events" replace /> },
              { path: 'events', lazy: async () => ({ Component: (await import('@/features/dashboard/events/OrganizerEventsPage')).OrganizerEventsPage }) },
              { path: 'events/new', lazy: async () => ({ Component: (await import('@/features/dashboard/events/NewEventPage')).NewEventPage }) },
              {
                path: 'events/:eventId',
                lazy: async () => ({ Component: (await import('@/features/dashboard/events/EventLayout')).EventLayout }),
                children: [
                  { index: true, lazy: async () => ({ Component: (await import('@/features/dashboard/events/EventSetupPage')).EventSetupPage }) },
                  { path: 'attendees', lazy: async () => ({ Component: (await import('@/features/dashboard/operations/AttendeesPage')).AttendeesPage }) },
                  { path: 'invitations', lazy: async () => ({ Component: (await import('@/features/dashboard/operations/InvitationsPage')).InvitationsPage }) },
                  { path: 'seating', lazy: async () => ({ Component: (await import('@/features/dashboard/operations/SeatingPage')).SeatingPage }) },
                  { path: 'payments', lazy: async () => ({ Component: (await import('@/features/dashboard/operations/PaymentsPage')).PaymentsPage }) },
                  { path: 'check-in', lazy: async () => ({ Component: (await import('@/features/check-in/CheckInDashboardPage')).CheckInDashboardPage }) },
                ],
              },
              { path: 'venues', lazy: async () => ({ Component: (await import('@/features/dashboard/venues/VenuesPage')).VenuesPage }) },
              { path: 'venues/new', lazy: async () => ({ Component: (await import('@/features/dashboard/venues/NewVenuePage')).NewVenuePage }) },
              { path: 'venues/:venueId', lazy: async () => ({ Component: (await import('@/features/dashboard/venues/VenuePage')).VenuePage }) },
            ],
          },
        ],
      },
      {
        // Platform admins only: the API answers 404 to everyone else (EnsurePlatformAdmin)
        path: 'admin',
        element: <RequireAuth />,
        children: [{
          lazy: async () => ({ Component: (await import('@/features/admin/AdminLayout')).AdminLayout }),
          children: [
            { index: true, lazy: async () => ({ Component: (await import('@/features/admin/AdminOverviewPage')).AdminOverviewPage }) },
            { path: 'organizations', lazy: async () => ({ Component: (await import('@/features/admin/AdminListPages')).AdminOrganizationsPage }) },
            { path: 'users', lazy: async () => ({ Component: (await import('@/features/admin/AdminListPages')).AdminUsersPage }) },
            { path: 'events', lazy: async () => ({ Component: (await import('@/features/admin/AdminListPages')).AdminEventsPage }) },
            { path: 'payments', lazy: async () => ({ Component: (await import('@/features/admin/AdminListPages')).AdminPaymentsPage }) },
          ],
        }],
      },
      { path: 'login', lazy: async () => ({ Component: (await import('@/features/auth/LoginPage')).LoginPage }) },
      { path: 'register', lazy: async () => ({ Component: (await import('@/features/auth/RegisterPage')).RegisterPage }) },
    ],
  },
  {
    path: 'scan/:organization/:eventId',
    element: <RequireAuth />,
    children: [{ index: true, lazy: async () => ({ Component: (await import('@/features/check-in/ScannerPage')).ScannerPage }) }],
  },
]

export const router = createBrowserRouter(routes)
