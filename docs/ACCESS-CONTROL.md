# Access control matrix

Who may do what, and where each restriction is enforced. Derived from the route
middleware, the role model and the controller scoping.

## Roles

| Role | Sign-in | 2FA required | Approval required | Holds |
| --- | --- | --- | --- | --- |
| `student` | Google only | No | No — provisioned on first sign-in if the domain matches | Their own records |
| `peer_counselor` | Password | **Yes** | **Yes** | Sessions assigned to them |
| `counselor` | Password | **Yes** | **Yes** | Their caseload |
| `admin` | Password | No (not enforced by `RequireCounselorTwoFactor`) | **Yes** | The whole institution |

`institution_accounts` is the allow-list: it records which university email
address may hold which role at all. `user_roles.approved` is the switch: an
unapproved staff role grants nothing, so a counsellor who has registered but not
been approved can sign in and reach no data.

A user may hold more than one role. The spatial lounge is reachable by both
`student` and `peer_counselor`, which is why one page serves both
`/peer/spatial-lounge` and `/student/spatial-lounge`.

## Capability matrix

✅ allowed · ⚠️ allowed but scoped (see notes) · ❌ refused

| Capability | Student | Peer counsellor | Counsellor | Admin |
| --- | --- | --- | --- | --- |
| **Own profile** | | | | |
| Read and update own profile | ✅ | ✅ | ✅ | ✅ |
| List own signed-in devices, revoke them | ✅ | ✅ | ✅ | ✅ |
| Accept, decline or withdraw consent | ✅ | ✅ | ✅ | ✅ |
| **Counselling sessions** | | | | |
| Open a session for oneself | ✅ | ❌ | ❌ | ❌ |
| Open a session on a student's behalf | ❌ | ❌ | ✅ | ❌ |
| Read a session | ⚠️ own | ⚠️ assigned | ⚠️ caseload | ⚠️ via admin screens |
| Send a message in a session | ⚠️ own | ⚠️ assigned | ⚠️ caseload | ❌ |
| Delete own message within the unsend window | ✅ | ✅ | ✅ | ❌ |
| Write or delete a clinical note | ❌ | ❌ | ✅ | ❌ |
| Reveal a student's identity | ❌ | ❌ | ✅ | ❌ |
| Toggle chat anonymity | ⚠️ own | ❌ | ⚠️ caseload | ❌ |
| Escalate a session to a counsellor | ❌ | ✅ | — | ❌ |
| Resolve an escalation | ❌ | ❌ | ✅ | ✅ |
| Assign or unassign a peer counsellor | ❌ | ❌ | ✅ | ✅ |
| **Appointments and calls** | | | | |
| Book an appointment | ✅ | ❌ | ✅ | ❌ |
| Cancel an appointment | ⚠️ own | ❌ | ⚠️ own | ❌ |
| Bulk-cancel appointments | ❌ | ❌ | ✅ | ❌ |
| Set a working schedule, generate slots | ❌ | ❌ | ✅ | ❌ |
| Start or join a call | ⚠️ own | ⚠️ assigned | ⚠️ caseload | ❌ |
| See incoming-call ringing | ✅ (student queue) | — | ✅ (counsellor queue) | ❌ |
| **Spatial lounge** | | | | |
| Open a meadow | ❌ | ✅ | ❌ | ❌ |
| Invite the student into a meadow | ❌ | ✅ | ❌ | ❌ |
| Join a meadow | ⚠️ only while invited | ✅ own | ❌ | ❌ |
| Decline an invitation | ✅ | — | ❌ | ❌ |
| **Crisis** | | | | |
| Raise a panic alert | ✅ | ❌ | ❌ | ❌ |
| Raise an emergency request | ✅ | ❌ | ❌ | ❌ |
| Resolve a panic alert or emergency request | ❌ | ❌ | ✅ | ✅ |
| Flag a session urgent / panic-escalate | ⚠️ own | ✅ | ✅ | ❌ |
| **Assessment and wellbeing** | | | | |
| Take a diagnostic assessment | ✅ | ❌ | ❌ | ❌ |
| Read own assessment history and trends | ✅ | ❌ | ❌ | ❌ |
| Assign a new assessment to a student | ❌ | ❌ | ✅ | ❌ |
| Read the counsellor diagnostic dashboard | ❌ | ❌ | ✅ | ❌ |
| Log a daily mood | ✅ | ❌ | ❌ | ❌ |
| Log a counsellor wellness check-in | ❌ | ⚠️ own | ⚠️ own | ❌ |
| Read the tip of the day, favourite tips | ✅ | ✅ | ✅ | ✅ |
| Create, edit or delete tips | ❌ | ❌ | ❌ | ✅ |
| **Intake and referral** | | | | |
| Submit an intake form | ✅ | ❌ | ❌ | ❌ |
| Read intake submissions | ⚠️ own | ❌ | ⚠️ assigned | ✅ |
| Acknowledge a risk alert | ❌ | ❌ | ✅ | ✅ |
| Create or update a referral | ❌ | ❌ | ✅ | ✅ |
| **AI** | | | | |
| Use the AI wellness chat | ✅ | ✅ | ✅ | ✅ |
| Run AI analysis of a session | ❌ | ❌ | ✅ | ✅ |
| Generate or delete AI reports | ❌ | ❌ | ❌ | ✅ |
| Read ML health telemetry | ❌ | ❌ | ❌ | ✅ |
| **Administration** | | | | |
| List all users | ❌ | ❌ | ❌ | ✅ |
| Approve, reject or delete a counsellor | ❌ | ❌ | ❌ | ✅ |
| Manage the institution account allow-list | ❌ | ❌ | ❌ | ✅ |
| Read analytics and export reports | ❌ | ❌ | ❌ | ✅ |
| Read activity logs and data-access logs | ❌ | ❌ | ❌ | ✅ |
| Change system settings, clear cache | ❌ | ❌ | ❌ | ✅ |
| Trigger a backup verification or drill | ❌ | ❌ | ❌ | ✅ |
| Send a system notification | ❌ | ❌ | ❌ | ✅ |

