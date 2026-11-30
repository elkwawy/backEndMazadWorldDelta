# Mazad World backend — deploy on Render (free) + Aiven (free MySQL)

Why: InfinityFree free hosting serves a JavaScript bot-challenge to the
Vercel frontend's cross-origin `fetch()` calls, so the site shows empty
states even though the API and database are healthy. Render proxies
requests straight to the container with no challenge. Full background:
`~/workspace/mazad-world-analysis/deploy-infinityfree/hosting-research.md`.

## 1. Service setup (Render dashboard)

- New → Web Service → connect the backend repo (`backEndMazadWorldDelta`),
  branch `main`. Root Directory: repo root (the `Dockerfile` is there).
- Environment: **Docker**. Plan: **Free**. Region: Oregon (default; Aiven
  free has no region choice, so any region works — Oregon is Render's
  default).
- Alternatively create it from the Blueprint: `render.yaml` in the repo
  root (same settings; secrets are `sync: false` and are prompted for
  in the dashboard — never commit their values).
- **Do NOT set a preDeployCommand.** Render free web services do not
  support it — it is silently ignored and migrations placed there never
  run. Migrations run at container start instead (see §3).
- The service URL will be `https://<name>.onrender.com`. Pick the name,
  then set `APP_URL` to it (below) — the default `mazad-world-api`
  in `render.yaml` may already be taken.

## 2. Environment variables (Render dashboard → Environment)

Secrets (`sync: false` in `render.yaml`) — fill from the live
`.env.live` / Aiven console. Everything else is a plain value.

