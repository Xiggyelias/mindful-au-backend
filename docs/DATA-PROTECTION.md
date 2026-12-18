# Data protection

How personal data moves through this system, how consent is recorded and
enforced, and how to answer a request about someone's data.

Complements [HANDOVER.md](HANDOVER.md), which is the compliance checklist the
university must complete. This document is the operational counterpart: what
exists in the system and how to work with it. **Neither is legal advice.**

## Contents

- [What personal data is held](#what-personal-data-is-held)
- [How consent works](#how-consent-works)
- [Publishing a new document version](#publishing-a-new-document-version)
- [Anonymity](#anonymity)
- [Age and guardian consent](#age-and-guardian-consent)
- [Who can see what](#who-can-see-what)
- [Data leaving the system](#data-leaving-the-system)
- [Answering a data subject request](#answering-a-data-subject-request)
- [Retention](#retention)
- [Deletion, and what must never be deleted](#deletion-and-what-must-never-be-deleted)
- [Breach handling](#breach-handling)

## What personal data is held

| Category | Tables | Sensitivity |
| --- | --- | --- |
| Identity | `users`, `profiles`, `institution_accounts` | Ordinary personal data |
| Credentials | `users.password`, `user_two_factor_methods`, `personal_access_tokens` | Secret |
| **Counselling content** | `messages`, `chat_files`, `counseling_sessions.notes`, `.ai_summary` | **Special category — health** |
| **Assessment** | `diagnostics`, `ai_diagnostics`, `pre_session_check_ins`, `student_mood_logs` | **Special category — health** |
| **Crisis** | `panic_logs`, `emergency_requests`, `risk_alerts`, `escalations` | **Special category — health** |
| Intake and referral | `intake_submissions`, `referrals`, `referral_events` | **Special category — health** |
| Scheduling | `appointments`, `counselor_slots`, `calls` | Reveals that someone is in counselling |
| Behavioural | `login_logs`, `data_access_logs`, `activity_logs` | Personal data; also the accountability record |
| Consent | `legal_acceptances`, `legal_declinations` | Evidentiary |
| Academic risk | `academic_risk_events` | Personal data from another university system |

Note the scheduling row. An appointment record discloses that a named student is
receiving counselling, even with no clinical content attached. Treat the
calendar as confidential.

## How consent works

Consent is enforced by middleware, not by the interface. `RequireLegalConsent`
sits on every protected route; a user who has not accepted the current version
of every applicable document gets `403` with `code: legal_consent_required`, and
the frontend sends them to the consent gate.

**The documents.** `legal_documents` holds versioned texts. Four types are in
force:

| Type | Applies to | Current version |
| --- | --- | --- |
| `terms` | everyone | `2026-12-17.2` |
| `privacy` | everyone | `2026-12-17.2` |
| `counseling_consent` | students only (`applies_to_roles`) | `2026-12-17.1` |
| `ai_processing` | everyone | `2026-12-17.1` |

Each row carries `is_current` (the version in force), `requires_acceptance`
(whether it gates access) and `requires_reconsent` (whether a new version
re-gates users who accepted the previous one).

**The three outcomes.**

| Action | Endpoint | Record | Effect |
| --- | --- | --- | --- |
| Accept | `POST /api/legal/consent` | `legal_acceptances` row with version, timestamp, IP, user agent | Access granted |
| Decline | `POST /api/legal/decline` | `legal_declinations` row | **Signed out.** Refusal is a supported outcome on both the student and the counsellor side |
| Withdraw | `POST /api/legal/withdraw` | Acceptance superseded | Access removed until re-accepted |

That declining signs the user out rather than quietly limiting them is
deliberate: a user who has refused the terms should not be left inside the
application wondering why things do not work.

**Reading someone's consent state.** `GET /api/legal/status` for the
application's own view; `GET /api/legal/acceptances` for their records. The
documents themselves are public (`GET /api/legal/documents`) so they can be read
before signing in.

## Publishing a new document version

1. Insert a new `legal_documents` row with the new `version`, `body` and
   `effective_at`.
2. Set `is_current = 1` on it and `0` on the previous version of that type.
3. Decide `requires_reconsent`. If `1`, **every existing user is gated at next
   request** until they accept. That is the right setting for a material change
   and the wrong one for a typo fix.
4. Do not edit the old row. Users accepted that text; the record of what they
   accepted must remain readable.

The migration-based route used at go-live is in
`resources/legal/`; see [HANDOVER.md](HANDOVER.md).

## Anonymity

**Anonymity is a property of a record, not of an account.** The same student may
be anonymous in one session and named in another.

| Table | Columns |
| --- | --- |
| `counseling_sessions` | `is_anonymous`, `anonymous_id`, `identity_revealed_at`, `identity_revealed_by` |
| `appointments` | `is_anonymous`, `anonymous_id` |
| `diagnostics`, `intake_submissions` | `is_anonymous`, `anonymous_id` |
| `messages` | `sent_as_anonymous`, `sender_role`, `sender_name_snapshot` |
| `profiles` | `anonymous_mode` (the user's default preference) |

**The rule for anyone writing a report or an export:** read the snapshot
columns, never join through to `profiles.full_name`. A message sent anonymously
keeps `sender_name_snapshot` as it appeared at the time, so it stays anonymous
even after the session's identity is later revealed. A query that joins
`messages.sender_id → profiles` de-anonymises every one of those messages at
once, and the student has no way to know it happened.

Identity reveal is an explicit, logged counsellor action
(`POST /api/sessions/{id}/reveal-identity`), stamped with who did it and when.
It is not reversible — the historical messages keep their snapshots, but the
session is named from then on.

## Age and guardian consent

`users` carries `age_attested_at`, `age_attestation`, `guardian_name`,
`guardian_email` and `guardian_consent_at`. The consent gate collects an age
attestation, and a minor's route requires guardian details.

The university must decide and document the age threshold at which guardian
consent is required under Zimbabwean law, and whether an attestation alone is
sufficient evidence. The system records what it was told; it cannot verify it.

## Who can see what

Summarised here; the full matrix is in
[ACCESS-CONTROL.md](ACCESS-CONTROL.md).

- A **student** sees their own records only.
- A **peer counsellor** sees sessions assigned to them. They are students
  themselves — this is the most sensitive trust boundary in the system, and the
  reason peer assignment is explicit, logged in `peer_assignments`, and
  revocable.
- A **counsellor** sees their caseload.
- An **administrator** sees service-level data, user administration and the
  audit logs. Administrators are deliberately **not** given message-send or
  clinical-note capability. Do not widen that for convenience.

Every read is recorded in `data_access_logs`. That table is the answer to "who
looked at this student's file", and it only works if it is retained.

## Data leaving the system

| Destination | What goes | Control |
| --- | --- | --- |
| AI provider (OpenRouter / Gemini) | Message or assessment text | `PIISanitizerService` strips identifiers first; `AI_EXTERNAL_DIAGNOSTICS_ENABLED` can disable it entirely |
| ML service (`ECOBOT_ENDPOINT`) | Wellness features | See [ml-integration.md](ml-integration.md) |
| Supabase | Presence, typing, call signalling — **not** message content | Publishable key in the browser |
| LiveKit | Real-time audio | Media is end-to-end encrypted; LiveKit sees who joined which room |
| TURN | Relayed media | Encrypted; the relay sees who talks to whom and when |
| Email (SMTP) | Notifications | `EMAIL_NOTIFICATIONS_PRIVACY_SAFE` strips clinical detail |
| Web Push | Notifications | Keep payloads non-clinical |
| Academic risk integration | Inbound only | HMAC-verified |

**Two promises in the AI Processing Notice are not enforced by code.** That
providers do not train on the content, and that they delete it, live in the
provider contract. Verify both before enabling AI features, as
[HANDOVER.md](HANDOVER.md) requires.

**Referrals are the other export path.** `referrals.shared_fields` records
exactly which fields were disclosed and `consent_granted` records that the
student agreed. Keep using those columns — a referral without them is an
undocumented disclosure.

## Answering a data subject request

**Access — "what do you hold about me?"**

1. Identify the user id. Do not accept an email address alone as proof of
   identity for a counselling record.
2. Gather: `users`, `profiles`, `user_roles`; `counseling_sessions` and
   `messages` where they are a participant; `appointments`, `calls`;
   `diagnostics`, `ai_diagnostics`, `pre_session_check_ins`,
   `student_mood_logs`; `intake_submissions`, `referrals`; `panic_logs`,
   `emergency_requests`; `legal_acceptances`, `legal_declinations`;
   `login_logs`, `data_access_logs`.
3. **Redact other people.** A counselling session has two participants. The
   counsellor's own clinical reasoning, and anything about a third party, is
   normally withheld — this is a clinical judgement, not an export query.
4. Route the result through the counselling service, not straight from the
   database.

**Rectification.** Factual data (name, ID number) can be corrected. Clinical
records are not rewritten; a correction is appended. That is standard clinical
records practice and the system's audit design assumes it.

**Erasure.** See below — it is not a simple delete.

**Objection to AI processing.** `AI_EXTERNAL_DIAGNOSTICS_ENABLED` is
system-wide. There is no per-user opt-out in the current build. If the
university needs one, it must be built; do not tell a user they have one.

## Retention

The system does not enforce retention automatically. The university must set
periods and apply them.

| Data | Consideration |
| --- | --- |
| Clinical records | Follow the university's clinical records policy. Privacy Notice §6 must match it — change the document, not the policy |
| `data_access_logs` | Long enough to investigate; this is the accountability record. Growth is the constraint |
| `login_logs` | Typically 6–12 months |
| `activity_logs` | Retain longer than access logs |
| Backups | `AUTO_BACKUP_RETENTION_DAYS`. Note that a deletion is not complete until it has aged out of every backup |
| Anonymous sessions | `ANONYMOUS_SESSION_TTL_HOURS` governs reachability, not deletion |

Write the chosen periods down and attach them to the handover. A retention
period that exists only in someone's head is not a policy.

## Deletion, and what must never be deleted

**Never delete:**

- `legal_acceptances` and `legal_declinations`. These are the evidence that a
  user agreed or refused. Without them the university cannot show consent was
  obtained. Treat both as append-only, including during clean-ups.
- `activity_logs`, `data_access_logs` and `login_logs` within their retention
  period — deleting them removes the ability to investigate.
- A `users` row for someone who has left. Remove or unapprove their
  `user_roles` instead. Deleting the user orphans their clinical notes and
  destroys their audit trail.

**When erasure is required**, work out in advance what must be kept: clinical
records usually have a statutory retention period that overrides an erasure
request, and consent evidence is normally retained as a legal obligation. Record
the decision and its basis.

Remember the backups. Data erased from the live database remains in encrypted
backups until those age out.

## Breach handling

The operational steps are in
[SECURITY.md](SECURITY.md#incident-response). The data protection points:

1. **Establish scope from `data_access_logs`**, not from guesswork. That table
   gives the list of records reachable in the exposure window, which is what a
   notification needs.
2. **Report to the university's data protection contact** immediately. This
   system cannot make the notification decision; [HANDOVER.md](HANDOVER.md)
   assigns it, and the Privacy Notice tells users such a contact exists.
3. **Preserve evidence** before remediating where you can — but fix an ongoing
   exposure first.
4. **Assume higher severity than usual.** A breach here discloses that named
   individuals sought mental-health support, which is special-category data and
   carries real risk of harm to the people involved.
