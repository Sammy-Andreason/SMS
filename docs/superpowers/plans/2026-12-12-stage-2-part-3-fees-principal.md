# Stage 2 Part 3: Fees in the App, Payment Proof and the Principal Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking. Don't tick them; the controller does.

**Goal:** The server side of part 3 of Stage 2: the parent fees API (owed, overdue, paid, dues, payments, receipts by signed link), payment proof claims from the app, the accounts verification queue on the web that confirms a claim through `RecordPayment` exactly as a web payment, fee reminders by inbox, push and email for the pilot, and the principal's app API (today, roll-call reminders, approvals, staff leave decisions).

**Architecture:** Fees gains a claims table, two Actions around the existing `RecordPayment` (confirm, reject), a read query for one child's fees, its first API route file and one web screen. Platform gains a signed file link the app can open without a session. A new core module, `Overview`, holds the principal's API: it reads Attendance directly (a core module) and reaches Part 2's staff attendance and leave only through contracts Part 2 creates. Every task that needs Part 2 comes last (G2, G3), so everything else is built before Part 2 lands.

**Tech Stack:** Laravel 13, Livewire 4 with the in-house UI kit, Postgres 17 with RLS, Sanctum, Pest, PHPStan max, Scramble (from Part 1). No new package.

**Spec:** `docs/superpowers/specs/2026-12-12-stage-2-app-attendance-staff-design.md` (binding; this plan is its Part 3: "Fees in the app and payment proof (part 3)" and "Principal (part 3)"). Also binding where they speak: `docs/ARCHITECTURE.md` §7 (API) and §8.1 (files), `docs/PRD.md` §7.2. Where both are silent the prototype decides: `prototype/mobile_app/lib/features/parent/fees_screens.dart`, `core/store.dart` (`sendPaymentProof`, `officeConfirmClaim`, `officeRejectClaim`) and `features/principal/` (`today_tab.dart`, `principal_data.dart`, `approvals_tab.dart`). The Part 1 plan `docs/superpowers/plans/2026-12-12-stage-2-part-1-app-attendance.md` defines every shared name this plan uses (its section "Interfaces for parts 2 and 3"). "ARCH §x" means ARCHITECTURE.md.

**Starts after:** Part 1 complete (its Task C2 committed). Part 2 (`docs/superpowers/plans/2026-12-12-stage-2-part-2-staff.md`) may still be in progress; only G2 and G3 wait for it.

## Global Constraints

- **Words.** No em dashes in any text, translation, view, doc, test name or commit message. Say "facilitator", never the banned word (a guard rail fails on it; where a test must spell it, build it as `'teach'.'er'`). No real school name in tests or fixtures (made-up schools such as "Hillview", "Riverside").
- **Tests first.** Pest, written and seen failing before the code. PHPStan at max with no baseline (an ignore needs a comment saying why). `vendor/bin/pint --test` clean.
- **Tenancy.** Every new table not in `GlobalTables::ALL` is created with `$table->tenant()`; foreign keys to tenant tables with `$table->tenantForeign()` (ON DELETE RESTRICT); enum columns with `$table->enum_check()`. Every tenant model uses `BelongsToSchool`, carries `#[Classified(...)]` and has a factory; Master and Config models use `Auditable`. The guard rails in `tests/GuardRails` pass untouched; never loosen one (adding a row to a pinned list for a new permission, pair or setting is not loosening).
- **Module boundaries.** `Platform\` imports nothing from `Modules\`. Fees is a feature (switchable) module: its API routes carry `module:fees` after `school`. `Overview` reads core modules (`School`, `People`, `Attendance`) directly and Part 2's module only through its `Contracts\`. Raw queries live in `Platform` or a `Queries` directory. Every queued class extends `SchoolJob` or `PlatformJob`.
- **API conventions (Part 1, ARCH §7).** School routes are `/api/v1/schools/{school}/...` under `auth:sanctum` and `school`, each with `->can('<permission>')`; creates take a client `id` (`CreatesWithClientId`); state-changing non-create POSTs carry the `idempotent` middleware; lists use `CursorPage::respond(..., newestFirst: true)` where newest first; errors are `Problem` with a code in `ProblemCodes::ALL` and its `detail` in `lang/en.json`; Scramble annotations as Part 1 A5 says; every API task runs `php artisan api:openapi` and commits `docs/api/openapi-v1.json`.
- **Money in the API** is a string of ngultrum with two decimals, `Money::formatPlain()` (`"14000.00"`), never a float or a chhetrum integer; amounts sent are read with `Money::parse` (P6).
- **Push privacy.** A push carries only `type`, `school_id` and `record_id` (Part 1 A7 does it); no inbox title or email subject names an amount or a child where the spec forbids it on a locked screen: email subjects are fixed lines naming no child (Part 1 S14).
- **A confirmed claim posts exactly as a web payment.** Confirming calls `RecordPayment::handle()` and nothing else that posts; no copy of its rules (receipt numbering, journal, duplicate check, allocation, advance, posting date) is written anywhere in this plan.
- **Dev database.** Additive only: `cd backend && php artisan migrate --database=pgsql_owner`. Never `migrate:fresh`, `db:wipe` or a rollback against `sms`; never touch `sms_demo` or the :8001 server. Never run `boost:install` or `boost:update`.
- **Worktree and test database.** Built in its own git worktree beside Part 2. Every shell that runs tests exports `TEST_DB_NAME=sms_test_fees` (Part 1 A1; created once with `TEST_DB_NAME=sms_test_fees bin/setup-db.sh`). Part 1's note gives `sms_test_b` to Part 2's builder.
- **Migrations** of this plan are dated `2027_01_20_0000NN` (P1), after Part 1's `2027_01_10_*` and clear of Part 2's range.
- **Gates.** Every task ends with `cd backend && composer test -- --parallel && composer analyse && vendor/bin/pint --test`, plus `npm run build` when views or CSS changed. The serial run, the seed sweeps and mutation testing run at each phase end.
- **Commits.** On the worktree's branch, merged to local `main` at the end (see "Shared files with Part 2"), never pushed. Stage files by explicit path, never `git add -A`, never `docs/PRD.md`. Each message ends with exactly this one trailer line and no `Co-Authored-By` line:
  `Claude-Session: https://claude.ai/code/session_01TXFTEZ2UgiHcmCYE5TCKUF`
- **Builds without questions.** A builder decides, records the ruling in the Ledger (next free P number, with its cost if wrong) and reports it at the end.

## Review Focus

1. **A payment that covers two siblings, where the parent asking is linked to only one of them.** Expected: the payments list shows the line with `covers_other_children: true`; the receipt link is refused with `fees.receipt_shared` (the PDF names the other child and their amount); the parent of both gets the link. Pinned in F3 (`ChildFeesApiTest`).
2. **A journal number typed as `7729 0415` while `77290415` is already on a web payment into another bank account, or on another family's waiting claim.** Expected: refused 409 `fees.duplicate_journal_number` with only `first_used_on`, never a name, amount or receipt; the same number after that payment is voided, or after that claim is rejected, is taken. Pinned in F4 (`PaymentClaimTest`).
3. **A claim whose paid date falls in a month the accountant closed after the parent sent it.** Expected: the first Confirm is refused as the web form is (`fees.payment.period_closed` on the date), "Post on today's date instead" is then offered, and the payment posts on today with the paid date kept, exactly as the web form's second save does. Pinned in F5 (`ConfirmPaymentClaimTest`) and F6 (`ClaimsScreenTest`).
4. **Two clerks press Confirm on the same claim at once, or one double-clicks.** Expected: one payment, one receipt number, one journal; the other clerk is told `fees.claim.not_waiting`. Pinned in F5 (`ConfirmPaymentClaimTest`, the race row).
5. **A guardian with no email and no app login when a fee reminder or a claim decision is sent.** Expected: an inbox row only (seen when they sign in later), no error, the reminder recorded `notified` and its step taken. Pinned in F5 and F7.

---

## Plan notes: where the design met the code

