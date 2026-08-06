#!/usr/bin/env bash
# Runs ON THE VPS, piped in over SSH by .github/workflows/tikety-deploy.yml.
#
# Why a CI runner drives this instead of a human at a terminal: the office network's
# route to this box is blackholed by the local ISP (every port times out from there,
# while external nodes connect in under half a second). A GitHub runner sits outside
# that path, so it is the only reliable shell available.
#
# Inputs, all via environment:
#   IMAGE_TAG   GHCR tag to deploy, e.g. `sha-abc1234` or `latest`
#   WIPE        "true" to destroy the existing stack and its data first
#   ENV_B64     base64 of the non-generated .env values (domains, TLS email, Selcom)
#   GHCR_USER   GHCR username
#   GHCR_TOKEN  short-lived GITHUB_TOKEN, used for one pull then discarded
set -euo pipefail

REPO_URL="https://github.com/UNTU1995/tikety.git"
BRANCH="tikety"
APP_DIR="/opt/tikety"
COMPOSE_DIR="$APP_DIR/deploy"
IMAGE_REPO="ghcr.io/untu1995/tikety-app"

say() { printf '\n\033[1;34m==> %s\033[0m\n' "$*"; }
die() { printf '\n\033[1;31mERROR: %s\033[0m\n' "$*" >&2; exit 1; }

: "${IMAGE_TAG:?IMAGE_TAG is required}"
: "${ENV_B64:?ENV_B64 is required}"
: "${GHCR_TOKEN:?GHCR_TOKEN is required}"
: "${GHCR_USER:?GHCR_USER is required}"
WIPE="${WIPE:-false}"

# ---------------------------------------------------------------------------
# 1. Diagnose BEFORE destroying anything.
#
# The previous deploy left the site on a persistent 502 and the reason was never
# captured, because there was no way to reach the box. This is the only chance to
# find out; it costs a few seconds and must never abort the deploy, hence `|| true`.
# ---------------------------------------------------------------------------
say "Pre-wipe diagnostics (best effort)"
{
  echo "--- uptime / memory / disk ---"
  uptime || true
  free -m || true
  df -h / || true
  echo "--- OOM kills (prime suspect for the 502: yarn build on 1 vCPU / 4 GB) ---"
  (dmesg 2>/dev/null | grep -iE 'out of memory|oom-kill|killed process' | tail -20) \
    || echo "(none found, or dmesg not readable)"
  echo "--- containers ---"
  docker ps -a --format 'table {{.Names}}\t{{.Status}}\t{{.Image}}' || true
  if [ -d "$COMPOSE_DIR" ]; then
    echo "--- compose ps ---"
    (cd "$COMPOSE_DIR" && docker compose ps) || true
    echo "--- app logs (last 200) ---"
    (cd "$COMPOSE_DIR" && docker compose logs --tail 200 app) || true
    echo "--- caddy logs (last 50) ---"
    (cd "$COMPOSE_DIR" && docker compose logs --tail 50 caddy) || true
  else
    echo "(no $COMPOSE_DIR - nothing previously deployed here)"
  fi
} 2>&1 | sed 's/^/    /'

# ---------------------------------------------------------------------------
# 2. Wipe.
# ---------------------------------------------------------------------------
if [ "$WIPE" = "true" ]; then
  say "Wiping the existing stack, its volumes and all cached images"
  if [ -d "$COMPOSE_DIR" ]; then
    (cd "$COMPOSE_DIR" && docker compose down -v --remove-orphans) || true
  fi
  # Belt and braces: the volumes carry fixed names, so they survive a compose file
  # that has drifted and would otherwise be orphaned rather than removed.
  docker rm -f tikety-app tikety-caddy tikety-postgres tikety-redis 2>/dev/null || true
  docker volume rm -f tikety-pgdata tikety-redisdata tikety-storage \
                      tikety-caddy-data tikety-caddy-config 2>/dev/null || true
  rm -rf "$APP_DIR"
  # Prune BEFORE pulling, or the image we are about to fetch would be collected.
  docker system prune -af --volumes || true
else
  say "WIPE=false - keeping existing data, rolling the image only"
fi

# ---------------------------------------------------------------------------
# 3. Source.
# ---------------------------------------------------------------------------
say "Fetching $REPO_URL ($BRANCH)"
if [ -d "$APP_DIR/.git" ]; then
  git -C "$APP_DIR" fetch --depth 1 origin "$BRANCH"
  git -C "$APP_DIR" reset --hard "origin/$BRANCH"
else
  git clone --depth 1 --branch "$BRANCH" "$REPO_URL" "$APP_DIR"
fi
say "Deploying commit $(git -C "$APP_DIR" rev-parse --short HEAD)"

