# Mobile App, First Release: Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking. The root `CLAUDE.md` build workflow wins where it differs.

**Goal:** the real app in `mobile/`, working against the real API, with every Stage 2 screen of the prototype, ready to submit to the Play Store and the App Store.

**Architecture:** a Flutter app (Riverpod, go_router, dio) over `/api/v1`, with one Home built from the roles `/me` returns. Only attendance works offline, through a Drift database with an outbox. Six server tasks come first or alongside, for screens the API cannot serve yet.

**Tech stack:** Flutter, flutter_riverpod, dio, go_router, drift, flutter_secure_storage, firebase_messaging, image_picker, url_launcher; Laravel 13, Pest, Postgres on the server.

**Spec:** the prototype `prototype/mobile_app` decides screens and behaviour; `docs/superpowers/specs/2026-12-12-stage-2-app-attendance-staff-design.md` decides rules; `docs/ARCHITECTURE.md` §6 and §7 decide sync and the API; `docs/PRD.md` §7.2 decides payment proof.

**Status:** draft for the owner's review, 2026-12-22. Checked by Fable the same day and corrected. Nothing is built.

---

## 1. What the check found (for the owner)

**Assumption to confirm:** no real app exists anywhere else. The Stage 2 design says the owner builds the app separately, but there is none on this Mac. If one exists, stop: this plan changes.

### Ready, needs a change, or missing

| Prototype screen | Server today | What this plan does |
|---|---|---|
| Sign in with a code | Ready for **email only**, as the approved design says. The prototype also takes a phone number; the real app will not, because the pilot has no SMS | T4, T5. See decision 1 |
| Home, school switcher, Settings, signed-in devices | Ready | T6 |
| Notifications tab and phone alerts | Ready | T7 |
| Parent: Overview | Ready, without the class facilitator's name and the child's date of birth, which the server does not send | T8 |
| Parent: Fees, past payments, receipt | Ready. The receipt opens as the school's PDF | T8 |
| Parent: "I have paid" | **Needs a change:** the server still demands mBoB or MPay and a journal number | S1, T9 |
| Parent and student: Attendance | **Needs a change:** the server gives totals, not the coloured day calendar | S2, T10 |
| Parent: ask for leave | Ready | T10 |
| Parent and student: Discipline | Ready | T11 |
| Student: Today | Partly: attendance and notices only, until timetable and homework exist | T11 |
| Parent: Parents and guardians, ask to add one | **Missing** | S4, T12 |
| Facilitator: roll call, offline too | Ready. It cannot show who saved it or who changed a mark; the server does not send names | T13, T14 |
| Facilitator: period attendance | Ready. The class and period are picked by hand until the timetable exists | T15 |
| Facilitator: answer leave asked by parents, class report | Ready | T15 |
| Facilitator: write a discipline note | **Needs a change:** no way to find a student outside the roll call list | S3, T16 |
| Staff: check in, my attendance, my leave | Ready | T17 |
| Principal: Today, remind for roll call | Ready, without the fees figures | T18 |
| Principal: roll call and leave for a class whose facilitator is away | Ready. The server hands that class to the principal | T14, T15, T18 |
| Principal: approve staff leave | Ready | T18 |
| Principal: who is absent today | Ready | T19 |
| Principal: attendance by class, often absent | **Missing** as a whole-school view | S5, T19 |
| Every screen that starts from "today" | **Needs a change:** the server does not tell the app the school's date | S6, T5 |

### Not in the first release

These buttons are hidden, not shown greyed out.

| Screen | Why |
|---|---|
| Class diary, homework, timetable, substitutes | Stage 3. No server side and no design yet |
| Marks, class tests, results, report cards | Stage 4. The same |
| Library, admissions, enrichment, appraisal | Stage 5 |
| Payslips | Stage 6 |
| Principal: fees collected and by class, staff attendance by month, leave summary | No API. Recommended for the first update; the website shows them now |
| Principal: approve bills | Stays on the website; the app shows the count and a link |
| Student sheet with allergies and family phone numbers | No API. Health details need their own privacy decision |
| Fee statement; notes on an absence; a student seeing leave their parent asked for | No API. The parent's fees and past payments are there |
| Switches to turn notices off | In the prototype for show only; the server has no such setting |

**Important for the dates.** The homework, diary and exam changes agreed on 2026-12-22 belong to Stages 3 and 4, so they are **not** in this plan. Stage 3 is also promised for 31 January 2027. Its design document should be written while this app is being built.

### Decisions for the owner

5 and 6 are decided. 1 to 4 have a default, which the plan uses unless you say otherwise.

| # | Question | Default | Why |
|---|---|---|---|
| 1 | The prototype tells people "no email on file". Should the real app? | No. It always says "If this account exists, we sent a code", with "No code? Call the school office." | Otherwise a stranger could test whose email the school holds. The server is already built this way |
| 2 | On Parents and guardians, does a parent see the other parent's phone and email? | No. Name and relationship only | Some families are separated. Can be opened up later; cannot be taken back |
| 3 | Can accounts correct a journal number the parent typed wrongly? | No. They reject it with a reason and the parent sends again, as today. They can only fill in a missing one | Keeps a clear record of who typed what |
| 4 | App name and permanent id in the stores | Name "Nazhoen Pelri School"; id `bt.abit.sms` | The id can never change after release. A shared name is better if other schools will use the same app |
| 5 | Store reviewers need to sign in without your email | **Decided 2026-12-22:** build the provision now, switched off. The review account itself is created later, before submitting | Both stores ask for a working login (T21). An exception to the "no passwords" rule: one secret code, one demo account, with an end date |
| 6 | To ask for another parent, the app must send that person's phone and email. A safety test now bans those words anywhere in the app's API. Allow this one form? | **Decided 2026-12-22: yes**, for this form only. The server still never sends a phone or email back | Without it, parents would have to call the office (S4, T12) |

### The date

The roadmap says the first release is submitted by mid-January, for the stores by 31 January 2027. This is tight. Four things outside the code decide it: the store accounts, the hosted server, your testing on real phones, and the stores' own review after submission. If time runs short, cut in this order: Parents and guardians (S4, T12), attendance by class (S5, and that part of T19), then period attendance in the app (that part of T15).

### What the build needs from the owner

1. **Before the build starts:** the `accountant-answers` branch merged into `main` (it merges cleanly today, but the other session is still on it), and approval to commit `prototype/mobile_app`, `CLAUDE.md`, `docs/PRD.md` and `docs/ROADMAP.md`. Builders in a separate worktree cannot see uncommitted files.
2. **Now, because they are slow:** the Apple Developer and Google Play accounts. This is the biggest risk to 31 January. A company account at either store needs a D-U-N-S number (a free company ID), which takes days to weeks, and Apple's own check can take weeks more. A new **personal** Google account must first run a test with at least 12 people for 14 days in a row before the app can go public; company accounts are reported to be exempt, so confirm that when signing up.
3. **Before T7 can be tested on a phone:** a Firebase project, with its Android and iOS config files, and an Apple push key (APNs) uploaded to it. The key needs the Apple account.
4. **Before T22:** a hosted server with a real address and working email. Go-live (Stage 1A) provides it.
5. A real iPhone and Android phone for testing.