| # | Conflict | Resolution | Cost if wrong |
|---|----------|-----------|---------------|
| N1 | `FileStore::temporaryUrl()` signs the web route `platform.files.download`, behind a session and the staff permission `platform.files.download`; a parent with a bearer token cannot open it. `RouteWalker::schoolRoutes()` requires `can:` on any route with a `school` parameter, and a signed link has no user. | F2: a Platform route `GET /api/v1/files/{tenant}/{file}` with `signed` and a new `school.signed` middleware; the parameter is `tenant` because the route has no user and no permission: the signature is the authority, minted only by an endpoint that checked its own permission (ARCH §8.1) (P10). | Low. |
| N2 | `Notifier::notify()` (Part 1 A7) refuses a type whose channels name `sms`, and `fees.overdue_reminder` is SMS only. `SendFeeReminders` returns early when `smsReady()` is false, which is the pilot's state. | A second type `fees.overdue_reminder_app` (inbox, push, email) and a setting `fees.reminders.channel` (`app`, the default, or `sms`); the SMS path is unchanged for `sms` (P24). | Low. |
| N3 | `fee_reminders` CHECKs tie `sent` to a `delivery_id` and `skipped_no_phone` to a null guardian; `notify()` returns no delivery. `ReminderRecipient` picks only a guardian with a phone. | F7 migration: outcomes `notified` (no delivery, a guardian) and `skipped_no_parent` (no guardian); `ReminderRecipient::forStudents($ids, needsPhone: false)` (P25). | Low. |
| N4 | `RecordPayment` checks `fees.payment.record` itself; the spec's `fees.claim.verify` alone would be refused inside it. | Confirm needs both (the accountant holds both); reject needs `fees.claim.verify` only (P19). | Low: a custom role given only verify can reject, not confirm; the screen hides Confirm for it. |
| N5 | `DuplicateBankReference::details()` names the first payment's students, amount and recorder. On the parent side that would tell one family about another. | The parent's refusal carries only the date first used (P14). The clerk's queue still shows the full finding (`DuplicateReference::lookup`). | None. |
| N6 | `Audiences::familyOf()` (Part 1) includes the student with a login; fee notices are for parents. | Claim decisions filter `familyOf()` to `kind === 'guardian'` (P22). | None. |
| N7 | A route declaring `can:leave.request.decide` fails `RouteAuthorisationTest` ("declares only registered permissions") until Part 2 registers that permission. | The leave approval routes are G3, built only after Part 2 is merged (section "Needs from Part 2"). | None. |
| N8 | The remind notice would naturally be an Attendance type, which makes Attendance's `module.php` a file both parts edit. | It is Overview's own type `overview.roll_call_reminder`; this plan edits no Attendance file (P34). | None. |
| N9 | Root CLAUDE.md rule 3 gives a per-task review to work that posts money or changes amounts or allocations. | F5 (confirm: posts through `RecordPayment`) gets one, with F4's journal-number rule in its scope, since a journal accepted twice is a spec anti-goal (P32). | Time only. |

---

## File Structure

```
backend/
  routes/api.php                                                     signed app file route (F2)
  bootstrap/app.php                                                  alias school.signed (F2)
  app/Platform/
    Files/FileStore.php (appUrl), Files/Http/AppDownloadFile.php                                (F2)
    Tenancy/Http/SetSignedSchool.php                                                             (F2)
    Http/ProblemCodes.php                                                                        (F1)
  app/Modules/Fees/
    module.php (permissions, grants, settings, notification types, nav, homeCards)   (F1, F6)
    ClaimStatus.php, Models/FeePaymentClaim.php + factory, migration 2027_01_20_000001          (F4)
    Queries/{ChildFees.php, ClaimJournal.php, ClaimQueue.php}                                     (F3, F4, F6)
    Actions/{SendPaymentClaim.php, ConfirmPaymentClaim.php, RejectPaymentClaim.php, SaveClaimAccounts.php}   (F4, F5, F6)
    Support/{ClaimAccounts.php, ClaimsHomeCard.php}                                                (F5, F6)
    Http/Api/V1/{ChildGuard.php, ChildFeesController.php, ClaimsController.php} + Resources/*      (F3, F4)
    Routes/api_v1.php (new), Routes/web.php (fees.claims)                                         (F1, F6)
    Livewire/Claims/Index.php + view                                                               (F6)
    Actions/SendFeeReminders.php, Support/ReminderRecipient.php, ReminderOutcome.php,
    Queries/StudentsInArrears.php, Livewire/{Reminders,RemindersLog}.php + views,
    migration 2027_01_20_000002                                                                    (F7)
  app/Modules/Overview/                                                                            (F1 skeleton, G1 to G3)
    module.php, OverviewServiceProvider.php, OverviewPermission.php, Routes/api_v1.php
    Models/RollCallReminder.php + factory, migration 2027_01_20_000003
    Queries/TodayBoard.php, Actions/RemindRollCall.php
    Http/Api/V1/{TodayController, ApprovalsController, LeaveRequestsController}.php + Resources/*
  tests/Support/Money/Operations.php ("confirm a payment claim")                                   (F5)
  lang/en.json
docs/api/openapi-v1.json (regenerated)
docs/ARCHITECTURE.md (§7, §8.1, §8.3), docs/HANDOFF.md, docs/ROADMAP.md                          (G4)
```

## Data model

| Table (task) | Class | Columns (beyond `tenant()`) | Constraints |
|---|---|---|---|
| `fee_payment_claims` (F4) | Master, `Auditable` (`fees.claim.sent`, `.confirmed`, `.rejected`); `freezeRows()` once `status <> 'waiting'` | `id` = client uuid; `student_id` → students; `sent_by_guardian_id` → guardians; `amount` money positive; `method` enum (`mbob`, `mpay`; the `PaymentMethod` values, CHECK `method in ('mbob','mpay')`); `journal_number` text (as typed, trimmed, max 40); `journal_key` text (`BankRefKey::normalise`); `paid_on` date; `screenshot_file_id` → files; `note` text null (max 500); `status` enum `ClaimStatus` (`waiting`, `confirmed`, `rejected`); `sent_at` timestamptz; `decided_by_user_id` → users null; `decided_at` null; `fee_payment_id` → fee_payments null; `reject_reason` text null | partial unique `fee_payment_claims_waiting_journal_once` (school_id, journal_key) where status = 'waiting'; unique (school_id, fee_payment_id); CHECK `(status = 'confirmed') = (fee_payment_id is not null)`; CHECK `(status = 'rejected') = (reject_reason is not null)`; CHECK `(status = 'waiting') = (decided_at is null) and (decided_at is null) = (decided_by_user_id is null)`; index (school_id, status, sent_at); index (school_id, student_id, id desc) |
| `fee_reminders` (F7, changed) | as before | outcome gains `notified`, `skipped_no_parent` | `guardian_as_outcome` becomes `(guardian_id is null) = (outcome in ('skipped_no_phone', 'skipped_no_parent'))`; `delivery_as_outcome` unchanged (`notified` has none) |
| `roll_call_reminders` (G1) | Fact, `insertOnly()` | `reminder_date` date; `section_id` → sections; `taker_staff_id` → staff; `reminded_by_user_id` → users; `reminded_at` timestamptz | unique (school_id, reminder_date, section_id) |

## API surface (v1)

All school routes: `auth:sanctum`, `school`, `->can(...)`; Fees routes also `module:fees`. "Idem" = `idempotent`. "Client id" = `CreatesWithClientId`.

