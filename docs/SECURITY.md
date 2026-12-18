# Security

How the Mindful AU system authenticates people, decides what they may do,
protects counselling data in transit and at rest, and records who did what.
Written for whoever is responsible for the system after handover — the controls
described here are the ones that must keep working, not aspirations.

## Contents

- [Threat model in brief](#threat-model-in-brief)
- [Authentication](#authentication)
- [Two-factor authentication](#two-factor-authentication)
- [Authorisation](#authorisation)
- [The request pipeline](#the-request-pipeline)
- [Rate limiting](#rate-limiting)
- [Transport and headers](#transport-and-headers)
- [Data at rest](#data-at-rest)
- [File attachments](#file-attachments)
- [Real-time and calls](#real-time-and-calls)
- [Audit trail](#audit-trail)
- [Secrets](#secrets)
- [Known limitations](#known-limitations)
- [Incident response](#incident-response)
- [Periodic security tasks](#periodic-security-tasks)

## Threat model in brief

The system holds counselling records for university students. The realistic
threats, in the order they matter:

1. **A member of staff reading records they have no clinical reason to read.**
   The system cannot prevent this outright — counsellors must be able to read
   their students' notes — so the control is accountability: every read is
   logged to `data_access_logs` with the user, path and record.
2. **De-anonymisation of a student who chose to be anonymous.** Anonymity is
   per-row, and a careless join or export breaks it. See
   [DATA-PROTECTION.md](DATA-PROTECTION.md).
3. **Credential compromise of a staff account**, which would expose many
   students at once. Mitigated by mandatory 2FA for counsellors and peer
   counsellors, device-bound tokens and idle timeout.
4. **Disclosure of a database backup.** Backups are encrypted; the key must not
   live beside them.
5. **An unauthenticated party reaching a private space** — for example walking
   into a counsellor's spatial lounge with a kept URL. Server-side gates, not
   UI gates, are what prevent this.
6. **Content exfiltration through notification email**, which is why
   `EMAIL_NOTIFICATIONS_PRIVACY_SAFE` exists.

## Authentication

**Students sign in with Google only.** There is no student password in this
system. `AUTH_REQUIRE_GOOGLE_FOR_STUDENTS` enforces it and should stay on: it
means a stolen password from another service cannot be replayed here, and
account recovery is the university's existing Google process rather than
something this system has to implement.

The Google flow is:

1. Browser hits `GET /api/auth/google` → redirect to Google.
2. Google returns to `GET /api/auth/google/callback`. The backend checks the
   email against `INSTITUTION_EMAIL_DOMAINS`, finds or provisions the user, and
   issues a **single-use login ticket**, stored only as a hash
   (`oauth_login_tickets.ticket_hash`) and valid for
   `OAUTH_LOGIN_TICKET_TTL_SECONDS`.
3. The frontend exchanges that ticket at `POST /api/auth/google/exchange-ticket`
   for a Sanctum bearer token.

The ticket exists so that the API token is never placed in a URL, where it
would be written to browser history, proxy logs and the `Referer` header.

**Staff sign in with a password** at `POST /api/login` — counsellors, peer
counsellors and administrators. Passwords are bcrypt-hashed by Laravel. Login
attempts are throttled per IP *and* per email address, so a single account
cannot be ground down from many addresses nor many accounts from one.

Every attempt, successful or not, is written to `login_logs` with method, IP,
user agent and failure reason.

**Tokens** are Laravel Sanctum personal access tokens, extended in this system
with `device_id`, `device_name`, `ip_address`, `user_agent`,
`last_activity_at` and `two_factor_passed_at`. That is what makes the
"signed-in devices" screen possible, and what lets a user revoke one device
(`DELETE /api/auth/sessions/{sessionId}`) or all others
(`POST /api/auth/sessions/logout-others`) without changing their password.

Set `SANCTUM_TOKEN_EXPIRATION`. It defaults to `null`, which means tokens never
expire.

## Two-factor authentication

`RequireCounselorTwoFactor` sits on every protected route. A counsellor or peer
counsellor whose **token** has no `two_factor_passed_at` is refused with `403`
and `code: two_factor_required`, and the frontend routes them to `/counselor/2fa`
or `/peer/2fa`.

Two properties are worth noting:

- 2FA is cleared **per token**, not per user. Signing in on a new device
  requires passing 2FA again on that device.
- Secrets and recovery codes are stored encrypted in
  `user_two_factor_methods` (`secret_encrypted`, `recovery_codes_encrypted`),
  using `APP_KEY`. **Losing `APP_KEY` makes every enrolled second factor
  unrecoverable.**

Enrolment is `POST /api/auth/2fa/setup`, verification `POST /api/auth/2fa/verify`,
state `GET /api/auth/2fa/status`.

## Authorisation

Three layers, each needed:

**1. Role.** `user_roles` holds the roles a user has, each with an `approved`
flag. An unapproved staff role grants nothing — a counsellor who registers can
sign in and do nothing until an administrator approves them
(`POST /api/users/counselors/{id}/approve`). `institution_accounts` is the
allow-list of which university email addresses may hold which role at all.

**2. Route middleware.** `AdminMiddleware`, `CounselorMiddleware`,
`StudentMiddleware` and `RoleMiddleware:<roles>` gate whole route groups. The
full matrix is in [ACCESS-CONTROL.md](ACCESS-CONTROL.md).

**3. Ownership inside the controller.** Role alone is not enough: a counsellor
may read *their* students' sessions, not every session. Controllers scope
queries to the caller. This is the layer that protects one student from
another, and it cannot be moved into middleware.

Where a UI gate exists, assume it is cosmetic and check the server too. The
spatial-lounge join is the worked example: the student's token endpoint refuses
with `409 lounge_not_open` unless the counsellor has an invitation standing, so
a kept or guessed URL does not get anyone into a private room even though the
button is also hidden.

## The request pipeline

Every protected request runs, in order:

| Order | Middleware | Failure |
| --- | --- | --- |
| 1 | `Authenticate:sanctum` | `401` |
| 2 | `TrackDeviceSession` | — (records device, IP, activity) |
| 3 | `EnforceSessionTimeout` | `401` after idle > `ADMIN_SESSION_TIMEOUT_MINUTES`, **only if the `session_timeout` system setting is on** |
| 4 | `AuditAdminActions` | — (writes `activity_logs`) |
| 5 | `AuditDataAccess` | — (writes `data_access_logs`) |
| 6 | `RequireCounselorTwoFactor` | `403 two_factor_required` |
| 7 | `RequireLegalConsent` | `403 legal_consent_required` |
| 8 | Role middleware, where present | `403` |

Globally, outside this chain: `ForceHttps`, `SecurityHeaders`, `TrustProxies`,
`HandleCors`, `LogSlowHttpRequests`.

Note that step 3 is **off unless an administrator enables it**. Verify it is on.

## Rate limiting

Named limiters, applied per route. Values and their environment variables are in
[CONFIGURATION.md](CONFIGURATION.md#backend--rate-limits).

| Limiter | Keyed by | Why that key |
| --- | --- | --- |
| `auth-login` | IP **+** email | Blocks both password spraying and credential stuffing. |
| `auth-register` | IP | |
| `oauth-ticket-exchange` | ticket hash | A ticket cannot be brute-forced by repeated exchange. |
| `messages-read` / `messages-write` | user id | |
| `session-touch` | user + session id | Keeps one chatty tab from exhausting a user's whole budget. |
| `presence` | user id | |
| `ai-chat` / `ai-read` | user id | Also a cost control — these calls are billed per token. |
| `diagnostics-submit` | user id | |
| `api` | user id, or IP when unauthenticated | Default. |

In the `testing` environment all limits are raised to 100000. That is
environment-gated; confirm `APP_ENV` is `production` in production, or there is
effectively no rate limiting.

## Transport and headers

- `FORCE_HTTPS=true` and HSTS via `SECURITY_FORCE_HSTS` / `SECURITY_HSTS_MAX_AGE`.
- `SECURITY_X_FRAME_OPTIONS=DENY` — counselling screens must not be embeddable.
- `SECURITY_REFERRER_POLICY` at `strict-origin-when-cross-origin` or stricter,
  so paths containing record identifiers are not leaked to third parties.
- `SECURITY_PERMISSIONS_POLICY` must still allow `camera` and `microphone` on
  the application's own origin, or video calls silently fail.
- `CORS_ALLOWED_ORIGINS` names the frontend origin explicitly. Never `*`.
- `TRUSTED_PROXIES` **must** be set behind a reverse proxy. Without it, every
  audit log row and every rate-limit bucket records the proxy's IP, which
  defeats both.

## Data at rest

| Data | Protection |
| --- | --- |
| Staff passwords | bcrypt |
| 2FA secrets, recovery codes | Encrypted with `APP_KEY` |
| API tokens | Stored hashed |
| OAuth login tickets | Stored hashed, single-use, short TTL |
| Counselling messages and notes | **Plaintext in the database.** Protected by database access control, disk encryption and encrypted backups — not by application-level encryption. |
| Backups | Encrypted when `AUTO_BACKUP_ENCRYPT=true`, with a SHA-256 checksum recorded per run |

That counselling content is not encrypted at the column level is a deliberate
trade-off — searching, reporting and clinical review all need plaintext — but
it means **database access is equivalent to clinical access**. Database
credentials should be held by as few people as the university can manage, and
the disk should be encrypted.

## File attachments

Attachments are authorised by **signed URL**, not by bearer token:
`GET /api/chat/files/{chatFile}/content` runs `ValidateSignature` and no
authentication. The consequences:

- Anyone holding the URL can read the file until the signature expires.
- The lifetime is `CHAT_UPLOAD_SIGNED_URL_MINUTES`, floor 30, default **1440
  (24 hours)**. Consider lowering it.
- Pasting such a URL into a ticket, an email or a chat with a vendor discloses
  the file. Treat attachment URLs as the file itself.

Uploads are restricted by extension and MIME type in `config/chat.php` and by
size via `CHAT_UPLOAD_MAX_FILE_SIZE_KB`. Files are **not** virus-scanned; a
counsellor opening a student's upload is trusting the student's device.

## Real-time and calls

- **Supabase Realtime** carries presence, typing indicators and call ringing.
  The browser uses the publishable/anon key; `SUPABASE_SERVICE_KEY` is
  server-side only and must never reach a build argument.
- **LiveKit** carries group audio and the spatial lounge. Room tokens are minted
  server-side from `LIVEKIT_API_SECRET`, scoped to one room and one identity,
  and expire after `LIVEKIT_TOKEN_TTL_SECONDS`. A room token is a key to a
  private conversation — keep the TTL short.
- **WebRTC** media is DTLS-SRTP encrypted end to end between participants.
  TURN relays encrypted media and cannot read it, but it does see who is
  talking to whom and when.
- The canonical identity for a lounge participant is
  `LiveKitService::loungeIdentity(userId, role)`. Presence, broadcast and audio
  nodes must all agree with it; when they diverge, spatial attenuation fails
  silently rather than loudly.

## Audit trail

| Table | Written by | Holds |
| --- | --- | --- |
| `data_access_logs` | `AuditDataAccess` on every protected request | user, method, path, status, resource type and id, IP, user agent |
| `activity_logs` | `AuditAdminActions` | privileged actions with description and metadata |
| `login_logs` | auth controllers | every sign-in attempt, method, success, failure reason |
| `legal_acceptances` / `legal_declinations` | consent gate | what was agreed or refused, which version, when, from where |
| `backup_runs` | backup commands | each backup, its checksum and verification state |
| `referral_events` | referral controller | what happened to each referral |

Administrators read these at `/admin/logs` (`GET /api/activity-logs`,
`GET /api/data-access-logs`).

**The audit trail is only as good as its retention.** `data_access_logs` grows
by a row per request; if it is trimmed aggressively to save disk, the ability to
answer "who read this student's file" goes with it. Decide the retention period
deliberately and write it down.

## Secrets

Never in the repository, never in a `VITE_*` build argument, never in a log:

`APP_KEY`, `DB_PASSWORD`, `GOOGLE_CLIENT_SECRET`, `SUPABASE_SERVICE_KEY`,
`LIVEKIT_API_SECRET`, `VAPID_PRIVATE_KEY`, `OPENROUTER_API_KEY`,
`GEMINI_API_KEY`, `ECOBOT_API_KEY`, `ACADEMIC_RISK_WEBHOOK_SECRET`,
`MAIL_PASSWORD`, `AWS_SECRET_ACCESS_KEY`, `REDIS_PASSWORD`.

**`APP_KEY` deserves separate handling.** It decrypts the 2FA secrets. Store it
somewhere that is *not* the same place as the database backups — an attacker
with both has everything.

Anything passed to the frontend build is public. `VITE_SUPABASE_PUBLISHABLE_KEY`
is meant to be; a service key in its place would be readable in the bundle by
anyone.

## Known limitations

Stated plainly so nobody discovers them during an incident:

- Counselling content is not encrypted at the column level (see above).
- Attachments are not virus-scanned.
- Attachment signed URLs default to a 24-hour lifetime.
- The academic-risk webhook is protected only by an HMAC secret; there is no IP
  allow-list.
- `EnforceSessionTimeout` and the nightly backup are both gated behind database
  settings that default to off.
- Screen-capture protection is best-effort on web only; see
  [screen-capture-privacy-protection.md](screen-capture-privacy-protection.md).
- There is no automated detection of anomalous staff access patterns — the logs
  record it, but somebody has to look.
- `projects` endpoints from the starter template are still mounted and
  authenticated but serve no product purpose.

## Incident response

**Suspected account compromise**

1. Revoke the user's tokens: `POST /api/auth/sessions/logout-others`, or delete
   their rows from `personal_access_tokens`.
2. For a staff account, remove or unapprove the role in `user_roles` so a
   re-authentication grants nothing.
3. Pull `login_logs` for that user: when, from where, by what method.
4. Pull `data_access_logs` for that user id over the exposure window — this is
   the list of students whose records were reachable, which is what a breach
   notification needs.
5. Reset the password (staff) or have the university reset the Google account
   (students). Re-enrol 2FA.

**Suspected data disclosure**

1. Fix the exposure first — rotate the secret, expire the URL, close the hole.
2. Identify the records from `data_access_logs`.
3. Report to the university's data protection officer. This system cannot make
   that decision; the handover pack assigns it. See
   [HANDOVER.md](HANDOVER.md).

**Secret leaked**

Rotate it, redeploy, then check what it could reach while valid. For `APP_KEY`,
note that rotating it invalidates every encrypted 2FA secret — all staff must
re-enrol.

**Service compromise suspected**

Take the application offline (`php artisan down`) rather than leaving it
serving. A counselling platform in an unknown state is worse than one that is
plainly unavailable.

## Periodic security tasks

| Frequency | Task |
| --- | --- |
| Weekly | Review `activity_logs` for unexpected privileged actions. |
| Weekly | Confirm the backup verification and restore drill ran (`GET /api/backups`). |
| Monthly | Review `user_roles` — remove staff who have left. |
| Monthly | `composer audit` and `npm audit`; patch what they report. |
| Monthly | Spot-check `data_access_logs` for staff reading outside their caseload. |
| Quarterly | Rotate API provider keys. |
| Quarterly | Re-test a restore into a scratch database. |
| Annually | Review the legal documents and whether a new version requires re-consent. |
