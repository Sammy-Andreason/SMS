# Roadmap — School Management System

**Status:** Draft v2, 2026-11-12; Stage 1 progress updated 2026-11-13. Adds Accounting, HR and the Class diary, and reorders the stages. Not yet approved.
**Source:** `docs/PRD.md` v2. **Architecture:** `docs/ARCHITECTURE.md` v1 (approved 2026-11-12); every stage follows it. Code is written by Claude; the owner reviews, decides, tests on real devices, deploys and works with the school. No hard deadline.

Each stage gets its own detailed design (where needed) and implementation plan in `docs/superpowers/plans/` when its turn comes. A stage is finished only when the pilot school is using it for real, not when the code is merged.

## Overview

| Stage | Name | Main outcome | Code written | In real use by |
|-------|------|--------------|--------------|----------------|
| 1 | Foundation | Schools, logins, setup, staff, students, import, app shell, tenancy and safety guard rails (`docs/ARCHITECTURE.md`) | 4–5 weeks (21 tasks, ~22 build days). **Tasks 1–9 done 2026-11-13** | — |
| 1A | Go-live | Hosted, backed up with point-in-time recovery, real email and SMS, pilot onboarded | a few days | ~week 7–8 |
| 2 | Attendance, Fees and Ledger | Pilot drops the paper registers, the fee Excel sheet and the leave register; fees post to the books | 5–7 weeks | ~month 4½–5½ |
| 3 | Accounting and Payroll | Books, bank reconciliation, month-end reports and payroll come from the system | 5–6 weeks | ~month 5 for accounts; ~month 7–8 for payroll, after its parallel run |
| 4 | Timetable, Assignments, Diary, Results | Teaching workflow, the paper diary replaced, term report cards | 4–5 weeks | ~month 8–9 |
| 5 | Library, Admissions, Enrichment, Appraisal | Barcode lending, online applications, after-school programs, staff appraisal and hiring | 3 weeks | ~month 10–11 |
| 6 | Wider rollout | More schools, government schools, Dzongkha | ongoing | — |

**About the timings.** Estimates made on 2026-11-12, counted from the start of Stage 1. They assume the owner spends about 2–3 hours a day starting sessions, answering questions and reviewing, five days a week; less time stretches them proportionally. "Code written" is building time. "In real use by" adds review, owner and school decisions, pilot use until each stage's exit criteria are met, and fixes from pilot feedback. The biggest risks to the dates: fee rules and the accountant's answers arriving late (PRD §8a, §8b), report-card variation between schools, and app-store review.

Order rule: a stage starts only after the previous stage's exit criteria are met, with two exceptions. Design work for the next stage can run while the pilot tries the current one. Stage 4 can start while Stage 3's payroll is in its parallel run, because that run is waiting time, not build time.

---

## Stage 1 — Foundation

**Plan:** `docs/superpowers/plans/2026-11-08-stage-1-foundation.md` (v2, approved 2026-11-12; uses "facilitator" throughout).

**Progress (2026-11-13, evening)**
- **Done: Tasks 1–13.** Tasks 1–9: repository and Postgres roles; three-layer tenancy; school context in jobs and console; guard-rail suites and CI file; identity and one-time codes; contact binding; API conventions and sign-in; staff roles and permissions; insert-only audit events. Task 10: academic years (no overlaps, one current), permanent classes, per-year sections with class facilitators, subjects. Task 11: students (CID encrypted with a per-school blind index), guardians, one enrolment per student per year with dated section placements, section changes, promotion, leaving, and a class-correction action.
- Each task was reviewed on its own. Each batch (1–9, then O1 + 10–11) was reviewed whole by Claude Fable and its findings fixed. 628 tests pass, serial and parallel; PHPStan max level clean; nothing pushed yet.
- **Architecture changes approved during the build:**
  - the read-only `sms_definer` role (ARCHITECTURE §2.2);
  - owner decisions O1–O6 of 2026-11-13 (§3.12, §11);
  - owner decisions O7–O10 of 2026-11-13: leaving closes the enrolment; one guardian per phone per school, confirmed on screen; class correction allowed; CID as free text (§3.6, §11);
  - modules may read core-module models directly (§1.2; the guard rail now matches it).
