# Settings shared by provision.sh and deploy.sh. Change them here, not in the scripts.
# (Sourced by bash; no secrets here: those are generated on the server, see provision.sh.)

# Public names (DNS A records point at the server)
WEB_DOMAIN=ticketat.elawady.site
API_DOMAIN=api.ticketat.elawady.site
WS_DOMAIN=ws.ticketat.elawady.site
CHECKIN_DOMAIN=checkin.ticketat.elawady.site
# Let's Encrypt sends certificate expiry warnings here (renewal is automatic). Empty = no
# email: certbot registers without one.
CERT_EMAIL=

# Code
REPO_URL=https://github.com/workytip/Ticketat.git
BRANCH=main

# Linux user and folders. The app runs as its own user, so another app on the same server
# (and its users) cannot read Ticketat's keys.
APP_USER=ticketat
BASE=/srv/ticketat
APP_DIR=$BASE/app          # the git checkout
SHARED=$BASE/shared        # secrets and settings that survive deploys (mode 700)
BIN=$BASE/bin              # the Go binary and its start script

# Internal ports (127.0.0.1 only; Nginx is the only thing facing the internet)
REVERB_PORT=8080
CHECKIN_PORT=8090

# Go version, the same as checkin/go.mod
GO_VERSION=1.27.4
