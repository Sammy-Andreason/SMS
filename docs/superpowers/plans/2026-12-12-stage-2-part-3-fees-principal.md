# Stage 2 Part 3: Fees in the App, Payment Proof and the Principal Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking. Don't tick them; the controller does.

**Goal:** The server side of part 3 of Stage 2: the parent fees API (owed, overdue, paid, dues, payments, receipts by signed link), payment proof claims from the app, the accounts verification queue on the web that confirms a claim through `RecordPayment` exactly as a web payment, fee reminders by inbox, push and email for the pilot, and the principal's app API (today, roll-call reminders, approvals, staff leave decisions).

**Architecture:** Fees gains a claims table, two Actions around the existing `RecordPayment` (confirm, reject), a read query for one child's fees, its first API route file and one web screen. Platform gains a signed file link the app can open without a session. A new module, `Overview`, always on (`tier 'feature'` with no `switch`; the core tier stays School and People, owner 2026-12-13, Part 1 S46), holds the principal's API: it reaches Attendance only through Part 1's `Attendance\Contracts\` and Part 2's staff attendance and leave only through `Leave\Contracts\`, each wrapped by an Overview Query or Action, so its controllers use Overview's own classes only (P37, P38). Every task that needs Part 2 comes last (G2, G3), so everything else is built before Part 2 lands.

**Tech Stack:** Laravel 13, Livewire 4 with the in-house UI kit, Postgres 17 with RLS, Sanctum, Pest, PHPStan max, Scramble (from Part 1). No new package.

**Spec:** `docs/superpowers/specs/2026-12-12-stage-2-app-attendance-staff-design.md` (binding; this plan is its Part 3: "Fees in the app and payment proof (part 3)" and "Principal (part 3)"). Also binding where they speak: `docs/ARCHITECTURE.md` §7 (API) and §8.1 (files), `docs/PRD.md` §7.2. Where both are silent the prototype decides: `prototype/mobile_app/lib/features/parent/fees_screens.dart`, `core/store.dart` (`sendPaymentProof`, `officeConfirmClaim`, `officeRejectClaim`) and `features/principal/` (`today_tab.dart`, `principal_data.dart`, `approvals_tab.dart`). The Part 1 plan `docs/superpowers/plans/2026-12-12-stage-2-part-1-app-attendance.md` defines every shared name this plan uses (its section "Interfaces for parts 2 and 3"). "ARCH §x" means ARCHITECTURE.md.

**Starts after:** Part 1 complete (its Task C2 committed). Part 2 (`docs/superpowers/plans/2026-12-12-stage-2-part-2-staff.md`) may still be in progress; only G2 and G3 wait for it.

## Global Constraints

- **Words.** No em dashes in any text, translation, view, doc, test name or commit message. Say "facilitator", never the banned word (a guard rail fails on it; where a test must spell it, build it as `'teach'.'er'`). No real school name in tests or fixtures (made-up schools such as "Hillview", "Riverside").
- **Tests first.** Pest, written and seen failing before the code. PHPStan at max with no baseline (an ignore needs a comment saying why). `vendor/bin/pint --test` clean.
- **Tenancy.** Every new table not in `GlobalTables::ALL` is created with `$table->tenant()`; foreign keys to tenant tables with `$table->tenantForeign()` (ON DELETE RESTRICT); enum columns with `$table->enum_check()`. Every tenant model uses `BelongsToSchool`, carries `#[Classified(...)]` and has a factory; Master and Config models use `Auditable`. The guard rails in `tests/GuardRails` pass untouched; never loosen one (adding a row to a pinned list for a new permission, pair or setting is not loosening).
- **Module boundaries (owner, 2026-12-13; Part 1 S46, S47).** `Platform\` imports nothing from `Modules\`. The core tier stays exactly `['school', 'people']`; their `Models\` and root enums are the only classes of another module read directly, and only by a module that declares them. Every other cross-module use goes through the providing module's `Contracts\` (interfaces bound in its provider, plain DTOs or arrays) or `Events\`. Fees is a feature (switchable) module: its API routes carry `module:fees` after `school`. `Overview` is a feature module with no switch (always on, no `module:`): it uses `School\Contracts\SchoolCalendar`, `Attendance\Contracts\RollCallStatus` and `RollCallTakers` (Part 1) and, from G2, `Leave\Contracts\StaffToday` and `LeaveApprovals` (Part 2). **The pattern for G1 to G3:** a controller or resource under `Overview\Http` names only Overview's own classes, Platform, and School's and People's models and root enums (`ArchitectureRules::thinEntryPoints`; a contract is not exempt there); for each feed one Overview class outside `Http` (`Queries\TodayBoard`, `Queries\StaffTodayFeed`, `Queries\LeaveRequestFeed`, `Actions\RemindRollCall`, `Actions\DecideLeaveRequest`) calls the other module's contract and returns Overview's own plain arrays. Raw queries live in `Platform` or a `Queries` directory. Every queued class extends `SchoolJob` or `PlatformJob`.
- **API conventions (Part 1, ARCH §7).** School routes are `/api/v1/schools/{school}/...` under `auth:sanctum` and `school`, each with `->can('<permission>')`; creates take a client `id` (`CreatesWithClientId`); state-changing non-create POSTs carry the `idempotent` middleware; lists use `CursorPage::respond(..., newestFirst: true)` where newest first; errors are `Problem` with a code in `ProblemCodes::ALL` and its `detail` in `lang/en.json`; Scramble annotations as Part 1 A5 says; every API task runs `php artisan api:openapi` and commits `docs/api/openapi-v1.json`.
- **Money in the API** is a string of ngultrum with two decimals, `Money::formatPlain()` (`"14000.00"`), never a float or a chhetrum integer; amounts sent are read with `Money::parse` (P6).
- **Push privacy.** A push carries only `type`, `school_id` and `record_id` (Part 1 A7 does it); no inbox title or email subject names an amount or a child where the spec forbids it on a locked screen: email subjects are fixed lines naming no child (Part 1 S14).
- **A confirmed claim posts exactly as a web payment.** Confirming calls `RecordPayment::handle()` and nothing else that posts; no copy of its rules (receipt numbering, journal, duplicate check, allocation, advance, posting date) is written anywhere in this plan.
- **Dev database.** Additive only: `cd backend && php artisan migrate --database=pgsql_owner`. Never `migrate:fresh`, `db:wipe` or a rollback against `sms`; never touch `sms_demo` or the :8001 server. Never run `boost:install` or `boost:update`.
- **Worktree and test database.** Built in its own git worktree beside Part 2. Every shell that runs tests exports `TEST_DB_NAME=sms_test_fees` (Part 1 A1; created once with `TEST_DB_NAME=sms_test_fees bin/setup-db.sh`). Part 1's note gives `sms_test_b` to Part 2's builder. Both worktrees migrate the one dev database `sms`, which is safe (`migrate` runs only pending files; `SyncRolePermissions` only adds); each worktree's `migrate:status` then lists the other part's migrations as ran with no file. That is expected: never "repair" it (Part 1 S59, P44).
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
| N10 | `ArchitectureRules::decisionsWithoutGuard` fails any class that writes `decided_by_user_id` without referencing `ApprovalGuard` (detector `SourceFile::decisionWrites`). A claim is checked by accounts, not approved by a maker-checker pair, and its Actions use their own rule (`fees.claim.verify`, not the sender). | The claim's columns are `checked_by_user_id` and `checked_at`, not `decided_*`; no new money control pair, `MoneyControlsTest` stays at 14 (P39). | Low. |
| N11 | `ArchitectureRules::thinEntryPoints` lets an `Http` file name no class of another module but a declared core module's models and root enums, and `moduleImports` gives no access to another module's `Queries\`. Overview's controllers would otherwise name `RollCallStatus`, `StaffToday` or `LeaveRequestView`. | Overview's Queries and Actions wrap each contract and return Overview's own arrays; controllers and resources use only those (P38). Part 1 exports `Attendance\Contracts\RollCallStatus` and `RollCallTakers`, not its query classes. | None. |
| N12 | `PermissionRegistry::NOT_OFFERED` keeps a parent's or student's permission off the staff Roles screen; `fees.child.view` and `fees.claim.create` are parent permissions. | F1 adds both to `NOT_OFFERED` (P40). | None. |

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
  app/Platform/Authorization/PermissionRegistry.php (NOT_OFFERED += fees.child.view, fees.claim.create)    (F1)
  app/Modules/Overview/                       (tier feature, no switch; F1 skeleton, G1 to G3)
    module.php, OverviewServiceProvider.php, OverviewPermission.php, Routes/api_v1.php
    Models/RollCallReminder.php + factory, migration 2027_01_20_000003
    Queries/{TodayBoard.php, StaffTodayFeed.php, LeaveRequestFeed.php}, Actions/{RemindRollCall.php, DecideLeaveRequest.php}   (G1, G2, G3)
    Http/Api/V1/{TodayController, ApprovalsController, LeaveRequestsController}.php + Resources/*   (Overview classes only)
  tests/Support/Money/Operations.php ("confirm a payment claim")                                   (F5)
  lang/en.json
docs/api/openapi-v1.json (regenerated)
docs/ARCHITECTURE.md (§7, §8.1, §8.3), docs/HANDOFF.md, docs/ROADMAP.md                          (G4)
```

