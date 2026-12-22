# Roadmap — School Management System

**Status:** Draft v4, 2026-12-06. v4 follows the proposal to the pilot school (`docs/PROPOSAL.md`, owner decisions of 2026-12-05 and 2026-12-06): the teaching work moves ahead of payroll and is split in two, payroll moves to the end, three stages are promised for 31 January 2027, and a payment gateway is out of scope. **Stage numbers changed in v4:** old Stage 3 (Payroll) is now Stage 6; old Stage 4a and 4b (Timetable, Assignments, Class diary) are now Stage 3; old Stage 4c (Results) is now Stage 4; Stage 5 is unchanged; old Stage 6 (Wider rollout) is now Stage 7. Older specs, plans and code comments still use the old numbers. Draft v3, 2026-11-15, after owner decision O26: the mobile app moves to Stage 2, and fees, the ledger and full accounting move into Stage 1. Payroll alone stays in its own stage (Stage 3 in v3, Stage 6 from v4). v2 (2026-11-12) added Accounting, HR and the Class diary and reordered the stages. The stage order is the owner's. The dates in the "Promised to the pilot" column are the owner's, from the proposal; the other timings are estimates from v3.
**Source:** `docs/PRD.md` v2. **Architecture:** `docs/ARCHITECTURE.md` v1 (approved 2026-11-12); every stage follows it. Code is written by Claude; the owner reviews, decides, tests on real devices, deploys and works with the school. From v4 there are dates promised to the pilot school; see the overview.

Each stage gets its own detailed design (where needed) and implementation plan in `docs/superpowers/plans/` when its turn comes. A stage is finished only when the pilot school is using it for real, not when the code is merged.

## Overview

| Stage | Name | Main outcome | Code written | In real use by | Promised to the pilot (proposal) |
|-------|------|--------------|--------------|----------------|----------------|
| 1 | Foundation, Fees and Accounting | Schools, logins, setup, staff, students, import, tenancy and safety guard rails (`docs/ARCHITECTURE.md`); then fees, the ledger and full accounting on the staff web. The pilot drops the fee Excel sheet, and the books, bank reconciliation and month-end reports come from the system | 10–13 weeks: the foundation plan 4–5 weeks (17 tasks, ~20 build days; **Tasks 1–14 done 2026-11-14**), then the fees and accounting plan about 6–8 weeks | foundation: go-live in 1A; fees and accounts ~month 4½–5½ | 31 January 2027 |
| 1A | Go-live | Hosted, backed up with point-in-time recovery, real email (no SMS for the pilot), pilot onboarded on the staff web | a few days | ~week 7–8 | before 31 January 2027 |
| 2 | Attendance, Staff leave and the Mobile app | Pilot drops the paper registers and the leave register; parents, students and facilitators use the app; parents send payment proof and ask leave for a child in the app; discipline notes (added 2026-12-12) | 4–6 weeks | ~month 7–8, after app-store review | 31 January 2027, with the app released on the app stores |
| 3 | Timetable, Assignments, Class diary | Timetable built by the system with substitutes, assignments, the paper diary replaced | about 3 weeks (part of the old 4–5 week teaching stage) | from the first weeks of the school year | 31 January 2027 |
| 4 | Results, rubrics and performance | Term report cards and growth views from the system | about 2 weeks (the rest of the old teaching stage) | after the first exams of the year | 31 March 2027 |
| 5 | Library, Admissions, Enrichment, Appraisal | Barcode lending, online applications, after-school programs, staff appraisal and hiring | 3 weeks | ~month 12–13 | 30 April 2027 |
| 6 | Payroll | Payroll comes from the system | 2–3 weeks | after its parallel run of two to three months | 31 May 2027 |
| 7 | Wider rollout | More schools, government schools | ongoing | n/a | not part of the proposal |

