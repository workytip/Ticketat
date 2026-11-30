#!/usr/bin/env bash
# Prepares an Ubuntu 24.04 server for Ticketat, once. Safe to run again: every step checks
# what is already there (idempotent), and existing secrets are never replaced.
#
# First time, on the server:
#   sudo git clone https://github.com/workytip/Ticketat.git /srv/ticketat/app
#   sudo bash /srv/ticketat/app/deploy/provision.sh
#   sudo bash /srv/ticketat/app/deploy/deploy.sh
#
# What it does, in order:
#   1. system packages (Nginx, PHP 8.3, MySQL, PostgreSQL, Redis, Supervisor, Certbot) and Go
#   2. the "ticketat" Linux user and its folders
#   3. the databases: MySQL for the API, PostgreSQL for the check-in service
#   4. secrets: generated here, kept in /srv/ticketat/shared (never in git)
#   5. PHP-FPM pool, Nginx sites, Supervisor programs, from deploy/templates
#   6. HTTPS certificates from Let's Encrypt
set -euo pipefail

DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=config.sh
source "$DIR/config.sh"

[[ $EUID -eq 0 ]] || { echo "Run with sudo." >&2; exit 1; }
step() { printf '\n\033[1;34m==> %s\033[0m\n' "$*"; }

# ---------------------------------------------------------------------------------------
step "1. Packages"
export DEBIAN_FRONTEND=noninteractive
apt-get update -qq
apt-get install -y -qq \
    nginx supervisor git unzip curl gettext-base \
    mysql-server redis-server postgresql \
    php8.3-fpm php8.3-cli php8.3-mysql php8.3-redis php8.3-zip php8.3-mbstring php8.3-xml \
    php8.3-curl php8.3-bcmath php8.3-intl php8.3-gd php8.3-sqlite3 \
    certbot python3-certbot-nginx >/dev/null
# gettext-base gives envsubst, which fills the ${VARS} in deploy/templates

command -v composer >/dev/null || { echo "Composer is missing: install it (https://getcomposer.org/download/)." >&2; exit 1; }
command -v node >/dev/null && [[ "$(node -v)" == v2[4-9]* ]] || { echo "Node 24+ is missing (NodeSource: https://github.com/nodesource/distributions)." >&2; exit 1; }

# Go from go.dev (Ubuntu's package is older than go.mod asks for). The download is checked
# against the SHA-256 that go.dev publishes, so a tampered file is refused.
if [[ "$(/usr/local/go/bin/go version 2>/dev/null)" != *"go${GO_VERSION} "* ]]; then
    file="go${GO_VERSION}.linux-amd64.tar.gz"
    sum=$(curl -fsSL 'https://go.dev/dl/?mode=json&include=all' \
        | python3 -c "import json,sys; print(next(f['sha256'] for r in json.load(sys.stdin) for f in r['files'] if f['filename']=='$file'))")
    curl -fsSL -o "/tmp/$file" "https://go.dev/dl/$file"
    echo "$sum  /tmp/$file" | sha256sum -c --quiet
    rm -rf /usr/local/go && tar -C /usr/local -xzf "/tmp/$file" && rm "/tmp/$file"
fi
/usr/local/go/bin/go version

# ---------------------------------------------------------------------------------------
step "2. User and folders"
# A system user with no login shell: it runs the app, nobody signs in as it
id "$APP_USER" >/dev/null 2>&1 || useradd --system --home-dir "$BASE" --shell /usr/sbin/nologin "$APP_USER"
mkdir -p "$SHARED" "$BIN" "$BASE/logs" "$BASE/.cache"
chown -R "$APP_USER:$APP_USER" "$BASE"
# Nginx (www-data) must read the built web app and api/public, so the folders are readable...
chmod 755 "$BASE" "$BIN"
# ...but the secrets and logs are for the app user only
chmod 700 "$SHARED"
chmod 750 "$BASE/logs"

# ---------------------------------------------------------------------------------------
step "3. Databases"
# Passwords: random, generated once, kept in $SHARED (mode 600)
secret() {
    local file="$SHARED/$1"
    [[ -s $file ]] || { (umask 077; openssl rand -hex 24 > "$file"); chown "$APP_USER:$APP_USER" "$file"; }
    cat "$file"
}
# The server may already have a MySQL password from its first setup
[[ -s $SHARED/mysql-password || ! -s /home/ubuntu/.ticketat-db-pass ]] \
    || install -m 600 -o "$APP_USER" -g "$APP_USER" /home/ubuntu/.ticketat-db-pass "$SHARED/mysql-password"
MYSQL_PASSWORD=$(secret mysql-password)
PG_PASSWORD=$(secret postgres-password)

# MySQL: root signs in through the Unix socket (no password), and the app user may only
# touch its own database
mysql <<SQL
CREATE DATABASE IF NOT EXISTS ticketat CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS 'ticketat'@'localhost' IDENTIFIED BY '${MYSQL_PASSWORD}';
ALTER USER 'ticketat'@'localhost' IDENTIFIED BY '${MYSQL_PASSWORD}';
GRANT ALL PRIVILEGES ON ticketat.* TO 'ticketat'@'localhost';
FLUSH PRIVILEGES;
SQL

# PostgreSQL: the check-in service's own database (database per service, ADR 0006). One
# PostgreSQL serves every app on this server, each with its own role and database.
sudo -u postgres psql -v ON_ERROR_STOP=1 -q <<SQL
DO \$\$ BEGIN
    IF NOT EXISTS (SELECT FROM pg_roles WHERE rolname = 'checkin') THEN
        CREATE ROLE checkin LOGIN;
    END IF;
