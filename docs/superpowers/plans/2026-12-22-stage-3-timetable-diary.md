# Stage 3: Timetable, Class Diary, Homework and Announcements: Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking. The root `CLAUDE.md` build workflow wins where it differs, except the number of builders (§3).

**Goal:** the school uploads or builds its timetable, arranges substitutes, and replaces the paper diary, with homework handed in from the app.

**Architecture:** three new Laravel modules, `Timetable`, `Diary` and `Announcements`. `Timetable` publishes dated versions and answers one question for everyone else, "who teaches what on this date", through `DayPlan`. `Diary` stores its own subject and author on every line, so past days never depend on the timetable. The app screens sit on the app's existing base.

**Tech stack:** Laravel 13, Livewire 4 with the in-house kit, Postgres 17 with row-level security, Pest; Flutter with Riverpod. No new package.

**Spec:** `docs/superpowers/specs/2026-12-22-stage-3-timetable-diary-design.md` ("the design"). Screens and wording: `prototype/mobile_app`. Rules: `docs/ARCHITECTURE.md`, `backend/CLAUDE.md`.

**Status:** checked by Fable 2026-12-22 and corrected (15 findings, all applied). Nothing is built.

---

## 1. Global constraints

- Say "facilitator", never "teacher", in UI, code and docs. No em dashes. Plain, short English. No real school name in tests.
- Tests first. All visible web text through `__()` in `backend/lang/en.json`; all app text in `mobile/lib/l10n/app_en.arb`.
- Every table uses `$table->tenant()`; every foreign key to a school table uses `tenantForeign`; every model has a factory and `#[Classified]`. Migrations go through `pgsql_owner`.
- Never run `migrate:fresh`, `db:wipe` or a rollback on a development database. Never touch `sms_demo` or the :8001 server.
- Modules reach each other only through `Contracts\` and `Events\`. `Timetable` never depends on `Attendance`.
- "Today" is `SchoolClock::today()`. Times shown and compared are in the school's time zone; stored times are UTC.
- API: `/api/v1/schools/{school}/...`, ids may come from the phone and a repeat returns the same record, `idempotent` middleware on other state-changing POSTs, problem codes registered in `Platform\Http\ProblemCodes`. Something the caller may not see is 404, not 403.
- A push carries only type, school id and record id. No names, text or marks in a push or a log.
- After any API change run `php artisan api:openapi` and commit `docs/api/openapi-v1.json`. Never merge that file by hand: take either side and run the command again.
- Commits carry no Co-Authored-By line. The owner pushes.
- **Gates per server task:** `composer test -- --parallel`, `composer analyse`, `vendor/bin/pint --test`, and `npm run build` if views or CSS changed. **Per app task:** `flutter analyze` and `flutter test`.
- **Models:** builders run on Opus. Reviews run on Fable. If Fable's limit is reached, the review waits; it is not skipped.

**The five steps of every task,** unless the task says otherwise: (1) write the listed tests; (2) run that file and see them fail for the right reason; (3) implement by the interfaces and rules; (4) run the gates; (5) commit with the message given. Each task is one checkbox list of those five.

## 2. Review focus

The inputs most likely to hurt someone, each pinned to a task's tests:

1. **The timetable changes in the middle of a week.** Last week's days, diary and attendance stay as they were. A2, A3.
2. **A child moves section.** The family sees the new section's diary from that day and the old section's before it, never both, and can still sign old days. C3.
3. **Two children in one family, in the same section or different ones.** Each gets a message and a signature of their own. C4, C5.
4. **The server is down at 15:30, or the job runs twice.** One message, late the same day; none the day after. C4.
5. **A substitute is changed after taking roll call offline.** The roll call still counts. B5.

## 3. Order and builders

| Phase | Tasks | Branch and worktree | Test database | Starts |
|---|---|---|---|---|
| A. Base | A1 to A5 | `stage-3` in `SMS-wt-stage3`, cut from `mobile-app` | `sms_test_s3` | First, one builder |
| B. Timetable screens | B1 to B5 | `stage-3-timetable` in `SMS-wt-s3-timetable` | `sms_test_s3b` | After A. B5 also waits for S5 of the app plan |
| C. Diary and homework, then E | C1 to C8, E1 | `stage-3-diary` in `SMS-wt-s3-diary` | `sms_test_s3c` | After A |
| D. Generator | D1 to D3 | `stage-3-generator` in `SMS-wt-s3-generator` | `sms_test_s3d` | After A |
| F. App screens | F1 to F6 | the app plan's worktree | none | After the app plan's Phase B, each when its API is on `stage-3` |

- B, C and D run at the same time. With the app's own one or two builders that is at most 6 in all (owner, 2026-12-22, in place of rule 5's two).
- **Files B, C and D share:** `lang/en.json`, `docs/api/openapi-v1.json`, `routes/console.php`, `ProblemCodes.php`, `DemoSeeder.php`, `tests/GuardRails/MutationScopeTest.php`; and B and D also share `Timetable/{module.php,TimetablePermission.php,TimetableServiceProvider.php,Routes/web.php}`. Add at the end of a block and touch nothing else in them. A1 registers every Timetable permission and notification type, so B and D add only routes, nav and bindings. Merge into `stage-3` one branch at a time, running the gates after each.
- **Migration names** keep the branches apart: Timetable `2027_02_01_`, Diary `2027_02_02_`, Announcements `2027_02_03_`, the generator `2027_02_04_`.
- Only one full parallel test run at a time on this Mac: take the lock with `lockf -k /tmp/sms-full-tests.lock composer test -- --parallel`.
- `stage-3` takes changes from `mobile-app` after A, and again before the final review. It goes back into `mobile-app`, not straight to `main`.

**Own review by Fable, and a re-review of any fix:** B5, C3, C6. Everything else is covered by its phase's review. **At each phase's end:** simplify pass, serial test run, mutation testing on the phase's `Actions` and `Queries`, Fable's review, one fix wave.

**Before A1 is merged,** the owner confirms question 2 of the design with the school (one subject and one facilitator for a class in a period). A1 may be built before the answer; if the answer is no, only A1 to A3 change.

---

## Phase A: the base

### A1: Tables for the timetable

**Files:** create `backend/app/Modules/Timetable/{module.php,TimetableServiceProvider.php,TimetablePermission.php,VersionStatus.php}`, `Models/{TimetableVersion,TimetablePeriod,TimetableSlot,PeriodCover,RollCallCover}.php` with factories, migrations `2027_02_01_000001` to `000005`; test `backend/tests/Modules/Timetable/TimetableSchemaTest.php`, `backend/tests/Support/TimetableFixture.php`.

**Interfaces (produces)**

| Table | Columns beyond the usual |
|---|---|
| `timetable_versions` | `academic_year_id`, `status` (`draft`, `published`, `replaced`, `withdrawn`), `starts_on` date null in a draft, `published_at`, `published_by_staff_id`, `copied_from_id` null, `revision` int default 0 (raised by every change to a draft) |
| `timetable_periods` | `version_id`, `weekday` (`Weekday`), `period_no` null for a break, `label` null, `starts_at`, `ends_at` as `time` |
| `timetable_slots` | `version_id`, `section_id`, `weekday`, `period_no`, `subject_id`, `staff_id` null, `locked` bool, `taught_together` bool |
| `timetable_period_covers` | `date`, `section_id`, `period_no`, `absent_staff_id` null (a period with no facilitator), `subject_id`, `cover_staff_id`, `assigned_by_staff_id`, `ended_at` null, `ended_reason` null (`changed`, `removed`, `timetable_changed`) |
| `timetable_roll_call_covers` | `date`, `section_id`, `cover_staff_id`, `assigned_by_staff_id`, `ended_at` null |

- Permissions: `timetable.manage`, `timetable.view_all`, `timetable.view_own`, `timetable.view_child`, `timetable.view_self`, `timetable.cover.assign`. Grants: school admin and support `manage`, `view_all`, `cover.assign`; principal `view_all`, `view_own`, `cover.assign`; facilitator `view_own` (their own periods and the sections they teach or are class facilitator of); parent `view_child`; student `view_self`.
- Notification types: `timetable.cover_given`, `timetable.cover_removed`, both inbox and push.
- `dependsOn`: school, people, leave. Always on, no switch.
- `TimetableFixture::make(School $school): self`, extending the shape of `DisciplineFixture`: Monday 9 November 2026, sections V A and V B, five facilitators, 7 periods Monday to Friday (08:45, 09:30, 10:15, 11:15, 12:00, 13:30, 14:15, 45 minutes each), one published version from 1 March 2026. Every later server test uses it.

**Rules held by the database:** `unique (school_id, version_id, section_id, weekday, period_no)`; `uniqueWhere` one `published` version per `(academic_year_id, starts_on)`; `uniqueWhere ended_at is null` one cover per `(date, section_id, period_no)` and one roll-call cover per `(date, section_id)`; `period_no between 1 and 12`; `ends_at > starts_at`; a trigger that refuses any change to the slots and periods of a version that is not a draft, to a version's `starts_on` once published, and any status going back to `draft`.

- [ ] Tests, then the five steps

```php
it('refuses two subjects for one section in one period');
it('lets one facilitator hold two sections in one period');          // a warning elsewhere, not a database rule
it('refuses a change to a slot or a period of a published version'); // insert, update and delete
it('refuses two published versions from the same day');
it('never lets a published, replaced or withdrawn version become a draft again');
it('allows a new cover once the earlier one has ended');
it('gives each role exactly the permissions in the plan');
```

Commit `feat(timetable): tables for dated timetables and covers`.

### A2: Drafts and publishing

**Files:** create `Timetable/Actions/{StartDraft,SavePeriods,SaveSlot,ClearSlot,PublishVersion,WithdrawVersion}.php`, `Queries/{VersionCheck,VersionInForce}.php`, `Support/VersionProblem.php`; test `tests/Modules/Timetable/{DraftTest,PublishTest}.php`.

**Interfaces (produces)**
- `StartDraft::handle(AcademicYear $year, ?TimetableVersion $copyOf = null): TimetableVersion`. One open draft per year is not enforced; the screen lists them.
- `SavePeriods::handle(TimetableVersion $draft, array $periods): void`, each `array{weekday: Weekday, period_no: ?int, label: ?string, starts_at: string, ends_at: string}`; refuses overlaps and a weekday the school does not teach. Removing a period that has slots is refused with their count.
- `SaveSlot::handle(TimetableVersion $draft, string $sectionId, Weekday $day, int $periodNo, string $subjectId, ?string $staffId, bool $taughtTogether = false, bool $locked = false): TimetableSlot`
- `VersionCheck::of(TimetableVersion $v): list<VersionProblem>`; `VersionProblem {string $code, bool $blocks, array $params}` with codes `no_facilitator`, `archived_facilitator`, `facilitator_twice` (these three block), `empty_period`, `subject_not_in_class` (these two warn). `facilitator_twice` clears when every slot in the clash is `taught_together`.
- `PublishVersion::handle(TimetableVersion $draft, CarbonImmutable $startsOn): void`; `PublishVersion::endedCovers(TimetableVersion $draft, CarbonImmutable $startsOn): list<PeriodCover>` for the screen to show first.
- `WithdrawVersion::handle(TimetableVersion $v): void`, only before `starts_on`.
- Every action that changes a draft raises its `revision` in the same transaction.
- `VersionInForce::on(CarbonImmutable $date): ?TimetableVersion`: the `published` version of the year containing the date with the latest `starts_on` not after it.

**Rules**
- `startsOn` is today or later and inside the version's year. Publishing on the start day of a version already published marks that one `replaced`, in the same transaction, under a lock on the year's row.
- Covers on or after `startsOn` are kept when that section and period has the same facilitator (or still none) and the same subject in the new version; otherwise ended as `timetable_changed`, and the substitute is told by `timetable.cover_removed`. A replaced or withdrawn version runs the same check against the version that comes back into force.

- [ ] Tests, then the five steps

```php
it('copies periods and slots into a new draft and leaves the original alone');
it('refuses to publish with a period that has no facilitator, or an archived one');
it('refuses a facilitator booked twice until both slots are taught together');
it('publishes with an empty period and says so');
it('refuses a start day in the past or outside the year');
it('replaces a version published today by a corrected one starting today');
it('withdraws a version that has not started, and refuses one that has');
it('keeps a cover whose facilitator still has the period, and ends the others and tells the substitute once');
it('lets two people publishing at once end with one version in force');
```

Commit `feat(timetable): drafts, checks and publishing from a day`.

### A3: Who teaches what on a date

**Files:** create `Timetable/Contracts/{DayPlan,PlannedPeriod,RollCallCover}.php`, `Queries/{DayPlanFromVersions,RollCallCovers}.php`; test `tests/Modules/Timetable/DayPlanTest.php`.

**Interfaces (produces):** the only way other modules read the timetable.

```php
interface DayPlan
{
    public function hasTimetable(CarbonImmutable $date): bool;
    /** @return list<PlannedPeriod> in period order; none on a day that is not a school day */
    public function forSection(string $sectionId, CarbonImmutable $date): array;
    /** @return list<PlannedPeriod> own periods not covered by someone else, and the ones this person covers */
    public function forStaff(string $staffId, CarbonImmutable $date): array;
    /** @return list<string> sections with a slot of theirs in the version in force, on any weekday */
    public function sectionsTaughtBy(string $staffId, CarbonImmutable $date): array;
    public function teaches(string $staffId, string $sectionId, string $subjectId, CarbonImmutable $date): bool;
}

