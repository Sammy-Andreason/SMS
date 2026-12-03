# Stage 1: Platform Foundation Implementation Plan (v2)

> **Note, 2026-11-15 (owner decision O26).** Tasks 17–20 (the mobile API and the Flutter app) moved to Stage 2, unchanged; their text stays below for that stage. This plan is now Tasks 1–16 and 21, and Task 21 drops its checks that need Task 17 (controller ruling). Fees and accounting join Stage 1 in their own plan, written after its design. See `docs/ROADMAP.md`.

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A multi-school Laravel platform with passwordless login, school setup, staff, students, guardians, per-year enrolments and Excel import, isolated between schools at three layers. The Flutter app shell where parents, students and facilitators sign in and see their schools (Tasks 17–20) moved to Stage 2 (O26).

**Architecture:** This is a modular monolith: `app/Platform` (kernel) plus core modules `app/Modules/School` and `app/Modules/People`, with one Postgres database. Tenancy has three layers: a fail-closed Eloquent scope, Postgres row-level security (FORCE, non-owner app role, no bypass role), and composite foreign keys `(school_id, id)`. Staff use a plain Livewire web app at `/s/{slug}`, with every screen hand-written on a small in-house UI kit (`app/Platform/Ui`), plus a separate owner route group with no tenancy. The Flutter app uses a versioned JSON API under `/api/v1/schools/{school}` with Sanctum tokens. Logins are global but are bound to school records only by a contact the person has proved by OTP. Schools never write to global identity.

