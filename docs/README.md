# Mindful AU — documentation

Documentation for the Africa University counselling platform. Start here.

The system is two applications: this Laravel API and the React client in
`mindful-au-frontend`. Documentation is split the same way — system and
operational documents live here; the client, design system and the role-by-role
user guides live in the frontend repository's `docs/`.

## If you are…

**…taking over the system at handover** — read
[HANDOVER.md](HANDOVER.md) first, then
[INSTALLATION.md](INSTALLATION.md) and [OPERATIONS.md](OPERATIONS.md). Work the
go-live checklist in [CONFIGURATION.md](CONFIGURATION.md#go-live-checklist)
before anyone relies on the service.

**…running it day to day** — [OPERATIONS.md](OPERATIONS.md) is the runbook.
[TROUBLESHOOTING.md](TROUBLESHOOTING.md) when something is wrong.

**…deploying or redeploying** — [INSTALLATION.md](INSTALLATION.md) and
[CONFIGURATION.md](CONFIGURATION.md).

**…writing code against it** — [DEVELOPER-GUIDE.md](DEVELOPER-GUIDE.md), then
[API-REFERENCE.md](API-REFERENCE.md) and [DATA-MODEL.md](DATA-MODEL.md).

**…answering a question about someone's data** —
[DATA-PROTECTION.md](DATA-PROTECTION.md).

**…responding to an incident** — [SECURITY.md](SECURITY.md#incident-response)
and [DISASTER-RECOVERY.md](DISASTER-RECOVERY.md).

## System and architecture

| Document | What it covers |
| --- | --- |
| [ARCHITECTURE.md](ARCHITECTURE.md) | Component diagrams: clients → API → data, call signalling, privacy boundaries, the ML pipeline |
| [DATA-MODEL.md](DATA-MODEL.md) | Every table, column and foreign key, with sensitivity notes |
| [API-REFERENCE.md](API-REFERENCE.md) | All 205 endpoints — 193 authenticated, 12 public, with auth, role and rate limit |

## Deployment and operations

| Document | What it covers |
| --- | --- |
| [INSTALLATION.md](INSTALLATION.md) | Local setup, production deployment, first-run configuration, upgrades and rollback |
| [CONFIGURATION.md](CONFIGURATION.md) | Every environment variable, the database-held settings, and the go-live checklist |
| [OPERATIONS.md](OPERATIONS.md) | Scheduled jobs, routine checks, backups, queue, log growth, administrative tasks, monitoring |
| [DISASTER-RECOVERY.md](DISASTER-RECOVERY.md) | RPO/RTO, what must survive, restore procedure, failure scenarios, the drill |
| [TROUBLESHOOTING.md](TROUBLESHOOTING.md) | Symptom → cause → fix |
| [dokploy-ollama-setup.md](dokploy-ollama-setup.md) | Optional local model service on Dokploy |

## Security, legal and data

| Document | What it covers |
| --- | --- |
| [SECURITY.md](SECURITY.md) | Threat model, authentication, 2FA, authorisation, rate limits, data at rest, audit trail, incident response |
| [ACCESS-CONTROL.md](ACCESS-CONTROL.md) | Role definitions and the full capability matrix |
| [DATA-PROTECTION.md](DATA-PROTECTION.md) | What personal data is held, how consent works, anonymity, data subject requests, retention |
| [HANDOVER.md](HANDOVER.md) | What is being handed over, what the university must do before go-live, documents to sign, declared limitations |
| [screen-capture-privacy-protection.md](screen-capture-privacy-protection.md) | Screen-capture mitigations and their limits |

## Features

| Document | What it covers |
| --- | --- |
| [ml-integration.md](ml-integration.md) | Wellness scoring, crisis detection, model design, privacy and ethics |
| [session-and-tip-features.md](session-and-tip-features.md) | Multi-device authentication and the tip of the day |

## In the frontend repository

| Document | What it covers |
| --- | --- |
| `docs/FRONTEND-GUIDE.md` | App structure, routing, state, the design system |
| `docs/USER-GUIDE-STUDENT.md` | For students |
| `docs/USER-GUIDE-PEER-COUNSELLOR.md` | For peer counsellors |
| `docs/USER-GUIDE-COUNSELLOR.md` | For professional counsellors |
| `docs/USER-GUIDE-ADMIN.md` | For administrators |
| `docs/AI-WELLNESS-CHAT.md` | The AI assistant |
| `docs/e2e-testing.md` | Playwright suite |
| `deploy/DOKPLOY.md` | Client deployment |

## Five things that are true and easy to miss

1. **`auto_backup` defaults to off.** Until an administrator turns it on in
   Admin → Settings there are no backups, no verification and no restore
   drill, whatever the environment variables say.
   [OPERATIONS.md](OPERATIONS.md#the-operational-switches)
2. **`session_timeout` also defaults to off**, so
   `ADMIN_SESSION_TIMEOUT_MINUTES` has no effect until it is enabled.
3. **`VITE_*` values are baked into the frontend at build time.** Setting them
   as runtime environment variables does nothing.
   [CONFIGURATION.md](CONFIGURATION.md#frontend-build-time-variables)
4. **`APP_KEY` decrypts the backups and the 2FA secrets.** Store it somewhere
   the backups are not.
   [DISASTER-RECOVERY.md](DISASTER-RECOVERY.md#what-must-survive)
5. **Without seeded legal documents every user is gated at a consent screen
   with nothing to accept.** `php artisan db:seed --force`.
   [INSTALLATION.md](INSTALLATION.md#first-run-setup)

## Keeping this accurate

[API-REFERENCE.md](API-REFERENCE.md) and [DATA-MODEL.md](DATA-MODEL.md) are
generated from the routing table and the database schema. Regenerate them after
a change rather than editing the tables — a reference that disagrees with the
code is worse than none, because it is trusted.
