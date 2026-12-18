# Installation and deployment

How to stand this system up, from a bare server to a working counselling
platform. Two applications deploy separately: the Laravel API and the React
client.

## Contents

- [What you need before starting](#what-you-need-before-starting)
- [Local development](#local-development)
- [Production with Docker Compose](#production-with-docker-compose)
- [Production on Dokploy](#production-on-dokploy)
- [The frontend build](#the-frontend-build)
- [First-run setup](#first-run-setup)
- [Reverse proxy and TLS](#reverse-proxy-and-tls)
- [Health probes](#health-probes)
- [Upgrading a running deployment](#upgrading-a-running-deployment)
- [Rolling back](#rolling-back)

## What you need before starting

**Infrastructure**

| Component | Minimum | Notes |
| --- | --- | --- |
| PHP | 8.2 | with `pdo`, `mbstring`, `openssl`, `gd` or `imagick`, `zip`, `bcmath` |
| Composer | 2.x | |
| Node.js | 18+ | Build-time only; the frontend ships as static files |
| Database | MySQL 8.0 or PostgreSQL 14+ | **Not SQLite.** SQLite serialises writes and will not hold up under concurrent sessions |
| Redis | 7.x | Cache, queue and sessions |
| Web server | nginx or Caddy | TLS termination and static file serving |

**External services** — the system is not fully functional without these:

| Service | Needed for | Without it |
| --- | --- | --- |
| Google OAuth client | Student sign-in | No student can sign in at all |
| Supabase project | Presence, typing, call ringing | Calls never ring; the other side looks offline |
| LiveKit server | Group audio, spatial lounge | The lounge cannot connect |
| TURN server | Calls across NAT | Calls fail for most campus and mobile networks |
| SMTP relay | Notification email | Nothing is delivered |
| AI provider (OpenRouter / Gemini) | AI assistant and analysis | AI features return errors; the rest of the system works |

**Decisions to have made** before you start, because they are awkward to change
later: the API hostname, the frontend hostname, which email domains count as the
university's, the crisis hotline number, and the data retention periods.

## Local development

```bash
git clone --recurse-submodules <monorepo-url>
```

The repository uses git submodules. A plain `git clone` leaves both application
directories empty; recover with `git submodule update --init --recursive`.

**Backend**

```bash
cd mindful-au-backend
composer install
cp .env.example .env
php artisan key:generate
touch database/database.sqlite
php artisan migrate --seed
php artisan serve
```

SQLite is fine locally. `--seed` creates the legal documents, the tip library
and the diagnostic questionnaires; without it the consent gate has nothing to
show and every sign-in dead-ends.

**Frontend**

```bash
cd mindful-au-frontend
npm install
cp .env.example .env.local      # set VITE_API_URL to the backend you just started
npm run dev
```

Vite reads env files in this precedence: `.env.development.local` >
`.env.local` > `.env.development` > `.env`. A stale `.env.development.local`
silently overrides everything else — check for one when the app is calling the
wrong API.

**Verifying a change**

```bash
npm run lint
npx tsc -p tsconfig.app.json --noEmit    # build does NOT typecheck — run this separately
npm run build
```

`npm run build` is `vite build`, which transpiles without type checking. A type
error will build cleanly and fail at runtime.

## Production with Docker Compose

`docker-compose.yml` defines `app` (PHP-FPM), `queue`, `scheduler`, `redis`,
`db`, an optional `ollama`, and an `all-in-one` variant that runs app, worker
and scheduler under supervisord in a single container.

```bash
cd mindful-au-backend
cp .env.example .env
# edit .env — see CONFIGURATION.md, particularly the go-live checklist
php artisan key:generate --ansi
docker compose up -d --build
docker compose exec app php artisan migrate --force
docker compose exec app php artisan db:seed --force
```

`docker-entrypoint.sh` runs migrations, `package:discover`, `config:cache` and
`route:cache` on every start. Note that its migration step is
`|| true` — a database that is unreachable at boot does **not** stop the
container, so always confirm migrations actually ran rather than assuming a
healthy container means a migrated database:

```bash
docker compose exec app php artisan migrate:status
```

**The queue worker and scheduler are not optional.** Without the worker, AI
analysis and email sit in the queue forever. Without the scheduler, there are no
backups, no daily report and past appointments are never completed. If you run
the single-container variant, set `RUN_WORKER_AND_SCHEDULER=1` so supervisord
starts all three.

## Production on Dokploy

See `deploy/DOKPLOY.md` in the frontend repository for
the client, and `docs/dokploy-ollama-setup.md` here for the optional local model
service.

The one thing that catches every Dokploy deployment of this system: **the
frontend's `VITE_*` values must be set as build arguments.** Dokploy's
environment-variable panel sets runtime variables, which a static bundle never
reads. Symptom: the site loads, looks correct, and every API call goes to
`localhost` or to the previous environment's API.

Validate the backend environment before deploying:

```bash
node scripts/validate-production-env.mjs
```

## The frontend build

```bash
cd mindful-au-frontend
npm ci
npm run build          # outputs to dist/
```

`dist/` is static. Serve it with nginx using
`deploy/nginx/default.conf`, which includes the SPA fallback — without a
fallback, every route but `/` returns 404 on refresh.

Build arguments the Dockerfile expects are listed in
[CONFIGURATION.md](CONFIGURATION.md#frontend-build-time-variables).

**Confirm the build actually picked them up** rather than trusting the compose
file:

```bash
grep -o 'https://[a-z0-9.-]*/api' dist/assets/*.js | head
```

## First-run setup

In this order. Steps 2 and 3 are the ones people forget, and both make the
system look broken rather than unconfigured.

1. **Migrate.** `php artisan migrate --force`.
2. **Seed the reference data.** `php artisan db:seed --force`. This creates the
   legal documents, without which the consent gate blocks every user with
   nothing to accept, the wellness tips, and the diagnostic questionnaires.
3. **Create the first administrator.** There is no public admin registration
   path that grants access by itself: `/admin/register` creates the account,
   but the role still needs approving. Grant the first one directly:

   ```bash
   php artisan tinker
   # >>> App\Models\UserRole::where('user_id', 1)->update(['role' => 'admin', 'approved' => true]);
   ```

   Then use that account to approve everyone else through the UI.
4. **Populate the institution allow-list.** Admin → Settings, or
   `POST /api/institution-accounts`. Until an email address is on this list it
   cannot hold a staff role.
5. **Turn on the operational settings.** Admin → Settings:
   - `auto_backup` — **off by default, which means no backups at all.**
   - `session_timeout` — off by default; `ADMIN_SESSION_TIMEOUT_MINUTES` does
     nothing until it is on.
   - `daily_reports`, `panic_alerts`, `crisis_hotline`.
6. **Verify the crisis hotline** by dialling the number that appears on the
   student crisis screen. This is the highest-consequence setting in the
   system.
7. **Test a call end to end from off-campus**, on a mobile network, to prove
   TURN works. On-campus testing passes without TURN and tells you nothing.
8. **Run a restore drill** before go-live, not after: `php artisan
   system:backup:drill`. See [DISASTER-RECOVERY.md](DISASTER-RECOVERY.md).

## Reverse proxy and TLS

- Terminate TLS at the proxy; set `FORCE_HTTPS=true` and HSTS.
- Set `TRUSTED_PROXIES` to the proxy's address. Skipping this makes every audit
  log record the proxy's IP and every rate limit bucket the whole internet into
  one key.
- `client_max_body_size` must be at least `CHAT_UPLOAD_MAX_FILE_SIZE_KB`, and
  PHP's `upload_max_filesize` and `post_max_size` likewise. The smallest of the
  three wins, and the failure is a confusing 413 rather than a clear message.
- Allow WebSocket upgrade for Supabase and LiveKit endpoints if they are
  proxied.
- Do not cache `/api/*`.

## Health probes

| Path | Checks | Use for |
| --- | --- | --- |
| `GET /live` | Process is answering | Liveness probe — restart on failure |
| `GET /health` | Database, cache, queue, free disk vs `HEALTH_MIN_DISK_FREE_PERCENT` | Readiness probe — stop routing traffic on failure |
| `GET /api/health` | Same as `/live` | API-prefixed alias |
| `GET /api/ready` | Same as `/health` | API-prefixed alias |

Point a liveness probe at `/health` and a full outage looks like a crash loop,
because a readiness failure will restart a perfectly healthy container.

## Upgrading a running deployment

```bash
php artisan down --retry=60
git pull && git submodule update --init --recursive
composer install --no-dev --optimize-autoloader
php artisan migrate --force
php artisan config:cache && php artisan route:cache && php artisan view:cache
php artisan queue:restart          # workers hold old code in memory until told
php artisan up
```

`queue:restart` matters: a running worker keeps the previous release's classes
loaded indefinitely, so new jobs run old code.

Rebuild and redeploy the frontend separately. Changing any `VITE_*` value
requires a rebuild, not a restart.

## Rolling back

1. `php artisan down`.
2. Deploy the previous image or check out the previous tag.
3. **Only roll back the database if the release's migrations were reversible
   and you have tested the `down()` path.** Most are not. Restoring from the
   last backup is usually safer than a speculative `migrate:rollback`.
4. `php artisan config:cache`, `php artisan queue:restart`, `php artisan up`.

Because the two applications deploy independently, a frontend built against a
newer API will call endpoints the rolled-back API does not have. Roll both back
together.