END \$\$;
ALTER ROLE checkin PASSWORD '${PG_PASSWORD}';
SQL
sudo -u postgres psql -tAc "SELECT 1 FROM pg_database WHERE datname = 'checkin'" | grep -q 1 \
    || sudo -u postgres createdb --owner=checkin checkin

# ---------------------------------------------------------------------------------------
step "4. Secrets (api.env)"
# Created once. Later runs leave it alone: changing APP_KEY or the badge keys would log
# everyone out and invalidate every printed badge.
if [[ ! -s $SHARED/api.env ]]; then
    keypair() { php -r '$k = sodium_crypto_sign_keypair(); echo base64_encode(sodium_crypto_sign_secretkey($k)), " ", base64_encode(sodium_crypto_sign_publickey($k));'; }
    read -r BADGE_SECRET BADGE_PUBLIC <<<"$(keypair)"
    read -r GATE_SECRET GATE_PUBLIC <<<"$(keypair)"
    (umask 077; cat > "$SHARED/api.env" <<ENV
APP_NAME=Ticketat
APP_ENV=production
APP_KEY=base64:$(openssl rand -base64 32)
APP_DEBUG=false
APP_URL=https://${API_DOMAIN}
FRONTEND_URL=https://${WEB_DOMAIN}

LOG_CHANNEL=daily
LOG_DAILY_DAYS=7
LOG_LEVEL=info

DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=ticketat
DB_USERNAME=ticketat
DB_PASSWORD=${MYSQL_PASSWORD}

REDIS_HOST=127.0.0.1
REDIS_PORT=6379
CACHE_STORE=redis
QUEUE_CONNECTION=redis
SESSION_DRIVER=redis

# Demo: emails are written to the log, not sent
MAIL_MAILER=log

# The API publishes to Reverb on this machine; browsers connect through wss://${WS_DOMAIN}
BROADCAST_CONNECTION=reverb
REVERB_APP_ID=ticketat
REVERB_APP_KEY=$(openssl rand -hex 16)
REVERB_APP_SECRET=$(openssl rand -hex 32)
REVERB_HOST=127.0.0.1
REVERB_PORT=${REVERB_PORT}
REVERB_SCHEME=http
REVERB_ALLOWED_ORIGINS=${WEB_DOMAIN}

BADGE_SECRET_KEY=${BADGE_SECRET}
BADGE_PUBLIC_KEY=${BADGE_PUBLIC}
GATE_PASS_SECRET_KEY=${GATE_SECRET}
GATE_PASS_PUBLIC_KEY=${GATE_PUBLIC}
CHECK_IN_URL=https://${CHECKIN_DOMAIN}

INTEGRATION_BUS=redis

# Demo: test-mode payments only. The fake gateway is on so the flow works without accounts.
PAYMENT_GATEWAY=fake
PAYMENT_FAKE_ENABLED=true
ENV
    )
    chown "$APP_USER:$APP_USER" "$SHARED/api.env"
    echo "Created $SHARED/api.env"
else
    echo "Kept the existing $SHARED/api.env"
fi
ln -sfn "$SHARED/api.env" "$APP_DIR/api/.env"

# ---------------------------------------------------------------------------------------
step "5. PHP-FPM, Nginx, Supervisor"
export WEB_DOMAIN API_DOMAIN WS_DOMAIN CHECKIN_DOMAIN APP_USER BASE APP_DIR SHARED BIN REVERB_PORT CHECKIN_PORT
# Only these variables are replaced: Nginx's own $uri, $host... must stay as they are
VARS='${WEB_DOMAIN} ${API_DOMAIN} ${WS_DOMAIN} ${CHECKIN_DOMAIN} ${APP_USER} ${BASE} ${APP_DIR} ${SHARED} ${BIN} ${REVERB_PORT} ${CHECKIN_PORT}'
render() { envsubst "$VARS" < "$DIR/templates/$1" > "$2"; }

render php-fpm-pool.conf "/etc/php/8.3/fpm/pool.d/${APP_USER}.conf"
php-fpm8.3 -t
systemctl reload php8.3-fpm

# Certbot edits the Nginx file to add HTTPS, so it is written only the first time
if [[ ! -f /etc/nginx/sites-available/${APP_USER}.conf ]]; then
    render nginx.conf "/etc/nginx/sites-available/${APP_USER}.conf"
fi
ln -sfn "/etc/nginx/sites-available/${APP_USER}.conf" "/etc/nginx/sites-enabled/${APP_USER}.conf"
nginx -t
systemctl reload nginx

# The Go service reads its settings from checkin.env (written by deploy.sh)
cat > "$BIN/run-checkin.sh" <<'SH'
#!/usr/bin/env bash
# Started by Supervisor: load the settings, then become the Go service (exec)
set -a; source /srv/ticketat/shared/checkin.env; set +a
exec /srv/ticketat/bin/checkin
SH
chmod 755 "$BIN/run-checkin.sh"

render supervisor.conf "/etc/supervisor/conf.d/${APP_USER}.conf"
supervisorctl reread >/dev/null

# ---------------------------------------------------------------------------------------
step "6. HTTPS certificates"
# Needs the four DNS names pointing at this server. Certbot proves it controls them (it
# answers Let's Encrypt over port 80), adds HTTPS to the Nginx file, redirects HTTP to
# HTTPS, and installs a timer that renews the certificates before they expire.
domains=(-d "$WEB_DOMAIN" -d "$API_DOMAIN" -d "$WS_DOMAIN" -d "$CHECKIN_DOMAIN")
if [[ -n $CERT_EMAIL ]]; then account=(-m "$CERT_EMAIL"); else account=(--register-unsafely-without-email); fi
certbot --nginx "${domains[@]}" "${account[@]}" --agree-tos --redirect --non-interactive --keep-until-expiring

echo
echo "Provisioned. Now deploy the code: sudo bash $APP_DIR/deploy/deploy.sh"
