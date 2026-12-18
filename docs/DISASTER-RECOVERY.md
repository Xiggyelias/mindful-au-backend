# Disaster recovery

How to get the Mindful AU system back when it is gone, and how to be sure in
advance that you can.

A counselling service has an unusual recovery profile: an outage is disruptive,
but **losing clinical records is unrecoverable and legally serious**. Where the
two conflict, protect the data.

## Contents

- [Recovery objectives](#recovery-objectives)
- [What must survive](#what-must-survive)
- [Restoring the database](#restoring-the-database)
- [Rebuilding the whole system](#rebuilding-the-whole-system)
- [Scenarios](#scenarios)
- [The restore drill](#the-restore-drill)
- [What is not covered](#what-is-not-covered)

## Recovery objectives

These are proposals. **The university must confirm them** — they drive backup
frequency and the cost of the hosting.

| Measure | Proposed | Implication |
| --- | --- | --- |
| **RPO** (data you can afford to lose) | 24 hours | Matches the nightly 02:00 backup. Tighter needs more frequent backups or replication. |
| **RTO** (time to be back) | 4 hours | Achievable with a prepared host and a tested restore. Without a drill, assume a day. |

An RPO of 24 hours means that in the worst case a full day of counselling
messages is lost. Decide whether that is acceptable for this service before
accepting the default.

## What must survive

Recovery needs all four. Three of them are not in the database backup.

| Item | Where it lives | Backed up by |
| --- | --- | --- |
| **Database** | MySQL/PostgreSQL | `system:backup`, nightly |
| **`APP_KEY`** | `.env` | **Nothing. You must store it separately.** |
| **Chat attachments** | Local disk or S3 | Nothing, when `CHAT_UPLOAD_DISK=local` |
| **Environment configuration** | `.env`, build arguments | Nothing — keep it in a secrets manager |

**`APP_KEY` is the one that ends recoveries.** It decrypts the backups and the
2FA secrets. Keep it somewhere the backups are not: a password manager or the
university's secrets vault, held by at least two people. A backup without its
key is an encrypted file nobody can open.

**Attachments.** If `CHAT_UPLOAD_DISK=local`, the files are on the application
disk and the database backup contains only the rows pointing at them. Either
back up `storage/app/uploads/chat_files` separately or move the disk to S3 with
its own versioning.

## Restoring the database

```bash
php artisan down
# restore the dump into an empty database
php artisan migrate --force          # should report nothing to migrate
php artisan config:cache
php artisan queue:restart
php artisan up
```

Then verify, in this order, before telling anyone the system is back:

1. `php artisan migrate:status` — every migration ran.
2. `GET /health` returns `200`.
3. Sign in as a test student and a test counsellor.
4. Open a session and confirm history is present.
5. Confirm the counts match what you expect: `users`, `counseling_sessions`,
   `messages`, `legal_acceptances`.
6. Confirm `legal_documents` has a current version for each type, or every user
   will be gated at a consent screen with nothing to accept.
7. Send a message and make a call.

If the backup was encrypted, the restore needs the `APP_KEY` whose fingerprint
is recorded in that `backup_runs` row — not necessarily the current one.

## Rebuilding the whole system

From nothing, in order:

1. **Provision** the host, database, Redis and TLS.
2. **Restore `.env`** from the secrets store, including the original `APP_KEY`.
3. **Deploy the backend image**, run migrations.
4. **Restore the database dump** over the migrated schema.
5. **Restore attachments** to the configured disk.
6. **Rebuild the frontend** with the correct `VITE_*` build arguments — the old
   bundle has the old API URL baked in, so a rebuild is required if anything
   moved.
7. **Re-point DNS.**
8. **Restore the external services**: Google OAuth redirect URI must match the
   new hostname exactly; Supabase, LiveKit and TURN credentials must be valid.
9. **Re-enable the operational settings** — `auto_backup`, `session_timeout`,
   `daily_reports`, `panic_alerts` and the hotline number live in the database
   and come back with it, but confirm rather than assume.
10. **Take a backup immediately** and verify it, before announcing recovery.

Steps 6 and 8 are where rebuilds stall. The frontend looks fine and calls the
wrong API; Google refuses sign-in because the redirect URI has a different
hostname.

## Scenarios

**Application container lost.** No data loss. Redeploy the image, run
`config:cache`, confirm the worker and scheduler came back with it. Minutes.

**Database corrupted or dropped.** Restore the most recent verified backup. Up
to 24 hours of counselling messages lost. Tell the counselling service exactly
which window is missing, so counsellors know their notes from that period are
gone before a student asks about something they wrote.

**Disk full.** `/api/ready` fails once free space drops below
`HEALTH_MIN_DISK_FREE_PERCENT`, so this presents as an outage. Clear rotated
logs first, then prune `data_access_logs` to its agreed retention — never
delete attachments or `legal_*` rows to make room.

**`APP_KEY` lost, database intact.** The database still works. Every 2FA secret
is unreadable: all staff must re-enrol. Every existing encrypted backup is
unreadable: generate a new key, take a fresh backup, and treat the old ones as
destroyed.

**`APP_KEY` lost, database also lost.** Unrecoverable. This is why the key is
stored separately and by more than one person.

**External service outage.** The system degrades rather than stopping:

| Down | Still works | Does not |
| --- | --- | --- |
| Supabase | Chat via polling, all records | Presence, typing, call ringing |
| LiveKit | Everything else | Spatial lounge, group audio |
| TURN | Calls on simple networks | Calls across most NATs |
| AI provider | All counselling features | AI assistant, AI analysis |
| SMTP | Everything in-app | Email notification |

Tell the counselling service which of these is down. "The system is up" is
misleading when ringing is broken, because a counsellor will not know a student
is waiting.

**Ransomware or compromise.** Do not restore into the compromised host. Build
clean, restore data, rotate every secret in
[SECURITY.md](SECURITY.md#secrets), and only then reconnect. Preserve the
original disk for investigation.

## The restore drill

`system:backup:drill` runs weekly (Sunday 03:00) when `auto_backup` is on. It
restores the latest backup into a scratch database and checks it, so a broken
backup is discovered on a Sunday rather than during an incident.

Run one by hand before go-live, and after any change to the database, the
backup configuration or `APP_KEY`:

```bash
php artisan system:backup:drill
php artisan system:backup:verify
```

**At least once a year, do a manual full-restore rehearsal** into a scratch
environment: restore the database, rebuild the frontend, sign in, read a
session. Record how long it took — that figure, not the RTO target, is what
recovery will actually take.

## What is not covered

Stated so these are not discovered mid-incident:

- There is no database replication or automatic failover in the supplied
  configuration. Recovery is restore-from-backup.
- Attachments on a local disk have no backup unless one is arranged.
- Supabase and LiveKit are external; their data and availability are the
  provider's responsibility, and neither holds counselling records.
- There is no tested cross-region recovery.
- Backups are not automatically copied off the host. **A backup stored only on
  the machine it protects does not survive that machine.** Arrange off-host
  copies before go-live.