## Where each layer is enforced

**Route middleware** gates whole groups. 36 endpoints carry `AdminMiddleware`,
6 carry `CounselorMiddleware`, 4 carry `StudentMiddleware`, and 8 carry
`RoleMiddleware` with an explicit role list (`peer_counselor`, or
`admin,counselor`).

**Controller scoping** does the rest, and it is where most of the ⚠️ rows live.
A counsellor passing `CounselorMiddleware` still only reads sessions on their
caseload; a student reads only their own. This cannot be expressed as route
middleware, so it is written per controller — which means **any new endpoint
must repeat it**. A route that checks only the role and then queries by id is a
horizontal privilege escalation.

**Server-side state gates** cover cases where the role is right but the moment
is wrong. `POST /api/sessions/{id}/spatial-lounge/token` returns `409
lounge_not_open` to a student whose counsellor has not invited them — the
student's role is correct, the invitation is what is missing.

## Rules to apply when extending the system

1. **Never rely on a hidden button.** If the UI hides an action, the endpoint
   must refuse it too.
2. **Scope by the authenticated user, not by a parameter.** `where('student_id',
   $request->user()->id)` not `where('id', $request->input('id'))`.
3. **A new role goes in three places** — `institution_accounts` (who may hold
   it), `user_roles` (who holds it), and the route middleware. Missing the
   third means the role exists and grants everything.
4. **Admin is not clinical.** Administrators manage the service; they are not
   given message-send or note-write capability, and that separation is
   deliberate. Do not widen it for convenience.
5. **Approval is the off switch.** Removing a departing staff member's
   `user_roles` row is the supported way to revoke access; deleting the user
   would take their audit trail with them.
