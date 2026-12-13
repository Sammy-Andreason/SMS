# Stage 2 Part 2: Staff Profile, Staff Attendance and Staff Leave Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking. Don't tick them; the controller does.

**Goal:** The server side and staff-web screens of Stage 2 part 2: the full staff profile (CID, employment type, position, qualifications, bank account, documents, contract and probation end dates with reminders), staff check-in in the app and office marking on the web, leave types with yearly policies, an append-only leave ledger with yearly grants and carry-forward, leave requests and their approval, the "on approved leave" rule for roll call, and staff present, on leave and not marked on the web school home, plus the contracts part 3 reads.

**Architecture:** One new module, `Leave` (key `leave`), always on: `tier 'feature'` with no `switch`, since the core tier stays exactly School and People (owner, 2026-12-13; part 1 S46, T48). It owns leave types, policy versions, the ledger, requests and also `staff_attendance_days` (T1), so approving leave and writing today's mark are one transaction in one module. The profile additions stay in `People`. Balances are never stored: a balance is the sum of `leave_ledger` lines, written only by one class, `LeaveLedgerWriter`, under a per-staff row lock. Everything another module needs is a `Leave\Contracts\` interface (T3); Attendance's `RollCallTaker::isAway` resolves one inside its body.

**Tech Stack:** Laravel 13, Livewire 4 with the in-house UI kit, Postgres 17 with RLS, Sanctum, Pest, PHPStan max, Scramble (from part 1). No new package.

**Spec:** `docs/superpowers/specs/2026-12-12-stage-2-app-attendance-staff-design.md` (binding; this plan is its Part 2, "Staff (part 2)" and the staff lines of "Permissions"). Also binding where they speak: `docs/ARCHITECTURE.md` §3.4 (deletion), §3.8 (effective-dated rules), §3.10 (sensitive columns), §3.13 (approvals), §5.1 (HR data model), §7 (API), §8.1 (files). Where both are silent the prototype decides: `prototype/mobile_app/lib/features/staff/{staff_data.dart, leave_tab.dart, attendance_tab.dart}` and `features/principal/{principal_data.dart, approvals_tab.dart, today_tab.dart}` (named per task). "ARCH §x" means ARCHITECTURE.md. "Part 1" means `docs/superpowers/plans/2026-12-12-stage-2-part-1-app-attendance.md`; every name it lists under "Interfaces for parts 2 and 3" is used here by that exact name and never redefined.

**Starts after:** part 1 is merged on `main` (its C2 commit). Built in its own git worktree, beside part 3.

## Global Constraints

Every line of part 1's Global Constraints applies unchanged (words, tests first, tenancy, module boundaries, API conventions, push privacy, dev database, packages, gates, commits, builds without questions). In addition:

