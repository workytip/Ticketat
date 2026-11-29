# 0005. Sanctum for people, Passport for devices

- **Status:** Accepted
- **Date:** 2026-11-29

## Context

People (attendees, organizer members) use Ticketat's own apps and sign in with email/password or Google. Scanner devices at the gates are not people: they should not hold anyone's password, must be limited to checking badges, and must be revocable on their own. Partner apps may later need delegated access with user consent.

## Options considered

1. **Sanctum for everything:** a "device user" per scanner with a personal access token and abilities. Simple, but devices become fake users (roles, emails, passwords to manage) and there is no standard way for third parties to obtain tokens.
2. **Passport for everything:** standard OAuth2 for our own SPA too. Heavier for first-party apps (PKCE flows, refresh tokens) with no benefit for them.
3. **Sanctum for people, Passport for third-party clients.**

## Decision

Option 3.

- Sanctum personal access tokens for our apps (`auth:sanctum`).
- Passport OAuth2 **client credentials** for scanner devices: each device is a client owned by an organization, with the single scope `badges:scan`, tokens valid 12 hours.
- Only Passport's token endpoint is exposed (`Passport::ignoreRoutes()` + `POST /api/oauth/token`). Authorization-code and device-code routes stay off until a feature needs them (partner apps).
- `AuthenticateScannerDevice` validates the bearer token with the OAuth server on every request and re-reads the client (revoked? owned by an organization?).

## Findings while implementing

- Passport's `EnsureClientIsResourceOwner` middleware **skips OAuth validation when a user is already authenticated** on the request and uses that user's token instead. In this app a Sanctum token on a device route then caused a `500`, and an authenticated session could stand in for a device. Our middleware never takes that shortcut; tests cover both cases.
- Passport memoizes client lookups with `once()` for the life of the process. In a long-running worker (Octane) a revoked client could keep getting tokens until the process restarts. Revoking flushes the memo, and device routes re-read the client from the database anyway.

## Consequences

- Two token systems to understand, but each route group accepts exactly one, and tests check that they do not mix.
- Devices hold only an OAuth client secret that can do one thing. Revoking a device invalidates its tokens immediately.
- Partner apps (authorization code + PKCE with a consent screen) can be added later on the same Passport setup.
- Passport needs its own signing keys per environment (`php artisan passport:keys` or `PASSPORT_*_KEY` env vars).