final readonly class PlannedPeriod
{
    public function __construct(
        public string $sectionId, public int $periodNo, public string $startsAt, public string $endsAt,
        public string $subjectId, public ?string $staffId, public ?string $coveredStaffId,
    ) {}   // staffId is who takes it that day; coveredStaffId is set when that is a substitute; times are 'HH:MM'
}

interface RollCallCover
{
    public function pickedFor(string $sectionId, CarbonImmutable $date): ?string;
    /** @return list<string> everyone picked at any time for that day, ended picks included */
    public function everPickedFor(string $sectionId, CarbonImmutable $date): array;
    /** @return array<string, string> section id => the person picked, for the whole day in one query */
    public function picksOn(CarbonImmutable $date): array;
}
```

- `sectionsTaughtBy` and `teaches` ignore covers. An archived facilitator's periods from today on have `staffId` null.

- [ ] Tests, then the five steps

```php
it('gives a section its periods for a date with the substitute in place');
it('takes a covered period off the absent facilitator and gives it to the substitute');
it('reads last week from the version in force then, after a new one starts');
it('gives nothing on a holiday, a weekend, or before any timetable starts');
it('leaves a period without a facilitator once they are archived, but keeps past days');
it('remembers everyone picked for roll call that day');
it('uses a fixed number of queries for one section and for thirty');
```

Commit `feat(timetable): one answer for who teaches what on a date`.

### A4: Who is away, for covers

**Files:** create `Leave/Contracts/{StaffCoverNeeds,StaffCoverNeed,CoverReason}.php`, `Leave/Queries/CoverNeedsFromLeave.php`; modify `LeaveServiceProvider.php`; test `tests/Modules/Leave/StaffCoverNeedsTest.php`.

**Interfaces (produces):** `StaffCoverNeeds::between(CarbonImmutable $from, CarbonImmutable $to): list<StaffCoverNeed>`; `StaffCoverNeed {string $staffId, CarbonImmutable $date, CoverReason $reason}`; `StaffCoverNeeds::on(CarbonImmutable $date): array<string, StaffCoverNeed>` keyed by staff id, in a fixed number of queries; `enum CoverReason: string { FullLeave = 'full_leave'; HalfDay = 'half_day'; Absent = 'absent'; }`. One row per person and day, on that person's working days.

**Rules:** a present mark wins, except over a half day, which is still listed. Then approved full-day leave or an office leave mark; then a half day; then the office's absent mark. `StaffAway` is not changed.

- [ ] Tests, then the five steps

```php
it('lists approved full-day leave on days still to come');
it('lists an office leave mark and an absent mark for that day');
it('lists an approved half day as a half day, present or not');
it('leaves out someone on leave who came in, a waiting request, and a holiday');
it('agrees with StaffAway on every full-leave day that is a working day of theirs');
```

Commit `feat(leave): who needs cover, for the timetable`.

### A5: The timetable screen

**Files:** create `Timetable/Livewire/{Versions,Editor,Periods}.php` with views, `Routes/web.php`; modify `module.php` (nav group `timetable`), `lang/en.json`, `database/seeders/DemoSeeder.php`, `docs/ARCHITECTURE.md` (§1.2, §1.4, §8.2 as the design's §6 says); test `tests/Modules/Timetable/TimetableScreensTest.php`, `tests/Feature/DemoSeedTest.php`.

**Rules**
- Versions: drafts, the one in force, the ones to come, and past ones, with "Change the timetable", "Publish", "Withdraw".
- Editor: pick a section, see days across and periods down; pick a cell to set subject and facilitator. A second view shows one facilitator's week. Problems from `VersionCheck` are listed beside the grid, those that block first.
- The publish dialog asks for the start day and lists the covers that will end.
- The demo school gets a full published timetable, so B, C, D and F all have data.

- [ ] Tests, then the five steps

```php
it('sets, changes and clears a period in a draft');
it('shows a published timetable but offers no way to edit it');
it('lists what blocks publishing in plain words, with the class, day and period');
it('publishes from a chosen day and shows the covers that will end first');
it('is closed to a facilitator, a parent and an accountant');
it('seeds a demo timetable with no blocking problem');
```

Commit `feat(timetable): build, check and publish a timetable by hand`.

**Phase A end:** the end-of-phase steps in §3, then B, C and D branch from `stage-3`.

---

## Phase B: timetable screens and links

### B1: Upload from Excel

**Files:** create `Timetable/Import/{TimetableTemplate,TimetableSheetReader,TimetableRows}.php`, `Actions/ImportTimetable.php`, `Livewire/Upload.php` with its view; test `tests/Modules/Timetable/UploadTest.php`.

**Interfaces:** consumes `StartDraft`, `SaveSlot`'s rules, `FileStore::checkSheet`, `XlsxCells`; follow `People\Import\StudentSheetReader`. Produces `ImportTimetable::handle(TimetableVersion $draft, UploadedFile $file): ImportResult {list<RowProblem> $errors, list<RowProblem> $warnings, int $slots}`. Only the reader knows the columns, because the template is provisional.

**Rules**
- Columns: Class, Section, Day, Period, Subject, Facilitator. Names match without regard to case and extra spaces. Day is a name or its first three letters.
- Errors, each with its row number: unknown or repeated class, section, subject or facilitator name; bad day or period; a class booked twice. A repeated facilitator name says to use the email, which the column also accepts.
- With any error nothing is saved. Otherwise it replaces every slot of the draft in one transaction and raises its `revision`. Warnings are `VersionCheck`'s.
- The template downloads with the school's own classes, subjects and facilitators on a second sheet.

- [ ] Tests, then the five steps

```php
it('turns a clean file into the draft\'s slots');
it('lists every bad row at once and saves nothing');
it('refuses a class booked twice in one period, naming both rows');
it('accepts a facilitator booked twice and shows it as a problem to settle');
it('asks for the email when two facilitators share a name');
it('replaces what the draft held, and never touches a published version');
it('reads back the template it gives out');
```

Commit `feat(timetable): upload a finished timetable from Excel`.

### B2: Arranging covers

**Files:** create `Timetable/Actions/{SaveCovers,CorrectCover}.php`, `Queries/{CoverDay,FreeStaff}.php`, `Support/CoverNotices.php`; test `tests/Modules/Timetable/CoverTest.php`.

**Interfaces**
- Consumes `StaffCoverNeeds`, `DayPlan`.
- `CoverDay::on(CarbonImmutable $date): list<CoverLine>`; `CoverLine {string $sectionId, ?int $periodNo, ?string $absentStaffId, CoverReason|null $reason, ?string $coverStaffId, bool $absentIsIn, bool $over}`. `periodNo` null is the roll call line. `absentStaffId` null is a period left without a facilitator, which is always listed. `absentIsIn` is true when a cover exists and `StaffToday` has them checked in or marked present.
- `CoverDay::notCheckedIn(CarbonImmutable $date): list<string>`: today only, staff with a period that day whom `StaffToday` has as not marked. A hint, never "needs cover".
- `FreeStaff::for(CarbonImmutable $date, ?int $periodNo): list<array{staff_id: string, name: string, busy: bool, away: bool, periods_that_day: int}>`, free first, then fewest periods, then name.
- `SaveCovers::handle(CarbonImmutable $date, array $lines): void`, each `array{section_id: string, period_no: ?int, cover_staff_id: ?string}`; null removes.
- `CorrectCover::handle(PeriodCover $cover, string $coverStaffId): void` for a period already started.

**Rules**
- A period is over when its end time has passed today; it is then left out unless it has a cover. A cover may be added for any section and period of the day, away or not.
- Changing a cover ends the old row and adds a new one; rows are never deleted. A started period refuses `SaveCovers` (409 `timetable.cover_started`) and takes `CorrectCover`.
- Only people who can do the job are listed or accepted, 422 otherwise: for a period, holders of `attendance.period.take` and `diary.write`; for roll call, of `attendance.roll_call.take` or `attendance.roll_call.any`. Permission names are read through `Platform\Authorization`, so `Timetable` still does not depend on `Attendance` or `Diary`; a name not registered yet is skipped.
- Picking someone busy or away is saved; the warning is the screen's. The absent person cannot cover themselves.
- One save sends one `timetable.cover_given` per substitute, listing their periods, and one `timetable.cover_removed` to each person who lost one. Texts: "You are covering today: P3 V A Mathematics, P5 V B Mathematics." and "You no longer cover: P3 V A Mathematics."

- [ ] Tests, then the five steps

```php
it('lists the periods of someone on leave, and of someone marked absent');
it('lists a half day as one to check, and says when the person is in after all');
it('adds a roll call line when a class facilitator is away');
it('lists cover needed next week when leave is already approved');
it('lists free facilitators first, with fewest periods first');
it('tells a substitute once for three periods saved together');
it('tells the person who lost a cover when it moves to someone else');
it('refuses to change a period that has started, and lets the office correct who covered');
it('keeps a cover when the absent facilitator checks in');
it('lists a period whose facilitator has left the school');
it('refuses someone who may not take attendance, such as an accountant');
```

Commit `feat(timetable): arrange and correct covers`.

### B3: The substitutes screen

**Files:** create `Timetable/Livewire/Covers.php` with its view; modify the principal's home card (`Timetable/Support/CoverHomeCard.php`, implementing `Platform\Ui\Contracts\HomeCard`), routes, nav; test `tests/Modules/Timetable/CoversScreenTest.php`.

**Rules:** opens on today with day buttons for the next 7 school days. Grouped by absent person, with the reason as "On leave", "Marked absent" or "Half day: check which periods". People with a period today who have not checked in are named in one line, "Not checked in yet: ...". The home card reads "4 periods need a substitute today" and is hidden at zero. Leave type and the request's text are never shown.

- [ ] Tests, then the five steps

```php
it('arranges a whole day of covers in one save');
it('warns when the person picked is teaching then or is away, and still saves');
it('flags a facilitator who came in after all');
it('never shows the kind of leave or its reason');
it('counts only periods still without a substitute on the home card');
it('is open to the principal and the school admin, and closed to a facilitator');
```

Commit `feat(timetable): the substitutes screen`.

### B4: Timetable in the API

**Files:** create `Timetable/Http/Api/V1/{MyTimetableController,ChildTimetableController,SchoolTimetableController}.php`, `Resources/`, `Routes/api_v1.php`; test `tests/Modules/Timetable/TimetableApiTest.php`.

**Interfaces (produces)**
- `GET timetable/mine?week_of=YYYY-MM-DD` (`view_own`), `GET children/{student}/timetable?week_of=` (`view_child`), `GET student/me/timetable?week_of=` (`view_self`), `GET timetable/sections/{section}?week_of=` (`view_all`).
- Answer: `{"data": {"has_timetable": bool, "days": [{"date", "school_day": bool, "periods": [{"period_no","starts_at","ends_at","section_id","section_label","subject_id","subject","facilitator": string|null,"covering": bool,"covering_for": string|null}]}]}}`, Monday first, the school's weekdays only.
- Each day also has `"breaks": [{"label","starts_at","ends_at"}]`. `timetable/sections/{section}` needs `view_all`, or `view_own` for a section they teach or are class facilitator of.
- `GET timetable/covers/count?date=` (`cover.assign`): `{"data": {"needed": int}}`, from B2's `CoverDay`.
- `covering_for` is a name for staff and always null for families. `ETag` with 304.

- [ ] Tests, then the five steps

```php
it('gives a facilitator their week with covers in and covered periods out');
it('gives a parent the child\'s class, naming the substitute and never who is away or why');
it('answers 404 for a child who is not the parent\'s');
it('says has_timetable false before one is published');
it('answers 304 until the timetable or a cover changes');
it('shows a facilitator the sections they teach and refuses the others');
it('counts the periods still without a substitute');
```

Commit `feat(timetable): the week's timetable in the API`.