**Tech Stack:** PHP, Laravel, Livewire, Blade, Tailwind (Laravel's default Vite setup), `@fontsource` fonts, Pest with the Laravel and Livewire plugins, Larastan (PHPStan for Laravel) at the maximum level, Sanctum, openspout/openspout, PostgreSQL. Flutter/Dart with flutter_riverpod, dio, go_router, flutter_secure_storage, package_info_plus, flutter_localizations + intl, mocktail. Use the latest stable release of each. The builder checks current versions at install time; this plan lists none.

**Spec:** `docs/ARCHITECTURE.md` (approved 2026-11-12; §13 is the change list this plan implements) and `docs/PRD.md` (Stage 1 = §5, §6, and the foundation part of §8 row 1). Read both before starting. Section references below like "§2.2" mean ARCHITECTURE unless prefixed "PRD".

## What changed from v1

The full list is in ARCHITECTURE §13. Each bullet below names the §13 item it comes from.

- **Item 1:** the staff web is plain Livewire. A shared UI kit in `app/Platform/Ui/` (data table, form fields, confirm-and-reason dialog, empty state, page header, navigation shell; styled after `prototype/index.html`) is built with the first screens in Task 12. Filament was considered, with a spike, and rejected by the owner on 2026-11-12.
- **Items 2 and 13:** `UserResolver::findOrCreate`, its fill-the-missing-contact behaviour and `ContactConflict` are removed. Logins bind to school records through `user_identifiers` and `school_logins` after an OTP proves the contact. `login_codes` are keyed by identifier. Review Focus 3 is replaced by the cross-school takeover check. `support_access_logs` folds into `audit_events` with `via=support`.
- **Item 3:** every table uses a UUIDv7 primary key. The API and Flutter use string ids, and no URL carries a sequential id.
- **Items 4 and 9:** SQLite is dropped. Tests run on Postgres as `sms_app`, and migrations run as `sms_owner`. The app time zone is UTC, every timestamp column uses `timestampsTz()`, `schools.timezone` holds the local zone, and `SchoolClock` gives business dates. The v1 setting `APP_TIMEZONE=Asia/Thimphu` is gone.
- **Item 5:** the tenancy core now includes RLS with FORCE, the `tenant()`/`tenantForeign()`/`enum_check()` macros, a `CurrentSchool` that refuses to switch inside an open transaction, `SchoolJob`/`PlatformJob`/`SchoolCommand`, and five named SECURITY DEFINER functions.
- **Owner addition:** Larastan (PHPStan) at the maximum level from Task 1, in every task's run step and in CI, with no baseline.
- **Item 10:** the code uses the `app/Platform` + `app/Modules/{School,People}` layout from the first commit. A guard-rail task (Task 4) adds schema-walking, model-walking and route-walking suites, manifest-generated architecture tests, and CI.
- **Items 6, 7 and 8:** school-owned `staff` and `staff_roles` replace `memberships`. Sections belong to a year, and each student has one enrolment per year with dated `enrolment_placements`, so a section change no longer opens a second enrolment. `class_subjects` and `guardian_students` become tenant tables.
- **Items 11 and 12:** the school slug is in the web URL (`/s/{slug}`), replacing v1's session picker. Tenant middleware is persistent, ids are `#[Locked]`, and routes and policies check permissions mapped from roles. `teacher` is renamed `facilitator` everywhere in code.
- **Item 14:** API errors use problem+json with stable codes. Lists use a cursor envelope, creates accept client-supplied ids, and `X-App-Version` can trigger a 426 response. These land with the first endpoint (Task 7), not at the end.
- **Items 15 and 16:** CID is encrypted with a blind index, and stored import rows are encrypted and purged after commit. Guardians are de-duplicated by unique index, and the Flutter app uses a `lib/features/` layout. Continuous WAL backups and `sms_ops` creation belong to Stage 1A; this plan names `sms_ops` and asserts that `sms_app` cannot bypass RLS.

The rename: the PRD's word for teaching staff is "facilitator" (PRD §5). v1 used `teacher` for the role key, file names and API. This plan uses `facilitator` everywhere (`Role::Facilitator = 'facilitator'`, `facilitator_home.dart`, `my-sections` gated by facilitator permissions). The word `teacher` must not appear in code.

## Global Constraints

- **Static analysis at the maximum level from the first commit (owner decision, 2026-11-12).** Larastan runs at PHPStan's highest level over `app/` and `tests/`; `composer analyse` must pass before every commit, and CI fails on any error. No baseline file. An `ignoreErrors` entry or an inline `@phpstan-ignore` needs a comment saying why, and is a review item. Every task's final "Run" step is `composer test && composer analyse`.
- Install every package at its latest version with no version constraint: `composer require vendor/pkg`, `flutter pub add pkg` (owner's standing rule).
- Use the latest stable PostgreSQL with no pinned version, in development, tests and CI alike. Stage 1A aligns production with it.
- Do not treat framework version numbers as requirements. Use the latest stable release. Where this plan relies on a framework behaviour, it is marked **(verify at build)**: check it against current docs before relying on it, and if it differs, keep the stated behaviour and adapt the mechanism.
- Repo layout: `backend/` (Laravel), `mobile/` (Flutter) and `docs/` at the repo root `/Users/sam/Desktop/Sam/dev/SMS`.
- No passwords anywhere. Sign-in is email + one-time code, with an SMS one-time code for anyone without email (PRD §6.2).
- All user-facing text goes through translation: `__()` with keys in `backend/lang/en.json`, and Flutter text in `mobile/lib/l10n/app_en.arb`. English only (PRD §6.4).
- Phone numbers are stored as E.164: `+975` followed by 8 digits. Valid mobile prefixes are `16`, `17` (Bhutan Telecom) and `77` (TashiCell).
- One school can never query or learn anything about another school's data, including whether a CID, phone or email exists there (PRD §4, §6.1). No screen, error, export or API response may tell "known elsewhere" apart from "unknown".
- **Keys:** every table has `id uuid primary key`, UUIDv7, generated by `HasUuids` (verified to emit v7 in ARCHITECTURE; re-check on the installed version) or by the phone. Framework tables are the exception: `jobs`, `failed_jobs`, `cache`, `sessions`, `migrations` and `personal_access_tokens` keep their own key, but any user reference in them is a uuid (`sessions.user_id` uuid, Sanctum `tokenable` via `uuidMorphs`).
- **Tenancy:** every table not on the global allow-list (§2.3) is created with `$table->tenant()`. Every FK to a tenant table uses `$table->tenantForeign()`. FKs use `ON DELETE RESTRICT` unless a draft header cascades to its own lines.
- **Time:** app time zone is `UTC`. Use `timestampsTz()` and `timestampTz()` only, never bare `timestamps()` or `timestamp()`. Business dates are `date` columns taken from `SchoolClock::today()`. `Carbon::today()`, `today()` and `now()->toDateString()` are banned outside `SchoolClock`.
- **Money:** Stage 1 has no money columns. The guard rails (an `_amount` column must be `bigint`, no `real`/`double` anywhere) are live from Task 4 anyway.
- **Deletes and relations:** no `SoftDeletes`. Master rows are archived (`archived_at` or `status`) and drafts are hard-deleted. No polymorphic relations except `audit_events.subject_type/subject_id`, which uses a morph map of stable strings. Sanctum's framework-owned `tokenable` morph is the only other exception and is on the allow-list.
- **Layers:** `Platform\` imports nothing from `Modules\`. Where Platform needs module data it declares a contract in `Platform\...\Contracts` and a core module binds it (`StaffRoleSource`, `FirstAdminCreator`). SQL definer functions may read module tables. The core modules `School` and `People` may reference each other's models (`Section` → `Staff`, `Enrolment` → `Section`), and the dependency-cycle check applies to feature modules only. All of these are arch-tested in Task 4.
- **Staff web:** Livewire + Blade + Tailwind on the `app/Platform/Ui` kit. Screens live in `app/Modules/<Name>/Livewire/` (Platform screens in `app/Platform/<Area>/Livewire/`). Components change data only by calling module Actions, hold model ids as `#[Locked]` properties, and archive rather than delete.
- **Data class:** every tenant model carries `#[Classified(DataClass::Fact|Master|Config|Draft)]` (Task 2). The audit-coverage test reads this attribute.
- **Jobs:** every `ShouldQueue` class extends `SchoolJob` or `PlatformJob`. Mailables and notifications are never queued themselves; a job sends them.
- **Transactions:** `CurrentSchool::set()` and `run()` throw inside an open transaction. Any action that touches several schools switches school between transactions (Interfaces blocks say where).
- **Roles:** fixed staff roles are `school_admin`, `principal`, `accountant`, `facilitator`, `librarian`. `parent` and `student` derive from bound guardian and student records, and `support` derives from an active grant (PRD §5).
- **OTP rules:** 6 digits, valid 10 minutes, 5 wrong attempts kills the code, at most 3 code sends per identifier per 15 minutes, a new code invalidates the previous one, and codes are stored hashed. Task 5 adds daily caps per identifier and per IP, plus a platform SMS budget breaker.
- End every commit message with the attribution lines given in the session's system reminder.

## Review Focus

1. **Cross-school takeover cannot happen.** School B has guardian G with email E, already verified by user U. School A enters a guardian with email E and a new phone P. Whoever then signs in with P must get a new login that sees only school A's record, never school B's child. U gains school A's record through its own proven E. Pinned in Task 6 (and the import path in Task 16).
2. **An RLS leak through raw SQL is caught.** A raw `DB::select` with no `where school_id` reads zero rows of another school, and an insert carrying another school's `school_id` is rejected by the database. Pinned in Task 2 and in Task 4's model-isolation suite.
3. **FK cross-school references are rejected.** A child row in school A pointing at a parent in school B fails a composite FK, including through the import and seeders. Pinned in Task 2, Task 4 (schema suite) and Task 11.
4. **Jobs carry the school.** A job dispatched in school A runs in school A, and the worker is left with no school afterwards. A job dispatched with no school throws at dispatch. Pinned in Task 3 and Task 16.
5. **No model writes in Livewire components.** Every change from a screen goes through a module Action, so audit, contact binding and validation cannot be skipped, and model ids on components are `#[Locked]`. Pinned as an architecture test with canary fixtures in Task 4, and applied in Tasks 12–16.
6. **A revoked staff member, a deactivated school, or a contact removed from a record, with a still-valid token or open web tab, gets 403 on the next request**, including Livewire update requests. Pinned in Task 8 (API) and Task 12 (web).
7. **Phone numbers in mixed formats from Excel** (`17 12 34 56`, `17-123-456`, `+97517123456`, numeric cell `17123456.0`) must all normalise to `+97517123456`. Junk like `1234` must be a row error, not a crash. Pinned in Task 5 and Task 16.
8. **Siblings sharing a guardian across rows** must produce one guardian record linked to both children. A guardian row whose phone matches an existing guardian in the school but whose email differs is a row error inside that school, never a merge. Pinned in Task 16.
9. **Excel quirks:** header case and spacing (`First Name` vs `first_name`), blank trailing rows, and the same admission number twice in one file must be normalised, skipped and flagged respectively. Pinned in Task 16.

---

## File Structure

```
backend/
  app/
    Platform/
      Database/        BlueprintMacros (tenant, tenantForeign, enum_check), DataClass enum, Classified attribute,
                       GlobalTables (allow-list), DefinerFunctions (helper + allow-list of 5), SchemaInspector
      Tenancy/         Models/School, CurrentSchool, SchoolScope, BelongsToSchool, MissingSchoolContext,
                       SchoolSwitchInTransaction, SchoolClock, Jobs/{SchoolJob,PlatformJob,WithSchoolContext},
                       Console/SchoolCommand
      Modules/         ModuleManifest, ModuleRegistry (loads app/Modules/*/module.php)
      Identity/        Models/{User,UserIdentifier,LoginCode,SchoolLogin}, Phone, Identifier, IdentifierType,
                       LoginCodeService, OtpLimiter, ContactDirectory (definer wrappers), IdentityBinder,
                       SubjectKind, Jobs/{SendLoginCode,SendNewDeviceNotice}, Mail/{LoginCodeMail,NewDeviceMail},
                       Sms/{SmsSender,LogSmsSender}, Http/{AuthController,MeController}, Livewire/{OtpLogin,SchoolChooser,NotLinked},
                       Console/MakePlatformOwner
      Authorization/   Role, PermissionRegistry, SchoolAccess, AccessContext, Http/ResolveSchool (API),
                       Contracts/StaffRoleSource, Http/SetSchoolTenant (web, persistent)
      Audit/           Models/{AuditEvent,PlatformAuditEvent}, Auditable, AuditWriter, AuditVia
      Http/            Problem, ProblemCodes, RenderProblems, CursorPage, RequireAppVersion, CreatesWithClientId, FieldError
      Ui/              Table/{WithDataTable,Column,SelectFilter,RowAction}, Forms/HandlesFieldErrors, Navigation, NavItem,
                       Livewire/SchoolHome, Resources/views (anonymous components x-ui::table, form, field.*, confirm-dialog,
                       empty-state, page-header, shell)
      Support/         Models/SupportGrant, Actions/{GrantSupport,RevokeSupport}, AuditSupportRequests, Livewire/SupportAccess, Routes/web.php
      Owner/           OwnerUsage, SupportGrantsActive, Actions/{CreateSchool,SetSchoolActive}, Contracts/FirstAdminCreator,
                       Http/EnsurePlatformOwner, Livewire/{Schools,CreateSchool}, Routes/web.php (/owner)
    Modules/
      School/          module.php, SchoolServiceProvider, Models/{AcademicYear,SchoolClass,Section,Subject,ClassSubject},
                       Actions/*, Livewire/*, Routes/web.php, Database/{Migrations,Factories}
      People/          module.php, PeopleServiceProvider, Models/{Staff,StaffRole,Student,Guardian,GuardianStudent,
                       Enrolment,EnrolmentPlacement,StudentImport}, Actions/*, Import/*, Jobs/*,
                       Authorization/StaffRoles, Owner/CreateFirstAdmin, Http/Api/V1/*, Livewire/*,
                       Routes/{api_v1,web}.php, Database/{Migrations,Factories}
  resources/css/app.css   theme tokens from prototype/index.html
  routes/web.php          /login, /logout, /schools, /not-linked, /s/{school:slug} group, /owner group
  database/sql/create_roles.sql      bin/setup-db.sh
  lang/en.json
  tests/
    GuardRails/      SchemaConventionsTest, ModelIsolationTest, RouteIsolationTest, RouteAuthorisationTest,
                     ArchitectureTest, JobContextTest, LivewireTenancyTest, DefinerFunctionsTest
    Fixtures/        bad tables (migrations loaded into the test DB only), bad models, bad routes, bad Livewire components, FixtureTable
    Platform/..., Modules/School/..., Modules/People/...
mobile/
  lib/
    main.dart, app.dart, router.dart
    core/      api/{api_client.dart, api_problem.dart, cursor_page.dart}, token_store.dart, device_id.dart, providers.dart
    features/
      auth/    data/auth_repository.dart, application/auth_controller.dart,
               presentation/{request_code_screen.dart, verify_code_screen.dart}
      home/    data/{me_repository.dart, models.dart}, application/selected_school.dart,
               presentation/{home_screen.dart, school_switcher.dart, parent_home.dart,
                             facilitator_home.dart, student_home.dart, no_schools.dart}
      update/  presentation/update_required_screen.dart
    l10n/app_en.arb
  test/ (mirrors lib/)
.github/workflows/ci.yml
```

**Task order and rough size** (AI build days; one day is about one focused session):

| # | Task | Days |
|---|------|------|
| 1 | Repository, Laravel skeleton, Postgres roles, test database, Larastan | 1 |
| 2 | Tenancy core: schools, `CurrentSchool`, RLS, macros, `SchoolClock` | 1.5 |
| 3 | Context in jobs and console; definer-function mechanism | 0.5 |
| 4 | Guard-rail suites, architecture tests (incl. Livewire rules), CI | 1.5 |
| 5 | Identity: users, identifiers, phone, OTP, `SmsSender` | 1 |
| 6 | Contact binding: people contact tables, `school_logins`, identity definer functions | 1 |
| 7 | API conventions and sign-in endpoints | 1 |
| 8 | Staff, staff roles, permissions and school access | 1 |
| 9 | Audit events | 0.5 |
| 10 | Academic structure | 0.75 |
| 11 | Students, guardians, enrolments and placements | 1 |
| 12 | School web: UI kit, shell, slug tenancy, OTP sign-in | 2.5 |
| 13 | Setup and staff screens | 1.5 |
| 14 | Student, guardian, section-change and promotion screens | 1.5 |
| 15 | Owner area and support access | 1.25 |
| 16 | Excel import (jobs and screen) | 1.75 |
| 17 | Mobile API (moved to Stage 2 — O26) | 0.5 |
| 18 | Flutter skeleton (moved to Stage 2 — O26) | 0.5 |
| 19 | Flutter sign-in (moved to Stage 2 — O26) | 0.5 |
| 20 | Flutter home and role screens (moved to Stage 2 — O26) | 0.5 |
| 21 | Two-school demo seed and end-to-end check | 0.5 |
| | **Total** | **21.75** (about 4½ weeks; includes half a day for Larastan setup at five days a week; above ARCHITECTURE §13's 2–3 weeks, mostly because every screen is hand-written). After O26, without Tasks 17–20: **19.75** for 17 tasks (Task 14a, added later, is not in this table) |

---

### Task 1: Repository, Laravel skeleton, Postgres roles, test database, Larastan

**Files:**
- Create: root `.gitignore` (include `.remember/`, `mobile/build/`, `backend/.env`), `backend/` (composer), `backend/database/sql/create_roles.sql`, `backend/bin/setup-db.sh`, `backend/config/database.php` connections `pgsql` (as `sms_app`) and `pgsql_owner` (as `sms_owner`), `backend/app/Platform/Modules/{ModuleManifest,ModuleRegistry}.php`, `backend/app/Modules/School/{module.php,SchoolServiceProvider.php}`, `backend/app/Modules/People/{module.php,PeopleServiceProvider.php}`, `backend/tests/Pest.php`, `backend/lang/en.json`
- Modify: default users/sessions/cache/jobs migrations. Delete `password_reset_tokens`. Rewrite `users` now to its final shape (Task 5 Interfaces) so the uuid-key guard rail in Task 4 holds from the start, and make `sessions.user_id` a nullable uuid.
- Create: `backend/phpstan.neon` (includes the Larastan extension; `level: max`; paths `app`, `tests`; no baseline), `composer.json` script `"analyse": "phpstan analyse --memory-limit=1G"`
- Test: `tests/Platform/SkeletonTest.php`

**Interfaces:**
- Produces:
  - `bin/setup-db.sh`: as a Postgres superuser, runs `create_roles.sql` and creates databases `sms` and `sms_test` owned by `sms_owner`. It grants `CONNECT` to `sms_app` and sets `ALTER DEFAULT PRIVILEGES FOR ROLE sms_owner` so `sms_app` gets `SELECT, INSERT, UPDATE, DELETE` on new tables and `USAGE` on new sequences. Fact tables later revoke `UPDATE, DELETE` explicitly (Task 9).
  - `create_roles.sql` creates two roles. `sms_owner` is `LOGIN`, not superuser. `sms_app` is `LOGIN NOSUPERUSER NOBYPASSRLS NOCREATEDB NOCREATEROLE`. A comment names `sms_ops` (`BYPASSRLS`, backups only), created in Stage 1A on the server and never present in the app's environment.
  - Migrations run as owner: `php artisan migrate --database=pgsql_owner`. The app, the queue and the tests connect as `sms_app`.
  - Test database: `tests/Pest.php` uses `DatabaseTransactions`, not `RefreshDatabase`. `composer test` runs `php artisan migrate:fresh --database=pgsql_owner --env=testing` once into `sms_test` (including `tests/Fixtures/Migrations`), then Pest. Parallel runs clone `sms_test` as a template per process **(verify at build: the parallel-testing setup hook and `CREATE DATABASE ... TEMPLATE`)**.
  - `config/app.php` timezone `UTC`. `APP_NAME="School Management System"`.
  - `ModuleRegistry::all(): array<ModuleManifest>` loads every `app/Modules/*/module.php`. `ModuleManifest` has `key: string`, `tier: 'core'|'feature'`, `dependsOn: list<string>`, `permissions: array<string,string>` (key → label translation key), `roleGrants: array<string, list<string>>` (role value → permission keys) and `nav: list<array>`. Providers are registered from the registry.
  - `School` manifest: `tier core`, `dependsOn []`. `People` manifest: `tier core`, `dependsOn ['school']`.
  - Packages:
    - `livewire/livewire`, `openspout/openspout`;
    - Sanctum via `php artisan install:api`, with the token migration edited to `uuidMorphs('tokenable')`;
    - Pest with the laravel and livewire plugins, replacing PHPUnit;
    - `pestphp/pest-plugin-arch` if not bundled **(verify at build)**.

- [x] **Step 1: Init and install**

```bash
cd /Users/sam/Desktop/Sam/dev/SMS && git init
composer create-project laravel/laravel backend && cd backend
composer require livewire/livewire openspout/openspout
php artisan install:api
composer remove phpunit/phpunit --dev && composer require pestphp/pest pestphp/pest-plugin-laravel pestphp/pest-plugin-livewire --dev -W
./vendor/bin/pest --init
composer require larastan/larastan --dev
```

- [x] **Step 2: Write the failing tests**

```php
it('boots', fn () => $this->get('/up')->assertOk());
it('runs in UTC', fn () => expect(config('app.timezone'))->toBe('UTC'));
it('connects as sms_app', fn () => expect(DB::scalar('select current_user'))->toBe('sms_app'));
it('gives sms_app no bypass, superuser or ownership', function () {
    $r = DB::selectOne("select rolbypassrls, rolsuper from pg_roles where rolname = 'sms_app'");
    expect($r->rolbypassrls)->toBeFalse()->and($r->rolsuper)->toBeFalse();
    expect(DB::scalar("select count(*) from pg_tables where schemaname='public' and tableowner='sms_app'"))->toBe(0);
});
it('loads the School and People manifests', fn () => expect(collect(ModuleRegistry::all())->pluck('key')->all())->toContain('school', 'people'));
```

- [x] **Step 3: Run** `cd backend && composer test -- tests/Platform/SkeletonTest.php`. Expected: FAIL (registry missing, timezone default).
- [x] **Step 4: Implement** config, `create_roles.sql`, `bin/setup-db.sh`, registry and providers, then run `./bin/setup-db.sh`.
- [x] **Step 5: Run** the same command. Expected: PASS. Also run `php artisan migrate --database=pgsql_owner` against `sms`. Expected: no errors. Then run `composer analyse`. Expected: no errors at the maximum level. Fix the skeleton's own findings with real types (generics on collections and relations, typed properties), not ignores.
- [x] **Step 6: Commit** `chore: scaffold Laravel backend on Postgres with owner and app roles` (include `docs/`).

---

### Task 2: Tenancy core: schools, CurrentSchool, RLS, macros, SchoolClock

**Files:**
- Create: `app/Platform/Tenancy/Models/School.php` + migration + factory, `CurrentSchool.php`, `SchoolScope.php`, `BelongsToSchool.php`, `MissingSchoolContext.php`, `SchoolSwitchInTransaction.php`, `SchoolClock.php`, `app/Platform/Database/{BlueprintMacros,DataClass,Classified,GlobalTables}.php`
- Create (test only): `tests/Fixtures/Migrations/*_create_fixture_tenancy_tables.php` (`fixture_parents`, `fixture_children` built with the macros), `tests/Fixtures/Models/{FixtureParent,FixtureChild}.php`
- Test: `tests/Platform/Tenancy/{CurrentSchoolTest,SchoolScopeTest,RlsTest,CompositeForeignKeyTest,SchoolClockTest,EnumCheckTest}.php`

**Interfaces:**
- Produces:
  - `schools` (global) has `id uuid, name, slug unique, timezone text default 'Asia/Thimphu', currency text default 'BTN', logo_path null, is_active bool default true, timestampsTz`. The model uses `HasUuids` and its route key is `slug` for web.
  - `CurrentSchool` is a container `scoped` singleton with these methods:
    - `set(School $s): void` and `clear(): void` both throw `SchoolSwitchInTransaction` if `DB::transactionLevel() > baseline`. The baseline is 0 in the app and the test wrapper's level in tests, via `CurrentSchool::useTransactionBaseline(int)` called from `tests/Pest.php`.
    - `set` runs `select set_config('app.school_id', ?, false)`, and `clear` sets it to `''`.
    - `get(): ?School`, `id(): ?string`, `require(): School` (throws `MissingSchoolContext`).
    - `run(School $s, callable $fn): mixed` sets the school, runs `$fn`, and restores the previous school (or clears) in `finally`. It throws if called inside a transaction.
    - A connection-established listener re-applies the current value after a reconnect **(verify at build: event name)**.
  - Blueprint macros, registered in `BlueprintMacros::register()` from the Platform provider:
    - `$table->tenant()` adds `uuid('id')->primary()`, `uuid('school_id')`, an FK to `schools` (RESTRICT), `unique(['school_id','id'])`, an index on `school_id` and `timestampsTz()`. After the table is created it runs `ENABLE` + `FORCE ROW LEVEL SECURITY` and `CREATE POLICY tenant_isolation ... USING (school_id = (select nullif(current_setting('app.school_id', true), '')::uuid)) WITH CHECK (same)`. Implemented as a `Schema::createTenant(string $table, Closure $cb)` helper if the macro cannot run post-create statements **(verify at build)**. Both spellings are allowed, and the schema suite is the check.
    - `$table->tenantForeign(string $column, string $parentTable, bool $nullable = false)` adds a uuid column and `FOREIGN KEY (school_id, $column) REFERENCES $parentTable (school_id, id) ON DELETE RESTRICT`, plus an index `(school_id, $column)`.
    - `$table->enum_check(string $column, class-string<BackedEnum> $enum)` adds a text column and `CHECK ($column in (...cases))`.
  - `SchoolScope` adds `where {table}.school_id = ?` when a school is set, and `whereRaw('1 = 0')` when none is set (fail closed).
  - Trait `BelongsToSchool` adds the scope. On `creating` it fills `school_id` from `CurrentSchool` if empty and throws `MissingSchoolContext` if still empty. It defines `school(): BelongsTo` and also uses `HasUuids`.
  - `enum DataClass: string { Fact='fact'; Master='master'; Config='config'; Draft='draft'; }` and `#[Attribute] final class Classified { __construct(public DataClass $class) }`.
  - `GlobalTables::ALL` lists `schools, users, user_identifiers, login_codes, personal_access_tokens, device_tokens, jobs, job_batches, failed_jobs, cache, cache_locks, sessions, migrations, platform_audit_events`.
  - `SchoolClock` has `today(): CarbonImmutable` (the date in `CurrentSchool::require()->timezone`) and `now(): CarbonImmutable` (UTC instant).

- [x] **Step 1: Write the failing tests**

```php
// CurrentSchoolTest
it('sets app.school_id on the connection and clears it');
it('restores the previous school after run(), also when the callback throws');
it('refuses to set or clear a school inside an open transaction');   // DB::transaction(fn () => $cs->set($b)) throws SchoolSwitchInTransaction
it('refuses run() inside an open transaction');
it('re-applies the school after a reconnect');                       // DB::reconnect(); setting still equals A
// SchoolScopeTest
it('only returns rows of the current school');                       // 2 in A, 1 in B; set B -> 1
it('returns nothing when no school is set');
it('fills school_id on create from context');
it('throws MissingSchoolContext when creating without context');
// RlsTest  (Review Focus 2)
it('hides another school\'s rows from raw SQL', fn () => /* in A: DB::select('select * from fixture_parents') returns only A rows */);
it('shows no rows to raw SQL when no school is set');
it('rejects an insert carrying another school\'s school_id');        // DB::table insert with B id while in A -> QueryException (RLS WITH CHECK)
it('rejects an update that moves a row to another school');
it('sets FORCE ROW LEVEL SECURITY on tenant tables');               // catalogue: pg_class.relforcerowsecurity is true for fixture_parents
// CompositeForeignKeyTest  (Review Focus 3)
it('rejects a child in school A pointing at a parent in school B');  // create parent in B, switch to A, insert child (school_id A, parent_id = B's) -> FK violation; FK checks ignore RLS (verify at build)
it('accepts a child pointing at a parent in its own school');
// EnumCheckTest
it('rejects a value outside the PHP enum cases');
// SchoolClockTest
it('gives today in the school time zone, not UTC');                  // travelTo('2026-03-01 20:30:00 UTC') -> Thimphu (UTC+6) date is 2026-03-02
```

- [x] **Step 2: Run** `composer test -- tests/Platform/Tenancy`. Expected: FAIL (classes missing).
- [x] **Step 3: Implement** the files listed. Register `CurrentSchool` as `scoped`. Keep the Eloquent literal `school_id = ?` alongside RLS (§2.2).
- [x] **Step 4: Run** the same command. Expected: PASS.
- [x] **Step 5: Commit** `feat: three-layer tenancy core with forced RLS and composite foreign keys`.

---

### Task 3: Context in jobs and console; definer-function mechanism

**Files:**
- Create: `app/Platform/Tenancy/Jobs/{SchoolJob,PlatformJob,WithSchoolContext}.php`, `app/Platform/Tenancy/Console/SchoolCommand.php`, `app/Platform/Database/DefinerFunctions.php`
- Create (test only): `tests/Fixtures/Jobs/{RecordsSchoolJob,TouchesTenantPlatformJob}.php`, `tests/Fixtures/Console/FixtureSchoolCommand.php`
- Test: `tests/GuardRails/JobContextTest.php`, `tests/Platform/Tenancy/SchoolCommandTest.php`, `tests/GuardRails/DefinerFunctionsTest.php`

**Interfaces:**
- Produces:
  - `abstract class SchoolJob implements ShouldQueue`. The constructor (called via `parent::__construct()`) captures `public readonly string $schoolId = CurrentSchool::require()->id`. `middleware()` returns `[new WithSchoolContext]`, which calls `CurrentSchool::set` before `handle()` and `clear()` in `finally`. Jobs are dispatched after commit (`afterCommit = true`).
  - Laravel `Context` carries `school_id`, `user_id` and `request_id` into queued jobs and log lines **(verify at build: Context hydration into queued jobs)**. The job's `$schoolId` property is the source of truth, and the `Context` value is only for logs.
  - `abstract class PlatformJob implements ShouldQueue` runs with no school set; tenant tables read empty under RLS.
  - `abstract class SchoolCommand extends Command` gives every subclass the options `--school=<slug>` and `--all-schools`. Exactly one of them is required. It calls `handleForSchool(School $s): int` through `CurrentSchool::run` once per school, active schools only for `--all-schools`.
  - `DefinerFunctions::ALLOWED = ['identity_contact_known', 'identity_matches_for_contact', 'identity_schools_for_user', 'support_grants_active', 'owner_usage_counts']`.
  - `DefinerFunctions::create(string $name, string $signature, string $returns, string $sqlBody): void` is used in migrations. It runs `CREATE FUNCTION ... LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public, pg_temp`, then `REVOKE ALL ... FROM PUBLIC` and `GRANT EXECUTE ... TO sms_app`. The bodies arrive in Task 6 (identity) and Task 15 (owner and support), where their tables exist.
  - **Amended 2026-11-12 (owner-approved; ARCHITECTURE §2.2):** with FORCE RLS a function owned by `sms_owner` sees no rows, so the functions are owned by a new role `sms_definer` (`NOLOGIN NOSUPERUSER NOBYPASSRLS`). `create_roles.sql` / `bin/setup-db.sh` create it idempotently and grant it to `sms_owner` `WITH INHERIT FALSE, SET TRUE`; `sms_app` is never a member. `DefinerFunctions::create` revokes PUBLIC, grants EXECUTE to `sms_app`, then `ALTER FUNCTION ... OWNER TO sms_definer` (ACL changes made before the owner change). `DefinerFunctions::allowLookup(string $table): void` (used in migrations) grants `SELECT` on the table to `sms_definer` and creates `definer_lookup FOR SELECT TO sms_definer USING (true)`; `DefinerFunctions::LOOKUP_TABLES` is its allow-list (`staff`, `guardians`, `students`, `school_logins`, `support_grants`; Task 15 adds what `owner_usage_counts` needs). Tests: `sms_app` cannot `SET ROLE sms_definer`; `sms_definer` cannot log in and has no BYPASSRLS; `sms_owner` reading a lookup table directly still sees 0 rows with no school; a fixture definer function over a fixture table with `allowLookup` sees every school's rows when called by `sms_app` with no school set.

- [x] **Step 1: Write the failing tests**

```php
// JobContextTest  (Review Focus 4)
it('runs a SchoolJob in the school it was dispatched from');        // dispatch in A with sync-like worker -> job records CurrentSchool::id() === A and app.school_id === A
it('leaves the worker with no school after the job, even if it throws');
it('throws when a SchoolJob is dispatched with no school set');
it('lets a PlatformJob see no tenant rows');                         // fixture tenant row exists; PlatformJob counts 0 via raw SQL
// SchoolCommandTest
it('requires --school or --all-schools');
it('runs once per active school with --all-schools');
it('refuses an unknown slug');
// DefinerFunctionsTest
it('allows only the five named SECURITY DEFINER functions', function () {
    $names = collect(DB::select("select proname from pg_proc p join pg_namespace n on n.oid=p.pronamespace where n.nspname='public' and prosecdef"))->pluck('proname');
    expect($names->diff(DefinerFunctions::ALLOWED))->toBeEmpty();
});
it('pins search_path and revokes PUBLIC execute on every definer function');
```

- [x] **Step 2: Run** `composer test -- tests/GuardRails/JobContextTest.php tests/GuardRails/DefinerFunctionsTest.php tests/Platform/Tenancy/SchoolCommandTest.php`. Expected: FAIL.
- [x] **Step 3: Implement.** Use the database queue driver; queues are `default`, `notifications` and `imports`.
- [x] **Step 4: Run** the same command. Expected: PASS.
- [x] **Step 5: Commit** `feat: school context for jobs and console, definer-function allow-list`.

---

### Task 4: Guard-rail suites, architecture tests, CI

Every suite discovers its subjects (tables, models, routes, Livewire components) at run time, so later tasks are covered without writing new isolation tests. Few subjects exist yet, so a green result would prove nothing. **Each suite therefore has a canary:** a deliberately broken fixture that the suite must report, kept out of the real assertion by a `fixture_` prefix or a `Tests\Fixtures` namespace.

**Files:**
- Create: `app/Platform/Database/SchemaInspector.php`, `tests/GuardRails/{SchemaConventionsTest,ModelIsolationTest,RouteIsolationTest,RouteAuthorisationTest,ArchitectureTest}.php`, `tests/Support/{RouteWalker,ModelWalker,LivewireWalker,ActsInSchool}.php`, `.github/workflows/ci.yml`
- Create (test only): fixture tables `fixture_bad_no_rls`, `fixture_bad_naive_ts`, `fixture_bad_float`, `fixture_bad_simple_fk`; fixture model `Tests\Fixtures\Models\UnscopedModel`; fixture API route `GET /api/v1/schools/{school}/fixture/unguarded` with no permission; fixture feature modules `tests/Fixtures/Modules/{Good,Bad}/` (`Bad`'s manifest declares no dependency but imports `Good\Models\`); fixture Livewire components `Tests\Fixtures\Livewire\SavesModelDirectly` (calls `$model->save()`) and `Tests\Fixtures\Livewire\UnlockedId` (public `string $studentId` without `#[Locked]`). Fixture routes, modules and components are registered only when `app()->runningUnitTests()` and a `FIXTURES=1` flag is set in canary tests.

**Interfaces:**
- Consumes: `GlobalTables`, `DataClass`/`Classified`, `ModuleRegistry`, `PermissionRegistry` (stubbed here as an empty map until Task 8 fills it).
- Produces:
  - `SchemaInspector::violations(?array $onlyTables = null): array<string, list<string>>` maps table → messages. The checks are:
    1. Every non-global table has `school_id uuid NOT NULL`, RLS enabled **and forced**, the `tenant_isolation` policy, and `unique(school_id, id)`. The only other policy allowed is `definer_lookup`, only on `DefinerFunctions::LOOKUP_TABLES`, and only as `FOR SELECT TO sms_definer` (amended 2026-11-12).
    2. Every FK into a tenant table is composite and includes `school_id`.
    3. No `timestamp without time zone` column.
    4. Every `_amount` column is `bigint`, and no `real`/`double precision` column exists.
    5. Every index on a tenant table leads with `school_id`, except the primary key and the allow-listed contact indexes (`staff`, `guardians`, `students` on `email` and on `phone`; Task 6).
    6. Every FK column has a supporting index.
    7. Every CHECK built by `enum_check` matches its PHP enum (the enum is read from a column comment `enum:App\...` the macro writes).
    8. No FK points into `audit_events` (or the later log tables).
    9. Every tenant table grants `SELECT, INSERT` to `sms_app`.
    10. Every non-framework table has a uuid `id`.
  - `ModelWalker::tenantModels(): list<class-string>` lists every class under `app/` using `BelongsToSchool`.
  - `RouteWalker::schoolRoutes(): list<Route>` lists every route with a `{school}` parameter: the API's `/api/v1/schools/{school}` and the web's `/s/{school:slug}` (Task 12).
  - `LivewireWalker::components(): list<class-string>` lists every Livewire component class under `app/` (any `*\Livewire\` namespace).

- [x] **Step 1: Write the failing tests**

```php
// SchemaConventionsTest  (Review Focus 3)
it('finds no convention violations in real tables', fn () => expect(SchemaInspector::violations())->toBe([]));   // excludes fixture_*
it('reports a tenant table without forced RLS', fn () => expect(SchemaInspector::violations(['fixture_bad_no_rls']))->not->toBeEmpty());
it('reports a naive timestamp, a float column and a non-composite tenant FK');   // three fixture tables
// ModelIsolationTest  (Review Focus 2) — dataset: ModelWalker::tenantModels()
it('has a factory for every tenant model');
it('hides a model created in school A from school B through Eloquent');
it('hides it from school B through raw SQL on its table');
it('rejects inserting it with school B\'s school_id while in school A');
it('carries a Classified attribute');
it('catches the unscoped fixture model');                            // canary: UnscopedModel is reported as missing BelongsToSchool
// RouteAuthorisationTest (static part; the dynamic walkers arrive in Task 8)
it('declares a permission on every school route');                  // API and web: a `can:` middleware on the route
it('catches the unguarded fixture route');                           // canary
// ArchitectureTest  (generated from manifests)
it('lets a feature module import another only via Contracts or Events, and only if declared');
it('finds no dependency cycle between feature modules');
it('catches the undeclared import in the Bad fixture module');      // canary
it('keeps DB::, Poster and other modules out of Http and Livewire namespaces');
// Livewire rules (Review Focus 5) — dataset: LivewireWalker::components()
it('makes no model writes in Livewire components');                // PHP-Parser scan: no ::create, ->save, ->update, ->delete, ->forceDelete, ->insert, ->upsert, ->increment, ->decrement, ->forceFill, ->push; changes go through Actions
it('declares #[Locked] on every public property ending in Id or _id');
it('catches the fixture component that saves a model and the one with an unlocked id');   // canaries
it('allows DB::table, DB::statement, withoutGlobalScope only in Platform and */Queries');
it('makes every ShouldQueue class extend SchoolJob or PlatformJob, and no Mailable or Notification is ShouldQueue');
it('bans SoftDeletes everywhere, env() outside config, and the Cache facade in Modules');
it('bans Carbon::today, today() and now()->toDateString() outside SchoolClock');
it('keeps Modules away from UserIdentifier, SchoolLogin, ContactDirectory and the identity_* function names');
it('lets only Platform\\Identity reference UserIdentifier and the identity_* function names');
it('lets only Platform\\Identity and Platform\\Authorization reference SchoolLogin');
it('keeps Platform from importing anything in Modules');
it('lets only Platform\\Owner reference owner_usage_counts and support_grants_active');
it('bans the word teacher in app/, routes/, lang/ and mobile/lib/');  // string scan; rename guard
```

- [x] **Step 2: Run** `composer test -- tests/GuardRails`. Expected: FAIL (walkers and inspector missing; canaries not reported).
- [x] **Step 3: Implement** the inspector (catalogue queries on `pg_class`, `pg_policy`, `pg_constraint`, `pg_index`, `information_schema.columns`, `information_schema.role_table_grants`), the walkers and the arch tests. The model-write scan uses `nikic/php-parser` (already a dev dependency through Pest/PsySH; require it explicitly if not **(verify at build)**). The Livewire rules check only fixtures until Task 12 adds the first screens.
- [x] **Step 4: Write CI** in `.github/workflows/ci.yml`:
  - a backend job: service `postgres:latest`, run `bin/setup-db.sh`, then `composer test`, `composer analyse` (Larastan, maximum level), `composer audit`, and the Pint check;
  - a mobile job: `flutter analyze`, `flutter test` (added once Task 18 exists; guarded by `if: hashFiles('mobile/pubspec.yaml')`).
- [x] **Step 5: Run** `composer test -- tests/GuardRails`. Expected: PASS, with every canary reported and every real assertion empty.
- [x] **Step 6: Commit** `test: discovering guard-rail suites with canaries, architecture tests and CI`.

---

### Task 5: Identity: users, identifiers, phone normalisation, OTP, SmsSender

**Files:**
- Create: migrations `user_identifiers`, `login_codes` (`users` already has this shape from Task 1). Models `app/Platform/Identity/Models/{User,UserIdentifier,LoginCode}.php` + factories, `Phone.php`, `Identifier.php`, `IdentifierType.php`, `LoginCodeService.php`, `OtpLimiter.php`, `Jobs/SendLoginCode.php`, `Mail/LoginCodeMail.php`, `Sms/{SmsSender,LogSmsSender}.php`, `config/identity.php`, `config/sms.php`, `tests/Support/FakeSmsSender.php`
- Test: `tests/Platform/Identity/{PhoneTest,IdentifierTest,LoginCodeServiceTest,OtpLimiterTest}.php`

**Interfaces:**
- Produces:
  - `users` (global): `id uuid, display_name, is_platform_owner bool default false, last_login_at timestamptz null, merged_into_user_id uuid null, remember_token null, timestampsTz`. No email, phone or password.
  - `user_identifiers` (global): `id, user_id FK, type (enum_check IdentifierType: email|phone), value, verified_at timestamptz null, timestampsTz`, `unique(type, value)`.
  - `login_codes` (global): `id, identifier_type, identifier_value, code_hash, attempts int default 0, expires_at, used_at null, timestampsTz`, `index(identifier_type, identifier_value)`. There is no `user_id`, because the user may not exist yet.
  - `Phone::normalize(string|int|float|null $raw): ?string` strips spaces, dashes, dots, parentheses, a leading `+975`/`975`/`00975` and a trailing `.0`. It returns `+975XXXXXXXX` when the result is 8 digits starting `16`, `17` or `77`, otherwise `null`.
  - `final class Identifier { IdentifierType $type; string $value; static parse(string $raw): ?Identifier }` lowercases and trims an email (anything containing `@` that passes email validation), otherwise uses `Phone::normalize`.
  - `interface SmsSender { public function send(string $e164, string $message): void; }` is bound by `config('sms.driver')` (`log` → `LogSmsSender`, writing to the `sms` log channel). `FakeSmsSender` records `sent: list<array{to:string,message:string}>`.
  - `config/identity.php` holds OTP values. The PRD/§11 rules are fixed: `code_ttl_minutes 10`, `max_attempts 5`, `sends_per_15_min_per_identifier 3`. The new caps are builder defaults the owner may change: `sends_per_day_per_identifier 10`, `sends_per_15_min_per_ip 20`, `sends_per_day_per_ip 100`, `sms_otp_daily_budget 1000`, `sms_otp_budget_alarm_ratio 0.8`.
  - `OtpLimiter::hit(Identifier $id, string $ip): void` throws `TooManyCodeRequests` when any cap is reached. It counts every request, known or unknown, so a 429 reveals nothing. `OtpLimiter::smsBudgetAvailable(): bool` logs `critical` once when the alarm ratio is crossed and returns false when the budget is spent.
  - `LoginCodeService::request(Identifier $id, string $ip, bool $known): void` checks `OtpLimiter::hit` first. If `$known` is false it does nothing. Otherwise it invalidates unused codes for the identifier, stores a hash of a new 6-digit code and dispatches `SendLoginCode` (`PlatformJob`, queue `notifications`). If the identifier is a phone and `smsBudgetAvailable()` is false, it sends nothing and logs. Task 6 supplies `$known`. `LoginCodeService::generateCodeUsing(?callable)` exists for tests.
  - `LoginCodeService::verify(Identifier $id, string $code): bool` is true once per code. A wrong code increments `attempts`; at 5 the code is dead; expired or used codes fail.
  - SMS text is `__('auth.sms_code', ['code' => $code])` with en.json `"auth.sms_code": "Your school app login code is :code. It expires in 10 minutes."`.

- [x] **Step 1: Write the failing tests**

```php
// PhoneTest  (Review Focus 7)
it('normalizes', fn ($in) => expect(Phone::normalize($in))->toBe('+97517123456'))
  ->with(['17123456', '17 12 34 56', '17-123-456', '+97517123456', '975 17123456', '0097517123456', 17123456.0, 17123456]);
it('accepts TashiCell and 16 prefix', fn () => expect(Phone::normalize('77123456'))->toBe('+97577123456')
  ->and(Phone::normalize('16123456'))->toBe('+97516123456'));
it('rejects junk', fn ($in) => expect(Phone::normalize($in))->toBeNull())
  ->with(['1234', '02123456', '171234567', 'abc', '', null]);
// IdentifierTest
it('parses a mixed-case email to lowercase');
it('parses any phone format to E.164');
it('returns null for something that is neither');
// LoginCodeServiceTest
it('emails a code to an email identifier');                       // Queue runs SendLoginCode; Mail::fake asserts LoginCodeMail
it('texts a code to a phone identifier, in any phone format');    // '17 12 34 56' -> FakeSmsSender to +97517123456
it('does nothing for an unknown identifier');
it('verifies the correct code once');
it('rejects an expired code');                                     // travel(11)->minutes()
it('kills the code after 5 wrong attempts');
it('invalidates the previous code when a new one is requested');
it('stores only a hash of the code');
// OtpLimiterTest
it('throttles the 4th request for one identifier within 15 minutes, known or unknown');
it('caps requests per identifier per day');
it('caps requests per IP per 15 minutes and per day');
it('stops SMS codes but not email codes when the daily SMS budget is spent');
```

- [x] **Step 2: Run** `composer test -- tests/Platform/Identity`. Expected: FAIL.
- [x] **Step 3: Implement.** Use `RateLimiter` keys `otp:id:{type}:{value}:15m`, `otp:id:...:day`, `otp:ip:{ip}:15m` and `otp:ip:{ip}:day`. Use a cache counter `otp:sms:{Y-m-d}` for the budget.
- [x] **Step 4: Run** the same command. Expected: PASS.
- [x] **Step 5: Commit** `feat: global identifiers and one-time codes keyed by identifier`.

---

### Task 6: Contact binding: people contact tables, school_logins, identity definer functions

The binding tests need contact-bearing school records, so this task creates the three People tables with only the columns identity needs. They are full tenant tables from day one, and Tasks 8 and 11 extend them with new migrations.

**Files:**
- Create: People migrations `staff` (`name, email null, phone null, archived_at null`), `guardians` (`name, email null, phone null`) and `students` (`first_name, last_name, email null, phone null, login_enabled bool default false, status enum_check StudentStatus active|left`), all via `tenant()`. Contact indexes are `(email)` and `(phone)` on each, on the schema allow-list. Minimal models + factories in `app/Modules/People/Models/`, each `#[Classified(DataClass::Master)]` with `BelongsToSchool`.
- Amended 2026-11-12: `staff`, `guardians`, `students` and `school_logins` call `DefinerFunctions::allowLookup()` in their migrations so the identity functions (owned by `sms_definer`) can read them.
- Create: migration `school_logins` (tenant), `app/Platform/Identity/Models/SchoolLogin.php`, `SubjectKind.php`, `ContactDirectory.php`, `IdentityBinder.php`, migration creating three definer functions via `DefinerFunctions::create`, `Console/MakePlatformOwner.php`
- Test: `tests/Platform/Identity/{ContactDirectoryTest,IdentityBinderTest,TakeoverTest,MakePlatformOwnerTest}.php`

**Interfaces:**
- Consumes: `Identifier`, `CurrentSchool::run`, `DefinerFunctions`.
- Produces:
  - `school_logins` (tenant, `#[Classified(DataClass::Draft)]`: rows are hard-deleted and deliberately **not** audited, because an audit row would show the school who has a login): `user_id FK users, subject_kind (enum_check SubjectKind staff|guardian|student)`, three nullable composite FKs `staff_id`, `guardian_id`, `student_id` (tenantForeign), `matched_on (enum_check IdentifierType), bound_at timestamptz`. `CHECK` that exactly the column matching `subject_kind` is set. Partial unique indexes `(school_id, staff_id, user_id) where staff_id is not null`, and the same for guardian and student. This replaces §3.12's `subject_id` so no polymorphic reference exists outside `audit_events`. `IdentityBinder` is the only writer. Model accessor `subjectId(): string` returns whichever is set.
  - Definer functions (SQL, `STABLE`):
    - `identity_contact_known(type text, value text) returns boolean` checks for any matching contact on non-archived staff, any guardian, or students with `login_enabled and status = 'active'`.
    - `identity_matches_for_contact(type, value) returns table(school_id uuid, subject_kind text, subject_id uuid)` returns the same set of records.
    - `identity_schools_for_user(user_id uuid) returns table(school_id uuid, subject_kind text)` reads `school_logins` joined to active `schools`.
  - `ContactDirectory` (only class that calls them) has `isKnown(Identifier): bool`, `matches(Identifier): list<array{school_id,kind,subject_id}>` and `schoolsFor(User): list<array{school_id,kind}>`.
  - `IdentityBinder::onVerified(Identifier $id): User` finds the user owning a verified identifier, or creates one (`display_name` from the first match's name) with the identifier `verified_at = now`. For each distinct school in `matches()` it calls `CurrentSchool::run($school, fn () => DB::transaction(...insert missing bindings...))`. **Call it outside any transaction**: it switches school between per-school transactions. It sets `last_login_at`.
  - `IdentityBinder::contactChanged(SubjectKind $kind, string $subjectId, ?string $oldEmail, ?string $oldPhone, ?string $newEmail, ?string $newPhone): void` runs inside the current school and the caller's transaction, with no switch. It deletes bindings for that subject whose `matched_on` value changed. For each new value that is a **verified** `user_identifier`, it inserts a binding. It never creates or edits a user or an identifier, and it returns nothing to the caller, so a school learns nothing. For students it binds only when `login_enabled`, and turning `login_enabled` off removes the student binding.
  - `IdentityBinder::subjectRemoved(SubjectKind $kind, string $subjectId): void` deletes every binding for that record (used by `ArchiveStaff` and when a student leaves).
  - `php artisan sms:make-owner {name} {--email=} {--phone=}` creates or flags a platform owner and writes its identifier with `verified_at = now`, because the operator vouches for it. This is the only global identity write outside OTP, and it is console-only.

- [x] **Step 1: Write the failing tests**

```php
// ContactDirectoryTest
it('knows a guardian\'s phone and a staff email');
it('does not know an archived staff member\'s email');
it('does not know a student contact unless login_enabled');
it('does not count a student row that only holds a parent\'s phone as a student match');   // login_enabled false
// IdentityBinderTest
it('creates the user and binds every matching record across two schools on verify');
it('binds once when the same contact is on two guardian rows in one school');            // unique key holds
it('creates a binding when a school saves a contact that is already a verified identifier');
it('removes the binding at once when the school changes the contact');
it('never creates a user or identifier when a school saves a contact');
it('refuses onVerified inside a transaction');                                           // SchoolSwitchInTransaction
// TakeoverTest  (Review Focus 1)
it('does not let a phone added by school A reach a school-B login', function () {
    // B: guardian(email E); U verifies E -> U bound in B.
    // A: guardian(email E, phone P) saved via contactChanged -> U bound in A (U proved E).
    // Holder of P verifies P -> new user U2 != U; U2 bound only in A; ContactDirectory::schoolsFor(U2) has no B.
});
it('gives school A the same outcome whether a contact is known elsewhere or not');       // contactChanged returns void; no exception; audit/after state visible to A identical
// MakePlatformOwnerTest
it('creates an owner with a verified identifier');
```

- [x] **Step 2: Run** `composer test -- tests/Platform/Identity`. Expected: FAIL.
- [x] **Step 3: Implement.** Re-run `tests/GuardRails` too: the three new tenant tables, `school_logins` and the definer functions must pass the schema, isolation and definer suites.
- [x] **Step 4: Run** `composer test -- tests/Platform/Identity tests/GuardRails`. Expected: PASS.
- [x] **Step 5: Commit** `feat: bind logins to school records only by OTP-proven contact`.

---

### Task 7: API conventions and sign-in endpoints

**Files:**
- Create: `app/Platform/Http/{Problem,ProblemCodes,RenderProblems,CursorPage,RequireAppVersion,CreatesWithClientId}.php`, `app/Platform/Identity/Http/AuthController.php`, `app/Platform/Identity/Jobs/SendNewDeviceNotice.php`, `app/Platform/Identity/Mail/NewDeviceMail.php`, `routes/api.php` (v1 group, module route loading), `config/mobile.php`
- Create (test only): fixture route `POST /api/v1/schools/{school}/fixture/things` using `CreatesWithClientId`, and fixture list route using `CursorPage`
- Test: `tests/Platform/Http/{ProblemTest,CursorPageTest,ClientIdTest,AppVersionTest}.php`, `tests/Platform/Identity/{ApiAuthTest,NewDeviceTest}.php`

**Interfaces:**
- Consumes: `Identifier`, `LoginCodeService`, `OtpLimiter`, `ContactDirectory`, `IdentityBinder`.
- Produces:
  - Every API error is `application/problem+json`: `{"type": "about:blank", "title", "status", "code", "detail", "errors"?}`. `code` is stable and listed in `ProblemCodes`: `auth.invalid_code`, `auth.too_many_requests`, `app.upgrade_required`, `school.forbidden`, `resource.not_found`, `resource.id_conflict`, `validation.failed`. `detail` is translated. Validation errors map to `validation.failed` with `errors` keyed by field. Implemented in `bootstrap/app.php` `withExceptions` via `RenderProblems`.
  - `CursorPage::respond(Builder $q, Request $r, string $resource, int $default = 50, int $max = 100): JsonResponse` orders by `id`, takes `?cursor=&limit=` and returns `{"data": [...], "meta": {"next_cursor": string|null}}`. The cursor is an opaque base64 of the last id. No offset pagination.
  - `CreatesWithClientId`: create requests accept an optional `id` (UUIDv7 validation rule). If that id already exists in the current school, it returns the existing resource with 200. If the id collides with a row the school cannot see, it returns 409 `resource.id_conflict`. Stage 1 exercises this only through the fixture route; Stage 2 attendance is its first real user.
  - `FieldError extends DomainException { public string $field; public string $messageKey; }` is how an Action reports a field-level rule (last school admin, guardian contact mismatch). The API renders it as 422 `validation.failed` with `errors[$field]`; the web kit (Task 12) shows it under the field.
  - `RequireAppVersion` (on all `/api/v1`) compares `X-App-Version` (semver) with `config('mobile.min_version')`. If lower it returns 426 `app.upgrade_required` with `"min_version"`. A missing header is allowed (web tools, curl).
  - Endpoints:
    - `POST /api/v1/auth/request-code {identifier}` always returns `202 {"message": __('auth.code_sent_if_exists')}` for a parseable identifier, known or unknown. It returns 422 `validation.failed` if unparseable, and 429 `auth.too_many_requests` when capped. "Known" means a verified `user_identifier` or `ContactDirectory::isKnown`.
    - `POST /api/v1/auth/verify-code {identifier, code, device_id (uuid), device_name}` returns `200 {"token", "user": {"id","display_name"}}`. The token is named `device_id` and has no abilities. A wrong code returns 422 `auth.invalid_code`. It calls `IdentityBinder::onVerified` outside a transaction.
    - `POST /api/v1/auth/logout` returns 204 and deletes the current token.
  - New-device notice: on verify, if the user already had a token or a previous login and `device_id` matches none of their tokens, dispatch `SendNewDeviceNotice` (`PlatformJob`). It notifies the user's other verified identifiers and, for each bound guardian record, that record's *other* contact. It never notifies co-guardians. Push to other devices waits for FCM (not Stage 1).

- [x] **Step 1: Write the failing tests**

```php
// ProblemTest
it('renders a validation error as problem+json with code validation.failed');
it('renders an unknown route as resource.not_found');
// CursorPageTest
it('pages by id with next_cursor and stops with null');
it('caps limit at 100');
// ClientIdTest
it('creates with a client id and returns the same resource on repeat');
it('answers 409 when the client id belongs to a row the school cannot see');
// AppVersionTest
it('answers 426 with min_version when X-App-Version is too old');
it('allows a current version and a missing header');
// ApiAuthTest
it('returns the same 202 body for known and unknown identifiers');
it('returns 429 problem for both known and unknown identifiers once capped');
it('issues a token for a correct code and binds matching records');
it('returns 422 auth.invalid_code for a wrong code');
it('logs out by revoking the current token');
// NewDeviceTest
it('sends no notice on the first ever sign-in');
it('notifies the other contact on the guardian record when a new device signs in');
it('does not notify a co-guardian');
```

- [x] **Step 2: Run** `composer test -- tests/Platform/Http tests/Platform/Identity/ApiAuthTest.php tests/Platform/Identity/NewDeviceTest.php`. Expected: FAIL.
- [x] **Step 3: Implement.**
- [x] **Step 4: Run** the same command. Expected: PASS.
- [x] **Step 5: Commit** `feat: API conventions and passwordless sign-in endpoints`.

---

### Task 8: Staff, staff roles, permissions and school access

**Files:**
- Create: People migration extending `staff` (`staff_no null`, `joined_on date null`, `unique(school_id, staff_no)`), `staff_roles` (tenant), `app/Modules/People/Models/StaffRole.php`, `app/Modules/People/Actions/{SaveStaff,ArchiveStaff}.php`, `app/Platform/Authorization/{Role,PermissionRegistry,SchoolAccess,AccessContext}.php`, `Contracts/StaffRoleSource.php`, `Http/ResolveSchool.php`, `app/Modules/People/Authorization/StaffRoles.php` (binds the contract). Fill `roleGrants` and `permissions` in both manifests.
- Test: `tests/Platform/Authorization/{SchoolAccessTest,ResolveSchoolTest,PermissionRegistryTest}.php`, `tests/Modules/People/StaffActionsTest.php`; extend `tests/GuardRails/{RouteIsolationTest,RouteAuthorisationTest}.php` with the dynamic walkers (they need bindings, roles and `ResolveSchool`)

**Interfaces:**
- Consumes: `SchoolLogin`, `IdentityBinder::contactChanged`, `CurrentSchool`.
- Produces:
  - `staff_roles` (`Master`): `staff_id` tenantForeign `staff`, `role` (`enum_check Role` staff cases), `unique(school_id, staff_id, role)`.
  - `enum Role: string { SchoolAdmin='school_admin'; Principal='principal'; Accountant='accountant'; Facilitator='facilitator'; Librarian='librarian'; Parent='parent'; Student='student'; Support='support'; }` with `isStaff(): bool`.
  - Permissions in Stage 1:
    - `school.year.manage`, `school.class.manage`, `school.subject.manage`, `school.structure.view`;
    - `people.staff.view`, `people.staff.manage`, `people.student.view`, `people.student.manage`, `people.student.import`, `people.enrolment.promote`;
    - `platform.support.manage`;
    - `app.children.view` (parent), `app.sections.view` (facilitator), `app.student.self` (student).
  - Grants:
    - `school_admin`: all `school.*`, `people.*` and `platform.support.manage`;
    - `principal`: `school.structure.view`, `people.staff.view`, `people.student.view`;
    - `facilitator`: `school.structure.view`, `people.student.view` and `app.sections.view`;
    - `accountant` and `librarian`: `school.structure.view` only in Stage 1;
    - `parent`: `app.children.view`;
    - `student`: `app.student.self`;
    - `support`: every `school_admin` permission except `platform.support.manage`.
  - `PermissionRegistry::allows(Role $r, string $permission): bool` reads from the manifests plus a Platform map. Each permission is defined as a Gate ability resolved against the current `AccessContext`.
  - `SchoolAccess::resolve(User $u, School $s): AccessContext` must be **called with `$s` as the current school**. It reads `school_logins` for `$u` under RLS, with no scope bypass, and builds the roles:
    - staff roles from `staff_roles` of bound, non-archived staff, read through `Platform\Authorization\Contracts\StaffRoleSource::rolesFor(string $staffId): list<Role>` (empty for archived staff), which People binds (`People\Authorization\StaffRoles`);
    - `Parent` from a guardian binding;
    - `Student` from a binding to an active student with `login_enabled`;
    - `Support` from an active support grant when `$u->is_platform_owner` (Task 15; none until then).
  - An inactive school gets no roles. `AccessContext` has `roles: list<Role>`, `staffId: ?string`, `guardianIds: list<string>`, `studentId: ?string` and `can(string $permission): bool`.
  - `ResolveSchool` (alias `school`) applies to `/api/v1/schools/{school}`, where `{school}` is the school uuid:
    1. it sets `CurrentSchool` to the requested school;
    2. it calls `resolve`; if there are no roles it clears the school and returns 403 `school.forbidden`;
    3. it binds `AccessContext` in the container.
    It is re-evaluated on every request with nothing cached, and every route declares `->can('<permission>')`.
  - `SaveStaff::handle(array $data, ?Staff $staff = null): Staff` (one transaction) normalises the email to lowercase and the phone via `Phone`, saves, syncs `staff_roles`, and calls `IdentityBinder::contactChanged`. It refuses to remove `school_admin` from the last admin by throwing `FieldError('roles', 'people.staff.last_admin')`. `ArchiveStaff` sets `archived_at` and calls `IdentityBinder::subjectRemoved(SubjectKind::Staff, $staff->id)`. The last-admin rule applies.

- [x] **Step 1: Write the failing tests**

```php
// SchoolAccessTest
it('gives staff roles in the bound school only');
it('derives parent from a guardian binding and student from a login-enabled student binding');
it('gives no roles in a deactivated school');
it('gives no student role once login_enabled is switched off');
// ResolveSchoolTest  (Review Focus 6)
it('returns 403 school.forbidden for a school the user has no binding in');
it('returns 403 with a still-valid token after the staff member is archived');
it('returns 403 with a still-valid token after the school is deactivated');
it('returns 403 with a still-valid token after the school changes the guardian\'s phone');
it('sets CurrentSchool and clears it on 403');
// PermissionRegistryTest
it('grants facilitator app.sections.view and denies people.staff.manage');
it('has a translation for every permission label');
// RouteIsolationTest — dataset: RouteWalker::schoolRoutes() (walks the `/s/{school:slug}` web routes too once Task 12 adds them)
it('answers 403 or 404 to a user of another school');
it('answers 404 when a model parameter belongs to another school');  // id of a B record under A's school prefix
// RouteAuthorisationTest (dynamic)
it('allows and denies each role exactly as the role-permission map says');   // dataset role x route
// StaffActionsTest
it('saves a staff member with facilitator and librarian roles');
it('binds an existing verified login when the staff email is already proven');   // facilitator at two schools -> one user, two bindings
it('refuses to remove the last school admin');
```

- [x] **Step 2: Run** `composer test -- tests/Platform/Authorization tests/Modules/People/StaffActionsTest.php`. Expected: FAIL.
- [x] **Step 3: Implement.** Then run `tests/GuardRails`: the route-authorisation suite now walks real permissions.
- [x] **Step 4: Run** `composer test -- tests/Platform/Authorization tests/Modules/People tests/GuardRails`. Expected: PASS.
- [x] **Step 5: Commit** `feat: school-owned staff roles, permissions and per-request access`.

---

### Task 9: Audit events

**Files:**
- Create: migrations `audit_events` (tenant) and `platform_audit_events` (global), `app/Platform/Audit/{Models/AuditEvent,Models/PlatformAuditEvent,Auditable,AuditWriter,AuditVia}.php`, morph map registration in the Platform provider
- Modify: `Staff`, `StaffRole`, `Student`, `Guardian` (add `Auditable`; they already carry `#[Classified(DataClass::Master)]` from Tasks 6 and 8)
- Test: `tests/Platform/Audit/{AuditWriterTest,AuditableTest,AuditGrantsTest}.php`, `tests/GuardRails/AuditCoverageTest.php`

**Interfaces:**
- Produces:
  - `audit_events` (`Fact`) has `occurred_at timestamptz, actor_user_id uuid null FK users, actor_role text null, via (enum_check AuditVia web|api|job|console|support), request_id text null, action text, subject_type text null, subject_id uuid null, before jsonb null, after jsonb null, reason text null, ip inet null`. The migration revokes `UPDATE, DELETE` on it from `sms_app`, and no FK points at it.
  - `platform_audit_events` has the same shape without `school_id`, but with `school_id_ref uuid null` (plain value). It records owner actions.
  - `AuditWriter::record(string $action, ?Model $subject = null, ?array $before = null, ?array $after = null, ?string $reason = null): AuditEvent` takes the actor, role, via, request_id and ip from the request, job or console context. `AuditVia::Support` is set when the actor's only role in the school is `Support`.
  - `Auditable` trait writes `{morph}.created`, `{morph}.updated` (changed attributes only) and `{morph}.archived` (when `archived_at` or `status` changes to the archived value). Attributes listed in `$auditRedact` (always including `cid`, `cid_encrypted`, `cid_hash`) are written as `"[redacted]"`.
  - The morph map holds stable strings: `people.staff`, `people.staff_role`, and more as models arrive (`school.section`, `people.student`, …). `Relation::requireMorphMap()` is on.

- [x] **Step 1: Write the failing tests**

```php
// AuditWriterTest
it('records actor, via, request id and a stable subject type');
it('marks events made under a support-only role as via=support');
// AuditableTest
it('writes created, updated (diff only) and archived events');
it('redacts cid in before and after');
// AuditGrantsTest
it('lets sms_app insert and select audit_events but not update or delete them');   // each -> QueryException
// AuditCoverageTest — dataset: ModelWalker::tenantModels()
it('uses Auditable on every Master and Config model');
it('uses a morph-map alias, never a class name, in subject_type');
```

- [x] **Step 2: Run** `composer test -- tests/Platform/Audit tests/GuardRails/AuditCoverageTest.php`. Expected: FAIL.
- [x] **Step 3: Implement.**
- [x] **Step 4: Run** the same command. Expected: PASS.
- [x] **Step 5: Commit** `feat: insert-only audit events with required auditing of master data`.

---

### Task 10: Academic structure

**Files:**
- Create in `app/Modules/School/`: migrations `academic_years`, `classes`, `sections`, `subjects`, `class_subjects` (all `tenant()`); models `AcademicYear`, `SchoolClass` (`$table = 'classes'`), `Section`, `Subject`, `ClassSubject` + factories (all `Auditable`, `Master` or `Config`); `Actions/{SaveAcademicYear,MakeYearCurrent,SaveClass,SaveSection,SaveSubject,SyncClassSubjects,CopySectionsForward}.php`; enum `AcademicYearStatus`
- Test: `tests/Modules/School/{AcademicYearTest,SectionTest,ClassSubjectTest}.php`

**Interfaces:**
- Produces:
  - `academic_years` has `name, starts_on date, ends_on date, status (enum_check upcoming|current|closed)`, `CHECK (ends_on > starts_on)`, an exclusion constraint so one school's years never overlap (`EXCLUDE USING gist (school_id WITH =, daterange(starts_on, ends_on, '[]') WITH &&)`), and a partial unique index on `(school_id) where status = 'current'`. The `btree_gist` extension is created in a migration as `sms_owner` **(verify at build: a trusted extension is creatable by the database owner)**.
  - `classes` (permanent) has `name, position int, archived_at null` and `unique(school_id, name)`. Positions follow display order: ELC, PP, I … XII.
  - `sections` (per year) has `academic_year_id` and `class_id` (tenantForeign), `name`, and `class_facilitator_staff_id` (tenantForeign `staff`, nullable), with `unique(school_id, academic_year_id, class_id, name)`. (Core modules may reference each other; Global Constraints.)
  - `subjects` has `name, code null, archived_at null`. `class_subjects` has `class_id` and `subject_id` (tenantForeign) and `unique(school_id, class_id, subject_id)`.
  - `MakeYearCurrent::handle(AcademicYear $y): void` runs in one transaction: it sets the previous current year to `closed` and this one to `current`.
  - `CopySectionsForward::handle(AcademicYear $from, AcademicYear $to): int` creates in `$to` each `(class, name)` of `$from` that is missing there, copying the class facilitator, and returns the number created.

- [x] **Step 1: Write the failing tests**

```php
// AcademicYearTest
it('makes a year current and closes the previous one');
it('rejects two current years in one school at the database');      // direct insert -> unique violation
it('rejects overlapping years in one school at the database');
it('allows the same dates in two different schools');
// SectionTest
it('keeps 5A of 2026 and 5A of 2027 as different rows with their own class facilitator');
it('rejects a class facilitator from another school');               // composite FK (Review Focus 3)
it('copies sections forward without duplicating existing ones');
// ClassSubjectTest
it('assigns subjects to a class once');
```

- [x] **Step 2: Run** `composer test -- tests/Modules/School`. Expected: FAIL.
- [x] **Step 3: Implement.**
- [x] **Step 4: Run** `composer test -- tests/Modules/School tests/GuardRails`. Expected: PASS.
- [x] **Step 5: Commit** `feat: academic years, permanent classes, per-year sections and subjects`.

---

### Task 11: Students, guardians, enrolments and placements

**Files:**
- Carried from Task 7 (2026-11-13): add the real `NewDeviceTest` case `does not notify a co-guardian` (two guardians linked to one student via `guardian_students`); Task 7 could only test an unrelated guardian.
- Create in `app/Modules/People/`:
  - migrations extending `students` (`admission_no`, `date_of_birth date null`, `gender enum_check Gender male|female|other null`, `cid_encrypted text null`, `cid_hash text null`, with `unique(school_id, admission_no)` and partial `unique(school_id, cid_hash) where cid_hash is not null`) and `guardians` (`relation null`, with partial unique `(school_id, phone) where phone is not null` and `(school_id, email) where email is not null`);
  - new tables `guardian_students`, `enrolments`, `enrolment_placements`;
  - models `Guardian`, `GuardianStudent`, `Enrolment`, `EnrolmentPlacement` + factories;
  - `Support/CidHasher.php`;
  - `Actions/{SaveStudent,SaveGuardian,LinkGuardian,EnrolStudent,ChangeSection,PromoteYear}.php`.
- Test: `tests/Modules/People/{StudentTest,GuardianTest,EnrolmentTest,PromotionTest}.php`

**Interfaces:**
- Consumes: `IdentityBinder::contactChanged`, `Phone`, `SchoolClock::today()`, Task 10 models.
- Produces:
  - `CidHasher::hash(string $cid): string` is an HMAC-SHA256 with a dedicated app key (`config('identity.cid_hmac_key')`) after stripping spaces. `Student::cid` is a virtual attribute: set writes `cid_encrypted` (encrypted cast) and `cid_hash`.
  - `guardian_students` (`Master`) has `guardian_id` and `student_id` (tenantForeign), `is_primary bool` and `unique(school_id, guardian_id, student_id)`.
  - `enrolments` (`Master`) has `student_id`, `academic_year_id` and `class_id` (tenantForeign), `roll_no int null`, `status (enum_check EnrolmentStatus active|left|completed)`, `joined_on date` and `left_on date null`, with `unique(school_id, student_id, academic_year_id)`.
  - `enrolment_placements` (`Master`) has `enrolment_id` and `section_id` (tenantForeign), `starts_on date` and `ends_on date null`:
    - an exclusion constraint so placements of one enrolment never overlap;
    - a partial unique `(school_id, enrolment_id) where ends_on is null`;
    - a `BEFORE INSERT OR UPDATE` trigger raising if the section's `academic_year_id` or `class_id` differ from the enrolment's.
  - `Student::currentEnrolment(): HasOne` is the enrolment in the current year. `Enrolment::currentPlacement(): HasOne` is the placement with `ends_on` null.
  - `SaveGuardian::handle(array $data, ?Guardian $g = null): Guardian` normalises the contacts. Within the school it reuses a guardian with the same phone or email. If the phone matches one guardian and the email matches another, or the email differs from the matched guardian's, it throws `GuardianContactMismatch extends FieldError` (field `phone`; a within-school error the school may see). It calls `contactChanged`.
  - `SaveStudent::handle(array $data, ?Student $s = null): Student`. `login_enabled` may be true only when the student has an email or phone. It calls `contactChanged` for the student.
  - `EnrolStudent::handle(Student $s, Section $sec, ?CarbonImmutable $on = null): Enrolment` uses `$on`, defaulting to `SchoolClock::today()`. It creates the enrolment for the section's year and class plus an open placement. It throws `DomainException` if the student is already enrolled that year.
  - `ChangeSection::handle(Enrolment $e, Section $to, CarbonImmutable $on): EnrolmentPlacement` requires the same year and class. It closes the open placement at `$on - 1 day` and opens a new one from `$on`. The enrolment row is unchanged.
  - `PromoteYear::handle(AcademicYear $from, AcademicYear $to, array<string $fromSectionId => string $toSectionId> $map, list<string> $exceptStudentIds = []): int` runs in one transaction. For each active `$from` enrolment whose placement at `$from->ends_on` is in a mapped section, it sets the enrolment to `completed` with `left_on = $from->ends_on` and closes the placement. It then creates a `$to` enrolment for the target section's class with a placement from `$to->starts_on`. Excepted students are skipped (the caller handles repeaters and leavers). It returns the number promoted.

- [x] **Step 1: Write the failing tests**

```php
// StudentTest
it('stores CID encrypted and finds duplicates by blind index within the school');
it('allows the same admission_no and the same CID in two different schools');
it('refuses login_enabled without a student contact');
it('binds a student login only when login_enabled');
// GuardianTest
it('reuses a guardian with the same phone for a sibling');
it('rejects a second guardian with the same phone at the database');
it('raises GuardianContactMismatch when phone and email point at different guardians');
it('links a guardian to two students once each');
// EnrolmentTest
it('enrols a student and finds the current enrolment and placement');
it('refuses a second enrolment for the same student and year at the database');
it('changes section mid-year as a dated placement under the same enrolment');
it('rejects overlapping placements at the database');
it('rejects a placement in a section of another year or class at the database');
it('rejects an enrolment pointing at another school\'s student');    // composite FK (Review Focus 3)
// PromotionTest
it('promotes mapped sections and keeps last year intact');
it('skips excepted students');
```

- [x] **Step 2: Run** `composer test -- tests/Modules/People`. Expected: FAIL.
- [x] **Step 3: Implement.**
- [x] **Step 4: Run** `composer test -- tests/Modules tests/GuardRails`. Expected: PASS.
- [x] **Step 5: Commit** `feat: students, guardians, one enrolment per year with dated placements`.

---

### Task 12: School web: UI kit, shell, tenancy and OTP sign-in

This builds the shared kit (§1.6, §13 item 1) together with the first screens that use it: sign-in, the school chooser and the school home. Every later screen is built from the kit, so the kit's own tests carry the isolation and permission checks for its tables and actions.

**Files:**
- Create `app/Platform/Ui/`:
  - `Table/{WithDataTable,Column,SelectFilter,RowAction}.php`;
  - `Forms/HandlesFieldErrors.php` (trait);
  - `Navigation.php`, `NavItem.php`;
  - Blade views in `app/Platform/Ui/Resources/views/` registered as the anonymous component namespace `ui`: `table`, `form`, `field/{text,phone,email,date,select,multiselect,toggle}`, `confirm-dialog`, `empty-state`, `page-header`, `shell`.
- Create: `resources/css/app.css` (theme tokens), `app/Platform/Authorization/Http/SetSchoolTenant.php`, `app/Platform/Identity/Livewire/{OtpLogin,SchoolChooser,NotLinked}.php` + views, `app/Platform/Ui/Livewire/SchoolHome.php`, `routes/web.php`.
- Create (test only): `tests/Fixtures/Livewire/FixtureTable.php` (a kit table over `fixture_parents` with one filter, one permission-gated row action needing a reason).
- Test: `tests/Platform/Ui/{DataTableTest,ConfirmDialogTest,FormFieldsTest,NavigationTest}.php`, `tests/Platform/Identity/WebLoginTest.php`, `tests/GuardRails/LivewireTenancyTest.php`.

**Interfaces:**
- Consumes: `LoginCodeService`, `OtpLimiter`, `IdentityBinder::onVerified`, `ContactDirectory::schoolsFor`, `SchoolAccess`, `AccessContext`, `FieldError` (Task 7), the module manifests' `nav`.
- Produces:
  - **Look.** Theme tokens are copied from `prototype/index.html` `:root`:
    - colours: `bg/surface #FFFFFF`, `ink #18212B`, `muted #5A6672`, `line #D9DFE3`, `brand #00C4F8`, `accent #0077A8`, `accent-soft #E2F7FE`, plus good/warn/bad/info and their soft variants;
    - radius `8px`;
    - fonts: Bricolage Grotesque (display), Figtree (body), JetBrains Mono (mono).
    The fonts are self-hosted from `@fontsource` npm packages, not Google Fonts, so the app makes no foreign font call. Tokens live wherever the installed Tailwind expects theme config **(verify at build)**.
  - **`WithDataTable`**, a trait for Livewire components:
    - abstract `query(): Builder` (a scoped Eloquent query) and `columns(): list<Column>`;
    - optional `filters(): list<SelectFilter>`, `rowActions(): list<RowAction>`, `defaultSort(): array{string,'asc'|'desc'}`;
    - public state `string $search`, `array $filterValues`, `?string $cursor`, all kept in the URL.
    - Paging is `cursorPaginate(25)` on the sort column plus `id` as tie-breaker **(verify at build: cursor paging with a non-unique sort column)**. Search applies `ilike` to `searchable()` columns.
    - `runRowAction(string $key, string $rowId, ?string $reason = null): void`:
      1. aborts 403 unless `AccessContext::can($action->permission)`;
      2. loads the row through `query()->whereKey($rowId)->firstOrFail()`, so another school's id is a 404;
      3. requires `$reason` (min 5 characters) when the action asks for one;
      4. calls the action's handler, which must call a module Action.
    - Hidden actions are not rendered, and are refused if called anyway.
  - **Builders:**
    - `Column::make(string $key, string $labelKey)` with `->sortable()`, `->searchable()`, `->format(Closure)`, `->badge(Closure)`;
    - `SelectFilter::make(string $key, string $labelKey, Closure $options, Closure $apply)`;
    - `RowAction::make(string $key, string $labelKey)` with `->permission(string)`, `->confirm(string $messageKey, bool $reason = false)`, `->tone('default'|'danger')`, `->visible(Closure)`, `->handle(Closure(Model $row, ?string $reason): void)`.
    - There is no built-in delete action. Archive actions use `tone('danger')`.
  - **Forms:**
    - `<x-ui::form submit="save">` with a sticky submit bar;
    - field components (`<x-ui::field.text name="form.name" :label="__('...')" hint="..."/>` and the others) bind with `wire:model` and show `$errors->first(name)` under the field;
    - `HandlesFieldErrors` catches `FieldError` from an Action and calls `addError($e->field, __($e->messageKey))`.
    - Each screen uses a Livewire `Form` object for its data.
  - **Other components:**
    - `<x-ui::confirm-dialog>` is a modal with an optional required reason textarea and confirm/cancel; its translated message comes from the action;
    - `<x-ui::empty-state title body>` with an optional action slot;
    - `<x-ui::page-header title subtitle>` with an actions slot.
  - **`<x-ui::shell>`** has a left nav from `Navigation::for(AccessContext): list<NavItem>`, a top bar with the school name and logo, a "Switch school" link (only with more than one school) and Sign out. `NavItem` is built from manifest `nav` entries `{route, labelKey, icon, permission}`; only permitted items are shown. Filtering by `school_modules` arrives in Stage 2.
  - **Routes** (`routes/web.php`):
    - `/login` and `/s/{school:slug}/login` both go to `OtpLogin`. The second shows only that school's name and logo.
    - `POST /logout`.
    - `/schools` goes to `SchoolChooser`, which lists only schools where the user has a staff role or `support`.
    - `/not-linked` goes to `NotLinked`: "This account isn't linked to a school's staff yet. Parents and students use the mobile app."
    - The group `/s/{school:slug}` has middleware `web, auth, school.web` and loads every module's `Routes/web.php`. `/s/{slug}` itself is `SchoolHome` (`can:school.structure.view`, a placeholder dashboard).
    - Every route in the group declares `can:<permission>`.
  - **`OtpLogin`:**
    - step one takes the identifier and calls `request`, with the same message for known and unknown;
    - step two takes the code and calls `verify`, then `onVerified`, then `Auth::login`, with `session()->regenerate()`.
    - It redirects:
      - a platform owner to `/owner`;
      - when opened from `/s/{slug}/login`, to that school if the user has a staff role there;
      - a user with one staff school to `/s/{slug}`;
      - a user with several to `/schools`;
      - anyone else to `/not-linked`.
    - Throttling uses `OtpLimiter`.
  - **`SetSchoolTenant`** (alias `school.web`) is the only place web tenancy is applied. It:
    1. resolves the slug;
    2. calls `CurrentSchool::set`;
    3. resolves `AccessContext`, returning 403 if there are no roles or the school is inactive;
    4. binds the context;
    5. clears the school in `terminate`.
    It runs before `SubstituteBindings` (middleware priority) so model route parameters resolve under the school scope **(verify at build)**. It is registered, together with the route's `can:` middleware, as Livewire persistent middleware, so every update request re-applies both against the original route **(verify at build)**.
  - Every Livewire component holding a model id declares it `#[Locked]` (Task 4's architecture test enforces this).

- [x] **Step 1: Write the failing tests**

```php
// DataTableTest — FixtureTable
it('searches, filters and pages with a cursor');
it('shows the empty state when nothing matches');
it('loads a row-action target through the scoped query, so another school\'s id is 404');
it('hides a row action the user lacks permission for and refuses it if called anyway');
// ConfirmDialogTest
it('requires a reason when the row action asks for one');
// FormFieldsTest
it('shows a validation error under its field');
it('shows a FieldError thrown by an Action under the named field');
// NavigationTest
it('builds navigation only from items the user may see');
// WebLoginTest
it('signs a staff member in with a code and lands in their only school');
it('lands in the school whose /s/{slug}/login was used');
it('shows the chooser for a user with staff roles in two schools');
it('sends a platform owner to /owner and a parent-only user to /not-linked');
it('shows the same message for known and unknown identifiers');
// LivewireTenancyTest  (Review Focus 6)
it('returns 403 when a user opens another school\'s slug');
it('returns 403 on a Livewire update after the staff member is archived mid-session');
it('returns 403 on a Livewire update after the school is deactivated mid-session');
it('returns 403 on a Livewire update when the role behind the route permission is removed');
it('rejects a Livewire update whose school was tampered to another school');
it('rejects tampering with a #[Locked] id property');
it('keeps two tabs on two schools writing to their own school');   // two components' updates interleaved -> each write lands in its own school
```

- [x] **Step 2: Run** `composer test -- tests/Platform/Ui tests/Platform/Identity/WebLoginTest.php tests/GuardRails/LivewireTenancyTest.php`. Expected: FAIL.
- [x] **Step 3: Implement** the kit, then the shell, middleware and sign-in screens on it. Run `npm install` and `npm run build`, adding `@fontsource/bricolage-grotesque @fontsource/figtree @fontsource/jetbrains-mono` with no version constraint.
- [x] **Step 4: Run** `composer test -- tests/Platform tests/GuardRails`. Expected: PASS. The route walkers now cover the `/s/{school:slug}` routes.
- [x] **Step 5: Commit** `feat: Livewire UI kit, school web shell with slug tenancy and OTP sign-in`.

---

### Task 13: Setup and staff screens

**Files:**
- Create in `app/Modules/School/`:
  - `Livewire/AcademicYears/{Index,Form}.php`, `Livewire/Classes/{Index,Form}.php`, `Livewire/Sections/{Index,Form}.php` (year picker; class facilitator select), `Livewire/Subjects/{Index,Form,ClassSubjects}.php`, and their views;
  - `Actions/{ArchiveClass,ArchiveSubject}.php`;
  - `Routes/web.php`;
  - `nav` entries in `module.php`.
- Create in `app/Modules/People/`: `Livewire/Staff/{Index,Form}.php` + views, `Routes/web.php`, and `nav` entries.
- Test: `tests/Modules/School/SetupScreensTest.php`, `tests/Modules/People/StaffScreensTest.php`

**Interfaces:**
- Consumes: the Task 10 and Task 8 Actions, the Task 12 kit, `AccessContext`.
- Produces: routes under `/s/{school:slug}`:

  | Path | Component | Route permission | Write permission |
  |------|-----------|------------------|------------------|
  | `/setup/years`, `/setup/years/create`, `/setup/years/{year}/edit` | AcademicYears | `school.structure.view` (index), `school.year.manage` (forms) | `school.year.manage` |
  | `/setup/classes`, `/setup/classes/create`, `/setup/classes/{class}/edit` | Classes | as above | `school.class.manage` |
  | `/setup/sections?year=`, `/setup/sections/create`, `/setup/sections/{section}/edit` | Sections | as above | `school.class.manage` |
  | `/setup/subjects`, `/setup/subjects/create`, `/setup/subjects/{subject}/edit`, `/setup/classes/{class}/subjects` | Subjects, ClassSubjects | as above | `school.subject.manage` |
  | `/staff`, `/staff/create`, `/staff/{staff}/edit` | Staff | `people.staff.view` (index), `people.staff.manage` (forms) | `people.staff.manage` |

  - Every form component has `#[Locked] public ?string $recordId`. It saves only by calling the module Action and uses `HandlesFieldErrors` (for example the last-admin rule shows under `roles`).
  - Row actions:
    - years: "Make current" (confirm);
    - classes and subjects: "Archive" (confirm);
    - staff: "Archive" (confirm with reason; the reason goes into the audit event).
  - No delete buttons.
  - The class facilitator select lists the school's non-archived staff through a scoped query.
  - The staff form takes name, staff_no, email, phone and roles (multiselect of the staff cases of `Role`).

- [x] **Step 1: Write the failing tests**

```php
// SetupScreensTest
it('creates an academic year and makes it current');
it('adds a class and a section in the current year with a class facilitator');
it('assigns subjects to a class');
it('archives a subject and hides it from pickers');
it('forbids a facilitator from the setup forms but lets them view the lists');
it('offers only this school\'s staff in the class facilitator select');   // §1.6 relationship select scoped
it('answers 404 for another school\'s year id in the edit URL');
it('saves through the Action, so an audit event is written');
// StaffScreensTest
it('adds a staff member with facilitator and librarian roles');
it('shows the same result for a contact known elsewhere and an unknown one');   // no "has login" hint anywhere on the page
it('shows the last-admin rule as a field error on roles');
it('archives a staff member with a reason recorded in the audit event, and their access ends on the next request');
it('lets a principal view but not edit staff');
```

- [x] **Step 2: Run** `composer test -- tests/Modules/School/SetupScreensTest.php tests/Modules/People/StaffScreensTest.php`. Expected: FAIL.
- [x] **Step 3: Implement** on the kit (`WithDataTable` for every index, `<x-ui::form>` for every form).
- [x] **Step 4: Run** `composer test -- tests/Modules tests/GuardRails`. Expected: PASS.
- [x] **Step 5: Commit** `feat: school setup and staff screens`.

---

### Task 14a: The student record from the admission form (added 2026-11-14)

Spec: ARCHITECTURE §3.15 and owner decisions O20–O23. Source forms: `docs/admission/`.

**Files:**
- Create in `app/Modules/People/`:
  - **new migrations** (the student and guardian migrations have already run on dev, so don't edit them):
    - extending `students`;
    - extending `guardians`;
    - extending `guardian_students`;
    - `student_emergency_contacts`;
    - `student_questionnaires`;
  - enum `Dzongkhag` (20 cases) and enum `GuardianRole` (father|mother|guardian);
  - models `StudentEmergencyContact` and `StudentQuestionnaire`, with factories;
  - `Questionnaires/{Definition,Section,Question,Sensitivity,Nps2027}.php`;
  - Actions `SaveStudent` (extended), `SaveGuardian` (extended: occupation, work address, CID), `LinkGuardian` (role and relationship), `SaveEmergencyContacts`, `SaveQuestionnaire`;
  - Authorization: permission `people.student.health.view` for school_admin and principal, and for a facilitator only for students in sections they are class facilitator of (a per-student check, not a role grant alone).
- Test: `tests/Modules/People/{StudentRecordTest,QuestionnaireTest,HealthAccessTest}.php`

**Interfaces:**
- `students` gains nullable columns:
  - `nationality`;
  - `passport_no` (encrypted);
  - `emis_code` (partial unique per school);
  - `religion`, `home_language`, `previous_school`, `previous_grade`;
  - `application_date date`, `application_no` (partial unique per school), `office_remarks`;
  - `present_village`, `present_gewog`, `present_dzongkhag` (enum_check Dzongkhag);
  - `permanent_village`, `permanent_gewog`, `permanent_dzongkhag` (enum_check Dzongkhag).
- `guardians` gains `occupation`, `work_address`, `cid_encrypted`, and `cid_hash` (partial `unique (school_id, cid_hash)`). `SaveGuardian` also reuses a guardian by CID within the school. A CID that matches a different guardian than the phone or email does throws `GuardianContactMismatch` on field `cid`.
- `guardian_students` gains `role` (enum_check GuardianRole, nullable for links made before this task) and `relationship` (text, null), with a partial `unique (school_id, student_id, role) where role is not null`.
- `student_emergency_contacts`:
  - columns `student_id` (tenantForeign), `name`, `relationship`, and `phone` (normalised with `Phone`);
  - Master;
  - not read by any identity lookup; a guard-rail test asserts this.
- `student_questionnaires`:
  - columns `student_id` (tenantForeign), `definition` (text), `answers jsonb` (partnership and child-profile answers), `health_answers` (encrypted text: health and support answers plus allergies), `completed_on date null`, `acknowledged_by text null`, `acknowledged_on date null`;
  - `unique (school_id, student_id, definition)`;
  - Master; Auditable with `health_answers` redacted.
- `SaveQuestionnaire::handle(Student $s, string $definition, array $answers): StudentQuestionnaire` validates the answers against the definition (unknown keys refused, choice values checked). It splits the answers by section sensitivity into `answers` or `health_answers`.
- **`HealthAccess`:**
  - `HealthAccess::canView(Student $s): bool` is true for a school admin or principal, and for a facilitator who is class facilitator of one of the student's current-year sections.
  - `HealthAccess::read(Student $s): array` checks `canView`, writes the audit event `people.student.health.viewed`, then returns the decrypted answers.
- **Allergies** live in the health answers. `Student::hasAllergyNote()` is a boolean the list can show as a badge without decrypting. It is set by `SaveQuestionnaire` and SaveStudent.

- [x] **Step 1: Write the failing tests**

```php
// StudentRecordTest
it('stores the admission-form fields and refuses a duplicate EMIS code or application no in the same school');
it('allows the same EMIS code in two different schools');
it('stores a passport number encrypted and never in the audit log');
it('keeps up to three guardians in fixed roles and refuses a second Father');
it('reuses a guardian by CID for a sibling, and raises a mismatch when CID and phone point at different guardians');
it('never offers an emergency contact phone to sign-in');
// QuestionnaireTest
it('saves answers validated against the definition and refuses unknown questions');
it('stores health answers encrypted, apart from the other answers, and redacts them in the audit log');
// HealthAccessTest
it('lets the school admin and principal read health answers, and audits each read');
it('lets a class facilitator read health answers only for students in their own section');
it('refuses a librarian, an accountant and another section\'s facilitator');
```

- [x] **Step 2: Run** `composer test -- tests/Modules/People`. Expected: FAIL.
- [x] **Step 3: Implement.** Use additive migrations only, and migrate the dev DB additively.
- [x] **Step 4: Run** `composer test -- tests/Modules tests/GuardRails`. Expected: PASS.
- [x] **Step 5: Commit** `feat: the student record from the admission form, with a restricted health questionnaire`.

---

### Task 14: Student, guardian, section-change and promotion screens

> **Amended 2026-11-14 (O20–O23):** the student form follows the admission form, built on Task 14a:
> - three guardian slots (Father, Mother, Guardian) instead of "up to 2";
> - every Task 14a core field, grouped as on the paper form (Student, Previous education, Parents, Address, Emergency contact, Office use);
> - a Questionnaire tab with three parts, Health and support (shown only when `HealthAccess::canView`, each open audited), Partnership (admin and principal) and Child profile;
> - an allergy badge in the student list for every staff member who may view the student (O25; the details stay restricted).
>
> - **Adding a student is a stepped form (owner, 2026-11-14):**
>   1. Student;
>   2. Previous education;
>   3. Parents (Father, Mother and Guardian; each can be skipped; reusing a sibling's parent is offered and confirmed, O8);
>   4. Address;
>   5. Emergency contacts;
>   6. Class and office use (a section of the current or an upcoming year (O24), application date and no, remarks);
>   7. Questionnaire (can be skipped and filled in later from the student's Questionnaire tab);
>   8. Review and save.
>
>   Each Next validates that step with the same rules the Actions use. Back keeps what was typed. Nothing is saved until Review and save, which runs SaveStudent, the guardian saves and links, SaveEmergencyContacts, EnrolStudent and, if filled, SaveQuestionnaire, all in one transaction. No drafts: half-done entries are not kept (drafts arrive with Stage 5 applications). Editing a student uses tabs with the same sections.
> Extra tests: "validates each step before moving on and saves nothing until Review and save"; "saves the whole student, guardians, emergency contact, enrolment and questionnaire in one transaction, and rolls all of it back if one part is refused"; from a librarian and from another section's facilitator"; "shows the allergy badge to every staff viewer but the details only to those who may see health information".

**Files:**
- Create in `app/Modules/People/Livewire/Students/`: `Index.php`, `Form.php`, `ChangeSection.php` and `Promote.php`, plus their views. Add routes and nav entries to `People/Routes/web.php` and `module.php`.
- Test: `tests/Modules/People/StudentScreensTest.php`

**Interfaces:**
- Consumes: the Task 11 Actions and the Task 12 kit.
- Produces (under `/s/{school:slug}`):
  - **`/students`** (`people.student.view`) is a kit table with filters for year, class and section, search on name and admission no, and columns for admission no, name, class, section and status.
  - **`/students/create`** and **`/students/{student}/edit`** (`people.student.manage`) hold:
    - the student fields;
    - a section for the current year (enrolment on create);
    - up to 2 guardians, each saved by `SaveGuardian` and linked by `LinkGuardian`;
    - a "Give the student their own login" toggle (`login_enabled`).
    `GuardianContactMismatch` (a `FieldError`) shows under that guardian's phone.
  - **`/students/{student}/change-section`** (`people.student.manage`) runs `ChangeSection` from a date. It uses `#[Locked] public string $enrolmentId`.
  - **`/promotion`** (`people.enrolment.promote`) is a stepped page:
    1. choose the from and to years;
    2. run `CopySectionsForward`;
    3. map from-sections to to-sections;
    4. tick the exceptions;
    5. confirm with the count;
    6. run `PromoteYear`.
  - Roles: `school_admin` edits; `principal` and `facilitator` read.
  - No screen shows whether a guardian or student "has a login" (`SchoolLogin` is unreachable from `Modules\`; Task 4 architecture test).

- [x] **Step 1: Write the failing tests**

```php
it('creates a student enrolled in a section with a guardian who can then sign in');   // then API verify for the guardian phone -> bound as parent
it('reuses an existing guardian for a sibling');
it('allows a guardian without contacts, who has no login');
it('gives a student their own login only with a contact');
it('shows a guardian contact mismatch under the guardian phone');
it('changes section from the screen as a dated placement');
it('promotes a year from the screen with sections copied forward and repeaters excluded');
it('lets a facilitator view but not edit students');
it('returns no other school\'s students from list search');          // §1.6 search test
it('never renders login status for a guardian or student');
```

- [x] **Step 2: Run** `composer test -- tests/Modules/People/StudentScreensTest.php`. Expected: FAIL.
- [x] **Step 3: Implement** on the kit.
- [x] **Step 4: Run** `composer test -- tests/Modules tests/GuardRails`. Expected: PASS.
- [x] **Step 5: Commit** `feat: student, guardian, section change and promotion screens`.

---

### Task 15: Owner area and support access

**Files:**
- Create in `app/Platform/Owner/`:
  - `OwnerUsage.php`, `SupportGrantsActive.php`;
  - `Actions/{CreateSchool,SetSchoolActive}.php`;
  - `Contracts/FirstAdminCreator.php`;
  - `Http/EnsurePlatformOwner.php`;
  - `Livewire/{Schools,CreateSchool}.php` + views;
  - `Routes/web.php` (group `/owner`).
- Create: `app/Modules/People/Owner/CreateFirstAdmin.php` (binds the contract), and a migration creating `owner_usage_counts` and `support_grants_active` via `DefinerFunctions::create`.
- Create in `app/Platform/Support/`: migration `support_grants` (tenant), `Models/SupportGrant.php` + factory, `Actions/{GrantSupport,RevokeSupport}.php`, `AuditSupportRequests.php` (middleware), `Livewire/SupportAccess.php` + view, `Routes/web.php`.
- Modify: `SchoolAccess` (Support role); add `AuditSupportRequests` to `SetSchoolTenant`'s group and to `ResolveSchool`.
- Test: `tests/Platform/Owner/OwnerAreaTest.php`, `tests/Platform/Support/SupportAccessTest.php`, `tests/GuardRails/DefinerFunctionsTest.php` (extend)

**Interfaces:**
- Consumes: `Identifier`, `FirstAdminCreator` (bound by People), `CurrentSchool::run`, `AuditWriter`, the Task 12 kit and shell (with an owner nav).
- Produces:
  - `owner_usage_counts() returns table(school_id uuid, students bigint, staff bigint, active_users bigint)` counts active students, non-archived staff, and distinct bound users with `last_login_at` in the last 30 days. It returns counts only. `OwnerUsage::all(): array<string, array{students:int, staff:int, active_users:int}>` is its only caller.
  - `support_grants_active() returns table(school_id uuid, expires_at timestamptz)` lists grants where `revoked_at is null and expires_at > now()`. `SupportGrantsActive::all()` is its only caller.
  - `support_grants` (`Config`, `Auditable`) has `granted_by_user_id FK users, expires_at timestamptz, revoked_at timestamptz null`. The durations offered are 1, 4 and 24 hours.
  - `CreateSchool::handle(string $name, string $slug, string $timezone, string $adminName, ?string $adminEmail, ?string $adminPhone): School` requires at least one admin contact. It builds an unsaved `School` with a generated id, then runs `CurrentSchool::run($school, fn () => DB::transaction(...))`. Inside it inserts the school, calls `FirstAdminCreator::create($adminName, $adminEmail, $adminPhone)` (People: `SaveStaff` with role `school_admin`), and writes `platform_audit_events`. **It never creates a user.**
  - `SetSchoolActive::handle(School $s, bool $active): void` is audited in `platform_audit_events`.
  - Owner routes are the group `/owner` with middleware `web, auth, owner`, and **no tenancy**: `CurrentSchool` stays empty.
    - `/owner` is `Schools`, a kit table over `School::query()` with name, slug and active flag, the three counts from `OwnerUsage::all()` (memoised per request), a row action "Activate/Deactivate" (confirm), and an "Open school" link only when `SupportGrantsActive` lists the school.
    - `/owner/schools/create` is `CreateSchool`.
    There is no other route to school data.
  - Under an active grant, `SchoolAccess` gives an owner `Role::Support` in that school. `AuditSupportRequests` writes `audit_events` (`action = 'support.request'`, `via = support`, method and path in `after`) for every web or API request, including Livewire updates, whose only role is `Support`.
  - `/s/{school:slug}/support` (`platform.support.manage`) is the `SupportAccess` page. It grants with a duration, revokes, and shows current and past grants with their support audit events.

- [ ] **Step 1: Write the failing tests**

```php
// OwnerAreaTest
it('forbids non-owners from /owner');
it('keeps no school set during owner requests');
it('creates a school whose first admin is a staff row and can sign in by OTP');   // no users row until verify
it('shows usage counts but no student names');                                    // assertDontSee seeded student name
it('deactivates and reactivates a school, audited in platform_audit_events');
it('shows Open school only while a grant is active');
// SupportAccessTest
it('denies the owner a school without a grant');
it('allows the owner while a grant is active, as role support');
it('denies after the grant expires');                                             // travel past expires_at
it('denies after the grant is revoked, including on the next Livewire update');
it('writes an audit event with via=support for each request under support');
it('only lets school admins grant support');
// DefinerFunctionsTest (extend)
it('has exactly the five allowed definer functions now');                          // set equality, not subset
```

- [ ] **Step 2: Run** `composer test -- tests/Platform/Owner tests/Platform/Support tests/GuardRails/DefinerFunctionsTest.php`. Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** `composer test`. Expected: PASS.
- [ ] **Step 5: Commit** `feat: owner area with counts-only usage and audited support grants`.

---

### Task 16: Excel import of students and guardians

**Files:**
- Create in `app/Modules/People/`:
  - migration `student_imports` (tenant, `Draft`);
  - `Models/StudentImport.php`;
  - `Import/{ImportTemplate,StudentSheetReader,StudentRowValidator,ImportContext}.php`;
  - `Jobs/{ValidateStudentImport,CommitStudentImport}.php` (both `SchoolJob`, queue `imports`);
  - `Livewire/ImportStudents.php` + view, route `/s/{school:slug}/students/import` in `People/Routes/web.php`.
- Test: `tests/Modules/People/StudentImportTest.php` (fixtures built in-test with the openspout writer)

> **Amended 2026-11-14 (O20–O23):** the template gains columns for the Task 14a core fields (nationality, EMIS code, passport, previous school and grade, both addresses, one emergency contact, application date and no), and guardian columns per role (`father_*`, `mother_*`, `guardian_*`, with name, relationship, CID, occupation, phone, email) instead of `guardian1_*`/`guardian2_*`. The questionnaire is not imported.

**Interfaces:**
- Consumes: `SaveStudent`, `SaveGuardian`, `LinkGuardian`, `EnrolStudent`, `Phone`, `CidHasher`.
- Produces:
  - Template columns (exact header row): `admission_no, first_name, last_name, date_of_birth, gender, cid, class, section, guardian1_name, guardian1_relation, guardian1_email, guardian1_phone, guardian2_name, guardian2_relation, guardian2_email, guardian2_phone`. `ImportTemplate::download()` serves `.xlsx`. Required fields are `admission_no`, `first_name`, `class`, `section` and `guardian1_name`.
  - Header matching ignores case and whitespace (`First Name` → `first_name`). Rows where every cell is blank are skipped. `date_of_birth` accepts Excel dates, `YYYY-MM-DD` and `DD/MM/YYYY`.
  - `student_imports` has `uploaded_by_user_id`, `status (enum_check validating|validated|failed|committing|committed)`, `rows text null` (encrypted array cast, because it holds CID), `errors jsonb` (row number → list of messages, no CID values), `summary jsonb`, `committed_at null`.
  - The upload is stored temporarily at `storage/app/private/imports/{school_id}/{import_id}.xlsx` and deleted once parsed.
  - `ValidateStudentImport` parses and validates every row and saves the import. It saves nothing else.
  - `StudentRowValidator::validate(array $row, int $rowNumber, ImportContext $ctx): list<string>` reports:
    - missing required fields;
    - a class or section unknown in the current year;
    - a bad phone or bad email;
    - a duplicate `admission_no` or CID (by `cid_hash`) within the file or already in this school;
    - a guardian phone and email that point at different guardians in this school, or at one guardian with a different contact (within-school only).
    Messages use `__()`. No lookup leaves the current school.
  - `CommitStudentImport` refuses if errors exist, if the import is already committed, or if there is no current academic year. In one transaction it creates students through `SaveStudent`, enrols them through `EnrolStudent`, and creates or reuses guardians through `SaveGuardian` (same phone or email in the school → same guardian), which binds logins for already-proven contacts. Then it sets `rows = null` and status `committed` (purge).
  - Screen (`can:people.student.import`, built on the kit): upload (Livewire file upload), then a `wire:poll` status, then a kit table of errors by row, then an "Import N students" button (confirm dialog) shown only when error-free. It also has a template download link and `#[Locked] public ?string $importId`.

- [ ] **Step 1: Write the failing tests**

```php
it('imports students, enrols them for the current year and links guardians');
it('normalizes header case and spacing');                        // Review Focus 9
it('skips blank trailing rows');                                  // Review Focus 9
it('flags a duplicate admission_no within the file');             // Review Focus 9
it('flags an admission_no or CID that already exists in the school');
it('does not see another school\'s CID or admission_no as a duplicate');
it('normalizes mixed phone formats and numeric cells');           // Review Focus 7
it('reports a bad phone as a row error');                         // Review Focus 7
it('creates one guardian for siblings on different rows');        // Review Focus 8
it('reports a guardian whose phone matches one guardian and email another');   // Review Focus 8
it('reports an unknown class or section');
it('shows row errors on the screen and the import button only when error-free');
it('saves nothing until commit and refuses to commit with errors');
it('runs validate and commit as jobs in the uploading school');   // Review Focus 4: Queue::fake asserts schoolId; then run -> rows in that school only
it('purges stored rows after commit and never stores CID in plain text');   // raw select on rows column is not JSON-readable; null after commit
it('gives the import\'s guardian phone a login only in this school');        // Review Focus 1 via import path
```

- [ ] **Step 2: Run** `composer test -- tests/Modules/People/StudentImportTest.php`. Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** `composer test`. Expected: PASS.
- [ ] **Step 5: Commit** `feat: validated, queued Excel import of students and guardians`.

---

### Task 17: Mobile API: me, children, sections, student self (moved to Stage 2 — O26)

**Files:**
- Create: `app/Platform/Identity/Http/MeController.php`; in `app/Modules/People/Http/Api/V1/`: `ChildrenController`, `MySectionsController`, `StudentSelfController`, `Resources/{ChildResource,SectionSummaryResource,StudentSelfResource}`; `app/Modules/People/Routes/api_v1.php`
- Test: `tests/Modules/People/MobileApiTest.php`, `tests/Platform/Identity/MeTest.php`

**Interfaces:**
- Consumes: `ContactDirectory::schoolsFor`, `SchoolAccess`, `ResolveSchool`, `CursorPage`.
- Produces (all `auth:sanctum`, ids are uuid strings):
  - `GET /api/v1/me` returns `{"user": {"id","display_name"}, "schools": [{"id","name","slug","logo_url","roles": ["parent","facilitator",...]}]}`. It is built from `schoolsFor`, then `CurrentSchool::run` + `SchoolAccess::resolve` per school, between transactions. It excludes `support`.
  - `GET /api/v1/schools/{school}/children` (`can:app.children.view`) returns a cursor envelope of `{"id","first_name","last_name","admission_no","class","section"}`, covering only students linked to this user's bound guardian rows.
  - `GET /api/v1/schools/{school}/my-sections` (`can:app.sections.view`) returns a cursor envelope of `{"id","class","section","academic_year","student_count"}` for current-year sections where `class_facilitator_staff_id` is the user's bound staff id.
  - `GET /api/v1/schools/{school}/student/me` (`can:app.student.self`) returns the student's own record with the current class and section.
  - The route walkers from Task 4 cover all of these automatically.

- [ ] **Step 1: Write the failing tests**

```php
// MeTest
it('lists a parent\'s schools with roles across two schools');   // one login, children at two schools
it('lists a facilitator-parent with both roles in one school');
// MobileApiTest
it('lists only this guardian\'s children in this school');
it('does not leak children of another guardian');
it('lists a facilitator\'s current-year sections with student counts');
it('returns the student\'s own record');
it('returns 403 school.forbidden problem+json for a role the user does not have');
it('pages children with next_cursor');
```

- [ ] **Step 2: Run** `composer test -- tests/Modules/People/MobileApiTest.php tests/Platform/Identity/MeTest.php`. Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** `composer test`. Expected: PASS.
- [ ] **Step 5: Commit** `feat: mobile API for profile, children, sections and student self`.

---

### Task 18: Flutter app skeleton (moved to Stage 2 — O26)

**Files:**
- Create: `mobile/` (via `flutter create`), `lib/{main,app,router}.dart`, `lib/core/api/{api_client,api_problem,cursor_page}.dart`, `lib/core/{token_store,device_id,providers}.dart`, `lib/features/update/presentation/update_required_screen.dart`, `lib/l10n/app_en.arb`, `l10n.yaml`
- Test: `mobile/test/core/api/{api_client_test,cursor_page_test}.dart`

**Interfaces:**
- Produces:
  - `ApiClient(Dio dio, TokenStore tokens, String appVersion)`:
    - sends `Authorization: Bearer` when a token exists, `Accept: application/json` and `X-App-Version`;
    - takes its base URL from `--dart-define=API_BASE_URL` (default `http://10.0.2.2:8000/api/v1`);
    - parses any problem+json error into `ApiProblem(int status, String code, String detail, Map<String, List<String>> errors)` and throws it;
    - on 401 clears the token and emits on `Stream<void> onUnauthorized`;
    - on 426 emits on `Stream<String> onUpgradeRequired` (min version).
  - `CursorPage<T> { List<T> data; String? nextCursor; static CursorPage<T> fromJson(Map, T Function(Map)) }`.
  - `TokenStore` (`read`/`write`/`clear`, backed by `flutter_secure_storage`). `DeviceId.get(): Future<String>` generates a UUIDv7 once and stores it.
  - Riverpod providers `apiClientProvider`, `tokenStoreProvider` and `deviceIdProvider`. All ids in Dart models are `String`. All visible strings come from `AppLocalizations`.

- [ ] **Step 1: Create**

```bash
cd /Users/sam/Desktop/Sam/dev/SMS && flutter create --org bt.abit --project-name sms_app --platforms android,ios mobile
cd mobile && flutter pub add flutter_riverpod dio go_router flutter_secure_storage package_info_plus intl uuid
flutter pub add flutter_localizations --sdk=flutter && flutter pub add dev:mocktail
```

Set `generate: true` in `pubspec.yaml`.

- [ ] **Step 2: Write the failing tests**

```dart
test('adds bearer token and X-App-Version', ...);
test('throws ApiProblem with code from a problem+json body', ...);
test('clears token and signals on 401', ...);
test('signals upgrade required on 426 with min_version', ...);
test('parses the cursor envelope', ...);
```

- [ ] **Step 3: Run** `flutter test`. Expected: FAIL.
- [ ] **Step 4: Implement.**
- [ ] **Step 5: Run** `flutter test && flutter analyze`. Expected: PASS, no issues.
- [ ] **Step 6: Commit** `chore: scaffold Flutter app with API client and problem handling`.

---

### Task 19: Flutter sign-in (moved to Stage 2 — O26)

**Files:**
- Create: `lib/features/auth/data/auth_repository.dart`, `lib/features/auth/application/auth_controller.dart`, `lib/features/auth/presentation/{request_code_screen,verify_code_screen}.dart`
- Test: `mobile/test/features/auth/{auth_controller_test,request_code_screen_test,verify_code_screen_test}.dart`

**Interfaces:**
- Consumes: `ApiClient`, `TokenStore`, `DeviceId`, Task 7 endpoints.
- Produces:
  - `AuthRepository`: `requestCode(String identifier)`, `verifyCode(String identifier, String code)` (sends `device_id` and the device name, stores the token), `logout()`.
  - `AuthController` (`AsyncNotifier<AuthState>`) with `AuthState` = `signedOut | codeSent(identifier) | signedIn`. It starts `signedIn` if a token exists.
  - Request screen: one field, "Email or phone number". After sending, it always shows "If this account exists, we sent a code". It shows a translated message for `auth.too_many_requests`.
  - Verify screen: a 6-digit field, "Resend code" disabled for 60 seconds, and the error shown by `ApiProblem.code` (`auth.invalid_code`), never by text matching.
  - Router: `signedOut` → `/login`, `signedIn` → `/home`, upgrade signal → `/update`.

- [ ] **Step 1: Write the failing tests**

```dart
test('moves to codeSent after requesting a code', ...);
test('stores the token and moves to signedIn on a correct code', ...);
test('stays on codeSent and exposes auth.invalid_code on 422', ...);
testWidgets('shows the same confirmation for any identifier', ...);
testWidgets('disables resend for 60 seconds', ...);
testWidgets('routes to the update screen on 426', ...);
```

- [ ] **Step 2: Run** `flutter test`. Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** `flutter test && flutter analyze`. Expected: PASS.
- [ ] **Step 5: Commit** `feat: passwordless sign-in in the mobile app`.

---

### Task 20: Flutter home: school switcher and role screens (moved to Stage 2 — O26)

**Files:**
- Create: `lib/features/home/data/{me_repository,models}.dart`, `lib/features/home/application/selected_school.dart`, `lib/features/home/presentation/{home_screen,school_switcher,parent_home,facilitator_home,student_home,no_schools}.dart`
- Test: `mobile/test/features/home/home_screen_test.dart`, `mobile/test/features/home/me_repository_test.dart`

**Interfaces:**
- Consumes: Task 17 API.
- Produces:
  - Models (all ids `String`): `Me`, `SchoolSummary {id, name, slug, logoUrl, roles: List<String>}`, `Child`, `SectionSummary`, `StudentSelf`.
  - `MeRepository`: `Future<Me> me()`, `Future<CursorPage<Child>> children(String schoolId, {String? cursor})`, `Future<CursorPage<SectionSummary>> mySections(String schoolId, {String? cursor})`, `Future<StudentSelf> studentMe(String schoolId)`.
  - `selectedSchoolProvider` remembers the last school id in secure storage and defaults to the first school.
  - The home screen shows a school switcher only for more than one school. It shows one tab per role held in the selected school: `parent` → `ParentHome` (children with class and section), `facilitator` → `FacilitatorHome` (sections with counts), `student` → `StudentHome` (own class). With no schools it shows `NoSchools`: "Your school hasn't linked this account yet. Please contact the school office." plus Sign out.
  - These are placeholders that later stages fill.

- [ ] **Step 1: Write the failing tests**

```dart
test('parses string ids from /me', ...);
testWidgets('hides the switcher for a single school', ...);
testWidgets('shows children for a parent', ...);
testWidgets('shows parent and facilitator tabs for a facilitator-parent', ...);
testWidgets('shows the contact-office message with no schools', ...);
```

- [ ] **Step 2: Run** `flutter test`. Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** `flutter test && flutter analyze`. Expected: PASS.
- [ ] **Step 5: Commit** `feat: mobile home with school switcher and role views`.

---

### Task 21: Two-school demo seed and end-to-end check

**Files:**
- Create: `backend/database/seeders/DemoSeeder.php`, `README.md` (root: how to set up the database roles, run the backend and the queue worker; the mobile part is added with Stage 2's Task 18)
- Test: `tests/DemoSeedTest.php`

**Interfaces:**
- Produces: `php artisan db:seed --class=DemoSeeder` creates:
  - one platform owner (via `sms:make-owner`);
  - two schools, "Demo Pilot School" and "Second Demo School", each created through `CreateSchool` and each seeded inside its own `CurrentSchool::run`, so the seeder never switches inside a transaction;
  - in each school: classes ELC, PP, I–VII, one section `A` per class in a current academic year, 1 admin, 3 facilitators as class facilitators, and 20 students with guardians (two sibling pairs sharing a guardian);
  - one student with `login_enabled`;
  - one guardian whose phone is on a child record in both schools (one login, two schools). The seed keeps this guardian; the check that they see one child in each school through `/me` and `/children` moves to Stage 2 with Task 17 (O26).

- [ ] **Step 1: Write the failing tests**

```php
it('seeds two usable schools');                                     // counts above per school, including the shared guardian
it('passes the schema, model-isolation and route-isolation suites on the seeded data');  // re-run SchemaInspector::violations() === [], and per tenant model: raw count in A excludes B
it('has exactly the five definer functions and sms_app cannot bypass RLS');
```

- [ ] **Step 2: Run** `composer test -- tests/DemoSeedTest.php`. Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** the full suite: `cd backend && composer test && composer analyse`. Expected: all PASS. Check that CI is green. (The `flutter test && flutter analyze` run moves to Stage 2 with Tasks 18–20, O26.)
- [ ] **Step 5: Manual check:**
  1. Run `php artisan serve` and `php artisan queue:work --queue=notifications,imports,default`.
  2. Sign in on the web as the demo admin; the code is in `storage/logs/laravel.log` via the mail log driver.
  3. Import the template with 3 rows.
  4. While signed in as the demo admin of Demo Pilot School, open `/s/second-demo-school` in a second tab and confirm a 403.
  (Signing in to the Flutter app as an imported guardian and seeing the child on the home screen moves to Stage 2 with Tasks 17–20, O26.)
- [ ] **Step 6: Commit** `chore: two-school demo seed and run instructions`.

---

## Year-end screens (added 2026-12-03)

The follow-up named in the Task 14 batch review (FINAL-4 I3 and the ruling under it): no screen can unlink or replace a parent, mark a student as left, enrol an existing student into a year, or re-admit a leaver. Without them the pilot cannot run a year end, and the fees leaver worklist, settlement and away months (Fees C11, C12) cannot be reached. The owner approved the task on 2026-12-03. It is built in two tasks, in this order, on top of the fees build (HEAD `e4af146`).

Binding for both tasks: this plan's Global Constraints; `docs/ARCHITECTURE.md` §3.4 (no deletes: void, keep history), §3.5 (audit), §3.6 (leaving, enrolments) and owner decisions O7, O8, O12, O13, O14, O18, O22, O24; the fees plan's Global Constraints where a People write meets Fees (the lock order, `EnrolmentChangeGate`). "Facilitator", never "teacher". Screens use the in-house UI kit (no Filament), `HandlesFieldErrors`, kit confirm dialogs and `#[Locked]` ids, as the Task 14 screens do. Every new string goes in `lang/en.json`. Migrations are additive and run on the dev database with `php artisan migrate --database=pgsql_owner`, never fresh or wipe.

### Task 22: Unlink or replace a parent

A guardian record is shared by siblings (O8), so taking a parent off one student must never delete or rewrite the guardian. Today a blanked slot on the Parents tab does nothing, and no Action ends a link (Task 14.1 M2; FINAL-4 I2's carry).

**Files:**
- Create: `app/Modules/People/Actions/UnlinkGuardian.php`; one additive migration in `app/Modules/People/Database/Migrations/` (and whatever the guard rails need for it: RLS, grants, schema inspector).
- Modify: `Models/GuardianStudent.php`, `Actions/LinkGuardian.php`, `Actions/SaveStudentGuardians.php`, every reader of `guardian_students` (see below), `Livewire/Students/Edit.php` and `Show.php` with their views, `lang/en.json`.
- Test: `tests/Modules/People/UnlinkGuardianTest.php`, and additions to the student screens tests.

**Interfaces:**
- Produces: `UnlinkGuardian::handle(GuardianStudent $link, string $reason): GuardianStudent`, permission `people.student.manage`, one transaction.
  - The link is **ended, not deleted**: it keeps its row with who ended it, when, and the reason (required, trimmed, at most 255 characters; blank is a `FieldError` on `reason`). The guardian row is not touched. An ended link is never edited or ended again (`FieldError`, found under the lock).
  - The student's row is locked as `LinkGuardian` locks it for a primary change (`Student::lockForRelatedWrite`), so an unlink and a link on the same student take turns. Follow People's student-then-children order.
  - An ended link frees its slot (Father, Mother or Guardian) and its place as primary: the unique indexes for "one guardian per slot", "each pair once" and "one primary per student" count only links that are not ended. The same guardian can be linked to the same student again later; that is a new link row, and the ended one stays as history.
  - If the ended link was the primary one, the student has no primary guardian until one is chosen. Ruling (controller, on the owner's behalf): the last parent may be unlinked, because the add form already allows a student with no parents. The screen warns before it does so.
  - The audit event carries the reason.
  - **Every reader of links shows only links that are not ended**, unless it is showing history. Find them all: `Guardian::students`, `Student::guardians`, the list, record and edit screens, the import's guardian matching and ledger, `SaveStudentGuardians`, the sibling reuse offer, the demo seed, Fees (statement, reminders, receipts: whoever is texted or shown as the parent), and login reconciliation. List each reader in the report with what was done.
  - **A parent whose link is ended loses the child at once.** Sign-in tokens never expire (O4), so nothing may rely on a new sign-in. Whatever today derives "this login is a parent of this student at this school" must stop counting an ended link in the same transaction, and a guardian with no remaining link at the school is no longer a parent there (follow what `ReconcilesLogins` already does when a contact is removed). A guardian with another child at the school keeps that child.
- Screens:
  - **Parents tab of `/students/{student}/edit`:** each filled slot gets "Remove from this student", which opens a kit confirm dialog with the reason field and, when the guardian has other children at the school, the line that they stay the parent of those children. Removing the last parent, or the primary one, says so in the dialog.
  - **Replace** is remove, then fill the freed slot as the add form does (a new guardian, or a confirmed reuse, O8). The tab must never again turn one person into another by typing over a slot: when the name or a contact of a filled slot is changed to match nobody stored, the tab asks whether this is a correction to the same person (saved on the shared guardian, and the tab says it changes the siblings' record too) or a different person (unlink with a reason, then link the new one, in one transaction).
  - **`/students/{student}`** shows current parents, and below them "Past parents" with the day each was removed and the reason, for those who may manage students.

- [x] **Step 1: Write the failing tests**

```php
it('ends a guardian link with a reason and keeps the guardian and the link row');
it('refuses a blank reason and a link that is already ended');
it('frees the slot and the primary place, so another guardian can take them');
it('links the same guardian to the same student again as a new link');
it('leaves the guardian linked to their other children');
it('stops the unlinked parent being a parent of the child at once, without a new sign-in');   // token made before the unlink
it('keeps the parent for a sibling at the same school and for a child at another school');
it('lets an unlink and a link on one student take turns');                                       // race
it('shows no ended link in the list, the record, the edit tab, the import match or the sibling offer');
it('sends no fee reminder or receipt to an unlinked parent');
it('removes a parent from the Parents tab with a reason, warning on the last and on the primary');
it('replaces a parent as a different person without changing the shared guardian');
it('saves a correction to the same person on the shared guardian and says so');
it('shows past parents with the day and the reason to those who may manage students only');
it('refuses the unlink from a facilitator, and from another school');
```

- [x] **Step 2: Run** `composer test -- tests/Modules/People`. Expected: the new tests FAIL.
- [x] **Step 3: Implement.**
- [x] **Step 4: Run** `composer test`, `composer test -- --parallel`, `composer analyse`, `vendor/bin/pint --test` and `npm run build`. Expected: all PASS, PHPStan at max with no baseline. Run the migration on the dev database as the owner role.
- [x] **Step 5: Browser check** on the demo school: remove a parent who has a sibling there, replace one, and open the record's past parents.
- [x] **Step 6: Commit** `feat(people): a parent can be removed from a student or replaced, keeping the history`.

**As built (2026-12-03):**
- A parent is removed from one student by ending the link (`UnlinkGuardian`), with a reason. The guardian record is never changed or deleted, so siblings keep the parent. Replacing a parent ends the old link and makes a new one in one save; a change to the same person is saved on the shared guardian.
- The parent role ruling: a login has the parent role at a school only while the guardian has at least one current link to a student there (`ParentRoleSource`, bound by People). Removing a parent from their last child takes the school away at once; linking them again gives it back. `docs/ARCHITECTURE.md` §3.12 says this, pending the owner's confirmation.
- An ended link never changes again, for any role: the Platform macro `freezeOnceSet` adds a trigger that runs after every update and refuses any change to a row whose `ended_at` is set. Delete stays granted, as ruled.
- Every reader of `guardian_students` reads current links only, except the record's past parents and the fees reminders log, which show history on purpose.

---

### Task 23: Mark as left, enrol an existing student, re-admit

Three screens over Actions that exist: `SaveStudent` (status `left`, `left_on`, `upcoming_enrolment`; O7, O13), `EnrolStudent` (O24) and `ReadmitStudent` (O14). The Actions' rules are the screens' rules; a screen adds none and repeats none. Read each Action's doc block first.

**Files:**
- Create in `app/Modules/People/Livewire/Students/`: `MarkLeft.php`, `Enrol.php`, `Readmit.php` and their views (or kit dialogs on `Show`, if that is how the Task 14 screens do a one-step action; say which in the report).
- Modify: `Routes/web.php`, `Livewire/Students/Show.php` and `Index.php` with their views, `lang/en.json`, `tests/GuardRails/ScreenPermissionsTest.php` and the role-map pins.
- Test: `tests/Modules/People/YearEndScreensTest.php`; a Fees acceptance test beside the C11 and C12 tests.

**Interfaces:**
- Produces (under `/s/{school:slug}`):
  - **Mark as left** (`people.student.manage`), from the record of an active student. Fields: the leaving day (the school's today by default) and, only when the student has an enrolment in a year that has not started, the choice to close it or void it (O13). A confirm step names the student, the class and the day. `SaveStudent`'s refusals show under their fields (`left_on_too_early`, `upcoming_enrolment_required`, and the `EnrolmentChangeGate` refusal when Fees will not let the coming-year enrolment be voided).
  - **Enrol in a year** (`people.student.manage`), from the record of an active student who has no enrolment that is not void in the chosen year. The year is the current one or an upcoming one (O24); the section list is that year's sections that are not void, grouped by class, every class offered, so a student held back is enrolled in the same class again and a student who skipped promotion is placed by hand. Fields: year, section, the joining day (today kept within the year). `EnrolStudent`'s refusals show under their fields.
  - **Re-admit** (`people.student.readmit`, the school admin alone), from the record of a student who has left. Fields: a section of the current year (only the enrolment's own class when that year's enrolment was closed by the leaving) and the return day. `ReadmitStudent`'s refusals show under their fields. The button is not rendered for anyone else, and the route refuses them.
  - **Reaching the students.** The student list finds a student who has left, and one with no enrolment in the year (`enrolment=none` exists; add a status filter if left students cannot be told apart or found by search). The record shows the three buttons only when the Action would not refuse on the student's status, and shows the leaving day of a student who has left.
  - **The promotion screen's skipped students** (repeaters, the not-promoted) link to the record's "Enrol in a year", so a year end can be finished from the screens alone.
- Fees acceptance, end to end on a fees school (the reason this task exists):
  - a student marked as left from the screen appears in Fees' Needs attention leavers list and can be settled there (`SettleLeaver`);
  - a student re-admitted from the screen appears for away months (`SettleAwayMonths`), and their later dues generate;
  - an existing student enrolled from the screen gets a fee enrolment and dues on the next run, as an admitted student does.
  No Fees code should need to change. If it does, stop and report why before changing it.
- Parked items in this area to fix here: `ReadmitStudent` changes the caller's model before its transaction commits (Task OD minor; copy after the transaction).

- [x] **Step 1: Write the failing tests**

```php
it('marks a student as left from the record, closing the enrolment and placement on the day');
it('asks what to do with a coming-year enrolment only when there is one, and does it');
it('shows the leaving refusals under their fields, the fees refusal to void among them');
it('enrols an existing student in the current year and in an upcoming year');
it('enrols a held-back student in the same class again');
it('offers enrol only when the student has no enrolment in the year that is not void');
it('re-admits a leaver into the same class from a day, as the school admin');
it('re-admits a leaver whose year has no enrolment through a fresh enrolment');
it('refuses re-admit to a principal and an accountant, and does not render the button');
it('finds a left student and an unenrolled student from the student list');
it('links each skipped student on the promotion screen to enrol in a year');
it('lists the new routes in the screen permissions map');
it('returns no other school\'s student on any of the three screens');
it('puts a leaver marked from the screen on the fees leavers list and settles them');
it('puts a re-admitted student up for away months and bills them again');
it('gives an existing student enrolled from the screen a fee enrolment and dues');
```

- [x] **Step 2: Run** `composer test -- tests/Modules/People tests/Modules/Fees`. Expected: the new tests FAIL.
- [x] **Step 3: Implement.**
- [x] **Step 4: Run** `composer test`, `composer test -- --parallel`, `composer analyse`, `vendor/bin/pint --test` and `npm run build`. Expected: all PASS.
- [x] **Step 5: Browser check** on Demo Pilot School: mark a student as left and settle them in Fees; re-admit them; enrol a not-enrolled student; walk a promotion with one student held back and enrol that student from the link. (As done: the promotion walk ran on Browser Check School, because a promotion cannot be undone and the demo school has no 2027 year.)
- [x] **Step 6: Commit** `feat(people): mark as left, enrol an existing student and re-admit from the student record`.

**As built (2026-12-04):**
- Mark as left, Enrol in a year and Re-admit are pages, not dialogs on the record: each has its own route and permission (`people.student.manage`, and `people.student.readmit` for the school admin alone), and the promotion screen links to Enrol in a year with the next year chosen. The record shows each button only where its Action would not refuse on the student's status, and shows the day a student left.
- The screens add no rules. Where a screen shows a choice that depends on an Action's rule (the coming-year question, the class a re-admission reopens in), it reads it from the same place the Action does (`Enrolment` scopes, `ReadmitStudent::reopenedClass`).
- `SaveStudent` now changes the caller's copy of the student only after its transaction has committed, as `ReadmitStudent` does, so a refused save leaves the caller's model as it was.
- Section lists on Enrol in a year and Re-admit are flat "class · section" labels in the classes' order. Grouping them under class headings is parked until the kit select has option groups.
- The fees leaver features are reached from these screens and proven end to end (`tests/Modules/Fees/YearEndScreensFeesTest.php`) with no Fees code changed.
