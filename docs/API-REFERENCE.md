# API reference

Every HTTP endpoint the Mindful AU backend exposes, grouped by what it is for.
Generated from `php artisan route:list` against the application in this
repository, so this is the routing table itself rather than a description of it.

**205 API endpoints** across 45 controllers.

- Base path: `/api`
- Production base URL: `https://<api-host>/api` — the value the frontend is
  built with as `VITE_API_URL`.
- Request and response bodies are JSON unless a route is documented as an
  upload or a file download.
- Authentication is a Laravel Sanctum bearer token: `Authorization: Bearer <token>`.

## How to read the tables

| Column | Meaning |
| --- | --- |
| **Method** | HTTP verb. `GET` rows also answer `HEAD`. |
| **Path** | Full path including the `/api` prefix. `{id}` is a numeric primary key unless stated otherwise. |
| **Auth** | `Sanctum` means a bearer token is required; `public` means the route is reachable without one. |
| **Role** | Which role may call it. "any signed-in role" means the route itself does not check a role — the controller still scopes the data to the caller. |
| **Rate limit** | The named limiter applied. `api` is the default limiter. Limits are listed in [SECURITY.md](SECURITY.md#rate-limiting). |

## The middleware every protected route runs

193 of the 205 endpoints sit behind the same chain, in this order.
Reading it once here saves repeating it on every row.

1. **`Authenticate:sanctum`** — rejects a missing, unknown or expired bearer token with `401`.
2. **`TrackDeviceSession`** — stamps the calling token with its device, IP and last activity. This is what populates the "signed-in devices" screen.
3. **`EnforceSessionTimeout`** — when the `session_timeout` system setting is on, signs out a token idle longer than `ADMIN_SESSION_TIMEOUT_MINUTES` (default 30).
4. **`AuditAdminActions`** — records privileged actions to `activity_logs`.
5. **`AuditDataAccess`** — records who read or wrote which record to `data_access_logs`.
6. **`RequireCounselorTwoFactor`** — a counsellor or peer-counsellor token that has not cleared 2FA is refused.
7. **`RequireLegalConsent`** — a user who has not accepted the current legal documents is refused.

A `403` from step 6 or 7 is not a permission failure to retry. It means the
client must send the user to the 2FA screen or the consent gate first; the
frontend's Axios interceptor does exactly that.

## Standard responses

| Status | Body | Meaning |
| --- | --- | --- |
| `401` | `{"message": "Unauthenticated."}` | No valid token. |
| `403` | `{"message": "...", "code": "two_factor_required"}` | 2FA not cleared on this token. |
| `403` | `{"message": "...", "code": "legal_consent_required"}` | Current legal documents not accepted. |
| `403` | `{"message": "This action is unauthorized."}` | Role or ownership check failed. |
| `404` | `{"message": "..."}` | Record missing, or deliberately hidden from this caller. |
| `409` | `{"message": "...", "code": "..."}` | Conflicts with current state — see the route. |
| `422` | `{"message": "...", "errors": {"field": ["..."]}}` | Validation failure. |
| `429` | `{"message": "Too Many Attempts."}` | Rate limited; honour `Retry-After`. |

`API_EXPOSE_ERROR_DETAILS` controls whether `500` responses carry the exception
message. It must be **off** in production.

## Authentication and session

| Method | Path | Auth | Role | Rate limit |
| --- | --- | --- | --- | --- |
| `POST` | `/api/auth/2fa/setup` | Sanctum | any signed-in role | `auth-login` |
| `GET` | `/api/auth/2fa/status` | Sanctum | any signed-in role | `api` |
| `POST` | `/api/auth/2fa/verify` | Sanctum | any signed-in role | `auth-login` |
| `GET` | `/api/auth/google` | public | any signed-in role | `api` |
| `GET` | `/api/auth/google/callback` | public | any signed-in role | `api` |
| `POST` | `/api/auth/google/exchange-ticket` | public | any signed-in role | `oauth-ticket-exchange` |
| `GET` | `/api/auth/sessions` | Sanctum | any signed-in role | `api` |
| `POST` | `/api/auth/sessions/logout-others` | Sanctum | any signed-in role | `api` |
| `DELETE` | `/api/auth/sessions/{sessionId}` | Sanctum | any signed-in role | `api` |
| `POST` | `/api/login` | public | any signed-in role | `auth-login` |
| `POST` | `/api/logout` | Sanctum | any signed-in role | `api` |
| `GET` | `/api/me` | Sanctum | any signed-in role | `api` |
| `POST` | `/api/me/presence` | Sanctum | any signed-in role | `presence` |
| `POST` | `/api/refresh` | Sanctum | any signed-in role | `api` |
| `POST` | `/api/register` | public | any signed-in role | `auth-register` |

- `/api/auth/google` — Starts the Google OAuth redirect. The only student sign-in route.
- `/api/auth/google/exchange-ticket` — Exchanges a one-time OAuth ticket for a Sanctum token. Tickets are single-use and expire after `OAUTH_LOGIN_TICKET_TTL_SECONDS`.

## Legal consent

| Method | Path | Auth | Role | Rate limit |
| --- | --- | --- | --- | --- |
| `GET` | `/api/legal/acceptances` | Sanctum | any signed-in role | `api` |
| `POST` | `/api/legal/consent` | Sanctum | any signed-in role | `30,1` |
| `POST` | `/api/legal/decline` | Sanctum | any signed-in role | `30,1` |
| `GET` | `/api/legal/documents` | public | any signed-in role | `60,1` |
| `GET` | `/api/legal/documents/{type}` | public | any signed-in role | `60,1` |
| `GET` | `/api/legal/status` | Sanctum | any signed-in role | `api` |
| `POST` | `/api/legal/withdraw` | Sanctum | any signed-in role | `10,1` |

- `/api/legal/decline` — Records a declination and signs the user out. Declining is a supported outcome, not an error.
- `/api/legal/withdraw` — Withdraws a previously given consent. Rate limited to 10/min.

## Profile and users

| Method | Path | Auth | Role | Rate limit |
| --- | --- | --- | --- | --- |
| `GET` | `/api/institution-accounts` | Sanctum | admin | `api` |
| `POST` | `/api/institution-accounts` | Sanctum | admin | `api` |
| `DELETE` | `/api/institution-accounts/{id}` | Sanctum | admin | `api` |
| `PUT` | `/api/institution-accounts/{id}` | Sanctum | admin | `api` |
| `GET` | `/api/profile` | Sanctum | any signed-in role | `api` |
| `PUT` | `/api/profile` | Sanctum | any signed-in role | `api` |
| `GET` | `/api/users` | Sanctum | admin | `api` |
| `GET` | `/api/users/counselors` | Sanctum | any signed-in role | `api` |
| `POST` | `/api/users/counselors/approve-bulk` | Sanctum | admin | `api` |
| `DELETE` | `/api/users/counselors/{id}` | Sanctum | admin | `api` |
| `POST` | `/api/users/counselors/{id}/approve` | Sanctum | admin | `api` |
| `POST` | `/api/users/counselors/{id}/reject` | Sanctum | admin | `api` |
| `GET` | `/api/users/peer-counselors` | Sanctum | any signed-in role | `api` |
| `GET` | `/api/users/students` | Sanctum | any signed-in role | `api` |

## Counselling sessions

| Method | Path | Auth | Role | Rate limit |
| --- | --- | --- | --- | --- |
| `GET` | `/api/appointments/{id}/session` | Sanctum | any signed-in role | `messages-read` |
| `GET` | `/api/sessions` | Sanctum | any signed-in role | `api` |
| `POST` | `/api/sessions` | Sanctum | any signed-in role | `api` |
| `GET` | `/api/sessions/chat-list` | Sanctum | any signed-in role | `messages-read` |
| `POST` | `/api/sessions/counselor` | Sanctum | any signed-in role | `api` |
| `POST` | `/api/sessions/walk-in` | Sanctum | any signed-in role | `messages-write` |
| `POST` | `/api/sessions/{id}/assign-peer` | Sanctum | any signed-in role | `messages-write` |
| `PATCH` | `/api/sessions/{id}/chat-anonymity` | Sanctum | any signed-in role | `messages-write` |
| `POST` | `/api/sessions/{id}/escalate` | Sanctum | any signed-in role | `messages-write` |
| `POST` | `/api/sessions/{id}/flag-urgent` | Sanctum | any signed-in role | `messages-write` |
| `DELETE` | `/api/sessions/{id}/note` | Sanctum | any signed-in role | `messages-write` |
| `PUT` | `/api/sessions/{id}/note` | Sanctum | any signed-in role | `messages-write` |
| `POST` | `/api/sessions/{id}/panic-escalate` | Sanctum | any signed-in role | `messages-write` |
| `POST` | `/api/sessions/{id}/reveal-identity` | Sanctum | any signed-in role | `messages-write` |
| `POST` | `/api/sessions/{id}/touch` | Sanctum | any signed-in role | `session-touch` |
| `POST` | `/api/sessions/{id}/unassign-peer` | Sanctum | any signed-in role | `messages-write` |
| `DELETE` | `/api/sessions/{session}` | Sanctum | any signed-in role | `api` |
| `GET` | `/api/sessions/{session}` | Sanctum | any signed-in role | `api` |
| `PUT|PATCH` | `/api/sessions/{session}` | Sanctum | any signed-in role | `api` |

## Messaging

| Method | Path | Auth | Role | Rate limit |
| --- | --- | --- | --- | --- |
| `GET` | `/api/chat/files/{chatFile}/content` | public | any signed-in role | `api` |
| `GET` | `/api/chat/incoming-digest` | Sanctum | any signed-in role | `messages-read` |
| `GET` | `/api/chat/messages` | Sanctum | any signed-in role | `messages-read` |
| `POST` | `/api/chat/upload-file` | Sanctum | any signed-in role | `messages-write` |
| `GET` | `/api/messages/{id}/attachment` | Sanctum | any signed-in role | `messages-read` |
| `GET` | `/api/messages/{id}/voice-note` | Sanctum | any signed-in role | `messages-read` |
| `GET` | `/api/messages/{id}/voice-note/stream` | Sanctum | any signed-in role | `messages-read` |
| `POST` | `/api/sessions/{id}/attachments` | Sanctum | any signed-in role | `messages-write` |
| `POST` | `/api/sessions/{id}/crisis-signal` | Sanctum | any signed-in role | `messages-write` |
| `GET` | `/api/sessions/{id}/messages` | Sanctum | any signed-in role | `messages-read` |
| `POST` | `/api/sessions/{id}/messages` | Sanctum | any signed-in role | `messages-write` |
| `POST` | `/api/sessions/{id}/messages/read` | Sanctum | any signed-in role | `messages-read` |
| `DELETE` | `/api/sessions/{id}/messages/{messageId}` | Sanctum | any signed-in role | `messages-write` |
| `GET` | `/api/sessions/{id}/typing` | Sanctum | any signed-in role | `messages-read` |
| `POST` | `/api/sessions/{id}/typing` | Sanctum | any signed-in role | `messages-write` |
| `POST` | `/api/sessions/{id}/voice-notes` | Sanctum | any signed-in role | `messages-write` |

- `/api/chat/files/{chatFile}/content` — Not token-authenticated. Authorised by a Laravel signed URL whose lifetime is `CHAT_UPLOAD_SIGNED_URL_MINUTES`.

## Appointments and scheduling

| Method | Path | Auth | Role | Rate limit |
| --- | --- | --- | --- | --- |
| `GET` | `/api/appointments` | Sanctum | any signed-in role | `api` |
| `POST` | `/api/appointments` | Sanctum | any signed-in role | `api` |
| `POST` | `/api/appointments/bulk-cancel` | Sanctum | any signed-in role | `messages-write` |
| `DELETE` | `/api/appointments/{appointment}` | Sanctum | any signed-in role | `api` |
| `GET` | `/api/appointments/{appointment}` | Sanctum | any signed-in role | `api` |
| `PUT|PATCH` | `/api/appointments/{appointment}` | Sanctum | any signed-in role | `api` |
| `POST` | `/api/appointments/{id}/reveal-identity` | Sanctum | any signed-in role | `messages-write` |
| `GET` | `/api/counselor-schedules` | Sanctum | any signed-in role | `messages-read` |
| `PUT` | `/api/counselor-schedules` | Sanctum | any signed-in role | `messages-write` |
| `GET` | `/api/counselor-slots` | Sanctum | any signed-in role | `messages-read` |
| `POST` | `/api/counselor-slots/generate` | Sanctum | any signed-in role | `messages-write` |

## Calls and ringing

| Method | Path | Auth | Role | Rate limit |
| --- | --- | --- | --- | --- |
| `GET` | `/api/counselor/incoming-calls` | Sanctum | counselor | `messages-read` |
| `PATCH` | `/api/counselor/incoming-calls/{counselingCall}` | Sanctum | counselor | `messages-write` |
| `GET` | `/api/counselor/session-reminders` | Sanctum | counselor | `messages-read` |
| `GET` | `/api/student/incoming-calls` | Sanctum | student | `messages-read` |
| `PATCH` | `/api/student/incoming-calls/{counselingCall}` | Sanctum | student | `messages-write` |
| `POST` | `/api/video-calls/authorize` | Sanctum | any signed-in role | `messages-write` |
| `POST` | `/api/video-calls/cancel` | Sanctum | any signed-in role | `messages-write` |
| `POST` | `/api/video-calls/end` | Sanctum | any signed-in role | `messages-write` |
| `POST` | `/api/video-calls/livekit-token` | Sanctum | any signed-in role | `messages-write` |

## Peer support and the spatial lounge

| Method | Path | Auth | Role | Rate limit |
| --- | --- | --- | --- | --- |
| `GET` | `/api/escalations` | Sanctum | admin, counselor | `api` |
| `POST` | `/api/escalations/{id}/resolve` | Sanctum | admin, counselor | `api` |
| `GET` | `/api/peer/assigned-students` | Sanctum | peer_counselor | `api` |
| `PATCH` | `/api/peer/availability` | Sanctum | peer_counselor | `api` |
| `GET` | `/api/peer/dashboard` | Sanctum | peer_counselor | `api` |
| `GET` | `/api/peer/escalations` | Sanctum | peer_counselor | `api` |
| `POST` | `/api/peer/spatial-lounge/cancel-all` | Sanctum | peer_counselor | `messages-write` |
| `POST` | `/api/peer/spatial-lounge/token` | Sanctum | peer_counselor | `messages-write` |
| `DELETE` | `/api/sessions/{id}/spatial-lounge` | Sanctum | any signed-in role | `messages-write` |
| `POST` | `/api/sessions/{id}/spatial-lounge/cancel` | Sanctum | any signed-in role | `messages-write` |
| `POST` | `/api/sessions/{id}/spatial-lounge/request` | Sanctum | any signed-in role | `messages-write` |
| `GET` | `/api/sessions/{id}/spatial-lounge/status` | Sanctum | any signed-in role | `messages-read` |
| `POST` | `/api/sessions/{id}/spatial-lounge/token` | Sanctum | any signed-in role | `messages-write` |
| `GET` | `/api/student/active-spatial-lounge` | Sanctum | student | `messages-read` |

- `/api/sessions/{id}/spatial-lounge/token` — Refused with `409` and `code: lounge_not_open` when the caller is a student and the counsellor has not opened an invitation.

## Crisis and emergency

| Method | Path | Auth | Role | Rate limit |
| --- | --- | --- | --- | --- |
| `GET` | `/api/emergency-requests` | Sanctum | any signed-in role | `messages-read` |
| `POST` | `/api/emergency-requests` | Sanctum | any signed-in role | `messages-write` |
| `PATCH` | `/api/emergency-requests/{id}` | Sanctum | any signed-in role | `messages-write` |
| `GET` | `/api/panic-logs` | Sanctum | any signed-in role | `api` |
| `POST` | `/api/panic-logs` | Sanctum | any signed-in role | `api` |
| `PUT` | `/api/panic-logs/{id}` | Sanctum | any signed-in role | `api` |

## Intake, risk and referral

| Method | Path | Auth | Role | Rate limit |
| --- | --- | --- | --- | --- |
| `GET` | `/api/intake-submissions` | Sanctum | any signed-in role | `api` |
| `POST` | `/api/intake-submissions` | Sanctum | any signed-in role | `api` |
| `GET` | `/api/intake-submissions/{id}` | Sanctum | any signed-in role | `api` |
| `POST` | `/api/pre-session-check-in` | Sanctum | student | `api` |
| `GET` | `/api/pre-session-check-in/history` | Sanctum | any signed-in role | `api` |
| `GET` | `/api/pre-session-check-in/latest` | Sanctum | any signed-in role | `api` |
| `POST` | `/api/pre-session-check-in/request` | Sanctum | counselor | `api` |
| `GET` | `/api/referrals` | Sanctum | any signed-in role | `api` |
| `POST` | `/api/referrals` | Sanctum | any signed-in role | `api` |
| `GET` | `/api/referrals/{id}` | Sanctum | any signed-in role | `api` |
| `PATCH` | `/api/referrals/{id}` | Sanctum | any signed-in role | `api` |
| `POST` | `/api/referrals/{id}/events` | Sanctum | any signed-in role | `api` |
| `PATCH` | `/api/risk-alerts/{id}/acknowledge` | Sanctum | any signed-in role | `messages-write` |

## Assessment and diagnostics

| Method | Path | Auth | Role | Rate limit |
| --- | --- | --- | --- | --- |
| `GET` | `/api/ai-diagnostics` | Sanctum | any signed-in role | `api` |
| `GET` | `/api/ai-diagnostics/latest` | Sanctum | any signed-in role | `api` |
| `GET` | `/api/ai-diagnostics/summary` | Sanctum | any signed-in role | `api` |
| `GET` | `/api/ai-diagnostics/{id}` | Sanctum | any signed-in role | `api` |
| `POST` | `/api/appointments/{id}/analyze` | Sanctum | any signed-in role | `api` |
| `POST` | `/api/diagnostics/analyze` | Sanctum | any signed-in role | `diagnostics-submit` |
| `POST` | `/api/diagnostics/assign` | Sanctum | counselor | `api` |
| `GET` | `/api/diagnostics/counselor-dashboard` | Sanctum | counselor | `api` |
| `GET` | `/api/diagnostics/history` | Sanctum | any signed-in role | `api` |
| `GET` | `/api/diagnostics/latest` | Sanctum | any signed-in role | `api` |
| `GET` | `/api/diagnostics/questionnaire` | Sanctum | any signed-in role | `api` |
| `GET` | `/api/diagnostics/trends` | Sanctum | any signed-in role | `api` |
| `POST` | `/api/sessions/{id}/analyze` | Sanctum | any signed-in role | `api` |

## Wellbeing and tips

| Method | Path | Auth | Role | Rate limit |
| --- | --- | --- | --- | --- |
| `POST` | `/api/admin/add-tip` | Sanctum | admin | `api` |
| `DELETE` | `/api/admin/delete-tip/{tip}` | Sanctum | admin | `api` |
| `PUT` | `/api/admin/update-tip/{tip}` | Sanctum | admin | `api` |
| `GET` | `/api/counselor-wellness` | Sanctum | any signed-in role | `api` |
| `POST` | `/api/counselor-wellness` | Sanctum | any signed-in role | `api` |
| `POST` | `/api/counselor-wellness/health-check` | Sanctum | any signed-in role | `api` |
| `GET` | `/api/counselor-wellness/summary` | Sanctum | any signed-in role | `api` |
| `POST` | `/api/student-mood` | Sanctum | any signed-in role | `api` |
| `GET` | `/api/student-mood/today` | Sanctum | any signed-in role | `api` |
| `GET` | `/api/student-wellness/summary` | Sanctum | any signed-in role | `api` |
| `GET` | `/api/tips` | Sanctum | admin | `api` |
| `POST` | `/api/tips` | Sanctum | admin | `api` |
| `GET` | `/api/tips/today` | Sanctum | any signed-in role | `api` |
| `DELETE` | `/api/tips/{tip}` | Sanctum | admin | `api` |
| `PUT` | `/api/tips/{tip}` | Sanctum | admin | `api` |
| `GET` | `/api/wellness/tip` | Sanctum | any signed-in role | `api` |
| `GET` | `/api/wellness/tips/favorites` | Sanctum | any signed-in role | `api` |
| `DELETE` | `/api/wellness/tips/{tip}/favorite` | Sanctum | any signed-in role | `api` |
| `POST` | `/api/wellness/tips/{tip}/favorite` | Sanctum | any signed-in role | `api` |

## AI assistance

| Method | Path | Auth | Role | Rate limit |
| --- | --- | --- | --- | --- |
| `POST` | `/api/ai/wellness-chat` | Sanctum | any signed-in role | `ai-chat` |
| `GET` | `/api/ai/wellness-chat/history` | Sanctum | any signed-in role | `ai-read` |
| `GET` | `/api/ml/counselor-matches` | Sanctum | any signed-in role | `api` |
| `GET` | `/api/ml/health` | Sanctum | any signed-in role | `api` |
| `POST` | `/api/openrouter/chat` | Sanctum | any signed-in role | `ai-chat` |
| `GET` | `/api/openrouter/conversations` | Sanctum | any signed-in role | `ai-read` |
| `POST` | `/api/openrouter/conversations` | Sanctum | any signed-in role | `ai-chat` |
| `DELETE` | `/api/openrouter/conversations/{conversationId}` | Sanctum | any signed-in role | `ai-chat` |
| `GET` | `/api/openrouter/conversations/{conversationId}` | Sanctum | any signed-in role | `ai-read` |
| `GET` | `/api/openrouter/models` | Sanctum | any signed-in role | `ai-read` |
| `POST` | `/api/openrouter/simple-chat` | Sanctum | any signed-in role | `ai-chat` |
| `POST` | `/api/openrouter/stream` | Sanctum | any signed-in role | `ai-chat` |

## Notifications and push

| Method | Path | Auth | Role | Rate limit |
| --- | --- | --- | --- | --- |
| `GET` | `/api/notifications` | Sanctum | any signed-in role | `api` |
| `POST` | `/api/notifications` | Sanctum | admin | `api` |
| `PATCH` | `/api/notifications/preferences` | Sanctum | any signed-in role | `messages-write` |
| `POST` | `/api/notifications/read-all` | Sanctum | any signed-in role | `api` |
| `DELETE` | `/api/notifications/{id}` | Sanctum | any signed-in role | `api` |
| `PATCH` | `/api/notifications/{id}/read` | Sanctum | any signed-in role | `api` |
| `PATCH` | `/api/push/preferences` | Sanctum | any signed-in role | `messages-write` |
| `POST` | `/api/push/subscribe` | Sanctum | any signed-in role | `messages-write` |
| `POST` | `/api/push/unsubscribe` | Sanctum | any signed-in role | `messages-write` |
| `GET` | `/api/push/vapid-public-key` | public | any signed-in role | `api` |

## Administration and audit

| Method | Path | Auth | Role | Rate limit |
| --- | --- | --- | --- | --- |
| `GET` | `/api/activity-logs` | Sanctum | admin | `api` |
| `GET` | `/api/activity-logs/stats` | Sanctum | admin | `api` |
| `GET` | `/api/activity-logs/stream` | Sanctum | admin | `api` |
| `GET` | `/api/ai-reports` | Sanctum | admin | `api` |
| `POST` | `/api/ai-reports/generate` | Sanctum | admin | `api` |
| `DELETE` | `/api/ai-reports/{id}` | Sanctum | admin | `api` |
| `GET` | `/api/ai-reports/{id}` | Sanctum | admin | `api` |
| `GET` | `/api/analytics/dashboard` | Sanctum | admin | `api` |
| `GET` | `/api/analytics/export` | Sanctum | admin | `api` |
| `GET` | `/api/analytics/overview` | Sanctum | admin | `api` |
| `GET` | `/api/backups` | Sanctum | admin | `api` |
| `POST` | `/api/backups/drill` | Sanctum | admin | `api` |
| `POST` | `/api/backups/verify` | Sanctum | admin | `api` |
| `GET` | `/api/data-access-logs` | Sanctum | admin | `api` |
| `GET` | `/api/settings` | Sanctum | admin | `api` |
| `PUT` | `/api/settings` | Sanctum | admin | `api` |
| `POST` | `/api/settings/clear-cache` | Sanctum | admin | `api` |

## Integrations

| Method | Path | Auth | Role | Rate limit |
| --- | --- | --- | --- | --- |
| `GET` | `/api/integrations/academic-risk/events` | Sanctum | admin | `api` |
| `GET` | `/api/integrations/academic-risk/runs` | Sanctum | admin | `api` |
| `POST` | `/api/integrations/academic-risk/webhook` | public | any signed-in role | `120,1` |

- `/api/integrations/academic-risk/webhook` — Not token-authenticated. Verified by HMAC signature against `ACADEMIC_RISK_WEBHOOK_SECRET`.

## Service health

| Method | Path | Auth | Role | Rate limit |
| --- | --- | --- | --- | --- |
| `GET` | `/api/health` | public | any signed-in role | `api` |
| `GET` | `/api/ready` | public | any signed-in role | `api` |

- `/api/health` — Liveness. Returns `200` whenever the PHP process is answering.
- `/api/ready` — Readiness. Checks database, cache and free disk against `HEALTH_MIN_DISK_FREE_PERCENT`; returns `503` when a dependency is unhealthy.

## Internal / not part of the counselling product

| Method | Path | Auth | Role | Rate limit |
| --- | --- | --- | --- | --- |
| `GET` | `/api/projects` | Sanctum | any signed-in role | `api` |
| `POST` | `/api/projects` | Sanctum | any signed-in role | `api` |
| `DELETE` | `/api/projects/{project}` | Sanctum | any signed-in role | `api` |
| `GET` | `/api/projects/{project}` | Sanctum | any signed-in role | `api` |
| `PUT|PATCH` | `/api/projects/{project}` | Sanctum | any signed-in role | `api` |

## Regenerating this document

The tables are generated, not hand-maintained. After adding or changing a
route:

```bash
php artisan route:list --json > route-list.json
```

and rebuild the tables from that file. Do not edit the tables by hand — a
hand-edited API reference drifts from the router within weeks, and a reference
that disagrees with the router is worse than none.