- **Also done (2026-11-13):** owner decisions O11–O16: voiding instead of deleting, re-admission, reopening a closed year, and the CI fix.
- **Done (2026-11-14): Tasks 12–13.** Task 12 is the school web: a shared UI kit, the shell, per-school web addresses, and sign-in with a one-time code. Task 13 is the setup and staff screens: years (make current, reopen), classes, sections (void), subjects, and staff (archive and restore). Also done: a `/simplify` cleanup pass, a Fable review and its fixes, and owner decisions O17–O19 (restore; closed years editable by admins only; a warning before archiving yourself). 795 tests pass.
- **Next: Task 14** (student, guardian, section-change and promotion screens), then 15–21: the owner area, Excel import, the mobile API, the Flutter app and the two-school demo.

**Delivers**
- Multi-school platform with strict isolation between schools.
- Passwordless login: email code, SMS code fallback. One login across schools.
- Fixed roles: school admin, principal, accountant, facilitator, librarian; parent and student derived from records.
- Platform owner panel: create schools, switch on/off, usage counts. Time-limited, logged support access.
- School setup: academic years, classes, sections, class facilitators, subjects, staff.
- Students, guardians, per-year enrolments, section changes, year-end promotion.
- Validated Excel import of existing students and guardians.
- Flutter app: sign-in, school switcher, simple parent, facilitator and student home screens.

**Exit criteria**
- Pilot school's real student list imported without hand-fixing in the database.
- Every pilot staff member and most guardians can sign in.
- No test or manual check shows any data crossing between two schools.

---

## Stage 1A — Go-live

Short stage, can overlap the end of Stage 1.

**Delivers**
- Production hosting on a single cloud server (Docker Compose), HTTPS, continuous database backup with point-in-time recovery, versioned file storage, and a scheduled automated restore drill (ARCHITECTURE §11).
- Real email delivery for login codes.
- SMS provider chosen and integrated behind the existing `SmsSender` interface, verified on Bhutan Telecom and TashiCell numbers.
- Error monitoring and basic uptime alerts.
- Android build distributed to the pilot (Play Store internal testing or direct APK); iOS via TestFlight if pilot parents use iPhones.
- Onboarding pack for the pilot: Excel template, a one-page guide for parents to sign in.

**Decisions needed from the owner**
- Hosting provider, and whether data must be hosted in Bhutan.
- SMS provider budget.

**Exit criteria**
- The pilot uses the live system daily for setup and sign-ins for two weeks with no data loss and no unexplained sign-in failures.

---

## Stage 2 — Attendance, Fees and Ledger

The pain the product was started for, plus the base of the books, so nothing has to be back-filled later. Needs its own design document before planning.

**Delivers — Student attendance (PRD §7.3)**
- Morning roll call by the class facilitator in the app: everyone present by default, tap exceptions (absent, on leave).
- Period attendance by subject facilitators, switchable per school. Mid-day departures with the period recorded. Until timetables exist (Stage 4), the facilitator picks the class and period by hand.
- Offline marking with later sync. Later-recorded mark wins, changes logged.
- Push notifications set up in the app; parents notified when their child is marked absent.
- Automatic reports: student days present, class percentages, absentee lists, leave summaries, by day, month and term. Facilitator, principal and parent views.

**Delivers — Staff records, attendance and leave (PRD §7.11)**
- Full staff profile on top of Stage 1's staff list: employment type, contract and probation dates, qualifications, bank account, documents.
- Daily staff attendance; who is present and on leave today on the school overview.
- School-set leave types, entitlements and carry-forward; leave requests in the app, approval by the principal, automatic balances.

**Delivers — Fees (PRD §7.2)**
- Configurable fee heads per school; fee plans per student (annual, half-yearly, monthly); generated dues.
- Paid / due / overdue at a glance by student, class and school.
- Parent payment proof in the app: child, amount, mBoB/MPay journal number, screenshot.
- Accounts verification queue, duplicate journal number check, direct recording of cash payments, receipts.
- Automatic overdue reminders by SMS and push on a schedule per school.
- Reports: collections, outstanding by class, student statements.
- Every due, concession, confirmed payment, refund and write-off posts to the ledger automatically.