- **Worktree and test database.** This part runs in its own git worktree with `export TEST_DB_NAME=sms_test_b` in every shell that runs tests (part 1 A1's mechanism; the name matches `sms_test_<letters>`). First-time setup, from part 1's note: `cp backend/.env.testing.example backend/.env.testing`, `composer install`, `npm install --ignore-scripts && npm run build`, `TEST_DB_NAME=sms_test_b bin/setup-db.sh`. Never run tests without the export: the default `sms_test` belongs to the other worktree.
- **Migrations** of this plan are dated `2027_01_12_0000NN` onward (T4). Part 3 reserves `2027_01_20_*` and `TEST_DB_NAME=sms_test_fees`.
- **Part 3's needs are binding.** The "Needs from Part 2" section of `docs/superpowers/plans/2026-12-12-stage-2-part-3-fees-principal.md` names two contracts and one permission; this plan builds them by exactly those names and shapes (L5, D1), with the one additive difference recorded as T45.
- **Leave days** are numbers that are multiples of 0.5 (a half day is 0.5, spec). Stored `numeric(5,1)`, read as `float` (halves are exact in binary floating point), shown without a trailing ".0" ("2.5 days", "half a day", prototype `fmtDays`).
- **Balance integrity.** No column anywhere holds a balance. Only `App\Modules\Leave\Ledger\LeaveLedgerWriter` inserts `leave_ledger` rows (an architecture test in L2 enforces it), always inside a transaction holding the staff member's `staff` row `FOR UPDATE`.
- **Cross-module reads (part 1 S46, S47).** Another module reaches `Leave` only through `Leave\Contracts\` (interfaces bound in `LeaveServiceProvider`, with their DTOs, all in `Contracts\`); Leave is not core, so its `Models\` and root enums are not readable from outside (`ArchitectureRules::isReadableCoreClass`) (T3). Leave reads School and People through their `Models\`, root enums and `Contracts\` (`School\Contracts\SchoolCalendar`). Leave's `Http` and `Livewire` files name only Leave's own classes, Platform, and School's and People's models and root enums; a Leave Query, Action or Support class resolves `SchoolCalendar`. Leave never depends on `attendance` (the cycle check). `tests/GuardRails/ArchitectureTest.php`'s core-tier pin is not edited.
- **Dev database with two worktrees.** Part 2 and part 3 both run `migrate --database=pgsql_owner` on the one `sms` database. That is safe (`migrate` runs only pending files; `SyncRolePermissions` only adds). Each worktree's `migrate:status` then lists the other part's migrations as ran with no file: expected, never "repaired" (part 1 S59, T55).
- **Merging with part 3.** The files in "Shared files with Part 3" are merged by part 1's S40 rule: lists are unioned, `docs/api/openapi-v1.json` is regenerated after rebasing, never hand-merged.
- **Per-task review.** L2, L4 and L5 each get their own review (T40). Every other task is covered by the phase review.

## Review Focus

1. **A request decided after the leave year it belongs to has closed** (asked 29 December, the year opens 1 January, decided 3 January). Expected: the waiting days were held back in the old year when it closed; approving takes them there; rejecting or cancelling lapses them; the old year ends at exactly 0 and the new year's carry-forward never counted them. Pinned in L2 (`LeaveYearOpeningTest`) and L5 (`DecideLeaveTest`).
2. **Two requests sent at the same moment that together exceed the balance, or overlap.** Expected: the second waits on the staff row lock, then is refused `leave.request.over_balance` (or `leave.request.overlaps`, backed by an exclusion constraint); the balance never goes below zero through requests. Pinned in L4 (`LeaveRequestRaceTest`).
3. **A cook or driver whose only role is a custom one.** Expected: they can check in and ask for leave with no tick on their role (both permissions are held by every staff role, T37), get a yearly grant, and are counted on the staff home card. Pinned in P1 (`LeaveModuleTest`) and L3 (`CheckInTest`).
4. **Dates with no school day in them**: a request falling wholly in a school break, a half day on a holiday, or a span in a year with no academic year yet. Expected: refused `leave.request.no_school_day` (or `leave.request.half_day_single_day`), never a request of 0 days, and check-in on such a day refused `staff_attendance.not_a_school_day`. Pinned in L4 (`AskLeaveTest`) and L3 (`CheckInTest`).
5. **A contract end date reminder when the scheduler missed a day, or the date was changed.** Expected: one reminder per staff member, kind and end date, sent on the first run within 30 days of it; a new date reminds again; a past date never does. Pinned in P5 (`StaffEndRemindersTest`).

---

## Plan notes: where the design met the code

| # | Conflict | Resolution | Cost if wrong |
|---|----------|-----------|---------------|
| N1 | ARCH §5.1 lists `staff_attendance_days` with People's tables, but approving leave must write today's mark, and People may not call Leave's Actions nor Leave People's. | The `Leave` module owns `staff_attendance_days` (T1); D3 amends ARCH §5.1. | Low. |
| N2 | `ArchitectureRules::moduleImports` lets a module read another only through `Contracts\`, `Events\`, and a core module's `Models\` and root enums; `thinEntryPoints` keeps `Http` and `Livewire` to their own module. A `Leave\Queries\` class is invisible to part 3 and to Attendance. | Every name given to other modules is in `Leave\Contracts\`: the interfaces `StaffAway`, `StaffToday` and `LeaveApprovals`, bound in `LeaveServiceProvider` to `Support\StaffAwayFromLeave`, `Support\StaffTodayFromDays` and `Support\LeaveApprovalsService`, and the DTOs `StaffTodayView`, `StaffTodayRow` and `LeaveRequestView` (T3, T49). Leave consumes part 1's names exactly: `App\Modules\School\Contracts\SchoolCalendar` (interface, resolved in Leave's `Support`, `Queries` and `Actions`, never in `Http` or `Livewire`), `App\Platform\Notifications\Contracts\Audiences`, `Notifier::notify`, `AppNotice`; it edits only `App\Modules\Attendance\Queries\RollCallTaker::isAway`'s body (part 1's seam). | None. |
| N3 | Part 1 says part 2 edits only `isAway`'s body. Importing `Leave\Contracts\StaffAway` there also needs `leave` in `app/Modules/Attendance/module.php` `dependsOn`, or the architecture test fails. | D2 adds `'leave'` to that list and resolves the contract with `app(StaffAway::class)` inside the body, so `RollCallTaker`'s constructor and every other line stay as they are (T2). | None. |
| N4 | ARCH §5.1 gives `leave_ledger` `source_type, source_id`; the backend rules ban polymorphic relations. | Real nullable foreign keys `leave_request_id` and `opening_id`, each CHECKed against `kind` (T18). | None. |
| N5 | ARCH §3.8's effective-dated pattern has `draft`/`published` with immutability on publish; leave policy is per leave year and is only "used" when a year is opened. | `leave_policy_versions` keyed by `effective_year`; a version is editable until a year opening uses it (`used_at` set once), then frozen by `freezeRows` (T14). | Medium, see T14. |
| N6 | `SaveStaff` maps a unique violation to `staff_no` by `str_contains($e->getMessage(), 'staff_no')`; once staff carry a `cid_hash` index, an insert's statement text names every column, so a CID clash could be reported as a staff number clash. | P2 switches both mappings to `Violation::is($e, '<index name>')`, as `SaveStudent` decides on the index the database named. | None. |
| N7 | `roleGrants` take built-in `Role` values only, so a staff member with only a custom role would not check in or ask for leave. | `staff.attendance.check_in` and `leave.request.create` join `PermissionRegistry::EVERY_STAFF_ROLE` (held by every staff role, never a tick), named as strings as `NOT_OFFERED` does (T37). | Low. |
| N8 | `approvals.view` is held by exactly the roles holding a registered queue's permission (`InboxTest`). `leave.request.decide` goes to the school admin too. | `InboxTest` ("approvals.view is held by every role that may decide a queue, and by no other") requires it, so L5, the task that registers the leave queue, adds `APPROVALS_VIEW` to `school_admin` in `PermissionRegistry::PLATFORM_GRANTS`, in the same commit. | None. |
| N10 | `RoleRules` applies `EVERY_STAFF_ROLE` to the school's stored roles only; the registry's built-in grants come from `PLATFORM_GRANTS` and each manifest's `roleGrants` (as `FILES_DOWNLOAD` is listed per built-in role). | P1 puts the two permissions in `EVERY_STAFF_ROLE` and also grants them to every built-in staff role in Leave's `roleGrants`. | None. |
| N11 | `ApprovalQueuesTest` requires every `Approvable` model to belong to a registered queue, and a queue's route must exist. | `leave_requests` (with its `approvable()` columns) is created in L2 with a plain model; L5 makes the model `Approvable` and registers its queue and page together. | None. |
| N12 | Part 3's plan ("Needs from Part 2") fixes `Leave\Contracts\StaffToday` and `Leave\Contracts\LeaveApprovals` (with `LeaveRequestView`) and builds the principal's leave decision routes itself (`overview/leave-requests`), through `LeaveApprovals::decide`. | This plan builds those contracts as named; it builds no leave decision API of its own (T46), so the app has one set of decision routes. | Low. |
| N9 | Rule 3 of the root CLAUDE.md gives a per-task review to money, balances, numbering and approvals. Leave balances are not money. | The caller asked for the ledger task's review; the request and decision tasks insert ledger lines and decide approvals, so they get one too (T40). | Time only. |

---

## File Structure

```
backend/
  app/Platform/Authorization/PermissionRegistry.php        EVERY_STAFF_ROLE += 2 strings; PLATFORM_GRANTS (N8)     (P1)
  app/Platform/Http/ProblemCodes.php                        part 2's codes                                          (P1)
  app/Modules/People/
    module.php                                              people.staff.private; two notification types           (P1)
    EmploymentType.php, StaffBank.php, StaffDocumentKind.php, StaffEndKind.php                                      (P2-P5)
    Models/{Staff.php (HasEncryptedCid, casts), StaffPosition.php, StaffBankAccount.php, StaffDocument.php, StaffEndReminder.php}
    Actions/{SaveStaff.php, ChangeStaffPosition.php, ChangeStaffBankAccount.php, AddStaffDocument.php, VoidStaffDocument.php}
    Jobs/RemindStaffEndDates.php
    Livewire/Staff/{Form.php, Show.php, PositionForm.php, BankAccountForm.php, DocumentForm.php} + views
    Routes/web.php
  app/Modules/Leave/                                        (new; tier feature, no switch: always on)
    module.php, LeaveServiceProvider.php, LeavePermission.php
    LeaveCounting.php, LeaveSystemKey.php, LedgerKind.php, LeaveRequestStatus.php, StaffDayStatus.php, StaffDaySource.php   (Leave-internal enums)
    Models/{LeaveType, LeavePolicyVersion, LeaveYearOpening, LeaveLedgerLine, LeaveRequest, StaffAttendanceDay}.php
    Support/{LeaveYear.php, LeaveDays.php, StartingLeaveTypes.php}
    Ledger/{LeaveLedgerWriter.php, OpenLeaveYear.php}
    Actions/{SaveLeaveType.php, ArchiveLeaveType.php, RestoreLeaveType.php, SaveLeaveYearStart.php, AdjustLeaveBalance.php,
             AskLeave.php, CancelLeave.php, ApproveLeave.php, RejectLeave.php, CheckIn.php, MarkStaffDay.php}
    Queries/{LeaveBalances.php, LeavePolicies.php, LeaveOverlaps.php, LeaveDeciders.php, LeaveApprovalsQuery.php, StaffDayStatuses.php}
    Contracts/{StaffAway.php, StaffToday.php, StaffTodayView.php, StaffTodayRow.php, LeaveApprovals.php, LeaveRequestView.php}
    Support/{StaffAwayFromLeave.php, StaffTodayFromDays.php, LeaveApprovalsService.php}     (contract implementations)
    Approvals/LeaveRequestsQueue.php, Support/StaffTodayHomeCard.php
    Jobs/OpenLeaveYears.php
    Http/Api/V1/{LeaveTypesController, BalancesController, MyLeaveController, StaffAttendanceController}.php + Resources
    Livewire/{Types/Index, Types/Form, Balances/Index, Balances/Staff, Requests/Index, Requests/Show, StaffAttendance/Index}.php + views
    Routes/{api_v1.php, web.php}, Database/{Migrations, Factories}
  app/Modules/Attendance/module.php                         dependsOn += 'leave'                                     (D2)
  app/Modules/Attendance/Queries/RollCallTaker.php          the body of isAway only                                 (D2)
  routes/console.php                                        two daily schedules                                      (P5, L2)
  lang/en.json
docs/api/openapi-v1.json (regenerated), docs/ARCHITECTURE.md §5.1, docs/HANDOFF.md, docs/ROADMAP.md                  (D3)
```

## Data model

All tables are tenant tables. Fact tables use the house macros; `FactTablesTest` checks them. Every model has a factory.

| Table (task) | Class | Columns (beyond `tenant()`) | Constraints |
|---|---|---|---|
| `staff` (P2, altered) | Master | + `cid_encrypted` text null, `cid_hash` text null; `employment_type` enum `EmploymentType` (`permanent`, `contract`, `part_time`, `visiting`) null; `contract_ends_on`, `probation_ends_on` date null; `qualifications` text null | `uniqueWhere('staff_school_id_cid_hash_unique', ['school_id','cid_hash'], 'cid_hash is not null')` |
| `staff_positions` (P3) | Master | `staff_id`; `title` text; `department` text null; `effective_from` date | unique (school_id, staff_id, effective_from) |
| `staff_bank_accounts` (P3) | Master | `staff_id`; `bank` enum `StaffBank`; `account_no_encrypted` text (encrypted cast); `account_last4` text; `effective_from` date | unique (school_id, staff_id, effective_from) |
| `staff_documents` (P4) | Fact, `freezeRows(settableOnce: ['voided_at','voided_by_user_id','void_reason'])` | `staff_id`; `kind` enum `StaffDocumentKind` (`cid_copy`, `appointment_letter`, `contract`, `certificate`, `other`); `title` text; `file_id` → files; `expires_on` date null; `uploaded_by_user_id`; void columns | CHECK void columns all set or all null |
| `staff_end_reminders` (P5) | Fact, `insertOnly()` | `staff_id`; `kind` enum `StaffEndKind` (`contract`, `probation`); `ends_on` date; `sent_at` timestamptz | unique (school_id, staff_id, kind, ends_on) |
| `leave_types` (L1) | Config | `name` text; `name_key` text generated `storedAs('lower(name)')` (T53); `system_key` enum `LeaveSystemKey` (`casual`, `medical`, `earned`, `paternity`, `maternity`) null; `is_paid` bool; `counting` enum `LeaveCounting` (`school_days`, `calendar_days`); `position` smallint; `archived_at` null | unique (school_id, name_key) by the schema builder (no `DB::statement` in a module migration, which `rawDatabaseAccess` would flag); uniqueWhere `leave_types_school_id_system_key_unique` (school_id, system_key) where system_key is not null |
| `leave_policy_versions` (L1) | Config, `freezeRows(settableOnce: ['used_at'], when: 'old.used_at is not null')` | `leave_type_id`; `effective_year` smallint; `yearly_days` numeric(5,1); `carries_forward` bool; `carry_forward_cap` numeric(5,1) null; `used_at` null | unique (school_id, leave_type_id, effective_year); CHECK days and cap ≥ 0 and multiples of 0.5; CHECK cap null unless carries_forward |
| `leave_year_openings` (L2) | Fact, `insertOnly()` | `staff_id`; `leave_type_id`; `leave_year` smallint; `policy_version_id`; `granted_days`, `carried_days` numeric(5,1); `opened_at` | unique (school_id, staff_id, leave_type_id, leave_year) |
| `leave_ledger` (L2) | Fact, `insertOnly()` | `staff_id`; `leave_type_id`; `leave_year` smallint; `kind` enum `LedgerKind` (`grant`, `taken`, `carry_forward`, `adjust`, `lapse`); `days` numeric(5,1); `opening_id` null; `leave_request_id` null; `note` text null; `recorded_by_user_id` null; `recorded_on` date | CHECK days ≠ 0 and a multiple of 0.5; CHECK grant: days > 0 and opening_id set; taken: days < 0 and leave_request_id set; carry_forward: opening_id set; lapse: days < 0 and exactly one of opening_id, leave_request_id; adjust: note set and both ids null; index (school_id, staff_id, leave_type_id, leave_year) |
| `leave_requests` (L2 table, L4 asking, L5 deciding) | Master, `approvable(decides: ['staff_id','leave_type_id','from_date','to_date','half_day','days','leave_year'])` | id = client uuid; `staff_id`; `leave_type_id`; `from_date`, `to_date` date; `half_day` bool; `days` numeric(5,1); `leave_year` smallint; `reason` text; `status` enum `LeaveRequestStatus` (`waiting`, `approved`, `rejected`, `cancelled`); `cancelled_at` null | CHECK last ≥ first; CHECK half_day implies first = last and days = 0.5; CHECK days > 0; `noOverlappingDates('from_date','to_date', ['staff_id'], "status in ('waiting','approved')")`; CHECK status approved/rejected iff decision set accordingly |
| `staff_attendance_days` (L3) | Master | `staff_id`; `date` date (ARCH's name, T44); `status` enum `StaffDayStatus` (`present`, `absent`, `leave`); `source` enum `StaffDaySource` (`check_in`, `office`, `leave_approval`); `checked_in_at` timestamptz null; `marked_by_user_id` null | unique (school_id, staff_id, date); CHECK source check_in implies status present and checked_in_at set |

## API surface (v1)

All routes: `auth:sanctum`, `school`, `->can(...)` (Leave is always on, a feature module with no switch: no `module:`). "Idem" = `idempotent` middleware. "Client id" = `CreatesWithClientId`. A caller with no staff record answers 403 `leave.not_staff`.

| Method and path | Permission | Task |
|---|---|---|
| `POST schools/{school}/staff-attendance/check-in` | `staff.attendance.check_in` | L3 |
| `GET schools/{school}/staff-attendance/me?month=Y-m` | `staff.attendance.check_in` | L3 |
| `GET schools/{school}/leave/types` | `leave.request.create` | L4 |
| `GET schools/{school}/leave/balances?year=` | `leave.request.create` | L4 |
| `GET`/`POST schools/{school}/leave/requests` (client id), `GET .../leave/requests/{request}`, `POST .../leave/requests/{request}/cancel` (idem) | `leave.request.create` | L4 |


The principal's leave decision routes (`overview/leave-requests...`, `leave.request.decide`) are part 3's G3, built on L5's `LeaveApprovals` contract (N12, T46).

---

## Phase P: the staff profile (Tasks P1 to P5)

### Task P1: the Leave module and part 2's registrations up front

**Per-task review:** no. **Side by side:** no (part 2 has one builder; it runs beside part 3).

**Files:**
- Create: `app/Modules/Leave/{module.php, LeaveServiceProvider.php, LeavePermission.php, Routes/api_v1.php, Routes/web.php}`.
- Modify: `app/Modules/People/module.php`, `app/Platform/Authorization/PermissionRegistry.php`, `app/Platform/Http/ProblemCodes.php`, `lang/en.json`, `tests/Platform/Authorization/PermissionRegistryTest.php` (pinned map).
- Test: `tests/Modules/Leave/LeaveModuleTest.php`.

**Interfaces:**
- Produces:
  - Manifest `leave`: `tier 'feature'` with no `switch` key (always on; T1, T48), `dependsOn ['school', 'people']`. Empty route files; the provider binds nothing yet. `tests/GuardRails/ArchitectureTest.php` is not touched for this: its core-tier pin stays `['people', 'school']`.
  - Permissions and grants (T36; `LeavePermission` constants, one per key):

| Permission | Granted to |
|---|---|
| `staff.attendance.check_in` | every staff role, custom ones included (`EVERY_STAFF_ROLE`, T37), and in `roleGrants` for school_admin, principal, accountant, facilitator, librarian (N10) |
| `staff.attendance.view` | principal, school_admin, support |
| `staff.attendance.mark` | principal, school_admin |
| `leave.request.create` | the same as check-in (`EVERY_STAFF_ROLE` and the five built-in staff roles) |
| `leave.request.decide` | principal, school_admin |
| `leave.types.manage` | principal, school_admin, support |
| `leave.balance.view_all` | principal, school_admin, support |
| `leave.balance.adjust` | school_admin |
| `people.staff.private` (People's manifest) | school_admin, support |

  - Setting in the `leave` manifest: `leave.year_start_month` (`int`, default 1, rules `integer|between:1,12`, permission `leave.types.manage`; changed only through `SaveLeaveYearStart`, L1, T17).
  - Notification types (manifest `notifications`):

| Type | Channels | To |
|---|---|---|
| `leave.request_submitted` (Leave) | inbox, push | every decider except the requester (L4's `LeaveDeciders`) |
| `leave.request_decided` (Leave) | inbox, push, email | the staff member |
| `people.staff_contract_ending` (People) | inbox, push | the principals |
| `people.staff_probation_ending` (People) | inbox, push | the principals |

  - Problem codes (in `ProblemCodes` and `ALL`, each `detail` in `lang/en.json`): `leave.not_staff`, `leave.type_unavailable`, `leave.request.dates_reversed`, `leave.request.no_school_day`, `leave.request.outside_leave_year`, `leave.request.year_not_open`, `leave.request.too_long`, `leave.request.half_day_single_day`, `leave.request.overlaps`, `leave.request.over_balance`, `leave.request.not_waiting`, `leave.request.not_yours_to_decide`, `staff_attendance.not_a_school_day`, `staff_attendance.already_marked`.
  - `lang/en.json`: every permission label, problem detail, notification title, body and email subject (texts in L5 and P5), the setting label, `settings.roles.group.leave` "Staff leave and attendance".

- [ ] **Step 1: Write the failing test.**

```php
it('declares every part 2 permission with its default grants');                 // the table above, via PermissionRegistry::allows
it('gives check-in and asking for leave to every staff role, a custom one included, and never as a tick');   // Review Focus 3
it('registers the four notification types with their channels');
it('declares leave.year_start_month with default 1 and refuses 0 and 13');
it('labels every new permission, problem code, type and setting in lang/en.json');
it('passes the architecture rules: leave depends on school and people only');    // ArchitectureTest stays green, its core-tier pin untouched
it('declares leave as a feature module with no switch, always on');               // isSwitchable() false; SchoolModules says on (T48)
```

- [ ] **Step 2: Run** `cd backend && composer test -- tests/Modules/Leave/LeaveModuleTest.php`. Expected: FAIL.
- [ ] **Step 3: Implement.** Run `php artisan migrate --database=pgsql_owner` (the roles sync grants the new permissions in every school).
- [ ] **Step 4: Light gates**, then commit `feat(leave): register part 2's permissions, notification types, setting and problem codes`.

---

### Task P2: the staff record: CID, employment type, end dates, qualifications, and the staff page

**Per-task review:** no.

**Files:**
- Create: `app/Modules/People/EmploymentType.php`, migration `2027_01_12_000001_add_profile_columns_to_staff.php`, `Livewire/Staff/Show.php` + view `staff-show.blade.php`.
- Modify: `Models/Staff.php` (`HasEncryptedCid`, casts, fillable), `Actions/SaveStaff.php`, `Livewire/Staff/{Form,Index}.php`, `staff-form.blade.php`, `Routes/web.php` (`people.staff.show`, before `/staff/{staff}/edit`), `Database/Factories/StaffFactory.php`, `lang/en.json`, `tests/GuardRails/ScreenPermissionsTest.php`.
- Test: `tests/Modules/People/StaffProfileTest.php`, `tests/Modules/People/StaffShowTest.php`.

**Interfaces:**
- Produces:
  - `SaveStaff::handle(array $data, ?Staff $staff)` takes, each optional on update as today: `cid` (normalised and checked as `SaveStudent` checks a CID; unique among the school's staff, `FieldError('cid', 'people.staff.cid_taken')`; blank clears it), `employment_type` (an `EmploymentType` value or blank), `contract_ends_on`, `probation_ends_on` (`FieldInput::date`), `qualifications` (max 2,000 characters). Changing `cid` needs `people.staff.private` (`FieldError('cid', 'people.staff.cid_not_allowed')`). Unique violations are mapped with `Violation::is($e, 'staff_school_id_staff_no_unique')` and `'staff_school_id_cid_hash_unique'` (N6).
  - `people.staff.show` (`/staff/{staff}`, `can:people.staff.view`): sections Details (staff no, contacts, roles, employment type, joined, contract and probation end with "in N days" when within 30) and Qualifications; P3 and P4 add Position, Bank account and Documents. It has no link to Leave (People is core and names no Leave route; Leave's Balances screen links each name to `leave.staff` instead, T54). The CID shows as `•••••••` plus the last four characters, in full only to `people.staff.private` holders (T5). The staff list's name links here.
  - The form gains: CID (shown and editable only to `people.staff.private`), employment type (select, optional, T6), contract end, probation end, qualifications (textarea).

- [ ] **Step 1: Write the failing tests.**

```php
// StaffProfileTest
it('stores a staff CID encrypted with its blind index and never in clear');      // raw row: cid_encrypted is not the CID; audit diff says [redacted]
it('refuses a CID another staff member of the school holds, naming the cid field');
it('accepts the same CID at another school');
it('reports a staff number clash as staff_no and a CID clash as cid');            // N6, both from a racing insert
it('refuses changing the CID without people.staff.private');
it('saves employment type, contract and probation end dates and qualifications, and clears them when blank');
it('refuses an employment type that is not one of the four');
// StaffShowTest
it('shows the profile with the CID masked to the principal and in full to the school admin');
it('shows "in 12 days" beside a contract end 12 days away');
it('refuses the staff page to a facilitator');
```

- [ ] **Step 2: Run** both files. Expected: FAIL.
- [ ] **Step 3: Implement.** Migrate the dev database.
- [ ] **Step 4: Light gates** (`npm run build`), then commit `feat(people): the staff profile: CID, employment type, end dates, qualifications and the staff page`.

---

### Task P3: position and bank account, each with its history

**Per-task review:** no.

**Files:**
- Create in `app/Modules/People/`: `StaffBank.php`, migrations `2027_01_12_000002_create_staff_positions_table.php`, `..._000003_create_staff_bank_accounts_table.php`, `Models/{StaffPosition,StaffBankAccount}.php` + factories, `Actions/{ChangeStaffPosition,ChangeStaffBankAccount}.php`, `Livewire/Staff/{PositionForm,BankAccountForm}.php` + views.
- Modify: `Models/Staff.php`, `Livewire/Staff/Show.php` + view, `Routes/web.php`, `lang/en.json`, `tests/GuardRails/ScreenPermissionsTest.php`.
- Test: `tests/Modules/People/StaffPositionTest.php`, `tests/Modules/People/StaffBankAccountTest.php`.

**Interfaces:**
- Produces:
  - `StaffBank` enum (T9): `bob` "Bank of Bhutan", `bnb` "Bhutan National Bank", `dpnb` "Druk PNB Bank", `tbank` "T Bank", `bdbl` "Bhutan Development Bank", `dkbank` "DK Bank".
  - `ChangeStaffPosition::handle(Staff $staff, array $input): StaffPosition` (`people.staff.manage`): `title` required max 100, `department` max 100, `effective_from` date, not after today + 366 days. A row already dated that day is updated (audited); otherwise a new row (T8).
  - `ChangeStaffBankAccount::handle(Staff $staff, array $input): StaffBankAccount` (`people.staff.manage` and `people.staff.private`): `bank` a `StaffBank` value, `account_no` digits only, 6 to 20 (stored encrypted, `account_last4` beside it), `effective_from`. Refused as a contact change is when the staff member holds a role beyond the actor's (`WithinOwnRoles::assertMayChangeContact`, T10). Same-day row updated, else new.
  - `Staff::currentPosition()` / `currentBankAccount()`: the row with the greatest `effective_from <= SchoolClock::today()`.
  - Show page: Position (current, with "History" listing all, newest first) and Bank account (bank and `•••• last4` to `people.staff.private` holders only; nothing to others), each with a Change button opening its form (`people.staff.position` and `people.staff.bank` routes).

- [ ] **Step 1: Write the failing tests.**

```php
it('records a position and shows the one in force today, keeping the history');
it('updates the row when the position is changed twice on one date');
it('stores a bank account number encrypted and shows only its last four digits');
it('refuses a bank account change without people.staff.private, and on a record stronger than the actor');
it('refuses an account number with letters or under six digits');
it('keeps each school\'s rows apart');
```

- [ ] **Step 2: Run** both files. Expected: FAIL.
- [ ] **Step 3: Implement.** Migrate the dev database.
- [ ] **Step 4: Light gates** (`npm run build`), then commit `feat(people): a staff member's position and bank account, with history`.

---

### Task P4: staff documents

**Per-task review:** no.

**Files:**
- Create in `app/Modules/People/`: `StaffDocumentKind.php`, migration `2027_01_12_000004_create_staff_documents_table.php`, `Models/StaffDocument.php` + factory, `Actions/{AddStaffDocument,VoidStaffDocument}.php`, `Livewire/Staff/DocumentForm.php` + view.
- Modify: `Livewire/Staff/Show.php` + view, `Routes/web.php`, `lang/en.json`, `tests/GuardRails/ScreenPermissionsTest.php`.
- Test: `tests/Modules/People/StaffDocumentsTest.php`.

**Interfaces:**
- Produces:
  - `AddStaffDocument::handle(Staff $staff, UploadedFile $file, array $input): StaffDocument` (`people.staff.private`): `kind`, `title` required max 100, `expires_on` optional; the file through `FileStore::putUpload($file, 'people')` (its `UploadRefused` becomes `FieldError('file', ...)`).
  - `VoidStaffDocument::handle(StaffDocument $doc, string $reason): void` (`people.staff.private`; reason required max 200; once). Voided documents are hidden from the list and kept (T12). No delete.
  - Show page "Documents" (only to `people.staff.private`): kind, title, expiry (shown red once past), uploaded on, a Download link minted by `FileStore::temporaryUrl` after the permission check, and Void (confirmed, asks the reason).

- [ ] **Step 1: Write the failing tests.**

```php
it('uploads a PDF and an image as staff documents, the image re-encoded');
it('refuses a file type off the allow-list in words on the file field');
it('voids a document with a reason, hides it and keeps the row and the file');
it('refuses documents to the principal, who lacks people.staff.private');
it('mints a download link only after the permission check');
```

- [ ] **Step 2: Run.** Expected: FAIL. **Step 3: Implement**, migrate. **Step 4: Light gates** (`npm run build`), then commit `feat(people): staff documents, uploaded, downloaded and voided`.

---

### Task P5: contract and probation end reminders to the principal's inbox

**Per-task review:** no.

**Files:**
- Create in `app/Modules/People/`: `StaffEndKind.php`, migration `2027_01_12_000005_create_staff_end_reminders_table.php`, `Models/StaffEndReminder.php` + factory, `Jobs/RemindStaffEndDates.php`.
- Modify: `routes/console.php` (daily at 07:00 via `ForEachSchool::dispatch(RemindStaffEndDates::class)`, named schedule), `lang/en.json`.
- Test: `tests/Modules/People/StaffEndRemindersTest.php`.

**Interfaces:**
- Consumes: `Notifier::notify`, `Audiences::principals()`, `AppNotice` (part 1).
- Produces: `RemindStaffEndDates` (SchoolJob): for every not-archived staff member and each of `contract_ends_on`, `probation_ends_on` with `today <= date <= today + 30 days`: insert `staff_end_reminders` (on conflict do nothing); only when the row is new, notify each principal with `people.staff_contract_ending` or `people.staff_probation_ending` and `AppNotice(title, body, 'people.staff', staffId)`. Texts: "Contract ends soon: {name}" / "{name}'s contract ends on {date}, in {days} days. Renew it or record the change on the staff page."; "Probation ends soon: {name}" / "{name}'s probation ends on {date}, in {days} days." (T13).

- [ ] **Step 1: Write the failing tests.**

```php
it('reminds every principal once, 30 days before a contract end, in the inbox and by push');
it('reminds on the next run when the scheduler missed the day 30 days before');        // Review Focus 5
it('reminds at once for an end date set 10 days ahead, and never for a past date');
it('reminds again when the end date is changed, and not twice for the same date');
it('does the same for probation, and skips an archived staff member');
it('puts no name in the push');
```

- [ ] **Step 2: Run.** Expected: FAIL. **Step 3: Implement**, migrate. **Step 4: Light gates**, then commit `feat(people): contract and probation end reminders to the principals`.

**Phase P end** (after P5): `/simplify` on the phase diff; minors fixed together; full gates (serial and parallel tests on `sms_test_b`, analyse, pint, build); the seed sweeps; mutation testing; the whole-phase review by Fable (CID and bank account exposure, who sees documents, the reminder's once-only rule), and one fix wave.

---

## Phase L: leave and staff days (Tasks L1 to L5)

### Task L1: leave types, their yearly policies and the leave year

**Per-task review:** no (no ledger line is written here).

**Files:**
- Create in `app/Modules/Leave/`: `LeaveCounting.php`, `LeaveSystemKey.php`, migrations `2027_01_12_000010_create_leave_types_table.php`, `..._000011_create_leave_policy_versions_table.php`, `Models/{LeaveType,LeavePolicyVersion}.php` + factories, `Support/{LeaveYear,LeaveDays,StartingLeaveTypes}.php`, `Queries/LeavePolicies.php`, `Actions/{SaveLeaveType,ArchiveLeaveType,RestoreLeaveType,SaveLeaveYearStart}.php`, `Livewire/Types/{Index,Form}.php` + views.
- Modify: `module.php` (nav: group `settings`, "Leave types", `leave.types.manage`; no `School::created` hook, T50), `Routes/web.php`, `lang/en.json`, `tests/GuardRails/ScreenPermissionsTest.php`, `tests/Support/MutationScope.php` (`App\Modules\Leave\Support`).
- Test: `tests/Modules/Leave/LeaveYearTest.php`, `tests/Modules/Leave/LeaveDaysTest.php`, `tests/Modules/Leave/LeaveTypesTest.php`.

**Interfaces:**
- Consumes: `SchoolCalendar::isSchoolDay`, `countSchoolDays` (part 1 A2).
- Produces:
  - `LeaveYear` (pure; `$startMonth` from the setting): `containing(CarbonImmutable $date, int $startMonth): int` (the calendar year in which that leave year starts); `start(int $year, int $startMonth): CarbonImmutable`; `end(int $year, int $startMonth): CarbonImmutable`; `monthsLeft(?CarbonImmutable $joinedOn, int $year, int $startMonth): int` (12 when null or on or before the start; else the months from the joining month, inclusive, to the year's last month; 0 when after the end).
  - `LeaveDays::proRata(float $yearlyDays, int $monthsLeft): float` = `round($yearlyDays * $monthsLeft / 12 * 2) / 2`, half up (T20).
  - `LeaveDays::count(LeaveType $type, CarbonImmutable $first, CarbonImmutable $last, bool $halfDay, SchoolCalendar $calendar): float` (`$calendar` is `App\Modules\School\Contracts\SchoolCalendar`): 0.5 for a half day (caller checked it is a single school day); `school_days`: `countSchoolDays`; `calendar_days`: days from first to last inclusive (T23).
  - `LeavePolicies::for(LeaveType $type, int $year): ?LeavePolicyVersion`: the version with the greatest `effective_year <= $year`.
  - `StartingLeaveTypes::seedIfNone(): bool` (current school, inside a transaction; does nothing and answers false when the school has any leave type, archived ones included). Its three callers can run at once, so the inserts run in a savepoint (`Transactions::run`); a unique violation on `leave_types_school_id_system_key_unique` (the `uniqueWhere` index, read with `Violation::is`) means another caller seeded first: the savepoint rolls back and it answers false, never a 500. The one seeding path (T50): called when the Leave types screen mounts for a holder of `leave.types.manage`, by the Balances screen's "Grant now" before it opens a year, and by L2's daily job. Never on `School::created`, so creating a school (every test's `twoSchools()` included) writes no leave rows. The types, in this order: Casual leave (`casual`, paid, school days, 10, no carry); Medical leave (`medical`, paid, school days, 10); Earned leave (`earned`, paid, school days, 12, carries forward, cap 90, T21); Paternity leave (`paternity`, paid, school days, 10); Maternity leave (`maternity`, paid, calendar days, 180). Each with one version at the current leave year.
  - `SaveLeaveType::handle(?LeaveType $type, array $input): LeaveType` (`leave.types.manage`): `name` required max 60, unique (case-insensitive, by `name_key`; a racing duplicate is mapped with `Violation::is($e, 'leave_types_school_id_name_key_unique')` to `FieldError('name', 'leave.type.name_taken')`) in the school; `is_paid`; `counting`; and the policy `yearly_days` (0 to 366, a multiple of 0.5), `carries_forward`, `carry_forward_cap` (null = no cap; only with carry-forward), `effective_year` (the current or the next leave year). When the target year's version is unused it is updated; when it is used (`used_at` set) the save is refused `FieldError('effective_year', 'leave.policy.year_opened')` ("This year's leave was already granted. Change it from next year, or adjust each person's balance."); otherwise a version is inserted (T14). `ArchiveLeaveType`/`RestoreLeaveType` (`archived_at`, audited; an archived type takes no new request and gets no new grant; its balances stay).
  - `SaveLeaveYearStart::handle(int $month): void` (`leave.types.manage`): saves the setting (L2 adds the refusal once a year is opened, T17).
  - Screen `leave.types` (`/leave/types`, `can:leave.types.manage`): types in `position` order with paid, counting, this year's days and carry-forward, and archived ones under a filter; Add and Edit (`leave.types.create`, `leave.types.edit`); the leave year start month with its own save.

- [ ] **Step 1: Write the failing tests.**

```php
// LeaveYearTest (pure, dataset rows)
it('puts a date in the right leave year for a January and a July start');
it('counts months left from the joining month to the year end');              // joined 15 July, January start: 6
it('gives 12 months to a joiner with no date or one before the year starts, and 0 after it ends');
// LeaveDaysTest
it('prorates to the nearest half day: 10 days for 6 months is 5, for 1 month is 1, 12 days for 5 months is 5');
it('counts school days for school-day types, skipping weekends and closures');
it('counts every day from first to last for calendar-day types');
it('counts a half day as 0.5');
// LeaveTypesTest
it('seeds the five starting types with their yearly days when the Leave types screen first opens, and only once');
it('creates no leave type when a school is created');                       // T50: no School::created hook
it('seeds once when two callers seed at the same moment, the second answering false');   // RaceConnection
it('refuses a duplicate name in words, ignoring case, and allows it at another school');
it('changes this year\'s days while unused and refuses once the year was opened, offering next year');
it('reads the version in force for a year, the latest at or before it');
it('refuses a cap without carry-forward and days that are not a multiple of 0.5');
it('archives and restores a type, audited');
it('saves the leave year start month and refuses one outside 1 to 12');
it('refuses the screen to a facilitator');
```

- [ ] **Step 2: Run** the three files. Expected: FAIL.
- [ ] **Step 3: Implement.** Migrate the dev database; run `php artisan tinker` only if needed to seed existing dev schools (or wait for L2's job).
- [ ] **Step 4: Light gates** (`npm run build`), then commit `feat(leave): leave types, yearly policies and the leave year`.

---

### Task L2: the leave ledger, the yearly grant and carry-forward, balances and adjustments

**Per-task review: yes** (a balance that does not equal its ledger is an anti-goal; T40).

**Files:**
- Create in `app/Modules/Leave/`: `LedgerKind.php`, `LeaveRequestStatus.php`, migrations `2027_01_12_000012_create_leave_requests_table.php` (the whole table of the Data model, `approvable()` columns and the exclusion constraint included; N11), `..._000013_create_leave_year_openings_table.php`, `..._000014_create_leave_ledger_table.php`, `Models/{LeaveRequest,LeaveYearOpening,LeaveLedgerLine}.php` + factories (`LeaveRequest` a plain model here; L5 makes it `Approvable`), `Ledger/{LeaveLedgerWriter,OpenLeaveYear}.php`, `Queries/LeaveBalances.php`, `Actions/AdjustLeaveBalance.php`, `Jobs/OpenLeaveYears.php`, `Livewire/Balances/{Index,Staff}.php` + views.
- Modify: `Actions/SaveLeaveYearStart.php` (refused `FieldError('month', 'leave.year_start.opened')` once any `leave_year_openings` row exists, T17), `routes/console.php` (daily 00:30 via `ForEachSchool::dispatch(OpenLeaveYears::class)`, named), `module.php` (nav: group `school`, "Leave balances", `leave.balance.view_all`), `Routes/web.php`, `lang/en.json`, `tests/GuardRails/ScreenPermissionsTest.php`, `tests/Support/MutationScope.php` (`App\Modules\Leave\Ledger`), `tests/Support/ArchitectureRules.php` (a new method `ArchitectureRules::leaveLedgerWriters(array $files): list<string>`) + `tests/GuardRails/ArchitectureTest.php` (the rule on the real code and its canary over `SourceFile::snippet` fixtures, as every existing guard rail has).
- Test: `tests/Modules/Leave/LeaveLedgerTest.php`, `tests/Modules/Leave/LeaveYearOpeningTest.php`, `tests/Modules/Leave/LeaveBalancesTest.php`, `tests/Modules/Leave/AdjustLeaveTest.php`, `tests/Modules/Leave/BalanceInvariantTest.php`.

**Interfaces:**
- Produces:
  - `LeaveLedgerWriter` (the only class that creates `LeaveLedgerLine`; an architecture rule fails any other `LeaveLedgerLine::create`/`new LeaveLedgerLine`/`insert` in `app/`): `lock(string $staffId): Staff` (`FOR UPDATE`; throws `NotInTransaction` outside one); `grant(LeaveYearOpening $o, float $days)`, `carryIn(LeaveYearOpening $o, float $days)`, `carryOut(LeaveYearOpening $o, float $days)` (into the previous year, negative), `lapseAtOpening(LeaveYearOpening $o, float $days)`, `take(LeaveRequest $r)`, `lapseRequest(LeaveRequest $r)`, `adjust(string $staffId, LeaveType $type, int $year, float $days, string $note)`. Each asserts the lock is held for that staff id in this transaction.
  - `OpenLeaveYear::handle(Staff $staff, int $year): void` (one transaction, staff row locked), for each not-archived type with a policy for `$year` and no opening yet:
    1. `$policy = LeavePolicies::for($type, $year)`; set its `used_at` if null.
    2. When an opening of `$year - 1` exists: `B` = balance of `$year - 1`; `W` = days of that year's `waiting` requests of the type; `free = max(0, B - W)`; `c = carries_forward ? min(free, cap ?? free) : 0`; post `carryOut(c)` and `lapseAtOpening(free - c)` in `$year - 1` (each only when > 0), and `carryIn(c)` in `$year` (T19).
    3. `g = LeaveDays::proRata(yearly_days, LeaveYear::monthsLeft(joined_on, $year, start))`; `grant(g)` when > 0.
    4. Insert the opening (`granted_days g`, `carried_days c`), unique per (staff, type, year): a second run changes nothing.
  - `OpenLeaveYears` (SchoolJob, daily): `StartingLeaveTypes::seedIfNone()` (T50); then, **only in a school that already has at least one `leave_year_openings` row**, `year = LeaveYear::containing(today)` and opens it for every not-archived staff member whose `joined_on` is null or `<= today` (T20, T21). A school's very first opening is a deliberate "Grant now" on the Balances screen (`leave.types.manage`, confirmed: "This fixes this year's leave days for every type. Check the leave types first."), which runs the same opening synchronously, so the starting types stay editable until the school (and its accountant) confirm them (T21). After that the daily run handles joiners, types added mid-year and each new leave year.
  - `LeaveBalances::for(string $staffId, int $year): list<LeaveBalance>` and `::one(string $staffId, string $typeId, int $year): LeaveBalance`; `LeaveBalance` readonly: `typeId`, `typeName`, `isPaid`, `counting`, `year`, `granted`, `carriedForward` (carry-ins), `adjusted`, `taken` (positive number), `lapsed` (positive), `balance` (sum of every line of that year), `waiting` (days of waiting requests), `available` (`balance - waiting`), `opened` (bool). One grouped query over `leave_ledger` plus one over `leave_requests`.
  - `AdjustLeaveBalance::handle(Staff $staff, LeaveType $type, float $days, string $note): void` (`leave.balance.adjust`): current leave year, which must be opened for that staff and type (`FieldError('days', 'leave.adjust.not_opened')`); `days` non-zero, a multiple of 0.5, between -366 and 366; `note` required max 200; refused when `balance + days < waiting` (`FieldError('days', 'leave.adjust.below_waiting')`). Used for opening balances at go-live (T21).
  - Screens: `leave.balances` (`/leave/balances`, `can:leave.balance.view_all`): staff by name, each name linking to `leave.staff` (T54), one column per type with `available` and `balance`, the year picker, "Grant now". `leave.staff` (`/leave/staff/{staff}`, same permission): per type the balance parts, the ledger lines of the year (date, kind, days, note or the request's dates), and Adjust (only to `leave.balance.adjust`).

- [ ] **Step 1: Write the failing tests.**

```php
// LeaveLedgerTest
it('refuses a ledger line written outside LeaveLedgerWriter');                    // architecture rule on app/: leaveLedgerWriters(...) === []
it('catches a ledger line written outside the writer (canary)');                  // snippets: LeaveLedgerLine::create, new LeaveLedgerLine, ->insert in another Leave class are each reported; the writer's own file is not
it('refuses a writer call without the staff row locked or outside a transaction');
it('lets the app role neither update nor delete a ledger line');
it('refuses a zero, a 0.3 and a grant with no opening at the database');         // the CHECKs, raw inserts as the app role
// LeaveYearOpeningTest
it('opens nothing on the daily run until the school has pressed Grant now once');
it('grants each type its yearly days at the start of the leave year, once however often it runs');
it('refuses changing the leave year start once a year was opened');
it('prorates a joiner by the months left and grants nothing before they join');
it('grants a full year to a staff member with no joined date');
it('carries the earned balance up to the cap and lapses the rest; casual lapses whole');
it('holds back waiting days in the closing year instead of carrying or lapsing them');   // Review Focus 1
it('ends the closed year at 0 once nothing waits');
it('does not carry a negative balance');
it('opens a type added mid-year with its full days');
it('marks the policy version used, so it can no longer be changed');
it('follows a July leave year start');
// LeaveBalancesTest
it('reports granted, carried, adjusted, taken, lapsed, balance, waiting and available per type');
it('keeps each school and each staff member apart');
// AdjustLeaveTest
it('adds and removes days with a required note and refuses going below the waiting days');
it('refuses an adjustment to a facilitator and before the year is opened');
// BalanceInvariantTest
it('keeps every balance equal to the sum of its ledger lines through a random run of opens, asks, approvals, rejections, cancels and adjusts');
```

- [ ] **Step 2: Run** the five files. Expected: FAIL. (`BalanceInvariantTest` and the approval rows of `LeaveYearOpeningTest` use L4 and L5's Actions: write them now marked `->todo()`, and turn them on in L5.)
- [ ] **Step 3: Implement.** Migrate the dev database.
- [ ] **Step 4: Light gates** (`npm run build`), then commit `feat(leave): the leave ledger, the yearly grant and carry-forward, balances and adjustments`.
- [ ] **Step 5: Per-task review** (the controller dispatches it): the one-writer rule, the lock, the year-close arithmetic, the CHECKs, idempotency of the opening. One fix round; re-review if the fix touched `Ledger/`.

---

### Task L3: staff days and check-in

**Per-task review:** no.

**Files:**
- Create in `app/Modules/Leave/`: `StaffDayStatus.php`, `StaffDaySource.php`, migration `2027_01_12_000015_create_staff_attendance_days_table.php`, `Models/StaffAttendanceDay.php` + factory, `Actions/CheckIn.php`, `Queries/StaffDayStatuses.php`, `Http/Api/V1/StaffAttendanceController.php` + `Resources/{StaffDayResource,MyMonthResource}.php`.
- Modify: `Routes/api_v1.php`, `docs/api/openapi-v1.json`, `lang/en.json`.
- Test: `tests/Modules/Leave/CheckInTest.php`, `tests/Modules/Leave/StaffDayStatusesTest.php`.

**Interfaces:**
- Produces:
  - `StaffDayStatuses` (the one place a staff day's status is decided, T32; L4 adds approved leave to it):
    - `forStaff(string $staffId, CarbonImmutable $from, CarbonImmutable $to): list<array{day: CarbonImmutable, school_day: bool, status: 'present'|'leave'|'absent'|'not_marked'|null, source: ?StaffDaySource, checked_in_at: ?CarbonImmutable}>`; `status` is null on a non-school day without a row and for a future day.
    - `forDay(CarbonImmutable $day): array<string, array{status, source, checked_in_at, leave_request_id: ?string}>` for every not-archived staff member who had joined by then (staff id keyed).
    - Order: a `present` row; else approved leave covering the day (L4, through `LeaveRequest`); else a `leave` row; else an `absent` row; else `not_marked` on a school day.
  - `CheckIn::handle(): StaffAttendanceDay` (`staff.attendance.check_in`; the caller's `AccessContext::staffId`, else 403 `leave.not_staff`), T33: today must be a school day (422 `staff_attendance.not_a_school_day`); no row: insert `present`, source `check_in`, `checked_in_at` = now (server time); a row with status `present`: return it unchanged; a `leave` row from `leave_approval`: becomes `present`, `check_in`, now; an office `absent` or `leave` row: 409 `staff_attendance.already_marked` (detail names the mark).
  - `POST schools/{school}/staff-attendance/check-in` → 200 `{"day","status","source","checked_in_at"}` (no `Idempotency-Key`: a second call returns the same day, T33).
  - `GET schools/{school}/staff-attendance/me?month=Y-m` (default this month; not after it) → `{"today": {"day","school_day","status","source","checked_in_at"}, "days": [{"day","school_day","status"}], "counts": {"present","leave","absent","not_marked"}}` (prototype `MyAttendanceTab`).

- [ ] **Step 1: Write the failing tests.**

```php
// CheckInTest
it('checks in once at the server time and answers the same day on a second call');
it('refuses check-in on a weekend and on a holiday');                              // Review Focus 4
it('refuses check-in over an office absent or leave mark, naming it');
it('turns a leave mark written by an approval into present when the person comes in after all');
it('lets a staff member with only a custom role check in');                         // Review Focus 3
it('answers 403 leave.not_staff to a parent-only user and to support');
// StaffDayStatusesTest
it('lists a month: present, absent, leave and not marked on school days, nothing on weekends or after today');
it('ranks a present row above every other source');
it('counts a month for the app');
```

- [ ] **Step 2: Run** both files. Expected: FAIL. **Step 3: Implement**, migrate, regenerate the OpenAPI file (`php artisan api:openapi`). **Step 4: Light gates**, then commit `feat(leave): staff days and check-in from the app`.

---

### Task L4: asking for leave

**Per-task review: yes** (the balance check that keeps a balance from going below zero; T40).

**Files:**
- Create in `app/Modules/Leave/`: `Actions/{AskLeave,CancelLeave}.php`, `Queries/{LeaveOverlaps,LeaveDeciders}.php`, `Http/Api/V1/{LeaveTypesController,BalancesController,MyLeaveController}.php` + `Resources/{LeaveTypeResource,BalanceResource,LeaveRequestResource}.php`.
- Modify: `Queries/StaffDayStatuses.php` (approved leave), `LeaveServiceProvider.php` (morph alias `leave.request`), `Routes/api_v1.php`, `docs/api/openapi-v1.json`, `lang/en.json`.
- Test: `tests/Modules/Leave/AskLeaveTest.php`, `tests/Modules/Leave/LeaveRequestRaceTest.php`, `tests/Modules/Leave/LeaveApiTest.php`.

**Interfaces:**
- Produces:
  - `AskLeave::handle(array $input): LeaveRequest` (`leave.request.create`; client id; the caller's staff record, else `leave.not_staff`). Input: `id`, `leave_type_id`, `from_date`, `to_date`, `half_day` (bool, default false), `reason` (required, trimmed, max 500, `FieldError('reason', 'leave.request.reason_required')` "Please give a short reason."). In one transaction with `LeaveLedgerWriter::lock(staffId)`, refusals in this order (prototype `leaveErrors`, spec, T22 to T25):
    1. type unknown or archived: 422 `leave.type_unavailable`;
    2. `to_date < from_date`: 422 `leave.request.dates_reversed` ("The last day is before the first day.");
    3. `from_date` in a leave year before the current one, or more than one leave year ahead: 422 `leave.request.outside_leave_year`; the request's leave year (that of `from_date`) is not opened for this staff member and type: 409 `leave.request.year_not_open`, with one of two details: when the school has no `leave_year_openings` row at all (no "Grant now" yet, T21), "Leave days for this year are not set up yet. Ask the office."; otherwise "Leave for {year} opens on {date}. Ask again from then." (this also covers a type added today and the minutes before the 00:30 run on a year's first day); span over 366 days: 422 `leave.request.too_long`. A request may cross the year start (a long maternity leave does) and is charged wholly to its first day's year (T22, T51);
    4. no school day from first to last: 422 `leave.request.no_school_day` ("These dates fall on a weekend or a holiday. They are not counted as leave.");
    5. `half_day` with `from_date != to_date` or that day not a school day: 422 `leave.request.half_day_single_day`;
    6. overlap with the staff member's waiting or approved request: 409 `leave.request.overlaps` (detail: "You already have a {waiting|approved} request for {range}.");
    7. `days > LeaveBalances::one(...)->available` for the request's leave year (that of `from_date`): 409 `leave.request.over_balance` (detail: "This is {days}, but you have {available} of {type} left{ after your waiting requests}."). A year not opened never reaches this step (refusal 3).
    Stores `days` (`LeaveDays::count`), `leave_year`, `status waiting`, `submitted_by_user_id` = the caller, `submitted_at`. After save, notifies each of `LeaveDeciders::staffIds()` except the requester through `Audiences::staff(id)` with `leave.request_submitted`: title "Leave request", body "{name} asked for {days} of {type, lower case}, {range}." (prototype), target `leave.request`.
  - `CancelLeave::handle(LeaveRequest $r): void` (own request only, else 404): in one transaction, `LeaveLedgerWriter::lock(staffId)` first, then the request re-read `FOR UPDATE` (the same lock order as `AskLeave` and `ApproveLeave`, T52); `waiting` only, else 409 `leave.request.not_waiting`; `status cancelled`, `cancelled_at`. When the request's leave year is already closed (an opening of the next year exists for that type), `LeaveLedgerWriter::lapseRequest` (T19).
  - `LeaveDeciders::staffIds(): list<string>`: not-archived staff whose roles (any, custom included) hold `leave.request.decide` (staff_roles joined to `school_role_permissions`).
  - `LeaveOverlaps::during(CarbonImmutable $first, CarbonImmutable $last, string $exceptStaffId): list<array{staff_id: string, name: string, type: string, from_date: string, to_date: string, half_day: bool, status: 'approved'|'waiting'}>`, ordered by first day then name (T29; L5 shows it).
  - API: `GET leave/types` → `[{"id","name","is_paid","counting"}]` (not archived, by position); `GET leave/balances?year=` (default current) → `{"year","from","to","types": [BalanceResource]}` with every `LeaveBalance` field; `GET leave/requests` (newest first, `CursorPage`, `newestFirst: true`); `POST leave/requests`; `GET leave/requests/{request}`; `POST leave/requests/{request}/cancel` (idem). `LeaveRequestResource`: `{"id","type": {"id","name"},"from_date","to_date","half_day","days","reason","status","asked_at","decided_at","decided_by","decision_note"}`.

- [ ] **Step 1: Write the failing tests.**

```php
// AskLeaveTest
it('asks for three school days over a weekend and stores 3 days, waiting');
it('stores 0.5 for a half day and refuses a half day over two days or on a holiday');
it('refuses reversed dates, a span with no school day, a first day in a past leave year or two years ahead, and a span over 366 days');   // Review Focus 4
it('refuses a first day in next leave year with year_not_open, naming when it opens, and takes it once the clock moves into that year and the daily job has opened it');   // T51; never by calling OpenLeaveYear for next year early, which would close the current year
it('refuses year_not_open with the "not set up yet" detail before the school\'s first Grant now, and for a type added today before it is opened');
it('counts calendar days for maternity leave, crossing the year start against the first day\'s year');
it('refuses an overlap with a waiting or approved request, and allows one over a rejected or cancelled request');
it('refuses more days than the balance minus waiting requests, naming what is left');
it('refuses an archived type with leave.type_unavailable');
it('needs a reason');
it('tells the principal and the school admin, never the requester');
it('lets the staff member cancel while waiting only');
it('keeps the stored days when a holiday is added later');                         // T24
// LeaveRequestRaceTest (RaceConnection, as the fee races)
it('refuses the second of two simultaneous requests that together exceed the balance');   // Review Focus 2
it('refuses the second of two simultaneous overlapping requests at the exclusion constraint');
it('serialises a cancel and an approval of the same request: one wins, the other is refused not_waiting, and no taken line stands on a cancelled request');   // T52
// LeaveApiTest
it('lists types, my balances and my requests newest first, and nothing of another staff member');
it('repeats a create with the same id as the same request');
it('needs Idempotency-Key to cancel and replays the stored answer');
it('documents every route in the committed OpenAPI file');
```

- [ ] **Step 2: Run** the three files. Expected: FAIL.
- [ ] **Step 3: Implement**, regenerate the OpenAPI file.
- [ ] **Step 4: Light gates**, then commit `feat(leave): staff ask for leave in the app, checked against the balance`.
- [ ] **Step 5: Per-task review:** the refusal order, the lock (in `AskLeave` and `CancelLeave`), the overlap constraint, the available-balance arithmetic. One fix round; re-review if the fix touched `AskLeave`, `CancelLeave` or `LeaveBalances`. The cancel-versus-approve race row is written here with `->todo()` and turned on in L5, once `ApproveLeave` exists.

---

### Task L5: deciding leave

**Per-task review: yes** (it writes the `taken` line and decides an approval; T40).

**Files:**
- Create in `app/Modules/Leave/`: `Actions/{ApproveLeave,RejectLeave}.php`, `Queries/LeaveApprovalsQuery.php`, `Approvals/LeaveRequestsQueue.php`, `Contracts/{LeaveApprovals,LeaveRequestView}.php`, `Support/LeaveApprovalsService.php`, `Livewire/Requests/{Index,Show}.php` + views.
- Modify: `Models/LeaveRequest.php` (implements `Approvable`; rule `new ApprovalRule(LeavePermission::REQUEST_DECIDE)`; N11), `module.php` (`approvals => [LeaveRequestsQueue::class]`; nav group `home`, "Leave requests", `leave.request.decide`), `LeaveServiceProvider.php` (binds `LeaveApprovals`), `app/Platform/Authorization/PermissionRegistry.php` (`APPROVALS_VIEW` for `school_admin` in `PLATFORM_GRANTS`, N8), `tests/Platform/Authorization/PermissionRegistryTest.php`, `Routes/web.php`, `lang/en.json`, `tests/GuardRails/ScreenPermissionsTest.php`; turn on L2's `->todo()` rows and L4's cancel-versus-approve race row.
- Test: `tests/Modules/Leave/DecideLeaveTest.php`, `tests/Modules/Leave/LeaveApprovalsContractTest.php`, `tests/Modules/Leave/LeaveRequestsScreenTest.php`.

**Interfaces:**
- Produces:
  - `ApproveLeave::handle(LeaveRequest $r, ?string $note): void` and `RejectLeave::handle(LeaveRequest $r, string $reason): void`: `ApprovalGuard::assertMayDecide($r)` first (`ApprovalRefused` becomes 403 `leave.request.not_yours_to_decide`; the maker never decides their own, so the principal's own leave goes to the school admin, T27); then `LeaveLedgerWriter::lock`, the request re-read `FOR UPDATE`; only `waiting` (409 `leave.request.not_waiting`). Note max 500; the reject reason required (T28).
    - Approve: re-checks `days <= LeaveBalances::one(...)->balance` for its year (409 `leave.request.over_balance`); `LeaveLedgerWriter::take($r)`; `status approved`, decision columns. When the request covers today and today is a school day: today's `staff_attendance_days` row is created or set to `leave`, source `leave_approval`, unless it is `present` (spec; prototype `decideLeave`; T31).
    - Reject: `status rejected`, decision columns; `lapseRequest` when its leave year is closed (T19).
    - Both notify the staff member (`Audiences::staff`) with `leave.request_decided`: title "Leave approved" or "Leave not approved"; body "{Type} for {range} ({days}) was approved by {decider}." or "... was not approved by {decider}. Your {type} balance is unchanged.", then " Note: {note}" when given (prototype); email subject "Your leave request was decided" (S14 style, no name); target `leave.request`.
  - `LeaveApprovalsQuery::waiting(AccessContext $a): Builder<LeaveRequest>` (waiting, not the caller's own, oldest first day first) and `::decided(...)` (newest decision first); `LeaveRequestsQueue extends ModuleQueue` (as `Payables\Approvals\BillsQueue`): `public const array MODELS = [LeaveRequest::class]` (`ApprovalQueuesTest` requires it of every queue class), `KEY = 'leave.requests'` and `ROUTE = 'leave.approvals'` (both start with the module key `leave`, as that test requires), `PERMISSION = LeavePermission::REQUEST_DECIDE`; `count()` is `LeaveApprovalsQuery::waiting(...)->count()`.
  - Decision detail (web page and `LeaveRequestView` alike): the staff member's name and current position, type, dates, days, half day, asked at, reason; the type's balance (`granted + carried`, `taken`, `waiting` including this one, "left if approved" = `balance - days`); who else is on leave from `LeaveOverlaps::during` (prototype shows only the first day; the spec says "those days", T29).
  - **`App\Modules\Leave\Contracts\LeaveApprovals`** (exactly as part 3's "Needs from Part 2" item 2; implemented by `Support\LeaveApprovalsService`, bound in the provider; current school, the signed-in user's access):
    - `waiting(): list<LeaveRequestView>`: `LeaveApprovalsQuery::waiting` (requests the current user may decide, never their own, oldest first day first); empty without `leave.request.decide`.
    - `decided(int $limit): list<LeaveRequestView>`: newest decision first, at most `$limit`.
    - `find(string $requestId): ?LeaveRequestView`: null when not in this school (RLS) or not a uuid.
    - `decide(string $requestId, bool $approve, ?string $note): LeaveRequestView`: runs `ApproveLeave` or `RejectLeave` (their permission check, refusals and problem codes, the ledger, today's mark, telling the staff member); a missing request is 404 `Problem`; a reject with an empty note answers the reject Action's refusal (`FieldError('note', 'leave.request.reason_required')`, which part 3's API maps as its validation).
    - `queueKey(): ?string`: `'leave.requests'`.
  - **`App\Modules\Leave\Contracts\LeaveRequestView`**: `final readonly class LeaveRequestView { __construct(public string $id, public string $staffId, public string $staffName, public ?string $position, public string $leaveTypeName, public CarbonImmutable $firstDay, public CarbonImmutable $lastDay, public bool $halfDay, public string $days, public string $reason, public CarbonImmutable $askedAt, public string $status, public ?string $decidedByName, public ?CarbonImmutable $decidedAt, public ?string $decisionNote, public string $entitled, public string $used, public string $waiting, public string $leftIfApproved, public array $alsoOnLeave) }`. `firstDay`/`lastDay` are the request's `from_date`/`to_date`; `days` and the balance figures are decimal strings with one decimal only when needed (`"1.5"`, `"10"`); `entitled` = granted + carried forward + adjusted of that year, `used` = taken, `waiting` = waiting days including this request while it waits, `leftIfApproved` = balance minus this request's days while it waits, else the balance; `status` one of `waiting`, `approved`, `rejected`, `cancelled`; `alsoOnLeave` a `list<string>` of names (approved or waiting over any of its days).
  - Part 2 builds no leave decision API (T46); part 3's `overview/leave-requests` routes call this contract.
  - Web: `leave.approvals` (`/leave/requests`, `can:leave.request.decide`): Waiting and Decided tabs; `leave.requests.show` (`/leave/requests/{request}`): the detail with Approve (optional note) and Reject (reason required), each confirmed.

- [ ] **Step 1: Write the failing tests.**

```php
// DecideLeaveTest
it('approves: writes one taken line, the balance drops by the days, and the staff member is told in the inbox, by push and by email');
it('rejects with a required reason and leaves the balance unchanged');
it('refuses the requester deciding their own leave, even as principal, and lets the school admin decide it');   // T27
it('refuses a facilitator and a second decision');
it('refuses approval when the balance no longer covers it');
it('sets today\'s mark to leave when the approved leave covers today, unless already checked in');
it('overwrites an office absent mark today with leave');
it('takes a closed year\'s held-back days on approval and lapses them on rejection, ending the year at 0');       // Review Focus 1
it('lists who else is on leave or waiting over any of the days, not only the first');
it('counts waiting requests for the approvals inbox, never the viewer\'s own');
// LeaveApprovalsContractTest
it('lists waiting requests for a decider, never their own, oldest first day first, and nothing without leave.request.decide');
it('lists decided requests newest first up to the limit');
it('finds a request of this school and answers null for another school\'s id');
it('decides through the same Actions: the taken line, today\'s mark and the staff member told, with the Action\'s refusals');
it('fills LeaveRequestView with decimal strings: 1.5 days, entitled, used, waiting and left if approved');
it('answers queueKey leave.requests');
it('gives approvals.view to exactly the roles that may decide a queue');           // InboxTest stays green (N8)
// LeaveRequestsScreenTest
it('shows the waiting queue, the detail with balance and who else is away, and decides from the page');
```

- [ ] **Step 2: Run** the three files and L2's `BalanceInvariantTest`. Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Light gates** (`npm run build`), then commit `feat(leave): the principal decides leave on the web, and part 3's approvals contract; the staff member is told`.
- [ ] **Step 5: Per-task review:** the guard, the taken line, the closed-year path, today's mark, notifications, the contract's figures. One fix round; re-review if the fix touched an Action that writes the ledger.

**Phase L end** (after L5): `/simplify` on the phase diff; minors fixed together; full gates; the seed sweeps (the demo seed, if it covers modules, gains leave types, a year opening for its staff and two requests); mutation testing (scope gains `App\Modules\Leave\Ledger` and `Support`); the whole-phase review by Fable (balance integrity end to end, the approval guard, check-in rules, tenancy of every Leave route), and one fix wave.

---

## Phase D: staff today, roll call and the hand-over (Tasks D1 to D3)

### Task D1: office marking, staff today and the home card

**Per-task review:** no (no ledger line, no approval).

**Files:**
- Create in `app/Modules/Leave/`: `Actions/MarkStaffDay.php`, `Contracts/{StaffToday,StaffTodayView,StaffTodayRow}.php`, `Support/{StaffTodayFromDays,StaffTodayHomeCard}.php`, `Livewire/StaffAttendance/Index.php` + view.
- Modify: `LeaveServiceProvider.php` (binds `StaffToday`), `module.php` (`homeCards`; nav group `school`, "Staff attendance", `staff.attendance.view`), `Routes/web.php`, `lang/en.json`, `tests/GuardRails/ScreenPermissionsTest.php`.
- Test: `tests/Modules/Leave/StaffTodayTest.php`, `tests/Modules/Leave/MarkStaffDayTest.php`, `tests/Modules/Leave/StaffAttendanceScreenTest.php`.

**Interfaces:**
- Produces (part 3 uses the contract, see "Interfaces for Part 3"):
  - **`App\Modules\Leave\Contracts\StaffToday::on(CarbonImmutable $date): StaffTodayView`** (exactly as part 3's "Needs from Part 2" item 1), implemented by `Support\StaffTodayFromDays` over `StaffDayStatuses::forDay`: current school, not-archived staff who had joined by `$date`, school days as `SchoolCalendar` says.
  - **`final readonly class StaffTodayView { /** @param list<StaffTodayRow> $present @param list<StaffTodayRow> $onLeave @param list<StaffTodayRow> $notMarked @param list<StaffTodayRow> $absent */ __construct(public array $present, public array $onLeave, public array $notMarked, public array $absent = []) }`**: part 3's three lists in its order, plus one trailing `absent` list with a default, so part 3's reads and constructor calls are unchanged (T45). Each list by name. A person checked in (or marked present) is in `present`; else approved leave covering the date (or an office leave mark) puts them in `onLeave`; else an office absent mark in `absent`; else `notMarked` on a school day; on a non-school day `notMarked` is empty (T32). `StaffTodayView::counts(): array{present: int, on_leave: int, absent: int, not_marked: int}`.
  - **`final readonly class StaffTodayRow { __construct(public string $staffId, public string $name, public ?string $position, public ?CarbonImmutable $checkedInAt, public bool $markedByOffice, public ?string $leaveTypeName, public ?CarbonImmutable $leaveUntil) }`** (part 3's fields exactly; `position` the current `StaffPosition` title; `markedByOffice` when the day's row has source `office`; `leaveTypeName`/`leaveUntil` from the approved request covering the date; both null for an office leave mark).
  - `MarkStaffDay::handle(Staff $staff, CarbonImmutable $day, StaffDayStatus $status): StaffAttendanceDay` (`staff.attendance.mark`): `$day` a school day not after today (`FieldError('day', ...)`); upsert with source `office`, `marked_by_user_id`; `checked_in_at` kept (T34). Audited (`Auditable`). Never touches the ledger.
  - Screen `leave.staff_attendance` (`/staff-attendance?day=`, `can:staff.attendance.view`): the board's four groups with counts (prototype `StaffTodayScreen`): name, position, "in at 07:52", "marked by the office", "Casual leave, until 14 March"; Present, Absent and Leave buttons per row for `staff.attendance.mark` holders.
  - `StaffTodayHomeCard` (`HomeCard`, permission `staff.attendance.view`): title "Staff today"; items Present, On leave, Absent, Not marked yet, each a count linking to the screen (spec "Overview" on the web).

- [ ] **Step 1: Write the failing tests.**

```php
// StaffTodayTest
it('sorts staff into present with times, on leave with type and last day, absent and not marked');
it('keeps someone checked in on a day of approved leave in present');
it('builds StaffTodayView with only part 3\'s three named arguments');             // T45: the absent default
it('shows approved leave as on leave without any mark row');
it('lists nobody as not marked on a weekend');
it('leaves out archived staff and those who join later');
// MarkStaffDayTest
it('marks present, absent or leave for today and a past school day, shown as by the office and audited');
it('refuses a future day and a non-school day');
it('keeps the check-in time when the office overwrites a check-in');
it('never writes a ledger line');
// StaffAttendanceScreenTest
it('shows the home card counts to the principal and the school admin, not to a facilitator');
it('marks from the screen and refuses marking to someone with view only');
```

- [ ] **Step 2: Run** the three files. Expected: FAIL. **Step 3: Implement.** **Step 4: Light gates** (`npm run build`), then commit `feat(leave): the office marks staff attendance; staff today on the school home`.

---

### Task D2: a class facilitator on approved leave hands roll call to the principal

**Per-task review:** no.

**Files:**
- Create: `app/Modules/Leave/Contracts/StaffAway.php`, `app/Modules/Leave/Support/StaffAwayFromLeave.php`.
- Modify: `app/Modules/Leave/LeaveServiceProvider.php` (binds it), `app/Modules/Attendance/module.php` (`dependsOn` += `'leave'`, T2), `app/Modules/Attendance/Queries/RollCallTaker.php` (the body of `isAway` only), `tests/Modules/Attendance/RollCallTakerTest.php` (new rows).
- Test: `tests/Modules/Leave/StaffAwayTest.php`, `tests/Modules/Attendance/RollCallTakerTest.php`.

**Interfaces:**
- Consumes: `RollCallTaker::forSection`, `sectionsFor` (part 1 B1), unchanged.
- Produces:
  - `Leave\Contracts\StaffAway::isAwayOn(string $staffId, CarbonImmutable $date): bool`: true when an approved, full-day request covers `$date`, or the day has an office `leave` mark; a half-day leave and an `absent` mark are not away (T35).
  - `RollCallTaker::isAway` body: `return app(StaffAway::class)->isAwayOn($staffId, $date);` (N3).

- [ ] **Step 1: Write the failing tests.**

```php
// StaffAwayTest
it('is away on a day of approved full-day leave and on an office leave mark');
it('is not away on waiting, rejected or half-day leave, or an absent mark');
// RollCallTakerTest (rows added to part 1's file)
it('hands a section to the principal on a day its class facilitator is on approved leave');
it('gives it back the day after the leave ends');
it('leaves the facilitator\'s sections out of sectionsFor while away, and the principal\'s list gains them');
it('keeps the class facilitator for a half-day leave');
```

- [ ] **Step 2: Run** both files. Expected: FAIL. **Step 3: Implement.** **Step 4: Light gates**, then commit `feat(attendance): a class facilitator on approved leave hands roll call to the principal`.

---

### Task D3: the API description checked, the records, and the merge with part 3

**Per-task review:** no. **Side by side:** no (last).

**Files:**
- Modify: `docs/api/openapi-v1.json` (regenerated, read by hand), `docs/ARCHITECTURE.md` (§5.1: the Leave module owns `staff_attendance_days`; the ledger's real foreign keys; policy versions by leave year frozen once used, one entitlement for every employment type (T16); the year close; the added columns of T44 and `decided_by` as the approvable columns; §3.13: leave requests are approvable), `docs/HANDOFF.md` (where part 2 stands; the interfaces for part 3; the worktree's database name), `docs/ROADMAP.md` (Stage 2 progress line).
- Test: none new; the full gates.

- [ ] **Step 1: Read the generated description end to end.** Every part 2 route is there with its permission's 403, its problem codes, request body and response; no CID, bank account, phone or email of another person appears in any response. Fix a controller docblock that leaves a gap and regenerate.
- [ ] **Step 2: Update the three docs** (plain words, no em dashes).
- [ ] **Step 3: Merge with part 3.** If part 3 is already on `main`: rebase this worktree's branch onto it; resolve each file of "Shared files with Part 3" by its rule there; regenerate `docs/api/openapi-v1.json`; run the full gates with `TEST_DB_NAME=sms_test_b`. If part 3 is not yet merged, leave a note in HANDOFF that part 3's builder does this step.
- [ ] **Step 4: Full gates** and commit `docs: part 2 of Stage 2 recorded; the API description checked`.

**Phase D end** (after D3): `/simplify` on the phase diff; minors fixed together; full gates; mutation testing; the whole-phase review by Fable over the staff board, the roll-call hand-over and the whole of part 2's API surface, and one fix wave. Then the owner confirms the Ledger's rulings.

---

## Interfaces for Part 3

Every name below exists when part 2 is done. Part 3 declares `'leave'` in its module's `dependsOn` and imports only these `Leave\Contracts\` names (Leave is a feature module, so its `Models\` and root enums are not readable; part 1 S46, S47). Part 3's `Http` files name none of them: an Overview Query or Action wraps each contract and hands its controllers Overview's own arrays.

| Need | Use | Defined in |
|---|---|---|
| Staff today (part 3's G2, item 1 of its "Needs from Part 2") | `App\Modules\Leave\Contracts\StaffToday::on(CarbonImmutable $date): StaffTodayView`; `StaffTodayView(list<StaffTodayRow> $present, $onLeave, $notMarked, $absent = [])` with `counts()`; `StaffTodayRow(staffId, name, ?position, ?checkedInAt, bool markedByOffice, ?leaveTypeName, ?leaveUntil)` | D1 |
| Leave approvals in the principal's app (part 3's G3, item 2) | `App\Modules\Leave\Contracts\LeaveApprovals`: `waiting(): list<LeaveRequestView>`, `decided(int $limit): list<LeaveRequestView>`, `find(string $requestId): ?LeaveRequestView`, `decide(string $requestId, bool $approve, ?string $note): LeaveRequestView`, `queueKey(): ?string` (`'leave.requests'`); `LeaveRequestView` exactly as part 3 lists it. Part 3's `overview/leave-requests` routes are the app's only leave decision routes (T46) | L5 |
| The permission part 3's routes declare (item 2, its N7) | `leave.request.decide`, in Leave's manifest | P1 |
| Is a staff member away (on leave) on a date | `App\Modules\Leave\Contracts\StaffAway::isAwayOn(string $staffId, CarbonImmutable $date): bool` | D2 |
| Waiting leave in the web approvals inbox | queue `leave.requests`, page `leave.approvals` | L5 |
| Who took roll call when the class facilitator is on leave | part 1's `App\Modules\Attendance\Contracts\RollCallTakers` (`takerOf`, `sectionIdsOf`), backed by `RollCallTaker`, whose `isAway` now answers from `StaffAway` | D2 |
| Notification targets the app routes on | `target_kind` `leave.request` (record id = the request) and `people.staff` (the staff member); types `leave.request_submitted`, `leave.request_decided`, `people.staff_contract_ending`, `people.staff_probation_ending` | P1 |
| Permissions | `staff.attendance.check_in`, `staff.attendance.view`, `staff.attendance.mark`, `leave.request.create`, `leave.request.decide`, `leave.types.manage`, `leave.balance.view_all`, `leave.balance.adjust`, `people.staff.private` | P1 |

## Shared files with Part 3

Part 2 touches these files that part 3 may also touch. Each is merged by part 1's S40 rule when the later of the two parts lands on `main` (D3 Step 3 here, or part 3's matching step).

This table and part 3's "Shared files with Part 2" list the same rows (every path either plan names under Create or Modify outside its own module, checked by intersecting both plans' lists on 2026-12-13). A row one part only touches is kept so the later builder knows it needs no merge.

| File | Part 2 changes (task) | Part 3 changes (task) | Merge rule |
|---|---|---|---|
| `backend/lang/en.json` | new keys only (every task) | new keys only (every task) | union of keys; a key both add with different text is a conflict to settle by reading both screens |
| `docs/api/openapi-v1.json` | regenerated (L3, L4, D3) | regenerated (F3, F4, G1 to G4) | never hand-merged: rebase, then `php artisan api:openapi` |
| `backend/app/Platform/Http/ProblemCodes.php` | constants and `ALL` entries (P1) | constants and `ALL` entries (F1) | union of constants and of `ALL`, sorted as the file sorts them |
| `backend/app/Platform/Authorization/PermissionRegistry.php` | `EVERY_STAFF_ROLE` += `staff.attendance.check_in`, `leave.request.create` (P1); `PLATFORM_GRANTS['school_admin']` += `APPROVALS_VIEW` (L5, N8) | `NOT_OFFERED` += `fees.child.view`, `fees.claim.create` (F1) | union of list items per constant; each constant keeps both sides' entries |
| `backend/tests/Platform/Authorization/PermissionRegistryTest.php` | the pinned role map (P1, L5) | the pinned role map (F1) | union per role, sorted |
| `backend/tests/GuardRails/ScreenPermissionsTest.php` | pinned screens and forms (P2 to P4, L1, L2, L5, D1) | pinned screens and forms (F6) | union of rows |
| `backend/tests/Support/MutationScope.php` | `App\Modules\Leave\Ledger`, `App\Modules\Leave\Support` (L1, L2) | `App\Modules\Overview\Actions` and the claim classes if not covered (F5, phase ends) | union of namespaces |
| `backend/tests/GuardRails/ArchitectureTest.php` | L2's one-ledger-writer test and canary (new `it(...)` blocks) | none | keep part 2's blocks; the core-tier pin (`expect($core)->toBe(['people', 'school'])`) is edited by neither part (T48) |
| `backend/tests/Support/ArchitectureRules.php` | `leaveLedgerWriters()` (L2) | none | keep part 2's method |
| `backend/tests/Platform/Settings/RolesScreenTest.php` | none (its group-label test reads every manifest, so `settings.roles.group.leave` in `lang/en.json` is enough) | none (same, `settings.roles.group.overview`) | none |
| `backend/routes/console.php` | two schedules, `RemindStaffEndDates` (P5), `OpenLeaveYears` (L2) | none | keep part 2's lines |
| `backend/routes/api.php` | none (Leave's own `Routes/api_v1.php`) | the signed app file route (F2) | keep part 3's line |
| `backend/bootstrap/app.php` | none | alias `school.signed` and its priority (F2) | keep part 3's lines |
| `backend/app/Modules/People/module.php` and People's other files | one permission, two notification types (P1); profile files (P2 to P5) | none | keep part 2's |
| `backend/app/Modules/Attendance/module.php` | `dependsOn` += `'leave'` (D2) | none (P34) | keep part 2's |
| `backend/app/Modules/Attendance/Queries/RollCallTaker.php`, `backend/tests/Modules/Attendance/RollCallTakerTest.php` | `isAway`'s body; new rows (D2) | none (uses the `RollCallTakers` contract only) | keep part 2's |
| `backend/app/Modules/Fees/module.php`, `backend/app/Modules/Fees/**`, `backend/tests/Support/Money/Operations.php` | none | F1 to F7 | keep part 3's |
| `backend/app/Modules/Overview/module.php` | none | created (F1); `dependsOn` += `'leave'` in G2, which is built only after part 2 is on `main` | keep part 3's; G2's line needs part 2 merged first |
| Navigation (`app/Platform/Ui/NavItem.php`) | none: Leave's and People's own manifests only, no new group (T38) | none: the claims entry joins the `fees` group | none |
| `docs/ARCHITECTURE.md`, `docs/HANDOFF.md`, `docs/ROADMAP.md` | D3's sections | G4's sections | by hand: each part edits its own sections; the later part keeps both |

Migrations cannot collide: part 2's are dated `2027_01_12_*`, part 3's `2027_01_20_*` (T4). Both migrate the one dev database (see Global Constraints; T55). Part 3's G2 and G3 are built only once part 2 is on `main`; if part 3 lands first, part 2's D3 does the merge as above.

---

## Task summary

| Task | Deliverable | Needs | Per-task review |
|------|-------------|-------|-----------------|
| P1 | Leave module; all registrations | part 1 | no |
| P2 | CID, employment type, end dates, qualifications, staff page | P1 | no |
| P3 | Position and bank account history | P2 | no |
| P4 | Staff documents | P2 | no |
| P5 | End date reminders | P2 | no |
| L1 | Leave types, policies, leave year | P1 | no |
| L2 | Ledger, yearly grant and carry-forward, balances, adjust | L1 | **yes** |
| L3 | Staff days and check-in | P1 | no |
| L4 | Asking for leave | L2, L3 | **yes** |
| L5 | Deciding leave | L4 | **yes** |
| D1 | Office marking, staff today, home card | L5 | no |
| D2 | Roll call hand-over (`isAway`) | L5 | no |
| D3 | API description checked, docs, merge | all | no |

One builder works through part 2 in order (rule 5: it runs side by side with part 3, which shares only the files listed above). The builder uses `TEST_DB_NAME=sms_test_b` throughout.

---

## Ledger

The working records are in `.superpowers/sdd/2026-12-12-stage-2-part-2/` (progress.md, ledger.md and each task's report).

### Rulings made in planning, for the owner

| # | Ruling | Cost if wrong |
|---|--------|---------------|
| T1 | Leave is a new module `Leave`, always on (a feature module with no switch, T48); it also owns `staff_attendance_days` (ARCH listed it with People), so approving leave and writing today's mark are one transaction. | Low: moving the table later is a rename. |
| T2 | Attendance's manifest declares `leave` as a dependency, and `isAway` resolves `StaffAway` with `app()` inside its body; nothing else in `RollCallTaker` changes. | None. |
| T3 | What other modules read of Leave is three `Leave\Contracts\` interfaces (`StaffAway`, `StaffToday`, `LeaveApprovals`, with their view classes), since the architecture rules let no module read another's `Queries\`. | None. |
| T4 | Part 2's migrations are dated `2027_01_12_*`; its test database is `sms_test_b` (part 3 has `2027_01_20_*` and `sms_test_fees`). | None. |
| T5 | A staff CID is stored as a student CID is (encrypted, blind index, unique among the school's staff). Only holders of `people.staff.private` see it in full or change it; others see the last four characters. | Low. |
| T6 | Employment type is optional (existing staff have none): permanent, contract, part-time, visiting. | Low: the office fills it in as it edits. |
| T7 | Qualifications are free text (up to 2,000 characters), not a table. | Low: a structured list later starts from text. |
| T8 | Position and bank account are dated history rows; the one in force today is the latest dated on or before today; a second change on the same date updates that day's row. | Low. |
| T9 | The bank is one of six Bhutan banks (Bank of Bhutan, Bhutan National Bank, Druk PNB, T Bank, Bhutan Development Bank, DK Bank). | Low: a new bank is one enum case and a label. |
| T10 | A bank account change obeys "nobody changes a record stronger than they are", as a contact change does (it will steer salaries in Stage 6). | Low. |
| T11 | New permission `people.staff.private` (school admin, support): the CID in full, the bank account and documents. The principal sees none of them. | Low to medium: the principal may want to read contracts; a tick on the Roles screen gives it. |
| T12 | Staff documents are voided with a reason, never deleted; five kinds; an expiry date is stored and shown, with no reminder. | Low. |
| T13 | Contract and probation reminders: one per staff member, kind and end date, sent on the first daily run within 30 days of the date (so a missed run or a short notice still reminds, and a changed date reminds again); to every principal, inbox and push, no email. | Low. |
| T14 | Leave policy versions are per leave year (`effective_year`), editable until a year opening uses them, then frozen by the database; a change after that goes to next year, and this year's balances are fixed by adjustments. ARCH §3.8's draft and publish become "unused" and "used". | Medium: if the accountant's numbers arrive after the school pressed "Grant now" (T21), each person's balance for that year is adjusted by hand. |
| T15 | Paid or unpaid and how days are counted belong to the type, not the yearly version. | Low. |
| T16 | One entitlement per type for every staff member, whatever the employment type or gender (no rule like maternity for women only). | Low to medium: a per-employment-type entitlement (ARCH mentions it) is a column and a picker later. |
| T17 | The leave year starts on the first of a month chosen by the school (default January) and is named by the calendar year it starts in; the month can be changed only before any year is opened. | Low. |
| T18 | Ledger lines point at their request or year opening by real columns, not ARCH's `source_type`/`source_id`. Days are `numeric(5,1)`, multiples of 0.5, never 0. | None. |
| T19 | At the year start: the old year's balance minus its waiting days carries forward up to the cap (when the type carries forward) and the rest lapses; waiting days stay in the old year, then are taken if approved or lapsed if rejected or cancelled. A negative balance is not carried. Every closed year ends at 0. | Low. |
| T20 | Pro-rata: yearly days × months left (counting the joining month) ÷ 12, to the nearest half day, halves rounding up. No joined date means a full year; someone joining later is granted on the day they join; a type added mid-year is granted in full. | Low: for the accountant to confirm. |
| T21 | A school's first leave year is opened only by a confirmed "Grant now" on the Balances screen, so the starting types stay editable until the school confirms them; after that the opening runs daily at 00:30 (joiners, types added mid-year, each new leave year). Starting types are seeded when the Leave types screen first opens, by "Grant now" and by the daily run, for a school with none (T50). Earned leave's starting cap is 90 days (the spec gives none). Opening balances at go-live are entered as adjustments with a note. | Low: the cap is editable; for the accountant. |
| T22 | A request's first day must fall in the current leave year or the next, and its leave year must be opened for the person and type (T51); earlier days of the current year are allowed (sick leave recorded afterwards); the whole request counts against its first day's year, even across the year start; at most 366 days. | Low. |
| T23 | Every request must include a school day. School-day types count school days; calendar-day types count every day from first to last. A half day is 0.5, on one school day, for any type. | Low. |
| T24 | A request's days are fixed when asked; a holiday added later does not change them (the office adjusts). | Low. |
| T25 | Every type is checked against its balance, unpaid ones too. | Low: an unpaid type needs a large yearly number. |
| T26 | Asking and deciding lock the staff member's row, so two requests at once cannot overdraw; approval checks the balance again; overlaps are refused by the database too. | None. |
| T27 | Deciders by default are the principal and the school admin; nobody decides their own request (the approvals guard), so the principal's leave goes to the school admin. New requests notify every decider except the requester. | Low. |
| T28 | Rejecting needs a reason; approving takes an optional note (prototype). | None. |
| T29 | "Who else is on leave" lists anyone with approved or waiting leave on any of the request's days, marked which (the prototype checked the first day only). | None. |
| T30 | Approved leave cannot be cancelled in part 2 (the spec lets staff cancel only while waiting). A mistake is corrected by an adjustment and office marks. | Medium: a cancelled trip means two manual steps for the office. |
| T31 | Approval writes the leave mark for today only (the spec), not for past days of a late request; every report reads approved leave directly, so past days still show as on leave. | Low. |
| T32 | A staff day's status: checked in or marked present first, then approved leave, then an office leave mark, then an office absent mark, else not marked. A weekend or holiday is never "not marked". | Low. |
| T33 | Check-in records the server's time, on school days only; a second check-in returns the first (no `Idempotency-Key`). Coming in on a day of approved leave turns that day's leave mark into present; an office mark of absent or leave refuses check-in until the office changes it. | Low. |
| T34 | The office marks today or any past school day as present, absent or on leave. An office leave mark never changes a balance. | Medium: the office may expect a leave mark to use up leave; leave days come only from requests. |
| T35 | "On approved leave" for roll call means full-day approved leave or an office leave mark; a half day leaves roll call with the class facilitator. | Low. |
| T36 | Permission names and grants are final as in P1's table, including names the spec did not give: `staff.attendance.view`, `leave.balance.view_all`, `leave.balance.adjust`, `people.staff.private`. | Low: a rename is a data step. |
| T37 | Check-in and asking for leave are held by every staff role, custom roles included, never as a tick. | Low. |
| T38 | Part 2's screens sit under the existing nav groups (school, home, settings); no new group. | None. |
| T39 | Staff ask for leave in the app only; no web form for asking in part 2. | Low: staff without the app ask the office, which cannot enter it for them (T41). |
| T40 | L2 (ledger), L4 (asking, the balance check) and L5 (deciding, the taken line) each get their own review, though leave days are not money. | Time only. |
| T41 | The office cannot ask for leave on a staff member's behalf in part 2. | Medium: a cook without a phone cannot take leave through the system; the office marks the days and adjusts. |
| T42 | The school home shows four staff counts (present, on leave, absent, not marked yet); the prototype's three groups gain "absent" because the office can mark it. | None. |
| T43 | Leave decision emails have the fixed subject "Your leave request was decided"; the body names the type and dates. | None. |
| T44 | ARCH §5.1's column names are kept (`leave_requests.from_date`, `to_date`, `days`, `status`; `staff_attendance_days.date`, `status`, `source`; `staff_bank_accounts.account_no_encrypted`); ARCH's `decided_by` is the approvable columns (`decided_by_user_id` and the rest); the added columns (`half_day`, `leave_year`, `reason`, `cancelled_at`, `counting`, `checked_in_at`, `account_last4`, ...) are recorded in ARCH by D3. | None. |
| T45 | `StaffTodayView` is part 3's shape plus one trailing list, `absent` (default empty), because the office can mark someone absent and the prototype's "not marked" would hide that; part 3's code needs no change. | None: part 3 may show it or not. |
| T46 | The principal's leave decisions in the app go through part 3's `overview/leave-requests` routes, which call `LeaveApprovals::decide`; part 2 builds no leave decision API of its own, so the app has one set of routes. Staff ask and cancel through part 2's `leave/requests` routes. | Low: until part 3's G3 lands, leave is decided on the web only. |
| T47 | Part 3's `LeaveRequestView` figures: `entitled` = granted + carried forward + adjusted for the year, `used` = taken, `waiting` includes the request while it waits, `leftIfApproved` = balance minus the request's days while it waits (the balance itself once decided); days as decimal strings without a trailing ".0". | Low. |
| T48 | Owner's decision, 2026-12-13 (part 1 S46): the core tier stays School and People; `Leave` is `tier 'feature'` with no `switch` (always on, no `module:` on its routes). Others reach it only through `Leave\Contracts\`. `ArchitectureTest`'s core-tier pin is not edited by this plan. | Low: making Leave switchable later is a manifest `switch` plus `module:` on its routes. |
| T49 | Leave's exported names are exactly: interfaces `Leave\Contracts\StaffAway`, `StaffToday`, `LeaveApprovals` (bound to `Support\StaffAwayFromLeave`, `Support\StaffTodayFromDays`, `Support\LeaveApprovalsService`) and DTOs `Leave\Contracts\StaffTodayView`, `StaffTodayRow`, `LeaveRequestView`. Leave uses part 1's `School\Contracts\SchoolCalendar` only from its Support, Queries and Actions. | None. |
| T50 | Starting leave types are seeded by one method, `StartingLeaveTypes::seedIfNone()`, called when the Leave types screen opens, by "Grant now" and by the daily job; there is no `School::created` hook, so creating a school writes no leave rows or audit rows. Two callers at once: the loser's insert hits the `system_key` unique index in a savepoint and answers false. | Low: a school that never opens the screen gets its types from the night's job. |
| T51 | Around the year start (I7 of the Fable check): a request may cross the year start and is charged wholly to its first day's year (consistent with T19's held-back waiting days); a request whose leave year is not opened for the person and type is refused `leave.request.year_not_open` (next year until the clock reaches it and the daily job opens it; any year before the school's first "Grant now", with its own "not set up yet" message). In practice next year's leave is asked from its first day, since openings only ever open the current year. The Fable check's simpler "a request lies within one leave year" was not taken, since a 180 calendar-day maternity leave must be able to cross the year start. | Medium: in late December staff cannot ask for early January until the year opens on its first day; days taken in January from a December request use the old year's balance. |
| T52 | `CancelLeave` takes the staff row lock and re-reads the request `FOR UPDATE`, as `AskLeave` and `ApproveLeave` do, so a cancel and an approval of one request serialise; `lapseRequest` always runs under that lock. | None. |
| T53 | Leave type names are unique per school ignoring case through a generated `name_key` column (`storedAs('lower(name)')`) and a plain unique index, since a module migration may not call `DB::statement` (`rawDatabaseAccess`). If the schema builder's generated column does not suit, the fallback is a `name_key` the model sets with a `checkConstraint` `name_key = lower(name)`. | None. |
| T54 | People's staff page has no link to Leave (People is core and names no feature module's route); Leave's Balances screen links each name to the staff member's leave page. | Low: the office opens leave from the Balances screen, not the staff page. |
| T55 | Both worktrees migrate the one dev database; each worktree's `migrate:status` shows the other's migrations with no file, which is expected and never repaired (part 1 S59). | None. |

### Rulings made during the build, for the owner

| # | Ruling | Cost if wrong |
|---|--------|---------------|
| | (filled during the build, from T56) | |

### Minors list (filled during the build)

| Phase | Minor | Fixed in |
|---|---|---|
| | | |
