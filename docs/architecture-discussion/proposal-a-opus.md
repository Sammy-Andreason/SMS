# Architecture draft — Opus (independent, before seeing Fable's)

## 1. Shape: modular monolith
- One Laravel app, one Postgres database, one Flutter app. No microservices: one owner, AI-written code, one server at start. Service boundaries live in code, not network.
- Modules under `app/Modules/<Name>/` (namespace `App\Modules\<Name>`), each with: `ModuleServiceProvider`, `module.php` manifest (key, name, depends_on, permissions, nav items, settings schema, events published/consumed), `Models/`, `Actions/` (one class per use case, the only place writes happen), `Queries/` (read services other modules may call), `Contracts/` (public interfaces), `Events/`, `Listeners/`, `Http/Api/V1/`, `Livewire/`, `Policies/`, `database/migrations/`, `routes/`, `lang/`, `tests/`.
- Kernel (not a module, everything depends on it): `app/Kernel/` → Tenancy, Identity (users, OTP), Access (roles → permissions), Settings, Audit, Numbering (gapless sequences), Files, Notifications, Money, Ledger contract, Sync.
- Rules (enforced by Pest architecture tests, so an AI breaking them fails CI):
  - A module may use another module only via its `Contracts`, `Queries`, `Events`. Never another module's `Models` or tables.
  - Writes only through `Actions`. Controllers/Livewire are thin.
  - Cross-module reactions via domain events dispatched after commit.
  - Dependency direction declared in manifest; cycles fail a test.
- Per-school module switch: `school_modules (school_id, module_key, enabled, enabled_at)`. Routes, nav, API and listeners check it. Gives SaaS tiers later.
- Recipe for a new module: copy `app/Modules/_Template`, fill manifest, migrations with `school_id` via a `tenantTable()` migration macro, register provider, add permissions, run generated isolation + arch tests.

## 2. Tenancy (defence in depth)
1. App: `BelongsToSchool` trait + fail-closed global scope (as in stage 1 plan).
2. DB: Postgres row-level security on every tenant table. Request/job sets `SET app.school_id` inside each transaction (`SET LOCAL`) via a connection hook. Policy `school_id = current_setting('app.school_id')::uuid`. Raw SQL and report queries are then also safe. App DB role has no BYPASSRLS; a separate owner role does, used only by the platform owner module.
3. Keys: composite FKs `(school_id, x_id) → x(school_id, id)` so a row cannot point at another school's row. All unique indexes start with `school_id`.
4. Jobs: middleware captures `school_id` on dispatch, restores on handle; scheduled tasks loop schools explicitly via `CurrentSchool::run`.
5. Cache keys: helper forces `school:{id}:` prefix. Files: path prefix `schools/{school_uuid}/`.
- Global tables: users, login_codes, schools, school_modules, platform-level lookups, jobs. Everything else is tenant.
- Moving a big school out later: UUID keys + school_id on every row → `pg_dump` with RLS filter / COPY per table into its own DB; a `school_connections` routing map. Not built now; just don't block it.

## 3. Database conventions
- PKs: UUIDv7 everywhere (`HasUuids`). Reasons: offline-created rows on the phone, no ID enumeration on the API, school export/merge without collisions. Time-ordered, so index locality is fine. One kind of key everywhere = fewer AI mistakes.
- Money: `bigint` chhetrum (minor units), `Money` value object + cast; no floats anywhere. Rates/percentages `numeric(9,6)`.
- Time: `timestamptz` UTC; school `timezone` setting (default Asia/Thimphu). Business dates (attendance day, due date, posting date) are `date` in school-local terms.
- Deletes: no soft deletes by default. Status columns (`active/archived/left`). Money and posted records are never deleted. Hard delete allowed only for drafts.
- Audit: `audit_log` append-only (school_id, actor_user_id, action, subject_type, subject_id, before jsonb, after jsonb, request_id, ip, at) via observer on models that opt in. Partition by month later.
- Academic year: enrolment-based (PRD 6.1a); year-scoped tables carry `academic_year_id`.
- Lookups: PHP backed enums for fixed sets (status, kinds); tables for school-configurable lists (fee heads, leave types, subjects).
- Settings: typed registry per module (key, type, default, rules) + `school_settings (school_id, key, value jsonb)`. Read via `settings('fees.reminder_days')`.
- Effective-dated rules: anything that changes money (fee amounts, tax slabs, PF rates, leave entitlements) lives in rows with `effective_from`/`effective_to`; calculations store a snapshot of the values used, so recalculating never changes history.
- Custom fields: `custom jsonb` on a few entities (student, guardian, staff, admission application) + `custom_field_definitions` per school. Not a general EAV.
- Naming: plural snake tables, `<module>_` prefix only where names would clash (e.g. `acct_accounts`).