## Data model

| Table (task) | Class | Columns (beyond `tenant()`) | Constraints |
|---|---|---|---|
| `fee_payment_claims` (F4) | Master, `Auditable` (`fees.claim.sent`, `.confirmed`, `.rejected`); `freezeRows()` once `status <> 'waiting'` | `id` = client uuid; `student_id` → students; `sent_by_guardian_id` → guardians; `amount` money positive; `method` enum (`mbob`, `mpay`; the `PaymentMethod` values, CHECK `method in ('mbob','mpay')`); `journal_number` text (as typed, trimmed, max 40); `journal_key` text (`BankRefKey::normalise`); `paid_on` date; `screenshot_file_id` → files; `note` text null (max 500); `status` enum `ClaimStatus` (`waiting`, `confirmed`, `rejected`); `sent_at` timestamptz; `checked_by_user_id` → users null; `checked_at` null (not `decided_*`: a check, not an approval, N10, P39); `fee_payment_id` → fee_payments null; `reject_reason` text null | partial unique `fee_payment_claims_waiting_journal_once` (school_id, journal_key) where status = 'waiting'; unique (school_id, fee_payment_id); CHECK `(status = 'confirmed') = (fee_payment_id is not null)`; CHECK `(status = 'rejected') = (reject_reason is not null)`; CHECK `(status = 'waiting') = (checked_at is null) and (checked_at is null) = (checked_by_user_id is null)`; index (school_id, status, sent_at); index (school_id, student_id, id desc) |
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
- Modify: `app/Modules/Fees/module.php`, `app/Modules/Fees/FeesPermission.php`, `app/Platform/Authorization/PermissionRegistry.php` (`NOT_OFFERED` += `fees.child.view`, `fees.claim.create`, P40), `app/Platform/Http/ProblemCodes.php`, `lang/en.json`, `tests/Platform/Authorization/PermissionRegistryTest.php` (pinned map). No test pins module keys; `tests/GuardRails/ArchitectureTest.php`'s core-tier pin stays `['people', 'school']` untouched, since Overview is `tier 'feature'` (P37).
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
  - Overview manifest: `key 'overview'`, `tier 'feature'` with no `switch` key (always on, no `module:` on its routes, P37), `dependsOn ['school', 'people', 'attendance']` (G2 adds `'leave'`, P42), permissions above with labels, no nav.
  - Problem codes (constants in `ProblemCodes` and `ALL`, detail in `lang/en.json`): `fees.duplicate_journal_number` (409; extra `first_used_on`), `fees.receipt_shared` (409), `fees.receipt_voided` (409), `fees.receipt_not_ready` (503), `overview.not_a_school_day` (409), `overview.nothing_to_remind` (409).
  - `lang/en.json`: every permission label, problem detail and setting label; the Roles-screen group label `settings.roles.group.overview` "Principal's overview" (`RolesScreenTest` requires one for every module that declares a permission, P41); the notices (from `core/store.dart`): `fees.notice.claim_confirmed.title` "Payment confirmed", `.body` "{amount} for {name} is confirmed. Receipt {receipt}.", `.subject` "Payment confirmed"; `fees.notice.claim_rejected.title` "Payment proof not matched", `.body` "Accounts could not match {amount} (journal {journal}) for {name}: {reason} Check the journal number and send it again, or call accounts.", `.subject` "Payment proof not matched"; `fees.notice.overdue.title` "Fees overdue for {first_name}", `.body` "Fees of {amount} for {first_name} are overdue since {date}. Pay in mBoB or MPay, then send the proof in the app.", `.subject` "Fees overdue"; `overview.notice.roll_call.title` "Roll call not taken yet", `.body` "{sections} has no roll call for {date}. Please take it now. Reminder from {name}."

- [ ] **Step 1: Write the failing tests.**