**About the promised dates (v4).** The "Promised to the pilot" column is what `docs/PROPOSAL.md` tells the school, and it overrides the two estimate columns where they disagree. The estimate columns are from v3 and were made before any of the fees or accounting code was written; the building has since run far ahead of them, which is why the owner chose these dates. The 31 January 2027 date carries the rest of the accounting plan, go-live, the mobile app with attendance and leave, and the timetable, assignments and class diary, with app-store review inside it. There is no slack. What can move it: the app-store accounts (open them in December; Apple's enrolment and Google's testing rules for new accounts can each take weeks), the school's inputs (fee rules, student lists, the accountant's answers, and for the timetable the periods per day, subjects per class and who teaches what), and the owner's review and device-testing time. **The proposal is signed (owner, 2026-12-22)**, so these dates are now commitments. Additions agreed with the school on top of it (PRD §8d) are included in the price and are listed under each stage below; for 31 January 2027 only the timetable upload, the diary changes and announcements are added. The proposal's dates for Stages 4 to 6 were suggested by Claude and not separately confirmed by the owner. Open point, raised with the owner on 2026-12-06: the proposal says a stage is delivered when the school is using it for real work, but several exit criteria below need a full month or a full term of use, and payroll needs a two to three month parallel run, so a promised date cannot mean "exit criteria met". Until the owner decides, read a promised date as "ready for the school to use". The price and what the school has been promised are summarised in PRD §8c. The proposal ties 30% of the price to approval, 40% to the app being available to install and the last 30% to all six stages being delivered.

**About the timings.** Estimates first made on 2026-11-12 and redone on 2026-11-15 for O26, counted from the start of Stage 1. They assume the owner spends about 2–3 hours a day starting sessions, answering questions and reviewing, five days a week; less time stretches them proportionally. "Code written" is building time. "In real use by" adds review, owner and school decisions, pilot use until each stage's exit criteria are met, and fixes from pilot feedback. The foundation plan is running ahead of its estimate; the dates above do not count on that. O26 adds money work to Stage 1, so Stage 1 grows and Stage 2 shrinks. Because Stage 2 now waits for Stage 1's fee and month-close exit criteria, the app and attendance arrive about two to three months later than in v2, and Stages 3–5 about two months later. The biggest risks to the dates: fee rules and the accountant's answers arriving late (PRD §8a, §8b), which are now on Stage 1's critical path; report-card variation between schools; and app-store review, now in Stage 2.

Order rule: a stage starts only after the previous stage's exit criteria are met, with three exceptions. Design work for the next stage can run while the pilot tries the current one. Stage 1A go-live can follow the foundation plan, while the fees and accounting plan is still being built; fees and accounting go live when they are built (controller ruling, 2026-11-15). From v4, to meet the promised dates, Stages 2 and 3 are built as soon as the Stage 1 build is finished, while the pilot is still trying Stage 1; each stage's exit criteria are still judged in order. Stage 6 payroll can be built and start its parallel run while earlier stages are still in pilot use, because that run is waiting time, not build time.

---

## Stage 1 — Foundation, Fees and Accounting

Stage 1 has two plans (controller ruling, 2026-11-15):
- **The foundation plan:** `docs/superpowers/plans/2026-11-08-stage-1-foundation.md` (v2, approved 2026-11-12; uses "facilitator" throughout). Tasks 1–16 and 21. Its Tasks 17–20 (the mobile API and the Flutter app) moved to Stage 2 unchanged (O26).
- **The fees and accounting plan:** written after its own design. Claude drafts the design with sensible defaults and marks each open rule from PRD §8a and §8b for the owner to confirm before any code (O26).