## 4. Ledger
- `acct_accounts` (school_id, code, name, type asset|liability|equity|income|expense, parent_id, is_postable, is_active).
- `acct_fiscal_years`, `acct_periods` (month, status open|closed, closed_by/at).
- `acct_journal_entries` (school_id, number from Numbering, entry_date, period_id, source_module, source_type, source_id, purpose, memo, status posted|reversed, reversal_of_id, posted_by, posted_at). Unique (school_id, source_type, source_id, purpose) = idempotent posting.
- `acct_journal_lines` (entry_id, account_id, debit bigint ≥0, credit bigint ≥0, exactly one >0, party_type/party_id (student, supplier, staff), dimension columns: fee_head_id, cost_centre nullable, memo).
- Invariants in the DB: check constraints on lines; deferred constraint trigger: per entry sum(debit)=sum(credit) at commit; trigger blocks UPDATE/DELETE on posted entries/lines; trigger blocks posting into closed periods.
- Only entry point: `Ledger::post(PostingRequest)` in Kernel; modules build PostingRequests. Account mapping per school (`acct_mappings`: fee_head → income account, etc.), so modules never hard-code account ids.
- Subledgers: receivable per student = lines with party student on the AR control account. Fees keeps its own invoices/dues/allocations and posts summaries. Payroll posts one entry per run. Expenses posts per bill/payment. Bank rec matches `bank_statement_lines` to journal lines.

## 5. HR/payroll
- `staff` (school record, may link to a user), `employments` (position, type, start/end, probation), `staff_documents`.
- `pay_components` (earning/deduction, calc type fixed|percent_of|slab|capped), `pay_component_rates` effective-dated, `staff_pay_structures` effective-dated.
- `payroll_runs` (period, status draft|approved|locked|posted), `payslips`, `payslip_lines` (snapshot amount, rate used, component id).
- No formula language in v1; new calc types are code. Golden tests from the accountant's real month.

## 6. Offline attendance
- Phone creates marks with UUIDv7 and `recorded_at` device time. Sync endpoint batch + idempotency. Server computes device clock skew from a timestamp sent with each batch and corrects `recorded_at`. Later corrected `recorded_at` wins; the loser goes to `attendance_mark_history`.

## 7. API
- `/api/v1/...`, Sanctum device tokens, school in path `/schools/{school}/...`. Cursor pagination. `Idempotency-Key` header required on money and sync writes. OpenAPI generated from code (Scramble); Dart client generated from it. Push via FCM.

## 8. Files, jobs, notifications, reports
- S3-compatible object storage (MinIO if Bhutan-hosted), private, signed URLs, client-side compression, thumbnails in a queue.
- Redis queue + Horizon. Domain events after commit. Notifications: one `Notify` service with channels push/SMS/email, per-school SMS metering, user preferences.
- Reports: live queries first, summary tables updated by events (attendance per student per month, fee balances) when needed. Exports queued. Postgres trigram for name search.

## 9. Scale
- 1,500-student school: ~300k daily marks + ~2M period marks per year. 50 schools × 500 students ≈ 35M period marks/year: fine with indexes; partition attendance by academic year past ~100M.
- One 4 vCPU / 8 GB server: ~30–50 schools. At ~50: DB on its own server, Redis separate. ~200: 2+ app servers behind LB, read replica for reports, partitioning.
- Peaks: 7:30–9:00 roll call; fee deadline days.

## 10. Testing
- Postgres in tests (RLS, triggers, jsonb); SQLite out. Parallel tests.
- Auto-generated isolation test for every model with BelongsToSchool, plus RLS test with raw SQL.
- Ledger invariant tests: random postings → trial balance zero; posting into closed period fails; update on posted fails at DB.
- Payroll golden-file tests. Pest arch tests for module rules.

## 11. Ops
- Docker Compose for portability (any host, incl. Bhutan). Nightly pg_dump + WAL archiving (point-in-time restore) to off-site object storage; monthly restore drill. Error tracking (Sentry/GlitchTip), structured logs with request_id and school_id, uptime checks. Encrypted casts for bank account numbers.

## 12. Stage 1 plan changes
- Postgres in tests; UUIDv7 keys; RLS + composite FKs; module folder structure + arch tests; settings registry; audit log; school_modules; `staff` separate from membership; role key `facilitator` in code too; timezone handling.