| Variable | Value | Notes |
|---|---|---|
| `APP_ENV` | `production` | |
| `APP_DEBUG` | `false` | |
| `APP_KEY` | *(secret)* | Reuse the live key — tokens already issued stay valid. |
| `APP_URL` | `https://<name>.onrender.com` | Also drives TrustHosts (`allSubdomainsOfApplicationUrl()`). |
| `LOG_CHANNEL` | `stderr` | Render reads container logs from stdout/stderr. |
| `LOG_LEVEL` | `info` | So the traffic-scheduler's log lines are visible. |
| `DB_CONNECTION` | `mysql` | |
| `DB_HOST` / `DB_PORT` | *(Aiven)* | Aiven host, port (usually `3306`). |
| `DB_DATABASE` / `DB_USERNAME` / `DB_PASSWORD` | *(Aiven)* | The imported database + credentials. |
| `MYSQL_ATTR_SSL_CA_CONTENT` | *(Aiven CA PEM)* | The **full PEM text** of the Aiven CA certificate, downloaded from the Aiven console. `docker/render-entrypoint.sh` writes it to `storage/app/aiven-ca.pem` at container start and points `MYSQL_ATTR_SSL_CA` at it. Without it the TLS connection to Aiven fails. |
| `FRONTEND_URL` | `https://mazad-world-site.vercel.app,https://dashboard-mazad-world.vercel.app` | CORS origins. The old InfinityFree origin can be dropped. |
| `CACHE_DRIVER` | `file` | Ephemeral per-container cache; rebuilt as needed. |
| `QUEUE_CONNECTION` | `database` | Queue runs via the traffic middleware (below). |
| `SESSION_DRIVER` | `file` | **Keep `file`, not `database`.** This backend is API-only (Sanctum Bearer tokens) and no code anywhere reads or writes the session (verified by grep); the live InfinityFree deploy already runs `SESSION_DRIVER=file`. `database` would 500 on session writes because **no migration creates a `sessions` table** (none of the 46 does). If database sessions are ever wanted, first add a `sessions` migration (`php artisan session:table`) — a schema change, deliberately not done in this prep. |
| `BROADCAST_CONNECTION` | `log` | No live Reverb on free Render. |
| `FILESYSTEM_DISK` | `cloudinary` | Images stay on Cloudinary. |
| `CLOUDINARY_URL` / `CLOUDINARY_CLOUD_NAME` / `CLOUDINARY_API_KEY` / `CLOUDINARY_API_SECRET` | *(secrets)* | Unchanged from live. |
| `TRUSTED_PROXIES` | `*` | Render is a TLS-terminating proxy in front of the app; `*` is the existing default (`config/trustedproxy.php`). Without it, `request()->ip()` is the proxy's IP and HTTPS detection breaks. |
| `SANCTUM_TOKEN_EXPIRATION` | `10080` | 7 days, as live. |
| `MAIL_*` | *(as live)* | Brevo SMTP must use **port 2525** — Render blocks outbound 25/465/587. |
| `AUTORUN_ENABLED` | `true` | Already the Dockerfile default; listed here so it is visible. |
| `PHP_OPCACHE_ENABLE` | `1` | Already the Dockerfile default. |
| `PHP_MEMORY_LIMIT` | `256M` | Already the Dockerfile default (512 MB instance). |
| `HEALTHCHECK_PATH` | `/up` | Already the Dockerfile default (Laravel's health endpoint). |

Do **not** set: `PORT` (Render injects it), `NGINX_HTTP_PORT` (the
entrypoint maps `$PORT` onto it), `MYSQL_ATTR_SSL_CA` (the entrypoint
sets it from the written file — set `MYSQL_ATTR_SSL_CA_CONTENT`
instead), `INSTALL_TOKEN` / `CRON_TOKEN` (the installer is spent; the
cron routes are unused on Render — the scheduler runs on traffic).

## 3. How the container starts (read before debugging a failed deploy)

1. `docker/render-entrypoint.sh` (the image ENTRYPOINT): exports
   `NGINX_HTTP_PORT=${PORT:-8080}` and, if `MYSQL_ATTR_SSL_CA_CONTENT`
   is set, writes the CA file and exports `MYSQL_ATTR_SSL_CA`. Then it
   execs the serversideup entrypoint (`docker-php-serversideup-entrypoint`).
2. The image's init scripts build the nginx config from the env vars and
   run the Laravel automations (`AUTORUN_ENABLED=true`):
   `php artisan storage:link`, `php artisan migrate --force`, then
   `php artisan optimize` (config/route/view cache **with the runtime
   env vars**).
3. S6 starts nginx (on `$PORT`) + PHP-FPM. Render probes the port and
   the `/up` health check.

Corrections to the research doc's step 4, learned while building this:
- **`config:cache` must NOT run at build time.** A build-time cache
  would bake build-time values and ignore Render's runtime env vars.
  It runs at container start via AUTORUN's `optimize` instead.
- **`preDeployCommand` is paid-only.** On free it is silently ignored,
  so migrations run at container start (idempotent — safe on every
  wake-up after spin-down). If Aiven is briefly unreachable at a
  wake-up, the migrate step fails and the container restarts until the
  database answers; the deploy-time verification (§5) catches a bad
  first deploy.

## 4. Database migration (InfinityFree → Aiven)

1. Aiven: sign up by email (no card) → one free MySQL service → note
   host/port/database/user/password and download the CA certificate.
2. Export `if0_43559978_mazad` from InfinityFree phpMyAdmin (structure +
   data — carries the seeded 21 auctions, 7 categories, users, owner).
3. Import into Aiven with the `mysql` CLI / Workbench using
   `--ssl-ca` and the downloaded CA file. Verify: 46 migrations' worth
   of tables; `auctions` 21, `categories` 7, owner account id 1.
4. Deploy the Render service. The first container start runs the
   migrations (all already applied — no-op) and caches the config.

## 5. Verify (before re-pointing the frontends)

- `curl https://<name>.onrender.com/api/v1/auctions/show` from any
  machine must return JSON with `"total": 21`. (Render does not
  challenge curl — this alone proves the challenge is gone.)
- `curl https://<name>.onrender.com/up` → `200`.
- Check the Render log stream: no migration errors, and after a visit
  the traffic-scheduler lines appear (close/publish jobs).
- Check `request()->ip()` in the logs is a real client IP, not a proxy
  IP (trusted-proxy check).
- Then in Vercel set `VITE_API_URL=https://<name>.onrender.com/api`
  on both projects (site + dashboard), Production, and redeploy both.
- Re-run the checks: API smoke test, site end-to-end (home, auctions,
  login/OTP, bid), dashboard owner login.
- Keep InfinityFree running as a fallback until the Render deployment
  is verified end-to-end; decommission only after.

## 6. Known limits (free tier, unchanged by the move)

- Render free spins down after 15 min idle; first visitor waits ~1 min.
  A free uptime pinger every 5–10 min keeps it awake (720 h/mo of the
  750 h quota — tight, ~30 h spare).
- Aiven may power off the free DB after inactivity (emailed first; you
  power it back on). Threshold undocumented.
- The traffic-triggered scheduler stays the mechanism (Render cron jobs
  are paid). Auctions still close late during quiet periods — worse
  while the service is spun down.
- No shell on free Render: `artisan` only via the container start
  hooks; live debugging is logs-only.
- Render may suspend a free service for "uncommonly high" outbound
  traffic; accessing an external database is named as an example.
  Demo-scale traffic is fine, but it is a documented tripwire.
- 512 MB RAM / ~0.1 CPU: plain PHP-FPM + nginx only — no Octane, no
  second process in the container.
