# Developer guide

For whoever maintains this system next. What the code is, where things live,
the conventions that are load-bearing, and how to verify a change before it
reaches students.

## Contents

- [The two applications](#the-two-applications)
- [Backend layout](#backend-layout)
- [Frontend layout](#frontend-layout)
- [Conventions that matter](#conventions-that-matter)
- [Adding an endpoint](#adding-an-endpoint)
- [Adding a screen](#adding-a-screen)
- [Database changes](#database-changes)
- [Testing](#testing)
- [Verifying a change](#verifying-a-change)
- [Release](#release)
- [Known rough edges](#known-rough-edges)

## The two applications

A parent repository holds two git submodules:

| | Repository | Stack |
| --- | --- | --- |
| API | `mindful-au-backend` | Laravel 10, PHP 8.2, Sanctum |
| Client | `mindful-au-frontend` | React 18, Vite, TypeScript, Tailwind, shadcn/ui |

**The parent repository has no remote.** Only the two submodules push to GitHub.
A change is not shared until it is committed *and pushed inside the submodule*;
committing the parent only records which commit each submodule should be at.

```bash
git clone --recurse-submodules <url>
git submodule update --init --recursive   # if you forgot the flag
```

## Backend layout

```
app/
  Http/Controllers/     45 controllers, one per feature area
  Http/Middleware/      24 middleware — the request pipeline
  Models/               48 Eloquent models
  Services/             14 services — the non-trivial logic
  Jobs/                 queued work
  Console/Commands/     operational commands
  Support/              SystemSettings and helpers
config/                 app.php plus chat, health, sanctum, webpush, ...
database/migrations/    103 migrations
routes/api.php          the whole API surface
tests/Feature/          feature tests, which is where the real coverage is
```

**The services are where to look first.** Controllers are thin; the logic that
would be expensive to get wrong lives in `app/Services`:

| Service | Responsibility |
| --- | --- |
| `LegalConsentService` | Which documents gate whom, and whether this user has accepted them |
| `LiveKitService` | Room tokens and — importantly — `loungeIdentity()` |
| `PIISanitizerService` | Strips identifiers before anything goes to an AI provider |
| `TokenSessionService` | Device-bound token lifecycle |
| `MentalHealthMlService` | Wellness scoring |
| `DiagnosticScoringService`, `AIDiagnosticService` | Assessment scoring and AI analysis |
| `CounselorSlotService` | Slot generation and booking |
| `TipOfDayService` | Tip selection and non-repetition |
| `WebPushService`, `NotificationEmailService` | Delivery |

## Frontend layout

```
src/
  App.tsx            the route table — the fastest way to understand the app
  pages/             one directory per role: student, peer, counselor, admin
  components/        shared, plus per-role and per-feature directories
  lib/               api.ts and ~40 focused modules
  hooks/             useAuth, useChatSession, useLiveKit, useIncomingCalls, ...
  services/          client-side service wrappers
  integrations/      Supabase client
  workers/           web workers (message decryption)
  index.css          the design tokens
```

**`src/lib/api.ts` is the only place that talks to the API.** Every call goes
through it, including the Axios interceptor that turns a
`legal_consent_required` or `two_factor_required` response into a redirect. Do
not call `axios` directly from a component.

**`src/index.css` holds the design system** as HSL custom properties consumed
through `hsl(var(--token))`. Dark mode is `class`-based. The colour rule is
deliberate and enforced by review:

- Neutral tokens (`background`, `card`, `muted`, `border`, `foreground`) carry
  structure.
- `primary` — AU red, `351 70% 38%` — is the only brand and interaction colour.
- `success`, `warning`, `info` and `destructive` signal **meaning**, never
  decoration. Each has `-surface`, `-on-surface` and `-outline` variants.

A stat card tinted blue because the one beside it is green is the fault this
system has been swept for twice. `src/components/peer/SpatialMeadow.tsx` is
exempt illustration, as are the always-dark call-stage near-blacks.

There is **no `xs` breakpoint**; `sm` (640px) is the first step up.

## Conventions that matter

**Authorise on the server, every time.** A hidden button is not a control.
Where a UI gate exists, the endpoint must refuse the action too. The spatial
lounge is the reference case: the student's token endpoint returns
`409 lounge_not_open` whatever the UI shows.

**Scope by the authenticated user, not by a request parameter.** Role
middleware stops a student reaching a counsellor endpoint; it does nothing to
stop one counsellor reading another's caseload. That is the controller's job
and it has to be written each time.

**Anonymity is per record.** Use the snapshot columns on `messages`
(`sent_as_anonymous`, `sender_role`, `sender_name_snapshot`). Joining
`sender_id` to `profiles` de-anonymises messages the student expected to stay
anonymous. See [DATA-PROTECTION.md](DATA-PROTECTION.md#anonymity).

**Consent records are append-only.** Never update or delete
`legal_acceptances` / `legal_declinations`. Supersede, do not overwrite.

**One identity per lounge participant.** Presence, broadcast moves and audio
nodes must all use `LiveKitService::loungeIdentity(userId, role)`. Diverge and
spatial attenuation fails silently — the hardest class of bug in this codebase
to notice.

**Configuration goes through `config()`, never `env()` outside config files.**
After `config:cache`, `env()` returns `null` in production. `config/health.php`
carries a comment about the time this bit.

**Comments explain why, not what.** The codebase follows this; keep it. A
comment that restates the line below it is noise, and one that explains the bug
it is preventing is what stops the next person reintroducing it.

## Adding an endpoint

1. Route in `routes/api.php`, inside the authenticated group unless it is
   genuinely public.
2. Add role middleware if a whole role should be excluded.
3. **Scope the query to the caller in the controller.** This is the step that
   gets skipped.
4. Choose a rate limiter — `messages-read`, `messages-write`, `ai-chat`, or the
   default `api`.
5. Validate input with `$request->validate()`.
6. Write a feature test, including the negative case: the wrong role, and the
   right role on someone else's record.
7. Add the typed wrapper to `src/lib/api.ts`.
8. Regenerate the API reference (see
   [API-REFERENCE.md](API-REFERENCE.md#regenerating-this-document)).

## Adding a screen

1. Page component in `src/pages/<role>/`.
2. Route in `src/App.tsx`, wrapped in `ProtectedRoute` with the roles allowed.
3. Use design tokens only — no hex literals, no raw Tailwind palette classes.
4. Handle three states explicitly: loading, empty and error. A counselling app
   with a silent failure is worse than one that says it failed.
5. Check it at 375px. Students use phones.

## Database changes

Always a migration, never a manual `ALTER`.

```bash
php artisan make:migration describe_the_change
php artisan migrate
php artisan migrate:status
```

- **Test migrations against a copy of production first.** The suite runs on
  SQLite; production is MySQL, and index changes are exactly where the two
  engines differ.
- Write a real `down()` where you can, and say so in the PR when you cannot.
- Index what you filter on. `data_access_logs`-scale tables punish a missing
  index quickly.
- Never drop a column holding consent evidence or clinical content without a
  written decision.

## Testing

**Backend** — 44 feature tests in `tests/Feature`, covering consent gating,
2FA, peer restrictions, anonymity round-trips, call signalling, the spatial
lounge, PII sanitisation and message deletion.

```bash
composer test
php artisan test --filter=LegalConsentGateTest
php -l app/Http/Controllers/SomeController.php     # quick syntax check
```

Rate limits are raised to 100000 in the `testing` environment so tests do not
produce flaky `429`s.

**Frontend**

```bash
npm run lint
npx tsc -p tsconfig.app.json --noEmit
npm run test:e2e           # Playwright; builds first
```

## Verifying a change

Run all three. They catch different things.

```bash
npm run lint
npx tsc -p tsconfig.app.json --noEmit
npm run build
```

**`npm run build` does not typecheck.** It is `vite build`, which transpiles and
discards types. A type error builds cleanly and fails in front of a user. The
typecheck is a separate command and skipping it is the most common way a broken
build reaches production here.

`npm run check:prod` runs the lot plus both audit tools and the PHP suite.

Expect one pre-existing error: `src/pages/peer/PeerSpatialLounge.tsx` has a
`TS2367` where TypeScript narrows `pc.signalingState` and does not model
`setLocalDescription({type: "rollback"})` changing it. The runtime logic is
correct. Do not "fix" it by changing the WebRTC flow.

## Release

```bash
# inside the submodule
git add -p && git commit && git push origin main
# then, in the parent
git add mindful-au-frontend mindful-au-backend && git commit
```

Deployment steps are in [INSTALLATION.md](INSTALLATION.md#upgrading-a-running-deployment).
Two things that are easy to forget:

- `php artisan queue:restart` after every backend deploy, or workers keep
  running the previous release's code.
- Any `VITE_*` change needs a frontend **rebuild**, not a restart.

Deploy both applications together. A frontend built against a newer API calling
a rolled-back API fails in ways that look like data problems.

## Known rough edges

Honest notes for whoever inherits this:

- **`PeerSpatialLounge.tsx` is large** and serves both the peer and student
  sides of the lounge, in standard and fullscreen layouts. It is the file most
  in need of being broken up.
- **`CounselorMessages.tsx` is also large**, with several colour-decision
  helpers that predate the design-token sweep.
- **Lookup tables are half-wired.** `session_types`, `session_statuses`,
  `notification_types` and `roles` exist from a normalisation migration, but
  the application still reads the string columns. Treat the strings as
  authoritative.
- **`projects` is starter-template scaffolding** with routes still mounted. It
  serves no purpose in this product and can go.
- **JWT packages are installed but unused** — authentication is Sanctum.
- **There are unused imports** across several pages, reported as ESLint
  warnings. They predate this work; do not add more.
- **`CHAT_UPLOAD_DISK=s3` with empty AWS credentials** breaks every upload with
  an opaque error. The local-disk fallback exists because of it.
- **`storage/framework/sessions/` fills with files** under
  `SESSION_DRIVER=file`. Use Redis.
- **`index.html` has a `canonical` link** that may not match the deployed
  hostname. Check it before go-live.