**Delivers — Ledger core (PRD §7.10)**
- Chart of accounts per school, from a standard school template; financial year per school.
- Double-entry journals that always balance; manual journals for the accountant; corrections by reversing entry only; full audit trail.
- Bank and cash accounts; opening balances brought in from the school's current books.
- Trial balance and general ledger reports.

**Must be answered before the Stage 2 design** (PRD §8a, plus the first two items of §8b from the school's accountant)
- Plan pricing: separate prices per plan or the annual amount split.
- Per-student fee heads (e.g. hostel only for boarders).
- Scholarships, concessions, sibling discounts.
- Partial payments, mid-year joiners and leavers, arrears into next year, refunds.
- Receipt numbering rules.
- Enrichment fees are monthly (decided). Open: whether joining or leaving mid-month is charged in full, in part, or not at all.
- Who pays for SMS, and whether there's a per-school cap.
- Chart of accounts and financial year, from the school's accountant.
- Leave types, entitlements and carry-forward rules.

**Exit criteria**
- Pilot runs a full month of attendance and fees with no parallel log book totals or Excel sheet.
- Month-end attendance report and fee outstanding report each take under a minute.
- Accounts verifies a claimed payment in under 30 seconds on average.
- Morning roll call for a class of 30 takes under a minute.
- The leave register is dropped; staff leave balances are right in the system.
- The trial balance from the system agrees with the accountant's figures for that month.

---

## Stage 3 — Accounting and Payroll

Turns the ledger into the school's complete books and moves payroll in. Needs a design document before planning, reviewed by the school's accountant. Payroll must be right to the ngultrum before anyone relies on it.

**Delivers — Expenses and payables (PRD §7.10)**
- Suppliers, bills with a photo, payments out by transfer, cheque or cash; principal approval above a set amount.
- Petty cash float and running balance; amounts owed to each supplier.

**Delivers — Bank reconciliation (PRD §7.10)**
- Import statements from the school's banks; automatic matching to receipts, payments and payroll; the accountant confirms or fixes.
- Verified mBoB/MPay fee payments arrive already matched; unmatched items stay listed until resolved.

**Delivers — Financial reports and month-end close (PRD §7.10)**
- Income and expenditure, balance sheet, cash flow, budget against actual, fee income tied back to the ledger.
- Month close and logged reopening; Excel and PDF export for the board and auditor.

**Delivers — Payroll (PRD §7.11)**
- Salary structures, allowances and deductions; every rate, slab and ceiling set in settings with an effective date.
- Monthly run: calculate, review, approve, lock; unpaid leave from Stage 2; prorating for joiners and leavers.
- Payslips in the app, bank transfer list, deduction reports for the accountant to file; the approved payroll posts to the ledger.

**Must be answered before the Stage 3 design** (PRD §8b)
- Banks and sample statements; what the auditor and board expect; approval rules and limits.
- Current deduction rates and slabs, how often they change, and one real month of payroll to test against.

**Exit criteria**
- The accountant closes a month within three working days of month-end with no spreadsheet.
- Payroll matches the school's existing payroll to the ngultrum for two to three months in parallel, then replaces it.

---

## Stage 4 — Timetable, Assignments, Class diary, Results

The largest teaching stage. Could ship in releases in this order, because each one feeds the next: timetable (feeds period attendance), assignments and diary (feed results), results.

**4a — Timetable (PRD §7.4)**
- Inputs: periods per day, days per week, subject period counts per class, facilitator-subject-section assignments.
- Clash-free generator with practical constraints (facilitator availability, same-subject-per-day limit) and an explanation when no timetable is possible.
- Manual editing with clash warnings; daily substitutes.
- Published timetables in the app; period attendance now prompts the right facilitator for the right class.
- Facilitators now see every section they teach, not only their class-facilitator section.
- Approved staff leave (Stage 2) shows as gaps that need a substitute.

**4b — Assignments (PRD §7.5)**
- Facilitators create assignments for a class or section with attachment and due date.
- Notifications to students with logins and to parents.
- Photo or file submissions, compressed on the phone; late submissions flagged.
- Submission tracking, marks with optional comment, visible to student and parent.
- A "tick when done" hand-in option, where the parent ticks the work off instead of uploading (PRD §7.5, [Call]).

**Class diary (PRD §7.9)**, ships with Assignments in 4b
- Daily diary per section: homework, classwork and notes from each subject facilitator; private notes to one family.
- Parents read and sign in the app with an optional reply; missed days can be signed late.
- Sign-off list and push reminders for the class facilitator; signing rates by class for the principal.

**4c — Results, rubrics and performance (PRD §7.6)**
- Per-school assessment structure: terms, exams, continuous assessments, weightings.
- Per-school rubrics with criteria and levels.
- Mark and rubric entry on web and app; optional inclusion of assignment marks.
- Automatic totals, percentages and grades; principal approval locks the term.
- Report cards from a few layouts with school logo and chosen sections: printable and sent to parents in the app.
- Performance views across terms for students, classes and subjects.

**Needs a design document before planning.** Likely owner questions: the pilot's actual report card and rubrics (bring real examples), grading scales, how exams are weighted.

**Exit criteria**
- Most parents sign the class diary on a typical day, and the paper diary is dropped.
- Pilot publishes a term's report cards entirely from the system.
- Pilot uses the generated timetable, with manual edits, for a full term.

---

## Stage 5 — Library, Admissions, Enrichment programs, Appraisal and recruitment

**Library (PRD §7.7)**
- Catalogue with copies tracked individually; barcode label printing.
- Lending and returns by phone camera scan, USB scanner or typed accession number.
- Student and facilitator borrowers; loan period per school; optional fines.
- Overdue list and reminders; borrowed books visible to students and parents.

**Admissions (PRD §7.1)**
- Online application by link or in the parent app, with document photos; required fields and documents per school.
- Status workflow (submitted, documents missing, approved, rejected, waitlisted) with parent notifications.
- Office entry of paper applications.
- Approval assigns class and section and creates the student and enrolment; admission fee becomes the first due item.

**Enrichment programs (PRD §7.8)**
- Programs with instructor, schedule, eligible classes, places and a monthly fee.
- Office enrolment and parent sign-up requests from the app, with a waiting list for full programs.
- Enrolment adds the program's monthly fee to the student's dues each month under the Enrichment program fee head (Stage 2 fee heads must support "applies to selected students only").
- Session registers taken by the instructor in the app.

**Appraisal and recruitment (PRD §7.11)**
- Yearly appraisal cycle with school-set criteria, self-review, principal or line-manager review; staff see their own.
- Job openings, applicants, interview notes; a hired applicant becomes a staff record.

**Exit criteria**
- Pilot library stops using the register book.
- Pilot runs its next intake through online admissions.
- Pilot runs a term of enrichment programs, including their fees, from the system.
- Pilot runs one appraisal cycle in the system.

---

## Stage 6 — Wider rollout (ongoing)

- Onboard the next private schools, then government schools; check that configurable fee heads cover government charges.
- Performance and cost check at 1,500 students per school and many schools.
- Dzongkha interface (all text already in translation files).
- Billing schools through the platform, if wanted.
- Later list from PRD §9: fixed assets and depreciation, online filing of returns, inventory, custom roles, advanced timetable constraints, mBoB/MPay integration if their APIs allow automatic matching.

---

## Cross-cutting threads

These run through every stage rather than living in one.

- **Isolation between schools:** every new table uses the school scope, and every stage adds isolation tests for its models.
- **Notifications:** push set up in Stage 2 and reused after; SMS only where the PRD calls for it (codes, fee reminders).
- **Money integrity:** from Stage 2 on, anything that moves money posts a balanced ledger entry, and tests check that the trial balance always balances. Posted entries are never edited.
- **Facilitator, not teacher:** all interface text and documents say "facilitator".
- **Translation:** every new string goes into translation files.
- **Pilot feedback:** after each stage ships, collect pilot feedback before designing the next stage, and update the PRD if the feedback changes it.