---

## 2. Global constraints

**Words and people**
- Say "facilitator", never "teacher", in UI, code and docs. No em dashes. Plain, short English for non-technical readers.
- No real school name in tests. All visible text comes from `mobile/lib/l10n/app_en.arb`. English only.

**Code**
- Tests first. Install the latest package versions with no version constraint. Look up each package's current docs before using it.
- All ids are `String`. The phone creates UUIDv7 ids for creates and re-sends the same id on a retry.
- Money is a string such as `"14000.00"`. Never parse it into a `double`; use `Money` (T2).
- Branch on the problem `code`, never on its text. Show `detail` to the person only when the code is unknown to the app.
- Unknown enum values never crash: every enum has an `unknown` case.
- Every state-changing POST that is not a create sends an `Idempotency-Key`, kept for retries of the same tap.
- "Today" is the school's day from `schoolTodayProvider` (T5), never the phone's own date.
- Only attendance can be written offline. Every other action needs a connection and says so.
- No names, amounts or notes in a push, a log line or a crash report.
- White theme, school blue `#00C4F8`, buttons `#0077A8`, copied from `prototype/mobile_app/lib/core/theme.dart`. Fonts (Bricolage Grotesque, Figtree) are bundled in the app, not downloaded at run time.

**Server**
- `backend/CLAUDE.md` applies. After any API change run `php artisan api:openapi` and commit `docs/api/openapi-v1.json`.
- New migrations go through `pgsql_owner`. Dev databases are only added to; never touch `sms_demo` or the :8001 server.
- A builder in a second worktree sets its own `TEST_DB_NAME` (`sms_test_<letters>`).

**Work**
- Subagents run on Fable. Commits stay on local `main`, with no co-author line for Claude. The owner pushes.
- Gates per server task: `composer test -- --parallel`, `composer analyse`, `vendor/bin/pint --test`, and `npm run build` if views changed.
- Gates per app task: `flutter analyze` with no issues and `flutter test` all green.
- Rulings are recorded in this plan's Ledger with their cost if wrong.

## 3. Rulings made while planning

| # | Ruling | Cost if wrong |
|---|---|---|
| M1 | The Dart models are written by hand, not generated (ARCHITECTURE §7 suggested a generated client). Most responses in `openapi-v1.json` are unnamed inline shapes, so a generator would invent names. A contract test (T2) checks every field the app reads against the file instead. Amend ARCHITECTURE when T2 lands | Low: a generator can replace `data/` later |
| M2 | One Home with grouped buttons, as in the prototype. This replaces the role tabs in the foundation plan's Task 20 | Low |
| M3 | Foundation Task 17 is already built. Tasks 18 to 20 are replaced by T1 to T6 here | None |
| M4 | `method` leaves the payment proof request altogether. No app has shipped, so nothing breaks | None now; high after release, so S1 comes first |
| M5 | A parent sees day colours only for the child's own enrolment, by the same access rule as the totals | None |
| M6 | Period attendance shows "Period 1" to "Period 12", with no times or subject, until Stage 3 | Low |
| M7 | A guardian request never changes an existing person's email or phone. The office resolves a clash by hand | High if wrong: someone could take over a login |
| M8 | Home's buttons follow the built-in roles in `/me`. A person with only a school-made role gets the Me group; the school admin and accountant use the website for the rest | Low: `/me` can add permissions later |
| M9 | A sign-out forced by the server keeps unsent attendance on the phone for the same person; only a sign-out they choose clears it | High if wrong: marks lost |
| M10 | The first cut order if the date slips is Parents and guardians, attendance by class, period attendance | Low |

## 4. Review focus

1. **Shared phone:** one parent signs out and another signs in. The second must see none of the first's data, outbox or notices. Tests in T4 and T13.
2. **Roll call taken offline, app closed, phone restarted, sent next morning.** No mark is lost and no "absent today" alert goes out. Test in T13. The same when the server signs the person out before it is sent.
3. **Double tap or lost reply on "Send to the school".** One proof, not two. Test in T9.
4. **A parent with one child at each of two schools.** A notice for school B opened while in school A switches school first. Test in T7.
5. **A child removed from the parent, or a role taken away, while the app is open.** The screen closes with a plain message, not an error page. Test in T6.

## 5. File structure

```
mobile/lib/
  main.dart  app.dart  router.dart
  core/api/        api_client.dart  api_problem.dart  cursor_page.dart  idempotency.dart
  core/            money.dart  dates.dart  uuid.dart  token_store.dart  device_id.dart  session_scope.dart
  core/ui/         theme.dart  widgets.dart  sheets.dart  async_view.dart
  features/auth/        data, application, presentation
  features/home/        me_repository, selected_school, sections, home_screen, settings, devices
  features/inbox/       inbox_repository, notice_router, push
  features/children/    children_repository, picked_child, child_switcher, overview
  features/fees/        fees_repository, screens
  features/attendance/  family (calendar, leave) and take (roll call, period, sync)
  features/discipline/  features/guardians/  features/staff/  features/principal/
  l10n/app_en.arb
mobile/test/            mirrors lib, plus contract/ and fixtures/api/
mobile/integration_test/
```

Each feature has `data/` (models and repository), `application/` (providers) and `presentation/` (screens). Features do not import each other's `data/`, except `children`, which the family features share.

## 6. Order

| Phase | Tasks | Side by side |
|---|---|---|
| A. Server changes | S1, S6, then S2 to S5 | S1 then S6, alone. S2 to S5 one after another in a server worktree while phase B runs: they share `openapi-v1.json` and `lang/en.json` |
| B. App base | T1 to T7 | No |
| C. Families | T8 to T12 | T9 after S1, T10 after S2, T12 after S4 |
| D. Facilitators and staff | T13 to T17 | T16 after S3. T17 may run beside T13 |
| E. Principal | T18, T19 | T19 after S5 |
| F. Release | T20 to T22 | T21 is a server task |

**Full task review:** S1 (money), T9 (sends money proof), T13 (attendance marks), S4 (who can be linked to a child), T21 (sign-in). The rest are covered by each phase's review by Fable and its one fix wave.

---

## Phase A: server changes

### S1: Payment proof without a method, journal number optional

**Full review, and a re-review of any fix: this posts money.**

