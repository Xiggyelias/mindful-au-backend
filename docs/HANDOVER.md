# Mindful AU — Handover pack

For the transfer of the platform to Africa University.

This is an engineering and compliance checklist, **not legal advice**. The contractual
documents in Part 3 should be drafted or reviewed by a legal practitioner admitted in
Zimbabwe before anything is signed.

---

## Part 1 — What is being handed over

| | |
|---|---|
| Backend | Laravel application, REST API, scheduled jobs, database migrations |
| Frontend | React single-page application |
| Legal documents | Four versioned documents in `resources/legal/`, published through migrations |
| Consent machinery | Acceptance, declination and withdrawal records with a full audit trail |
| Tests | PHPUnit feature suite covering authentication, sessions, consent and escalation |

The in-app legal documents are written to the Zimbabwe Data Protection Act
[Chapter 11:12] and to GDPR-level standards where those are higher.

---

## Part 2 — Before go-live, the University must

These are not optional. Several of the statements made to users in the legal documents are
only true once these are done.

### 2.1 Fill in the blanks

- [ ] Appoint and publish a **data protection contact**. The Privacy Notice tells users they
      may complain to one.
- [ ] Confirm the **crisis contact numbers** shown in the app are current and correct for
      Mutare and for national emergency services.
- [ ] Confirm the **retention periods** in Privacy Notice §6 match the University's own
      clinical records policy. If they do not, change the document, not the policy.
- [ ] Decide whether the **AI features** are enabled, and with which provider. The AI notice
      tells users their content is sanitised before it leaves the platform and that providers
      are contractually barred from training on it — the second half of that promise lives in
      the provider contract, not in the code. Verify it before enabling.

### 2.2 Production configuration

- [ ] `APP_ENV=production`, `APP_DEBUG=false`, `LOG_LEVEL=warning` or stricter.
      The committed `.env.example` ships development defaults.
- [ ] `APP_KEY` generated fresh for production, never reused from development.
- [ ] HTTPS enforced; HSTS set at the edge.
- [ ] Database credentials, `OPENROUTER_API_KEY`, `GEMINI_API_KEY`, LiveKit keys, VAPID keys
      and object-storage credentials issued fresh and held by the University, not by the
      developer.
- [ ] Backups configured, and a restore actually tested — not just scheduled.
- [ ] Run `php artisan migrate --force` so the legal documents are published. Users cannot
      consent to documents that were never seeded.
- [ ] Run the migrations against a **copy of the production database** first. The test suite
      exercises them on SQLite; production is MySQL, and
      `2026_12_17_090600_relax_legal_acceptances_unique_version` drops an index, which is the
      kind of statement where the two engines differ most.
- [ ] Point uptime monitoring at `GET /api/ready`. It returns 503 when the database, cache,
      queue, disk or AI provider check fails, and names the failing component. Disk headroom
      is one of those checks — thresholds are in `config/health.php`.

### 2.3 Governance

- [ ] Carry out a **Data Protection Impact Assessment**. This platform processes health data
      about identifiable students, including minors — a DPIA is the expected standard.
- [ ] Record the **lawful basis** for each processing purpose in the University's own
      records of processing.
- [ ] Put a **safeguarding and escalation procedure** in writing: who responds to a crisis
      flag, within what time, and what happens out of hours. The platform raises flags; it
      does not respond to them.
- [ ] Confirm **supervision arrangements** for peer counsellors, which the Terms and the
      Informed Consent both state exist.
- [ ] Define who holds **administrator** accounts and review that list on a schedule.

---

## Part 3 — Documents to sign

The user-facing Terms say the Supplier is not a party to them and has no clinical role. That
helps, but a user-facing document cannot by itself settle what the Supplier owes the
University. These do:

1. **Supply and handover agreement**, covering: scope of what was delivered, acceptance,
   warranty period and what it covers, a limitation of the Supplier's liability, and the point
   at which responsibility for operating the platform passes to the University.
2. **Intellectual property and licence terms** — who owns the source, what the University may
   do with it, and what happens to it if the relationship ends.
3. **Acceptance certificate**, signed on the date the University takes the platform over.
   Dated acceptance is what separates "a defect under warranty" from "a change the University
   made after handover".
4. **Data processing agreement**, if the developer retains any access for maintenance. The
   Privacy Notice tells users that access is contractual, limited and logged; this is that
   contract.
5. **Support and maintenance terms**, or an explicit written statement that there are none.
   Silence here is where most post-handover disputes start.

---

## Part 4 — Declared limitations

Stated openly so they are known at handover rather than discovered later.

- **Not an emergency service.** Nothing monitors the platform out of hours. Crisis detection
  raises a flag for a human; if no human is on duty, nothing happens until one is.
- **Automated risk screening is imperfect** in both directions, as the AI notice says. It is
  a prompt for attention, not a safety net.
- **The admin student roster shows three risk bands, not four.** `critical` is displayed as
  `high`. This is deliberate and fail-safe — a critical student is shown in the most severe
  band the screen has and is barred from peer-counsellor assignment — but anything needing the
  fourth band should read the analytics endpoints, which keep it.
- **Anonymous mode hides identity in the interface only.** The underlying record still
  identifies the student, and it is overridden where safeguarding requires it. The Privacy
  Notice says so.
- **Screenshot protection is best-effort.** No application can stop a second device
  photographing a screen.
- **Third-party dependencies** (hosting, storage, real-time transport, AI inference, push
  delivery) can fail independently of the platform.

---

## Part 5 — How the legal documents work

Do not edit a published document in place. Acceptances point at exact wording.

To issue a new version:

1. Edit the Markdown in `resources/legal/`.
2. Add a migration modelled on `2026_12_17_090500_publish_legal_documents_v2.php`: insert a
   row with a new version string, set `is_current` on it and clear it on the old row.
3. Set `requires_reconsent` to `true` only for a **material** change. An editorial fix should
   not re-gate the whole user base — re-asking for things that did not change teaches people
   to click through without reading.

Consent, refusal and withdrawal are all recorded, with version, timestamp, IP and user agent:

| Table | Meaning |
|---|---|
| `legal_acceptances` | Agreement. One live row per document type; older rows are superseded, never deleted. |
| `legal_declinations` | Refusal, and withdrawal of a previous agreement. |
| `users.age_attested_at` | Age confirmation, with guardian details where the user said they are under 18. |

Enforcement is server-side, in `RequireLegalConsent`. Every authenticated route is behind it;
reads stay open so a user mid-gate can still see crisis contacts, and the endpoints needed to
agree or to leave are allow-listed. The UI gate is a presentation of that rule, not the rule.