# ---------------------------------------------------------------------------
# 4. Registry credentials.
#
# The GHCR package stays private. The token below belongs to this workflow run and
# expires with it, so nothing durable is left on the box: `restart: unless-stopped`
# and reboots reuse the image already in the local store and need no credential.
# ---------------------------------------------------------------------------
say "Authenticating to GHCR"
printf '%s' "$GHCR_TOKEN" | docker login ghcr.io -u "$GHCR_USER" --password-stdin
trap 'docker logout ghcr.io >/dev/null 2>&1 || true' EXIT

# ---------------------------------------------------------------------------
# 5. Configure and start, by handing off to the committed bootstrap script.
#
# bootstrap.sh owns the .env template. Duplicating it here is how the two copies
# would silently drift, so this only supplies the values it cannot generate itself.
# ---------------------------------------------------------------------------
say "Loading configuration"
set -a
# shellcheck disable=SC1090
. <(printf '%s' "$ENV_B64" | base64 -d)
set +a
export TIKETY_IMAGE="${IMAGE_REPO}:${IMAGE_TAG}"
export TIKETY_NONINTERACTIVE=1

say "Starting the stack on $TIKETY_IMAGE"
# Deliberately not fatal. bootstrap.sh exits non-zero when the app never turns
# healthy, and an unhealthy app is exactly when the report below is worth having -
# letting `set -e` abort here is how the first failed run threw away its own evidence.
BOOTSTRAP_RC=0
bash "$COMPOSE_DIR/bootstrap.sh" || BOOTSTRAP_RC=$?

# ---------------------------------------------------------------------------
# 6. Report. Runs whether or not the app came up healthy.
# ---------------------------------------------------------------------------
say "Post-deploy state"
(cd "$COMPOSE_DIR" && docker compose ps) || true

echo "--- which listener is missing? healthcheck wants nginx:80, php-fpm:9000, SSR:5678 ---"
(cd "$COMPOSE_DIR" && docker compose exec -T app sh -c '
  for p in 80 9000 5678; do
    if nc -z 127.0.0.1 "$p" 2>/dev/null; then echo "  port $p UP"; else echo "  port $p DOWN"; fi
  done
  echo "--- supervisord ---"
  supervisorctl -c /etc/supervisord.conf status 2>&1 || true
  echo "--- in-container listeners ---"
  (netstat -tln 2>/dev/null || ss -tln 2>/dev/null) | tail -20
') </dev/null || true

echo "--- app logs (last 250, supervisord output lives past the migrations) ---"
(cd "$COMPOSE_DIR" && docker compose logs --tail 250 app) || true
echo "--- caddy (certificate issuance) ---"
(cd "$COMPOSE_DIR" && docker compose logs --tail 60 caddy) || true
echo "--- host listeners: 8123 must be loopback-only, never 0.0.0.0 ---"
ss -tlnp 2>/dev/null | grep -E ':(80|443|8123)\b' || true

# ---------------------------------------------------------------------------
# 7. Clear a stale ACME backoff.
#
# Caddy backs off for a long time after repeated certificate failures. When the cause
# was DNS - as it was here, with the domain delegated to nameservers that served
# NXDOMAIN - fixing DNS does not wake it up, so the site stays certificate-less long
# after it could have been issued. Restarting Caddy retries immediately.
#
# Guarded on the domain actually resolving to this machine, so a deploy made before
# DNS is ready does not restart Caddy pointlessly on every run.
# ---------------------------------------------------------------------------
CANON="${TIKETY_DOMAIN:-}"
if [ -n "$CANON" ]; then
  has_cert() {
    echo | openssl s_client -connect 127.0.0.1:443 -servername "$1" 2>/dev/null \
      | grep -q 'BEGIN CERTIFICATE'
  }
  if has_cert "$CANON"; then
    say "$CANON is already served on a certificate"
  else
    resolved="$(getent hosts "$CANON" 2>/dev/null | awk '{print $1}' | head -1)"
    myip="$(curl -4 -s --max-time 10 https://api.ipify.org 2>/dev/null || true)"
    if [ -n "$resolved" ] && [ "$resolved" = "$myip" ]; then
      say "$CANON resolves to this host ($myip) but has no certificate — restarting Caddy to clear its ACME backoff"
      (cd "$COMPOSE_DIR" && docker compose restart caddy) || true
      for i in $(seq 1 12); do
        sleep 15
        if has_cert "$CANON"; then say "certificate issued for $CANON"; break; fi
        printf '  [%02d/12] waiting for certificate...\n' "$i"
      done
      has_cert "$CANON" || say "still no certificate — see the Caddy log above for the ACME error"
    else
      say "$CANON does not resolve to this host yet (resolved='${resolved:-none}', this host='${myip:-unknown}') — skipping the Caddy restart"
    fi
  fi
fi

HEALTH="$(docker inspect -f '{{.State.Health.Status}}' tikety-app 2>/dev/null || echo missing)"
say "tikety-app health: $HEALTH"
[ "$HEALTH" = "healthy" ] || die "The application did not become healthy. Logs are above."

say "Deployment complete"