**Files**
- Create: `backend/app/Modules/Fees/Database/Migrations/<next>_let_accounts_complete_a_payment_claim.php`
- Modify: `Actions/{SendPaymentClaim,ConfirmPaymentClaim,RejectPaymentClaim}.php`, `Queries/{ClaimJournal,ClaimQueue}.php`, `Http/Api/V1/ClaimsController.php`, `Http/Api/V1/Resources/ClaimResource.php`, `Livewire/Claims/Index.php`, `Resources/views/livewire/claims/index.blade.php`, `Models/FeePaymentClaim.php` (all under `backend/app/Modules/Fees`), `backend/lang/en.json`, `Database/Factories/FeePaymentClaimFactory.php`, `backend/database/seeders/DemoSeeder.php`
- Test: `backend/tests/Support/Money/Operations.php` (the seed sweep's confirm step), `backend/tests/Feature/DemoSeedTest.php`, `backend/tests/Modules/Fees/{PaymentClaimTest,PaymentClaimApiTest,ConfirmPaymentClaimTest,RejectPaymentClaimTest,ClaimsScreenTest}.php`, `backend/tests/Support/FeeClaims.php`

**Interfaces (produces)**
- `POST children/{student}/fees/claims`, multipart: `amount`, `paid_on`, `screenshot` required; `id`, `journal_number`, `note` optional. No `method`.
- The claim response keeps its fields; `method` and `journal_number` become `string|null`.
- `ConfirmPaymentClaim::handle(FeePaymentClaim $claim, string $depositAccountId, PaymentMethod $method, ?string $journalNumber = null, bool $postOnToday = false): FeePayment`
- `RejectPaymentClaim::handle(FeePaymentClaim $claim, string $reason, ?string $journalNumber = null): void`

**Rules**
- The migration sorts after `2027_01_28_000002`. Columns `method`, `journal_number`, `journal_key` become nullable. The checks `method_from_the_app` and `journal_number_typed` are replaced by: number and key are null together; a confirmed claim has all three; `method` is `mbob`, `mpay` or `bank_transfer`. The down migration refuses if a null exists.
- At confirm, accounts pick the method (no default). The account set for mBoB or MPay is then preselected.
- If the parent left the number out, accounts must type it: 5 to 12 digits, the same rule as before. If the parent sent one, the field is read-only (decision 3), and a different `$journalNumber` is refused.
- One transaction, in this order: lock the claim; save the typed number and key on the **still waiting** row, in its own statement; run `ClaimJournal::usedElsewhere`; record the payment; mark the claim confirmed. The unique index `fee_payment_claims_waiting_journal_once` then makes two clerks typing one number take turns, and the second one's check sees the first one's payment. Catch the unique violation outside the transaction and answer `fees.claim.journal_on_other_claim`.
- The queue warns, but does not block, when another claim for the same child has the same amount and paid day and is waiting or confirmed: without a number, nothing else would show a proof sent twice.
- Rejecting a claim with no number: accounts may type the number they found. If a payment of that child holds it, the parent gets the "already recorded" notice with the receipt, as today. Otherwise the plain notice. Neither text mentions a journal number the parent never sent, so each needs a second wording.

- [ ] **Step 1: Write the failing tests**

```php
it('takes proof with only an amount, a day and a screenshot');          // 201; method and journal_number null
it('ignores a method sent by the app');                                 // stored null
it('still refuses a journal number already used, when one is sent');    // 409 fees.duplicate_journal_number
it('takes two waiting proofs with no number for one child');            // both 201; the queue row warns
it('confirms with the number and method accounts give');                // payment.bank_ref, method; claim holds both
it('refuses to confirm with no number at all');                         // bank_ref|fees.claim.journal_required; still waiting
it('refuses a typed number that a payment already holds, in any account');
it('refuses a typed number another waiting claim holds');
it('refuses to change a number the parent sent');
it('posts the same journal as a payment typed on the web form');        // compare ledger lines
it('holds a typed number on the waiting row before the payment is recorded');
it('refuses the second of two confirms that typed one number, for two accounts');
it('leaves the claim waiting with no number when the payment is refused');
it('rejects a proof with no number, in words that name no journal number');
it('says already recorded when the clerk types the number of a payment the child has');
```

- [ ] **Step 2:** Run `composer test -- tests/Modules/Fees/PaymentClaimTest.php tests/Modules/Fees/ConfirmPaymentClaimTest.php`. Expected: the new tests fail.
- [ ] **Step 3:** Implement the migration, the actions, the API and the screen by the rules above.
- [ ] **Step 4:** Run the server gates, `npm run build` and `php artisan api:openapi`. Expected: green, and the API file differs only in the claim shapes.
- [ ] **Step 5:** Commit `feat(fees): accounts complete a payment proof; the parent sends only the screenshot`.

### S2: A student's attendance, day by day

**Files:** create `backend/app/Modules/Attendance/Queries/StudentDays.php`, `Http/Api/V1/Resources/StudentDaysResource.php`; modify `Http/Api/V1/ReportsController.php`, `Routes/api_v1.php`; test `backend/tests/Modules/Attendance/StudentDaysApiTest.php`.

**Interfaces (produces):** `GET schools/{school}/attendance/reports/students/{student}/days?month=YYYY-MM`, permission `attendance.reports.view`, checked by `ReportAccess::maySeeStudent` before anything else. Answer:
`{"data": {"student_id", "month", "today", "days": [{"date", "status": "present|absent|leave|left_early|no_roll_call", "left_at_period": int|null}]}}`. Only school days up to today on which the student was placed. No note and no name of who marked.

- [ ] **Step 1: Write the failing tests**

```php
it('gives a parent each school day of the month with its mark');
it('says no_roll_call for a school day with none, and leaves out holidays and days to come');
it('shows a morning present with an early leave as left_early, with the period');
it('agrees with the totals of the student report for the same month');
it('answers 404 for a child who is not the parent\'s');
it('lets a student see their own days');
```

- [ ] **Step 2:** Run the file. Expected: FAIL. **Step 3:** Implement, reading marks as `MorningMarks` does so totals and days cannot disagree. **Step 4:** Server gates and `php artisan api:openapi`.
- [ ] **Step 5:** Commit `feat(attendance): a student's days for the app calendar`.

### S3: Find a student

**Files:** create `backend/app/Modules/People/Http/Api/V1/StudentFinderController.php`, `Resources/StudentHitResource.php`; modify `Routes/api_v1.php`; test `backend/tests/Modules/People/StudentFinderApiTest.php`.

**Interfaces (produces):** `GET schools/{school}/students/find?q=&section_id=&limit=&cursor=`, permission `people.student.view`. A cursor page of `{"id","name","admission_no","section_id","section_label"}`. `q` matches name or admission number and needs 2 characters unless `section_id` is given. Also `GET schools/{school}/sections` (`people.student.view`): current sections as `{"id","label","student_count"}`.

- [ ] **Step 1: Write the failing tests**

```php
it('finds an active student by part of a name or by admission number');
it('lists one section\'s students');
it('returns no contact, health or CID field');            // exact keys asserted
it('refuses a one-letter search with no section');        // 422
it('is refused to a parent and to a student');            // 403
it('never finds a student of another school');
```

- [ ] **Step 2:** Run. Expected: FAIL. **Step 3:** Implement. **Step 4:** Server gates and `php artisan api:openapi`.
- [ ] **Step 5:** Commit `feat(people): find a student from the app`.

### S4: Parents and guardians, and asking to add one

**Full review: it decides who gets access to a child.**

**Files:** create the `guardian_requests` migration, `Models/GuardianRequest.php`, `GuardianRequestStatus.php`, `Actions/{AskForGuardian,AnswerGuardianRequest}.php`, `Http/Api/V1/ChildGuardiansController.php`, `Livewire/GuardianRequests.php` with its view (all under `backend/app/Modules/People`); modify `module.php`, `Routes/api_v1.php`, the web routes, `lang/en.json`, and, by the owner's decision 6, `backend/tests/Platform/Http/OpenApiCompletenessTest.php` (exempt exactly `phone` and `email` in this one request body); create `Queries/ContactHolders.php`; test `backend/tests/Modules/People/{GuardianRequestApiTest,GuardianRequestsScreenTest}.php`.

**Interfaces (produces)**
- `GET children/{student}/guardians`: `{"data": {"guardians": [{"name","role","is_me"}], "free_roles": ["father"|"mother"|"guardian"], "request": {"id","name","role","status":"waiting|added|declined","asked_at"}|null}}`. No contact details (decision 2).
- `POST children/{student}/guardian-requests` with `id`, `role`, `name`, `phone`, `email`. One waiting request per child.
- New permission `app.guardian.request` for parents. The office answers on the web with `people.student.manage`.
- `AskForGuardian::handle(GuardianRequest $new, Student $child, array $input): void`; `AnswerGuardianRequest::handle(GuardianRequest $request, bool $add, ?string $reason = null, ?string $confirmedGuardianId = null): void`.
- Notices: `people.guardian_request_answered` to the asking parent (inbox, push, email), target kind `people.guardian_request`.
- Problem codes: `guardian_request.already_waiting`, `guardian_request.role_taken`.

**Rules**
- `SaveGuardian` alone is not safe here: it matches on phone **or** email and fills in a missing email, which would hand that person's login to whoever the request names. So `AnswerGuardianRequest` first asks `ContactHolders::of(phone, email)` who in this school (guardians, staff, students) holds either contact, under a lock.
- Add is allowed in three cases only: nobody holds either contact; one guardian holds **both** exactly, and the office confirmed that person by id; or one staff member and no guardian holds **both** exactly.
- Everything else is refused with a plain reason for the office: a match whose email is missing or different, contacts held by two people, or any student's contact. The office sorts it out on that person's own page.
- Then `SaveGuardian` and `LinkGuardian` run in the same transaction. An existing guardian is linked as they are; nothing on them changes (M7).
- A waiting request is shown only to the parent who asked. The other parent just sees that the place is not free. The parent is never told who a contact belongs to.
- The office finds requests from a menu entry with a count.

- [ ] **Step 1: Write the failing tests**

```php
it('shows a parent the names and roles, and no phone or email');
it('takes one waiting request per child');                              // second: 409 guardian_request.already_waiting
it('refuses a role that is filled');                                    // 409 guardian_request.role_taken
it('answers a retry with the same id with the same request');
it('links the new parent when the office adds them, who can then sign in');
it('never changes the email or phone of someone the school already has');
it('never fills in a missing email on an existing guardian');              // refused, row unchanged
it('refuses when the phone or the email belongs to a staff member, but not both');
it('refuses a contact that belongs to a student');
it('refuses an exact match until the office confirms that person');
it('refuses to add when the phone and email belong to two people');
it('shows a waiting request only to the parent who asked');
it('tells the parent when it is declined, with the reason');
it('answers 404 for a child who is not the parent\'s');
```

- [ ] **Step 2:** Run. Expected: FAIL. **Step 3:** Implement. **Step 4:** Server gates, `npm run build`, `php artisan api:openapi`.
- [ ] **Step 5:** Commit `feat(people): a parent asks the school to add another parent`.

### S5: The whole school's attendance

**Files:** create `backend/app/Modules/Attendance/Queries/SchoolAttendance.php`, `Http/Api/V1/Resources/SchoolReportResource.php`; modify `ReportsController.php`, `Routes/api_v1.php`; test `backend/tests/Modules/Attendance/SchoolReportApiTest.php`.

**Interfaces (produces):** `GET attendance/reports/school?month=YYYY-MM`, permission `attendance.reports.view_all`:
`{"data": {"month","today","sections": [{"section_id","label","today": {"present","absent","leave","total"}|null, "percent_present": number|null}], "often_absent": [{"student_id","name","section_label","absent_days"}]}}`. `today` is null when the roll call is not taken. `often_absent` is 2 or more absent days in the month, most first, at most 50.

- [ ] **Step 1: Write the failing tests**

```php
it('gives every section today\'s count and the month\'s percentage');
it('says null, not zero, for a roll call not taken');
it('matches each section report for the same month');
it('lists students absent on two or more days, most first');
it('is refused to a facilitator without the whole-school permission');  // 403
it('uses a fixed number of queries for 5 and for 25 sections');
```

- [ ] **Step 2:** Run. Expected: FAIL. **Step 3:** Implement: the month from `attendance_monthly_summaries`, today's counts from the marks. **Step 4:** Server gates and `php artisan api:openapi`.
- [ ] **Step 5:** Commit `feat(attendance): attendance by class for the principal's app`.

### S6: The school's date for the app

**Files:** modify `backend/app/Platform/Identity/Http/MeController.php` and its resource; test `backend/tests/Platform/Identity/MeSchoolDayTest.php`.

**Interfaces (produces):** each school in `GET /me` gains `today` (YYYY-MM-DD) and `timezone` (such as `Asia/Thimphu`).

- [ ] **Step 1: Write the failing tests**

```php
it('gives each school its own date and time zone');   // two schools in zones where the date differs
```

- [ ] **Step 2:** Run. Expected: FAIL. **Step 3:** Implement. **Step 4:** Server gates and `php artisan api:openapi`.
- [ ] **Step 5:** Commit `feat(identity): the school's date for the app`.

**Phase A end:** simplify pass, serial test run, seed sweeps on S1, mutation testing on S1 and S4, Fable's review, one fix wave, then merge to `main`.

---

## Phase B: the app's base

### T1: Project, theme and widgets

**Files:** create `mobile/` with `flutter create --org bt.abit --project-name sms_app --platforms android,ios mobile`; `lib/core/ui/*`; `assets/fonts/`, `assets/logo.png`; `l10n.yaml`, `lib/l10n/app_en.arb`; test `test/core/ui/{theme_test,widgets_test}.dart`, `test/copy_test.dart`.

**Interfaces (produces):** set the store id from decision 4 on both platforms now. From the prototype, renamed: `AppPage`, `TabBody`, `AppCard`, `Pill`, `Tone`, `SectionHeader`, `Muted`, `Avatar`, `SchoolLogo`, `StatTile`, `StatRow`, `KV`, `RowTile`, `ListCard`, `EmptyState`, `Note`, `Field`, `Picker`, `OfflineBanner`, `toast`, `confirmSheet`, `textSheet`, `AppColors`, `AppType`, `AppRadius`, `display`. Stage badges are left out. New: `AsyncView<T>({required AsyncValue<T> value, required Widget Function(T) data, required VoidCallback onRetry})`, the one way screens show loading, an error with Retry, and data.

- [ ] **Step 1: Write the failing tests**

```dart
test('font sizes come only from AppType');                         // scans lib, as the prototype's theme_test does
test('no visible text says teacher or uses an em dash');           // scans app_en.arb
testWidgets('AsyncView shows a retry that calls onRetry', ...);
testWidgets('every widget fits a 320 wide screen at 1.3 text size', ...);
```

- [ ] **Step 2:** Run `flutter test`. Expected: FAIL. **Step 3:** Implement, with bundled fonts. **Step 4:** App gates; the app builds for both platforms.
- [ ] **Step 5:** Commit `chore(mobile): app project, theme and widgets`.

### T2: API client, money, dates and the contract test

**Files:** create `lib/core/api/*`, `lib/core/{money,dates,uuid}.dart`; test `test/core/api/*_test.dart`, `test/core/money_test.dart`, `test/contract/openapi_contract_test.dart`.

**Interfaces (produces)**
- `ApiClient.get / post / put / delete / upload`, returning decoded JSON. Base URL from `--dart-define=API_BASE_URL`. Sends the token, `Accept` and `X-App-Version`. 20 second timeout.
- `ApiProblem {int status, String code, String detail, Map<String, List<String>> errors, Map<String, dynamic> extra}`; `ApiOffline` when no answer came.
- `Stream<void> onSignedOut` (401), `Stream<String> onUpgradeRequired` (426).
- `CursorPage<T>`; `IdempotencyKey.forTap()`; `Money.parse(String)`, `Money.format()` giving `Nu. 140,000`, grouped in threes as the server's `Money` does; `SchoolDay.parse('YYYY-MM-DD')`.
- `ApiShape {String method, String path, List<String> reads}`: each repository lists one per call, for the contract test.

- [ ] **Step 1: Write the failing tests**

```dart
test('sends the token and X-App-Version');
test('turns problem+json into ApiProblem with its code and field errors');
test('turns a lost connection into ApiOffline, never a sign-out');
test('signals sign-out on 401 and upgrade on 426 with the version');
test('formats 140000.00 as Nu. 140,000 and shows chhetrum only when there are some');
test('every path and field the app reads is in docs/api/openapi-v1.json');
```

- [ ] **Step 2:** Run. Expected: FAIL. **Step 3:** Implement; amend ARCHITECTURE §7 for M1. **Step 4:** App gates.
- [ ] **Step 5:** Commit `feat(mobile): API client with a contract test`.

### T3: Update screen and app start

**Files:** create `lib/{main,app,router}.dart`, `features/update/update_required_screen.dart`; test `test/app_start_test.dart`.

**Interfaces (produces):** `routerProvider`; routes `/start`, `/login`, `/code`, `/home`, `/update`, and `/section/:name` for Home buttons.

- [ ] **Step 1: Write the failing tests**

```dart
testWidgets('opens on sign-in with no token, and on Home with one', ...);
testWidgets('goes to the update screen on 426 and cannot go back', ...);
testWidgets('opens Home from the last saved answer when offline', ...);
```

- [ ] **Step 2:** Run. Expected: FAIL. **Step 3:** Implement. **Step 4:** App gates.
- [ ] **Step 5:** Commit `feat(mobile): start, routes and the update screen`.

### T4: Sign in

**Files:** create `lib/core/{token_store,device_id,session_scope}.dart`, `lib/features/auth/**`; test `test/features/auth/*_test.dart`.

**Interfaces**
- Consumes `auth/request-code`, `auth/verify-code`, `auth/logout`.
- Produces `AuthController` with `AuthState = SignedOut | CodeSent(identifier) | SignedIn`; `SessionScope.clearAll()`, for a sign-out the person chose: deletes the token, the cached answers and that person's attendance store. `SessionScope.expired()`, for a 401: deletes the token and cached answers, and keeps that person's unsent attendance (M9). The device id stays.

- [ ] **Step 1: Write the failing tests**

```dart
testWidgets('says the same thing for a known and an unknown contact', ...);
testWidgets('shows auth.invalid_code inline and keeps the code screen', ...);
testWidgets('holds Resend for 60 seconds', ...);
test('signing out clears the token and every cached answer');
test('a 401 keeps unsent attendance for the same person and hides it from anyone else');
test('a sign-out with no connection still clears the phone');
testWidgets('signing out with unsent attendance asks first and names how many', ...);
```

- [ ] **Step 2:** Run. Expected: FAIL. **Step 3:** Implement. **Step 4:** App gates.
- [ ] **Step 5:** Commit `feat(mobile): sign in with a code`.

### T5: Email entry and the school's day

After S6.

**Files:** modify `features/auth/presentation/request_code_screen.dart`; create `lib/core/school_today.dart`; test `test/features/auth/email_test.dart`, `test/core/school_today_test.dart`.

**Interfaces (produces):** `String? normaliseEmail(String raw)`, null when it is not an email. `schoolTodayProvider(schoolId): SchoolDay`: the server's `today`, moved on by the clock in the school's `timezone` when the app stays open or offline past midnight.

- [ ] **Step 1: Write the failing tests**

```dart
testWidgets('a phone number is answered on the field: use the email the school has', ...);
test('an email is trimmed and lower-cased');
testWidgets('the code box takes a pasted code, and one of up to 32 characters', ...);
test('today is the school\'s date on a phone set to another time zone');
test('today moves on at the school\'s midnight, offline too');
```

- [ ] **Step 2:** Run. Expected: FAIL. **Step 3:** Implement. **Step 4:** App gates.
- [ ] **Step 5:** Commit `feat(mobile): email sign-in and the school's day`.

### T6: Home, schools and Settings

**Files:** create `lib/features/home/**`; test `test/features/home/*_test.dart`.

**Interfaces**
- Consumes `/me`, `/me/devices`, `my-sections`.
- Produces `Me`, `SchoolSummary {id, name, logoUrl, roles, roleNames, unreadCount}`, `selectedSchoolProvider`; `enum HomeSection` with the Stage 2 buttons only; `List<(HomeGroup, List<HomeSection>)> homeGroups(Set<String> roles)` in the prototype's order: School, My classes, My children, My school day, Me. Attendance also shows for a principal while a pulled section has `takes_roll_call`.
- A 403 `school.forbidden` reloads `/me`; a 404 on a child reloads the children. Both return to Home with a plain message.

- [ ] **Step 1: Write the failing tests**

```dart
test('a facilitator who is also a parent gets both groups and Me');
test('a school admin or accountant with only the staff role gets Me');
test('no button from Stage 3 or later exists');
test('a principal gets Attendance only while a class is theirs to take');
testWidgets('the school switcher shows only with two or more schools', ...);
testWidgets('no school linked: the contact-the-office message and Sign out', ...);
testWidgets('a role taken away while a section is open returns Home with a message', ...);
testWidgets('Settings signs out another device', ...);
```

- [ ] **Step 2:** Run. Expected: FAIL. **Step 3:** Implement. **Step 4:** App gates.
- [ ] **Step 5:** Commit `feat(mobile): one Home for every role`.

### T7: Notifications and push

**Files:** create `lib/features/inbox/**`; platform Firebase setup; test `test/features/inbox/*_test.dart`.

**Interfaces**
- Consumes `inbox`, `inbox/unread-count`, `inbox/{id}/read`, `inbox/read-all`, `me/devices/current/push-token`.
- Produces `NoticeTarget? routeFor(Notice n, Set<String> roles)`, keyed on `type`:

| Type | Opens |
|---|---|
| `attendance.absent`, `attendance.present_after_all`, `attendance.child_leave_answered` | the child's Attendance (a student: Today) |
| `attendance.child_leave_asked`, `overview.roll_call_reminder` | facilitator Attendance |
| `discipline.note_added`, `discipline.note_withdrawn` | the child's, or own, Discipline; for a facilitator told about their class, staff Discipline |
| `discipline.note_acknowledged`, `discipline.serious_note` | staff Discipline |
| `fees.claim_confirmed`, `fees.claim_rejected`, `fees.overdue_reminder_app` | the child's Fees |
| `leave.request_submitted` / `leave.request_decided` | Approvals / My leave |
| `people.guardian_request_answered` | Parents and guardians |
| anything else | the notice's own text; no crash |

- The push permission is asked after the first sign-in, with a sentence saying why. A push carries only `type`, `school_id` and `record_id`. Tapping it selects the school, reloads the first page of the inbox, finds the row by `type` and `target_id`, and opens its screen with that row's `student_id`. Not found: open Notifications.

- [ ] **Step 1: Write the failing tests**

```dart
test('every type in the table opens its section, and an unknown type opens its text');
testWidgets('a push for another school switches school first', ...);
testWidgets('a push whose notice is not on the first page opens Notifications', ...);
testWidgets('a push tapped while signed out opens after sign-in', ...);
testWidgets('the badge follows read and read-all, and reverts if the call fails', ...);
test('the token is sent again when Firebase changes it');
```

- [ ] **Step 2:** Run. Expected: FAIL. **Step 3:** Implement. **Step 4:** App gates. With `PUSH_DRIVER=fcm` and a real phone, one push arrives with the fixed text only.
- [ ] **Step 5:** Commit `feat(mobile): notifications and push`.

**Phase B end:** full gates, simplify pass, Fable's review, one fix wave. Run on both simulators against the local server.

---

## Phase C: families

### T8: Children, Overview and Fees

**Files:** create `lib/features/children/**`, `lib/features/fees/{data,application}/**`, `fees/presentation/{fees_screen,past_payments_screen}.dart`; test the same paths.

**Interfaces**
- Consumes `children`, `children/{id}/fees`, `/payments`, `/payments/{id}/receipt`, `/claims`.
- Produces `Child`, `pickedChildProvider` (shared by all family screens), `ChildSwitcher`; `ChildFees {summary, dues}`, `Due {..., DueDiscount? discount}`, `Payment`, `Claim`.
- `FeesView feesView(ChildFees f, List<Claim> claims)`: "To pay now" is the sum owed on overdue dues; if none is overdue it is the next due. "Coming next" is the rest. The due status comes from the server, never from the phone's date.

- [ ] **Step 1: Write the failing tests**

```dart
test('to pay now is what is overdue; with nothing overdue, the next due');
testWidgets('a waiting proof that covers it says there is nothing more to do', ...);
testWidgets('a rejected proof shows the school\'s reason and offers to send again', ...);
testWidgets('already_recorded shows the receipt, not a rejection', ...);
testWidgets('a discount line shows while it can still be earned', ...);
testWidgets('the receipt asks for a new link on every tap', ...);         // links last 5 minutes
testWidgets('fees.receipt_shared, receipt_voided and receipt_not_ready each say what to do', ...);
testWidgets('money already paid ahead shows as paid in advance', ...);
```

- [ ] **Step 2:** Run. Expected: FAIL. **Step 3:** Implement to match the prototype's Fees screen. **Step 4:** App gates.
- [ ] **Step 5:** Commit `feat(mobile): fees for parents`.

### T9: "I have paid"

**Full review.** After S1.

**Files:** create `fees/presentation/payment_proof_screen.dart`; test `test/features/fees/payment_proof_test.dart`.

**Interfaces:** `FeesRepository.sendProof({required String id, required String childId, required Money amount, required SchoolDay paidOn, required File screenshot, String? journalNumber, String? note}): Future<Claim>`. The id is made when the screen opens and kept until the server answers.

- [ ] **Step 1: Write the failing tests**

```dart
testWidgets('sends with only an amount and a screenshot', ...);
testWidgets('never asks which app was used', ...);
testWidgets('needs the screenshot, and says so', ...);
testWidgets('a journal number, if typed, is 5 to 12 digits', ...);
testWidgets('a used journal number shows the day it was first used, under the field', ...);
testWidgets('a double tap sends once; a retry after a lost reply sends the same id', ...);
testWidgets('the form is kept when sending fails', ...);
test('a large photo is made smaller before sending');                    // long side at most 2000 px, JPEG
```

- [ ] **Step 2:** Run. Expected: FAIL. **Step 3:** Implement. **Step 4:** App gates.
- [ ] **Step 5:** Commit `feat(mobile): parents send payment proof`.

### T10: Child's attendance and leave

After S2. **Files:** create `lib/features/attendance/family/**`; test the same path.

**Interfaces:** consumes S2's days, `attendance/reports/students/{id}`, `children/{id}/leave-requests` and its `cancel`, `calendar`. Produces `MonthCalendar(days, month)`, used again in T17.

- [ ] **Step 1: Write the failing tests**

```dart
testWidgets('colours each day and says "No roll call" where there was none', ...);
testWidgets('shows weekdays from the school calendar, Saturdays included if used', ...);
testWidgets('asks for leave with dates and a reason; "other" needs a note', ...);
testWidgets('shows each child_leave problem on the right field', ...);
testWidgets('cancels a waiting request, and offers no cancel once answered', ...);
testWidgets('a student sees the calendar and no Ask for leave button', ...);
```

- [ ] **Step 2:** Run. Expected: FAIL. **Step 3:** Implement. **Step 4:** App gates.
- [ ] **Step 5:** Commit `feat(mobile): a child's attendance and leave`.

### T11: Discipline for families, and the student's Today

**Files:** create `lib/features/discipline/family/**`, `lib/features/home/presentation/student_today.dart`; test the same paths.

**Interfaces:** consumes `children/{id}/discipline-notes` with `acknowledge`, `student/me`, `student/me/discipline-notes`, T10's calendar.

- [ ] **Step 1: Write the failing tests**

```dart
testWidgets('a parent ticks "I have read this" with an optional reply', ...);
testWidgets('already_acknowledged by the other parent refreshes, with no error', ...);
testWidgets('a withdrawn note shows as withdrawn with its reason', ...);
testWidgets('a student reads notes and cannot sign them', ...);
testWidgets('the student\'s Today shows no empty timetable or homework box', ...);
```

- [ ] **Step 2:** Run. Expected: FAIL. **Step 3:** Implement. **Step 4:** App gates.
- [ ] **Step 5:** Commit `feat(mobile): discipline notes for families and the student's day`.

### T12: Parents and guardians

After S4. **Files:** create `lib/features/guardians/**`; test the same path.

**Interfaces:** consumes S4's `GET children/{student}/guardians` and `POST children/{student}/guardian-requests`; codes `guardian_request.already_waiting`, `guardian_request.role_taken`.

- [ ] **Step 1: Write the failing tests**

```dart
testWidgets('lists names and relationships, with no contact details', ...);
testWidgets('offers only the free places, and nothing when all three are used', ...);
testWidgets('shows a waiting request in place of the button', ...);
testWidgets('shows a declined request with the reason and lets them ask again', ...);
testWidgets('says why the email is needed', ...);
```

- [ ] **Step 2:** Run. Expected: FAIL. **Step 3:** Implement. **Step 4:** App gates.
- [ ] **Step 5:** Commit `feat(mobile): parents and guardians`.

**Phase C end:** full gates, simplify pass, Fable's review, one fix wave. The owner tries it as a parent on a phone.

---

## Phase D: facilitators and staff

### T13: Offline attendance store and sync

**Full review: it holds attendance marks.** ARCHITECTURE §6.3 is binding.

**Files:** create `lib/features/attendance/take/data/{attendance_db,sync_service,attendance_repository}.dart`; test `test/features/attendance/take/*_test.dart`.

**Interfaces (produces)**
- Drift tables, each keyed by user and school: `rosters`, `sessions`, `marks`, `outbox_sessions`, `outbox_events`, `sync_state(cursor, review_window_from)`.
- `AttendanceRepository.saveRollCall({sectionId, date, Map<String enrolmentId, MarkStatus> marks})` and `savePeriod({sectionId, date, periodNo, exceptions})`. Each writes the outbox and the local marks in one transaction.
- `SyncService.sync(schoolId): Future<SyncOutcome>`, run on save, on opening the app, on coming back online, and by hand. One at a time per school.
- `Stream<List<PendingItem>> pending(schoolId)`, with the reason for each item the server refused.

**Rules**
- Push, then pull. Pull only from the last pull's cursor, never from the push's. Pull from 0 when a new section appears or `review_window_from` moves earlier.
- An outbox row is deleted only after an answer for it. `rejected` rows stay and are shown; the person can remove one after a confirm. `held_for_review` rows are answered, and say "waiting for the principal".
- The server's session id replaces the phone's.
- A push holds at most 500 sessions and 500 events: send in the order recorded, in batches, each with its sessions. `device_sent_at` is the clock at the moment of sending.
- Refused rows are not sent again by themselves.
- Offline before the day's first pull, the roll call's date is `schoolTodayProvider`; the server still refuses `future_date` and `not_a_school_day`.
- After a 401 the outbox waits, and is sent when the same person signs in again.
- On 403 `school.forbidden` stop retrying by itself, keep every row, and say so.

- [ ] **Step 1: Write the failing tests** (a fake server that follows §6.3)

```dart
test('a roll call saved offline survives a restart and is sent once online');
test('a lost reply sends the same event ids again and ends in the same state');
test('each outcome: applied, superseded, held and every rejected code');
test('the server\'s session id replaces the phone\'s');
test('resumes from the pull cursor, not the push cursor');
test('pulls from 0 when a section is new or the window moves earlier');
test('403 keeps the outbox and stops retrying');
test('601 waiting events go in two pushes, in order, and all are answered');
test('device_sent_at is the time of sending, not of saving');
test('after a 401 the same person signs in and the outbox is sent');
test('two syncs started together run as one');
test('another user on the same phone sees none of it');
test('sends recorded_at_device from the save, not from the send');
```

- [ ] **Step 2:** Run. Expected: FAIL. **Step 3:** Implement. **Step 4:** App gates.
- [ ] **Step 5:** Commit `feat(mobile): attendance that works offline`.

### T14: Roll call and the facilitator's Today

**Files:** create `take/presentation/{attendance_screen,roll_call_screen,pending_card}.dart`, `features/home/presentation/facilitator_today.dart`; test the same paths.

**Interfaces:** consumes only T13's `AttendanceRepository`, `SyncService` and `pending`, and `calendar`. Never calls sync itself. The principal uses the same screen for a class that is theirs that day.

- [ ] **Step 1: Write the failing tests**

```dart
testWidgets('everyone starts present; a tap cycles absent, on leave, present', ...);
testWidgets('accepted leave is filled in', ...);
testWidgets('saves offline and says it will send by itself', ...);
testWidgets('says a later mark was kept when one of yours was replaced', ...);
testWidgets('a facilitator with no roll call today is told it is not theirs today', ...);
testWidgets('on a day off school there is nothing to take', ...);
testWidgets('a class of 40 scrolls and saves with one hand: the button stays in view', ...);
testWidgets('Today shows only the roll call and leave to answer', ...);
```

- [ ] **Step 2:** Run. Expected: FAIL. **Step 3:** Implement. **Step 4:** App gates.
- [ ] **Step 5:** Commit `feat(mobile): morning roll call`.

### T15: Period attendance, leave asked by parents, class report

**Files:** create `take/presentation/{period_screen,child_leave_queue,class_report_screen}.dart`; test the same paths.

**Interfaces:** consumes T13's `savePeriod`; `GET attendance/leave-requests`, `POST attendance/leave-requests/{id}/accept` and `/decline` (codes `child_leave.not_waiting`, `child_leave.not_yours_to_answer`); `GET attendance/reports/sections/{section}`.

- [ ] **Step 1: Write the failing tests**

```dart
testWidgets('picks a class and Period 1 to 12, and fills in this morning\'s absentees', ...);
testWidgets('a tap marks absent, then left early with this period', ...);
testWidgets('is hidden when the school has period attendance off', ...);
testWidgets('accepts and declines leave; not_yours_to_answer refreshes the list', ...);
testWidgets('the class report shows today, the month and a chosen range', ...);
```

- [ ] **Step 2:** Run. Expected: FAIL. **Step 3:** Implement. **Step 4:** App gates.
- [ ] **Step 5:** Commit `feat(mobile): period attendance, leave requests and the class report`.

### T16: Writing discipline notes

After S3. **Files:** create `lib/features/discipline/staff/**`; test the same path.

**Interfaces:** consumes S3's `sections` and `students/find`; `GET` and `POST discipline/notes`, `POST discipline/notes/{id}/withdraw`, `GET discipline/students/{id}/notes`; codes `discipline.day_not_allowed`, `discipline.not_yours`, `discipline.withdrawn`.

- [ ] **Step 1: Write the failing tests**

```dart
testWidgets('finds a student by class or by name', ...);
testWidgets('offers only today and the last school day', ...);
testWidgets('asks before saving a serious note, naming who will be told', ...);
testWidgets('a double tap saves one note', ...);
testWidgets('withdraws an own note with a reason', ...);
testWidgets('the principal filters serious and unread', ...);
```

- [ ] **Step 2:** Run. Expected: FAIL. **Step 3:** Implement. **Step 4:** App gates.
- [ ] **Step 5:** Commit `feat(mobile): discipline notes for staff`.

### T17: Check in, my attendance, my leave

**Files:** create `lib/features/staff/**`; test the same path.

**Interfaces:** consumes `POST staff-attendance/check-in`, `GET staff-attendance/me`; `GET leave/types`, `leave/balances`, `leave/requests`, `POST leave/requests`, `POST leave/requests/{id}/cancel`; codes `staff_attendance.already_marked`, `staff_attendance.not_a_school_day`, `leave.not_staff`, `leave.type_unavailable` and the `leave.request.*` codes in `openapi-v1.json`. Reuses T10's `MonthCalendar`.

- [ ] **Step 1: Write the failing tests**

```dart
testWidgets('checks in once and shows the server\'s time', ...);
testWidgets('already_marked and not_a_school_day say what happened', ...);
testWidgets('shows what is left after requests still waiting', ...);
testWidgets('a half day is offered for a single day only', ...);
testWidgets('over_balance, overlaps, year_not_open and no_approver each have plain words', ...);
testWidgets('cancels a waiting request; an approved one says to call the office', ...);
```

- [ ] **Step 2:** Run. Expected: FAIL. **Step 3:** Implement. **Step 4:** App gates.
- [ ] **Step 5:** Commit `feat(mobile): staff check in and leave`.

**Phase D end:** full gates, simplify pass, Fable's review, one fix wave. The owner takes a roll call in flight mode on a real phone, then turns it off.

---

## Phase E: the principal

### T18: Today and staff leave

**Files:** create `lib/features/principal/{today,approvals}/**`; test the same paths.

**Interfaces:** consumes `GET overview/today`, `POST overview/roll-call/remind` (codes `overview.not_a_school_day`, `overview.nothing_to_remind`), `GET overview/approvals`, `GET overview/leave-requests`, `GET overview/leave-requests/show`, `POST overview/leave-requests/approve` and `/reject`: these three take the request's id in the query or body, not the path. Reuses T15's leave queue.

- [ ] **Step 1: Write the failing tests**

```dart
testWidgets('shows students, staff and each class\'s roll call', ...);
testWidgets('reminds the ones left, and says when nobody is left', ...);
testWidgets('hides the staff part when the server sends null', ...);
testWidgets('answers leave asked for a class that is mine today', ...);
testWidgets('a day off school shows staff who are in, and no roll calls', ...);
testWidgets('approves with an optional note and rejects with a required reason', ...);
testWidgets('not_waiting refreshes: someone else decided', ...);
testWidgets('other approvals show a count and open the website', ...);
```

- [ ] **Step 2:** Run. Expected: FAIL. **Step 3:** Implement. **Step 4:** App gates.
- [ ] **Step 5:** Commit `feat(mobile): the principal's day and leave approvals`.

### T19: Attendance reports

After S5. **Files:** create `lib/features/principal/reports/**`; test the same path.

**Interfaces:** consumes S5's `GET attendance/reports/school`, `GET attendance/reports/absent-today`, and T15's class report.

- [ ] **Step 1: Write the failing tests**

```dart
testWidgets('a class with no roll call says "Not taken", not 0%', ...);
testWidgets('a class opens its own report', ...);
testWidgets('lists who is absent today and who is often absent', ...);
testWidgets('no report the server lacks is offered', ...);
```

- [ ] **Step 2:** Run. Expected: FAIL. **Step 3:** Implement. **Step 4:** App gates.
- [ ] **Step 5:** Commit `feat(mobile): school attendance for the principal`.

**Phase E end:** full gates, simplify pass, Fable's review, one fix wave.

---

## Phase F: release

### T20: End to end against the real server

**Files:** create `mobile/integration_test/{parent,facilitator,staff,principal}_test.dart`, `mobile/bin/e2e.sh`, `backend/database/seeders/AppDemoSeeder.php`; update the root `README.md`.

**Interfaces:** `AppDemoSeeder` makes two demo schools with invented names: a parent with a child in each, a facilitator who is also a parent, a principal and a student. `e2e.sh` seeds a scratch database, never `sms_demo`, and runs all four files. Accounts confirm proofs only on the website, so a command `app:e2e-confirm-claim`, registered in local and testing only, stands in for them. The app takes an offline switch as a `ProviderScope` override, not a hidden button.

- [ ] **Step 1:** Write the flows:
  - a facilitator marks a child absent offline and syncs; the parent sees it;
  - a parent sends proof with no journal number; accounts confirm it; the parent opens the receipt;
  - a staff member asks for leave; the principal approves; the balance changes;
  - a parent with children at two schools sees each school's own data only.
- [ ] **Step 2:** Run `mobile/bin/e2e.sh` on an iOS simulator and an Android emulator. Fix what it finds. Expected: all four pass on both.
- [ ] **Step 3:** Commit `test(mobile): end-to-end flows against the real server`.

### T21: A login for store reviewers

**Full review: it touches sign-in.**

**Files:** modify `backend/app/Platform/Identity` (code request and check), `backend/config/mobile.php`; test `backend/tests/Platform/Identity/ReviewLoginTest.php`.

**Interfaces:** `config('mobile.review.email')`, `config('mobile.review.code_hash')`, `config('mobile.review.school_id')` and `config('mobile.review.until')`, all empty by default. With all four set, and until that date, that one email accepts that one code on the app's API, never on the website; no email is sent. The code is 32 random characters, because a fixed code never dies after wrong guesses as a normal one does. It works only while that school is the only one the login belongs to.

- [ ] **Step 1: Write the failing tests**

```php
it('does nothing when it is not set');
it('signs in the review email with the review code');
it('refuses the review code for any other email');
it('refuses when the review login belongs to any other school');
it('keeps the same limits on wrong codes');
it('refuses after its end date');
it('refuses on the website sign-in');
it('refuses to run with a code shorter than 32 characters');   // checked when it is set, by the command that hashes it
```

- [ ] **Step 2:** Run. Expected: FAIL. **Step 3:** Implement. **Step 4:** Server gates.
- [ ] **Step 5:** Commit `feat(identity): an opt-in login for app store review`.

### T22: Store builds

**Files:** create `docs/app-release-guide.md`, `docs/parents-sign-in-guide.md`; modify the Android signing and iOS project settings.

- [ ] **Step 1:** App icon, launch screen, version 1.0.0, release signing. Keys are kept outside git.
- [ ] **Step 2:** Permission texts: photos and camera ("to add your payment screenshot") and notifications. No location and no contacts. Confirm from the built Android manifest.
- [ ] **Step 3:** Draft the privacy policy page and each store's data form from what the app actually sends: name, contact, child's attendance, fees, screenshot, push token. The owner approves the text.
- [ ] **Step 4:** Build both release files against the hosted server; install through TestFlight and Play internal testing. If the Google account is a new personal one, start its closed test (12 people, 14 days in a row) with the first build that signs in, not at the end. The owner runs the four T20 flows on real phones.
- [ ] **Step 5:** Write the one-page sign-in guide for parents and the steps to publish.
- [ ] **Step 6:** Commit `chore(mobile): release builds and guides`. **The owner submits to the stores.**
- [ ] **Step 7:** Before submitting, when the owner says so: create the demo school and the review account on the hosted server with `AppDemoSeeder`, and set the four review settings (T21 builds the provision only); add a request limit to the API if the hosted server has none (none was found in the code); prepare screenshots, the privacy policy's web address, a contact for deleting data, the audience form (students sign in) and Apple's encryption answer.

**Phase F end:** simplify pass, full gates on both sides, mutation testing on T21, Fable's whole-app review, one fix wave.

---

## 7. Done when

- A parent, a facilitator, a staff member, a student and the principal can each do everything in the "Ready" and "Needs a change" rows on a real phone.
- A roll call taken with no signal reaches the server by itself, once.
- A payment proof with no journal number becomes a correct receipt.
- Both builds are installed from the stores' test channels and are ready to submit.

## 8. Ledger

Rulings made during the build, with the cost if wrong, and each phase's minors list go here.

| # | Task | Ruling or minor | Cost if wrong |
|---|---|---|---|