### B5: Attendance follows the timetable

**Full review: it decides whose attendance counts.** Waits for S5 of the app plan.

**Files:** modify `Attendance/{module.php,Queries/RollCallTaker.php,Sync/ApplySyncBatch.php,Sync/SyncPull.php}`, `Http/Api/V1/Resources/SyncPullResult.php`, `docs/ARCHITECTURE.md` §6; test `tests/Modules/Attendance/{RollCallCoverTest,PeriodPlanSyncTest}.php`.

**Interfaces**
- Consumes `DayPlan`, `RollCallCover`, `StaffCoverNeeds`.
- `RollCallTaker::forSection` keeps its signature. Order: the pick; else the class facilitator, unless away (full leave) or marked absent; else the principal. `sectionsFor` answers the same.
- New `RollCallTaker::mayTake(Section $s, string $staffId, CarbonImmutable $date): bool`: the taker; or anyone ever picked that day; or, always, the section's own class facilitator while not archived. Someone marked absent or put on leave after taking roll call offline must not lose it. Only `ApplySyncBatch::mayTake` uses it.
- Sync pull adds `periods`, always whole and never by cursor, today and the next 7 days: `[{"date","period_no","starts_at","ends_at","section_id","subject_id","subject","covering"}]`, only with `PERIOD_TAKE` and period attendance on.

