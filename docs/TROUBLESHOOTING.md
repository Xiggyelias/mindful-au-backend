# Troubleshooting

Symptom, cause, fix. Ordered by how often each turns up.

Before anything else: `GET /health` (dependencies) and `GET /live` (process),
then `storage/logs/laravel.log`, then the browser console and network tab.

## Contents

- [Deployment and configuration](#deployment-and-configuration)
- [Sign-in](#sign-in)
- [Consent and 2FA loops](#consent-and-2fa-loops)
- [Chat and messaging](#chat-and-messaging)
- [Calls](#calls)
- [The spatial lounge](#the-spatial-lounge)
- [Attachments](#attachments)
- [AI features](#ai-features)
- [Performance](#performance)
- [Development environment](#development-environment)

## Deployment and configuration

**The site loads but every API call goes to the wrong host, or to `localhost`.**

`VITE_API_URL` was set as a runtime environment variable. Vite inlines `VITE_*`
at build time, so the bundle was built without it. Pass it as a Docker **build
argument** and rebuild. Confirm with:

```bash
grep -o 'https://[a-z0-9.-]*/api' dist/assets/*.js | head
```

**A configuration change had no effect.**

After `php artisan config:cache`, Laravel ignores `.env` entirely. Re-run
`php artisan config:cache` after every change. If a value is read with `env()`
outside a config file it returns `null` once cached — that is a bug, and
`config/health.php` carries a comment about exactly this.

**Everything 404s except the home page, but only after a refresh.**

The SPA fallback is missing from the web server. Use
`deploy/nginx/default.conf`.

**Audit logs and rate limits all show the same IP address.**

`TRUSTED_PROXIES` is not set, so Laravel sees the reverse proxy for every
request. This also means one user can exhaust everyone's rate limit. Set it and
confirm real client IPs appear in `login_logs`.

**Nothing queued ever runs.**

No worker, or `QUEUE_CONNECTION=sync`. Check the `queue` container; run
`php artisan queue:failed`.

**Scheduled jobs never run.**

No scheduler process, or the task is gated: backups, verification and the drill
all require the `auto_backup` system setting, which defaults to **off**.

**Migrations did not run but the container is healthy.**

`docker-entrypoint.sh` runs `migrate --force ... || true`, so an unreachable
database at boot does not stop the container. Check `php artisan
migrate:status`.

## Sign-in

**A student cannot sign in with Google.**

In order: is the address on a domain in `INSTITUTION_EMAIL_DOMAINS`? Does
`GOOGLE_REDIRECT_URL` match the Google console **exactly**, including protocol
and trailing slash? Is `AUTH_AUTO_PROVISION_STUDENTS` on, if this is a first
sign-in? `login_logs.failure_reason` usually names it.

**A counsellor signs in and can do nothing.**

Their role is unapproved. Admin → Counsellors → Approve, or
`POST /api/users/counselors/{id}/approve`. Also confirm their address is in
`institution_accounts`.

**`401` immediately after a successful sign-in.**

Either `SANCTUM_TOKEN_EXPIRATION` is very short, or `session_timeout` is on
with a small `ADMIN_SESSION_TIMEOUT_MINUTES` and the clock is skewed. Check
`personal_access_tokens.last_activity_at`.

**Sign-in works, then a later request 401s on a different device.**

Expected if someone used "sign out other devices". Check
`personal_access_tokens` for that user.

**Repeated `429` on login.**

The `auth-login` limiter keys on IP **and** email. On a shared campus NAT with
`TRUSTED_PROXIES` unset, everyone shares one bucket — fix the proxy
configuration rather than raising the limit.

## Consent and 2FA loops

**Every user is bounced to the consent gate and nothing is listed.**

`legal_documents` has no row with `is_current = 1`. Seed them:
`php artisan db:seed --force`. This is the usual symptom of a restore or a
fresh install that skipped seeding.

**A user who already accepted is gated again.**

A new document version was published with `requires_reconsent = 1`. That is the
intended behaviour. Check `legal_acceptances.superseded_at`.

**A counsellor is stuck on the 2FA screen.**

`RequireCounselorTwoFactor` clears per **token**, not per user, so each new
device needs it again. If they cannot complete it, check
`user_two_factor_methods` for an enrolled, verified method. If `APP_KEY` has
been rotated since enrolment, the stored secret cannot be decrypted and they
must re-enrol.

**`403` with `code: legal_consent_required` on an API call that should be
public.**

The route was placed inside the authenticated group by mistake.

## Chat and messaging

**Messages send but the other side sees nothing until refresh.**

Supabase Realtime. Check `VITE_SUPABASE_URL` and
`VITE_SUPABASE_PUBLISHABLE_KEY` in the **built bundle**, the project's status,
and that the proxy allows WebSocket upgrade.

**The other participant always shows offline.**

Presence is driven by `last_seen_at` and the
`CHAT_PARTICIPANT_ONLINE_WINDOW_MINUTES` window, refreshed by
`POST /api/me/presence`. If the presence limiter is returning `429`, the
heartbeat is being dropped.

**Typing indicator never appears.**

Realtime again, or `messages-write` throttling the typing endpoint.

**A message shows the wrong sender name after an identity reveal.**

It should not — `messages` keeps `sender_name_snapshot` and
`sent_as_anonymous` precisely so a message keeps the identity it was sent
under. A report showing otherwise is joining through to `profiles.full_name`
instead of using the snapshot.

**Unsend does nothing.**

Outside the `CHAT_DELETE_FOR_EVERYONE_MINUTES` window (default 15).

## Calls

**The call never rings on the other side.**

Supabase Realtime carries ringing. Also check that the recipient has the
incoming-call poll running (`GET /api/counselor/incoming-calls` or
`/api/student/incoming-calls`) and is not being rate limited.

**Calls connect on campus but fail from home or mobile.**

No TURN, or TURN credentials wrong. STUN alone cannot traverse symmetric NAT,
which is most mobile carriers. Set `VITE_WEBRTC_TURN_URLS`,
`VITE_WEBRTC_TURN_USERNAME`, `VITE_WEBRTC_TURN_CREDENTIAL` and rebuild. **Test
from a mobile network** — on-campus testing passes without TURN and proves
nothing.

**Camera or microphone permission is refused by the browser itself.**

`SECURITY_PERMISSIONS_POLICY` is too strict; it must still allow `camera` and
`microphone` on the application's own origin. Also, browsers only grant these
on HTTPS (or `localhost`).

**One-way audio.**

Usually asymmetric NAT with TURN only configured on one side — both clients
need it, and both are built from the same bundle, so check the built values.

## The spatial lounge

**The counsellor sees their student standing in the meadow before the student
has joined.**

Fixed. The partner's profile is no longer seeded into the participant list on
load; it is applied when they actually arrive. If this reappears, look for a
reintroduced `upsertRemoteParticipant` call in `connectSessionLounge`.

**A student gets `409` with `code: lounge_not_open`.**

Working as intended: the counsellor has not invited them, or the student
declined and the invitation was cleared. The counsellor invites from the lounge
panel; the invitation lands in the session chat.

**The counsellor's panel still says "declined" after they invite again.**

A fresh invitation clears `spatial_lounge_declined_{id}`. If it persists, the
status poll is failing — check `GET /api/sessions/{id}/spatial-lounge/status`.

**Audio does not attenuate with distance.**

Identity mismatch. Presence, broadcast moves and audio-node keys must all use
`LiveKitService::loungeIdentity(userId, role)`. When they diverge, attenuation
stops silently.

**The lounge will not connect at all.**

`LIVEKIT_URL`, `LIVEKIT_API_KEY`, `LIVEKIT_API_SECRET`. A `wss://` URL must be
reachable from the browser, not only from the server.

## Attachments

**Every upload fails with an opaque error.**

`CHAT_UPLOAD_DISK=s3` with empty AWS credentials. Either configure S3 fully or
set it back to `local`. This is the single most common upload failure in this
system.

**Large files fail; small ones work.**

The smallest of three limits wins: `CHAT_UPLOAD_MAX_FILE_SIZE_KB`, nginx's
`client_max_body_size`, and PHP's `upload_max_filesize` / `post_max_size`.
Raise all three.

**A file type is rejected.**

The allow-list is in `config/chat.php`, not in the environment.

**An attachment link works for a while then 403s.**

Signed URLs expire after `CHAT_UPLOAD_SIGNED_URL_MINUTES`. Re-open the message
to get a fresh one. Note that until it expires, **anyone** holding that URL can
read the file.

**Messages reference files that are not there.**

A database restore without an attachment restore. See
[DISASTER-RECOVERY.md](DISASTER-RECOVERY.md#what-must-survive).

## AI features

**AI chat returns an error.**

Provider key missing, out of quota, or the model name is wrong. Check
`OPENROUTER_API_KEY` / `GEMINI_API_KEY` and the model variables.

**AI responses time out.**

`AI_PROVIDER_TIMEOUT_SECONDS` and `AI_PROVIDER_CONNECT_TIMEOUT_SECONDS`. Keep
them low — a user is waiting — and let the failure be quick and clear.

**`429` from AI endpoints.**

`ai-chat` is 20/min and `ai-read` 60/min per user. These are cost controls as
much as abuse controls.

**AI analysis never produces a result.**

It is queued. Check the worker and `queue:failed`.

## Performance

**Everything is slow.**

In order: queue depth, slow query log (`DB_SLOW_QUERY_MS`), disk free, and
whether `CACHE_STORE` is `file` on a multi-container deployment.

**The chat list is slow.**

`CHAT_LIST_SLOW_LOG_MS` logs it specifically.
`SESSIONS_LIGHTWEIGHT_CACHE_SECONDS` and
`COUNSELORS_LIGHTWEIGHT_CACHE_SECONDS` cache the hot list endpoints.

**Slow and getting slower over months.**

`data_access_logs`. It gains a row per protected request. See
[OPERATIONS.md](OPERATIONS.md#log-and-table-growth).

**Writes block each other under load.**

`DB_CONNECTION=sqlite` in production. SQLite serialises writes. Move to MySQL
or PostgreSQL.

## Development environment

**The frontend calls the wrong API locally.**

Vite precedence: `.env.development.local` > `.env.local` > `.env.development` >
`.env`. A forgotten `.env.development.local` silently wins. Also check nothing
else has taken port 8000 — `curl http://127.0.0.1:8000/` should answer as the
Laravel app, not something else.

**`npm run build` passes but the app breaks at runtime with a type error.**

`npm run build` is `vite build`, which does not typecheck. Run
`npx tsc -p tsconfig.app.json --noEmit` separately.

**A pre-existing TypeScript error in the lounge.**

`src/pages/peer/PeerSpatialLounge.tsx` has a known `TS2367`: TypeScript narrows
`pc.signalingState` and does not model `setLocalDescription({type:
"rollback"})` changing it, so a later equality check looks impossible. The
runtime logic is correct.

**Submodule directories are empty after cloning.**

`git submodule update --init --recursive`.

**Local sign-in fails with CORS errors.**

`CORS_ALLOWED_ORIGINS` must include `http://localhost:5173`. If the backend is
not running at all, the browser reports the same CORS failure — check the
backend first.
