# Operations runbook

Day-to-day running of the Mindful AU system: what runs on a schedule, what to
check and how often, and what to do when something is wrong.

This document assumes the system is live and students depend on it. A
counselling platform that is quietly degraded — calls that never ring, a queue
that is not draining — is worse than one that is plainly down, because nobody
escalates it.

## Contents

- [What runs on its own](#what-runs-on-its-own)
- [The operational switches](#the-operational-switches)
- [Routine checks](#routine-checks)
- [Backups](#backups)
- [Queue and workers](#queue-and-workers)
- [Log and table growth](#log-and-table-growth)
- [Common administrative tasks](#common-administrative-tasks)
- [Artisan commands](#artisan-commands)
- [Monitoring](#monitoring)
- [Escalation](#escalation)

## What runs on its own

The Laravel scheduler (`php artisan schedule:work`, or the `scheduler`
container) runs these. Times are in `APP_SCHEDULE_TIMEZONE`.

| When | Task | Gated by |
| --- | --- | --- |
| Every 10 minutes | `appointments:complete-past` — closes appointments whose window has passed | always |
| Daily 02:00 | `system:backup --notify` | `auto_backup` setting |
| Daily 02:30 | `system:backup:verify --notify` | `auto_backup` setting |
| Daily 08:00 | `system:daily-report` — administrative summary email | `daily_reports` setting |
| Daily 09:00 | `DailyCounselorHealthCheck` job — counsellor wellbeing check | always |
| Sunday 03:00 | `system:backup:drill` — restore rehearsal | `auto_backup` setting |

**Three of the six do nothing unless `auto_backup` is on**, and it defaults to
off. A system can run for a year looking healthy with no backup ever taken.

`appointments:complete-past` runs `withoutOverlapping()`; if a previous run
hangs, subsequent runs skip rather than pile up.

## The operational switches

These live in the database (`system_settings`, Admin → Settings) and take
effect without a deploy.

| Setting | Default | What it gates |
| --- | --- | --- |
| `auto_backup` | **off** | Nightly backup, nightly verification, weekly restore drill |
| `session_timeout` | **off** | Idle session enforcement (`ADMIN_SESSION_TIMEOUT_MINUTES`) |
| `daily_reports` | off | The 08:00 administrative email |
| `panic_alerts` | off | Whether panic-button presses raise alerts |
| `crisis_hotline` | — | The number used server-side |

Confirm all five on the day of handover and record the chosen values.

## Routine checks

**Daily**

- `GET /health` returns `200`. A `503` names the failing dependency.
- The backup from 02:00 is listed and verified: `GET /api/backups`, or Admin →
  Settings → Backups. A failed verification is as serious as a failed backup.
- Queue depth is near zero. A growing queue means the worker is dead or a job
  is failing repeatedly.
- `storage/logs/laravel.log` has no new `ERROR` or `CRITICAL` entries.

**Weekly**

- The Sunday restore drill passed.
- `activity_logs` shows no unexpected privileged action.
- Disk free is comfortably above `HEALTH_MIN_DISK_FREE_PERCENT` — remembering
  that `/api/ready` starts failing at that threshold, so it is a cliff, not a
  warning.
- Counsellor approval queue is not holding anyone up.

**Monthly**

- Remove roles for staff who have left (`user_roles`, not user deletion).
- `composer audit` and `npm audit`; patch what they report.
- Spot-check `data_access_logs` for access outside a caseload.
- Confirm Google OAuth, LiveKit, Supabase and TURN credentials are not near
  expiry.

**Each term**

- Re-test a call from off-campus on a mobile network.
- Re-dial the crisis hotline number.
- Review whether the legal documents need a new version.

## Backups

**What is backed up.** `system:backup` exports the database, encrypted with
`APP_KEY` when `AUTO_BACKUP_ENCRYPT=true`, recording a SHA-256 checksum and an
encryption key fingerprint in `backup_runs`.

**What is not.** Uploaded chat attachments on the local disk are not part of the
database export. If `CHAT_UPLOAD_DISK=local`, the attachment directory needs its
own backup, or a restored system will have messages referring to files that no
longer exist.

**Key handling.** Backups are decrypted with `APP_KEY`. Therefore:

- Store `APP_KEY` somewhere the backups are not. Both together is a single
  point of total compromise.
- **Before rotating `APP_KEY`**, either re-encrypt existing backups or retain
  the old key — otherwise every historical backup becomes unreadable. Each
  backup records a key fingerprint so you can tell which key it needs.
- Run `php artisan system:backup:verify --notify` after any key change.

**Verifying and drilling.**

```bash
php artisan system:backup:verify      # checksum and decryptability of the latest backup
php artisan system:backup:drill       # restore into a scratch database and check it
```

A backup that has never been restored is a hypothesis. See
[DISASTER-RECOVERY.md](DISASTER-RECOVERY.md).

Retention is `AUTO_BACKUP_RETENTION_DAYS`. Set it deliberately: this is
counselling data, so holding it forever is its own risk, and holding it too
briefly defeats recovery.

## Queue and workers

```bash
php artisan queue:work --sleep=3 --tries=3 --timeout=90   # what the container runs
php artisan queue:failed                                   # inspect failures
php artisan queue:retry all                                # retry after fixing the cause
php artisan queue:restart                                  # after every deploy
```

Queued work includes AI diagnostic processing, notification email and the daily
health check. On `QUEUE_CONNECTION=sync` these run inside the web request
instead — the user waits for an AI call to finish, and a provider timeout
becomes a failed page load. Use `redis` or `database` in production.

**After every deploy, run `queue:restart`.** A worker holds the old code in
memory until it is told to stop, so new jobs run the previous release.

## Log and table growth

| Source | Growth | Control |
| --- | --- | --- |
| `data_access_logs` | One row per protected request — the fastest-growing table by far | Agree a retention period and prune on a schedule |
| `activity_logs` | Per privileged action | Retain longer; this is the accountability record |
| `login_logs` | Per sign-in attempt, including failures | Retain long enough to investigate an incident |
| `storage/logs/laravel.log` | Per error, plus slow requests | Rotate; do not let it fill the disk |
| Chat attachments | Per upload | Included in the disk-free calculation |

Pruning `data_access_logs` destroys the ability to answer "who read this
student's record", which is the central accountability control. Decide the
period with the data protection officer and write it into the retention
schedule — do not let it be decided by a disk alert at 2am.

`storage/framework/sessions/` accumulates files when `SESSION_DRIVER=file`.
Using `redis` avoids it.

## Common administrative tasks

**Approve a counsellor.** Admin → Counsellors, or
`POST /api/users/counselors/{id}/approve`. Bulk:
`POST /api/users/counselors/approve-bulk`. Nothing the account does works until
this is done.

**Revoke a departing staff member.** Remove or unapprove their `user_roles`
row, then revoke their tokens (`personal_access_tokens`). Do not delete the
user — their audit trail and their clinical notes hang off that id.

**Allow a new staff email address.** Add it to `institution_accounts` with the
role it may hold.

**Force a user off every device.**

```bash
php artisan tinker
# >>> App\Models\PersonalAccessToken::where('tokenable_id', $id)->delete();
```

**Reset a staff password.** `php artisan user:update-password <email> <password>`.
Students have no password here —
their account is their Google account.

**Clear caches after a settings change.**
`POST /api/settings/clear-cache`, or `php artisan config:clear && php artisan
cache:clear`. After editing `.env` directly you must re-run `php artisan
config:cache`, or the old values stay live.

**Publish a new legal document version.** Insert a new `legal_documents` row,
set `is_current` on it and clear it on the old one. If `requires_reconsent` is
true, every existing user is re-gated on next sign-in. See
[DATA-PROTECTION.md](DATA-PROTECTION.md).

## Artisan commands

Project-specific commands in `app/Console/Commands`:

| Command | Purpose |
| --- | --- |
| `system:backup` | Take an encrypted database backup |
| `system:backup:verify` | Checksum and decrypt-test the latest backup |
| `system:backup:drill` | Restore rehearsal into a scratch database |
| `system:daily-report` | Administrative summary email |
| `appointments:complete-past` | Close appointments whose window has passed |
| `counselor:approve {email}` | Approve a counsellor from the CLI |
| `user:update-password {email} {password}` | Set a staff password |
| `auth:repair-hashes [--dry-run]` | Repair malformed password hashes (historical fix) |
| `migrations:baseline` | Mark migrations as run against an existing schema |

## Monitoring

Minimum viable monitoring for a service people rely on in crisis:

| Signal | Source | Alert when |
| --- | --- | --- |
| Liveness | `GET /live` | Non-200 |
| Readiness | `GET /health` | Non-200 for more than a minute |
| Queue depth | Redis / `jobs` table | Rising for more than 10 minutes |
| Failed jobs | `failed_jobs` | Any new row |
| Backup freshness | `backup_runs` | No successful run in 36 hours |
| Backup verification | `backup_runs.verification_status` | Anything but verified |
| Disk free | `/health` | Within 5 points of `HEALTH_MIN_DISK_FREE_PERCENT` |
| Error rate | `laravel.log` | Any `CRITICAL`; a rise in `ERROR` |
| Certificate expiry | TLS | 14 days out |

Do not route counselling content into a monitoring channel. If
`LOG_SLACK_WEBHOOK_URL` is set, confirm what reaches it.

## Escalation

When a user reports a problem, the first question is which layer:

| Symptom | First look at |
| --- | --- |
| Cannot sign in | Google OAuth config, `login_logs`, `INSTITUTION_EMAIL_DOMAINS` |
| Signs in then bounces to consent | `legal_documents` — is a current version seeded? |
| Signs in then bounces to 2FA | Expected for staff; check `user_two_factor_methods` |
| Chat sends but nothing arrives | Supabase Realtime, then the queue |
| Call never rings | Supabase Realtime |
| Call rings but no audio | TURN configuration |
| Lounge will not connect | LiveKit credentials and `LIVEKIT_URL` |
| Attachments fail to upload | `CHAT_UPLOAD_DISK`, then body size limits |
| AI features error | Provider key, quota, `AI_PROVIDER_TIMEOUT_SECONDS` |
| Everything is slow | Queue depth, slow query log, disk |

[TROUBLESHOOTING.md](TROUBLESHOOTING.md) works each of these through.

**A problem with crisis features — the panic button, the hotline number, the
emergency queue — is not a routine ticket.** Escalate it immediately and, if it
cannot be fixed at once, tell the counselling service so they can cover it
manually.