**Rules**
- A period push with no `subject_id` takes the timetable's subject for that section, date and period, when there is one.
- `sectionsFor` reads `picksOn` and `StaffCoverNeeds::on` once for the day, not once per section.
- No new rejection code. A period is never refused because of the timetable. `ConflictRule` is not touched.
- `RollCallTakers` and `RollCallStatus` keep their shapes, so the principal's Today and the reminder follow by themselves.

- [ ] Tests, then the five steps

```php
it('gives roll call to the person picked, even after the class facilitator checks in');
it('gives roll call to the principal when the class facilitator is marked absent and nobody is picked');
it('keeps an offline roll call by a substitute who was replaced before it was sent');
it('keeps an offline roll call the class facilitator took before being marked absent, with nobody picked');
it('keeps an offline roll call the class facilitator took before someone else was picked');
it('lets the later mark win between two takers of one day');
it('still refuses a facilitator who was never the taker');
it('sends each phone its periods for today and seven days, covers included');
it('takes a period from a facilitator who is not on the timetable then');
it('fills in the subject the phone left out');
it('answers a parent\'s leave request by the person taking roll call that day');
```

Commit `feat(attendance): roll call and periods follow the timetable`.

---

## Phase C: diary and homework

### C1: Writing the diary

**Files:** create `backend/app/Modules/Diary/{module.php,DiaryServiceProvider.php,DiaryPermission.php,LineKind.php}`, `Models/{DiaryLine,DiaryDay,DiaryReleaseTime}.php` with factories, migrations `2027_02_02_000001` to `000003`, `Actions/{SavePeriodDiary,SaveDiaryLine,RemoveDiaryLine,SaveReleaseTime}.php`, `Queries/{WritingRights,ReleaseTimes}.php`; test `tests/Modules/Diary/WriteDiaryTest.php`, `tests/Support/DiaryFixture.php`.

**Interfaces (produces)**

| Table | Columns beyond the usual |
|---|---|
| `diary_lines` | `section_id`, `date`, `period_no` null, `subject_id`, `author_staff_id`, `kind` (`taught`, `homework`, `note`, `private_note`), `body`, `student_id` null, `released_at` null, `announced_at` null, `removed_at` null |
| `diary_days` | `section_id`, `date`, `released_at` null, `update_due_at` null, `reminded_at` null; unique per section and date |
| `diary_release_times` | `effective_on`, `release_at` time; unique per `effective_on` |

- `SavePeriodDiary::handle(string $sectionId, CarbonImmutable $date, int $periodNo, string $subjectId, string $taught, HomeworkChange $homework, ?string $note): void`. C1 creates `HomeworkChange` with `keep()` only.
- `SaveDiaryLine::handle(DiaryLine $line, string $sectionId, CarbonImmutable $date, string $subjectId, LineKind $kind, string $body, ?string $studentId): void`, for `taught`, `note` and `private_note` with no period.
- `WritingRights::mayWrite(string $staffId, string $sectionId, CarbonImmutable $date, ?int $periodNo, string $subjectId): bool`; `readScope(string $staffId, string $sectionId, CarbonImmutable $date): ReadScope` (`all`: the class facilitator and `diary.view_all`; `lines`: whoever teaches or covers the section that day, every class line but only their own private notes; `own`: only what they wrote; `none`).
- With `periodNo` null, `mayWrite` allows whoever has or covers a period in that section that day, and the class facilitator.
- `ReleaseTimes::on(CarbonImmutable $date): string`, `'15:30'` when none is set. `SaveReleaseTime` writes a row effective tomorrow.
- Permissions: `diary.write`, `diary.view_all`, `diary.sign`, `diary.view_child`, `diary.view_self`, `diary.settings.manage`. Grants: facilitator `write`; principal `write`, `view_all`, `settings.manage`; school admin and support `settings.manage`; parent `view_child`, `sign`; student `view_self`.
- `DiaryFixture::make(School $school): self`: `TimetableFixture` plus families, including one family with two children in V A.

**Rules**
- Text is trimmed; `taught` and `note` at most 1,000 characters. One `taught`, one `homework` and one `note` per section, date and period (`uniqueWhere removed_at is null and period_no is not null and kind <> 'private_note'`). `student_id` is set exactly for a `private_note`.
- Saving a period again changes the same rows. An emptied note is removed.
- **One lock.** Every save, removal, release and update first takes the section-day's `diary_days` row `FOR UPDATE`, creating it unreleased if missing. This is what stops a line saved during release from being missed. `released_at` on that row is null until release.
- Today, when it is a school day, or the last school day only (409 `diary.day_closed`). May write: whoever has the period that day, the person they cover for, and the class facilitator for any subject. With no timetable in force: any holder of `diary.write`.
- The student of a private note must be placed in the section that day.

