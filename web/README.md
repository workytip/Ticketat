# Ticketat Web

The Ticketat frontend: React 19, TypeScript, Vite. Talks only to the [Ticketat API](../docs/README.md).

## Run

```bash
cp .env.example .env        # VITE_API_URL, VITE_REVERB_* (live updates)
npm install
npm run dev                 # http://localhost:5173
```

The API must allow the web origin (`FRONTEND_URL` / `CORS_ALLOWED_ORIGINS` in `api/.env`).

| Script | What it does |
|---|---|
| `npm run dev` | Dev server with hot reload |
| `npm test` | Vitest + Testing Library |
| `npm run lint` | oxlint |
| `npm run build` | Type check (`tsc -b`) and production build |

## Stack

| Concern | Choice |
|---|---|
| Routing | React Router (pages other than the landing page are lazy loaded) |
| Server data | TanStack Query (cache, loading and error states, retries) |
| Forms | react-hook-form + zod (rules mirror the API's), API 422 errors mapped onto fields |
| UI | Tailwind CSS v4 + shadcn/ui-style components (Radix primitives) in `src/components/ui` |
| Languages | i18next, English and Arabic, RTL from the first component |
| Live updates | Laravel Echo + pusher-js, talking to the API's Reverb server |
| Tests | Vitest, Testing Library, jsdom |

## Design

Formal navy + gold, serif headings (Playfair Display for Latin, Amiri for Arabic), IBM Plex Sans Arabic for text (covers both scripts). Tokens are in `src/index.css` (`@theme` and CSS variables), with a dark variant.

## Arabic and RTL

- Switching language sets `<html lang dir>`; layouts use logical utilities (`ms-*`, `pe-*`, `start-*`, `text-start`) so nothing needs a separate RTL style.
- Every request sends `Accept-Language`, so API messages (validation, errors) come back in the same language.
- `?lang=ar` in any link opens the app in Arabic (shareable links). The choice is remembered.
- Money and dates use `Intl` with `ar-EG` / `en-GB`. Event times are shown in the **event's** timezone, not the visitor's.

## Structure

```
src/
  components/ui/       Button, Input, Label, Card, Badge, Alert (shadcn/ui style)
  components/layout/   App shell (header, language switch, footer)
  features/auth/       Sign in, create account, auth context (Sanctum token)
  features/events/     Public event list, event page, registration form
  features/registration/  Registration page (status, countdown, pay, cancel), printable badges
  features/checkout/   Fake gateway checkout page (development), return pages for real providers
  features/seating/    Live seat map: choose seats for yourself and your guests
  features/invitations/  Invitation link page: accept with guests, or decline
  features/dashboard/  Organizer dashboard: organizations, venues, events, ticket types
  features/dashboard/operations/  Event tabs: attendees, invitations, protocol seating, payments
  features/check-in/   Door scanner (camera QR) and live check-in dashboard
  i18n/                en.json, ar.json, language switching
  lib/api.ts           fetch wrapper: base URL, token, language, ApiError
  lib/form-errors.ts   API validation errors → form fields
  lib/format.ts        money (minor units) and dates (event timezone)
  lib/echo.ts          WebSocket client (created on first use) and connection status
  lib/timezone.ts      wall time in the event's timezone ⇄ UTC
  lib/use-url-filters.ts  list filters and page kept in the URL
  test/                test setup, renderRoute() and mockApi() helpers
```

## Live seat map

`/registrations/{reference}/seats` shows the seats the attendee and their guests may use and updates **while other people choose**: the page listens on the API's public channel `events.{eventId}.seats` ([API docs](../docs/api/seating.md#live-updates)).

- Messages are written straight into the TanStack Query cache, so the map re-renders without refetching. After a lost connection comes back, the map is refetched (messages sent while offline are not replayed).
- Choices are a **draft** until "Save seats": one request for the whole group, so moving people around (even swapping two seats) succeeds or fails as a whole.
- If someone else takes a seat in your draft, it is dropped and you are told right away. If it happens in the instant between your click and the save, the API answers `409` and the map reloads.
- The map is always drawn left to right, also in Arabic: it is a picture of the hall, and mirroring it would put A1 on the wrong side of the room.
- Without `VITE_REVERB_APP_KEY` the page still works; it just does not update live. Echo and pusher-js are only downloaded with this page.

**Verified with two browsers** against the real API and Reverb: a seat saved in one browser showed as taken in the other within milliseconds, without a reload; a seat picked (not saved) in the second browser and then taken by the first was dropped with a message.

![Choosing seats](../docs/screenshots/seats-choose-en.png)

## Invitations

`/invitations/{token}` is the link in the invitation email. The invitee sees the event, accepts with up to the allowed number of guests (each guest gets their own registration and badge), or declines. After accepting they land on their registration page, which links to the seat map for seated events.

## Organizer dashboard

`/dashboard` (signed-in users; others are sent to sign in and brought back). An organizer creates an organization, its venues, and events:

1. **Venue:** sections with rows and seats per row, drawn while typing. The layout is fixed once created (tickets point at exact seats), so the preview matters.
2. **Event:** created as a draft. Who can attend (public or invitation only) and seating (open, attendees choose, or assigned) are chosen as cards with a one-line explanation each.
3. **Ticket types:** price typed in the currency (sent in minor units), capacity, approval, and for seated events the sections, with the number of seats they hold.
4. **Publish:** if something is missing the API lists every reason at once, and the page shows them all.

Details worth knowing:

- **Times are typed in the event's timezone**, not the browser's: a ceremony in Cairo is entered as Cairo time even by an organizer abroad, then sent in UTC (`lib/timezone.ts`, tested across daylight saving changes).
- After publishing, venue, access, seating and currency are shown read-only and never sent (the API would refuse them).
- Pages follow the user's role in the organization: staff can look, owners and managers can change. The API enforces the same rules; hiding buttons is only a convenience.
- A non-member opening an organization URL gets the same "does not exist" message as for a missing one (the API answers `404` in both cases).

![New event](../docs/screenshots/dashboard-event-new-en.png)

### Running a published event

A published event has tabs. They follow the role, like the API: staff see Attendees and Seating; owners and managers also Invitations and Payments.

| Tab | What it does |
|---|---|
| Attendees | Filters in the URL (status, ticket type, search). Approve, reject with a reason (emailed), refund in full. The tab shows how many wait for approval. |
| Invitations | Paste a list, one person per line (`email, name`, `Name <email>`, or two spreadsheet columns). Lines without an email are pointed out before sending; people already invited are skipped by the API with the reason. Resend (new link) and withdraw. |
| Seating | Protocol seating: pick a person, then a seat; the next person without a seat is picked automatically, so a list is seated click after click. Moves and swaps are saved in one request. Updates when attendees choose seats at the same time. |
| Check-in | Arrivals by ticket type and gate, latest arrivals, and the staff connected at the gates, live. |
| Payments | Collected, refunded and net, then each payment with its refunds and their state (a failed refund is marked for follow-up). |

**Verified against the real API** in a browser: approved two pending graduates, rejected one with a reason, refunded a paid guest (refund done, registration cancelled), sent 3 invitations from a pasted list (a repeated email skipped, an invalid line flagged), withdrew one, seated two people in a row, and the money summary showed EGP 150 collected, 150 refunded, 0 net.

![Protocol seating](../docs/screenshots/dashboard-seating-en.png)

## Check-in at the door

`/scan/{organization}/{event}` is a full screen page for a phone at the door (no site navigation). Any member of the organization can use it.

- **Camera:** the browser's own `BarcodeDetector` where it reads QR codes (Chrome on Android), otherwise **jsQR**, a small decoder downloaded only on devices that need it. About 6 frames a second, scaled to 640 px wide.
- **Result fills the screen** with a vibration, so staff do not have to read: green (in, with seat), amber (already in: when and at which gate, to tell a returning guest from a copied badge), red (refused, with the reason). The same badge held in front of the camera is read once.
- **By reference** when a badge cannot be read (damaged print, no camera, camera refused). The camera needs HTTPS or localhost; the page says so instead of failing silently.
- **Gate name** is remembered on the device and sent with every check-in.
- **Live dashboard** (Check-in tab): joins the private presence channel `check-ins.{eventId}` (authorized with the API token at `/api/broadcasting/auth`). Each check-in updates the numbers in place; without a live connection the page refreshes every 10 seconds.

**Verified with a camera:** Chromium's fake camera played a video of a real signed badge from the API. The scanner read it in about 200 ms (jsQR path), checked the guest in, and the dashboard in another browser updated live a few milliseconds later. The same badge read again showed "already checked in", a typed reference worked, and an unknown one was explained.

| Entered | Already in | Refused |
|---|---|---|
| ![Entered](../docs/screenshots/scanner-welcome.png) | ![Already in](../docs/screenshots/scanner-already.png) | ![Refused](../docs/screenshots/scanner-refused.png) |

## Payments

The registration page starts a checkout and follows `checkoutUrl`:

- **Fake gateway** (local and demo): the URL points at the API's `/fake-gateway/{reference}`; the app shows its own test checkout page (`/checkout/fake/...`) that pays or declines through the API.
- **Stripe / Paymob:** the browser goes to the provider's page. Their redirect (`/payments/success`) is not proof of payment: the registration page checks the status for about 30 seconds until the webhook has confirmed it.

## Auth token

The Sanctum token is kept in `localStorage` so a reload keeps the user signed in. Any XSS could read it; React escapes output and the app never renders user HTML. Cookie-based Sanctum SPA authentication is the alternative when the web app and the API share a domain.
