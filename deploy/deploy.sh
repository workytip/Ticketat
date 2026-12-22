#!/usr/bin/env bash
# Deploys the latest code of $BRANCH. Run it after every merge:
#   ssh ticketat 'sudo bash /srv/ticketat/app/deploy/deploy.sh'
#
# Everything is built as the "ticketat" user; only the final restarts need root.
# If a step fails, the script stops there (set -e) and the running version keeps serving:
# the services are restarted only at the end.
set -euo pipefail

DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=config.sh
source "$DIR/config.sh"

[[ $EUID -eq 0 ]] || { echo "Run with sudo." >&2; exit 1; }
step() { printf '\n\033[1;34m==> %s\033[0m\n' "$*"; }
# Run a command as the app user, in a folder, with its own HOME and caches
as_app() { local dir=$1; shift; sudo -u "$APP_USER" -H env HOME="$BASE" XDG_CACHE_HOME="$BASE/.cache" bash -c "cd '$dir' && $*"; }
# A value from api.env
env_value() { grep -E "^$1=" "$SHARED/api.env" | head -1 | cut -d= -f2-; }

step "Code: $BRANCH"
# reset --hard: the server's checkout always equals GitHub. Files git ignores (api/.env link,
# storage/, vendor/) are kept.
as_app "$APP_DIR" "git fetch --quiet origin '$BRANCH' && git reset --quiet --hard 'origin/$BRANCH' && git log --oneline -1"
# A new deploy/ script may have arrived with the code: the rest of this run uses the
# version that was loaded when it started, which is fine for one run

step "API: dependencies, keys, database"
# --no-dev: development tools (tests, Boost) are not installed on the server
as_app "$APP_DIR/api" "composer install --no-dev --optimize-autoloader --no-interaction --no-progress --quiet"
# OAuth keys for scanner devices: created once, kept in storage/ (ignored by git)
as_app "$APP_DIR/api" "[ -f storage/oauth-private.key ] || php artisan passport:keys --no-interaction"
as_app "$APP_DIR/api" "php artisan migrate --force"
# Only the roles and permissions: DatabaseSeeder also creates a test user with a known
# password, which must never exist on a public server
as_app "$APP_DIR/api" "php artisan db:seed --class=RolesAndPermissionsSeeder --force"
# Caches config, routes, events and views: faster requests. It also freezes .env, so after
# editing api.env run this script again (or php artisan optimize)
as_app "$APP_DIR/api" "php artisan optimize"

step "Web: build"
# Vite puts these values into the JavaScript at build time, so they are set here.
# VITE_DEMO_MODE: while the fake payment gateway is on, every page says this is a demo
(umask 022; cat > "$APP_DIR/web/.env.production" <<ENV
VITE_API_URL=https://${API_DOMAIN}/api/v1
VITE_REVERB_APP_KEY=$(env_value REVERB_APP_KEY)
VITE_REVERB_HOST=${WS_DOMAIN}
VITE_REVERB_PORT=443
VITE_REVERB_SCHEME=https
VITE_DEMO_MODE=$([[ "$(env_value PAYMENT_FAKE_ENABLED)" == "true" ]] && echo true || echo false)
ENV
)
chown "$APP_USER:$APP_USER" "$APP_DIR/web/.env.production"
as_app "$APP_DIR/web" "npm ci --no-audit --no-fund --loglevel=error && npm run build --silent"

step "Check-in service: build"
# A static binary, built next to the running one and swapped in at the end
as_app "$APP_DIR/checkin" "CGO_ENABLED=0 /usr/local/go/bin/go build -trimpath -ldflags='-s -w' -o '$BIN/checkin.new' ./cmd/checkin"

# Its settings, from api.env: the same public keys, so badges and gate passes signed by the
# API verify here without asking the API
(umask 077; cat > "$SHARED/checkin.env" <<ENV
HTTP_ADDR=127.0.0.1:${CHECKIN_PORT}
DATABASE_URL=postgres://checkin:$(cat "$SHARED/postgres-password")@127.0.0.1:5432/checkin?sslmode=disable
BROKER=redis
REDIS_URL=redis://127.0.0.1:6379/0
BADGE_PUBLIC_KEY=$(env_value BADGE_PUBLIC_KEY)
GATE_PASS_PUBLIC_KEY=$(env_value GATE_PASS_PUBLIC_KEY)
ALLOWED_ORIGINS=https://${WEB_DOMAIN}
ENV
)
chown "$APP_USER:$APP_USER" "$SHARED/checkin.env"

step "Restart"
mv "$BIN/checkin.new" "$BIN/checkin"
# PHP-FPM keeps compiled code in memory (OPcache): reload to serve the new code
systemctl reload php8.3-fpm
supervisorctl update >/dev/null
supervisorctl restart 'ticketat:*'

step "Checks"
sleep 3
supervisorctl status 'ticketat:*'
check() { local name=$1 url=$2; if curl -fsS -o /dev/null --max-time 10 "$url"; then echo "ok    $name"; else echo "FAIL  $name ($url)"; fi; }
check "API"           "https://${API_DOMAIN}/up"
check "web app"       "https://${WEB_DOMAIN}/"
check "check-in"      "https://${CHECKIN_DOMAIN}/health"
check "badge key"     "https://${API_DOMAIN}/api/v1/badges/public-key"
echo
echo "Deployed $(as_app "$APP_DIR" 'git rev-parse --short HEAD')."