- [ ] Tests, then the five steps

```php
it('writes up a period and saves it again without a second line');
it('lets the substitute write for the covered period, and nobody else\'s');
it('lets the class facilitator write for any subject of their section');
it('refuses a facilitator who does not have that period');
it('takes the last school day and refuses the one before it');
it('lets any facilitator write when there is no timetable');
it('refuses a private note about a child of another section');
it('starts a new release time tomorrow, never today');
it('refuses to write on a holiday');
it('lets a facilitator read their own private notes and not a colleague\'s');
```

Commit `feat(diary): write up a period`.

### C2: Homework in the diary

**Files:** create `Diary/{HandIn.php,Models/Homework.php,Support/HomeworkInput.php}` with its factory, migration `2027_02_02_000004`, `Actions/{WriteHomework,RemoveHomework,CopyHomework}.php`; modify `SavePeriodDiary`; test `tests/Modules/Diary/HomeworkTest.php`.

**Interfaces (produces)**
- `homeworks`: `diary_line_id` unique, `section_id`, `subject_id`, `set_by_staff_id`, `title`, `instructions` null, `attachment_file_id` null, `due_at`, `hand_in` (`none`, `file`, `tick`, `in_class`), `max_mark` null, `removed_at` null.
- `HomeworkInput {string $title, ?string $instructions, ?UploadedFile $attachment, bool $keepAttachment, CarbonImmutable $dueAt, HandIn $handIn, ?int $maxMark}`.
- `CopyHomework::handle(Homework $from, list<string> $sectionIds): list<Homework>`, each with its own diary line.
- `Homework::hasHandIns(): bool`, true once C6 stores one; false until then.

**Rules**
- Title 1 to 150 characters, instructions to 2,000, `max_mark` 1 to 1,000 and only when `hand_in` is not `none`. `due_at` is after now when it is set.
- `none` is a diary line with details only: it never appears in a to-do list, a hand-in list or a marks query.
- After a hand-in or a mark: `hand_in` and `max_mark` cannot change, `due_at` only moves later, and it cannot be removed (409 `diary.homework_in_use`).
- A homework may be set without a period; its line then has `period_no` null.
- Saving a period says what to do with its homework: `keep` (the default when the field is missing), `set`, or `remove`. A missing field never deletes homework. `SavePeriodDiary` takes `HomeworkChange` (`keep()`, `set(HomeworkInput)`, `remove()`) in place of `?HomeworkInput`.
- The default due time is 09:00 on the next school day after now, not after the diary's day.

- [ ] Tests, then the five steps

```php
it('sets homework with the period, written once');
it('keeps no marks and no hand-in list for homework with nothing to hand in');
it('sets the same homework for two sections as two that change apart');
it('refuses a mark total on homework with nothing to hand in');
it('takes a picture or a PDF as the attachment and refuses a Word file');
it('refuses a due time in the past');
it('keeps the homework when a period is saved again without mentioning it');
```

Commit `feat(diary): homework is set with the period`.

### C3: What a family sees

**Full review: private notes and unreleased lines.**

**Files:** create `Diary/Queries/{FamilyDiary,FamilyHomework,DiaryVisibility}.php`, `Http/Api/V1/{FacilitatorDiaryController,ChildDiaryController,ChildHomeworkController}.php`, `Resources/`, `Routes/api_v1.php`; test `tests/Modules/Diary/{DiaryApiTest,FamilyDiaryApiTest}.php`.

**Interfaces (produces)**
- Facilitator (`diary.write`): `GET diary/today` (own periods, each `written: bool`); `GET diary/sections/{section}/days/{date}`; `POST diary/sections/{section}/days/{date}/periods/{period}`, multipart (PHP does not read files from a PUT), with `homework_action`; `POST diary/lines`; `DELETE diary/lines/{line}`; `POST diary/homework` with `section_ids[]`, each checked by `WritingRights`; `POST diary/homework/{homework}`; `DELETE diary/homework/{homework}`.
- Family: `GET children/{student}/diary?cursor=` (days, newest first); `GET children/{student}/diary/{date}`; `GET children/{student}/homework?view=upcoming|overdue|done`; `GET children/{student}/homework/{homework}`; and the same four under `student/me/`.
- A day: `{"date","signature": {...}|null,"can_sign": bool,"periods": [{"period_no","starts_at","subject","facilitator","lines": [{"id","kind","body","homework_id","added_after_signing": bool}]}],"other_lines": [...],"private_notes": [...]}`.
- The attachment link comes from `FileStore::appUrl` only after `DiaryVisibility` allows it.

**Rules**
- Every family query starts from `DiaryVisibility::linesFor(Student $s, CarbonImmutable $date, bool $asStudent)`: not removed; `released_at` set; the section the student was placed in on that date; a `private_note` only when it is theirs and `$asStudent` is false.
- Homework is not limited to the days a child was in the section. `DiaryVisibility::homeworkFor(Student $s)`: released homework of the section they are in now that is due on or after the day they joined it, and any they have handed in or been marked on. Lists, one homework, its attachment, handing in and hand-in files all go through it.
- `added_after_signing` compares the line's `released_at` with `signed_at`.
- `private_notes` is missing from the student's own answer, not empty.
- Staff: a private note goes to its writer, the class facilitator, and `diary.view_all`. Others get neither the note nor a count.

- [ ] Tests, then the five steps

```php
it('shows a family nothing before release, in every family route');     // day, list, homework, attachment
it('never shows a private note to another family, or to the child\'s own login');
it('shows a private note to its writer, the class facilitator and the principal only');
it('shows a child who moved section the old class before the move and the new one after');
it('answers 404 for a child who is not the parent\'s, and for a parent no longer linked');
it('puts lines under their period in timetable order, and others apart');
it('leaves homework with nothing to hand in out of the homework list');
it('shows a child who joined today the homework still open in the new section');
it('refuses homework of a brother\'s or sister\'s section through the wrong child');
it('gives an attachment link only to someone who may see the homework');
it('keeps showing a past day as it was after the timetable changes');
```

Commit `feat(diary): the diary and homework for families and facilitators`.

### C4: Release and updates

**Files:** create `Diary/Jobs/{ReleaseDiaries,ReleaseSectionDiary,SendDiaryUpdate}.php`, `Support/DiaryNotices.php`; modify `routes/console.php`, `module.php`, `SavePeriodDiary`, `SaveDiaryLine`, `WriteHomework`; test `tests/Modules/Diary/ReleaseTest.php`.

**Interfaces (produces):** `ReleaseDiaries` (a `SchoolJob` with `isDue`, every 5 minutes through `ForEachSchool`), which queues one `ReleaseSectionDiary(string $sectionId, string $date)` or `SendDiaryUpdate(string $sectionId, string $date)` per section-day that needs it; types `diary.released`, `diary.updated`, inbox and push.

