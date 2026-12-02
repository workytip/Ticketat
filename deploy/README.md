# Deploying Ticketat

One Ubuntu 24.04 server runs everything, without Docker: Nginx in front, PHP-FPM for the API,
Supervisor for the long-running processes, MySQL, PostgreSQL and Redis on `127.0.0.1` only.
The whole setup is in two scripts, so a new server is ready in minutes.

```
                     ┌──────────────── Nginx (80 → 443, Let's Encrypt) ────────────────┐
browser ──https──▶   │ ticketat.…  → web/dist (static)                                  │
                     │ api.ticketat.…  → PHP-FPM pool "ticketat" → Laravel              │
                     │ ws.ticketat.…   → Reverb 127.0.0.1:8080 (WebSocket)              │
                     │ checkin.ticketat.… → Go check-in service 127.0.0.1:8090          │
                     └──────────────────────────────────────────────────────────────────┘
Supervisor: queue · reverb · scheduler · outbox:relay · integration:consume · checkin
Data:       MySQL (API) · PostgreSQL (check-in service) · Redis (cache, queue, events)
```

## Files

| File | What |
|---|---|
| [`config.sh`](config.sh) | Domains, folders, ports, Go version. The only file to edit |
| [`provision.sh`](provision.sh) | Prepares the server once: packages, user, databases, secrets, Nginx, PHP-FPM, Supervisor, HTTPS |
| [`deploy.sh`](deploy.sh) | Deploys `main`: code, dependencies, migrations, web and Go builds, restarts, checks |
| [`templates/`](templates/) | Nginx sites, the PHP-FPM pool, the Supervisor programs (`${VARS}` filled from `config.sh`) |

## Before the first deploy

1. **DNS:** four A records to the server's IP, **DNS only** (not proxied): `ticketat`, `api.ticketat`, `ws.ticketat`, `checkin.ticketat`. Two-level subdomains are not covered by Cloudflare's free certificate, so HTTPS comes from Let's Encrypt on the server.
2. **Firewall:** ports 22, 80 and 443 open (Lightsail → Networking, and `ufw`).

## First deploy

```bash
ssh ticketat                     # Host alias in ~/.ssh/config. Never use ssh -A (agent forwarding)
sudo git clone https://github.com/workytip/Ticketat.git /srv/ticketat/app
sudo bash /srv/ticketat/app/deploy/provision.sh
sudo bash /srv/ticketat/app/deploy/deploy.sh
```

## Every deploy after that

```bash
ssh ticketat 'sudo bash /srv/ticketat/app/deploy/deploy.sh'
```

## Demo data

```bash
ssh ticketat 'sudo -u ticketat php /srv/ticketat/app/api/artisan demo:seed --owner=you@example.com'
```

Creates the organization "Ticketat Demo" owned by that account: two venues, five events (every combination of access and seating), and attendees in every status, paid through the fake gateway. If the account does not exist it is created with a random password, printed once. Add `--fresh` to rebuild it, for example before showing the demo: the "Live check-in demo" event then starts two hours from now again, so its badges scan at the gate.

## Platform admin

```bash
ssh ticketat 'sudo -u ticketat php /srv/ticketat/app/api/artisan admin:grant you@example.com'
```

Gives that account the admin page (`/admin`): every organization, user, event and payment, read-only, plus the health of refunds, the outbox and the check-in service. `--revoke` removes it. See [docs/api/admin.md](../docs/api/admin.md).

## Where things are on the server

| Path | What |
|---|---|
| `/srv/ticketat/app` | The git checkout (equal to GitHub after each deploy) |
| `/srv/ticketat/shared/api.env` | The API's settings and secrets (linked as `api/.env`). Mode 600 |
| `/srv/ticketat/shared/checkin.env` | The Go service's settings, written by `deploy.sh` from `api.env` |
| `/srv/ticketat/shared/*-password` | Database passwords |
| `/srv/ticketat/logs/*.log` | Supervisor programs' output; Laravel's own log is `app/api/storage/logs/` |
| `/srv/ticketat/bin/checkin` | The Go binary |

Changing a setting: edit `api.env`, then run `deploy.sh` (it rebuilds the config cache and restarts).

## Security

- **The app runs as its own Linux user** (`ticketat`), with its own PHP-FPM pool: another app on this server, running as another user, cannot read Ticketat's secrets.
- **Secrets are generated on the server** and never leave it: `APP_KEY`, the badge and gate pass key pairs, Reverb's keys, database passwords. Nothing secret is in git.
- **Only Nginx faces the internet.** MySQL, PostgreSQL, Redis, Reverb and the Go service listen on `127.0.0.1`.
- **No demo account:** the deploy seeds roles and permissions only, never the test user.
- **Reverb accepts WebSocket connections from the Ticketat site only** (`REVERB_ALLOWED_ORIGINS`).
- **Demo mode:** test payment keys only, and the fake gateway is on. With live payment keys, this server must not run anyone else's code.
- **Going live with Paymob:** the API key and the HMAC secret are the same in test and live mode (only the public/secret keys and integration IDs differ). Recreate both in the Paymob dashboard before going live, so the copies that sat on the demo server stop working.
- **No credentials on the server** for GitHub (public repo over HTTPS), AWS or Cloudflare.

## Moving to another server

Run the first deploy on the new server, copy `/srv/ticketat/shared/` across (same keys = existing badges and logins keep working), restore the databases if needed (`mysqldump` / `pg_dump`), then point the DNS records at the new IP.

## Useful commands

```bash
sudo supervisorctl status 'ticketat:*'           # are the processes running?
sudo supervisorctl restart 'ticketat:reverb'     # restart one
sudo tail -f /srv/ticketat/logs/checkin.log      # follow a log
sudo -u ticketat php /srv/ticketat/app/api/artisan tinker
curl -s https://checkin.ticketat.elawady.site/ready
```
