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
bash "$COMPOSE_DIR/bootstrap.sh"

# ---------------------------------------------------------------------------
# 6. Report. Runs whether or not the app came up healthy.
# ---------------------------------------------------------------------------
say "Post-deploy state"
(cd "$COMPOSE_DIR" && docker compose ps) || true
echo "--- caddy (certificate issuance) ---"
(cd "$COMPOSE_DIR" && docker compose logs --tail 60 caddy) || true
echo "--- migrations ---"
(cd "$COMPOSE_DIR" && docker compose exec -T app php /app/backend/artisan migrate:status 2>&1 | tail -15) || true
echo "--- listeners: 8123 must be loopback-only, never 0.0.0.0 ---"
ss -tlnp 2>/dev/null | grep -E ':(80|443|8123)\b' || true

HEALTH="$(docker inspect -f '{{.State.Health.Status}}' tikety-app 2>/dev/null || echo missing)"
say "tikety-app health: $HEALTH"
[ "$HEALTH" = "healthy" ] || die "The application did not become healthy. Logs are above."

say "Deployment complete"