**Rules**
- **Release.** On a school day from the release time, for each active section whose day is not released, even with nothing written: under the section-day lock, set the day's `released_at`, stamp `released_at` and `announced_at` on its lines, and send the day's messages, all in one transaction. A second run finds the day released and does nothing.
- An earlier day still unreleased is released and stamped the same way, with no message.
- **Later lines.** A line saved when its day is released gets `released_at` at once. If it is new, or is homework whose title, instructions, due time or attachment changed, its `announced_at` is cleared and the day's `update_due_at` is set to 10 minutes from now, unless already set. A corrected `taught` or `note` clears nothing.
- **Update.** No delayed job: the 5-minute run picks up days whose `update_due_at` has passed, so a failed job is simply picked up again. Under the lock it takes the lines with no `announced_at`, stamps them, clears `update_due_at` and sends one notice per child concerned. An update therefore goes out 10 to 15 minutes after the first change.
- An update made only of a private note goes to that child's guardians and never to the student's login.
- Texts, one per child, to `Audiences::familyOf`: title "Class diary for Fri 5 Mar"; body "V A: 5 classes. Homework: Science, Water cycle poster; English, My village." or "V A: 5 classes. No homework."; a family with a private note also gets "There is a note for you.". The student's own copy never mentions the note. Update title: "Diary update, V A".
- A child with neither a class line nor a note gets no message.

- [ ] Tests, then the five steps

```php
it('releases at the school\'s time and sends one message per child');
it('sends one message each for two children of one parent');
it('sends nothing when the job runs again, or when nothing was written');
it('releases late the same day, and without a message the day after');
it('does not release on a holiday');
it('sends one update for three lines added within ten minutes');
it('sends no update for a corrected spelling');
it('tells only one family about a private note added later');
it('does not mention the private note to the child\'s own login');
it('does not lose a line saved while the day is being released');       // two connections, as RaceConnection
it('does not lose a line saved while an update is being sent');
it('announces only the new line in the first update, not the whole day');
it('sends the update after a job that failed the first time');
```

Commit `feat(diary): goes out once a day, with one update after`.

### C5: Signing

**Files:** create `Diary/Models/DiarySignature.php` with its factory, migration `2027_02_02_000005`, `Actions/{SignDiary,UndoSignature,RemindUnsigned}.php`, `Queries/SigningRates.php`; modify the controllers and routes; test `tests/Modules/Diary/SignatureTest.php`.

**Interfaces (produces)**
- `diary_signatures`: `student_id`, `section_id`, `date`, `guardian_id`, `signed_at`, `reply` null, `undone_at` null; `uniqueWhere undone_at is null` per student and date.
- `POST children/{student}/diary/{date}/sign` with `reply`; `POST .../unsign`; `GET diary/sections/{section}/days/{date}/signatures`; `POST diary/sections/{section}/days/{date}/remind`.
- `SigningRates::forSection(string $sectionId, CarbonImmutable $date): array{signed: int, total: int}`; `forSchool(CarbonImmutable $from, CarbonImmutable $to): list<array{section_id: string, date: string, signed: int, total: int}>`.
- Type `diary.please_sign`, inbox and push, to guardians only.

**Rules:** `total` counts students placed that day who have a released class line or a private note. A second parent signing gets the existing signature back, not an error. Undo: the same guardian, the same school day as `signed_at`. Remind: the class facilitator or `diary.view_all`, once per section and day (409 `diary.already_reminded`), only guardians of unsigned children. `reminded_at` on the day row records it. The reply is at most 500 characters and is read by the class facilitator and `diary.view_all` only. Two parents signing at the same moment: the unique violation is caught outside the transaction and answered with the first signature.

- [ ] Tests, then the five steps

```php
it('signs a released day once, whichever parent does it');
it('refuses to sign before release or a day with nothing to sign');
it('signs an old day late');
it('undoes the same day by the same parent only');
it('keeps the signature and flags a line added after it');
it('keeps a signature for each of two children');
it('reminds only the families who have not signed, once');
it('does not count a child who joined after that day');
it('gives both parents the one signature when they sign at the same moment');
it('shows replies to the class facilitator and the principal only');
```

Commit `feat(diary): parents sign, facilitators see who has not`.

### C6: Handing in

**Full review: children's files and who can open them.**

**Files:** create `Diary/{HandInStatus.php,Models/{HomeworkHandIn,HomeworkHandInFile}.php}` with factories, migrations `2027_02_02_000006` and `000007`, `Actions/{HandInHomework,UndoHandIn,ConfirmPaper}.php`, `Queries/HomeworkRights.php`, `Http/Api/V1/HandInsController.php`; test `tests/Modules/Diary/{HandInTest,HandInApiTest}.php`.

**Interfaces (produces)**
- `homework_hand_ins`: `homework_id`, `student_id`, `status` (`handed_in`, `ticked`, `on_paper`, `checked`), `submitted_at` null, `late` bool, `by_guardian_id` null, `note` null, `mark` numeric(5,1) null, `comment` null, `marked_at` null, `marked_by_staff_id` null, `undone_at` null; one live row per homework and student. `homework_hand_in_files`: `hand_in_id`, `file_id`, `position`.
- `POST children/{student}/homework/{homework}/hand-in`, multipart: `id`, `status`, `files[]`, `note`; `POST .../undo`; both also under `student/me/`. `GET diary/homework/{homework}/hand-ins`; `GET diary/hand-ins/{handIn}/files/{file}` answering `{url, expires_at}`; `POST diary/hand-ins/{handIn}/confirm-paper`.
- `HomeworkRights::maySee(string $staffId, Homework $h): bool` and `mayMark(...)`: marking is for the setter while not archived, and whoever `DayPlan::teaches` that subject to that section today; with no timetable in force, the class facilitator too. Seeing adds the class facilitator and `diary.view_all`.

**Rules**
- `file` takes `handed_in` (1 to 5 files, JPEG, PNG, WebP or PDF by content, 10 MB each) or `on_paper`; `tick` takes `ticked`; `in_class` takes nothing from a family (409 `diary.hand_in_not_taken`).
- `late` is set from the server's time against `due_at`. Files are stored before the transaction and the same `id` sent again returns the first hand-in with no second copy.
- Two hand-ins at the same moment for one child: the unique violation is caught and answered with the first one, and the second's files are removed.
- Undo until marked or confirmed (409 `diary.already_marked`). An undone hand-in's files stop being served.
- The list for staff has every student placed in the section now, and anyone who handed in and has left.
- A file link is minted only through a hand-in the caller may see, and only for a file of that hand-in.

- [ ] Tests, then the five steps

```php
it('hands in three photos, and a retry of the same request makes no second hand-in');
it('marks a hand-in late by the server\'s clock, whatever the phone says');
it('refuses a sixth file, a Word file, and a PDF renamed as a photo that is neither');
it('undoes a hand-in until it is marked, and stops serving its files');
it('lets the student hand in with their own login, and only for themselves');
it('refuses a facilitator who does not teach that subject there');
it('lets a new facilitator of the subject see and mark earlier work');
it('lets the regular facilitator mark homework a substitute set');
it('refuses a file that belongs to another hand-in, and one of another school');
it('answers 404 to a parent for another child\'s hand-in');
```

Commit `feat(diary): hand in homework from the app`.

### C7: Marking

**Files:** create `Diary/Actions/{MarkHandIn,MarkInClass}.php`; modify `HandInsController`, routes, `module.php` (type `diary.homework_marked`, inbox and push); test `tests/Modules/Diary/MarkingTest.php`.

**Interfaces (produces)**
- `MarkHandIn::handle(Homework $h, string $studentId, ?string $mark, ?string $comment): HomeworkHandIn`; `MarkInClass::handle(Homework $h, array $rows): void`, each `array{student_id: string, checked: bool, mark: ?string}`.
- `PUT diary/homework/{homework}/marks/{student}`; `PUT diary/homework/{homework}/marks`.
- A mark is a decimal string such as `"8.5"`, in steps of 0.5, from 0 to `max_mark`. A mark needs a `max_mark`; a comment is at most 500 characters; one of the two is required.

**Rules:** marking before the homework's line is released is refused (409 `diary.not_released`), so no family hears of a mark for homework they have not seen. Marking a child who handed in nothing makes a `checked` row. Text: title "Marked: Fractions worksheet", body "Karma Yeshi got 8.5 out of 10 in Mathematics." or "Karma Yeshi has feedback in Mathematics."; the student's copy says "You got ...". A second notice goes only when the mark changed. `MarkInClass` tells only the rows that changed.

