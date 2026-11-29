# Ticketat Web

The Ticketat frontend: React 19, TypeScript, Vite. Talks only to the [Ticketat API](../docs/README.md).

## Run

```bash
cp .env.example .env        # VITE_API_URL=http://localhost:8000/api/v1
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
  features/events/     Public event list
  i18n/                en.json, ar.json, language switching
  lib/api.ts           fetch wrapper: base URL, token, language, ApiError
  lib/form-errors.ts   API validation errors → form fields
  lib/format.ts        money (minor units) and dates (event timezone)
  test/                test setup, renderRoute() and mockApi() helpers
```

## Auth token

The Sanctum token is kept in `localStorage` so a reload keeps the user signed in. Any XSS could read it; React escapes output and the app never renders user HTML. Cookie-based Sanctum SPA authentication is the alternative when the web app and the API share a domain.