| Method and path | Permission | Task |
|---|---|---|
| `GET /api/v1/files/{tenant}/{file}` (signed link, no token) | the signature (P10) | F2 |
| `GET schools/{school}/children/{student}/fees` | `fees.child.view` | F3 |
| `GET schools/{school}/children/{student}/fees/payments` | `fees.child.view` | F3 |
| `GET schools/{school}/children/{student}/fees/payments/{payment}/receipt` | `fees.child.view` | F3 |
| `GET schools/{school}/children/{student}/fees/claims` | `fees.child.view` | F4 |
| `POST schools/{school}/children/{student}/fees/claims` (client id, multipart) | `fees.claim.create` | F4 |
| `GET schools/{school}/overview/today` | `overview.today.view` | G1 (G2 fills `staff`) |
| `POST schools/{school}/overview/roll-call/remind` (idem) | `overview.roll_call.remind` | G1 |
| `GET schools/{school}/overview/approvals` | `approvals.view` | G1 (G3 adds leave) |
| `GET schools/{school}/overview/leave-requests?status=waiting\|decided`, `GET .../leave-requests/{request}`, `POST .../{request}/approve`, `POST .../{request}/reject` (idem) | `leave.request.decide` (Part 2's) | G3 |

Web: `fees.claims` (`/s/{school}/fees/claims`, `can:fees.claim.verify`, `module:fees`): the verification queue (F6).

---

## Phase F: fees in the app and payment proof (Tasks F1 to F7)

### Task F1: part 3's registrations up front

**Per-task review:** no. **Side by side:** no (it makes later pairs possible).

**Files:**
- Create: `app/Modules/Fees/Routes/api_v1.php` (empty group: `Route::middleware(['auth:sanctum', 'school', 'module:fees'])->prefix('schools/{school}')`), `app/Modules/Overview/{module.php, OverviewServiceProvider.php, OverviewPermission.php, Routes/api_v1.php}`.
- Modify: `app/Modules/Fees/module.php`, `app/Modules/Fees/FeesPermission.php`, `app/Platform/Http/ProblemCodes.php`, `lang/en.json`, `tests/Platform/Authorization/PermissionRegistryTest.php` (pinned map), the module list test if it pins module keys.
- Test: `tests/Modules/Fees/FeesAppRegistrationTest.php`, `tests/Modules/Overview/OverviewModuleTest.php`.

**Interfaces:**
- Produces:
  - Permissions and default grants (final names, P5):

| Permission | Constant | Granted to |
|---|---|---|
| `fees.child.view` (a parent's own children's fees) | `FeesPermission::CHILD_VIEW` | parent |
| `fees.claim.create` | `FeesPermission::CLAIM_CREATE` | parent |
| `fees.claim.verify` (the queue; reject) | `FeesPermission::CLAIM_VERIFY` | accountant |
| `overview.today.view` | `OverviewPermission::TODAY_VIEW` | principal |
| `overview.roll_call.remind` | `OverviewPermission::ROLL_CALL_REMIND` | principal |

  - No new money control pair: the parent's permission is no staff "maker" on the Roles screen; `fees.claim.own` in F5 keeps a person from deciding their own claim (P19). `MoneyControlsTest`'s pinned count stays 14.
  - Fees settings: `fees.claims.mbob_account` and `fees.claims.mpay_account` (`string`, `nullable`, default null, rules `['nullable', 'uuid']`, permission `fees.setup.manage`, the accountant's, who also holds the queue screen where they are set, P21); `fees.reminders.channel` (`string`, default `app`, rules `in:app,sms`, permission `$reminders`).
  - Notification types (channels in order): Fees `fees.claim_confirmed` (inbox, push, email), `fees.claim_rejected` (inbox, push, email), `fees.overdue_reminder_app` (inbox, push, email); `fees.overdue_reminder` stays `sms`. Overview `overview.roll_call_reminder` (inbox, push).
  - Overview manifest: `key 'overview'`, `tier 'core'`, `dependsOn ['school', 'people', 'attendance']` (G2 adds Part 2's module key), permissions above with labels, no nav.
  - Problem codes (constants in `ProblemCodes` and `ALL`, detail in `lang/en.json`): `fees.duplicate_journal_number` (409; extra `first_used_on`), `fees.receipt_shared` (409), `fees.receipt_voided` (409), `fees.receipt_not_ready` (503), `overview.not_a_school_day` (409), `overview.nothing_to_remind` (409).
  - `lang/en.json`: every permission label, problem detail and setting label; the notices (from `core/store.dart`): `fees.notice.claim_confirmed.title` "Payment confirmed", `.body` "{amount} for {name} is confirmed. Receipt {receipt}.", `.subject` "Payment confirmed"; `fees.notice.claim_rejected.title` "Payment proof not matched", `.body` "Accounts could not match {amount} (journal {journal}) for {name}: {reason} Check the journal number and send it again, or call accounts.", `.subject` "Payment proof not matched"; `fees.notice.overdue.title` "Fees overdue for {first_name}", `.body` "Fees of {amount} for {first_name} are overdue since {date}. Pay in mBoB or MPay, then send the proof in the app.", `.subject` "Fees overdue"; `overview.notice.roll_call.title` "Roll call not taken yet", `.body` "{sections} has no roll call for {date}. Please take it now. Reminder from {name}."

- [ ] **Step 1: Write the failing tests.**

```php
it('declares part 3\'s permissions with their default grants');            // the table, via PermissionRegistry::allows
it('registers the four new notification types with their channels and keeps fees.overdue_reminder on sms');
it('declares the claim account settings and the reminder channel with app as the default');
it('registers the overview module as core, depending on attendance');
it('labels every new permission, problem code, setting and notice in lang/en.json');
```

- [ ] **Step 2: Run** `cd backend && composer test -- tests/Modules/Fees/FeesAppRegistrationTest.php tests/Modules/Overview/OverviewModuleTest.php`. Expected: FAIL.
- [ ] **Step 3: Implement.** Empty route files; the provider binds nothing yet. `php artisan migrate --database=pgsql_owner` (the roles sync grants the new permissions in every school). A pinned list that names every permission or setting gains the new rows.
- [ ] **Step 4: Light gates**, then commit `feat(app): register part 3's permissions, settings, notification types and problem codes`.

---

### Task F2: a signed file link the app can open

**Per-task review:** no. **Side by side:** with F7 (shares only `lang/en.json`).

**Files:**
- Create: `app/Platform/Tenancy/Http/SetSignedSchool.php`, `app/Platform/Files/Http/AppDownloadFile.php`.
- Modify: `app/Platform/Files/FileStore.php` (`appUrl`), `routes/api.php`, `bootstrap/app.php` (alias `school.signed`, and in the middleware priority before `SubstituteBindings`, as `school.public` is), `docs/api/openapi-v1.json` only if Scramble lists the route (exclude it from the description: it is a file, not an API call).
- Test: `tests/Platform/Files/AppFileLinkTest.php`.

**Interfaces:**
- Produces:
  - `FileStore::appUrl(StoredFile $file, int $minutes = 5): string`: the current school's file only (else `LogicException`), `URL::temporarySignedRoute('platform.files.app', now()->addMinutes($minutes), ['tenant' => $schoolId, 'file' => $fileId])`. Only an endpoint that checked its own permission mints one.
  - Route `GET /api/v1/files/{tenant}/{file}`, name `platform.files.app`, middleware `['signed', 'school.signed']` (in that order: an unsigned request never reaches tenancy). No `auth:sanctum`, no `school`, no `can:` (P10).
  - `SetSignedSchool` (`school.signed`): reads the `tenant` route parameter (a uuid of an active school, else 404 `resource.not_found` problem), sets `CurrentSchool` outside any transaction with no `AccessContext`, forgets the parameter, clears both when the request terminates (as `SetSchoolTenant` does).
  - `AppDownloadFile::__invoke(StoredFile $file): StreamedResponse`: the file bound within the current school (another school's id is 404); `inline` for the `DownloadFile::SHOWN` types, attachment otherwise; headers `X-Content-Type-Options: nosniff`, `Cache-Control: private, no-store`.

- [ ] **Step 1: Write the failing tests.**

```php
it('opens a stored PDF from its signed link with no token and no session, inline');
it('refuses the link once expired and when any part of it is changed');      // 403
it('answers 404 for a file of another school and for an unknown or inactive school');
it('leaves no school current after the request');
it('refuses to mint a link for another school\'s file');
it('keeps the route out of the published API description');
```

- [ ] **Step 2: Run** `cd backend && composer test -- tests/Platform/Files/AppFileLinkTest.php`. Expected: FAIL.
- [ ] **Step 3: Implement.** First read `tests/GuardRails/RouteIsolationTest.php`, `CompiledPublicRoutesTest.php` and ARCH §2.4 (the legitimate cross-school paths). The parameter is named `tenant` on purpose so that `RouteWalker::schoolRoutes()` (routes with a `school` parameter) does not demand a `can:` the route cannot have; this is stated to the owner in P10, not hidden. If any guard rail still objects, do not loosen it: fall back to a Fees route `GET schools/{school}/children/{student}/fees/payments/{payment}/receipt/file` with `auth:sanctum`, `school`, `module:fees`, `can:fees.child.view` and `signed`, streaming the PDF (as the web pairs `can:` with `signed`), drop `school.signed`, and record the ruling.
- [ ] **Step 4: Light gates**, then commit `feat(files): a short-lived signed file link the app opens without a session`.

---

### Task F3: the parent fees API: figures, dues, payments, receipts

**Per-task review:** no (reads only). **Side by side:** with F7 (shares only `lang/en.json` and the OpenAPI file).

**Files:**
- Create: `app/Modules/Fees/Queries/ChildFees.php`, `app/Modules/Fees/Http/Api/V1/{ChildGuard.php, ChildFeesController.php}`, `Http/Api/V1/Resources/{ChildFeesResource.php, DueResource.php, ChildPaymentResource.php}`.
- Modify: `app/Modules/Fees/Routes/api_v1.php`, `docs/api/openapi-v1.json`, `lang/en.json`.
- Test: `tests/Modules/Fees/ChildFeesTest.php` (the query), `tests/Modules/Fees/ChildFeesApiTest.php`.

**Interfaces:**
- Consumes: `AccessContext::guardianIds`, `GuardianStudent::query()->current()`, `Outstanding` (`openCharges`, `totals`, `chargeFigures`, `usableAdvance`), the `fees.grace_days` setting, `RenderReceipt::store()`, `FileStore::appUrl()` (F2), `CursorPage`.
- Produces:
  - `ChildGuard::check(Student $student): void`: 404 `resource.not_found` unless the student has a current link to one of the caller's `guardianIds` (never 403: a parent learns nothing about other children). Used by every child route in F3 and F4.
  - `ChildFees` (current school; P7):
    - `dues(Student $student, CarbonImmutable $today): list<array{charge_id: string, description: string, head: string, amount: Money, paid: Money, owed: Money, due_on: CarbonImmutable, status: 'paid'|'due'|'part_paid'|'overdue'}>`: the current academic year's charges, plus any earlier charge with something owed, by due day then head position; `amount` is the charge less its cancellations in force (a charge cancelled in full is left out); `paid` the allocations in force; `owed` as `Outstanding` says; `overdue` when owed and `due_on` plus `fees.grace_days` is before `$today` (D4).
    - `summary(Student $student, CarbonImmutable $today): array{owed: Money, overdue: Money, paid: Money, advance: Money}`: sums over `dues()`; `advance` = `Outstanding::usableAdvance([$id])`.
    - `paymentLines(Student $student): Builder<FeePaymentLine>`: the child's lines of payments that are not opening credits, voided ones included, with the payment loaded (P8).
    - `receiptBlocker(FeePayment $payment, list<string> $myChildIds): ?string`: `ProblemCodes::FEES_RECEIPT_VOIDED` when voided, `FEES_RECEIPT_SHARED` when any student on the payment is not in `$myChildIds`, else null (P9).
  - `GET .../children/{student}/fees` → `{"summary": {"owed","overdue","paid","advance"}, "dues": [{"charge_id","description","head","amount","paid","owed","due_on","status"}]}`.
  - `GET .../children/{student}/fees/payments` → cursor envelope, newest first, of `{"payment_id","receipt_no","received_on","method","journal_number","amount","payment_amount","covers_other_children": bool,"voided": bool,"receipt_available": bool}` (`journal_number` null for cash; `amount` the child's line).
  - `GET .../children/{student}/fees/payments/{payment}/receipt` → `{"url","expires_at"}` (`appUrl` of the stored receipt, 5 minutes); 404 when the payment has no line for the child or is an opening credit; 409 `fees.receipt_voided` or `fees.receipt_shared`; no stored file yet: `RenderReceipt::store()` now, and on its failure 503 `fees.receipt_not_ready`.

- [ ] **Step 1: Write the failing tests.**

```php
// ChildFeesTest
it('lists this year\'s dues and an earlier year\'s unpaid charge, oldest due first, with paid, owed and status');
it('counts a charge overdue only after its due day and the grace days');
it('leaves out a charge cancelled in full and shows a part-cancelled one at what is left');
it('agrees with the web fee status row for the child over the same year');   // FeeStatus::table at section level
it('reports usable advance after a payment larger than what was owed');
// ChildFeesApiTest
it('answers the figures and dues for a parent\'s own child');
it('answers 404 for a child of another family, a child whose link ended, and another school\'s child');
it('lists payments newest first, voided ones marked, opening credits left out');
it('gives a signed receipt link that opens the PDF without a token');
it('refuses the receipt of a voided payment with fees.receipt_voided');
it('refuses a receipt naming a child the parent is not linked to, and gives it to the parent of both');   // Review Focus 1
it('renders and stores a receipt that was not stored yet, then links it');
it('refuses the routes while fees are switched off and to a facilitator');
```

- [ ] **Step 2: Run** `cd backend && composer test -- tests/Modules/Fees/ChildFeesTest.php tests/Modules/Fees/ChildFeesApiTest.php`. Expected: FAIL.
- [ ] **Step 3: Implement**, regenerate the OpenAPI file.
- [ ] **Step 4: Light gates**, then commit `feat(fees): a parent sees each child's fees, payments and receipts in the app`.

---

### Task F4: payment proof from the app

**Per-task review:** in F5's (its journal-number rule is in F5's review scope, N9). **Side by side:** with F7 (shares only `lang/en.json` and the OpenAPI file).

**Files:**
- Create: `app/Modules/Fees/ClaimStatus.php`, migration `2027_01_20_000001_create_fee_payment_claims_table.php`, `Models/FeePaymentClaim.php` + `Database/Factories/FeePaymentClaimFactory.php`, `Queries/ClaimJournal.php`, `Actions/SendPaymentClaim.php`, `Http/Api/V1/ClaimsController.php`, `Http/Api/V1/Resources/ClaimResource.php`.
- Modify: `app/Modules/Fees/Routes/api_v1.php`, `FeesServiceProvider.php` (morph alias `fees.claim` for audit), `docs/api/openapi-v1.json`, `lang/en.json`.
- Test: `tests/Modules/Fees/PaymentClaimTest.php`, `tests/Modules/Fees/PaymentClaimApiTest.php`.

**Interfaces:**
- Consumes: `ChildGuard` (F3), `BankRefKey::normalise`, `BooksSetup::switchOverDate()`, `SchoolClock::today()`, `FileStore::putImage()`, `CreatesWithClientId`, `AccessContext::guardianIds`.
- Produces:
  - `ClaimStatus` enum: `Waiting = 'waiting'`, `Confirmed = 'confirmed'`, `Rejected = 'rejected'`, with `label()`.
  - `FeePaymentClaim` (the Data model row) with relations `student`, `sentBy` (Guardian), `screenshot` (StoredFile), `payment` (FeePayment, nullable).
  - `ClaimJournal::firstUse(string $key): ?CarbonImmutable` (P13, P14): the earliest of the `received_on` of a payment that stands (`voided_at` null) with `bank_ref_key = $key` and method `mbob`, `mpay` or `bank_transfer`, in any account; and the school-local date of `sent_at` of a `waiting` claim with `journal_key = $key`. Null when neither. A rejected claim and a voided payment never count; a confirmed claim counts through its payment.
  - `SendPaymentClaim::fill(FeePaymentClaim $claim, Student $student, array $input, ?UploadedFile $screenshot): void` (`fees.claim.create`; the closure `CreatesWithClientId` runs before its save), in this order:
    1. `method` in `mbob`, `mpay` (`method|fees.claim.method_invalid`); `amount` by `Money::parse`, positive (`amount|fees.claim.amount_invalid`); more than owed is allowed (the rest becomes advance at confirm).
    2. `journal_number`: spaces and dashes removed, 5 to 12 digits (`journal_number|fees.claim.journal_invalid`, the prototype's rule, P11); `journal_key` = `BankRefKey::normalise`.
    3. `paid_on`: a date, not after today (`paid_on|fees.claim.paid_on_future`), not more than 120 days before today (`paid_on|fees.claim.paid_on_too_old`), not before the switch-over date (`paid_on|fees.claim.paid_before_books`) (P12).
    4. `ClaimJournal::firstUse($key)` not null: `Problem(409, FEES_DUPLICATE_JOURNAL_NUMBER, extra: ['first_used_on' => Y-m-d])`, detail "This journal number was already used on {date}. Check the number on your mBoB or MPay screenshot."
    5. `screenshot` required (`screenshot|fees.claim.screenshot_required`), stored by `putImage($file, 'fees')` (JPEG, PNG or WebP, re-encoded; `UploadRefused` answered on `screenshot`) (P15).
    6. `note` optional, trimmed, max 500. `sent_by_guardian_id` = the caller's guardian id linked to the student (the first by id when two); `status` waiting; `sent_at` now.
  - `POST .../children/{student}/fees/claims` (multipart: `id`, `amount`, `method`, `journal_number`, `paid_on`, `screenshot`, `note`): `ChildGuard`, then `createWithClientId(..., FeePaymentClaim::class, ClaimResource::class, fn ($c) => $action->fill($c, $student, $validated, $request->file('screenshot')))`; a `UniqueConstraintViolationException` on `fee_payment_claims_waiting_journal_once` (two at once) is answered as step 4, after reading `firstUse` again. A repeated id returns the claim (200) only when that claim is of the path's child and was sent by one of the caller's guardian ids; before calling `createWithClientId` the controller looks the id up and answers 409 `resource.id_conflict` for a claim of anyone else (the trait would otherwise return another family's claim before `fill` runs).
  - `GET .../children/{student}/fees/claims` → cursor envelope, newest first: `{"id","amount","method","journal_number","paid_on","note","status","sent_at","receipt_no": null|string,"payment_voided": bool,"reject_reason": null|string}` (the screenshot is not returned).

- [ ] **Step 1: Write the failing tests.**

```php
// PaymentClaimTest
it('stores a waiting claim with the screenshot re-encoded and the sender recorded');
it('refuses a journal number that is not 5 to 12 digits, and reads 7729-0415 as 77290415');
it('refuses a paid date in the future, more than 120 days ago, or before the books start');
it('refuses a journal number on a standing web payment into any bank account, naming only the date');   // Review Focus 2
it('refuses a journal number on another family\'s waiting claim, naming only the date');
it('takes a number whose payment was voided or whose claim was rejected');
it('does not refuse a number used only by a cheque');
it('refuses a second waiting claim with the same number sent at the same moment');   // RaceConnection, as the fee races
it('refuses a claim without a screenshot and a PDF given as one');
it('freezes a claim once it is decided');                                          // the app role cannot change a rejected row
// PaymentClaimApiTest
it('creates a claim for the parent\'s own child and repeats the same id as the same claim');
it('answers 409 resource.id_conflict, revealing nothing, for an id another family\'s claim holds');
it('answers 404 for another family\'s child');
it('lists the child\'s claims newest first with their state');
it('refuses fees.claim.create to a student and to staff');
```

- [ ] **Step 2: Run** `cd backend && composer test -- tests/Modules/Fees/PaymentClaimTest.php tests/Modules/Fees/PaymentClaimApiTest.php`. Expected: FAIL.
- [ ] **Step 3: Implement**, migrate the dev database, regenerate the OpenAPI file.
- [ ] **Step 4: Light gates**, then commit `feat(fees): parents send payment proof from the app; a journal number is taken once school-wide`.

---

### Task F5: confirming and rejecting a claim

**Per-task review: yes** (posts money through `RecordPayment`; scope: F4's `ClaimJournal` and `SendPaymentClaim` step 4, and this task's two Actions; root CLAUDE.md rule 3, P32). **Side by side:** no.

**Files:**
- Create: `app/Modules/Fees/Actions/{ConfirmPaymentClaim.php, RejectPaymentClaim.php}`, `app/Modules/Fees/Support/ClaimAccounts.php`.
- Modify: `tests/Support/Money/Operations.php` (operation "confirm a payment claim"), `tests/Support/MutationScope.php` only if its namespaces do not already cover `App\Modules\Fees\Actions`, `lang/en.json`.
- Test: `tests/Modules/Fees/ConfirmPaymentClaimTest.php`, `tests/Modules/Fees/RejectPaymentClaimTest.php`.

**Interfaces:**
- Consumes: `RecordPayment::handle(RecordPaymentInput)`, `RecordPayment::PERIOD_CLOSED`, `RecordPaymentInput`, `PaymentLineInput`, `Notifier::notify`, `AppNotice`, `Audiences::familyOf`, `Settings`.
- Produces:
  - `ClaimAccounts::defaultFor(PaymentMethod $method): ?string`: the setting `fees.claims.mbob_account` or `fees.claims.mpay_account`, null when unset or no longer offered by `DepositAccounts::forMethod($method)`.
  - `ConfirmPaymentClaim::handle(FeePaymentClaim $claim, string $depositAccountId, bool $postOnToday = false): FeePayment` (P17, P18, P19):
    1. `AccessContext::require(FeesPermission::CLAIM_VERIFY)`; the caller's bound guardian ids must not include `sent_by_guardian_id` (`form|fees.claim.own`: a claim you sent is decided by someone else).
    2. `Transactions::run` (a savepoint inside any caller's): the claim row `lockForUpdate()` first (lock order step 0, before `RecordPayment`'s); not `waiting` → `FieldError('form', 'fees.claim.not_waiting')` (confirming is on the web only; the queue screen shows it).
    3. `RecordPayment::handle(new RecordPaymentInput(id: Str::uuid7(), receivedOn: $claim->paid_on, method: $claim->method, depositAccountId: $depositAccountId, bankRef: $claim->journal_number, payerName: null, note: null, lines: [new PaymentLineInput($claim->student_id, $claim->amount)], postOnToday: $postOnToday))`: one line, no manual split, so the oldest dues are settled first and the rest held as advance; every refusal of `RecordPayment` (closed month, duplicate per account, switch-over, fees not started, account kind) passes up unchanged and the claim stays waiting.
    4. The claim: `status` confirmed, `fee_payment_id`, `decided_by_user_id`, `decided_at`; audited `fees.claim.confirmed`.
    5. Each guardian of `familyOf($claim->student_id)` (kind `guardian` only, P22): `notify('fees.claim_confirmed', $to, new AppNotice(title, body, 'fees.claim', $claim->id, $claim->student_id, subject))`.
    After commit the caller stores the receipt (`RenderReceipt::handle`), as the web form does.
  - `RejectPaymentClaim::handle(FeePaymentClaim $claim, string $reason): void`: `fees.claim.verify`; not one's own (`fees.claim.own`); reason required, 3 to 500 characters (`reason|fees.claim.reason_required`, P36); the claim locked, waiting only; `status` rejected, `reject_reason`, decided columns; audited `fees.claim.rejected`; the guardians told (`fees.claim_rejected`). The journal number is free again (the waiting index no longer holds it).
  - Money property: `new Operation('confirm a payment claim', ConfirmPaymentClaim::class, 2, self::claim(...))` in `Operations`, which makes a waiting claim by factory for a student of the run and confirms it into the run's bank account.

- [ ] **Step 1: Write the failing tests.**

```php
// ConfirmPaymentClaimTest
it('posts a confirmed claim exactly as the web form posts the same payment');
    // two students with identical charges; one paid by RecordPayment with the claim's facts and account, the other by
    // confirming the claim: the payments' columns (but id, receipt_no, recorded_at), their lines, their allocations
    // (amount and due order) and their journals (accounts, debits, credits, entry date) are equal
it('settles the oldest dues first and holds the rest as advance');
it('links the claim to its payment, with the next receipt number, and stores the receipt after commit');
it('uses the account the clerk chose, not the default');
it('refuses a paid date in a closed month, then posts on today\'s date when asked, keeping the paid date');   // Review Focus 3
it('passes up RecordPayment\'s refusal of a number already on a payment into the same account, leaving the claim waiting');
it('confirms once when two clerks confirm at the same moment');                    // Review Focus 4, RaceConnection
it('refuses a claim already confirmed or rejected with fees.claim.not_waiting');
it('refuses a clerk who sent the claim as a parent');
it('refuses a holder of fees.claim.verify without fees.payment.record');
it('tells every current guardian, and not the student, in the inbox, by push and by email');
it('writes only an inbox row for a guardian with no email and no login');          // Review Focus 5
it('keeps the claim confirmed and frees its number when its payment is voided');
// RejectPaymentClaimTest
it('rejects with a reason, tells the guardians and frees the journal number');
it('refuses an empty reason, a decided claim and the sender\'s own claim');
```

- [ ] **Step 2: Run** `cd backend && composer test -- tests/Modules/Fees/ConfirmPaymentClaimTest.php tests/Modules/Fees/RejectPaymentClaimTest.php`. Expected: FAIL.
- [ ] **Step 3: Implement.** Then run the money property suite (`composer test -- tests/Money`) with the new operation.
- [ ] **Step 4: Light gates**, then commit `feat(fees): accounts confirm a claim through RecordPayment, or reject it, and the parents are told`.
- [ ] **Step 5: Per-task review** (the controller dispatches it): posting parity with the web form, lock order, the closed-month path, the double confirm, the journal-number rule and its privacy, maker and checker. One fix round; re-review only if the fix touched a file under `Actions/` that posts or `ClaimJournal`.

---

### Task F6: the verification queue on the web

**Per-task review:** no (the Actions are F5's, reviewed there). **Side by side:** with F7 (shares only `lang/en.json` and `module.php` of Fees: F6 adds nav and homeCards, F7 nothing there; merge by hand if both are open).

**Files:**
- Create: `app/Modules/Fees/Livewire/Claims/Index.php` + `Resources/views/livewire/claims/index.blade.php`, `app/Modules/Fees/Queries/ClaimQueue.php`, `app/Modules/Fees/Actions/SaveClaimAccounts.php`, `app/Modules/Fees/Support/ClaimsHomeCard.php`.
- Modify: `app/Modules/Fees/Routes/web.php` (`fees.claims`), `app/Modules/Fees/module.php` (nav entry, `homeCards`), `lang/en.json`, `tests/GuardRails/ScreenPermissionsTest.php`.
- Test: `tests/Modules/Fees/ClaimsScreenTest.php`.

**Interfaces:**
- Consumes: F5's Actions, `ClaimAccounts`, `DepositAccounts::forMethod`, `DuplicateReference::lookup`, `Outstanding::openCharges`/`totals`, `FileStore::temporaryUrl($file, inline: true)`, `RenderReceipt::handle`, `ReceiptLinks::print`, `HandlesFieldErrors`, `OffersPostOnToday`, `RequiresPermission`.
- Produces:
  - Route `fees.claims` (`/s/{school}/fees/claims`, `can:fees.claim.verify`, `module:fees`); nav entry in group `fees`, label "Payment proof", permission `fees.claim.verify`; `?tab=waiting|confirmed|rejected` (default waiting).
  - `ClaimQueue::waiting(): Builder<FeePaymentClaim>` oldest sent first; `::decided(ClaimStatus $status): Builder` newest decided first. Both with student, section, sender and payment loaded.
  - The screen (UI kit table and a row panel): per waiting claim the child (name, class and section, admission number), what the child owes now, amount, method, journal number, paid date, sender and sent time, note, the screenshot (a 5-minute inline link), and the duplicate finding of `DuplicateReference::lookup($account, $method, $journal)` for the account chosen (the refusal it would give, and the warnings). An account select (`DepositAccounts::forMethod($method)`, defaulting to `ClaimAccounts::defaultFor`), **Confirm** (shown only with `fees.payment.record`) and **Reject** (a required reason). Confirm calls `ConfirmPaymentClaim`; a refusal shows on its field; after a `RecordPayment::PERIOD_CLOSED` refusal "Post on today's date instead" is offered for that claim (`offerPostOnTodayAfter`), exactly as on the web form; a success stores the receipt and shows "Confirmed. Receipt {receipt}." with Print receipt. The confirmed and rejected tabs show the receipt link or the reason.
  - "Receiving accounts" panel (shown to holders of `fees.setup.manage`): mBoB and MPay accounts, saved by `SaveClaimAccounts::handle(?string $mbobAccountId, ?string $mpayAccountId): void`, which refuses an account `DepositAccounts::forMethod` does not offer (`mbob_account|fees.claim.account_invalid`) and saves both through `SaveSetting::many` (P21).
  - `ClaimsHomeCard` (permission `fees.claim.verify`): one item "Payment proof to check" with the waiting count, linking to `fees.claims`.

- [ ] **Step 1: Write the failing tests.**

```php
it('lists waiting claims oldest first with the screenshot link and what the child owes');
it('confirms a claim into the default account and shows the receipt');
it('confirms into another account the clerk picks');
it('offers post on today\'s date only after a closed-month refusal, then confirms');   // Review Focus 3
it('shows the duplicate finding for the account chosen');
it('rejects with a reason and moves the claim to the rejected tab');
it('hides Confirm from a holder of fees.claim.verify without fees.payment.record');
it('saves the receiving accounts and refuses a cash or archived account');
it('counts waiting claims on the accountant\'s home');
it('refuses the screen to a facilitator and while fees are off');
```

- [ ] **Step 2: Run** `cd backend && composer test -- tests/Modules/Fees/ClaimsScreenTest.php`. Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Light gates** (`npm run build`), then commit `feat(fees): the payment proof queue: confirm or reject in one step`.

---

### Task F7: fee reminders by inbox, push and email

**Per-task review:** no (no amount, balance or posting changes; the reminder schedule is unchanged). **Side by side:** with F2, F3, F4 or F6 (shares only `lang/en.json`).

**Files:**
- Create: migration `2027_01_20_000002_let_a_fee_reminder_go_by_the_app.php`.
- Modify: `app/Modules/Fees/ReminderOutcome.php`, `Support/ReminderRecipient.php`, `Actions/SendFeeReminders.php`, `Queries/StudentsInArrears.php` (`last_sent` counts `notified`), `Models/FeeReminder.php`, `Livewire/Reminders.php`, `Livewire/RemindersLog.php` + their views, `Actions/SaveReminderSettings.php` (the channel), `lang/en.json`; existing reminder tests set `fees.reminders.channel` to `sms` in their setup (fixtures, never the rule).
- Test: `tests/Modules/Fees/AppRemindersTest.php`.

**Interfaces:**
- Produces:
  - `ReminderOutcome` gains `Notified = 'notified'` and `SkippedNoParent = 'skipped_no_parent'`; `taking()` returns `[Sent, SkippedNoPhone, Notified, SkippedNoParent]`.
  - The migration replaces the `outcome` enum CHECK and `guardian_as_outcome` as the Data model says.
  - `ReminderRecipient::forStudents(array $studentIds, bool $needsPhone = true): array<string, Guardian>`: the same pick (primary, else Father, Mother, Guardian slot, then older links), with `$needsPhone` false taking the first candidate regardless of phone (P25).
  - `SendFeeReminders::handle()`: with `fees.reminders.channel` = `app` the `smsReady()` gate is skipped; per student `forStudents([$id], needsPhone: false)`; none → `SkippedNoParent`; else `notify('fees.overdue_reminder_app', new Recipient('guardian', $g->id, null, $g->email), new AppNotice(title, body, 'fees.child', $studentId, $studentId, subject))` → `Notified`; any error → `Failed` (reported scrubbed, as now). Counts gain `notified` and `skipped_no_parent`. With `sms`, everything as today.
  - The app text is the fixed `fees.notice.overdue.*` lines with `{first_name}`, `{amount}` (`Money::format`), `{date}` (`ReminderText`'s day format); the template setting is the SMS text only (P26).
  - Reminders screen: a "Send reminders" choice ("In the app and by email" or "By SMS"); the SMS cap, the no-gateway warning and the template field show only for SMS. The log labels the two new outcomes.

- [ ] **Step 1: Write the failing tests.**

```php
it('sends an overdue reminder to the chosen guardian in the inbox, by push and by email, with no SMS gateway');
it('records notified, takes the step and keeps the minimum gap after it');
it('reminds a guardian with no phone, and records skipped_no_parent for a child with no current guardian');
it('writes only an inbox row for a guardian with no email and no login');           // Review Focus 5
it('sends nothing twice on a second run the same day');
it('still sends by SMS, metered and capped, when the school chooses SMS');
it('puts no name or amount in the push or the email subject');
it('shows the channel choice and hides the SMS cap for app reminders');
```

- [ ] **Step 2: Run** `cd backend && composer test -- tests/Modules/Fees/AppRemindersTest.php tests/Modules/Fees`. Expected: FAIL (new file), the rest still PASS once fixtures set `sms`.
- [ ] **Step 3: Implement**, migrate the dev database.
- [ ] **Step 4: Light gates** (`npm run build`), then commit `feat(fees): overdue reminders by inbox, push and email for the pilot; SMS kept as a school choice`.

**Phase F end** (after F7): `/simplify` on the phase diff; minors fixed together; full gates (serial and parallel tests, analyse, pint, build); the seed sweeps (the demo seed gains two waiting claims if the seeder covers Fees); mutation testing (scope gains the claim Actions and `ClaimJournal`); the whole-phase review by Fable (posting parity, journal-number privacy, the signed link, the shared-receipt rule, reminders), and one fix wave.

---

## Phase G: the principal (Tasks G1 to G4)

### Task G1: today, roll-call reminders and the approvals summary (Part 1 data only)

**Per-task review:** no. **Side by side:** with any of F2 to F7 (shares only `lang/en.json` and the OpenAPI file); needs F1 only.

**Files:**
- Create in `app/Modules/Overview/`: migration `2027_01_20_000003_create_roll_call_reminders_table.php`, `Models/RollCallReminder.php` + factory, `Queries/TodayBoard.php`, `Actions/RemindRollCall.php`, `Http/Api/V1/{TodayController.php, ApprovalsController.php}`, `Http/Api/V1/Resources/{TodayResource.php, RemindResultResource.php}`.
- Modify: `app/Modules/Overview/Routes/api_v1.php`, `docs/api/openapi-v1.json`, `lang/en.json`.
- Test: `tests/Modules/Overview/TodayTest.php`, `tests/Modules/Overview/RemindRollCallTest.php`, `tests/Modules/Overview/ApprovalsSummaryTest.php`.

**Interfaces:**
- Consumes: `SchoolCalendar::isSchoolDay`, `RollCallStatus::missingOn`, `RollCallTaker::forSection`, the `attendance_sessions` and `attendance_marks` tables (Part 1 B1), `Audiences::staff`, `Notifier::notify`, `ApprovalQueues::items`, `SchoolClock::today`.
- Produces:
  - `TodayBoard` (Queries; current school):
    - `students(CarbonImmutable $date): array{present: int, absent: int, leave: int, sections_without_roll_call: int}`: today's morning marks of current-year sections by status (`left_early` is not a morning status, Part 1 S44).
    - `rollCall(CarbonImmutable $date): list<array{section_id: string, label: string, taker_staff_id: ?string, taker_name: ?string, taken: bool, taken_at: ?CarbonImmutable, taken_by_name: ?string, reminded_at: ?CarbonImmutable}>`: every current section in class order.
  - `GET schools/{school}/overview/today` (`can:overview.today.view`): `{"date","school_day": bool,"students": {...},"roll_call": [...],"can_remind": bool,"staff": null,"approvals_waiting": int,"links": {"attendance_reports": url,"approvals": url}}`. `school_day` false: `roll_call` empty, `can_remind` false. `can_remind`: some missing section was not reminded today and has a taker who is not the caller. `staff` stays `null` until G2. `links` are the web addresses of `attendance.reports` and the approvals inbox (P28). No fee figures. The school-wide attendance reports in the app are Part 1's `attendance/reports/*` routes (the principal holds `attendance.reports.view_all`); this plan adds no report route, only these links.
  - `RemindRollCall::handle(): array{sections: list<string>, takers: int}` (`overview.roll_call.remind`; P29): refuses `overview.not_a_school_day` on a closed day; takes the sections of `missingOn(today)` with no `roll_call_reminders` row today and a taker other than the caller; refuses `overview.nothing_to_remind` when none; inserts a row per section (on conflict do nothing, so two taps remind once); one notice per taker (`overview.roll_call_reminder`, `AppNotice(title, body naming their sections and the caller, 'attendance.roll_call', $firstSectionId)`).
  - `POST schools/{school}/overview/roll-call/remind` (`can:overview.roll_call.remind`, `idempotent`) → `{"sections": [...], "takers": int}`.
  - `GET schools/{school}/overview/approvals` (`can:approvals.view`): `{"leave_requests": null, "queues": [{"key","label","count","web_url"}]}`, built from `ApprovalQueues::for($access)` with `key()`, `label()`, `count($access, $queue)` (a null count left out) and `route($queue->url(), $school)` (`items()` carries no key, and G3 filters by key) (G3 fills `leave_requests` and drops Part 2's own leave queue from `queues`, P30).

- [ ] **Step 1: Write the failing tests.**

```php
// TodayTest
it('counts today\'s students present, absent and on leave from the roll calls taken');
it('lists every section with its taker, who took it and when, or not taken');
it('answers school_day false on a holiday with nothing to remind');
it('links the web attendance reports and approvals');
it('refuses a facilitator and answers only this school');
// RemindRollCallTest
it('reminds each taker once for their missing sections, never the caller');
it('reminds a section once a day and opens again when another section goes missing');
it('refuses on a closed day and when nothing is left to remind');
it('reminds once when tapped twice');
it('puts no section or name in the push');
// ApprovalsSummaryTest
it('lists the queues waiting for the principal with their counts and web links');
it('lists nothing a user may not decide');
```

- [ ] **Step 2: Run** `cd backend && composer test -- tests/Modules/Overview`. Expected: FAIL.
- [ ] **Step 3: Implement**, migrate the dev database, regenerate the OpenAPI file.
- [ ] **Step 4: Light gates**, then commit `feat(overview): the principal's today, roll-call reminders and approvals summary`.

---

### Task G2: staff in the principal's today (needs Part 2)

**Per-task review:** no. **Side by side:** with G3, once both are rebased on Part 2 (G2 edits `TodayController`, G3 `ApprovalsController` and `LeaveRequestsController`; they share only `lang/en.json` and the OpenAPI file; G3's change to `today`'s `approvals_waiting` lands after G2).

**Starts after:** Part 2 merged to `main` and this branch rebased on it (see "Needs from Part 2").

**Files:**
- Modify: `app/Modules/Overview/module.php` (`dependsOn` gains Part 2's module key only when that module is core; if it is switchable, Overview stays independent and `staff` is null while it is off), `Http/Api/V1/TodayController.php`, `Http/Api/V1/Resources/TodayResource.php`, `docs/api/openapi-v1.json`.
- Test: `tests/Modules/Overview/StaffTodayTest.php`.

**Interfaces:**
- Consumes: `StaffToday::on()` (Needs from Part 2, item 1).
- Produces: `staff` in the today answer: `{"present": [{"staff_id","name","position","checked_in_at","marked_by_office"}], "on_leave": [{"staff_id","name","position","leave_type","until"}], "not_marked": [{"staff_id","name","position"}]}`; null when Part 2's module is switched off (if it is switchable).

- [ ] **Step 1: Write the failing tests.**

```php
it('lists staff present with check-in time, on leave with type and last day, and not marked');
it('shows an office mark as such');
it('counts a staff member on approved leave today as on leave, not as not marked');
```

- [ ] **Step 2: Run** `cd backend && composer test -- tests/Modules/Overview/StaffTodayTest.php`. Expected: FAIL. **Step 3: Implement**, regenerate the OpenAPI file. **Step 4: Light gates**, then commit `feat(overview): staff present, on leave and not marked in the principal's today`.

---

### Task G3: staff leave approvals in the app (needs Part 2)

**Per-task review:** no (Part 2's decide Action, which moves leave balances, is reviewed in Part 2; this task only calls it). **Side by side:** with G2 (see G2).

**Starts after:** as G2.

**Files:**
- Create: `app/Modules/Overview/Http/Api/V1/LeaveRequestsController.php`, `Http/Api/V1/Resources/LeaveRequestResource.php`.
- Modify: `app/Modules/Overview/Routes/api_v1.php`, `Http/Api/V1/ApprovalsController.php`, `docs/api/openapi-v1.json`, `lang/en.json`.
- Test: `tests/Modules/Overview/LeaveApprovalsApiTest.php`.

**Interfaces:**
- Consumes: `LeaveApprovals` and `LeaveRequestView` (Needs from Part 2, item 2), `leave.request.decide`.
- Produces:
  - `GET schools/{school}/overview/leave-requests?status=waiting|decided` (`can:leave.request.decide`): `{"data": [LeaveRequestResource], "meta": {"next_cursor": null}}`; waiting all, oldest first day first; decided the last 50, newest decision first (P31).
  - `GET .../leave-requests/{request}` → one `LeaveRequestResource`: `{"id","staff_id","staff_name","position","leave_type","first_day","last_day","half_day","days","reason","asked_at","status","decided_by","decided_at","decision_note","balance": {"entitled","used","waiting","left_if_approved"},"also_on_leave": [names]}`; 404 when `find()` is null.
  - `POST .../{request}/approve` (`idempotent`, body `note` optional, max 500) and `POST .../{request}/reject` (`idempotent`, `note` required, 3 to 500, as the prototype's reject sheet) → the resource after `LeaveApprovals::decide()`; Part 2's refusals pass through with their own codes.
  - `/overview/approvals`: `leave_requests` = `{"waiting": int}`; `queues` without the key `LeaveApprovals::queueKey()` when not null; `/overview/today`'s `approvals_waiting` adds the waiting leave count.

- [ ] **Step 1: Write the failing tests.**

```php
it('lists waiting leave requests with balance and who else is on leave those days');
it('approves with an optional note and rejects only with one; the staff member is told');   // through Part 2's Action
it('replays an approve sent twice with the same Idempotency-Key');
it('passes up Part 2\'s refusal of a request no longer waiting');
it('refuses a user without leave.request.decide and never lists their own request');
it('counts waiting leave in the approvals summary and today, and drops Part 2\'s own queue from the list');
```

- [ ] **Step 2: Run** `cd backend && composer test -- tests/Modules/Overview/LeaveApprovalsApiTest.php`. Expected: FAIL. **Step 3: Implement**, regenerate the OpenAPI file. **Step 4: Light gates**, then commit `feat(overview): the principal approves or rejects staff leave in the app`.

---

### Task G4: the merge, the API description and the records

**Per-task review:** no. **Side by side:** no (last).

**Files:**
- Modify: `docs/api/openapi-v1.json` (regenerated, read by hand), `docs/ARCHITECTURE.md` (§2.4: the signed app file route as a legitimate path; §7: the signed app file route, money as a string in the API; §8.1: `FileStore::appUrl` and `school.signed`; §8.3: fee reminders by app or SMS per school), `docs/HANDOFF.md` (where part 3 stands, the claims queue, the reminder channel), `docs/ROADMAP.md` (Stage 2 progress line).
- Test: none new; the full gates.

- [ ] **Step 1: Merge** as "Shared files with Part 2" says (if Part 2 landed first, this branch rebases; otherwise Part 2's builder does this step on their side).
- [ ] **Step 2: Read the generated description end to end.** Every part 3 route present with its 403, its problem codes, its body and its answer; no field naming another family (no sender name in the parent's claim list, no other child on a payment line); the signed file route absent. Fix any docblock gap, regenerate.
- [ ] **Step 3: Update the three docs** (no em dashes; plain words).
- [ ] **Step 4: Full gates** and commit `docs: part 3 of Stage 2 recorded; the API description checked`.

**Phase G end** (after G4): `/simplify` on the phase diff; minors fixed together; full gates; mutation testing (scope gains `App\Modules\Overview\Actions`); the whole-phase review by Fable (principal scope and tenancy, remind duplicates, leave approvals through Part 2's Action), and one fix wave. Then the owner confirms the Ledger's rulings.

---

## Needs from Part 2

Part 2 creates these files; Part 3 never creates them. G2 and G3 use them by these names. If Part 2 ships an equivalent under other names, G2 and G3 adapt to Part 2's names and record a ruling; they do not add a second contract.

1. **Staff today** for G2: `App\Modules\Leave\Contracts\StaffToday` (or the module holding staff attendance, under its `Contracts\`):
   - `on(CarbonImmutable $date): StaffTodayView`, current school, not-archived staff, weekdays as `SchoolCalendar` says.
   - `final readonly class StaffTodayView { /** @param list<StaffTodayRow> ... */ __construct(public array $present, public array $onLeave, public array $notMarked) }`.
   - `final readonly class StaffTodayRow { __construct(public string $staffId, public string $name, public ?string $position, public ?CarbonImmutable $checkedInAt, public bool $markedByOffice, public ?string $leaveTypeName, public ?CarbonImmutable $leaveUntil) }`. Approved leave covering the date puts a person in `onLeave` whatever their mark (spec: approving leave that covers today sets today's mark to on leave unless already checked in; a person checked in is `present`).
2. **Leave approvals** for G3: `App\Modules\Leave\Contracts\LeaveApprovals`:
   - `waiting(): list<LeaveRequestView>`: requests the current user may decide (`leave.request.decide`), never their own, oldest first day first.
   - `decided(int $limit): list<LeaveRequestView>`: newest decision first.
   - `find(string $requestId): ?LeaveRequestView`: null when not in this school.
   - `decide(string $requestId, bool $approve, ?string $note): LeaveRequestView`: runs Part 2's own decide Action (its permission check, its refusals with its own problem codes, the balance ledger, today's mark, telling the staff member).
   - `queueKey(): ?string`: the key of the `ApprovalQueue` Part 2 registers for leave, or null.
   - `final readonly class LeaveRequestView { __construct(public string $id, public string $staffId, public string $staffName, public ?string $position, public string $leaveTypeName, public CarbonImmutable $firstDay, public CarbonImmutable $lastDay, public bool $halfDay, public string $days, public string $reason, public CarbonImmutable $askedAt, public string $status, public ?string $decidedByName, public ?CarbonImmutable $decidedAt, public ?string $decisionNote, public string $entitled, public string $used, public string $waiting, public string $leftIfApproved, public array $alsoOnLeave) }` (`days` and the balance figures as decimal strings such as `"1.5"`; `status` `waiting`, `approved`, `rejected` or `cancelled`; `alsoOnLeave` a `list<string>` of names).
   - The permission `leave.request.decide` registered in Part 2's manifest (N7).
3. **Roll-call taker on leave**: Part 2's edit of `RollCallTaker::isAway` (Part 1's seam). G1 calls `RollCallTaker::forSection` and needs nothing more; after Part 2, a reminder goes to whoever stands in.

## Shared files with Part 2

Part 2 and Part 3 are built side by side in two worktrees. The files both may touch:

| File | Part 3 touches it in | How it is merged |
|---|---|---|
| `lang/en.json` | every task | union of keys (Part 1 S40) |
| `docs/api/openapi-v1.json` | F3, F4, G1 to G4 | regenerated with `php artisan api:openapi` after rebasing, never hand-merged (S40) |
| `app/Platform/Http/ProblemCodes.php` | F1 | union of constants and of `ALL` |
| `tests/Platform/Authorization/PermissionRegistryTest.php` | F1 | union of the pinned grants |
| `tests/GuardRails/ScreenPermissionsTest.php` | F6 | union of rows |
| `tests/Support/MutationScope.php` | F5, phase ends | union of namespaces |
| `app/Platform/Ui/NavItem.php`, navigation | none (the claims entry joins the existing `fees` group) | none |
| `routes/api.php` | F2 | both lines kept |
| `bootstrap/app.php` | F2 | both aliases kept (one `alias()` call holds them all) |
| `routes/console.php` | none planned (list it if a task adds a schedule) | both lines kept |
| `app/Modules/Fees/module.php` | F1, F6 | Part 2 is not expected to touch it; if it did, union |
| module manifests of `People`, `Attendance`, `School` | none (P34) | none |
| `docs/ARCHITECTURE.md`, `docs/HANDOFF.md`, `docs/ROADMAP.md` | G4 | by hand, each part's paragraphs kept |

Merge ruling (Part 1 S40, P2): the part that lands second rebases on `main` and does the merge; it unions the key lists and constants, regenerates the OpenAPI file, re-runs `php artisan migrate --database=pgsql_owner` and the full gates, and only then merges to local `main`. The two parts' migrations never share a date prefix (`2027_01_20_*` here). If Part 3 lands first, G2 and G3 wait in this worktree, rebase on Part 2 when it lands, and are then built and merged on their own.

---

## Task summary

| Task | Deliverable | Needs | Side by side with (shared files) | Per-task review |
|------|-------------|-------|----------------------|-----------------|
| F1 | Registrations up front, Overview skeleton | Part 1 | none | no |
| F2 | Signed file link for the app | F1 | F7 (`lang/en.json`) | no |
| F3 | Parent fees API, receipts | F2 | F7, G1 (`lang/en.json`, OpenAPI file) | no |
| F4 | Payment proof from the app | F3 (`ChildGuard`) | F7, G1 (`lang/en.json`, OpenAPI file) | in F5's |
| F5 | Confirm and reject a claim | F4 | none | **yes** |
| F6 | The verification queue on the web | F5 | F7 (`lang/en.json`), G1 | no |
| F7 | Reminders by inbox, push and email | F1 | F2 to F4, F6 (`lang/en.json`) | no |
| G1 | Today, remind, approvals summary | F1 | F2 to F7 (`lang/en.json`, OpenAPI file) | no |
| G2 | Staff in today | Part 2, G1 | G3 (`lang/en.json`, OpenAPI file) | no |
| G3 | Staff leave approvals in the app | Part 2, G1 | G2 (`lang/en.json`, OpenAPI file) | no |
| G4 | Merge, API description, docs | all | none | no |

Within this worktree a second builder may take a side-by-side task only in its own nested worktree with its own `TEST_DB_NAME` (for example `sms_test_feesb`); otherwise one writer at a time.

---

## Ledger

The working records are in `.superpowers/sdd/2026-12-12-stage-2-part-3/` (progress.md, ledger.md and each task's report).

### Rulings made in planning, for the owner

| # | Ruling | Cost if wrong |
|---|--------|---------------|
| P1 | Part 3 starts after Part 1, in its own worktree with `TEST_DB_NAME=sms_test_fees`; its migrations are dated `2027_01_20_*`. | None. |
| P2 | Merging with Part 2 follows Part 1's S40: the later part rebases, unions `lang/en.json`, `ProblemCodes`, pinned lists, regenerates the OpenAPI file, runs the full gates, then merges. | Low: a merge of key lists. |
| P3 | F1 front-loads every permission, setting, notification type and problem code of this plan, so later tasks add only screen text. `leave.request.decide` is Part 2's and is not declared here. | None. |
| P4 | The parent fees routes are Fees' own (`Routes/api_v1.php`) under `schools/{school}/children/{student}/fees`, with `module:fees`; a school with fees off refuses them. | Low. |
| P5 | New permissions: `fees.child.view`, `fees.claim.create` (parent), `fees.claim.verify` (accountant), `overview.today.view`, `overview.roll_call.remind` (principal). The spec's `fees.claim.create` and `fees.claim.verify` keep their names. | Low: a rename is a data step. |
| P6 | Money in the API is a string of ngultrum with two decimals (`"14000.00"`); amounts sent are parsed by `Money::parse`. | Low: the app formats it. |
| P7 | A child's dues are this academic year's charges plus any earlier charge still owed; overdue counts the grace days (D4) as fee status does; paid is what was allocated to the dues shown; advance is the usable advance. | Low: a parent may expect paid to include last year's payments. |
| P8 | The payments list shows the child's payment lines, voided ones marked, opening credits left out, newest first; the amount is the child's part of the payment. | Low. |
| P9 | A receipt is offered only for a standing payment whose every student is a current child of the asking parent; a payment covering another family's child (or a child the parent is no longer linked to) is refused with `fees.receipt_shared`; a voided payment has no receipt in the app (no VOID copy). | Low: such a parent asks the office for a copy. |
| P10 | The app opens files by a 5-minute signed link to `GET /api/v1/files/{tenant}/{file}`, with no token or session: the signature is the authority, minted only by an endpoint that checked its own permission (ARCH §8.1). Its school parameter is named `tenant`, not `school`, so the route walker (which requires `can:` on every route with a `school` parameter) does not see it; a route with no user cannot hold a permission. It becomes a new legitimate path in ARCH §2.4 (G4). Fallback if a guard rail objects: F2 Step 3. | Medium: a link forwarded within 5 minutes opens the receipt; it names one child's payment only. |
| P11 | A claim's method is mBoB or MPay only; its journal number is 5 to 12 digits once spaces and dashes are removed (prototype), compared by `BankRefKey`; any positive amount, more than owed allowed (the rest becomes advance at confirm). | Low: a bank changes its journal number format. |
| P12 | A claim's paid date is not after today, not more than 120 days back (the prototype's picker), and not before the books' switch-over date (which `RecordPayment` would refuse anyway). | Low: an older payment is recorded on the web. |
| P13 | The parent-side journal check is school-wide: a standing mBoB, MPay or bank-transfer payment into any account, or a waiting claim, holds the number; a cheque or cash never does; a rejected claim frees it; a confirmed claim holds it through its payment, so voiding that payment frees it, as on the web. A partial unique index stops two waiting claims at once; a web payment saved at the same moment as a claim is caught at confirm (`RecordPayment`'s own check for the same account, a warning for another). | Low. |
| P14 | The parent's refusal names only the date the number was first used (the payment's bank date or the claim's sent date), never the family, child, amount or receipt. | None. |
| P15 | The screenshot is a picture only (JPEG, PNG or WebP, re-encoded, size cap `files.max_upload_bytes`); a PDF is refused. Further hardening waits for go-live (root CLAUDE.md rule 6). | Low: a parent with only a PDF sends a screenshot instead. |
| P16 | Accounts are not notified per claim; the nav entry and a home card count the waiting ones. | Low. |
| P17 | Confirming locks the claim row first, then calls `RecordPayment` in the same transaction with: the paid date as the bank's date, the claim's method and journal number as typed, the clerk's account, no payer name and no note (as the web form sends), one line for the child with no split. "Post on today's date instead" is only offered after a closed-month refusal, as on the web form; never automatic. | None: it is the web's own path. |
| P18 | Each confirm attempt gets a new payment id; a second confirm is stopped by the claim lock and `fees.claim.not_waiting`, not by the payment id. | None. |
| P19 | Confirm needs `fees.claim.verify` and `fees.payment.record`; reject needs `fees.claim.verify`. A user bound to the sending guardian cannot decide that claim (`fees.claim.own`); no Roles-screen money control pair is declared, since the maker is a parent, not a staff role. | Low. |
| P20 | The clerk cannot edit the journal number or amount at confirm; a wrong one is rejected with a reason and the parent sends again. | Low: one more round trip for a typo. |
| P21 | The receiving accounts for mBoB and MPay are two settings, empty by default, set on the queue screen by holders of `fees.setup.manage` (the accountant), checked to be live bank accounts; empty means the clerk picks each time. | Low. |
| P22 | Claim decisions go to every current guardian of the child (inbox, push, email), not the student. | Low. |
| P23 | When a confirmed claim's payment is voided later, the claim stays confirmed, the app shows `payment_voided`, and nobody is told automatically. | Low: the accountant tells the family. |
| P24 | The overdue reminder goes by inbox, push and email through a second type `fees.overdue_reminder_app`, chosen by the setting `fees.reminders.channel` (default `app`); SMS stays a school's choice, unchanged. | Low. |
| P25 | An app reminder goes to the one guardian the SMS rule picks (primary, else by slot), no phone needed; a child with no current guardian is recorded `skipped_no_parent`; `notified` takes its step and counts for the minimum gap like `sent`. | Medium: the other parent is not reminded; widening to every guardian is a small change. |
| P26 | The app reminder text is fixed in `lang/en.json`; the template setting stays the SMS text. | Low. |
| P27 | The principal's API is a new core module `Overview`; it reads Attendance directly and Part 2's module only through contracts. | Low. |
| P28 | Today shows students and roll calls (and staff from G2); no fee figures, although the prototype has them (the spec's list has none); it links the web attendance reports and approvals. | Low: a Fees contract adds them later. |
| P29 | A section is reminded at most once a day (`roll_call_reminders`); one notice per taker listing their sections; never to the person reminding; the button opens again for a section newly missing (prototype). | Low. |
| P30 | The approvals summary uses `approvals.view` and the existing approval queues with their web addresses; staff leave is listed natively from G3, and Part 2's own leave queue is left out of the list. | Low. |
| P31 | The leave lists in the app are not paged (all waiting; the last 50 decided), since the contract returns plain values; the cursor envelope is kept with `next_cursor` null. | Low: a very large school pages later. |
| P32 | F5 gets a per-task review, with F4's journal rule in its scope; F7 does not (no amounts or postings change); G3 does not (Part 2's decide Action is reviewed in Part 2). | Time only. |
| P33 | Part 2 creates the `StaffToday` and `LeaveApprovals` contracts; if it names them otherwise, G2 and G3 adapt and record it. | Low. |
| P34 | The roll-call reminder is Overview's own notification type, so this plan edits no Attendance file. | None. |
| P35 | A claim is a Master row, audited, frozen once decided. | None. |
| P36 | A rejection reason is required (3 to 500 characters) and shown to the parent; a leave rejection needs a note too, an approval does not (prototype). | Low. |

### Rulings made during the build, for the owner

| # | Ruling | Cost if wrong |
|---|--------|---------------|
| | (filled during the build, from P37) | |

### Minors list (filled during the build)

| Phase | Minor | Fixed in |
|---|---|---|
| | | |
