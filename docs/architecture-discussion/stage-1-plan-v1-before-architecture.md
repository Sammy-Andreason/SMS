# Stage 1: Platform Foundation Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A multi-school Laravel platform with passwordless login, school setup, staff, students, guardians, per-year enrolments and Excel import, plus a Flutter app shell where parents, students and teachers sign in and see their schools.

**Architecture:** One Laravel app serves the staff web UI (Livewire) and a versioned JSON API (Sanctum tokens) for the Flutter app. Multi-tenancy is a single database where every school-owned row has `school_id`, enforced by a fail-closed global scope driven by a `CurrentSchool` context that middleware sets after checking access. Logins (`users`) are global; everything else belongs to one school.

**Tech Stack:** PHP 8.5, Laravel 13, Livewire, Tailwind (Laravel default Vite setup), Pest, Sanctum, openspout/openspout, PostgreSQL 17 (dev), SQLite in-memory (tests). Flutter 3.44 stable / Dart 3.12 with flutter_riverpod, dio, go_router, flutter_secure_storage, flutter_localizations + intl, mocktail.

**Spec:** `docs/PRD.md` (Stage 1 = §5, §6, §8 row 1). Read it before starting.

## Global Constraints

- Install every package at its latest version with no version constraint: `composer require vendor/pkg`, `flutter pub add pkg` (owner's standing rule).
- Repo layout: `backend/` (Laravel), `mobile/` (Flutter), `docs/` at the repo root `/Users/sam/Desktop/Sam/dev/SMS`.
- No passwords anywhere. Sign-in is email + one-time code; SMS one-time code for users without email (PRD §6.2).
- All user-facing text goes through translation: `__()` with keys in `backend/lang/en.json`; Flutter text in `mobile/lib/l10n/app_en.arb`. English only (PRD §6.4).
- Phone numbers are stored as E.164 `+975` followed by 8 digits. Valid mobile prefixes: `16`, `17` (Bhutan Telecom), `77` (TashiCell).
- One school can never query or learn anything about another school's data, including whether a CID, phone or email exists there (PRD §4, §6.1).
- The platform owner sees school status and usage counts only, unless a school admin grants time-limited support access; every support access is logged (PRD §6.1).
- A student's class and section live on a per-academic-year `enrolments` row, never on `students` (PRD §6.1a).
- Fixed staff roles: `school_admin`, `principal`, `accountant`, `teacher`, `librarian`. `parent` and `student` are derived from guardian/student records, not stored as memberships (PRD §5).
- OTP rules: 6 digits, valid 10 minutes, 5 wrong attempts kills the code, max 3 code sends per identifier per 15 minutes, a new code invalidates the previous one, codes stored hashed.
- Every commit message ends with:
  ```
  Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
  Claude-Session: https://claude.ai/code/session_01TXFTEZeQvEgTphGAhuXYek
  ```

## Review Focus

1. **Phone numbers in mixed formats from Excel** (`17 12 34 56`, `17-123-456`, `+97517123456`, numeric cell `17123456.0`) must all normalize to `+97517123456`; junk like `1234` must be a row error, not a crash. Pinned in Task 3 and Task 12.
2. **Siblings sharing a guardian across rows** must produce one guardian record linked to both children, not two guardians with the same phone. Pinned in Task 12.
3. **Guardian whose email belongs to one user and phone to another** must be a reported conflict, never a silent merge of two people. Pinned in Task 3 and Task 12.
4. **A revoked staff member or a deactivated school with a still-valid mobile token** must get 403 on school endpoints, not cached access. Pinned in Task 6.
5. **Excel quirks:** header case and spacing (`First Name` vs `first_name`), blank trailing rows, and the same admission number twice in one file must be handled (normalized, skipped, and flagged respectively). Pinned in Task 12.

---

## File Structure

```
backend/
  app/
    Tenancy/            CurrentSchool, BelongsToSchool trait, SchoolScope, MissingSchoolContext,
                        SchoolAccess (role resolution), middleware
    Auth/               LoginCodeService, LoginCode model, LoginCodeMail
    Sms/                SmsSender interface, LogSmsSender, FakeSmsSender (tests)
    Support/Phone.php   phone normalization
    Users/              UserResolver, ContactConflict
    Models/             School, User, Membership, SupportGrant, SupportAccessLog,
                        AcademicYear, SchoolClass, Section, Subject, Student, Guardian, Enrolment
    Enrolment/          EnrolmentService
    Imports/            StudentImportService, StudentRowValidator, StudentImport model, template
    Http/Controllers/Api/V1/   Auth, Me, Children, Sections, StudentSelf
    Livewire/           Auth/, Owner/, School/ (Setup, Staff, Students, Import, Support)
  database/migrations/
  lang/en.json
  tests/Feature/..., tests/Unit/...
mobile/
  lib/
    main.dart, app.dart, router.dart
    core/  api_client.dart, token_store.dart, providers.dart
    auth/  auth_repository.dart, request_code_screen.dart, verify_code_screen.dart, auth_controller.dart
    home/  me_repository.dart, school_switcher.dart, home_screen.dart,
           parent_home.dart, teacher_home.dart, student_home.dart
    l10n/  app_en.arb
  test/...
```

---

### Task 1: Repository and Laravel skeleton

**Files:**
- Create: `.gitignore` (root), `backend/` (via composer), `backend/lang/en.json`
- Modify: `backend/.env.example`, `backend/phpunit.xml`
- Test: `backend/tests/Feature/HealthTest.php`

**Interfaces:**
- Produces: a booting Laravel 13 app with Pest, Livewire, Sanctum installed; `GET /up` returns 200.

- [ ] **Step 1: Init git and create the app**

```bash
cd /Users/sam/Desktop/Sam/dev/SMS && git init
composer create-project laravel/laravel backend
cd backend
composer require livewire/livewire openspout/openspout
php artisan install:api            # installs Sanctum + routes/api.php
composer remove phpunit/phpunit --dev && composer require pestphp/pest pestphp/pest-plugin-laravel pestphp/pest-plugin-livewire --dev -W
./vendor/bin/pest --init
```

Root `.gitignore` must include `.remember/` and `mobile/build/`.

- [ ] **Step 2: Configure databases**

`.env.example` / `.env`: `DB_CONNECTION=pgsql`, `DB_DATABASE=sms`. Create it: `createdb sms`. Keep `phpunit.xml` on `DB_CONNECTION=sqlite`, `DB_DATABASE=:memory:`. Set `APP_NAME="School Management System"`, `APP_TIMEZONE=Asia/Thimphu` in `config/app.php` default.

- [ ] **Step 3: Write the health test**

```php
it('boots', fn () => $this->get('/up')->assertOk());
it('uses Thimphu time', fn () => expect(config('app.timezone'))->toBe('Asia/Thimphu'));
```

- [ ] **Step 4: Run** `./vendor/bin/pest` — Expected: PASS. Run `php artisan migrate` against Postgres — Expected: no errors.

- [ ] **Step 5: Commit** `chore: scaffold Laravel backend` (include `docs/`).

---

### Task 2: Schools and the tenancy core

**Files:**
- Create: `app/Models/School.php`, migration `create_schools_table`, `app/Tenancy/CurrentSchool.php`, `app/Tenancy/BelongsToSchool.php`, `app/Tenancy/SchoolScope.php`, `app/Tenancy/MissingSchoolContext.php`, `database/factories/SchoolFactory.php`
- Test: `tests/Unit/Tenancy/SchoolScopeTest.php`

**Interfaces:**
- Produces:
  - `schools`: `id, name, slug (unique), logo_path nullable, is_active bool default true, timestamps`.
  - `CurrentSchool` (container singleton): `set(School $s): void`, `get(): ?School`, `id(): ?int`, `clear(): void`, `run(School $s, callable $fn): mixed` (sets, runs, restores previous).
  - Trait `BelongsToSchool`: adds `SchoolScope`; on `creating` fills `school_id` from `CurrentSchool` if empty, throws `MissingSchoolContext` if still empty; defines `school(): BelongsTo`.
  - `SchoolScope`: with a current school → `where(table.school_id, id)`; with none → `whereRaw('1 = 0')` (fail closed). Bypass only via `Model::withoutGlobalScope(SchoolScope::class)`.

- [ ] **Step 1: Write the failing tests** using a throwaway test model `TestTenantRecord` (migration created inside the test file with `Schema::create`).

```php
it('only returns rows of the current school');          // 2 rows in A, 1 in B; set B → count 1
it('returns nothing when no school is set');            // fail closed → count 0
it('fills school_id on create from context');
it('throws MissingSchoolContext when creating without context');
it('restores the previous school after run()');
```

- [ ] **Step 2: Run** `./vendor/bin/pest tests/Unit/Tenancy` — Expected: FAIL (classes missing).
- [ ] **Step 3: Implement** the files above. Register `CurrentSchool` as `scoped` singleton in `AppServiceProvider` (so it resets per request/job).
- [ ] **Step 4: Run** — Expected: PASS.
- [ ] **Step 5: Commit** `feat: single-database tenancy with fail-closed school scope`.

---

### Task 3: Users, phone normalization, and contact resolution

**Files:**
- Modify: users migration (default `create_users_table`), `app/Models/User.php`, `database/factories/UserFactory.php`
- Create: `app/Support/Phone.php`, `app/Users/UserResolver.php`, `app/Users/ContactConflict.php`
- Test: `tests/Unit/PhoneTest.php`, `tests/Feature/Users/UserResolverTest.php`

**Interfaces:**
- Produces:
  - `users`: `id, name, email nullable unique, phone nullable unique, is_platform_owner bool default false, last_login_at nullable, timestamps`. Drop `password`, `remember_token` stays (web sessions), drop `email_verified_at`. Drop `password_reset_tokens` table.
  - `Phone::normalize(string|int|float|null $raw): ?string` — strips spaces, dashes, dots, parentheses, a leading `+975`/`975`/`00975`, a trailing `.0`; returns `+975XXXXXXXX` when 8 digits starting `16`, `17` or `77`; otherwise `null`.
  - `Phone::isEmail(string $identifier): bool`.
  - `User::findByIdentifier(string $identifier): ?User` — email (lowercased) or normalized phone.
  - `UserResolver::findOrCreate(string $name, ?string $email, ?string $phone): User` — at least one contact required (`InvalidArgumentException`); email lowercased; matches by email, then phone; fills the missing contact on the found user only if no other user holds it; throws `ContactConflict` (message includes both contacts) when email and phone belong to different users.

- [ ] **Step 1: Write the failing tests**

```php
// PhoneTest
it('normalizes', fn ($in) => expect(Phone::normalize($in))->toBe('+97517123456'))
  ->with(['17123456', '17 12 34 56', '17-123-456', '+97517123456', '975 17123456', '0097517123456', 17123456.0, 17123456]);
it('accepts TashiCell and 16 prefix', fn () => expect(Phone::normalize('77123456'))->toBe('+97577123456')
  ->and(Phone::normalize('16123456'))->toBe('+97516123456'));
it('rejects junk', fn ($in) => expect(Phone::normalize($in))->toBeNull())
  ->with(['1234', '02123456', '171234567', 'abc', '', null]);

// UserResolverTest
it('creates a user with normalized phone and lowercased email');
it('returns the existing user matched by email');
it('returns the existing user matched by phone and adds the new email');
it('throws ContactConflict when email and phone belong to different users');
it('requires at least one contact');
```

- [ ] **Step 2: Run** — Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** `./vendor/bin/pest` — Expected: PASS.
- [ ] **Step 5: Commit** `feat: global users with email/phone contacts`.

---

### Task 4: One-time code login service

**Files:**
- Create: `app/Auth/LoginCode.php` (model), migration `create_login_codes_table`, `app/Auth/LoginCodeService.php`, `app/Auth/LoginCodeMail.php`, `app/Sms/SmsSender.php`, `app/Sms/LogSmsSender.php`, `tests/Support/FakeSmsSender.php`, `config/sms.php`
- Test: `tests/Feature/Auth/LoginCodeServiceTest.php`

**Interfaces:**
- Consumes: `User::findByIdentifier`, `Phone`.
- Produces:
  - `login_codes`: `id, user_id, channel ('email'|'sms'), code_hash, attempts int default 0, expires_at, used_at nullable, timestamps`.
  - `interface SmsSender { public function send(string $e164, string $message): void; }` bound in `AppServiceProvider` by `config('sms.driver')` (`log` → `LogSmsSender`, writes to the `sms` log channel). Real provider is a later choice (PRD §12).
  - `FakeSmsSender` records `sent: array<array{to:string,message:string}>`.
  - `LoginCodeService::request(string $identifier): void` — unknown identifier: do nothing, no error (no enumeration). Known: invalidate unused codes for that user, create a new 6-digit code, send by email (`LoginCodeMail`) if identifier is an email, else by SMS. Throttle: `RateLimiter` key `login-code:{identifier}`, 3 per 15 min; beyond that throw `ThrottleRequestsException`.
  - `LoginCodeService::verify(string $identifier, string $code): ?User` — returns user and marks code used on match; wrong code increments `attempts`; at 5 attempts the code is dead; expired/used codes fail. Sets `last_login_at`.
  - SMS text: `__('auth.sms_code', ['code' => $code])` → en.json `"auth.sms_code": "Your school app login code is :code. It expires in 10 minutes."`

- [ ] **Step 1: Write the failing tests** (`Mail::fake()`, bind `FakeSmsSender`, use `Str::createRandomStringsUsing`-style hook: give `LoginCodeService` a `generateCodeUsing(?callable)` static for tests).

```php
it('emails a code to an email identifier');
it('texts a code to a phone identifier, in any phone format');   // request('17 12 34 56') → sent to +97517123456
it('silently does nothing for an unknown identifier');           // no mail, no sms, no exception
it('verifies the correct code once');                             // second verify with same code → null
it('rejects an expired code');                                    // travel(11)->minutes()
it('kills the code after 5 wrong attempts');                      // 5 wrong, then correct → null
it('invalidates the previous code when a new one is requested');
it('throttles the 4th request within 15 minutes');
it('stores only a hash of the code');
```

- [ ] **Step 2: Run** — Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** — Expected: PASS.
- [ ] **Step 5: Commit** `feat: email and SMS one-time login codes`.

---

### Task 5: Sign-in endpoints for web and mobile

**Files:**
- Create: `app/Http/Controllers/Api/V1/AuthController.php`, `app/Livewire/Auth/Login.php` + view, `routes/api.php` (v1 group), `routes/web.php` entries, `resources/views/layouts/app.blade.php`, `resources/views/layouts/guest.blade.php`
- Test: `tests/Feature/Auth/ApiAuthTest.php`, `tests/Feature/Auth/WebLoginTest.php`

**Interfaces:**
- Consumes: `LoginCodeService`.
- Produces:
  - `POST /api/v1/auth/request-code {identifier}` → `202 {"message": __('auth.code_sent_if_exists')}` always (also for unknown identifiers); 429 when throttled.
  - `POST /api/v1/auth/verify-code {identifier, code, device_name}` → `200 {"token": string, "user": {id,name,email,phone}}`; wrong → `422 {"message": __('auth.invalid_code')}`.
  - `POST /api/v1/auth/logout` (auth:sanctum) → 204, deletes current token.
  - Web: `/login` Livewire component with two steps (identifier → code), on success `Auth::login`, redirect to `/schools` (Task 6). `/logout` POST.

- [ ] **Step 1: Write the failing tests**

```php
it('returns the same 202 body for known and unknown identifiers');
it('issues a sanctum token for a correct code');
it('returns 422 for a wrong code');
it('logs out by revoking the current token');
it('logs a staff user into the web app with a code');   // Livewire::test(Login::class)->set('identifier',..)->call('sendCode')->set('code',..)->call('verify')->assertRedirect('/schools')
```

- [ ] **Step 2: Run** — FAIL. **Step 3: Implement.** **Step 4: Run** — PASS.
- [ ] **Step 5: Commit** `feat: passwordless sign-in for API and web`.

---

### Task 6: Memberships, guardians/students stubs, and school access

**Files:**
- Create: `app/Models/Membership.php`, migration `create_memberships_table`, `app/Tenancy/Role.php` (enum), `app/Tenancy/SchoolAccess.php`, `app/Tenancy/Middleware/SetSchoolFromRoute.php` (API), `app/Tenancy/Middleware/SetSchoolFromSession.php` (web), `app/Livewire/SchoolPicker.php` + view
- Test: `tests/Feature/Tenancy/SchoolAccessTest.php`

**Interfaces:**
- Consumes: `CurrentSchool`, `School`, `User`. Guardian/Student tables come in Task 9; this task's `SchoolAccess` queries them, so create their migrations here with only the columns access needs (`guardians.user_id`, `students.user_id`, `school_id`) and Task 9 extends them via a new migration.
- Produces:
  - `memberships`: `id, school_id, user_id, role (string), timestamps, unique(school_id,user_id,role)`. Uses `BelongsToSchool`.
  - `enum Role: string { SchoolAdmin='school_admin'; Principal='principal'; Accountant='accountant'; Teacher='teacher'; Librarian='librarian'; Parent='parent'; Student='student'; Support='support'; }` with `isStaff(): bool`.
  - `SchoolAccess::rolesFor(User $u, School $s): array<Role>` — membership roles + `Parent` if a guardian row in that school has `user_id` = user + `Student` if a student row does + `Support` if the user is platform owner with an active support grant (Task 8; return none until then). Empty array if `!$s->is_active`. Runs its own queries with `withoutGlobalScope(SchoolScope::class)` filtered by `school_id` and `user_id` — the only sanctioned bypass.
  - `SchoolAccess::schoolsFor(User $u): Collection<School>` — active schools where `rolesFor` is non-empty.
  - API middleware alias `school` on route prefix `/api/v1/schools/{school}`: 403 unless `rolesFor` non-empty; sets `CurrentSchool`; puts roles on `$request->attributes['roles']`. Re-checked every request (no caching).
  - Web middleware alias `school.session`: reads `session('school_id')`; redirects to `/schools` if missing or access gone; `/schools` (SchoolPicker) lists `schoolsFor` and stores the choice; auto-selects when exactly one.
  - Gate helper: `Route::middleware('role:school_admin,principal')` alias `role` checks `$request->attributes['roles']`.

- [ ] **Step 1: Write the failing tests**

```php
it('gives membership roles in the right school only');
it('derives parent role from a guardian record');
it('gives no roles in a deactivated school');
it('returns 403 for a school the user has no access to');
it('returns 403 with a still-valid token after the membership is deleted');   // Review Focus 4
it('returns 403 with a still-valid token after the school is deactivated');   // Review Focus 4
it('sets CurrentSchool for the request');
it('auto-selects the only school on the web picker');
```

- [ ] **Step 2: Run** — FAIL. **Step 3: Implement.** **Step 4: Run** — PASS.
- [ ] **Step 5: Commit** `feat: school memberships, derived roles and access middleware`.

---

### Task 7: Platform owner panel

**Files:**
- Create: `app/Livewire/Owner/SchoolIndex.php`, `app/Livewire/Owner/CreateSchool.php` + views, `app/Http/Middleware/EnsurePlatformOwner.php`, `app/Console/Commands/MakePlatformOwner.php`
- Test: `tests/Feature/Owner/OwnerPanelTest.php`

**Interfaces:**
- Consumes: `UserResolver::findOrCreate`, `Membership`, `CurrentSchool::run`.
- Produces:
  - `php artisan sms:make-owner {name} {--email=} {--phone=}` — creates/flags a platform owner.
  - `/owner/schools` (owner only): table of schools with `name`, `is_active`, and usage counts: students, staff (distinct users with memberships), guardians with a login, active users in last 30 days. No links into school data.
  - `CreateSchool`: fields `name`, `slug`, first admin `name`, `email`, `phone` → creates school and a `school_admin` membership in one transaction.
  - Toggle active on/off from the index.

- [ ] **Step 1: Write the failing tests**

```php
it('forbids non-owners from /owner');
it('creates a school with its first admin');
it('shows usage counts but no student names');      // assertDontSee a seeded student's name
it('deactivates and reactivates a school');
```

- [ ] **Step 2: Run** — FAIL. **Step 3: Implement.** **Step 4: Run** — PASS.
- [ ] **Step 5: Commit** `feat: platform owner panel`.

---

### Task 8: Support access grants and audit log

**Files:**
- Create: `app/Models/SupportGrant.php`, `app/Models/SupportAccessLog.php`, migrations, `app/Livewire/School/SupportAccess.php` + view, `app/Tenancy/Middleware/LogSupportAccess.php`
- Modify: `app/Tenancy/SchoolAccess.php` (Support role), `app/Livewire/Owner/SchoolIndex.php` (link "Open school" only when a grant is active)
- Test: `tests/Feature/Tenancy/SupportAccessTest.php`

**Interfaces:**
- Produces:
  - `support_grants`: `id, school_id, granted_by (user_id), expires_at, revoked_at nullable, timestamps`. Durations offered: 1, 4, 24 hours.
  - `support_access_logs`: `id, school_id, user_id, method, path, created_at`. Written on every request a user makes in a school where their only role is `Support`.
  - School admins see current/past grants and can revoke at `/school/support`.

- [ ] **Step 1: Write the failing tests**

```php
it('denies the owner access to a school without a grant');
it('allows the owner while a grant is active');
it('denies after the grant expires');                 // travel past expires_at
it('denies after the grant is revoked');
it('logs each request made under support access');
it('only lets school admins create grants');
```

- [ ] **Step 2: Run** — FAIL. **Step 3: Implement.** **Step 4: Run** — PASS.
- [ ] **Step 5: Commit** `feat: time-limited, logged support access`.

---

### Task 9: Academic structure, students, guardians, enrolments

**Files:**
- Create: models + migrations + factories for `AcademicYear`, `SchoolClass`, `Section`, `Subject`, `Student`, `Guardian`, `Enrolment`; pivots `class_subject`, `guardian_student`; migration extending Task 6's `guardians`/`students` stubs; `app/Enrolment/EnrolmentService.php`
- Test: `tests/Feature/Enrolment/EnrolmentServiceTest.php`, `tests/Feature/Tenancy/ModelIsolationTest.php`

**Interfaces:**
- Produces (all use `BelongsToSchool`):
  - `academic_years`: `id, school_id, name, starts_on, ends_on, is_current bool`. Setting one current unsets the others in that school.
  - `school_classes`: `id, school_id, name, position int` (ELC, PP, I … XII in display order).
  - `sections`: `id, school_id, school_class_id, name, class_teacher_id nullable (users.id)`, unique `(school_class_id, name)`.
  - `subjects`: `id, school_id, name, code nullable`; `class_subject(school_class_id, subject_id)`.
  - `students`: `id, school_id, admission_no, first_name, last_name, date_of_birth nullable, gender ('male'|'female'|'other') nullable, cid nullable, user_id nullable, status ('active'|'left') default active, timestamps`; unique `(school_id, admission_no)`, unique `(school_id, cid)`.
  - `guardians`: `id, school_id, name, relation nullable, email nullable, phone nullable, user_id nullable, timestamps`; `guardian_student(guardian_id, student_id, is_primary bool)`.
  - `enrolments`: `id, school_id, student_id, academic_year_id, section_id, starts_on, ends_on nullable, timestamps`.
  - `Student::currentEnrolment(): HasOne` (current academic year, `ends_on` null).
  - `EnrolmentService::enrol(Student $s, Section $sec, AcademicYear $y, ?CarbonImmutable $on = null): Enrolment` — throws `DomainException` if the student already has an open enrolment in that year.
  - `EnrolmentService::changeSection(Student $s, Section $to, CarbonImmutable $on): Enrolment` — closes the open enrolment with `ends_on = $on - 1 day`, opens a new one from `$on`.
  - `EnrolmentService::promote(AcademicYear $from, AcademicYear $to, array<int $sectionId => int $targetSectionId> $map, array<int> $exceptStudentIds = []): int` — closes all open `$from` enrolments in mapped sections at `$from->ends_on`, opens `$to` enrolments from `$to->starts_on` in target sections, skips excepted (repeaters/leavers handled by the caller); returns count promoted.

- [ ] **Step 1: Write the failing tests**

```php
it('enrols a student and finds the current enrolment');
it('refuses a second open enrolment in the same year');
it('changes section mid-year and keeps the old record dated');
it('promotes mapped sections and keeps last year intact');
it('skips excepted students on promotion');
it('isolates every school-owned model between schools');  // dataset over each model class: create in A, set B, expect count 0
it('allows the same admission_no in two different schools');
```

- [ ] **Step 2: Run** — FAIL. **Step 3: Implement.** **Step 4: Run** — PASS.
- [ ] **Step 5: Commit** `feat: academic structure, students, guardians and enrolments`.

---

### Task 10: School setup and staff screens

**Files:**
- Create: `app/Livewire/School/Setup/AcademicYears.php`, `Classes.php` (classes + sections + class teacher), `Subjects.php`, `app/Livewire/School/Staff/StaffIndex.php`, `StaffForm.php` + views; `resources/views/layouts/school.blade.php` (nav)
- Test: `tests/Feature/School/SetupScreensTest.php`, `tests/Feature/School/StaffTest.php`

**Interfaces:**
- Consumes: Task 6 middleware (`school.session`, `role:school_admin`), Task 9 models, `UserResolver`.
- Produces: routes under `/school/...`, all `school.session` + `role:school_admin` except read-only staff list (also `principal`).
  - Staff form: name, email, phone, roles (multi-select of staff roles). Saves via `UserResolver::findOrCreate` then syncs memberships for this school. `ContactConflict` shows as a field error, not a 500.
  - Removing a staff member deletes their memberships in this school only.
  - The last `school_admin` cannot remove their own admin role.

- [ ] **Step 1: Write the failing tests**

```php
it('creates an academic year and marks it current');
it('adds a class with sections and a class teacher');
it('assigns subjects to a class');
it('adds a staff member with teacher and librarian roles');
it('reuses the existing login when the staff email already exists');   // teacher at two schools → one user, two memberships
it('shows a contact conflict as a validation error');
it('refuses to remove the last school admin');
it('forbids a teacher from the setup screens');
```

- [ ] **Step 2: Run** — FAIL. **Step 3: Implement.** **Step 4: Run** — PASS.
- [ ] **Step 5: Commit** `feat: school setup and staff management screens`.

---

### Task 11: Student and guardian screens

**Files:**
- Create: `app/Livewire/School/Students/StudentIndex.php` (filter by class/section, search by name/admission no), `StudentForm.php` (student + enrolment + up to 2 guardians + "give student own login" toggle), `ChangeSection.php`, `Promote.php` + views
- Test: `tests/Feature/School/StudentScreensTest.php`

**Interfaces:**
- Consumes: `EnrolmentService`, `UserResolver`, Task 9 models.
- Produces:
  - Saving a guardian with email/phone calls `UserResolver::findOrCreate` and sets `guardians.user_id` — this is what lets the parent sign in (PRD §6.2). Guardian with neither contact is allowed but has no login.
  - Within a school, a guardian whose normalized phone or email matches an existing guardian is reused, not duplicated.
  - Student own login: requires a student email or phone; sets `students.user_id`.
  - Roles: `school_admin` edits; `principal`, `teacher` read.

- [ ] **Step 1: Write the failing tests**

```php
it('creates a student enrolled in a section with a guardian who can sign in');
it('reuses an existing guardian for a sibling');
it('allows a guardian without contacts, without a login');
it('gives a student their own login only with a contact');
it('changes a section from the screen');
it('promotes a year from the screen with repeaters excluded');
it('lets a teacher view but not edit students');
```

- [ ] **Step 2: Run** — FAIL. **Step 3: Implement.** **Step 4: Run** — PASS.
- [ ] **Step 5: Commit** `feat: student and guardian management screens`.

---

### Task 12: Excel import of students and guardians

**Files:**
- Create: `app/Imports/StudentImport.php` (model), migration, `app/Imports/StudentImportService.php`, `app/Imports/StudentRowValidator.php`, `app/Imports/ImportTemplate.php`, `app/Livewire/School/Import/ImportStudents.php` + view
- Test: `tests/Feature/Imports/StudentImportTest.php`, fixtures built in-test with openspout writer

**Interfaces:**
- Consumes: Task 9 models, `EnrolmentService::enrol`, `UserResolver`, `Phone`.
- Produces:
  - Template columns (header row, exact): `admission_no, first_name, last_name, date_of_birth, gender, cid, class, section, guardian1_name, guardian1_relation, guardian1_email, guardian1_phone, guardian2_name, guardian2_relation, guardian2_email, guardian2_phone`. `ImportTemplate::download()` serves it as `.xlsx`. Required: `admission_no, first_name, class, section`, plus at least `guardian1_name`.
  - Header matching is case- and whitespace-insensitive (`First Name` → `first_name`). Rows where every cell is blank are skipped. `date_of_birth` accepts Excel dates and `YYYY-MM-DD`/`DD/MM/YYYY`.
  - `student_imports`: `id, school_id, uploaded_by, status ('validated'|'committed'), rows json, errors json (row number → list of messages), summary json, timestamps`.
  - `StudentImportService::validate(UploadedFile $file): StudentImport` — parses, validates every row, stores result; saves nothing else.
  - `StudentRowValidator::validate(array $row, int $rowNumber, ImportContext $ctx): array<string>` — errors for: missing required fields; unknown class/section in this school; bad phone (`Phone::normalize` null); bad email; duplicate `admission_no` or `cid` within the file or already in this school; `ContactConflict` found by a dry-run lookup. Messages use `__()`.
  - `StudentImportService::commit(StudentImport $import): array{students:int, guardians:int}` — refuses (`DomainException`) if errors exist or already committed; requires a current academic year; in one DB transaction creates students, enrols them, creates or reuses guardians (same normalized phone or email within the school → same guardian) and links logins.
  - Screen: upload → table of errors by row → "Import N students" button only when error-free.

- [ ] **Step 1: Write the failing tests**

```php
it('imports students, enrols them and links guardian logins');
it('normalizes header case and spacing');                       // Review Focus 5
it('skips blank trailing rows');                                 // Review Focus 5
it('flags a duplicate admission_no within the file');            // Review Focus 5
it('flags an admission_no that already exists in the school');
it('normalizes mixed phone formats and numeric cells');          // Review Focus 1
it('reports a bad phone as a row error');                        // Review Focus 1
it('creates one guardian for siblings on different rows');       // Review Focus 2
it('reports a guardian contact conflict instead of merging');    // Review Focus 3
it('reports an unknown class or section');
it('saves nothing until commit and refuses to commit with errors');
it('does not see another school\'s CID as a duplicate');         // isolation
```

- [ ] **Step 2: Run** — FAIL. **Step 3: Implement.** **Step 4: Run** — PASS.
- [ ] **Step 5: Commit** `feat: validated Excel import of students and guardians`.

---

### Task 13: Mobile API: me, children, sections, student self

**Files:**
- Create: `app/Http/Controllers/Api/V1/MeController.php`, `ChildrenController.php`, `SectionsController.php`, `StudentSelfController.php`, `app/Http/Resources/V1/*`
- Test: `tests/Feature/Api/MobileApiTest.php`

**Interfaces:**
- Consumes: `SchoolAccess`, Task 6 `school` middleware, Task 9 models.
- Produces (all `auth:sanctum`):
  - `GET /api/v1/me` → `{"user": {id,name,email,phone}, "schools": [{"id","name","logo_url","roles": ["parent","teacher",...]}]}` — from `SchoolAccess::schoolsFor`; excludes `support`.
  - `GET /api/v1/schools/{school}/children` (role `parent`) → `[{"id","first_name","last_name","admission_no","class","section"}]` — only students linked to this user's guardian rows in this school.
  - `GET /api/v1/schools/{school}/my-sections` (role `teacher`) → `[{"id","class","section","student_count"}]` — sections where `class_teacher_id` = user.
  - `GET /api/v1/schools/{school}/student/me` (role `student`) → the student's own record with class and section.
  - `/api/v1/schools/{school}/*` requires the role; otherwise 403.

- [ ] **Step 1: Write the failing tests**

```php
it('lists a parent\'s schools with roles, across two schools');   // one login, children at two schools
it('lists only this guardian\'s children in this school');
it('does not leak children of another guardian');
it('lists a teacher\'s sections with student counts');
it('returns the student\'s own record');
it('returns 403 for a role the user does not have');
```

- [ ] **Step 2: Run** — FAIL. **Step 3: Implement.** **Step 4: Run** — PASS.
- [ ] **Step 5: Commit** `feat: mobile API for profile, children and sections`.

---

### Task 14: Flutter app skeleton

**Files:**
- Create: `mobile/` (via `flutter create`), `lib/main.dart`, `lib/app.dart`, `lib/router.dart`, `lib/core/api_client.dart`, `lib/core/token_store.dart`, `lib/core/providers.dart`, `lib/l10n/app_en.arb`, `l10n.yaml`
- Test: `mobile/test/core/api_client_test.dart`

**Interfaces:**
- Produces:
  - `ApiClient(Dio dio, TokenStore tokens)`: adds `Authorization: Bearer` when a token exists, `Accept: application/json`; base URL from `--dart-define=API_BASE_URL` (default `http://10.0.2.2:8000/api/v1` for Android emulator). On 401, clears the token and emits on `Stream<void> onUnauthorized`.
  - `TokenStore`: `Future<String?> read()`, `Future<void> write(String)`, `Future<void> clear()` over `flutter_secure_storage`.
  - Riverpod providers: `apiClientProvider`, `tokenStoreProvider`.
  - All visible strings via `AppLocalizations`.

- [ ] **Step 1: Create**

```bash
cd /Users/sam/Desktop/Sam/dev/SMS && flutter create --org bt.abit --project-name sms_app --platforms android,ios mobile
cd mobile && flutter pub add flutter_riverpod dio go_router flutter_secure_storage intl flutter_localizations --sdk=flutter
flutter pub add dev:mocktail
```

(`flutter_localizations` needs the `--sdk=flutter` form; add it separately if the combined command fails.) Set `generate: true` in `pubspec.yaml`.

- [ ] **Step 2: Write the failing tests**

```dart
test('adds bearer token when present', ...);
test('clears token and signals on 401', ...);
```

- [ ] **Step 3: Run** `flutter test` — FAIL. **Step 4: Implement.** **Step 5: Run** `flutter test` and `flutter analyze` — PASS, no issues.
- [ ] **Step 6: Commit** `chore: scaffold Flutter app with API client`.

---

### Task 15: Flutter sign-in flow

**Files:**
- Create: `lib/auth/auth_repository.dart`, `lib/auth/auth_controller.dart`, `lib/auth/request_code_screen.dart`, `lib/auth/verify_code_screen.dart`
- Test: `mobile/test/auth/auth_controller_test.dart`, `mobile/test/auth/request_code_screen_test.dart`

**Interfaces:**
- Consumes: `ApiClient`, `TokenStore`, Task 5 API.
- Produces:
  - `AuthRepository`: `Future<void> requestCode(String identifier)`, `Future<void> verifyCode(String identifier, String code)` (stores token; device name from platform), `Future<void> logout()`.
  - `AuthController` (`AsyncNotifier<AuthState>`), `AuthState` = `signedOut | codeSent(identifier) | signedIn`. Starts `signedIn` if a token exists.
  - Request screen: one field labelled "Email or phone number"; client-side accepts anything with `@` or 8+ digits. After sending, always shows "If this account exists, we sent a code" (mirrors server). Verify screen: 6-digit field, "Resend code" disabled for 60 seconds, shows server 422/429 messages.
  - Router redirects: `signedOut` → `/login`, `signedIn` → `/home`.

- [ ] **Step 1: Write the failing tests**

```dart
test('moves to codeSent after requesting a code', ...);
test('stores the token and moves to signedIn on a correct code', ...);
test('stays on codeSent and exposes the error on 422', ...);
testWidgets('shows the same confirmation for any identifier', ...);
testWidgets('disables resend for 60 seconds', ...);
```

- [ ] **Step 2: Run** — FAIL. **Step 3: Implement.** **Step 4: Run** `flutter test` — PASS.
- [ ] **Step 5: Commit** `feat: passwordless sign-in in the mobile app`.

---

### Task 16: Flutter home: school switcher and role homes

**Files:**
- Create: `lib/home/me_repository.dart`, `lib/home/school_switcher.dart`, `lib/home/home_screen.dart`, `lib/home/parent_home.dart`, `lib/home/teacher_home.dart`, `lib/home/student_home.dart`
- Test: `mobile/test/home/home_screen_test.dart`

**Interfaces:**
- Consumes: Task 13 API.
- Produces:
  - `MeRepository`: `Future<Me> me()`, `Future<List<Child>> children(int schoolId)`, `Future<List<SectionSummary>> mySections(int schoolId)`, `Future<StudentSelf> studentMe(int schoolId)`.
  - `selectedSchoolProvider`: remembers the last chosen school id in secure storage; defaults to the first school.
  - Home shows a school switcher only when the user has more than one school. Within a school, shows one tab per role the user holds there (Parent: list of children with class/section; Teacher: their sections with counts; Student: own class). A user with no schools sees "Your school hasn't linked this account yet. Please contact the school office." plus Sign out.
  - These screens are placeholders that later stages fill (attendance, fees, …).

- [ ] **Step 1: Write the failing tests**

```dart
testWidgets('hides the switcher for a single school', ...);
testWidgets('shows children for a parent', ...);
testWidgets('shows parent and teacher tabs for a teacher-parent', ...);
testWidgets('shows the contact-office message with no schools', ...);
```

- [ ] **Step 2: Run** — FAIL. **Step 3: Implement.** **Step 4: Run** `flutter test` and `flutter analyze` — PASS.
- [ ] **Step 5: Commit** `feat: mobile home with school switcher and role views`.

---

### Task 17: Pilot seed data and end-to-end check

**Files:**
- Create: `backend/database/seeders/PilotDemoSeeder.php`, `README.md` (root: how to run backend and mobile)
- Test: `tests/Feature/PilotDemoSeederTest.php`

**Interfaces:**
- Produces: `php artisan db:seed --class=PilotDemoSeeder` creates one owner, one school "Demo Pilot School" with classes ELC, PP, I–VII (one section `A` each), a current academic year, 1 admin, 3 teachers as class teachers, 20 students with guardians (two sibling pairs sharing a guardian), and one student login.

- [ ] **Step 1: Write the failing test** — `it('seeds a usable pilot school')`: counts above; a guardian user can obtain `GET /api/v1/me` with that school and role `parent`.
- [ ] **Step 2: Run** — FAIL. **Step 3: Implement.** **Step 4: Run** full suite `./vendor/bin/pest` and `cd ../mobile && flutter test` — all PASS.
- [ ] **Step 5: Manual check:** `php artisan serve`, sign in on web as admin (code appears in `storage/logs/laravel.log` via mail log driver), import the template with 3 rows, then run the Flutter app on an emulator and sign in as one imported guardian by phone (code in `storage/logs/sms.log`). The child appears on the home screen.
- [ ] **Step 6: Commit** `chore: pilot demo seed and run instructions`.
