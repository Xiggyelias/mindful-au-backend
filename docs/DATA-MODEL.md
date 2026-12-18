# Data model

Every table in the Mindful AU database, read from the schema itself rather than
from the migrations, so this reflects the database as it is actually built.

**54 tables.** Schema is owned by the 103 migrations in `database/migrations`;
never alter a table by hand in production — write a migration.

## Reading this document

- **PK** marks the primary key, **FK** a foreign key and what it points at.
- `tinyint(1)` is a boolean. `TEXT` holding structured data is JSON cast in the
  Eloquent model.
- Sensitivity notes mark the tables whose contents are clinical, evidentiary or
  otherwise need care in backups, exports and support work. See
  [DATA-PROTECTION.md](DATA-PROTECTION.md).

## The shape of the system in one paragraph

`users` holds credentials; `profiles` holds who someone is; `user_roles` holds
what they may do. A `counseling_sessions` row is the relationship between a
student and the staff supporting them, and `messages` are what was said in it.
Appointments, calls, escalations, referrals, notes and check-ins all hang off a
session. Everything a user agreed to is in `legal_acceptances` and
`legal_declinations`; everything anyone did is in `activity_logs`,
`data_access_logs` and `login_logs`.

## Table index

- [`academic_risk_events`](#academic_risk_events) — Risk signals received from the university academic systems through the integration webhook.
- [`activity_logs`](#activity_logs) — Privileged actions, written by the `AuditAdminActions` middleware.
- [`ai_diagnostics`](#ai_diagnostics) — Output of AI analysis of a session or appointment: scored stress, anxiety and depression levels with narrative insight.
- [`ai_models`](#ai_models) — Catalogue of the AI models the system may call, with cost and capability metadata.
- [`ai_reports`](#ai_reports) — Generated administrative reports, their status and the file produced.
- [`appointments`](#appointments) — Booked counselling appointments.
- [`backup_runs`](#backup_runs) — One row per automated backup, with checksum and verification state.
- [`calls`](#calls) — Voice and video call attempts against an appointment, including who rang whom and when the call connected.
- [`chat_conversations`](#chat_conversations) — AI assistant conversations (not counselling chat).
- [`chat_files`](#chat_files) — File attachments on counselling messages.
- [`chat_messages`](#chat_messages) — Turns within an AI assistant conversation.
- [`counseling_sessions`](#counseling_sessions) — The central record: a counselling relationship between a student and a counsellor and/or peer counsellor.
- [`counselor_schedules`](#counselor_schedules) — A counsellor working pattern, one row per day of the week.
- [`counselor_slots`](#counselor_slots) — Concrete bookable slots generated from the schedules.
- [`counselor_wellness_logs`](#counselor_wellness_logs) — Counsellor self-care check-ins and burnout scoring.
- [`data_access_logs`](#data_access_logs) — Who read or wrote which record, written by `AuditDataAccess` on every protected request.
- [`diagnostic_questionnaires`](#diagnostic_questionnaires) — Versioned questionnaire definitions, questions stored as JSON.
- [`diagnostics`](#diagnostics) — A student submission of a questionnaire with its scoring and recommendations.
- [`emergency_requests`](#emergency_requests) — Out-of-hours and urgent help requests, with priority and assignment.
- [`escalations`](#escalations) — A peer counsellor handing a session up to a professional counsellor, with severity and reason.
- [`institution_accounts`](#institution_accounts) — The allow-list of university email addresses permitted to hold a staff role, and the role each may hold.
- [`intake_submissions`](#intake_submissions) — First-contact intake form, including the risk questions and the derived urgency score.
- [`legal_acceptances`](#legal_acceptances) — Immutable record that a user accepted a specific version of a specific document, with IP and user agent.
- [`legal_declinations`](#legal_declinations) — Immutable record that a user refused a document.
- [`legal_documents`](#legal_documents) — Versioned legal texts.
- [`login_logs`](#login_logs) — Every sign-in attempt, successful or not, with method and failure reason.
- [`message_metadata`](#message_metadata) — Key/value metadata attached to AI assistant messages.
- [`messages`](#messages) — Counselling chat messages.
- [`migrations`](#migrations) — Laravel migration ledger.
- [`notification_types`](#notification_types) — Catalogue of notification kinds and their default channels.
- [`notifications`](#notifications) — In-app notifications per user.
- [`oauth_login_tickets`](#oauth_login_tickets) — Single-use, hashed, short-lived tickets that convert a completed Google sign-in into an API token.
- [`panic_logs`](#panic_logs) — Panic-button presses, their location and resolution.
- [`peer_assignments`](#peer_assignments) — History of peer counsellor assignment to a session, including unassignment.
- [`personal_access_tokens`](#personal_access_tokens) — Sanctum API tokens, extended with device identity, IP, last activity and whether 2FA has been cleared on this token.
- [`pre_session_check_ins`](#pre_session_check_ins) — A student mood and goal check-in taken immediately before a session, with a crisis flag.
- [`profiles`](#profiles) — Per-user profile: display name, ID number, avatar, anonymous mode, peer availability.
- [`projects`](#projects) — Not part of the counselling product.
- [`push_subscriptions`](#push_subscriptions) — Web Push endpoints and keys per user.
- [`referral_events`](#referral_events) — Timeline of what happened to a referral.
- [`referrals`](#referrals) — Referral of a student to or from an external service, with the consent granted and exactly which fields were shared.
- [`risk_alerts`](#risk_alerts) — Alerts raised from an intake submission, with acknowledgement.
- [`roles`](#roles) — Role catalogue with level and permission metadata.
- [`session_statuses`](#session_statuses) — Lookup for session status values.
- [`session_types`](#session_types) — Lookup for session type values.
- [`student_mood_logs`](#student_mood_logs) — One mood entry per student per day.
- [`sync_runs`](#sync_runs) — One row per integration import run, with counts and errors.
- [`system_settings`](#system_settings) — Runtime settings an administrator can change without a deploy — including the switches the scheduler reads.
- [`tip_deliveries`](#tip_deliveries) — Which wellness tip was delivered to which user on which day, so a tip is not repeated.
- [`tip_favorites`](#tip_favorites) — Tips a user has saved.
- [`tips`](#tips) — The wellness tip library.
- [`user_roles`](#user_roles) — Which roles a user holds and whether each is approved.
- [`user_two_factor_methods`](#user_two_factor_methods) — Enrolled 2FA methods.
- [`users`](#users) — Credentials and account-level flags, including the age attestation and guardian consent fields.

### `academic_risk_events`

Risk signals received from the university academic systems through the integration webhook. Linked to a user only when a confident match exists.

| Column | Type | Null | Key | Notes |
| --- | --- | --- | --- | --- |
| `id` | INTEGER | no | PK |  |
| `sync_run_id` | INTEGER | yes | FK | → `sync_runs.id` |
| `external_event_id` | varchar | yes |  |  |
| `student_identifier` | varchar | no |  |  |
| `registration_number` | varchar | yes |  |  |
| `faculty` | varchar | yes |  |  |
| `year_of_study` | varchar | yes |  |  |
| `enrolment_status` | varchar | yes |  |  |
| `risk_type` | varchar | no |  |  |
| `risk_score` | numeric | yes |  |  |
| `status` | varchar | no |  | default `new` |
| `linked_user_id` | INTEGER | yes | FK | → `users.id` |
| `received_at` | datetime | yes |  |  |
| `processed_at` | datetime | yes |  |  |
| `payload` | TEXT | no |  |  |
| `created_at` | datetime | yes |  |  |
| `updated_at` | datetime | yes |  |  |

Indexes: `academic_risk_events_status_created_at_index`, `academic_risk_events_registration_number_risk_type_index`, `academic_risk_events_external_event_id_unique`

### `activity_logs`

Privileged actions, written by the `AuditAdminActions` middleware. The admin "System logs" screen reads this.

| Column | Type | Null | Key | Notes |
| --- | --- | --- | --- | --- |
| `id` | INTEGER | no | PK |  |
| `user_id` | INTEGER | yes | FK | → `users.id` |
| `action` | varchar | no |  |  |
| `description` | TEXT | yes |  |  |
| `type` | varchar | no |  |  |
| `ip_address` | varchar | yes |  |  |
| `user_agent` | TEXT | yes |  |  |
| `metadata` | TEXT | yes |  |  |
| `created_at` | datetime | yes |  |  |
| `updated_at` | datetime | yes |  |  |

Indexes: `activity_logs_user_id_created_at_index`, `activity_logs_created_at_index`, `activity_logs_type_index`

### `ai_diagnostics`

Output of AI analysis of a session or appointment: scored stress, anxiety and depression levels with narrative insight.

> **Sensitivity:** Inferred mental-health indicators.

| Column | Type | Null | Key | Notes |
| --- | --- | --- | --- | --- |
| `id` | INTEGER | no | PK |  |
| `student_id` | INTEGER | no | FK | → `users.id` |
| `session_id` | varchar | yes |  |  |
| `stress_level` | INTEGER | yes |  |  |
| `anxiety_level` | INTEGER | yes |  |  |
| `depression_level` | INTEGER | yes |  |  |
| `mood` | varchar | yes |  |  |
| `risk_level` | varchar | yes |  |  |
| `insights` | TEXT | yes |  |  |
| `recommendations` | TEXT | yes |  |  |
| `created_at` | datetime | yes |  |  |
| `updated_at` | datetime | yes |  |  |

### `ai_models`

Catalogue of the AI models the system may call, with cost and capability metadata.

| Column | Type | Null | Key | Notes |
| --- | --- | --- | --- | --- |
| `id` | INTEGER | no | PK |  |
| `name` | varchar | no |  |  |
| `display_name` | varchar | no |  |  |
| `provider` | varchar | no |  |  |
| `description` | TEXT | yes |  |  |
| `is_active` | tinyint(1) | no |  | default `1` |
| `max_tokens` | INTEGER | yes |  |  |
| `cost_per_input_token` | numeric | yes |  |  |
| `cost_per_output_token` | numeric | yes |  |  |
| `capabilities` | TEXT | yes |  |  |
| `created_at` | datetime | yes |  |  |
| `updated_at` | datetime | yes |  |  |

### `ai_reports`

Generated administrative reports, their status and the file produced.

| Column | Type | Null | Key | Notes |
| --- | --- | --- | --- | --- |
| `id` | INTEGER | no | PK |  |
| `name` | varchar | no |  |  |
| `type` | varchar | no |  |  |
| `status` | varchar | no |  | default `ready` |
| `summary` | TEXT | yes |  |  |
| `data` | TEXT | yes |  |  |
| `file_path` | varchar | yes |  |  |
| `generated_at` | datetime | yes |  |  |
| `created_at` | datetime | yes |  |  |
| `updated_at` | datetime | yes |  |  |

### `appointments`

Booked counselling appointments. `is_anonymous` and `anonymous_id` carry a student who booked without revealing identity.

| Column | Type | Null | Key | Notes |
| --- | --- | --- | --- | --- |
| `id` | INTEGER | no | PK |  |
| `student_id` | INTEGER | no | FK | → `users.id` |
| `counselor_id` | INTEGER | no | FK | → `users.id` |
| `scheduled_at` | datetime | no |  |  |
| `duration_minutes` | INTEGER | no |  | default `60` |
| `status` | varchar | no |  | default `scheduled` |
| `notes` | TEXT | yes |  |  |
| `created_at` | datetime | yes |  |  |
| `updated_at` | datetime | yes |  |  |
| `cancellation_reason` | TEXT | yes |  |  |
| `is_anonymous` | tinyint(1) | no |  | default `0` |
| `anonymous_id` | varchar | yes |  |  |
| `reminder_sent` | tinyint(1) | no |  | default `0` |
| `call_type` | varchar | no |  | default `video` |
| `cancelled_at` | datetime | yes |  |  |
| `counselor_slot_id` | INTEGER | yes |  |  |
| `is_emergency` | tinyint(1) | no |  | default `0` |

Indexes: `appointments_counselor_slot_unique`, `appointments_anonymous_id_unique`, `appointments_anonymous_status_idx`, `idx_appointments_counselor_scheduled_status`, `appointments_scheduled_at_status_index`, `appointments_student_id_counselor_id_index`

### `backup_runs`

One row per automated backup, with checksum and verification state. Drives the admin backup panel.

| Column | Type | Null | Key | Notes |
| --- | --- | --- | --- | --- |
| `id` | INTEGER | no | PK |  |
| `status` | varchar | no |  | default `processing` |
| `file_path` | varchar | yes |  |  |
| `file_size_bytes` | INTEGER | no |  | default `0` |
| `checksum_sha256` | varchar | yes |  |  |
| `is_encrypted` | tinyint(1) | no |  | default `1` |
| `verification_status` | varchar | no |  | default `pending` |
| `error_message` | TEXT | yes |  |  |
| `started_at` | datetime | yes |  |  |
| `finished_at` | datetime | yes |  |  |
| `metadata` | TEXT | yes |  |  |
| `created_at` | datetime | yes |  |  |
| `updated_at` | datetime | yes |  |  |

Indexes: `backup_runs_verification_status_created_at_index`, `backup_runs_status_created_at_index`

### `calls`

Voice and video call attempts against an appointment, including who rang whom and when the call connected.

| Column | Type | Null | Key | Notes |
| --- | --- | --- | --- | --- |
| `id` | INTEGER | no | PK |  |
| `appointment_id` | INTEGER | no | FK | → `appointments.id` |
| `student_id` | INTEGER | no | FK | → `users.id` |
| `counselor_id` | INTEGER | no | FK | → `users.id` |
| `status` | varchar | no |  | default `pending` |
| `call_type` | varchar | no |  | default `video` |
| `created_at` | datetime | yes |  |  |
| `updated_at` | datetime | yes |  |  |
| `caller_role` | varchar | no |  | default `student` |
| `expires_at` | datetime | yes |  |  |
| `connected_at` | datetime | yes |  |  |

Indexes: `calls_counselor_status_expires_idx`, `calls_student_status_expires_idx`, `calls_student_status_caller_created_idx`, `calls_appointment_id_status_index`, `calls_counselor_id_status_created_at_index`

### `chat_conversations`

AI assistant conversations (not counselling chat). One row per conversation thread.

| Column | Type | Null | Key | Notes |
| --- | --- | --- | --- | --- |
| `id` | INTEGER | no | PK |  |
| `user_id` | INTEGER | no | FK | → `users.id` |
| `title` | varchar | yes |  |  |
| `model` | varchar | no |  | default `nvidia/nemotron-nano-9b-v2:free` |
| `is_active` | tinyint(1) | no |  | default `1` |
| `last_message_at` | datetime | yes |  |  |
| `created_at` | datetime | yes |  |  |
| `updated_at` | datetime | yes |  |  |
| `ai_model_id` | INTEGER | yes |  |  |

Indexes: `chat_conversations_active_wellness_unique`, `chat_conversations_last_message_at_index`, `chat_conversations_ai_model_id_index`, `chat_conversations_user_id_is_active_index`

### `chat_files`

File attachments on counselling messages. `disk` records which filesystem disk holds the bytes.

> **Sensitivity:** Uploaded attachments, which may contain anything.

| Column | Type | Null | Key | Notes |
| --- | --- | --- | --- | --- |
| `id` | INTEGER | no | PK |  |
| `message_id` | INTEGER | no | FK | → `messages.id` |
| `file_name` | varchar | no |  |  |
| `file_path` | TEXT | no |  |  |
| `file_type` | varchar | no |  |  |
| `file_size` | INTEGER | no |  |  |
| `uploaded_at` | datetime | no |  | default `CURRENT_TIMESTAMP` |
| `disk` | varchar | yes |  |  |

### `chat_messages`

Turns within an AI assistant conversation.

| Column | Type | Null | Key | Notes |
| --- | --- | --- | --- | --- |
| `id` | INTEGER | no | PK |  |
| `conversation_id` | INTEGER | no | FK | → `chat_conversations.id` |
| `role` | varchar | no |  |  |
| `content` | TEXT | no |  |  |
| `created_at` | datetime | yes |  |  |
| `updated_at` | datetime | yes |  |  |

Indexes: `chat_messages_created_at_index`, `chat_messages_conversation_id_role_index`

### `counseling_sessions`

The central record: a counselling relationship between a student and a counsellor and/or peer counsellor. Nearly everything else hangs off this.

> **Sensitivity:** Clinical notes and AI summaries.

| Column | Type | Null | Key | Notes |
| --- | --- | --- | --- | --- |
| `id` | INTEGER | no | PK |  |
| `student_id` | INTEGER | no | FK | → `users.id` |
| `counselor_id` | INTEGER | yes | FK | → `users.id` |
| `status` | varchar | no |  | default `pending` |
| `session_type` | varchar | no |  | default `chat` |
| `notes` | TEXT | yes |  |  |
| `ai_summary` | TEXT | yes |  |  |
| `started_at` | datetime | yes |  |  |
| `ended_at` | datetime | yes |  |  |
| `created_at` | datetime | yes |  |  |
| `updated_at` | datetime | yes |  |  |
| `session_type_id` | INTEGER | yes |  |  |
| `session_status_id` | INTEGER | yes |  |  |
| `peer_counselor_id` | INTEGER | yes |  |  |
| `assigned_by` | INTEGER | yes |  |  |
| `assigned_role` | varchar | yes |  |  |
| `is_anonymous` | tinyint(1) | no |  | default `0` |
| `anonymous_id` | varchar | yes |  |  |
| `identity_revealed_at` | datetime | yes |  |  |
| `identity_revealed_by` | INTEGER | yes |  |  |

Indexes: `sessions_active_peer_unique`, `sessions_active_direct_unique`, `idx_sessions_student_chat_open`, `idx_sessions_peer_chat_open`, `idx_sessions_counselor_chat_open`, `counseling_sessions_anonymous_id_unique`, `counseling_sessions_anonymous_status_idx`, `counseling_sessions_assigned_role_status_idx`, `counseling_sessions_peer_counselor_status_idx`, `counseling_sessions_ended_at_index`, `counseling_sessions_started_at_index`, `counseling_sessions_counselor_id_session_status_id_index`, `counseling_sessions_student_id_session_status_id_index`

### `counselor_schedules`

A counsellor working pattern, one row per day of the week.

| Column | Type | Null | Key | Notes |
| --- | --- | --- | --- | --- |
| `id` | INTEGER | no | PK |  |
| `counselor_id` | INTEGER | no | FK | → `users.id` |
| `day_of_week` | INTEGER | no |  |  |
| `is_working_day` | tinyint(1) | no |  | default `1` |
| `start_time` | time | no |  | default `08:00:00` |
| `end_time` | time | no |  | default `16:00:00` |
| `break_start` | time | yes |  | default `13:00:00` |
| `break_end` | time | yes |  | default `14:00:00` |
| `slot_duration_minutes` | INTEGER | no |  | default `30` |
| `created_at` | datetime | yes |  |  |
| `updated_at` | datetime | yes |  |  |

Indexes: `counselor_schedules_working_idx`, `counselor_schedules_day_unique`

### `counselor_slots`

Concrete bookable slots generated from the schedules.

| Column | Type | Null | Key | Notes |
| --- | --- | --- | --- | --- |
| `id` | INTEGER | no | PK |  |
| `counselor_id` | INTEGER | no | FK | → `users.id` |
| `counselor_schedule_id` | INTEGER | yes | FK | → `counselor_schedules.id` |
| `appointment_id` | INTEGER | yes | FK | → `appointments.id` |
| `slot_date` | date | no |  |  |
| `day_of_week` | INTEGER | no |  |  |
| `start_time` | datetime | no |  |  |
| `end_time` | datetime | no |  |  |
| `status` | varchar | no |  | default `available` |
| `created_at` | datetime | yes |  |  |
| `updated_at` | datetime | yes |  |  |

Indexes: `counselor_slots_appointment_idx`, `counselor_slots_lookup_idx`, `counselor_slots_unique_time`

### `counselor_wellness_logs`

Counsellor self-care check-ins and burnout scoring.

| Column | Type | Null | Key | Notes |
| --- | --- | --- | --- | --- |
| `id` | INTEGER | no | PK |  |
| `counselor_id` | INTEGER | no | FK | → `users.id` |
| `mood_score` | INTEGER | yes |  |  |
| `stress_level` | INTEGER | yes |  |  |
| `burnout_index` | INTEGER | yes |  |  |
| `recommendations` | TEXT | yes |  |  |
| `notes` | TEXT | yes |  |  |
| `created_at` | datetime | yes |  |  |
| `updated_at` | datetime | yes |  |  |
| `check_in_answers` | TEXT | yes |  |  |
| `check_in_version` | varchar | yes |  |  |

### `data_access_logs`

Who read or wrote which record, written by `AuditDataAccess` on every protected request. The largest table in normal operation.

> **Sensitivity:** Reveals who looked at whom. Sensitive in itself.

| Column | Type | Null | Key | Notes |
| --- | --- | --- | --- | --- |
| `id` | INTEGER | no | PK |  |
| `user_id` | INTEGER | yes | FK | → `users.id` |
| `method` | varchar | no |  |  |
| `path` | varchar | no |  |  |
| `status_code` | INTEGER | yes |  |  |
| `resource_type` | varchar | yes |  |  |
| `resource_id` | varchar | yes |  |  |
| `ip_address` | varchar | yes |  |  |
| `user_agent` | TEXT | yes |  |  |
| `metadata` | TEXT | yes |  |  |
| `created_at` | datetime | yes |  |  |
| `updated_at` | datetime | yes |  |  |

Indexes: `data_access_logs_resource_type_resource_id_index`, `data_access_logs_path_created_at_index`, `data_access_logs_user_id_created_at_index`

### `diagnostic_questionnaires`

Versioned questionnaire definitions, questions stored as JSON.

| Column | Type | Null | Key | Notes |
| --- | --- | --- | --- | --- |
| `id` | INTEGER | no | PK |  |
| `title` | varchar | no |  |  |
| `description` | TEXT | no |  |  |
| `questions` | TEXT | no |  |  |
| `status` | varchar | no |  | default `active` |
| `version` | INTEGER | no |  | default `1` |
| `created_at` | datetime | yes |  |  |
| `updated_at` | datetime | yes |  |  |

### `diagnostics`

A student submission of a questionnaire with its scoring and recommendations.

> **Sensitivity:** Mental-health assessment responses and scores.

| Column | Type | Null | Key | Notes |
| --- | --- | --- | --- | --- |
| `id` | INTEGER | no | PK |  |
| `student_id` | INTEGER | no | FK | → `users.id` |
| `responses` | TEXT | no |  |  |
| `total_score` | INTEGER | no |  |  |
| `risk_level` | varchar | no |  |  |
| `category_scores` | TEXT | no |  |  |
| `ai_recommendations` | TEXT | no |  |  |
| `insights` | TEXT | yes |  |  |
| `is_anonymous` | tinyint(1) | no |  | default `0` |
| `anonymous_id` | varchar | yes |  |  |
| `created_at` | datetime | yes |  |  |
| `updated_at` | datetime | yes |  |  |

Indexes: `diagnostics_anonymous_id_unique`, `diagnostics_created_at_index`, `diagnostics_risk_level_index`, `diagnostics_student_id_index`

### `emergency_requests`

Out-of-hours and urgent help requests, with priority and assignment.

> **Sensitivity:** Crisis events and location.

| Column | Type | Null | Key | Notes |
| --- | --- | --- | --- | --- |
| `id` | INTEGER | no | PK |  |
| `student_id` | INTEGER | no | FK | → `users.id` |
| `counselor_id` | INTEGER | yes | FK | → `users.id` |
| `assigned_to` | INTEGER | yes | FK | → `users.id` |
| `requested_at` | datetime | no |  |  |
| `is_after_hours` | tinyint(1) | no |  | default `1` |
| `priority` | INTEGER | no |  | default `1` |
| `status` | varchar | no |  | default `queued` |
| `location` | varchar | yes |  |  |
| `reason` | TEXT | yes |  |  |
| `resolved_by` | INTEGER | yes | FK | → `users.id` |
| `resolved_at` | datetime | yes |  |  |
| `created_at` | datetime | yes |  |  |
| `updated_at` | datetime | yes |  |  |
| `counselor_slot_id` | INTEGER | yes |  |  |

Indexes: `emergency_requests_slot_status_idx`, `emergency_requests_counselor_idx`, `emergency_requests_student_idx`, `emergency_requests_queue_idx`

### `escalations`

A peer counsellor handing a session up to a professional counsellor, with severity and reason.

| Column | Type | Null | Key | Notes |
| --- | --- | --- | --- | --- |
| `id` | INTEGER | no | PK |  |
| `session_id` | INTEGER | no | FK | → `counseling_sessions.id` |
| `escalated_by` | INTEGER | no | FK | → `users.id` |
| `escalated_to` | INTEGER | yes | FK | → `users.id` |
| `escalation_type` | varchar | no |  | default `peer_to_counselor` |
| `severity` | varchar | no |  | default `high` |
| `reason` | TEXT | yes |  |  |
| `metadata` | TEXT | yes |  |  |
| `created_at` | datetime | yes |  |  |
| `updated_at` | datetime | yes |  |  |

Indexes: `escalations_escalation_type_created_at_index`, `escalations_escalated_by_created_at_index`

### `institution_accounts`

The allow-list of university email addresses permitted to hold a staff role, and the role each may hold.

| Column | Type | Null | Key | Notes |
| --- | --- | --- | --- | --- |
| `id` | INTEGER | no | PK |  |
| `email` | varchar | no |  |  |
| `role` | varchar | no |  |  |
| `approved` | tinyint(1) | no |  | default `1` |
| `is_active` | tinyint(1) | no |  | default `1` |
| `full_name` | varchar | yes |  |  |
| `id_number` | varchar | yes |  |  |
| `created_at` | datetime | yes |  |  |
| `updated_at` | datetime | yes |  |  |

Indexes: `institution_accounts_email_unique`, `institution_accounts_role_is_active_index`

### `intake_submissions`

First-contact intake form, including the risk questions and the derived urgency score.

> **Sensitivity:** Presenting concerns and risk answers.

| Column | Type | Null | Key | Notes |
| --- | --- | --- | --- | --- |
| `id` | INTEGER | no | PK |  |
| `user_id` | INTEGER | yes | FK | → `users.id` |
| `submitter_type` | varchar | no |  |  |
| `is_anonymous` | tinyint(1) | no |  | default `0` |
| `anonymous_id` | varchar | yes |  |  |
| `presenting_concerns` | TEXT | no |  |  |
| `risk_answers` | TEXT | yes |  |  |
| `consent_acknowledged` | tinyint(1) | no |  | default `0` |
| `risk_level` | varchar | no |  | default `low` |
| `urgency_score` | INTEGER | no |  | default `0` |
| `status` | varchar | no |  | default `new` |
| `assigned_to` | INTEGER | yes | FK | → `users.id` |
| `summary` | TEXT | yes |  |  |
| `created_at` | datetime | yes |  |  |
| `updated_at` | datetime | yes |  |  |

Indexes: `intake_submissions_user_id_created_at_index`, `intake_submissions_status_risk_level_index`, `intake_submissions_anonymous_id_unique`

### `legal_acceptances`

Immutable record that a user accepted a specific version of a specific document, with IP and user agent.

> **Sensitivity:** Evidence of consent. Must never be deleted or edited.

| Column | Type | Null | Key | Notes |
| --- | --- | --- | --- | --- |
| `id` | INTEGER | no | PK |  |
| `user_id` | INTEGER | no | FK | → `users.id` |
| `legal_document_id` | INTEGER | yes | FK | → `legal_documents.id` |
| `document_type` | varchar | no |  |  |
| `document_version` | varchar | no |  |  |
| `document_title` | varchar | yes |  |  |
| `context` | varchar | no |  | default `consent_gate` |
| `accepted_at` | datetime | no |  |  |
| `ip_address` | varchar | yes |  |  |
| `user_agent` | varchar | yes |  |  |
| `superseded_at` | datetime | yes |  |  |
| `created_at` | datetime | yes |  |  |
| `updated_at` | datetime | yes |  |  |

Indexes: `legal_acceptances_version_idx`, `legal_acceptances_accepted_at_index`, `legal_acceptances_user_id_document_type_index`

### `legal_declinations`

Immutable record that a user refused a document. Refusal signs the user out.

> **Sensitivity:** Evidence of refusal. Must never be deleted or edited.

| Column | Type | Null | Key | Notes |
| --- | --- | --- | --- | --- |
| `id` | INTEGER | no | PK |  |
| `user_id` | INTEGER | no | FK | → `users.id` |
| `document_type` | varchar | no |  |  |
| `document_version` | varchar | yes |  |  |
| `document_title` | varchar | yes |  |  |
| `context` | varchar | no |  | default `consent_gate` |
| `declined_at` | datetime | no |  |  |
| `ip_address` | varchar | yes |  |  |
| `user_agent` | varchar | yes |  |  |
| `created_at` | datetime | yes |  |  |
| `updated_at` | datetime | yes |  |  |

Indexes: `legal_declinations_document_type_document_version_index`, `legal_declinations_user_id_declined_at_index`

### `legal_documents`

Versioned legal texts. `is_current` marks the version in force; `requires_reconsent` decides whether a new version re-gates existing users.

| Column | Type | Null | Key | Notes |
| --- | --- | --- | --- | --- |
| `id` | INTEGER | no | PK |  |
| `type` | varchar | no |  |  |
| `version` | varchar | no |  |  |
| `title` | varchar | no |  |  |
| `summary` | varchar | yes |  |  |
| `body` | TEXT | no |  |  |
| `effective_at` | datetime | no |  |  |
| `is_current` | tinyint(1) | no |  | default `0` |
| `requires_acceptance` | tinyint(1) | no |  | default `1` |
| `applies_to_roles` | TEXT | yes |  |  |
| `requires_reconsent` | tinyint(1) | no |  | default `1` |
| `created_at` | datetime | yes |  |  |
| `updated_at` | datetime | yes |  |  |

Indexes: `legal_documents_type_is_current_index`, `legal_documents_type_version_unique`

### `login_logs`

Every sign-in attempt, successful or not, with method and failure reason.

> **Sensitivity:** IP addresses and sign-in history.

| Column | Type | Null | Key | Notes |
| --- | --- | --- | --- | --- |
| `id` | INTEGER | no | PK |  |
| `user_id` | INTEGER | yes | FK | → `users.id` |
| `email` | varchar | yes |  |  |
| `role` | varchar | yes |  |  |
| `auth_method` | varchar | no |  | default `password` |
| `success` | tinyint(1) | no |  | default `0` |
| `failure_reason` | varchar | yes |  |  |
| `ip_address` | varchar | yes |  |  |
| `user_agent` | TEXT | yes |  |  |
| `created_at` | datetime | yes |  |  |
| `updated_at` | datetime | yes |  |  |

Indexes: `login_logs_success_created_at_index`, `login_logs_email_created_at_index`

### `message_metadata`

Key/value metadata attached to AI assistant messages.

| Column | Type | Null | Key | Notes |
| --- | --- | --- | --- | --- |
| `id` | INTEGER | no | PK |  |
| `message_id` | INTEGER | no | FK | → `chat_messages.id` |
| `key` | varchar | no |  |  |
| `value` | TEXT | no |  |  |
| `type` | varchar | no |  | default `string` |
| `created_at` | datetime | yes |  |  |
| `updated_at` | datetime | yes |  |  |

### `messages`

Counselling chat messages. `sent_as_anonymous`, `sender_role` and `sender_name_snapshot` preserve how a message appeared when sent, even if identity is revealed later.

> **Sensitivity:** Counselling content. Highest sensitivity in the system.

| Column | Type | Null | Key | Notes |
| --- | --- | --- | --- | --- |
| `id` | INTEGER | no | PK |  |
| `session_id` | INTEGER | no | FK | → `counseling_sessions.id` |
| `sender_id` | INTEGER | no | FK | → `users.id` |
| `content` | TEXT | no |  |  |
| `message_type` | varchar | no |  | default `text` |
| `file_url` | varchar | yes |  |  |
| `is_encrypted` | tinyint(1) | no |  | default `1` |
| `created_at` | datetime | yes |  |  |
| `updated_at` | datetime | yes |  |  |
| `recipient_id` | INTEGER | yes |  |  |
| `seen_at` | datetime | yes |  |  |
| `has_file` | tinyint(1) | no |  | default `0` |
| `sent_as_anonymous` | tinyint(1) | no |  | default `0` |
| `case_id` | INTEGER | yes |  |  |
| `sender_role` | varchar | yes |  |  |
| `sender_name_snapshot` | varchar | yes |  |  |

Indexes: `messages_session_recipient_seen_idx`, `messages_session_recipient_seen_id_idx`, `messages_session_id_sender_id_index`, `messages_session_id_id_index`, `messages_session_id_created_at_index`, `messages_sender_role_index`, `messages_recipient_seen_session_idx`, `messages_recipient_seen_id_idx`, `messages_recipient_id_id_idx`, `messages_created_at_index`, `messages_case_id_index`, `idx_messages_session_sender_created_at`, `idx_messages_sender_created_at`

### `migrations`

Laravel migration ledger. Do not edit.

| Column | Type | Null | Key | Notes |
| --- | --- | --- | --- | --- |
| `id` | INTEGER | no | PK |  |
| `migration` | varchar | no |  |  |
| `batch` | INTEGER | no |  |  |

### `notification_types`

Catalogue of notification kinds and their default channels.

| Column | Type | Null | Key | Notes |
| --- | --- | --- | --- | --- |
| `id` | INTEGER | no | PK |  |
| `name` | varchar | no |  |  |
| `display_name` | varchar | no |  |  |
| `description` | TEXT | yes |  |  |
| `color` | varchar | yes |  |  |
| `icon` | varchar | yes |  |  |
| `is_active` | tinyint(1) | no |  | default `1` |
| `is_system` | tinyint(1) | no |  | default `0` |
| `default_template` | varchar | yes |  |  |
| `channels` | TEXT | yes |  |  |
| `created_at` | datetime | yes |  |  |
| `updated_at` | datetime | yes |  |  |

### `notifications`

In-app notifications per user.

| Column | Type | Null | Key | Notes |
| --- | --- | --- | --- | --- |
| `id` | INTEGER | no | PK |  |
| `user_id` | INTEGER | no | FK | → `users.id` |
| `title` | varchar | no |  |  |
| `message` | TEXT | no |  |  |
| `type` | varchar | no |  | default `info` |
| `read` | tinyint(1) | no |  | default `0` |
| `created_at` | datetime | yes |  |  |
| `updated_at` | datetime | yes |  |  |
| `notification_type_id` | INTEGER | yes |  |  |
| `meta` | TEXT | yes |  |  |

Indexes: `notifications_read_created_at_index`, `notifications_user_id_notification_type_id_index`

### `oauth_login_tickets`

Single-use, hashed, short-lived tickets that convert a completed Google sign-in into an API token.

| Column | Type | Null | Key | Notes |
| --- | --- | --- | --- | --- |
| `id` | INTEGER | no | PK |  |
| `user_id` | INTEGER | no | FK | → `users.id` |
| `ticket_hash` | varchar | no |  |  |
| `expires_at` | datetime | no |  |  |
| `consumed_at` | datetime | yes |  |  |
| `created_at` | datetime | yes |  |  |
| `updated_at` | datetime | yes |  |  |

Indexes: `oauth_login_tickets_consumed_at_index`, `oauth_login_tickets_expires_at_index`, `oauth_login_tickets_ticket_hash_unique`, `oauth_login_tickets_user_id_expires_at_index`

### `panic_logs`

Panic-button presses, their location and resolution.

> **Sensitivity:** Crisis events and location.

| Column | Type | Null | Key | Notes |
| --- | --- | --- | --- | --- |
| `id` | INTEGER | no | PK |  |
| `student_id` | INTEGER | no | FK | → `users.id` |
| `location` | varchar | yes |  |  |
| `resolved` | tinyint(1) | no |  | default `0` |
| `resolved_by` | INTEGER | yes | FK | → `users.id` |
| `resolved_at` | datetime | yes |  |  |
| `created_at` | datetime | yes |  |  |
| `updated_at` | datetime | yes |  |  |

Indexes: `panic_logs_location_index`, `panic_logs_student_id_created_at_index`

### `peer_assignments`

History of peer counsellor assignment to a session, including unassignment.

| Column | Type | Null | Key | Notes |
| --- | --- | --- | --- | --- |
| `id` | INTEGER | no | PK |  |
| `session_id` | INTEGER | no | FK | → `counseling_sessions.id` |
| `peer_counselor_id` | INTEGER | no | FK | → `users.id` |
| `assigned_by` | INTEGER | yes | FK | → `users.id` |
| `status` | varchar | no |  | default `active` |
| `assigned_at` | datetime | no |  | default `CURRENT_TIMESTAMP` |
| `unassigned_at` | datetime | yes |  |  |
| `notes` | TEXT | yes |  |  |
| `created_at` | datetime | yes |  |  |
| `updated_at` | datetime | yes |  |  |

Indexes: `peer_assignments_active_unique`, `peer_assignments_session_id_status_index`, `peer_assignments_peer_counselor_id_status_index`

### `personal_access_tokens`

Sanctum API tokens, extended with device identity, IP, last activity and whether 2FA has been cleared on this token.

> **Sensitivity:** Hashed API credentials and device/IP history.

| Column | Type | Null | Key | Notes |
| --- | --- | --- | --- | --- |
| `id` | INTEGER | no | PK |  |
| `tokenable_type` | varchar | no |  |  |
| `tokenable_id` | INTEGER | no |  |  |
| `name` | varchar | no |  |  |
| `token` | varchar | no |  |  |
| `abilities` | TEXT | yes |  |  |
| `last_used_at` | datetime | yes |  |  |
| `expires_at` | datetime | yes |  |  |
| `created_at` | datetime | yes |  |  |
| `updated_at` | datetime | yes |  |  |
| `two_factor_passed_at` | datetime | yes |  |  |
| `device_id` | varchar | yes |  |  |
| `device_name` | varchar | yes |  |  |
| `ip_address` | varchar | yes |  |  |
| `user_agent` | TEXT | yes |  |  |
| `last_activity_at` | datetime | yes |  |  |

Indexes: `personal_access_tokens_last_activity_at_index`, `personal_access_tokens_device_id_index`, `personal_access_tokens_two_factor_passed_at_index`, `personal_access_tokens_token_unique`, `personal_access_tokens_tokenable_type_tokenable_id_index`

### `pre_session_check_ins`

A student mood and goal check-in taken immediately before a session, with a crisis flag.

> **Sensitivity:** Mood, stress and crisis flag.

| Column | Type | Null | Key | Notes |
| --- | --- | --- | --- | --- |
| `id` | INTEGER | no | PK |  |
| `student_id` | INTEGER | no | FK | → `users.id` |
| `counselor_id` | INTEGER | yes | FK | → `users.id` |
| `appointment_id` | INTEGER | yes | FK | → `appointments.id` |
| `session_id` | INTEGER | yes | FK | → `counseling_sessions.id` |
| `mood` | varchar | no |  |  |
| `mood_score` | INTEGER | no |  | default `3` |
| `energy_level` | INTEGER | no |  | default `3` |
| `stress_level` | INTEGER | no |  | default `3` |
| `primary_concerns` | TEXT | yes |  |  |
| `session_goal` | varchar | yes |  |  |
| `student_notes` | TEXT | yes |  |  |
| `is_crisis` | tinyint(1) | no |  | default `0` |
| `created_at` | datetime | yes |  |  |
| `updated_at` | datetime | yes |  |  |

Indexes: `pre_session_check_ins_session_id_index`, `pre_session_check_ins_appointment_id_index`, `pre_session_check_ins_counselor_id_created_at_index`, `pre_session_check_ins_student_id_created_at_index`

### `profiles`

Per-user profile: display name, ID number, avatar, anonymous mode, peer availability.

| Column | Type | Null | Key | Notes |
| --- | --- | --- | --- | --- |
| `id` | INTEGER | no | PK |  |
| `user_id` | INTEGER | no | FK | → `users.id` |
| `full_name` | varchar | yes |  |  |
| `id_number` | varchar | yes |  |  |
| `avatar_url` | varchar | yes |  |  |
| `anonymous_mode` | tinyint(1) | no |  | default `0` |
| `created_at` | datetime | yes |  |  |
| `updated_at` | datetime | yes |  |  |
| `peer_available` | tinyint(1) | no |  | default `1` |

Indexes: `profiles_peer_available_index`, `profiles_user_id_index`, `profiles_user_id_unique`

### `projects`

Not part of the counselling product. Scaffolding left from the starter template.

| Column | Type | Null | Key | Notes |
| --- | --- | --- | --- | --- |
| `id` | INTEGER | no | PK |  |
| `name` | varchar | no |  |  |
| `client` | varchar | no |  |  |
| `deadline` | date | yes |  |  |
| `status` | varchar | no |  | default `active` |
| `created_at` | datetime | yes |  |  |
| `updated_at` | datetime | yes |  |  |

### `push_subscriptions`

Web Push endpoints and keys per user.

| Column | Type | Null | Key | Notes |
| --- | --- | --- | --- | --- |
| `id` | INTEGER | no | PK |  |
| `user_id` | INTEGER | no | FK | → `users.id` |
| `endpoint` | varchar | no |  |  |
| `p256dh_key` | TEXT | no |  |  |
| `auth_key` | TEXT | no |  |  |
| `content_encoding` | varchar | yes |  |  |
| `created_at` | datetime | yes |  |  |
| `updated_at` | datetime | yes |  |  |

Indexes: `push_subscriptions_endpoint_unique`, `push_subscriptions_user_id_created_at_index`

### `referral_events`

Timeline of what happened to a referral.

| Column | Type | Null | Key | Notes |
| --- | --- | --- | --- | --- |
| `id` | INTEGER | no | PK |  |
| `referral_id` | INTEGER | no | FK | → `referrals.id` |
| `actor_id` | INTEGER | yes | FK | → `users.id` |
| `event_type` | varchar | no |  |  |
| `notes` | TEXT | yes |  |  |
| `metadata` | TEXT | yes |  |  |
| `created_at` | datetime | yes |  |  |
| `updated_at` | datetime | yes |  |  |

Indexes: `referral_events_event_type_created_at_index`, `referral_events_referral_id_created_at_index`

### `referrals`

Referral of a student to or from an external service, with the consent granted and exactly which fields were shared.

> **Sensitivity:** Shared clinical information and the consent for it.

| Column | Type | Null | Key | Notes |
| --- | --- | --- | --- | --- |
| `id` | INTEGER | no | PK |  |
| `session_id` | INTEGER | yes | FK | → `counseling_sessions.id` |
| `intake_submission_id` | INTEGER | yes | FK | → `intake_submissions.id` |
| `student_id` | INTEGER | yes | FK | → `users.id` |
| `referred_by` | INTEGER | no | FK | → `users.id` |
| `direction` | varchar | no |  |  |
| `target_service` | varchar | no |  |  |
| `destination_details` | TEXT | yes |  |  |
| `consent_granted` | tinyint(1) | no |  | default `0` |
| `shared_fields` | TEXT | yes |  |  |
| `status` | varchar | no |  | default `pending` |
| `referred_at` | datetime | yes |  |  |
| `closed_at` | datetime | yes |  |  |
| `outcome_notes` | TEXT | yes |  |  |
| `created_at` | datetime | yes |  |  |
| `updated_at` | datetime | yes |  |  |

Indexes: `referrals_direction_status_index`, `referrals_student_id_status_created_at_index`

### `risk_alerts`

Alerts raised from an intake submission, with acknowledgement.

| Column | Type | Null | Key | Notes |
| --- | --- | --- | --- | --- |
| `id` | INTEGER | no | PK |  |
| `intake_submission_id` | INTEGER | no | FK | → `intake_submissions.id` |
| `severity` | varchar | no |  | default `high` |
| `status` | varchar | no |  | default `open` |
| `triggered_at` | datetime | yes |  |  |
| `acknowledged_at` | datetime | yes |  |  |
| `acknowledged_by` | INTEGER | yes | FK | → `users.id` |
| `metadata` | TEXT | yes |  |  |
| `created_at` | datetime | yes |  |  |
| `updated_at` | datetime | yes |  |  |

### `roles`

Role catalogue with level and permission metadata.

| Column | Type | Null | Key | Notes |
| --- | --- | --- | --- | --- |
| `id` | INTEGER | no | PK |  |
| `name` | varchar | no |  |  |
| `display_name` | varchar | no |  |  |
| `description` | TEXT | yes |  |  |
| `color` | varchar | yes |  |  |
| `icon` | varchar | yes |  |  |
| `is_active` | tinyint(1) | no |  | default `1` |
| `requires_approval` | tinyint(1) | no |  | default `0` |
| `level` | INTEGER | no |  | default `0` |
| `permissions` | TEXT | yes |  |  |
| `created_at` | datetime | yes |  |  |
| `updated_at` | datetime | yes |  |  |

### `session_statuses`

Lookup for session status values.

| Column | Type | Null | Key | Notes |
| --- | --- | --- | --- | --- |
| `id` | INTEGER | no | PK |  |
| `name` | varchar | no |  |  |
| `display_name` | varchar | no |  |  |
| `description` | TEXT | yes |  |  |
| `color` | varchar | yes |  |  |
| `icon` | varchar | yes |  |  |
| `is_active` | tinyint(1) | no |  | default `1` |
| `is_terminal` | tinyint(1) | no |  | default `0` |
| `order` | INTEGER | no |  | default `0` |
| `created_at` | datetime | yes |  |  |
| `updated_at` | datetime | yes |  |  |

### `session_types`

Lookup for session type values.

| Column | Type | Null | Key | Notes |
| --- | --- | --- | --- | --- |
| `id` | INTEGER | no | PK |  |
| `name` | varchar | no |  |  |
| `display_name` | varchar | no |  |  |
| `description` | TEXT | yes |  |  |
| `icon` | varchar | yes |  |  |
| `is_active` | tinyint(1) | no |  | default `1` |
| `max_duration_minutes` | INTEGER | yes |  |  |
| `capabilities` | TEXT | yes |  |  |
| `created_at` | datetime | yes |  |  |
| `updated_at` | datetime | yes |  |  |

### `student_mood_logs`

One mood entry per student per day.

| Column | Type | Null | Key | Notes |
| --- | --- | --- | --- | --- |
| `id` | INTEGER | no | PK |  |
| `student_id` | INTEGER | no | FK | → `users.id` |
| `mood` | varchar | no |  |  |
| `logged_on` | date | no |  |  |
| `created_at` | datetime | yes |  |  |
| `updated_at` | datetime | yes |  |  |

Indexes: `student_mood_logs_student_id_created_at_index`, `student_mood_logs_student_id_logged_on_unique`

### `sync_runs`

One row per integration import run, with counts and errors.

| Column | Type | Null | Key | Notes |
| --- | --- | --- | --- | --- |
| `id` | INTEGER | no | PK |  |
| `source` | varchar | no |  |  |
| `run_type` | varchar | no |  |  |
| `status` | varchar | no |  | default `processing` |
| `received_count` | INTEGER | no |  | default `0` |
| `processed_count` | INTEGER | no |  | default `0` |
| `failed_count` | INTEGER | no |  | default `0` |
| `error_summary` | TEXT | yes |  |  |
| `started_at` | datetime | yes |  |  |
| `finished_at` | datetime | yes |  |  |
| `metadata` | TEXT | yes |  |  |
| `created_at` | datetime | yes |  |  |
| `updated_at` | datetime | yes |  |  |

Indexes: `sync_runs_status_created_at_index`, `sync_runs_source_run_type_created_at_index`

### `system_settings`

Runtime settings an administrator can change without a deploy — including the switches the scheduler reads.

| Column | Type | Null | Key | Notes |
| --- | --- | --- | --- | --- |
| `id` | INTEGER | no | PK |  |
| `key` | varchar | no |  |  |
| `value` | TEXT | yes |  |  |
| `category` | varchar | yes |  |  |
| `created_at` | datetime | yes |  |  |
| `updated_at` | datetime | yes |  |  |

### `tip_deliveries`

Which wellness tip was delivered to which user on which day, so a tip is not repeated.

| Column | Type | Null | Key | Notes |
| --- | --- | --- | --- | --- |
| `id` | INTEGER | no | PK |  |
| `user_id` | INTEGER | no | FK | → `users.id` |
| `tip_id` | INTEGER | no | FK | → `tips.id` |
| `delivered_on` | date | no |  |  |
| `audience` | varchar | no |  |  |
| `mood` | varchar | yes |  |  |
| `personalized` | tinyint(1) | no |  | default `0` |
| `notification_id` | INTEGER | yes | FK | → `notifications.id` |
| `created_at` | datetime | yes |  |  |
| `updated_at` | datetime | yes |  |  |

Indexes: `tip_deliveries_tip_id_delivered_on_index`, `tip_deliveries_user_id_delivered_on_unique`

### `tip_favorites`

Tips a user has saved.

| Column | Type | Null | Key | Notes |
| --- | --- | --- | --- | --- |
| `id` | INTEGER | no | PK |  |
| `user_id` | INTEGER | no | FK | → `users.id` |
| `tip_id` | INTEGER | no | FK | → `tips.id` |
| `created_at` | datetime | yes |  |  |
| `updated_at` | datetime | yes |  |  |

### `tips`

The wellness tip library.

| Column | Type | Null | Key | Notes |
| --- | --- | --- | --- | --- |
| `id` | INTEGER | no | PK |  |
| `title` | varchar | no |  |  |
| `content` | TEXT | no |  |  |
| `category` | varchar | no |  |  |
| `audience` | varchar | no |  | default `all` |
| `mood_tags` | TEXT | yes |  |  |
| `priority` | INTEGER | no |  | default `0` |
| `is_active` | tinyint(1) | no |  | default `1` |
| `created_at` | datetime | yes |  |  |
| `updated_at` | datetime | yes |  |  |

Indexes: `tips_is_active_index`, `tips_audience_is_active_priority_index`

### `user_roles`

Which roles a user holds and whether each is approved. A staff role is inert until approved.

| Column | Type | Null | Key | Notes |
| --- | --- | --- | --- | --- |
| `id` | INTEGER | no | PK |  |
| `user_id` | INTEGER | no | FK | → `users.id` |
| `role` | varchar | no |  |  |
| `approved` | tinyint(1) | no |  | default `0` |
| `created_at` | datetime | yes |  |  |
| `updated_at` | datetime | yes |  |  |
| `role_id` | INTEGER | yes |  |  |

Indexes: `user_roles_user_id_role_id_index`, `user_roles_user_id_role_unique`

### `user_two_factor_methods`

Enrolled 2FA methods. Secrets and recovery codes are stored encrypted.

> **Sensitivity:** Authentication secrets (encrypted at rest).

| Column | Type | Null | Key | Notes |
| --- | --- | --- | --- | --- |
| `id` | INTEGER | no | PK |  |
| `user_id` | INTEGER | no | FK | → `users.id` |
| `method` | varchar | no |  | default `totp` |
| `secret_encrypted` | TEXT | no |  |  |
| `recovery_codes_encrypted` | TEXT | yes |  |  |
| `verified_at` | datetime | yes |  |  |
| `created_at` | datetime | yes |  |  |
| `updated_at` | datetime | yes |  |  |

Indexes: `user_two_factor_methods_user_id_verified_at_index`, `user_two_factor_methods_user_id_method_unique`

### `users`

Credentials and account-level flags, including the age attestation and guardian consent fields.

| Column | Type | Null | Key | Notes |
| --- | --- | --- | --- | --- |
| `id` | INTEGER | no | PK |  |
| `email` | varchar | no |  |  |
| `email_verified_at` | datetime | yes |  |  |
| `password` | varchar | no |  |  |
| `remember_token` | varchar | yes |  |  |
| `created_at` | datetime | yes |  |  |
| `updated_at` | datetime | yes |  |  |
| `last_seen_at` | datetime | yes |  |  |
| `web_push_enabled` | tinyint(1) | no |  | default `1` |
| `needs_assessment` | tinyint(1) | no |  | default `1` |
| `email_notifications_enabled` | tinyint(1) | no |  | default `1` |
| `age_attested_at` | datetime | yes |  |  |
| `age_attestation` | varchar | yes |  |  |
| `guardian_name` | varchar | yes |  |  |
| `guardian_email` | varchar | yes |  |  |
| `guardian_consent_at` | datetime | yes |  |  |

Indexes: `users_last_seen_at_index`, `users_email_unique`

## Conventions worth knowing before you query

**Anonymity is a property of the row, not of the account.** A student may act
anonymously in one session and openly in another. `is_anonymous` plus
`anonymous_id` appear on `counseling_sessions`, `appointments`, `diagnostics`
and `intake_submissions`; `messages` additionally carries
`sent_as_anonymous`, `sender_role` and `sender_name_snapshot` so a message
keeps the identity it was sent under even after
`identity_revealed_at` is set on the session. Any report that joins straight
through to `profiles.full_name` will de-anonymise rows the student expected to
stay anonymous — use the snapshot columns.

**A role is not a permission until it is approved.** `user_roles.approved`
gates every staff role. A counsellor account that exists but is unapproved can
sign in and do nothing.

**Consent is evidentiary.** `legal_acceptances` and `legal_declinations` are
append-only by convention. `superseded_at` marks an acceptance that a newer
document version replaced; the row itself stays. Never `DELETE` from these
tables, including during data clean-up — the university's defence that a user
agreed rests on them.

**The audit tables grow without limit.** `data_access_logs` gains a row per
protected request and is the first table to need attention on a small disk. See
[OPERATIONS.md](OPERATIONS.md#log-and-table-growth).

**Lookup tables are mostly unused.** `session_types`, `session_statuses`,
`notification_types` and `roles` were introduced by a normalisation migration,
but the application still reads the string columns (`counseling_sessions.status`,
`.session_type`, `user_roles.role`). Treat the string columns as authoritative
and the lookup tables as not yet wired in.

**`projects` is not part of this product.** It is scaffolding from the starter
template, with routes still mounted. It can be removed once nothing references it.