```php
it('declares part 3\'s permissions with their default grants');            // the table, via PermissionRegistry::allows
it('registers the four new notification types with their channels and keeps fees.overdue_reminder on sms');
it('declares the claim account settings and the reminder channel with app as the default');
it('registers the overview module as a feature module with no switch, depending on attendance');   // isSwitchable() false; core tier still people, school
it('labels every new permission, problem code, setting and notice in lang/en.json, and the overview Roles-screen group');
it('never offers fees.child.view or fees.claim.create on a staff role');    // NOT_OFFERED; RoleRules hides them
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
it('freezes a claim once it is checked');                                          // the app role cannot change a rejected row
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
    1. `AccessContext::require(FeesPermission::CLAIM_VERIFY)`; the caller's bound guardian ids must not include `sent_by_guardian_id` (`form|fees.claim.own`: a claim you sent is checked by someone else).
    2. `Transactions::run` (a savepoint inside any caller's): the claim row `lockForUpdate()` first (lock order step 0, before `RecordPayment`'s); not `waiting` → `FieldError('form', 'fees.claim.not_waiting')` (confirming is on the web only; the queue screen shows it).
    3. `RecordPayment::handle(new RecordPaymentInput(id: (string) Str::uuid7(), receivedOn: $claim->paid_on, method: $claim->method, depositAccountId: $depositAccountId, bankRef: $claim->journal_number, payerName: null, note: null, lines: [new PaymentLineInput($claim->student_id, $claim->amount)], postOnToday: $postOnToday))`: one line, no manual split, so the oldest dues are settled first and the rest held as advance; every refusal of `RecordPayment` (closed month, duplicate per account, switch-over, fees not started, account kind) passes up unchanged and the claim stays waiting. `RecordPaymentInput::$id` is a `string` under `strict_types`, hence the cast. A fresh id per attempt means `FormId` gives a retried confirm no replay protection: only the claim's row lock and its `waiting` check stop a second payment (P18).
    4. The claim: `status` confirmed, `fee_payment_id`, `checked_by_user_id`, `checked_at`; audited `fees.claim.confirmed`. No class of this plan writes `decided_by_user_id` (N10).
    5. Each guardian of `familyOf($claim->student_id)` (kind `guardian` only, P22): `notify('fees.claim_confirmed', $to, new AppNotice(title, body, 'fees.claim', $claim->id, $claim->student_id, subject))`.
    After commit the caller stores the receipt (`RenderReceipt::handle`), as the web form does.
  - `RejectPaymentClaim::handle(FeePaymentClaim $claim, string $reason): void`: `fees.claim.verify`; not one's own (`fees.claim.own`); reason required, 3 to 500 characters (`reason|fees.claim.reason_required`, P36); the claim locked, waiting only; `status` rejected, `reject_reason`, `checked_by_user_id`, `checked_at`; audited `fees.claim.rejected`; the guardians told (`fees.claim_rejected`). The journal number is free again (the waiting index no longer holds it).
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
it('records who checked the claim and when in checked_by_user_id and checked_at');   // decisionsWithoutGuard stays green
it('refuses a clerk who sent the claim as a parent');
it('refuses a holder of fees.claim.verify without fees.payment.record');
it('tells every current guardian, and not the student, in the inbox, by push and by email');
it('writes only an inbox row for a guardian with no email and no login');          // Review Focus 5
it('keeps the claim confirmed and frees its number when its payment is voided');
// RejectPaymentClaimTest
it('rejects with a reason, tells the guardians and frees the journal number');
it('refuses an empty reason, a checked claim and the sender\'s own claim');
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
  - `ClaimQueue::waiting(): Builder<FeePaymentClaim>` oldest sent first; `::checked(ClaimStatus $status): Builder` newest `checked_at` first. Both with student, section, sender and payment loaded.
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
- Consumes (Part 1's names exactly, never Attendance's tables or `Queries\`): `App\Modules\School\Contracts\SchoolCalendar::isSchoolDay`, `App\Modules\Attendance\Contracts\RollCallStatus` (`missingOn`, `forDay`, `studentCounts`) and its DTO `SectionRollCall`, `App\Modules\Attendance\Contracts\RollCallTakers::takerOf`, School's `Section` and People's `Staff` models (core) for labels and names, `Audiences::staff`, `Notifier::notify`, `ApprovalQueues::items`, `SchoolClock::today`.
- Produces:
  - `Overview\Queries\TodayBoard` (current school; the only Overview class that names the Attendance and School contracts for today; returns plain arrays):
    - `students(CarbonImmutable $date): array{present: int, absent: int, leave: int, sections_without_roll_call: int}`: `RollCallStatus::studentCounts($date)` plus `count(missingOn($date))` (`left_early` is not a morning status, Part 1 S44).
    - `rollCall(CarbonImmutable $date): list<array{section_id: string, label: string, taker_staff_id: ?string, taker_name: ?string, taken: bool, taken_at: ?CarbonImmutable, taken_by_name: ?string, reminded_at: ?CarbonImmutable}>`: `RollCallStatus::forDay($date)` in its order, with the section label, the names of `takerStaffId` and `takenByStaffId`, and Overview's own `roll_call_reminders` row.
    - `isSchoolDay(CarbonImmutable $date): bool` (through `SchoolCalendar`, so the controller names no contract).
  - `GET schools/{school}/overview/today` (`can:overview.today.view`): `{"date","school_day": bool,"students": {...},"roll_call": [...],"can_remind": bool,"staff": null,"approvals_waiting": int,"links": {"attendance_reports": url,"approvals": url}}`. `school_day` false: `roll_call` empty, `can_remind` false. `can_remind`: some missing section was not reminded today and has a taker who is not the caller. `staff` stays `null` until G2. `links` are the web addresses of `attendance.reports` and the approvals inbox (P28). No fee figures. The school-wide attendance reports in the app are Part 1's `attendance/reports/*` routes (the principal holds `attendance.reports.view_all`); this plan adds no report route, only these links.
  - `RemindRollCall::handle(): array{sections: list<string>, takers: int}` (`overview.roll_call.remind`; P29): refuses `overview.not_a_school_day` on a closed day; takes the section ids of `RollCallStatus::missingOn(today)` with no `roll_call_reminders` row today and a taker (`RollCallTakers::takerOf($sectionId, today)`) other than the caller; refuses `overview.nothing_to_remind` when none; inserts a row per section (on conflict do nothing, so two taps remind once); one notice per taker (`overview.roll_call_reminder`, `AppNotice(title, body naming their sections and the caller, 'attendance.roll_call', $firstSectionId)`).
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
it('reads attendance only through Part 1\'s contracts');                   // ArchitectureTest green: no Attendance Queries or Models named in Overview; no contract named under Overview\Http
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
- Create: `app/Modules/Overview/Queries/StaffTodayFeed.php`.
- Modify: `app/Modules/Overview/module.php` (`dependsOn` += `'leave'`: Leave is an always-on feature module, Part 2 T48, so the dependency is unconditional, P42), `OverviewServiceProvider.php` only if the feed needs a binding (it does not by default), `Http/Api/V1/TodayController.php`, `Http/Api/V1/Resources/TodayResource.php`, `docs/api/openapi-v1.json`.
- Test: `tests/Modules/Overview/StaffTodayTest.php`.

**Interfaces:**
- Consumes: `App\Modules\Leave\Contracts\StaffToday::on()`, `StaffTodayView`, `StaffTodayRow` (Needs from Part 2, item 1), only inside `StaffTodayFeed`.
- Produces:
  - `Overview\Queries\StaffTodayFeed::on(CarbonImmutable $date): array{present: list<array{staff_id: string, name: string, position: ?string, checked_in_at: ?CarbonImmutable, marked_by_office: bool}>, on_leave: list<array{staff_id: string, name: string, position: ?string, leave_type: ?string, until: ?CarbonImmutable}>, not_marked: list<array{staff_id: string, name: string, position: ?string}>, absent: list<array{staff_id: string, name: string, position: ?string, marked_by_office: bool}>}`: maps the view's four lists to Overview's arrays. `TodayController` uses it and names no Leave class.
  - `staff` in the today answer: `{"present": [...], "on_leave": [...], "not_marked": [...], "absent": [...]}` with the fields above (`absent` is Part 2's added list, T45, shown because the office can mark it).

- [ ] **Step 1: Write the failing tests.**

```php
it('lists staff present with check-in time, on leave with type and last day, and not marked');
it('shows an office mark as such');
it('counts a staff member on approved leave today as on leave, not as not marked');
it('lists a staff member the office marked absent under absent');
```

- [ ] **Step 2: Run** `cd backend && composer test -- tests/Modules/Overview/StaffTodayTest.php`. Expected: FAIL. **Step 3: Implement**, regenerate the OpenAPI file. **Step 4: Light gates**, then commit `feat(overview): staff present, on leave and not marked in the principal's today`.

---

### Task G3: staff leave approvals in the app (needs Part 2)

**Per-task review:** no (Part 2's decide Action, which moves leave balances, is reviewed in Part 2; this task only calls it). **Side by side:** with G2 (see G2).

**Starts after:** as G2.

**Files:**
- Create: `app/Modules/Overview/Queries/LeaveRequestFeed.php`, `app/Modules/Overview/Actions/DecideLeaveRequest.php`, `app/Modules/Overview/Http/Api/V1/LeaveRequestsController.php`, `Http/Api/V1/Resources/LeaveRequestResource.php`.
- Modify: `app/Modules/Overview/Routes/api_v1.php`, `Http/Api/V1/ApprovalsController.php`, `Http/Api/V1/TodayController.php` (`approvals_waiting`), `docs/api/openapi-v1.json`, `lang/en.json`.
- Test: `tests/Modules/Overview/LeaveApprovalsApiTest.php`.

**Interfaces:**
- Consumes: `App\Modules\Leave\Contracts\LeaveApprovals` and `LeaveRequestView` (Needs from Part 2, item 2), only inside `LeaveRequestFeed` and `DecideLeaveRequest`; the permission `leave.request.decide`.
- Produces:
  - `Overview\Queries\LeaveRequestFeed`: `waiting(): list<array<string, mixed>>`, `decided(int $limit): list<array<string, mixed>>`, `find(string $requestId): ?array<string, mixed>`, `waitingCount(): int`, `queueKey(): ?string`. Each row is Overview's own array with the keys of `LeaveRequestResource` below, mapped from `LeaveRequestView` (typed in the class docblock as an array shape).
  - `Overview\Actions\DecideLeaveRequest::handle(string $requestId, bool $approve, ?string $note): array<string, mixed>`: calls `LeaveApprovals::decide` (Part 2's Action does the permission check, refusals, ledger, today's mark and the notice) and returns the row as `LeaveRequestFeed` maps it. The controllers and `LeaveRequestResource` take these arrays and never name a Leave class.
  - `GET schools/{school}/overview/leave-requests?status=waiting|decided` (`can:leave.request.decide`): `{"data": [LeaveRequestResource], "meta": {"next_cursor": null}}`; waiting all, oldest first day first; decided the last 50, newest decision first (P31).
  - `GET .../leave-requests/{request}` → one `LeaveRequestResource`: `{"id","staff_id","staff_name","position","leave_type","first_day","last_day","half_day","days","reason","asked_at","status","decided_by","decided_at","decision_note","balance": {"entitled","used","waiting","left_if_approved"},"also_on_leave": [names]}`; 404 when `find()` is null.
  - `POST .../{request}/approve` (`idempotent`, body `note` optional, max 500) and `POST .../{request}/reject` (`idempotent`, `note` required, 3 to 500, as the prototype's reject sheet) → the resource after `DecideLeaveRequest::handle()`; Part 2's refusals pass through with their own codes.
  - `/overview/approvals`: `leave_requests` = `{"waiting": LeaveRequestFeed::waitingCount()}`; `queues` without the key `LeaveRequestFeed::queueKey()` when not null; `/overview/today`'s `approvals_waiting` adds the waiting leave count.

- [ ] **Step 1: Write the failing tests.**

```php
it('lists waiting leave requests with balance and who else is on leave those days');
it('approves with an optional note and rejects only with one; the staff member is told');   // through Part 2's Action
it('replays an approve sent twice with the same Idempotency-Key');
it('passes up Part 2\'s refusal of a request no longer waiting');
it('refuses a user without leave.request.decide and never lists their own request');
it('counts waiting leave in the approvals summary and today, and drops Part 2\'s own queue from the list');
it('names no Leave class under Overview\\Http');                          // ArchitectureTest thinEntryPoints stays green (P38)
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

Part 2 creates these files; Part 3 never creates them. G2 and G3 use them by exactly these names, which are Part 2's (its N2 and T49, its "Interfaces for Part 3"); Leave is a feature module, so these `Contracts\` names are all Part 3 may import from it, and only from `StaffTodayFeed`, `LeaveRequestFeed` and `DecideLeaveRequest` (P38).

1. **Staff today** for G2: `App\Modules\Leave\Contracts\StaffToday` (interface, bound by Part 2 to `Leave\Support\StaffTodayFromDays`):
   - `on(CarbonImmutable $date): StaffTodayView`, current school, not-archived staff who had joined by the date, school days as `SchoolCalendar` says.
   - `final readonly class StaffTodayView { /** @param list<StaffTodayRow> $present @param list<StaffTodayRow> $onLeave @param list<StaffTodayRow> $notMarked @param list<StaffTodayRow> $absent */ __construct(public array $present, public array $onLeave, public array $notMarked, public array $absent = []) }` with `counts(): array{present: int, on_leave: int, absent: int, not_marked: int}` (Part 2 T45 adds the trailing `absent` list).
   - `final readonly class StaffTodayRow { __construct(public string $staffId, public string $name, public ?string $position, public ?CarbonImmutable $checkedInAt, public bool $markedByOffice, public ?string $leaveTypeName, public ?CarbonImmutable $leaveUntil) }`. A person checked in (or marked present) is in `present`, even on a day of approved leave; otherwise approved leave covering the date (or an office leave mark) puts them in `onLeave`; otherwise an office absent mark puts them in `absent`; otherwise `notMarked` on a school day (Part 2 T32; spec: approving leave that covers today sets today's mark to on leave unless already checked in).
2. **Leave approvals** for G3: `App\Modules\Leave\Contracts\LeaveApprovals` (interface, bound by Part 2 to `Leave\Support\LeaveApprovalsService`):
   - `waiting(): list<LeaveRequestView>`: requests the current user may decide (`leave.request.decide`), never their own, oldest first day first.
   - `decided(int $limit): list<LeaveRequestView>`: newest decision first.
   - `find(string $requestId): ?LeaveRequestView`: null when not in this school.
   - `decide(string $requestId, bool $approve, ?string $note): LeaveRequestView`: runs Part 2's own decide Action (its permission check, its refusals with its own problem codes, the balance ledger, today's mark, telling the staff member).
   - `queueKey(): ?string`: the key of the `ApprovalQueue` Part 2 registers for leave, or null.
   - `final readonly class LeaveRequestView { __construct(public string $id, public string $staffId, public string $staffName, public ?string $position, public string $leaveTypeName, public CarbonImmutable $firstDay, public CarbonImmutable $lastDay, public bool $halfDay, public string $days, public string $reason, public CarbonImmutable $askedAt, public string $status, public ?string $decidedByName, public ?CarbonImmutable $decidedAt, public ?string $decisionNote, public string $entitled, public string $used, public string $waiting, public string $leftIfApproved, public array $alsoOnLeave) }` (`days` and the balance figures as decimal strings such as `"1.5"`; `status` `waiting`, `approved`, `rejected` or `cancelled`; `alsoOnLeave` a `list<string>` of names).
   - The permission `leave.request.decide` registered in Part 2's manifest (N7).
3. **Roll-call taker on leave**: Part 2's edit of `RollCallTaker::isAway` (Part 1's seam). G1 calls Part 1's `Attendance\Contracts\RollCallTakers::takerOf`, backed by `RollCallTaker`, and needs nothing more; after Part 2, a reminder goes to whoever stands in.

## Shared files with Part 2

Part 2 and Part 3 are built side by side in two worktrees. This table and Part 2's "Shared files with Part 3" list the same rows (every path either plan names under Create or Modify outside its own module, intersected on 2026-12-13); a row one part only touches is kept so the later builder knows it needs no merge. Paths are under `backend/` unless they start with `docs/`.

| File | Part 2 changes (task) | Part 3 changes (task) | Merge rule |
|---|---|---|---|
| `lang/en.json` | new keys only (every task) | new keys only (every task) | union of keys (Part 1 S40); a key both add with different text is settled by reading both screens |
| `docs/api/openapi-v1.json` | regenerated (L3, L4, D3) | regenerated (F3, F4, G1 to G4) | regenerated with `php artisan api:openapi` after rebasing, never hand-merged (S40) |
| `app/Platform/Http/ProblemCodes.php` | constants and `ALL` (P1) | constants and `ALL` (F1) | union of constants and of `ALL` |
| `app/Platform/Authorization/PermissionRegistry.php` | `EVERY_STAFF_ROLE` += two keys (P1); `PLATFORM_GRANTS['school_admin']` += `APPROVALS_VIEW` (L5) | `NOT_OFFERED` += `fees.child.view`, `fees.claim.create` (F1) | union of list items per constant |
| `tests/Platform/Authorization/PermissionRegistryTest.php` | the pinned role map (P1, L5) | the pinned role map (F1) | union per role, sorted |
| `tests/GuardRails/ScreenPermissionsTest.php` | pinned screens and forms (P2 to P4, L1, L2, L5, D1) | pinned rows (F6) | union of rows |
| `tests/Support/MutationScope.php` | `App\Modules\Leave\Ledger`, `Support` (L1, L2) | the claim classes if not covered (F5), `App\Modules\Overview\Actions` (phase G end) | union of namespaces |
| `tests/GuardRails/ArchitectureTest.php` | the one-ledger-writer test and canary (L2) | none | keep Part 2's blocks; the core-tier pin (`['people', 'school']`) is edited by neither part (P37) |
| `tests/Support/ArchitectureRules.php` | `leaveLedgerWriters()` (L2) | none | keep Part 2's method |
| `tests/Platform/Settings/RolesScreenTest.php` | none (`settings.roles.group.leave` is a `lang/en.json` key) | none (`settings.roles.group.overview`, P41) | none |
| `routes/console.php` | two schedules (P5, L2) | none | keep Part 2's lines |
| `routes/api.php` | none | the signed app file route (F2) | keep Part 3's line |
| `bootstrap/app.php` | none | alias `school.signed` and its priority (F2) | keep Part 3's lines (one `alias()` call holds them all) |
| `app/Modules/People/**` (manifest and profile files) | P1 to P5 | none | keep Part 2's |
| `app/Modules/Attendance/module.php` | `dependsOn` += `'leave'` (D2) | none (P34) | keep Part 2's |
| `app/Modules/Attendance/Queries/RollCallTaker.php`, `tests/Modules/Attendance/RollCallTakerTest.php` | `isAway`'s body, new rows (D2) | none (G1 uses the `RollCallTakers` contract) | keep Part 2's |
| `app/Modules/Fees/**`, `tests/Support/Money/Operations.php` | none | F1 to F7 | keep Part 3's |
| `app/Modules/Overview/module.php` | none | created (F1); `dependsOn` += `'leave'` (G2) | keep Part 3's; G2 is built only after Part 2 is on `main` |
| `app/Platform/Ui/NavItem.php`, navigation | none (T38) | none (the claims entry joins the existing `fees` group) | none |
| `docs/ARCHITECTURE.md`, `docs/HANDOFF.md`, `docs/ROADMAP.md` | D3 | G4 | by hand, each part's paragraphs kept |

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
| P27 | The principal's API is a new module `Overview` (always on, P37); it reaches Attendance and Part 2's Leave only through their contracts (P38). | Low. |
| P28 | Today shows students and roll calls (and staff from G2); no fee figures, although the prototype has them (the spec's list has none); it links the web attendance reports and approvals. | Low: a Fees contract adds them later. |
| P29 | A section is reminded at most once a day (`roll_call_reminders`); one notice per taker listing their sections; never to the person reminding; the button opens again for a section newly missing (prototype). | Low. |
| P30 | The approvals summary uses `approvals.view` and the existing approval queues with their web addresses; staff leave is listed natively from G3, and Part 2's own leave queue is left out of the list. | Low. |
| P31 | The leave lists in the app are not paged (all waiting; the last 50 decided), since the contract returns plain values; the cursor envelope is kept with `next_cursor` null. | Low: a very large school pages later. |
| P32 | F5 gets a per-task review, with F4's journal rule in its scope; F7 does not (no amounts or postings change); G3 does not (Part 2's decide Action is reviewed in Part 2). | Time only. |
| P33 | Part 2 creates the `StaffToday` and `LeaveApprovals` contracts under exactly the names in "Needs from Part 2", which are Part 2's own (its T49). | None. |
| P34 | The roll-call reminder is Overview's own notification type, so this plan edits no Attendance file. | None. |
| P35 | A claim is a Master row, audited, frozen once checked (confirmed or rejected). | None. |
| P36 | A rejection reason is required (3 to 500 characters) and shown to the parent; a leave rejection needs a note too, an approval does not (prototype). | Low. |
| P37 | Owner's decision, 2026-12-13 (Part 1 S46): the core tier stays School and People. `Overview` is `tier 'feature'` with no `switch` (always on, no `module:` on its routes, never on the module switch screen). `ArchitectureTest`'s core-tier pin is not edited by this plan. | Low: making it switchable later is a manifest `switch` plus `module:` on its routes. |
| P38 | Overview's controllers and resources name only Overview's own classes, Platform, and School's and People's models and root enums. One Overview class per feed wraps the other module's contract and returns Overview's own arrays: `Queries\TodayBoard` (School's `SchoolCalendar`, Attendance's `RollCallStatus` and `RollCallTakers`), `Actions\RemindRollCall`, `Queries\StaffTodayFeed` (Leave's `StaffToday`), `Queries\LeaveRequestFeed` and `Actions\DecideLeaveRequest` (Leave's `LeaveApprovals`). | Low: one mapping class per feed. |
| P39 | A payment claim records `checked_by_user_id` and `checked_at`, not `decided_by_user_id` and `decided_at`: it is a verification by accounts, not a maker-checker approval, so it needs no `ApprovalGuard` (`decisionsWithoutGuard`), no `Approvable` queue and no new money control pair (`MoneyControlsTest` stays 14). Why that is sound: confirming posts through `RecordPayment`, which on the web form already needs only `fees.payment.record` and no approval, so the claim adds evidence and removes no check; confirming needs `fees.claim.verify` and `fees.payment.record`; the maker is the parent, and a staff member bound to the sending guardian is refused (`fees.claim.own`); the row is frozen once checked and audited; the existing money control pair `fees.payment.record` and `fees.payment.void` still covers it; F5 keeps its per-task review and money property. The Fable check's other option (an `Approvable` claim with its own queue) was not taken; what is given up is claims in the approvals inbox. | Low: if the owner later wants claims in the approvals inbox, the claim becomes `Approvable` and the columns are renamed. |
| P40 | `fees.child.view` and `fees.claim.create` join `PermissionRegistry::NOT_OFFERED`, so the staff Roles screen never offers them. | None. |
| P41 | Overview's Roles-screen group label is `settings.roles.group.overview` "Principal's overview". | None. |
| P42 | G2 adds `'leave'` to Overview's `dependsOn` unconditionally, since Leave is always on (Part 2 T48); `staff` in today is never null once G2 lands. | None. |
| P43 | `ConfirmPaymentClaim` passes `(string) Str::uuid7()` as the payment id; a retried confirm is stopped by the claim's row lock and `waiting` check, not by `FormId` (P18). | None. |
| P44 | Both worktrees migrate the one dev database; each worktree's `migrate:status` shows the other's migrations with no file, which is expected and never repaired (Part 1 S59). | None. |

### Rulings made during the build, for the owner

Taken from the working ledger (`progress.md`) and the task and phase reports in `.superpowers/sdd/2026-12-12-stage-2-part-3-fees-principal/` (the folder named at the top of this Ledger has no `-fees-principal`; this is the real one). Every number from P45 to P150 was found once: none is missing and none is used twice. Rows marked **Owner** are the ones the owner must confirm or answer; the rest are recorded for the owner's end read. Commit hashes in the minors table are the ones on the rebased branch `stage2-fees`.

| # | Ruling | Cost if wrong |
|---|--------|---------------|
| P45 | Notice texts use Laravel's `:placeholder` form (`:amount`, `:name`, `:receipt`, `:journal`, `:reason`, `:first_name`, `:date`, `:sections`), not the brief's `{amount}`, since `__()` fills only `:x`. | Low: renaming placeholders in 4 strings. |
| P46 | Setting labels are keyed `settings.fees.label.<setting key>`; the permission labels and problem details were written by the builder (the brief gave no text). | Low: a key renamed or a line reworded. |
| P47 | The claim and overdue notices keep the brief's keys (`fees.notice.overdue.*`, `overview.notice.roll_call.*`), not Part 1's `<module>.notice.<type>` pattern. | None now; a later generic guard needs two exceptions. |
| P48 | The new default `fees.reminders.channel = app` changed nothing until F7 read it. | None. |
| P49 | The signed file route is left out of the API description (`#[ExcludeRouteFromDocs]`); `OpenApiCompletenessTest` skips exactly the route `platform.files.app`. | Low: the app builder finds the link's shape in ARCHITECTURE §7 and `FileStore::appUrl`. |
| P50 | **Owner** (Phase F owner item 7). `ValidateSignature` goes ahead of `SetSignedSchool` in the middleware priority, so an unsigned link is 403 before any school is looked up; on the staff download route `signed` now also runs before binding and `can:` (stricter). | Low: a tampered link answers 403, not 404. Go-live: the proxy and `APP_URL` must be right or every signature fails. |
| P51 | `ChildGuard` uses `GuardianStudent::current()` (link not ended), not `currentChild()` (which also needs an active student). See P60. | Low: a one-word change. |
| P52 | Four due words only (`paid`, `due`, `part_paid`, `overdue`); not yet due counts as `due`; nothing owed counts as `paid`, a write-off or full concession included; `amount` is the charge less cancellations. | Low: the app may show "paid" for a write-off; adding words is additive. |
| P53 | A due's `head` is the fee head's name. | None. |
| P54 | "This year" is the charge's enrolment in `AcademicYear::current()`; with no current year only charges still owed show; a charge of any other year still owed always shows. | Low. |
| P55 | The payments list is ordered by payment line id (when recorded), not by `received_on`. | Low: a late entry with an old bank date sorts by entry. |
| P56 | `covers_other_children` is true for any other student on the payment, a sibling included; `receipt_available` is the receipt rule itself. | None. |
| P57 | A receipt that cannot be stored now answers 503 `fees.receipt_not_ready` (no job queued from the app); voided while rendering is 409 `fees.receipt_voided`; `expires_at` is read from the link. | Low. |
| P58 | The parent fees routes run `can:fees.child.view` before `module:fees` (as `RouteAuthorisationTest` requires). | None. |
| P59 | The route walkers give a walker-made payment a line for the path's child (`RouteWalker::payForPathChild`); refusal probes untouched. | None. |
| P60 | **Owner** (controller, on P51). Fees keep `GuardianStudent::current()`: a parent still sees and can pay a child who has left, unlike Part 1's S261 for attendance, leave and discipline. | Low: a leaver's parent sees fee history the owner wanted hidden; one word to switch. |
| P61 | `Problem` gains an optional trailing `replace` argument so a detail can name the date (`fees.duplicate_journal_number` "was already used on :date"); Part 2's T61 made the same change. | Low: additive. |
| P62 | The create's audit event is `fees.claim.created` (Auditable's fixed verb), not `fees.claim.sent`. | Low: a rename. |
| P63 | Two refusals the brief did not name: a bad `paid_on` is `fees.claim.paid_on_invalid`, a note over 500 is `fees.claim.note_too_long`; with no switch-over date set, every day is `paid_before_books`. | Low. |
| P64 | The journal number is trimmed, at most 40 characters as typed, and its `BankRefKey` must be 5 to 12 ASCII digits (a DB CHECK mirrors it), so `MB-12345` is refused. | Low: a bank format with letters (see N2 below). |
| P65 | The create runs in one transaction, so a refusal after the upload leaves no `files` row (the stored object may stay); a race that finds the number free again lets the unique violation stand as a 500. | Very low: a retry succeeds. |
| P66 | On another school's path a parent with no role there gets 403 from `can:` before ChildGuard runs. | None. |
| P67 | The claims list is ordered by the phone's id (UUIDv7), not `sent_at`. | Low: a phone with a wrong clock lists out of order, within its own family's list. |
| P68 | `SendPaymentClaim::fill` refuses on its own with 404 when the caller has no current link to the student, besides ChildGuard. | None. |
| P69 | The note is checked after the screenshot is required but before it is stored. | None. |
| P70 | `method` is checked against the whole `PaymentMethod` plus a CHECK `method_from_the_app` (mbob, mpay); `PaymentMethod` is untouched. | None. |
| P71 | The race test calls `ClaimsController::store` directly on the race connection; `FeeRace::purge` also clears claims and files. | Low. |
| P72 | The claim POST is documented as `multipart/form-data` with `screenshot` as binary. | None. |
| P73 | Under `fees.claim.own`, a claim is the clerk's own when the sender is among the clerk's guardian ids or the clerk's login is bound to that guardian at all, so an ended link still counts. | Low: a clerk who was once that guardian is refused; another clerk checks it. |
| P74 | The shared confirm and reject logic lives in a new `Fees/Support/ClaimCheck.php`. | None. |
| P75 | Two tests beyond the brief: the receiving-account default cases and the lock order (the claim row first). | None. |
| P76 | The reject reason is trimmed and checked before the transaction, 3 to 500 characters, one key for too short and too long; the own-claim check runs first. | Low: one message for a reason over 500. |
| P77 | MutationScope gained the three F5 files, not the whole Fees Actions namespace (widened later by Phase F minors 3 and 4). | Low. |
| P78 | The fixed money property seeds became 36, 247, 293 and 295 (a survey of seeds 1 to 320). | Low: only which seeds run by default. |
| P79 | Seed 252 failed in `CancelCharge::rework` with plain `RecordPayment` too, so it was not an F5 bug; it was fixed on `main` as its own money task (0831114a, rulings M1 to M7 there). | Medium at the time; now fixed. |
| P80 | Confirm sends its notices inside the transaction; push and email are queued after commit, so a rolled-back confirm tells nobody. | None. |
| P81 | Controller: a warning shown only on screen is not enough for a spec anti-goal, so `ConfirmPaymentClaim` re-runs the school-wide journal check under its lock and refuses (no acknowledge step existed). | A clerk is refused for a genuinely reused journal number and records it on the web form. |
| P82 | `ConfirmPaymentClaim` refuses (`fees.claim.journal_used_elsewhere`) a number standing on an mBoB, MPay or bank-transfer payment into another account, checked under the claim lock before `RecordPayment`. Corrected wording (Phase F end): a web payment into another account committing at the same moment is not serialised against it; that is the same class of race as two web payments into different accounts, caught only by the bank statement match; a hard guarantee needs an advisory lock on (school, key) in both paths. | Low: a genuine second payment with one number into another account is typed on the web form. |
| P83 | The queue screen is a plain table with a panel (a `#[Locked]` claim id; Confirm, Reject and Save take no arguments), not a kit table with row actions. | None. |
| P84 | The "post on today's date" offer is cleared when a claim is opened, the panel closed or the tab changed, not when only the account changes. | Low. |
| P85 | A blank or non-uuid account is refused by the screen with `RecordPayment`'s own key. | None. |
| P86 | Each tab lists at most 200 claims, with "Showing the first 200 of N", and no pager. | Low. |
| P87 | The refusal and the lookup's other-account warning share one red note, so a payment in another account appears twice. | Cosmetic. |
| P88 | `SaveClaimAccounts` refuses a bad MPay account on `mpay_account\|fees.claim.account_invalid`; blank clears the setting. | None. |
| P89 | After a confirm, Print receipt is a button the clerk clicks, not an automatic print. | Low: one click. |
| P90 | The receipt-after-commit test reads the query log with `DB::transactionLevel()`. | Low. |
| P91 | The receiving-accounts form is plain markup, so the panel's refusal is not repeated above Save accounts. | None. |
| P92 | The Print receipt button is for the last confirm only. | None. |
| P93 | The Reminders screen shows or hides its SMS-only parts from the channel chosen on the form. | Low. |
| P94 | `SaveReminderSettings`'s channel argument is required, with no default, so no caller silently resets a school's channel. | None. |
| P95 | The SMS template is still checked and saved while the channel is `app`, for a school that turns to SMS later. | Low. |
| P96 | `ReminderOutcome::told()` (`sent`, `notified`) is the one list behind the 7-day minimum gap, across a channel change too. | Low. |
| P97 | A failed app reminder names its guardian, as a failed SMS does, so the guardian CHECK needs no new branch. | None. |
| P98 | The defaulters report still names the guardian to phone (a phone required). | Low: no guardian shown for a family with no phone. |
| P99 | **Owner.** A clerk who is the child's other guardian may confirm or reject a claim the spouse sent; the own-claim rule covers only the sending guardian (P73). | Low: one family member can confirm the other's proof; it still posts through `RecordPayment` and is audited. |
| P100 | `SendPaymentClaim::handle()` stays as the rule tests' seam, documented as having no production caller. | Low. |
| P101 | The orphan `files` row from a concurrent same-id retry goes on the go-live hardening list. | None to money: one unused screenshot per such race. |
| P102 | Screenshot links on the queue are signed at the click (a fresh 5-minute link), not at page render. | Low: where a new tab is blocked, the screenshot opens in the queue's tab. |
| P103 | A throttle on the parent's claim POST (the journal-number date probe) goes on the go-live hardening list. | Low: a signed-in parent can probe numbers for their first-use day until then. |
| P104 | **Owner** (Phase F owner item 3). No fee reminder for a child whose payment proof is waiting. | Low: false proof pauses reminders until it is rejected. |
| P105 | **Owner** (owner item 2). The payment form warns when waiting proof holds the same number; rejecting proof whose number already stands on a payment for that child names that receipt, with no "send it again" (built further in P123 to P125). | Low; a real "already recorded" outcome on the web queue is still the owner's call. |
| P106 | **Owner** (owner item 1). Only the wording changed: a parent whose own waiting proof holds the number is told to call accounts if one transfer paid for more than one child. **Limit: one proof cannot be split across siblings.** A transfer for two children is typed on the web form until the owner decides; splitting is a money task with its own review. | Medium for families paying siblings together: one call to accounts each time. |
| P107 | **Owner** (owner item 5). Fail closed: when a payment has a line for a child who is not the caller's, `payment_amount` equals `amount`. | Low: the parent sees only their child's part of a shared payment. |
| P108 | **Owner** (owner item 4). The month-close warning for proof still waiting in that month is not built: it decides what passes the close and needs its own review. | Low: proof dated in a month closed while it waits is posted in the next month. |
| P109 | `ReminderSettings::days()` reads `Settings::list`, which already refuses a value that is not a list of strings. | None. |
| P110 | `SendFeeReminders::due()` keeps its early return for an empty arrears list (not equivalent: without it bad stored days throw). | None. |
| P111 | `ReminderSettings::sendHour()` is `(int) $this->sendAt()`. | None while the `HH:00` pattern holds. |
| P112 | The `FeeEnrolmentLocks::students` call in `SendFeeReminders::remind` is marked ignored for mutation; it keeps the shared lock order. | A later change that drops it would not be caught by mutation. |
| P113 | Two equivalent mutants written out: `ReminderRecipient::slot` returns an int, and `StudentsInArrears::outcomesIn` binds the enums. | Low. |
| P114 | `RemindRollCall` reads through `TodayBoard::toRemind()`, so `can_remind` and the Action share one rule. | Low. |
| P115 | `can_remind` also needs `overview.roll_call.remind`. | Low. |
| P116 | A second tap with a new key is 409 `overview.nothing_to_remind`; a retry with the same key replays; `createOrFirst` on the day key means a race tells nobody twice. | Low. |
| P117 | A taker with no recipient at send time keeps their reminder rows and gets no notice (see P146 for the count). | Low: near impossible, takers are active staff. |
| P118 | The roll-call notice names the caller's staff name (else their login name), the section labels joined with ", ", the date as `D j M`. | Low: wording. |
| P119 | On a closed day `roll_call` is empty, set in the controller. | None. |
| P120 | **Owner** (Phase G Q8). `links.approvals` is always given, even to a caller without `approvals.view`; the web page refuses them. | Low. |
| P121 | The approvals answer is a plain JSON response documented by `@response`. | None. |
| P122 | Today and approvals are in the API description's group "Principal". | None. |
| P123 | **Owner** (Q3). A rejection that found the payment already recorded stores it as `fee_payment_claims.recorded_payment_id` (migration `2027_01_20_000004`), set with the rejection. | Low: one nullable column; older rejections show as plain. |
| P124 | **Owner** (Q3). The "already recorded" notice names the child's recorded amount and receipt and the clerk's reason, not the amount claimed. | Low: one line of wording. |
| P125 | **Owner** (Q3). `already_recorded` exists only in the API; the stored status stays `rejected`, the web queue and audit unchanged; once the recorded payment is voided the claim reads as a plain `rejected`. | Low: one change in `ClaimResource`; app builders must treat `status` as open. |
| P126 | During the rebase the intermediate commits kept main's API description; one commit (ef65c92e) regenerates it for the final tree. | Low: an intermediate commit shows an old API file. |
| P127 | Until G3, the approvals summary listed Part 2's `leave.requests` queue (G3 then took it out). | Low. |
| P128 | In `ProblemCodes`, `lang/en.json` and `MutationScope`, Part 2's entries come first. | None. |
| P129 | **Owner** (Q4). `staff` in today is filled on every day, so on a day that is not a school day it lists real check-ins and office marks, and nobody as not marked. | Low: one line to empty it. |
| P130 | `checked_in_at` is ISO 8601 UTC; `until` is a Y-m-d date. | Low. |
| P131 | The G2 tests reuse Part 2's `StaffBoard` fixture. | None. |
| P132 | App approve and reject carry Part 2's `throttle:leave.writes` (30 a minute a person) ahead of `idempotent`. | Low: a 429 past 30 decisions a minute. |
| P133 | `approvals_waiting` is the other queues' total plus the waiting leave count, never Part 2's leave queue added twice (`ApprovalsWaiting` holds the rule once). | Low. |
| P134 | **Owner** (Q5). A decider can open their own leave request by id in the app (not listed, cannot decide it). | Low: they see their own balance. |
| P135 | Overview's times use `+00:00` offsets; Leave's staff app uses the `Z` form. | Low: the app reads both. |
| P136 | The app's reject note was checked 3 to 500 characters with Overview's messages. Superseded by P147. | Low. |
| P137 | `waitingCount()` is `count(waiting())`, a full view per waiting request. | Low. The count was then moved to Part 2's queue count (b1b6564a); the lists still build a full view per row (Phase G M6, go-live list). |
| P138 | The leave routes name the permission as the text `'leave.request.decide'` (Overview may import only Leave's Contracts). | None: a rename fails a guard rail. |
| P139 | The leave list is one page (`next_cursor: null`) as a plain JSON response; a single request is wrapped in `data`. | Low. |
| P140 | **Owner** (Q1). The request id travels in the query (`id`) or the body (`request_id`), not the path, since two route guard rails need a typed model on every path parameter and Overview may not name Leave's model. | Medium: renaming 4 routes, the controller and test helpers before the app ships, if the owner wants a Leave-owned route with the id in the path. |
| P141 | **Owner** (with P140). The single request's route is `GET overview/leave-requests/show?id=`. | Low: the app is not built yet. |
| P142 | **Owner** (Q9). The note limit lives on Part 2's contract as `LeaveApprovals::NOTE_MAX`, pinned equal to Part 2's own limits; the only change to a Part 2 file. | Low: one line to move back. |
| P143 | `show()` reads `id` from the query or the body. | None in practice. |
| P144 | **Owner** (Q2). Today's `staff` is null unless the caller also holds `staff.attendance.view` (replaces P42's "never null"). | Low: a one-line revert if "see today" alone should show staff. |
| P145 | A failed count of the leave queue answers 0; the feed's count runs only when the leave queue is not among the caller's queues. | Low. |
| P146 | **Owner** (Q6, with Phase G M3). `takers` counts only the takers told; a section whose taker was not told still counts as reminded that day. | Low: in that rare race the principal is not prompted to remind again. |
| P147 | **Owner** (Q7, settled by ruling). One rule for a leave reject reason in the app and on the web: not blank, at most 500 characters. | Low: a two-letter reason reaches the staff member. |
| P148 | Equivalent code in TodayBoard and RemindRollCall was removed rather than marked ignored. | Low: one or two extra small queries; a missing label raises an error. |
| P149 | The mutation scope takes `Overview\Actions` and `Overview\Queries` by namespace. | A little more run time. |
| P150 | The leave list's `status` query parameter is documented as the enum `waiting`, `decided` (default `waiting`). | None. |
| (no number) | Controller, G3: G3 got a per-task review although the plan said no, because it adds an app path that decides leave approvals (root CLAUDE.md rule 3). | One extra review. |
| (no number) | Controller, Phase G: the serial run at 71e67f7a (4307 tests, green) counts as the pre-merge serial run; the fix wave and G4 are checked by the parallel run. | An order-dependent failure in a fix-wave test could reach `main`, caught at the next serial run. |
| (no number) | **Owner** N1: the web payment form only warns for a journal number used into another account (P13), while a claim confirm refuses (P82). Should the web form refuse too? | Low. |
| (no number) | **Owner** N2: a letters-and-digits reference (`FT77290415`) does not match a claim's digits-only number (P64). Go-live: check real mBoB and MPay reference formats. | Low. |
| (no number) | **Owner** (re-issue fix on `main`, 0831114a and e5cf8d34): after a capped re-issue, should Nu. 7,000 (the re-issue's rule) or Nu. 9,000 (the Away list's rule) stay owed, and should the Away list offer months a re-issue already marked? Details in `reissue-bug-report.md`. | Medium: 9,000 could turn fees already paid into credit the family could ask back. |
| (no number) | **Owner** (Phase F owner item 6): fee reminders now default to "in the app and by email" and are on, so from go-live every family in arrears gets an inbox notice and an email. Confirm, or start schools with reminders off. | Medium: unexpected notices to every family in arrears on the first run. |

### Minors list (filled during the build)

| Phase | Minor | Fixed in |
|---|---|---|
| F | F4F5 review 1: `ClaimJournal::firstUse` read claims and payments at two snapshots; the claims query now runs first, pinned by a test | 26fbd388 |
| F | F4F5 review 2: the journal-number date can be probed with no throttle | Go-live hardening list (P103) |
| F | F4F5 review 3: the child's other guardian, as clerk, may confirm | Owner list (P99) |
| F | F4F5 review 4: `SendPaymentClaim::handle()` has no production caller | Documented as the test seam (P100), 26fbd388 |
| F | F4F5 review 5: a concurrent same-id retry leaves an orphan `files` row | Go-live hardening list (P101) |
| F | F4F5 review 6: confirm-side test gaps (cash on hand refused, a real two-connection race, the ended-link own claim on reject) | 26fbd388 |
| F | F4F5 review 7 and F5-m1: the rejection notice ran on when the reason had no full stop | 26fbd388 |
| F | F4F5 review 8: claims listed by UUIDv7, not `sent_at` | Accepted under P67, no change |
| F | F6 money re-review m1: P82's wording about the race | Wording corrected (P82 above) |
| F | F6 money re-review m2: no test that another school's number is ignored | 26fbd388 |
| F | F6 money re-review m3: the earliest-first order and the check under the lock were not pinned | 26fbd388 |
| F | F6-m1: the 5-minute screenshot links expired on an open queue page | Signed at the click (P102), 26fbd388 |
| F | Phase F review minor 1: a parent of one child saw a shared payment's whole amount | 5d9bd63e (P107) |
| F | Phase F review minor 2: the month close does not warn of proof still waiting | Owner list (P108); needs its own review |
| F | Phase F review minor 3: `ClaimJournal` and `SendPaymentClaim` not in the mutation scope | 4aebe755, mutants killed in 05b8f4a5 |
| F | Phase F review minor 4: `ChildFees` and `ChildGuard` (the parent privacy rules) not mutated | 4aebe755, mutants killed in 05b8f4a5 |
| F | Phase F review minor 5: the claim 409 did not document `first_used_on` | 5d9bd63e |
| F | Phase F review minor 6: the queue's `open` and `openScreenshot` relied on `boot()` alone | 4aebe755 |
| F | Phase F review minor 7: no test of the shared-receipt rule for an ended link | 4aebe755 |
| F | Phase F review minor 8: no cap on waiting claims per child | Go-live hardening list |
| F | Phase F review minor 9: the queue panel stayed open on a claim another clerk checked | 4aebe755 |
| F | Phase F review minor 10: P50's order on the staff download route not pinned | 4aebe755 |
| F | Phase F gates: the demo had no waiting claims | a14f4254 |
| G | Phase F re-review m1: "already recorded" stated the claimed amount and dropped the clerk's reason | 1ef64cf7 (P123, P124) |
| G | Phase F re-review m2: the app showed a bare "rejected" for proof already recorded | 1ef64cf7 (P125) |
| G | G3 review minor 1: `waitingCount()` built a full view per waiting request | b1b6564a (the count reads Part 2's leave queue's one count query) |
| G | G3 review minor 2: a non-string approve note was told "500 characters or fewer" | b1b6564a |
| G | G3 review minor 3: uneven route names (`leave-request` beside `leave-requests`) | 71e67f7a (P141) |
| G | G3 review minor 4: `over_balance` not tested over HTTP | b1b6564a |
| G | G3 review minor 5: Overview's `NOTE_MAX` repeated Part 2's | 71e67f7a (P142) |
| G | G3 review minor 6: the `OverviewApi` docblock mixed two fixtures' facts | b1b6564a |
| G | Phase G review M1: the leave count's fallback re-ran a failed count | 6898120c (P145) |
| G | Phase G review M2: no test summing a queue and waiting leave | 6898120c |
| G | Phase G review M3: a reminder stays with the section when its taker changes that day | Owner list (Q6) |
| G | Phase G review M4: no remind test with a taker on approved leave | 6898120c |
| G | Phase G review M5: `takers` counted a taker who was not told | 6898120c (P146) |
| G | Phase G review M6: the leave lists run several queries per request | Go-live list |
| G | Phase G review M7: the leave list's `status` parameter was not an enum in the API description | 684a0b92 (P150) |
| G | Phase G review M8: the app's reject reason needed 3 characters, the web only non-blank | 6898120c (P147) |
| G | Phase G review M9: a void racing the rejection was not tested | 6898120c |
| G | G4 API read: the leave-request routes' `school` parameter carried a leftover PHP note, and `show`'s `id` had no description | G4 docs commit |
| G | Flake: `tests/Modules/Website/PeopleTest.php:152` read audit actions in no fixed order | bc3f0690 |
