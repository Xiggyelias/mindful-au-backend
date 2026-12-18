# Configuration reference

Every environment variable this system reads, what it does, and what it must be
set to in production. Two applications are configured separately: the Laravel
backend (runtime `.env`) and the React frontend (**build-time** `VITE_*`).

> **The single most common deployment mistake.** `VITE_*` variables are inlined
> into the JavaScript bundle when `vite build` runs. Setting them as runtime
> environment variables on the frontend container does nothing at all — the
> bundle has already been built. They must be passed as Docker **build
> arguments**. See [Frontend build-time variables](#frontend-build-time-variables).

> **The second most common one.** After `php artisan config:cache`, Laravel
> stops reading `.env` entirely and `env()` returns `null` outside config files.
> Anything configurable must be read through `config()`, and the cache must be
> rebuilt after every `.env` change.

## Contents

- [Backend — required in every environment](#backend--required-in-every-environment)
- [Backend — database](#backend--database)
- [Backend — cache, queue and session](#backend--cache-queue-and-session)
- [Backend — authentication and identity](#backend--authentication-and-identity)
- [Backend — security headers and transport](#backend--security-headers-and-transport)
- [Backend — rate limits](#backend--rate-limits)
- [Backend — real-time, calls and presence](#backend--real-time-calls-and-presence)
- [Backend — file uploads and chat](#backend--file-uploads-and-chat)
- [Backend — mail and push](#backend--mail-and-push)
- [Backend — AI providers](#backend--ai-providers)
- [Backend — integrations](#backend--integrations)
- [Backend — backup and health](#backend--backup-and-health)
- [Backend — observability](#backend--observability)
- [Frontend build-time variables](#frontend-build-time-variables)
- [Runtime settings held in the database](#runtime-settings-held-in-the-database)
- [Go-live checklist](#go-live-checklist)

## Backend — required in every environment

| Variable | Default | Production value |
| --- | --- | --- |
| `APP_NAME` | `Laravel` | `Mindful AU` |
| `APP_ENV` | `production` | `production` |
| `APP_KEY` | *(none)* | **Required.** Generate once with `php artisan key:generate`. Changing it makes every encrypted column — including 2FA secrets — unreadable. |
| `APP_DEBUG` | `false` | **`false`.** `true` exposes stack traces, environment values and database structure to anyone who triggers an error. |
| `APP_URL` | `http://localhost` | The backend's own public URL, e.g. `https://api.mindful.africau.co.zw`. Used to sign attachment URLs. |
| `APP_FRONTEND_URL` / `FRONTEND_URL` | `null` | The React app's public URL. Used for OAuth redirects and links in email. |
| `APP_TIMEZONE` | `UTC` | Keep `UTC`. Display timezone is a frontend concern (`VITE_DISPLAY_TIMEZONE`). |
| `APP_SCHEDULE_TIMEZONE` | *(app timezone)* | `Africa/Harare`, so the 02:00 backup and 08:00 report run at local times. |
| `API_EXPOSE_ERROR_DETAILS` | `false` | **`false`.** Controls whether `500` responses carry the exception message. |

## Backend — database

| Variable | Default | Notes |
| --- | --- | --- |
| `DB_CONNECTION` | `sqlite` | `mysql` or `pgsql` in production. SQLite is for local development only — it serialises writes and will not survive concurrent counselling sessions. |
| `DB_HOST`, `DB_PORT` | `127.0.0.1` | |
| `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` | | The application user needs DML plus DDL (migrations). It does **not** need `SUPER` or `FILE`. |
| `DATABASE_URL` | *(none)* | Alternative single-string form; overrides the parts above. |
| `DB_SSLMODE` | | Set to `require` when the database is on another host. |
| `MYSQL_ATTR_SSL_CA` | | Path to the CA bundle for TLS to MySQL. |
| `DB_FOREIGN_KEYS` | `true` | Leave on. SQLite enforces foreign keys only when this is set. |
| `PREVENT_LAZY_LOADING` | *(env-dependent)* | Leave on outside production; it surfaces N+1 queries as exceptions during development. |

## Backend — cache, queue and session

| Variable | Default | Production value |
| --- | --- | --- |
| `CACHE_STORE` / `CACHE_DRIVER` | `file` | `redis`. The spatial-lounge invitation state and the typing indicators live in the cache; with `file` on multiple app containers they do not agree with each other. |
| `QUEUE_CONNECTION` | `sync` | `redis` or `database`. On `sync`, AI analysis and email run inside the web request and the user waits for them. |
| `SESSION_DRIVER` | `file` | `redis`. |
| `SESSION_LIFETIME` | `120` | Minutes. |
| `SESSION_SECURE_COOKIE` | *(auto)* | `true` behind HTTPS. |
| `SESSION_SAME_SITE` | `lax` | `lax` is correct for this split-origin setup. |
| `SESSION_DOMAIN` | `null` | Set only if cookies must span subdomains. |
| `REDIS_HOST`, `REDIS_PORT`, `REDIS_PASSWORD` | | Required once anything above is `redis`. |
| `REDIS_PREFIX` | *(app name)* | Give each environment its own prefix, or staging and production will share cache keys. |

## Backend — authentication and identity

| Variable | Default | Notes |
| --- | --- | --- |
| `SANCTUM_TOKEN_EXPIRATION` | `null` | Minutes until an API token expires. `null` means never — set a value. |
| `SANCTUM_STATEFUL_DOMAINS` | | Only needed for cookie-based SPA auth; this deployment uses bearer tokens. |
| `ADMIN_SESSION_TIMEOUT_MINUTES` | `30` | Idle timeout enforced by `EnforceSessionTimeout`, **only when the `session_timeout` system setting is on**. |
| `GOOGLE_CLIENT_ID` | | **Required.** Students sign in with Google only. |
| `GOOGLE_CLIENT_SECRET` | | **Required.** A secret — never in the repository. |
| `GOOGLE_REDIRECT_URL` | | Must match the authorised redirect URI in the Google Cloud console exactly, protocol and trailing slash included. |
| `OAUTH_LOGIN_TICKET_TTL_SECONDS` | `60` | Lifetime of the one-time ticket that converts a finished Google sign-in into an API token. Keep short. |
| `INSTITUTION_EMAIL_DOMAINS` | | Comma-separated list, e.g. `africau.edu,students.africau.edu`. Decides which Google accounts are the university's. |
| `AUTH_REQUIRE_GOOGLE_FOR_STUDENTS` | `true` | Keep `true`. `false` lets students hold passwords in this system. |
| `AUTH_REQUIRE_GOOGLE_FOR_STUDENT_STAFF` | | Same rule for staff who are also students. |
| `AUTH_AUTO_PROVISION_STUDENTS` | | Whether a university Google account that has never signed in is created on first sign-in. |
| `ANONYMOUS_SESSION_TTL_HOURS` | | How long an anonymous counselling session stays reachable. |
| `JWT_*` | | Present from a package in `composer.json`. The application authenticates with Sanctum; these are unused. |

## Backend — security headers and transport

| Variable | Default | Production value |
| --- | --- | --- |
| `FORCE_HTTPS` | `false` | `true`. |
| `TRUSTED_PROXIES` | | **Required behind a reverse proxy.** Without it Laravel sees the proxy's IP for every request, so rate limits and audit logs record the proxy instead of the user. |
| `SECURITY_FORCE_HSTS` | | `true`. |
| `SECURITY_HSTS_MAX_AGE` | | `31536000`. |
| `SECURITY_HSTS_INCLUDE_SUBDOMAINS`, `SECURITY_HSTS_PRELOAD` | | Set deliberately — preload is hard to reverse. |
| `SECURITY_X_FRAME_OPTIONS` | `DENY` | Keep `DENY`; counselling screens must not be frameable. |
| `SECURITY_REFERRER_POLICY` | | `strict-origin-when-cross-origin` or stricter. |
| `SECURITY_PERMISSIONS_POLICY` | | Must still permit `camera` and `microphone` on own origin, or video calls break. |
| `CORS_ALLOWED_ORIGINS` | | The frontend origin(s), comma-separated. **Never `*`.** |
| `CORS_SUPPORTS_CREDENTIALS` | | `false` for bearer-token auth. |

## Backend — rate limits

All per minute. The code enforces a floor on each, shown in brackets, so a
value below the floor is raised rather than honoured.

| Variable | Default | Floor | Keyed by |
| --- | --- | --- | --- |
| `API_RATE_LIMIT_AUTH_PER_MINUTE` | | | user id |
| `API_RATE_LIMIT_GUEST_PER_MINUTE` | | | IP |
| `AUTH_LOGIN_RATE_LIMIT_PER_MINUTE` | | | IP + email |
| `AUTH_REGISTER_RATE_LIMIT_PER_MINUTE` | `5` | 1 | IP |
| `OAUTH_TICKET_EXCHANGE_RATE_LIMIT_PER_MINUTE` | `30` | 5 | ticket hash |
| `MESSAGES_READ_RATE_LIMIT_PER_MINUTE` | `120` | 30 | user id |
| `MESSAGES_WRITE_RATE_LIMIT_PER_MINUTE` | `60` | 10 | user id |
| `SESSION_TOUCH_RATE_LIMIT_PER_MINUTE` | `120` | 30 | user + session |
| `PRESENCE_RATE_LIMIT_PER_MINUTE` | `30` | 10 | user id |
| `AI_CHAT_RATE_LIMIT_PER_MINUTE` | `20` | 5 | user id |
| `AI_READ_RATE_LIMIT_PER_MINUTE` | `60` | 10 | user id |
| `DIAGNOSTICS_SUBMIT_RATE_LIMIT_PER_MINUTE` | `20` | 5 | user id |

In the `testing` environment every limit is raised to 100000 so the test suite
does not produce flaky `429`s. That substitution is environment-gated and does
not apply in production.

## Backend — real-time, calls and presence

| Variable | Default | Notes |
| --- | --- | --- |
| `SUPABASE_URL` | | **Required.** Supabase Realtime carries presence, typing and call signalling. |
| `SUPABASE_ANON_KEY` | | Public key; also needed by the frontend build. |
| `SUPABASE_SERVICE_KEY` | | **Secret.** Server-side only. Never expose to the browser. |
| `SUPABASE_REALTIME_TIMEOUT_SECONDS` | | |
| `LIVEKIT_URL` | | **Required** for group audio and the spatial lounge, e.g. `wss://...`. |
| `LIVEKIT_API_KEY`, `LIVEKIT_API_SECRET` | | **Secret.** Used to mint room tokens. |
| `LIVEKIT_TOKEN_TTL_SECONDS` | | Keep short — a token is a key to a private room. |
| `COUNSELOR_ONLINE_WINDOW_MINUTES` | | How recently a counsellor must have been seen to count as online. |
| `CHAT_PARTICIPANT_ONLINE_WINDOW_MINUTES` | | Same, for chat participants. |
| `ANONYMOUS_SESSION_ACTIVITY_TOUCH_SECONDS` | | Throttles activity stamping on anonymous sessions. |
| `SESSION_TOUCH_THROTTLE_SECONDS` | | Throttles session activity writes. |
| `APPOINTMENT_BOOKING_LOCK_TTL_SECONDS` | | Lock that stops two students taking one slot. |
| `APPOINTMENT_BOOKING_LOCK_WAIT_SECONDS` | | How long a booking waits for that lock. |

## Backend — file uploads and chat

| Variable | Default | Notes |
| --- | --- | --- |
| `CHAT_UPLOAD_DISK` | `local` | **The known footgun.** Setting this to `s3` with empty AWS credentials breaks every upload with an opaque error. Either configure S3 fully or leave it `local`. |
| `CHAT_UPLOAD_DIRECTORY` | `uploads/chat_files` | |
| `CHAT_UPLOAD_MAX_FILE_SIZE_KB` | `5120` | Floor 256. Must be ≤ the web server's own body limit (`client_max_body_size` in nginx, `upload_max_filesize` in PHP) or large files fail before reaching Laravel. |
| `CHAT_UPLOAD_SIGNED_URL_MINUTES` | `1440` | Floor 30. Attachment URLs are signed, not token-authenticated: anyone holding the URL can read the file until it expires. |
| `CHAT_DELETE_FOR_EVERYONE_MINUTES` | `15` | Window in which a sender may unsend. |
| `FILESYSTEM_DISK` | `local` | |
| `AWS_*` | | Only when a disk is `s3`. `AWS_SECRET_ACCESS_KEY` is a secret. |

Allowed attachment types are fixed in `config/chat.php`, not by environment:
`jpg jpeg png gif pdf docx txt mp3 wav webm ogg m4a aac`.

## Backend — mail and push

| Variable | Default | Notes |
| --- | --- | --- |
| `MAIL_MAILER` | `log` | `smtp` in production, or nothing is ever sent. |
| `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_ENCRYPTION` | | |
| `MAIL_FROM_ADDRESS`, `MAIL_FROM_NAME` | | A university address. |
| `EMAIL_NOTIFICATIONS_ENABLED` | | Master switch for notification email. |
| `EMAIL_NOTIFICATIONS_PRIVACY_SAFE` | | **Keep on.** Strips clinical detail from email bodies, so an intercepted or mis-delivered message does not disclose counselling content. |
| `WEB_PUSH_ENABLED` | | |
| `VAPID_PUBLIC_KEY`, `VAPID_PRIVATE_KEY`, `VAPID_SUBJECT` | | Generate once. The private key is a secret; the public key is also needed by the browser. |

## Backend — AI providers

| Variable | Notes |
| --- | --- |
| `OPENROUTER_API_KEY` | **Secret.** |
| `OPENROUTER_BASE_URL` | |
| `OPENROUTER_CHAT_MODEL`, `OPENROUTER_CORE_MODEL`, `OPENROUTER_SPEED_MODEL`, `OPENROUTER_HEAVY_ANALYSIS_MODEL` | Model chosen per workload. |
| `OPENROUTER_SITE_URL`, `OPENROUTER_SITE_NAME` | Attribution headers. |
| `GEMINI_API_KEY`, `GEMINI_MODEL` | **Secret.** Alternative provider. |
| `ECOBOT_ENDPOINT`, `ECOBOT_API_KEY` | The ML wellness-scoring service. See [ml-integration.md](ml-integration.md). |
| `AI_EXTERNAL_DIAGNOSTICS_ENABLED` | Whether assessment text may be sent to an external provider at all. **This is a data-protection decision, not a technical one** — it must match what the AI Processing Notice tells users. |
| `AI_PROVIDER_TIMEOUT_SECONDS`, `AI_PROVIDER_CONNECT_TIMEOUT_SECONDS` | Keep low; a user is waiting. |
| `AI_ADMIN_ML_STUDENT_LIMIT` | Caps how many students one admin ML query may span. |

## Backend — integrations

| Variable | Notes |
| --- | --- |
| `ACADEMIC_RISK_WEBHOOK_SECRET` | **Secret.** The academic-risk webhook is not token-authenticated — this HMAC secret is the only thing standing between the internet and injected risk events. |

## Backend — backup and health

| Variable | Default | Notes |
| --- | --- | --- |
| `AUTO_BACKUP_ENCRYPT` | `true` | Keep on. A counselling database backup is the most sensitive file the university will hold. |
| `AUTO_BACKUP_RETENTION_DAYS` | | Must be a deliberate decision, documented in the retention schedule. |
| `AUTO_BACKUP_MAX_ROWS` | | Safety cap on export size. |
| `HEALTH_MIN_DISK_FREE_PERCENT` | `5` | Below this, `/api/ready` reports unhealthy. |
| `HEALTH_DISK_CACHE_SECONDS` | `15` | |

Automated backup, verification and the weekly restore drill only run when the
`auto_backup` **system setting** is on — see below.

## Backend — observability

| Variable | Default | Notes |
| --- | --- | --- |
| `LOG_CHANNEL` | `stack` | |
| `LOG_LEVEL` | `debug` | `warning` or `error` in production. `debug` writes request detail that may include personal data. |
| `SLOW_REQUEST_LOG_MS` | | Threshold for `LogSlowHttpRequests`. |
| `DB_SLOW_QUERY_MS` | | Threshold for slow-query logging. |
| `CHAT_LIST_SLOW_LOG_MS` | | Threshold specific to the chat list query. |
| `LOG_SLACK_WEBHOOK_URL` | | **Do not point this at a channel where counselling content could land.** |
| `SESSIONS_LIGHTWEIGHT_CACHE_SECONDS`, `COUNSELORS_LIGHTWEIGHT_CACHE_SECONDS` | | Short caches on hot list endpoints. |
| `CHAT_LEGACY_BROADCAST` | | Legacy broadcast path; leave off unless diagnosing an old client. |

## Frontend build-time variables

Set these as **build arguments**, not runtime environment. See
`mindful-au-frontend/Dockerfile` and `deploy/DOKPLOY.md`.

| Variable | Notes |
| --- | --- |
| `VITE_API_URL` | **Required.** Full base URL including `/api`, e.g. `https://api.mindful.africau.co.zw/api`. The commonest cause of a blank, working-looking app is this pointing somewhere else. |
| `VITE_API_TIMEOUT_MS` | Axios timeout. |
| `VITE_SUPABASE_URL` | **Required** for presence, typing and ringing. |
| `VITE_SUPABASE_PUBLISHABLE_KEY` | The anon/publishable key — never the service key. |
| `VITE_INSTITUTION_NAME` | `Africa University`. |
| `VITE_INSTITUTION_EMAIL_DOMAIN` | Shown on sign-in screens. |
| `VITE_DISPLAY_TIMEZONE` | `Africa/Harare`. Times are stored UTC and displayed in this zone. |
| `VITE_CRISIS_HOTLINE_NAME`, `VITE_CRISIS_HOTLINE_LABEL`, `VITE_CRISIS_HOTLINE_TEL`, `VITE_CRISIS_HOTLINE_CTA` | **Verify before go-live.** These render on the crisis screen a student in distress sees. A wrong number here is the most consequential misconfiguration in the system. |
| `VITE_COUNSELOR_PHONE` | Fallback contact number. |
| `VITE_WEBRTC_STUN_URLS` | STUN servers for direct calls. |
| `VITE_WEBRTC_TURN_URLS`, `VITE_WEBRTC_TURN_USERNAME`, `VITE_WEBRTC_TURN_CREDENTIAL` | **Required in practice.** Without TURN, calls fail for anyone behind a restrictive NAT — which includes most campus and mobile networks. |
| `VITE_WEBRTC_ICE_SERVERS` | JSON override for the whole ICE configuration. |
| `VITE_ENABLE_SERVICE_WORKER` | Controls PWA/service-worker registration. |
| `VITE_WEBRTC_DEBUG`, `VITE_CALL_SIGNAL_DEBUG`, `VITE_DEBUG_WEB_PUSH` | **Off in production.** They log signalling detail to the browser console. |

## Runtime settings held in the database

Some behaviour is an administrator's decision, not a deployment's, and lives in
the `system_settings` table (Admin → Settings). These are read at runtime and
need no redeploy.

| Key | Effect |
| --- | --- |
| `auto_backup` | Gates the nightly backup, the nightly verification and the weekly restore drill. **If this is off, there are no backups, whatever the environment says.** |
| `daily_reports` | Gates the 08:00 administrative summary email. |
| `session_timeout` | Gates idle-session enforcement. With this off, `ADMIN_SESSION_TIMEOUT_MINUTES` has no effect. |
| `panic_alerts` | Whether panic-button presses raise alerts. |
| `crisis_hotline` | The hotline number used server-side. Keep it consistent with the frontend's `VITE_CRISIS_HOTLINE_TEL`. |

## Go-live checklist

Configuration items that are wrong by default and must be changed:

- [ ] `APP_DEBUG=false` and `API_EXPOSE_ERROR_DETAILS=false`.
- [ ] `APP_KEY` generated, and backed up somewhere the database backup is not.
- [ ] `DB_CONNECTION` is MySQL or PostgreSQL, not SQLite.
- [ ] `CACHE_STORE`, `QUEUE_CONNECTION` and `SESSION_DRIVER` are `redis`, and a queue worker is actually running.
- [ ] `TRUSTED_PROXIES` set, verified by checking that `login_logs.ip_address` shows real client IPs.
- [ ] `CORS_ALLOWED_ORIGINS` lists only the real frontend origin.
- [ ] `FORCE_HTTPS=true`, HSTS on.
- [ ] `SANCTUM_TOKEN_EXPIRATION` set to a finite number.
- [ ] Google OAuth client configured and `GOOGLE_REDIRECT_URL` matching the console exactly.
- [ ] `INSTITUTION_EMAIL_DOMAINS` correct for the university's actual domains.
- [ ] LiveKit and Supabase credentials present; TURN configured and tested from off-campus.
- [ ] `MAIL_MAILER` is not `log`.
- [ ] `EMAIL_NOTIFICATIONS_PRIVACY_SAFE` on.
- [ ] `LOG_LEVEL` at `warning` or above.
- [ ] `CHAT_UPLOAD_DISK` consistent with whether S3 is actually configured.
- [ ] Crisis hotline number verified by dialling it.
- [ ] `auto_backup` **on** in Admin → Settings, and a restore drill actually performed.
- [ ] Every `VITE_*` value passed as a build argument and confirmed in the built bundle, not just in the compose file.