- [ ] Tests, then the five steps

```php
it('marks out of the total, halves allowed, and tells the family once');
it('refuses a mark above the total, below zero, or in quarters');
it('gives a comment alone when there is no total');
it('tells the family again when the mark changes, not when the comment does');
it('marks a whole class at once and tells only the changed');
it('fixes the total and the way of handing in once a mark exists');
it('refuses a mark before the diary goes out');
```

Commit `feat(diary): mark homework`.

### C8: The principal's view

**Files:** create `Diary/Livewire/{Days,Settings}.php` with views, `Http/Api/V1/PrincipalDiaryController.php`, `Routes/web.php`; modify nav, `DemoSeeder.php`; test `tests/Modules/Diary/{PrincipalDiaryTest,DiaryScreensTest}.php`.

**Interfaces (produces):** `GET diary/rates?from=&to=` (`diary.view_all`, at most 31 days) and `GET diary/sections/{section}/homework`; web pages "Class diary" (a day's sections: periods written out of periods taught, signed out of total; one section's day in full, unreleased lines included and labelled) and "Diary settings" (the release time).

- [ ] Tests, then the five steps

```php
it('shows the principal a line as soon as it is written, labelled not yet sent');
it('counts written periods against the timetable, covers included');
it('gives the same signing rate on the web and in the app');
it('is closed to the school admin by default, and to a facilitator');
it('saves a release time that starts tomorrow and says so');
it('uses a fixed number of queries for five and for thirty sections');
```

Commit `feat(diary): the principal reads every diary`.

### E1: Announcements

By the builder of phase C, last. First to be cut if time runs short.

**Files:** create `backend/app/Modules/Announcements/` (`module.php`, provider, permission class, `Models/Announcement.php` with its factory, migration `2027_02_03_000001`, `Actions/{SendAnnouncement,WithdrawAnnouncement}.php`, `Jobs/DeliverAnnouncement.php`, `Http/Api/V1/AnnouncementsController.php`, `Livewire/Index.php`, routes); test `tests/Modules/Announcements/AnnouncementTest.php`.

**Interfaces (produces)**
- `announcements`: `section_id` null for the whole school, `title`, `body`, `sent_by_staff_id`, `sent_at`, `withdrawn_at` null, `withdrawn_by_staff_id` null.
- `POST announcements` (`id`, `section_id`, `title`, `body`), `GET announcements`, `GET announcements/{announcement}`, `POST announcements/{announcement}/withdraw`.
- Permissions: `announcement.send_school` (principal, school admin), `announcement.send_section` (facilitator, principal), `announcement.view` (all three, parent, student). Type `announcement.sent`, inbox and push.

**Rules:** title to 120 characters, body to 2,000. A facilitator sends only to a section whose class facilitator they are. Whole school: each guardian with a current child, and each student with a login, once. Delivery is a job in chunks of 100 that a second run does not repeat (a unique key on announcement and recipient). Withdrawing replaces the text with "This announcement was withdrawn." in the inbox rows too; if Platform has no way to change an inbox row, add one there for this case only, and record it as a ruling.

- [ ] Tests, then the five steps

```php
it('sends to the whole school once per parent, however many children they have');
it('sends to one class\'s families only');
it('refuses a facilitator who is not that class\'s class facilitator');
it('sends once when the job runs twice');
it('withdraws, and the text is gone from the inbox');
it('lets a parent open only an announcement that was sent to them');
```

Commit `feat(announcements): from the office to families`.

---

## Phase D: the generator

### D1: What the generator needs

**Files:** create `Timetable/Models/{TeachingLoad,StaffUnavailability,SectionDay}.php` with factories, migrations `2027_02_04_000001` to `000003`, `Actions/{SaveTeachingLoads,SaveUnavailability,SaveSectionDays}.php`, `Livewire/Loads.php` with its view; test `tests/Modules/Timetable/TeachingLoadTest.php`.

**Interfaces (produces)**
- `timetable_teaching_loads`: `academic_year_id`, `section_id`, `subject_id`, `staff_id`, `periods_per_week`, `max_per_day` default 2; unique per year, section and subject. `timetable_staff_unavailability`: `academic_year_id`, `staff_id`, `weekday`, `period_no`.
- `timetable_section_days`: `academic_year_id`, `section_id`, `weekday`, `last_period`; no row means the day's full length. This is how ELC and PP finish early, and it is what fills `Problem::$sectionPeriods`.
- "Fill from the current timetable" makes the loads from the version in force.

- [ ] Tests, then the five steps

```php
it('saves the periods a week for each subject of a section');
it('fills the loads from the timetable in force');
it('shows each section\'s and facilitator\'s total beside the periods there are');
it('refuses an archived facilitator and a subject the class does not have');
it('lets a section finish early on some days');
```

Commit `feat(timetable): what each class needs in a week`.

### D2: The search

**Files:** create `Timetable/Generator/{Problem,Lesson,ProblemCheck,Impossible,Search,SearchResult}.php`; test `tests/Modules/Timetable/{ProblemCheckTest,SearchTest}.php`. Plain PHP: no database, clock or framework in this folder.

**Interfaces (produces)**
- `Problem {list<Lesson> $lessons, array $sectionPeriods, array $unavailable, list<Lesson> $locked}`; `Lesson {int $id, string $sectionId, string $subjectId, string $staffId, int $maxPerDay, ?string $weekday, ?int $periodNo, ?string $togetherKey}`; lessons sharing a `togetherKey` are locked slots taught together and count once for the facilitator.
- `ProblemCheck::of(Problem $p): list<Impossible>`; `Impossible {string $code, array $params}`.
- `Search::run(Problem $p, int $seed = 1, int $maxSteps = 400_000, ?Closure $shouldStop = null): SearchResult`; `SearchResult {array $placed, list<Lesson> $unplaced, int $steps, bool $stoppedEarly}`.

**Rules**
- `ProblemCheck` proves only by counting: a section has more lessons than periods; a facilitator has more lessons than periods they are free; a subject needs more than `max_per_day` times the days; two locked lessons clash. Anything else is "not found", never "impossible".
- Method: place the hardest lessons first (fewest open places, then the busiest facilitator). When none is open, put the lesson where it pushes out the fewest others, never a locked one, put those back in the queue, and bar the reverse move for a while (a tabu list). Keep the best result so far. Break ties with a generator seeded from `$seed`.
- Counts of open places are kept up to date with each move, never worked out again from the start; otherwise PHP cannot reach 400,000 steps.
- A section's free periods go at the end of its day, so a short week leaves no gaps in the middle.
- `maxSteps` is what normally stops it, so one input gives one result. `shouldStop` is a safety stop asked every 1,000 steps; D3 passes one that answers true after 120 seconds. This folder reads no clock.
- Test schools are made by planting a valid timetable and taking its lessons, so each is known to have an answer. The two 14-section cases are in the group `slow`, run in the serial run at the end of the phase.

- [ ] Tests, then the five steps

```php
it('fills a small timetable with no clash');
it('never moves a locked lesson');
it('keeps to the most periods of a subject in a day, and to a facilitator\'s free periods');
it('gives the same timetable for the same input');
it('fills a school of 14 sections, 24 facilitators and 35 periods within 400,000 steps');   // slow
it('fills it with every section full and the busiest facilitators at 32 of 35');             // slow
it('leaves free periods at the end of the day');
it('does not call two locked classes taught together a clash');
it('proves a facilitator given 38 lessons in 35 periods');
it('returns the best partial result, not an error, when it finds none');
it('checks every result against the same rules, for 50 random schools');   // seeds 1 to 50
```