Order (O26, then the owner's 2026-11-15 goal): finish the foundation plan's Tasks 15 and 16; then the fees and accounting design (defaults, owner confirms) and the fees build; Task 21 (the two-school demo seed) moves after them.

**Progress (2026-11-15)**
- **Done: Tasks 1–14 (with 14a), 2026-11-14.** Tasks 1–9: repository and Postgres roles; three-layer tenancy; school context in jobs and console; guard-rail suites and CI file; identity and one-time codes; contact binding; API conventions and sign-in; staff roles and permissions; insert-only audit events. Task 10: academic years (no overlaps, one current), permanent classes, per-year sections with class facilitators, subjects. Task 11: students (CID encrypted with a per-school blind index), guardians, one enrolment per student per year with dated section placements, section changes, promotion, leaving, and a class-correction action. Task 12: the school web: a shared UI kit, the shell, per-school web addresses, and sign-in with a one-time code. Task 13: the setup and staff screens. Task 14a: the student record from the pilot's admission form. Task 14: the student, guardian, section-change and promotion screens.
- Each task was reviewed on its own and given a `/simplify` pass; each batch was reviewed whole by Claude Fable and its findings fixed. 875 tests pass, serial and parallel; PHPStan max level clean; nothing pushed yet.
- **Architecture changes approved during the build:**
  - the read-only `sms_definer` role (ARCHITECTURE §2.2);
  - owner decisions O1–O25 of 2026-11-13 and 2026-11-14 (ARCHITECTURE §11), among them voiding instead of deleting, re-admission, reopening a closed year, the student record from the admission form, and who sees health information;
  - modules may read core-module models directly (§1.2; the guard rail now matches it);
  - owner decision O26 of 2026-11-15: this stage order.
- **In progress: Task 15** (the owner area and support access). **Next:** Task 16 (Excel import), then the fees and accounting design and the fees build; Task 21 (the two-school demo seed) after them.
- **2026-12-03:** the fees build (Phases A to C), Task 16 (Excel import) and Task 21 (the two-school demo seed) are done and committed. The year-end screens (Tasks 22 and 23: remove or replace a parent; mark a student as left, enrol an existing student in a year, re-admit) are done too, reviewed and committed on `main` (2026-12-04). 2079 tests pass, serial and parallel; PHPStan max level clean; nothing pushed yet.
- **2026-12-08:** the accounting plan (the ledger screens, payables, banking, reports, budgets and the month close; Phases L, E, F and G) is built and committed on `main`. Both demo schools hold a year of books. Before go-live: the whole-phase review of Phase G and its fixes, the browser checks of the Payables, Banking and reports screens, and the accountant's go-live checklist (`docs/accounting-go-live-checklist.md`).

**Delivers — Foundation**
- Multi-school platform with strict isolation between schools.
- Passwordless login: email code, SMS code fallback. One login across schools.
- Fixed roles: school admin, principal, accountant, facilitator, librarian; parent and student derived from records.
- Platform owner panel: create schools, switch on/off, usage counts. Time-limited, logged support access.
- School setup: academic years, classes, sections, class facilitators, subjects, staff.
- Students, guardians, per-year enrolments, section changes, year-end promotion.
- Validated Excel import of existing students and guardians.
- No mobile app yet: the sign-in API exists, and the app comes in Stage 2.

**Delivers — Fees (PRD §7.2), on the staff web**
- Configurable fee heads per school, including heads that apply to selected students only; fee plans per student (annual, half-yearly, monthly); generated dues.
- Paid / due / overdue at a glance by student, class and school.
- Accounts staff record payments: cash, and mBoB/MPay transfers with the journal number. Duplicate journal number check; receipts.
- Automatic overdue reminders by SMS on a schedule per school.
- Reports: collections, outstanding by class, student statements.
- Every due, concession, payment, refund and write-off posts to the ledger automatically.
- Parent payment proof in the app (journal number and screenshot) comes with the app in Stage 2.

**Delivers — Ledger core (PRD §7.10)**
- Chart of accounts per school, from a standard school template; financial year per school.
- Double-entry journals that always balance; manual journals for the accountant; corrections by reversing entry only; full audit trail.
- Bank and cash accounts; opening balances brought in from the school's current books.
- Trial balance and general ledger reports.

**Delivers — Expenses and payables (PRD §7.10)**
- Suppliers, bills with a photo, payments out by transfer, cheque or cash; principal approval above a set amount.
- Petty cash float and running balance; amounts owed to each supplier.

**Delivers — Bank reconciliation (PRD §7.10)**
- Import statements from the school's banks; automatic matching to receipts and payments; the accountant confirms or fixes. Payroll payments join the matching when payroll arrives (Stage 6).
- mBoB/MPay fee payments recorded with their journal number arrive already matched; unmatched items stay listed until resolved.

**Delivers — Financial reports and month-end close (PRD §7.10)**
- Income and expenditure, balance sheet, cash flow, budget against actual, fee income tied back to the ledger.
- Month close and logged reopening; Excel and PDF export for the board and auditor.

**Must be answered before the fees and accounting design** (PRD §8a, and the accounting items of §8b from the school's accountant). Claude drafts the design with a sensible default for each and marks it for the owner to confirm before any code (O26).
- Plan pricing: separate prices per plan or the annual amount split.
- Per-student fee heads (e.g. hostel only for boarders).
- Scholarships, concessions, sibling discounts.
- Partial payments, mid-year joiners and leavers, arrears into next year, refunds.
- Receipt numbering rules.
- Enrichment fees are monthly (decided). Open: whether joining or leaving mid-month is charged in full, in part, or not at all.
- Who pays for SMS, and whether there's a per-school cap. Not a question for the pilot: on 2026-12-07 the owner decided the pilot uses email only, no SMS (PRD §8a). Still open for other schools.
- Chart of accounts and financial year, from the school's accountant.
- Banks and sample statements; what the auditor and board expect; approval rules and limits.

**Exit criteria**
- Pilot school's real student list imported without hand-fixing in the database.
- Every pilot staff member can sign in.
- No test or manual check shows any data crossing between two schools.
- Pilot runs a full month of fees with no fee Excel sheet.
- The fee outstanding report takes under a minute.
- Accounts records an mBoB/MPay payment, with the duplicate check and the receipt, in under 30 seconds on average.
- The trial balance from the system agrees with the accountant's figures for that month.
- The accountant closes a month within three working days of month-end with no spreadsheet.

---

## Stage 1A — Go-live

Short stage. It can follow the foundation plan, so the pilot uses setup, staff and students on the live system while fees and accounting are built (controller ruling, 2026-11-15).

**Delivers**
- Production hosting on a single cloud server (Docker Compose), HTTPS, continuous database backup with point-in-time recovery, versioned file storage, and a scheduled automated restore drill (ARCHITECTURE §11).
- Real email delivery for login codes.
- No SMS for the pilot (owner, 2026-12-07): the SMS provider is not needed for this go-live. Instead, fee reminders must go out by email (they are built for SMS today), and a way to sign in is needed for anyone without an email address. For other schools: SMS provider chosen and integrated behind the existing `SmsSender` interface, verified on Bhutan Telecom and TashiCell numbers.
- Error monitoring and basic uptime alerts.
- Onboarding pack for the pilot: the Excel template and a short guide for staff to sign in.
- The app's distribution and the parents' sign-in guide move to Stage 2 (O26).
- The school website: collect the Our People names (board, management, facilitators) and the Academies fine-arts photo from the school for staff to fill in; list every staff address in STAFF_HOSTS, then point nazhoenpelri.com and www at the server and set it with Website domain in the owner area; set `upload_max_filesize` 12M, `post_max_size` 256M and `max_file_uploads` 20 on the server; make the public disk a public bucket; ship `website-demo/assets` with the deploy or set `WEBSITE_STARTING_PHOTOS`, and set `WEBSITE_STARTING_CONTENT_SCHOOL` to the pilot school's slug, before switching the website on.

**Decisions needed from the owner**
- Hosting provider, and whether data must be hosted in Bhutan. The pilot's yearly running cost (from the second year, PRD §8c) was estimated on a DigitalOcean 4 GB server with backups and file storage; the provider is not formally chosen.
- SMS provider. Not needed for the pilot, which uses email only (owner, 2026-12-07; this replaces the 2026-12-06 plan for YDF to hold the provider account). Open instead: how a parent or staff member without an email address signs in.
- The web address. YDF buys and renews it in its own name (2026-12-06); go-live needs it bought and pointed at the server.

**Exit criteria**
- The pilot uses the live system daily for setup and sign-ins for two weeks with no data loss and no unexplained sign-in failures.

---

## Stage 2 — Attendance, Staff leave and the Mobile app

The pain the product was started for. Attendance needs the app, so the app arrives here, and parent payment proof, push notifications and absence alerts arrive with it (O26). Needs its own design document before planning.

**Progress (2026-12-17)**
- Design: `docs/superpowers/specs/2026-12-12-stage-2-app-attendance-staff-design.md` (owner approved). Stage 2 is built in three parts.
- **Part 1 built** (plan `docs/superpowers/plans/2026-12-12-stage-2-part-1-app-attendance.md`): the server side of the app's sign-in home (`/me`, devices, children, sections, a student's own record), the school calendar, the inbox with push and email, a required parent email, student attendance (morning roll call and periods, offline sync, absence alerts, held changes for review, month finalise, reports on web and API), parent leave for a child, discipline notes, and the published API description `docs/api/openapi-v1.json`. Left for Part 1: the last review and its fixes, then the owner confirms its rulings.
- **Part 2 built (2026-12-17)** (plan `docs/superpowers/plans/2026-12-12-stage-2-part-2-staff.md`), on its own branch, not yet on `main`: the full staff profile (CID, employment type, contract and probation end dates with reminders to the principal, qualifications, position and bank account history, documents), school-set leave types with a policy for each leave year, the leave ledger with the yearly grant, carry-forward and adjustments, the app's API for staff check-in, the staff member's days and asking for leave, deciding leave on the web (the approvals inbox), the office's staff attendance board with today's staff counts on the school home, and the roll call handed to the principal when the class facilitator is on leave. Left for Part 2: the Phase D end (tidy-up, full gates, mutation testing, Fable's whole-phase review and one fix wave), then it lands on `main`, and the owner confirms its rulings.
- Part 2 is on `main` since 2026-12-17 (e2d0f875), its Phase D end done; the owner confirms its rulings.
- **Part 3 built (2026-12-17)** (plan `docs/superpowers/plans/2026-12-12-stage-2-part-3-fees-principal.md`), on its branch `stage2-fees`, rebased on Part 2 and through both phase ends (full gates, mutation testing, Fable's reviews and fix waves), ready to merge into `main`: a parent sees each child's dues, payments and receipts in the app (a receipt through a 5-minute signed link); parents send payment proof (journal number and screenshot), with a journal number taken once school-wide; accounts confirm proof into the books through the web payment path, or reject it with a reason, on a new Payment proof screen, and the family is told; overdue reminders by the app (inbox, push and email) or by SMS, chosen per school; the principal's app API: today (students, roll calls, staff), reminding roll-call takers, the approvals summary, and deciding staff leave in the app. Left for Part 3: the merge into `main`, then the owner confirms its rulings (the plan's Ledger, P45 to P150, with the owner questions in HANDOFF).
- Next: the Flutter app itself. Plan drafted 2026-12-22, waiting for the owner's review: `docs/superpowers/plans/2026-12-22-mobile-app-release-1.md` (the Stage 2 screens, with six server changes).

**Delivers — Mobile app** (the foundation plan's Tasks 17–20, unchanged)
- Mobile API: the signed-in user and their schools (`/me`), a parent's children, a facilitator's sections, a student's own record. The general API throttle.
- Flutter app: skeleton, sign-in, school switcher, simple parent, facilitator and student home screens.
- Android build distributed to the pilot (Play Store internal testing or direct APK); iOS via TestFlight if pilot parents use iPhones. A one-page guide for parents to sign in.
- From v4: the owner wants the app released on the Play Store and the App Store by 31 January 2027, so the store accounts are opened in December and the first release is submitted by mid-January. The first release carries sign-in, attendance and absence alerts, fees and payment proof, staff attendance and leave, and notifications; later stages arrive as app updates.
- The foundation plan's checks that need the mobile API (the shared guardian sees one child in each school through `/me` and `/children`) run here, with Task 17.
- Carried from Task 22: the children list reads only parent links that are not ended. A guardian with no linked child at a school must not be offered that school in the switcher, nor counted as an active user there.

**Delivers — Parent payment proof and push (PRD §7.2, §6.3)**
- Parent payment proof in the app: child, amount, mBoB/MPay journal number, screenshot.
- Accounts verification queue for claimed payments, with the duplicate journal number check from Stage 1; a confirmed claim posts like any other payment.
- Push notifications set up in the app; overdue fee reminders also by push.

**Delivers — Student attendance (PRD §7.3)**
- Morning roll call by the class facilitator in the app: everyone present by default, tap exceptions (absent, on leave).
- Period attendance by subject facilitators, switchable per school. Mid-day departures with the period recorded. Until timetables exist (Stage 3), the facilitator picks the class and period by hand.
- Offline marking with later sync. Later-recorded mark wins, changes logged.
- Parents notified when their child is marked absent.
- Automatic reports: student days present, class percentages, absentee lists, leave summaries, by day, month and term. Facilitator, principal and parent views.

**Delivers — Staff records, attendance and leave (PRD §7.11)**
- Full staff profile on top of Stage 1's staff list: employment type, contract and probation dates, qualifications, bank account, documents.
- Daily staff attendance; who is present and on leave today on the school overview.
- School-set leave types, entitlements and carry-forward; leave requests in the app, approval by the principal, automatic balances.

**Delivers — Parent leave requests for a child (owner, 2026-12-12)**
- A parent asks in the app for leave for their child (dates and reason); the class facilitator sees it, and approved days show as "on leave" in attendance.

**Delivers — Discipline notes (owner, 2026-12-12; was shown with Stage 3 in the prototype)**
- Staff add a note to a student's record in the app or on the web: the day (today or the last school day), what happened, and how serious (minor or serious). Saving tells the parents.
- Parents see their child's notes and tick "I have read this".
- The class facilitator and the principal see the full record; another facilitator sees only the notes they wrote. The principal has a school-wide list with a "serious only" filter.

**Added owner, 2026-12-22, PRD §8d**, in an app update after the first release
- Staff scanner station (QR code or barcode), check-out, late and early times, short leave.
- Parents call a facilitator from the app within hours the school sets.

**Must be answered before the Stage 2 design** (PRD §8b)
- Leave types, entitlements and carry-forward rules.

**Exit criteria**
- Most guardians can sign in to the app.
- Pilot runs a full month of attendance with no parallel log book totals.
- The month-end attendance report takes under a minute.
- Accounts verifies a claimed payment in under 30 seconds on average.
- Morning roll call for a class of 30 takes under a minute.
- The leave register is dropped; staff leave balances are right in the system.

---

## Stage 3 — Timetable, Assignments, Class diary

What facilitators and parents use from the first day of the school year. Until v4 this was the first two parts of one teaching stage with Results; the owner moved it ahead of payroll and promised it for 31 January 2027. Ships in this order, because each one feeds the next: timetable (feeds period attendance), then assignments and diary (feed results in Stage 4).

**3a — Timetable (PRD §7.4)**
- Inputs: periods per day, days per week, subject period counts per class, facilitator-subject-section assignments.
- Clash-free generator with practical constraints (facilitator availability, same-subject-per-day limit) and an explanation when no timetable is possible.
- Upload of a finished timetable from Excel, checked before saving (owner, 2026-12-22). Built before the generator, so the school can start the year with it.
- Manual editing with clash warnings; daily substitutes. Every period shows its subject and facilitator.
- Published timetables in the app; period attendance now prompts the right facilitator for the right class.
- Facilitators now see every section they teach, not only their class-facilitator section.
- Approved staff leave (Stage 2) shows as gaps that need a substitute. So does a facilitator marked absent in the day's staff attendance with no leave request.
- The chosen substitute's name replaces the absent facilitator's in that day's timetable for facilitators, students and parents; the substitute is notified, and period attendance for that period is asked of the substitute and recorded under them. The cover is for that day only (owner requirement, 2026-12-06; PRD §7.4).

**3b — Assignments (PRD §7.5)**
- Facilitators create assignments for a class or section with attachment and due date.
- Notifications to students with logins and to parents.
- Photo or file submissions, compressed on the phone; late submissions flagged.
- Submission tracking, marks with optional comment, visible to student and parent.
- A "tick when done" hand-in option, where the parent ticks the work off instead of uploading (PRD §7.5, [Call]).

**Class diary (PRD §7.9)**, ships with Assignments in 3b
- Daily diary per section: homework, classwork and notes from each subject facilitator; private notes to one family.
- Parents read and sign in the app with an optional reply; missed days can be signed late.
- Sign-off list and push reminders for the class facilitator; signing rates by class for the principal.
- Topic taught as a kind of diary line; the principal reads every class's diary and assignments as they are entered (owner, 2026-12-22).

**Announcements (PRD §6.3)** (owner, 2026-12-22)
- To the whole school from the office or principal, or to a class from its facilitator; in the app and by push.

**Needs a design document before planning.** Needed from the school first: periods per day and days per week, subjects and weekly period counts per class, and which facilitator teaches what.

**Exit criteria**
- Most parents sign the class diary on a typical day, and the paper diary is dropped.
- Pilot uses the generated timetable, with manual edits, for a full term.

---

## Stage 4 — Results, rubrics and performance

Split from the teaching stage in v4. The school does not need it until the first exams of the year, and its design waits on the school's real report card, so it follows Stage 3 instead of shipping with it.

**Results, rubrics and performance (PRD §7.6)**
- Per-school assessment structure: terms, exams, continuous assessments, weightings.
- Per-school rubrics with criteria and levels.
- Mark and rubric entry on web and app; optional inclusion of assignment marks.
- Automatic totals, percentages and grades; principal approval locks the term.
- Report cards from a few layouts with school logo and chosen sections: printable and sent to parents in the app.
- Performance views across terms for students, classes and subjects.
- **Added owner, 2026-12-22, PRD §8d**: marks import from Excel, EMIS wording for subject remarks, the Academic Committee's check before the principal approves, optional e-signatures, report cards as PDF.

**Needs a design document before planning.** Likely owner questions: the pilot's actual report card and rubrics (bring real examples), grading scales, how exams are weighted.

**Exit criteria**
- Pilot publishes a term's report cards entirely from the system.

---

## Stage 5 — Library, Admissions, Enrichment programs, Appraisal and recruitment

**Library (PRD §7.7)**
- Catalogue with copies tracked individually; barcode label printing.
- Lending and returns by phone camera scan, USB scanner or typed accession number.
- Student and facilitator borrowers; loan period per school; optional fines.
- Overdue list and reminders; borrowed books visible to students and parents.
- Book import from Excel (owner, 2026-12-22).

**Admissions (PRD §7.1)**
- The pilot's 2027 intake is taken on paper and comes in with the Stage 1 import or is typed in by the office; online admissions are first used for the 2028 intake (confirmed with the owner, 2026-12-06).
- Online application by link or in the parent app, with document photos; required fields and documents per school.
- Status workflow (submitted, documents missing, approved, rejected, waitlisted) with parent notifications.
- Office entry of paper applications.
- Total and filled places per class, live on the public admissions page (owner, 2026-12-22).
- Approval assigns class and section and creates the student and enrolment; admission fee becomes the first due item.

**Enrichment programs (PRD §7.8)**
- Programs with instructor, schedule, eligible classes, places and a monthly fee.
- Office enrolment and parent sign-up requests from the app, with a waiting list for full programs.
- Enrolment adds the program's monthly fee to the student's dues each month under the Enrichment program fee head (Stage 1 fee heads must support "applies to selected students only").
- Session registers taken by the instructor in the app.

**Appraisal and recruitment (PRD §7.11)**
- Appraisal twice a year (owner, 2026-12-22), with diary and assignment figures shown to the reviewer, school-set criteria, self-review, principal or line-manager review; staff see their own.
- Job openings, applicants, interview notes; a hired applicant becomes a staff record.

**Exit criteria**
- Pilot library stops using the register book.
- Pilot runs its next intake through online admissions.
- Pilot runs a term of enrichment programs, including their fees, from the system.
- Pilot runs one appraisal cycle in the system.

---

## Stage 6 — Payroll

Moves payroll in. Last of the pilot's stages from v4 (owner decision, 2026-12-06): nothing in Stages 3 to 5 depends on payroll, and it needs the accountant's rates and a parallel run before anyone relies on it. Needs a design document before planning, reviewed by the school's accountant. Payroll must be right to the ngultrum before anyone relies on it.

**Delivers — Payroll (PRD §7.11)**
- Salary structures, allowances and deductions; every rate, slab and ceiling set in settings with an effective date.
- Monthly run: calculate, review, approve, lock; unpaid leave from Stage 2; prorating for joiners and leavers.
- Payslips in the app, bank transfer list, deduction reports for the accountant to file; the approved payroll posts to the ledger, and its bank payments join Stage 1's reconciliation.

**Added owner, 2026-12-22, PRD §8d**
- Salary advances recovered in instalments; payslips as PDF; school assets held by staff, signed for in the app.

**Not in this stage any more — Dzongkha interface (PRD §6.4).** The owner took it out of the proposal on 2026-12-07, so it is not promised to the pilot and goes back to Wider rollout (Stage 7). What it would take, kept for later:
- A language choice per person on the website and in the app; every interface string translated (all text is already in translation files).
- Check that Dzongkha script displays correctly on the website, in the app, on printed receipts, payslips and report cards, and in SMS.
- Still to be agreed: who supplies and checks the Dzongkha wording. Machine translation alone is not good enough to ship.

**Must be answered before the Stage 6 design** (PRD §8b)
- Current deduction rates and slabs, how often they change, and one real month of payroll to test against.
- Who approves payroll, and above what amounts.

**Exit criteria**
- Payroll matches the school's existing payroll to the ngultrum for two to three months in parallel, then replaces it.

---

## Stage 7 — Wider rollout (ongoing)

- Onboard the next private schools, then government schools; check that configurable fee heads cover government charges.
- Performance and cost check at 1,500 students per school and many schools.
- Not here: AI integration. Out of scope (owner decision, 2026-12-06; PRD §3).
- Billing schools through the platform, if wanted.
- Later list from PRD §9: fixed assets and depreciation, online filing of returns, inventory, custom roles, advanced timetable constraints.
- Not here: a payment gateway (paying fees inside the app, or direct mBoB/MPay integration). The owner ruled it out of scope on 2026-12-06; it can be built only as separately priced work if a school asks (PRD §3).

---

## Cross-cutting threads

These run through every stage rather than living in one.

- **Isolation between schools:** every new table uses the school scope, and every stage adds isolation tests for its models.
- **Notifications:** SMS from Stage 1, only where the PRD calls for it (codes, fee reminders); push set up with the app in Stage 2 and reused after.
- **Money integrity:** from Stage 1 on (the fees and accounting plan), anything that moves money posts a balanced ledger entry, and tests check that the trial balance always balances. Posted entries are never edited.
- **Facilitator, not teacher:** all interface text and documents say "facilitator".
- **Translation:** every new string goes into translation files.
- **Pilot feedback:** after each stage ships, collect pilot feedback before designing the next stage, and update the PRD if the feedback changes it.

