# Cutting the canonical domain over to tikety.co.tz

Current state: the app is live on `tikety.kodirafiki.cloud` (valid cert). The real
domain `tikety.co.tz` is registered at NETPOA but has no nameserver delegation yet,
so Caddy cannot get a certificate for it. Caddy serves each hostname from its own
site block, so that failure is contained — `tikety.kodirafiki.cloud` keeps working
while `tikety.co.tz` retries in the background.

## Does the URL change need a rebuild? No.

**A plain `docker compose up -d` is enough. `--build` is NOT required.**

Why, verified against this repo:

- `Dockerfile.all-in-one` line 15 runs `yarn install && yarn build` with **no**
  `ARG`/`ENV` for any `VITE_*` variable. Nothing domain-specific is available at
  build time, so nothing domain-specific can be baked in. `import.meta.env.VITE_*`
  compiles to `undefined` in the shipped bundle.
- `frontend/server.js` (`getViteEnvironmentVariables`, lines 56-64) reads every
  `VITE_*` key out of `process.env` **on each SSR render** and injects it into the
  HTML as `window.hievents` (line 108).
- `frontend/src/utilites/config.ts` (lines 35-36) resolves `getConfig()` from
  `window.hievents` **first**, falling back to the build-time values only if the
  runtime object has no entry.

So the client bundle takes its URLs from the runtime environment of the `app`
container, not from the image. Recreating the container with a new `.env` is what
makes the change take effect. `docker compose up -d` recreates any service whose
environment changed.

Two related runtime facts:

- `docker/all-in-one/scripts/startup.sh` runs `php artisan config:clear` on every
  boot, so the Laravel-side `APP_URL` change also lands on restart with no extra step.
- `VITE_API_URL_SERVER` is pinned to `http://localhost:80/api` in
  `docker-compose.yml` — that is the in-container SSR path. **Do not** change it to
  the public domain.

Use `--build` only when you have actually changed application source code.

## Prerequisite: DNS must resolve first

Do not cut over until this returns `187.77.90.21`:

```bash
dig +short tikety.co.tz A
dig +short www.tikety.co.tz A
```

Both names need A records at `187.77.90.21` (delegation at NETPOA, then A records
at whichever nameservers you delegate to). ACME HTTP-01 will keep failing until then.

## Steps

1. SSH to the box and edit the env file:

   ```bash
   cd /opt/tikety/deploy
   cp .env .env.bak            # keep a rollback copy
   nano .env
   ```

2. Set the canonical name and swap the URLs. Replace every
   `tikety.kodirafiki.cloud` with `tikety.co.tz` in these keys:

   ```dotenv
   TIKETY_DOMAIN=tikety.co.tz
   TIKETY_ALT_DOMAIN=tikety.kodirafiki.cloud

   APP_URL=https://tikety.co.tz
   APP_FRONTEND_URL=https://tikety.co.tz
   APP_CDN_URL=https://tikety.co.tz/storage

   VITE_FRONTEND_URL=https://tikety.co.tz
   VITE_API_URL_CLIENT=https://tikety.co.tz/api
   # VITE_API_URL_SERVER stays http://localhost:80/api — do not touch it.

   APP_EMAIL_LOGO_URL=https://tikety.co.tz/logos/tikety-email-logo.png
   APP_EMAIL_LOGO_LINK_URL=https://tikety.co.tz
   CORS_ALLOWED_ORIGINS=https://tikety.co.tz

   MAIL_FROM_ADDRESS=noreply@tikety.co.tz
   ```

   `TIKETY_DOMAIN` and `TIKETY_ALT_DOMAIN` must never be equal — Caddy rejects a
   duplicate site address and will refuse to start.

3. Apply:

   ```bash
   docker compose up -d
   ```

4. Verify:

   ```bash
   curl -sSI https://tikety.co.tz            | head -1
   curl -sSI https://www.tikety.co.tz        | head -1   # expect 301 to the apex
   curl -sSI https://tikety.kodirafiki.cloud | head -1   # must still be 200
   docker compose logs --tail 50 caddy                   # certificate obtained
   ```

   Then load `https://tikety.co.tz` in a browser and confirm in DevTools that the
   XHRs go to `https://tikety.co.tz/api/...`. If they still point at the old host,
   the `app` container was not recreated — run `docker compose up -d --force-recreate app`.

## Rollback

```bash
cd /opt/tikety/deploy
mv .env.bak .env
docker compose up -d
```

## Afterwards

Keep `tikety.kodirafiki.cloud` in `TIKETY_ALT_DOMAIN` for as long as old links
matter; it keeps answering on its own certificate. To retire it, remove the
`TIKETY_ALT_DOMAIN` line's value by pointing it at a name you still control, or
delete the alt site block from `deploy/Caddyfile` — do not simply set it to an
empty string, because an empty site address is a Caddyfile parse error.