Time the 14-section case by hand once and write it in the ledger; over 120 seconds on this Mac counts as not filled. If the 32 of 35 case cannot be filled after one fix round, stop and report: the design's fallback is OR-Tools, and that is the owner's choice.

Commit `feat(timetable): the timetable search`.

### D3: Generating a draft

**Files:** create `Timetable/Models/GeneratorRun.php` with its factory, `GeneratorRunStatus.php`, migration `2027_02_04_000004`, `Actions/StartGeneratorRun.php`, `Jobs/GenerateTimetable.php`, `Livewire/Generate.php` with its view; modify `config/queue.php` and `docs/HANDOFF.md` (the server needs a worker for the queue `timetable`); test `tests/Modules/Timetable/GenerateTest.php`.

**Interfaces (produces):** `timetable_generator_runs`: `draft_version_id`, `draft_revision`, `status` (`waiting`, `running`, `complete`, `partial`, `impossible`, `failed`), `problems` jsonb, `unplaced` jsonb, `started_at`, `finished_at`; one `waiting` or `running` per school. `StartGeneratorRun::handle(TimetableVersion $draft): GeneratorRun`.

**Rules:** the draft's `locked` slots stay; its others are replaced when the run ends, in one transaction. The run keeps the draft's `revision` from the start; if it differs at the end, or the draft was published, the result is dropped and the run says so. The job has a 180 second timeout and one try, on its own queue connection `timetable` with `retry_after` 240, made like the reports connection, so it is never started twice; a run left `running` for 10 minutes is shown as failed and can be started again. Texts: "Every period is placed.", "No complete timetable was found in the time allowed. 6 lessons are not placed." with the list, and "This cannot work: Karma Tenzin is given 38 periods but has only 35."

- [ ] Tests, then the five steps

```php
it('fills the draft and leaves the locked periods');
it('says in plain words what makes it impossible, and leaves the draft as it was');
it('saves the best partial timetable and lists what is left');
it('drops the result when the draft changed while it ran');
it('refuses a second run while one is going, and frees a stuck one');
it('never publishes');
```

Commit `feat(timetable): generate a draft timetable`.

---

## Phase F: app screens

After the app plan's Phase B. Follow its §2 constraints: only attendance is written offline; unknown enum values never crash; every call has an `ApiShape` for the contract test. Screens follow the prototype file named. Paths are under `mobile/lib/features/`, and tests mirror them. Add each new button to `HomeSection` and each new notice type to `routeFor`.

### F1: Timetable

**Files:** create `timetable/{data,application,presentation}/`; consumes B4. **Prototype:** `parent/more_screens.dart`. **Also:** period attendance (the app plan's T15) offers the class from the sync pull's `periods`, with "Another class" to pick by hand.

- [ ] Tests, then the five steps

```dart
testWidgets('shows today first, with times, subject and facilitator', ...);
testWidgets('names the substitute as covering, to families with no word on who is away', ...);
testWidgets('says the school has not published a timetable yet', ...);
testWidgets('period attendance opens on the class of the period now, offline too', ...);
testWidgets('another class can still be picked by hand', ...);
```

Commit `feat(mobile): timetable for families and facilitators`.

### F2: Writing the diary

**Files:** create `diary/{data,application}/`, `diary/presentation/{diary_screen,period_diary_screen,homework_form,line_form,signatures_card}.dart`; consumes C1 to C5. **Prototype:** `facilitator/{diary_tab,work_tab}.dart`.

- [ ] Tests, then the five steps

```dart
testWidgets('lists my periods today, covers included, and which are written', ...);
testWidgets('saves what was taught, homework and a note in one go', ...);
testWidgets('keeps what I typed when there is no connection, and says so', ...);
testWidgets('homework defaults to 09:00 on the next school day', ...);
testWidgets('a private note asks for the child and says who will see it', ...);
testWidgets('the class facilitator sees who has not signed and reminds once', ...);
```

Commit `feat(mobile): one place to write up a class`.

### F3: Marking

**Files:** create `diary/presentation/{homework_list,hand_ins_screen,hand_in_screen}.dart`; consumes C6 and C7. **Prototype:** `facilitator/work_tab.dart`.

- [ ] Tests, then the five steps

```dart
testWidgets('shows handed in, not yet and late', ...);
testWidgets('opens each photo and PDF, asking for a new link when one has expired', ...);
testWidgets('refuses 11 out of 10 and 8.3 before sending', ...);
testWidgets('marks a class checked in class in one save', ...);
testWidgets('confirms work brought on paper', ...);
```

Commit `feat(mobile): see and mark homework`.

### F4: The family's diary

**Files:** create `diary/presentation/{family_diary_screen,diary_day_screen}.dart`; consumes C3 and C5. **Prototype:** `parent/work_screens.dart`.

- [ ] Tests, then the five steps

```dart
testWidgets('shows a day class by class, with homework and a private note apart', ...);
testWidgets('signs with a reply, and undoes it the same day', ...);
testWidgets('says today\'s diary comes at the school\'s time before release', ...);
testWidgets('marks a line added after signing', ...);
testWidgets('the student sees the diary but no Sign button and no private note', ...);
testWidgets('switching child never shows the other child\'s day', ...);
```

Commit `feat(mobile): read and sign the diary`.

### F5: Handing in

**Files:** create `diary/presentation/{homework_screen,hand_in_form}.dart`; consumes C6. **Prototype:** `parent/work_screens.dart`. Photos are shrunk to 2,000 pixels on the long side before sending.

- [ ] Tests, then the five steps

```dart
testWidgets('hands in photos and a PDF, up to five', ...);
testWidgets('a lost reply and a second tap make one hand-in', ...);
testWidgets('keeps the chosen photos when sending fails', ...);
testWidgets('ticks work as done, or says it is on paper', ...);
testWidgets('undo goes away once it is marked', ...);
```

Commit `feat(mobile): hand in homework`.

### F6: Principal and announcements

**Files:** create `diary/presentation/diary_rates_screen.dart`, `announcements/`; modify the principal's Today; consumes C8, B4's `timetable/covers/count`, and E1. **Prototype:** `principal/today_tab.dart`.

- [ ] Tests, then the five steps

```dart
testWidgets('shows signing by class for the last day sent', ...);
testWidgets('opens any class\'s diary for a day', ...);
testWidgets('says how many periods need a substitute, and that it is done on the website', ...);
testWidgets('sends an announcement after a confirm that names who gets it', ...);
testWidgets('shows a withdrawn announcement as withdrawn', ...);
```

Commit `feat(mobile): the principal's diary view and announcements`.

---

## 4. The end

1. Merge order into `stage-3`: B, then C with E, then D. Gates after each.
2. Run the design's §10 list in the browser and on a simulator, on demo data. Close the browser afterwards.
3. Fable reviews all of Stage 3; one fix wave; `stage-3` goes into `mobile-app`.
4. Update `docs/HANDOFF.md` and `docs/ROADMAP.md`, and give the owner the rulings below to confirm.

**Cut order if 31 December is close:** E1 and its part of F6; then D3's polish and D1's "fill from" button; then photo hand-ins (C6 keeps tick and paper, F5 shrinks). Uploading, covers, the diary and signing are never cut.

## 5. Ledger

| # | Task | Ruling or minor | Cost if wrong |
|---|---|---|---|
| R1 | C2 | Homework with nothing to hand in shares the `homeworks` table with `hand_in = none`, and every list and marks query leaves it out | Low |
| R2 | C4 | Families can see the diary up to 5 minutes after the release time, because the job runs every 5 minutes | Low |
| R3 | D2 | The search stops by steps, not by time, so that the same input gives the same timetable | Low |
| R4 | B5 | A class facilitator's roll call for their own section is always accepted, even on a day they are on leave or marked absent; the later mark wins. Stage 2 refused it | Medium |
| R5 | C5 | A second parent signing gets the first signature back, with no error | Low |
