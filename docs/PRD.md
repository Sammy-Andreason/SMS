# School Management System — Product Requirements Document

**Status:** Draft v2, 2026-11-12; stages revised 2026-11-15 by owner decision O26 (§8). v2 adds Accounting (§7.10), HR (§7.11) and the Class diary (§7.9), and reorders the stages (§8). v1 (2026-11-08) was approved; the v2 additions are not yet approved. Stage order and dates revised 2026-12-06 to match the proposal to the pilot school (§8, `docs/PROPOSAL.md`); a payment gateway ruled out of scope the same day (§3). Additions agreed with the pilot school put in on 2026-12-22, all inside the signed price (list in §8d).
**Owner:** Sam
**Market:** Private and government schools in Bhutan, 200–1,500 students
**Pilot:** Nazhoen Pelri School, a private school, ~150 students, ELC to Grade 7. What it has been promised is in §8c and `docs/PROPOSAL.md`.

Items marked **[Call]** are decisions made during drafting that the owner has not explicitly confirmed. Check these first.

---

## 1. Why this exists

Schools in Bhutan run on paper registers, log books and Excel. Daily work (taking attendance, collecting fees, lending books, entering marks) mostly gets done. What breaks is everything after: compiling monthly attendance totals, working out who owes fees, matching mobile-banking screenshots on WhatsApp to students, chasing overdue books, and assembling report cards by hand every term. Behind the fees, the school's books, staff leave and the monthly payroll are kept in separate spreadsheets or a separate accounting package, and re-typed from one to the other.

This product replaces that paperwork with one shared online system. Each school gets its own private space. Staff use a web app; facilitators, parents and students use a mobile app.

**The core principle:** the daily step must be as fast as or faster than paper, and everything compiled afterwards (totals, reports, reminders, report cards) must come out automatically.

## 2. Goals

1. A school can stop using paper and Excel for attendance and fee tracking within the first term of use.
2. Month-end attendance reports and term report cards require no manual compilation.
3. The accounts office can see at any moment who has paid, who is due, and who is overdue, and verifies payments instead of searching for them.
4. Parents see their child's attendance, fees, assignments, results and library loans in one app.
5. One platform serves many schools, each configured to its own fee structure, rubrics, timetable and report card.
6. The system is the school's books. Fees, expenses and payroll post to a double-entry ledger automatically, and month-end financial reports come out without a spreadsheet.
7. Staff records, staff attendance, leave and payroll live in one place, and every staff member sees their own leave balance and payslips in the app.

## 3. Non-goals (for now)

- Billing schools for the product. The owner handles this outside the system. The platform only lets the owner switch a school on or off.
- AI integration (for example an assistant over the school's records, or drafted report card comments). Out of scope (owner decision, 2026-12-06); listed in the proposal as possible to build as separate work.
- A payment gateway: paying fees inside the app, or any direct integration with mBoB or MPay payment APIs. Out of scope, and not on the later list either (owner decision, 2026-12-06). It could be built only as separately priced work if a school asks. Parents pay through mBoB or MPay as they do today and send payment proof in the app; accounts staff verify it against the bank statement.
- Ministry of Education or BCSEA reporting formats. Reports are for facilitators, principals and parents.
- Transport, hostel management, exams scheduling. Not requested.
- Filing tax and provident fund returns directly with the authorities. The system produces the figures and reports; the school's accountant files them **[Call]**.
- Inventory and stores management (uniforms, stationery stock). Not requested.
- Custom, school-defined user roles.

## 4. Anti-goals (failure even if it technically works)

- Taking attendance on the app is slower than writing in the log book.
- Facilitators or accounts staff keep a parallel Excel sheet "just in case" because they don't trust the system.
- One school can see another school's data, ever.
- Parents of young children get confused or locked out because the login assumes everyone has email.
- Every school gets the same rigid fee structure, rubric, or report card and has to work around it.
- The books don't balance, or money moves (a fee, a refund, a salary) without a matching ledger entry.
- A salary is calculated wrongly because a deduction rate or tax slab was fixed in code instead of set by the school.
- A posted entry is edited or deleted silently. Corrections are always new, reversing entries, and every change is logged.

## 5. Users and roles

Fixed roles for now **[Call]**:

| Role | Uses | What they do |
|------|------|--------------|
| Platform owner | Web | Creates schools, switches them on/off, sees all schools |
| School admin | Web | Sets up the school: academic year, classes, sections, subjects, staff, settings |
| Principal | Web + app | Sees all reports, approves term results |
| Accountant | Web | Configures fees, verifies payments, manages reminders; keeps the ledger, records expenses and bills, reconciles the bank, closes the month, runs payroll |
| Facilitator | App (+ web) | Attendance, assignments, marks, sees own timetable |
| Librarian | Web (+ app for scanning) | Catalogue, lending, returns, overdue tracking |
| HR officer **[Call]** | Web | Staff records, contracts and documents, leave approval setup, appraisal cycles, recruitment. In a small school the school admin holds this role |
| Staff (every employee) | App (+ web) | Marks own attendance where the school uses it, requests leave, sees own leave balance, payslips and appraisal |
| Parent | App | Sees and acts for their children: fees, attendance, assignments, results, library, admissions |
| Student | App | Older students only: assignments, timetable, results, library loans |

Rules:
- One person can hold several roles (e.g. a facilitator who is also a parent) and can belong to several schools; they have one login and switch between schools **[Call]**.
- One parent login covers all of a family's children, including children at different schools on the platform **[Call]**.
- Younger students have no login of their own. Their parent acts on their behalf.
- Both the parent and the student (if the student has a login) are notified about anything concerning that student.
- "Facilitator" is the word used for teaching staff everywhere in the product and its documents, including "class facilitator" (the section's homeroom facilitator) and "subject facilitator".

## 6. Platform foundation (cross-cutting)

### 6.1 Multi-school
- One shared system, one database, every record belongs to a school. Strict isolation between schools.
- Each school has its own name, logo, academic year(s), classes, sections, subjects, staff, students and settings.
- **Identity across schools [Call]:** a *login* (the person, keyed by email or phone) is global. Everything else — student records, parent-child links, staff records — belongs to one school. School A can never query or learn anything about School B, including whether a CID or phone exists there. A parent with children at two schools has one login because each school independently linked that same email/phone to their child; neither school sees the other. Cross-school transfer detection is not offered.
- **Platform owner access [Call]:** the owner sees each school's status and usage counts (students, staff, active users, SMS sent), not student, fee or result records. For support, a school admin can grant the owner temporary access to their school; every such access is logged.

### 6.1a Academic years and enrolment [Call]
- A student's class and section are stored per academic year (an enrolment record), not on the student directly. Attendance, fees and results all point to the enrolment.
- At year-end the school promotes students to the next class in bulk (with exceptions for repeaters and leavers). History from earlier years is kept.
- A student can change section mid-year; the change is dated.

### 6.1b The student record [Call]
- The record follows the school's admission form. For the pilot that is the 2027 form in `docs/admission/`.
- **Student:**
  - name, date of birth and gender;
  - nationality, CID (or passport for expatriates) and EMIS code;
  - religion and home language;
  - previous school and grade;
  - present and permanent address (village, gewog, dzongkhag);
  - one or more emergency contacts;
  - the office's application date, application number and remarks.
- **Parents:** up to three, as Father, Mother and Guardian. Each has a name, CID or passport, occupation, work address, phone and email; the Guardian also has their relationship. Siblings share the same parent records.
- **Questionnaire:** the parent questionnaire is kept on the student in three parts:
  - **Health and support:** learning support, health, medication, sensitivities and well-being, plus the admission form's allergies. Only the school admin, the principal and the student's class facilitator see it; it is encrypted and every view is logged. Every staff member who can see the student sees an allergy warning (that there is one, not what it says).
  - **Partnership:** communication, expectations and feedback. The admin and the principal see it.
  - **Child profile:** goals, routines, comfort, food and the preschool routines. Anyone who can see the student sees it.
- **Adding a student** is done in steps that follow the paper form: student, previous education, parents, address, emergency contacts, class and office use, questionnaire, then review and save. Each step is checked before moving on, and nothing is saved until the final step. The questionnaire can be skipped and filled in later. The class can be in the current year or in the coming year, so admissions can start before the year begins.
- **Later:**
  - Interests, the document checklist and uploads come with Admissions (Stage 5).
  - The enrolment period (full year or one term) comes with Fees (Stage 1, the fees and accounting plan).
  - Each school choosing its own fields comes with Admissions (Stage 5).

### 6.2 Login
- Sign-in with email + one-time code (OTP) by default.
- SMS OTP to a phone number as the fallback for anyone without email.
- No passwords.
- **Who can sign in [Call]:** a parent can sign in only if the school has their email or phone on a child's record (from import, admission, or entered by staff). Signing in with a known email/phone shows that person's linked children. If a parent's contact is missing or wrong, the school office corrects it; there is no self-claim flow at launch.
- A child can have several guardians, each with their own login. Two guardians may not share one login, but one phone number may be listed as a contact on several children.
- **Student logins [Call]:** the school decides per student whether they get their own login. The student signs in with their own email or phone. Students without either have no login and are reached through their parents.
- SMS goes through a provider that delivers reliably to Bhutan Telecom and TashiCell numbers. The same provider sends fee reminders.

### 6.3 Notifications
- Push notifications through the mobile app for routine events (assignments, marks, attendance, library due dates, admission status).
- SMS for things that matter more and must reach parents without the app: fee reminders and OTP **[Call]**. SMS costs money per message, so it is used sparingly.
- Email where the user has one.
- **Announcements** (owner, 2026-12-22): the office or principal sends an announcement to the whole school, and a facilitator to their own class. It reaches parents and students in the app, and by push. Separate from the public website's news.
- **Calling a facilitator** (owner, 2026-12-22): a parent can phone their child's facilitator from the app within hours the school sets (for example before 8:00 and in the evening). Outside those hours the call button is off and says when calls are open. The school switches this on or off **[Call]**.

### 6.4 Language
- English only at launch. All interface text lives in translation files from day one so Dzongkha can be added without a rebuild. Dzongkha is not promised to the pilot school: the owner took it out of the proposal on 2026-12-07 (it had been promised with Stage 6 from 2026-12-06). It is back on the later list.

### 6.5 Data import
- A school's existing students and parents are imported from Excel in one step. The import validates first: it flags duplicates, missing required fields and bad formats, and nothing is saved until the admin confirms.
- The child's CID number is used to catch duplicates within the same school where available **[Call]**. It is never checked against other schools.

### 6.6 Platforms
- Backend and staff web app: Laravel.
- Mobile app for facilitators, parents and students: Flutter (Android and iOS). One app; what each user sees depends on their role.
- Hosting: a single cloud server to start, daily backups; must remain possible to move to a Bhutan-based host later **[Call]**. The pilot's running cost was estimated on a DigitalOcean 4 GB server with backups and file storage; the provider is not formally chosen. The pilot's web address is bought and renewed by YDF in its own name, and connected to the system by the owner (2026-12-06).

## 7. Modules

### 7.1 Admissions
**Today:** parents fill a paper form and submit documents at the office.

- Parents apply online through a link the school shares or through the parent app: child's details, class applied for, document photos (birth certificate, previous report card, transfer certificate, etc.).
- **Live places** (owner, 2026-12-22): the public admissions page shows, for each class, the total places and how many are filled, read from the live records. The school sets the total. A place counts as filled when an application is approved, not when it is submitted **[Call]**.
- Each school decides which fields and documents are required.
- The office sees applications with a status: submitted, documents missing, approved, rejected, waitlisted. Parents see the status and are notified when it changes.
- Staff can enter a paper application on a parent's behalf.
- On approval the office assigns a class and section and the applicant becomes a student. That record flows into all other modules without retyping.
- Any admission fee appears as the first item due in Fees.

### 7.2 Fees
**Today:** each student pays annually, half-yearly or monthly. Parents pay by mBoB or MPay into the school's bank account, then send a screenshot on WhatsApp. Accounts matches it to the student by eye and tracks everything in Excel. Accounts chases late payers by hand.

- **Fee heads** are configurable per school (tuition, admission, development, hostel, mess, enrichment program, etc.), so government schools with different charges fit too.
- A fee head can apply to all students or only to some (e.g. hostel for boarders, enrichment program for enrolled students only).
- **Fee plans** are chosen per student: annual, half-yearly or monthly. The system generates what is due and when for each student.
- **Status at a glance:** paid, due, overdue, by student, class and school.
- **Payment proof:** the parent, in the app, picks the child, enters the amount and attaches the screenshot. The journal number is optional (owner, 2026-12-22). The app does not ask which bank app was used (owner, 2026-12-22). This creates a "claimed payment". Payment proof comes with the app in Stage 2; until then accounts records each payment on the web with its journal number (O26).
- **Verification queue:** accounts sees all claimed payments, checks each against the bank statement, and confirms or rejects it in one step. Confirmed payments update the student's balance and issue a receipt. If the parent left the journal number out, accounts types it in from the screenshot before confirming. Duplicate journal numbers are flagged, when the parent sends one or when accounts types it in.
- Accounts can also record a payment directly (cash or a transfer reported another way).
- **Reminders** go out automatically to parents with overdue fees on a schedule each school sets, by SMS and push (push from Stage 2, with the app).
- **What a parent sees** (owner, 2026-12-22): one amount to pay now and what it is for, what is coming next, and past payments on a separate screen, in plain words.
- Reports: collections by period, outstanding by class, individual student statements.
- **Posts to the books (§7.10):** generated dues, concessions, confirmed payments, refunds and write-offs each post a ledger entry automatically. Accounts never re-types a fee into the books.

### 7.3 Attendance
**Today:** the class facilitator takes roll call at morning assembly. Each class has a log book where every period's facilitator writes the head count and notes absences, leave, and students who leave mid-day. The pain is compiling monthly totals and reports afterwards.

- **Morning roll call** by the class facilitator in the app. Everyone defaults to present; the facilitator taps exceptions: absent, on leave.
- **Period attendance** by the subject facilitator: confirm the head count and flag exceptions, including a student who left mid-day (recorded with the period they left). Period attendance can be switched off per school **[Call]**.
- Once Timetable exists, the right facilitator is prompted for the right class each period.
- Works offline: attendance marks are saved on the phone and sync when connected. Offline support at launch covers attendance only; everything else needs a connection **[Call]**. If two offline records conflict for the same student and period, the later-recorded one wins and the change is logged **[Call]**.
- **What counts as present for the day [Call]:** the morning roll call. A student who leaves mid-day counts as present, with the departure shown in reports. Period attendance feeds period-level reports only.
- Parents are notified when their child is marked absent **[Call]**.
- **Reports come out automatically:** each student's days present, class percentages, absentee lists, leave summaries, by day, month and term. Facilitators see their classes, the principal sees the school, parents see their own child.

### 7.4 Timetable
- The school enters periods per day, days per week, classes and sections, subjects with weekly period counts per class, and which facilitator teaches what.
- The system **generates a clash-free timetable**: no facilitator in two places, no class with two subjects in one period.
- **Or the school uploads a finished timetable** from an Excel template (owner, 2026-12-22). It is checked for clashes, unknown names and missing periods before anything is saved. Both ways lead to the same timetable, and each class's and facilitator's own schedule comes from it. Upload is built first.
- Practical constraints at first: facilitator availability, a limit on periods of the same subject per day **[Call]**.
- If no valid timetable exists, the generator explains what is blocking it.
- The school can **edit manually**. Edits that create a clash produce a warning.
- Every period shows its subject and the facilitator who teaches it, in the class view and in each facilitator's own schedule.
- **Substitutes:** a facilitator on leave can be covered for the day without regenerating. (Owner requirement, 2026-12-06.)
  - Approved staff leave (§7.11) marks that facilitator's periods on those days as needing cover. A facilitator marked absent in the day's staff attendance with no leave request does the same.
  - The office or principal picks a substitute for each period, with a warning if that person is already teaching then. The substitute is notified.
  - The substitute's name replaces the absent facilitator's in that day's timetable, and facilitators, students and parents see it.
  - Period attendance (§7.3) for that period is asked of the substitute, and the record shows the substitute took it.
  - The cover applies to that day only. The normal timetable returns when the facilitator is back.
- Published timetables are visible to facilitators (their own schedule) and students/parents (their class).

### 7.5 Assignments
- A facilitator creates an assignment for a class or section: title, instructions, optional attachment, due date.
- On publish, both the student (if they have a login) and the parent are notified.
- The student, or the parent for a younger child, submits a photo or file. Photos are compressed on the phone before upload **[Call]**.
- Late submissions are allowed and flagged as late **[Call]**.
- The facilitator chooses how each assignment is handed in: photo or file, **tick when done** (the parent or student ticks it off, with an optional note, and no upload), or checked in class **[Call]**.
- The facilitator sees who has and hasn't submitted. Work can also be checked in person at school.
- The facilitator records a mark (score out of a total they choose) and an optional comment. Student and parent see it.
- The school can choose to count assignment marks toward term results.

### 7.6 Results, rubrics and performance
**Today:** facilitators enter marks in Excel and print report cards each term. Each school designs its own rubrics.

- **Assessment structure per school:** terms, exams and tests, and how much each counts toward the final mark.
- **The pilot school's year** (owner, 2026-12-22): two exams and two unit tests.
  - Term 1: Unit test 1, then the mid-term exam. Term 2: Unit test 2, then the annual exam.
  - Class VI sits a **trial exam** in place of the annual exam, before its board exam. The board exam is outside this system.
- **Class tests** (owner, 2026-12-22): a facilitator can add any number of their own tests for a class and subject. They do not count toward the report card **[Call]**.
- Families see unit test and class test marks once the facilitator saves them. Exam marks wait for approval and the report card **[Call]**.
- **Rubrics per school:** a set of criteria (e.g. understanding, presentation), each with levels (e.g. beginning to excellent). Facilitators grade students against rubric levels alongside or instead of numeric marks.
- Facilitators enter marks and rubric grades per subject, per class, in the web app or mobile app.
- Marks can also be imported from Excel, checked before anything is saved (owner, 2026-12-22).
- **Subject remarks** use the EMIS wording (owner, 2026-12-22). The school supplies the list; facilitators pick from it **[Call]**.
- When a term closes, the system calculates totals, percentages and grades.
- **Approval in two steps** (owner, 2026-12-22): the Academic Committee (heads of department or lead facilitators, chosen by the school) checks the marks, then the principal approves. After approval, marks are locked **[Call]**. A school can switch the committee step off **[Call]**.
- **Report cards** are generated automatically: printable, and sent to parents in the app. Each school gets its logo and header and chooses which sections appear, from a few layouts **[Call]**.
- Parents can view and download each report card as a PDF (owner, 2026-12-22).
- **E-signatures** (owner, 2026-12-22): an authorised signer uploads their own signature image. The school chooses for each kind of report card whether signatures appear (for example on for the annual report, off for progress checks). A signature is added only after that person's approval **[Call]**.
- **Performance:** progress over time. A student's results across terms, class performance by subject, and students falling behind. Facilitators, the principal and parents each see their own level **[Call]**.

### 7.7 Library
**Today:** the librarian uses a register book. Overdue books are hard to track.

- **Catalogue** of books, with each physical copy tracked separately.
- Books are typed in or imported from Excel, and a copy without a barcode is given one (owner, 2026-12-22).
- **Barcodes from the start.** The system prints barcode labels for each copy. The librarian scans with the phone camera or a USB barcode scanner at a desk computer. Typing the accession number also works.
- **Lending:** pick the borrower and scan the copy. The due date is set from the school's loan period. **Return** is one scan.
- Facilitators can borrow too **[Call]**.
- **Overdue tracking:** an overdue list on demand, and reminders to students and parents through the app.
- Fines are optional per school **[Call]**.
- Students and parents see what the child currently has borrowed.

### 7.8 Enrichment programs
**Added 2026-11-08 at the owner's request.** Optional programs students join, run separately from regular classes. Their fees are a fee head.

- Each school defines its programs: name, instructor (staff or visiting), schedule, classes eligible, number of places, and a monthly fee (owner decision, 2026-11-08).
- Students are enrolled by the office, or parents request a place in the app and the office approves. Full programs keep a waiting list **[Call]**.
- Enrolling a student adds the program's monthly fee to their dues every month they are enrolled, under the **Enrichment program** fee head. Students not enrolled are never charged. Leaving a program mid-month follows the school's fee rules (open question, see §8a).
- The instructor takes a register for each session in the app, the same way as roll call.
- Parents and students see the programs a child is in, the schedule and attendance.

### 7.9 Class diary

The proposal to the pilot calls this "Class diary (log book)" at the owner's request (2026-12-06). Note that §7.3 uses "log book" for the per-period attendance book; they are two different paper books.
**Added 2026-11-12 at the owner's request.** **Today:** each student carries a paper diary. Facilitators write the day's homework and notes in it, and parents sign it each evening.

- Each day, subject facilitators add lines to their section's diary: topic taught, classwork, homework or a note. The class facilitator sees the whole day. Topic taught was added (owner, 2026-12-22).
- The facilitator can add a private note for one family (e.g. a forgotten book). Only that family sees it.
- The day's diary reaches parents in the app at a time the school sets (e.g. 15:30) **[Call]**. Lines added later go out as an update.
- **Homework goes out with the diary** (owner, 2026-12-22). Families see it, and are told about it, at that same time, in one message per child for the whole day. Homework written later goes out as one update.
- Parents read it and **sign** with one tap, with an optional reply to the facilitator. A signature can be undone the same day. Missed days can be signed late.
- The facilitator sees who has and hasn't signed and can remind the rest by push. The principal sees signing rates by class and day, and can read every class's diary and assignments as they are entered (owner, 2026-12-22).
- **Homework is written once** (owner, 2026-12-22). The facilitator has one Class diary screen. Homework is written with the period, and there the facilitator says whether it is handed in, how, by when, and out of how many marks. The diary line and the Assignment (§7.5) are then the same homework. Homework with nothing to hand in is only a diary line. An assignment can also be set to "tick when done", where the parent ticks it off instead of uploading **[Call]**.

### 7.10 Accounting
**Added 2026-11-12 at the owner's request.** The system is the school's books, not a feed into another package (owner decision). It must be trusted by the school's accountant and auditor.

**Ledger**
- A **chart of accounts** per school, started from a standard school template the school can change.
- **Double-entry journals.** Every entry balances. Fees (§7.2), expenses, payroll (§7.11) and bank transactions post automatically; accountants can also post manual journals.
- Posted entries are never edited or deleted. Corrections are reversing entries. Every entry records who posted it and when.
- **Financial year** set per school (e.g. January–December or July–June) **[Call]**. Each month can be **closed**: once closed, nothing posts into it without reopening, which is logged.
- Several bank accounts and cash accounts per school (e.g. BNB, BoB, petty cash).

**Expenses and payables**
- Suppliers, bills, and payments out by bank transfer, cheque or cash, with a photo of the bill attached.
- Expense approval by the principal above an amount the school sets **[Call]**.
- Petty cash with a float, top-ups and a running balance.
- What the school owes each supplier, and what is due when.

**Bank reconciliation**
- Import the bank statement (CSV or Excel from the school's banks). The system matches lines to receipts, payments and payroll, and the accountant confirms or fixes each match.
- Verified mBoB/MPay fee payments (§7.2) appear as already-matched.
- Unmatched lines and missing entries are listed until resolved.

**Financial reports**
- Trial balance, general ledger, income and expenditure (or profit and loss), balance sheet, cash flow.
- Budget per account per year, and budget against actual.
- Fee income by head and class, and outstanding fees, tied back to the ledger.
- All reports by period and exportable to Excel and PDF for the board and auditor.

### 7.11 HR
**Added 2026-11-12 at the owner's request.** Replaces separate staff files, leave registers and payroll spreadsheets. Builds on the staff records from Stage 1.

**Staff records**
- Full profile: CID, contact, joining date, position, employment type (permanent, contract, part-time, visiting), qualifications, bank account, and uploaded documents (contract, certificates).
- Contract and probation end dates, with reminders before they lapse.
- History of position and salary changes.

**Staff attendance and leave**
- Daily staff attendance, marked in the app or by the office **[Call]**. Shows on the school overview (who is present and on leave today).
- **Scanner station** (owner, 2026-12-22): each staff member has their own QR code or barcode, on a printed card or in the app. A computer with a scanner, in the principal's office, records check-in and check-out.
  - A school that uses the station has the app's own "Check in" button switched off, so nobody checks in from elsewhere **[Call]**.
  - The code shown in the app changes every short while, so a screenshot does not work **[Call]**.
- **Times in and out** (owner, 2026-12-22): the day keeps both times. The school sets its start and end times, and reports show late arrivals and early departures. **Short leave** (leaving for part of the day and coming back) is recorded with its times and a reason.
- Leave types and yearly entitlements set by the school (e.g. casual, medical, maternity, paternity, earned), with carry-forward rules.
- Staff request leave in the app; the principal (or a delegate) approves. Balances update automatically.
- Approved leave feeds the timetable's substitute planning (§7.4) and payroll (unpaid leave).

**Payroll**
- Salary structure per staff member: basic pay plus allowances.
- Deductions such as provident fund, group insurance, health contribution and income tax (TDS). **Every rate, slab and ceiling is set by the school in settings, with a date it takes effect, never fixed in code.** The current rates come from the school's accountant.
- Monthly payroll run: calculate, review, approve, then lock. Unpaid leave and mid-month joiners and leavers are prorated by the school's rule **[Call]**.
- Payslips in the app for each staff member. A bank transfer list for the school's bank. Statutory reports of deductions for the accountant to file.
- The approved payroll posts to the ledger automatically.
- Payslips can be downloaded as a PDF (owner, 2026-12-22).
- **Salary advances** (owner, 2026-12-22): an advance is approved and paid, then recovered from later salaries in agreed instalments. The balance shows to the staff member and in the books.
- Goes live only after it has matched the school's existing payroll for two to three months in parallel.

**Appraisal and recruitment**
- An appraisal cycle **twice a year** (was yearly; owner, 2026-12-22; the number per year is a school setting): criteria set by the school, self-review, review by the principal or a line manager, final rating and comments. Staff see their own.
- The reviewer sees figures from the system, such as diary entries made on time and assignments set (owner, 2026-12-22). They inform the review and are not turned into a score automatically **[Call]**.
- Job openings, applicants with CVs, interview notes and status. A hired applicant becomes a staff record without retyping.

**School assets held by staff** (owner, 2026-12-22)
- A list of items handed to staff (laptops, furniture), each with its handover date and condition. The staff member signs for it in the app, and signs again on return.
- Items still held show when a staff member leaves. This is a handover record only, not the fixed asset register with depreciation (§9).

## 8. Release plan

Built and released in stages, each stage getting its own detailed design and plan when its turn comes. The pilot school uses each stage as it ships.

Code is written by Claude; the owner reviews each stage, makes the decisions, tests on real devices, deploys and works with the school. Until 2026-12-06 there was no deadline. The proposal to the pilot school (`docs/PROPOSAL.md`) now promises the dates in the table below; the detail and the risks to them are in `docs/ROADMAP.md`.

| Stage | Contents | Promised to the pilot |
|-------|----------|----------|
| 1 | Foundation, Fees and Accounting. The foundation: multi-school setup, roles and login, school setup (academic year, classes, sections, subjects, staff), students, enrolments and parents, Excel import. Then Fees, the Ledger that fees post to, and Accounting: expenses and payables, bank reconciliation, financial reports, month-end close. All on the staff web | 31 January 2027 |
| 2 | Attendance (students and staff), staff leave and records, and the Mobile app (sign-in, home screens, parent payment proof, push notifications) | 31 January 2027, app released on the app stores |
| 3 | Timetable, Assignments and Class diary | 31 January 2027 |
| 4 | Results, rubrics and performance | 31 March 2027 |
| 5 | Library, Admissions, Enrichment programs, Appraisal and recruitment | 30 April 2027 |
| 6 | Payroll | 31 May 2027 |

Note: Admissions ships in stage 5, so until then new students are added by staff directly or by import.

Why this order (owner decision O26, 2026-11-15): fees and accounting work on the staff web alone, so they come first. The ledger ships with Fees, so the books are complete from the first fee, with nothing to back-fill. Attendance needs the mobile app, so the two ship together in Stage 2, and parent payment proof, push notifications and absence alerts arrive with the app. In O26 payroll followed as Stage 3 and the teaching modules came after it.

Revised 2026-12-06 (owner decision, for the proposal): the timetable, assignments and class diary move ahead of payroll as Stage 3, because facilitators and parents use them from the first day of the school year; results become Stage 4, because the school does not need them until the first exams and the design needs the school's real report card; payroll moves to the end as Stage 6, because nothing else depends on it and it needs the accountant's rates and a parallel run of two to three months. Older documents and code comments use the earlier numbers: Payroll as Stage 3, and Timetable, Assignments, Class diary and Results together as Stage 4. The dates for Stages 4 to 6 were suggested by Claude and not separately confirmed.

## 8a. Open questions for the fees and accounting design

To be answered by the owner before the fees and accounting design (Stage 1's second plan). Claude drafts that design with sensible defaults and marks each of these rules for the owner to confirm before any code (O26). The foundation plan does not depend on them, because fees will hang off the per-year enrolment record.

- **Fee pricing:** does each plan (annual, half-yearly, monthly) have its own price, e.g. an annual discount, or is the annual amount split?
- **Per-student fee heads:** e.g. hostel and mess only for boarders.
- **Concessions:** scholarships, concessions, sibling discounts.
- **Edge cases:** partial payments, mid-year joiners and leavers (prorated or not), arrears carried into the next year, refunds.
- **Receipts:** sequential numbering per school, or any required format.
- **Enrichment fees:** charged monthly (decided). Open: is a student who joins or leaves mid-month charged the full month, part of it, or nothing?
- **SMS cost:** not a question for the pilot any more. On 2026-12-07 the owner decided the pilot uses no SMS, only email: sign-in codes and fee reminders go by email (reminders also in the app). This replaces the 2026-12-06 answer that YDF would hold and pay the SMS provider account. Two things follow and are not yet built or decided: fee reminders need an email channel (today they are built for SMS), and someone without an email address needs a way to sign in. The product-wide SMS text in §4 and §5 is unchanged; for other schools the cost question stays open.

## 8b. Questions for the school's accountant

The fees and accounting design (Stage 1) needs the chart of accounts, the financial year, the banks, the reports and the expense approvals. Leave rules are needed before Stage 2; payroll rates and payroll approvals before Stage 6 (payroll).

- **Chart of accounts:** the school's current one, or approval of a standard school template.
- **Financial year** and how the books are kept today (which package or spreadsheet), so opening balances can be brought in.
- **Banks** used, and a sample statement export from each.
- **Payroll:** current deduction rates, slabs and ceilings (provident fund, group insurance, health contribution, income tax), how often they change, and one real month of payroll to test against.
- **Leave rules:** leave types, yearly entitlements, carry-forward, and how unpaid leave is deducted.
- **Reports:** what the auditor and the board expect each month and at year-end.
- **Approvals:** who approves expenses and payroll, and above what amounts.

## 8c. What the pilot school has been promised

From `docs/PROPOSAL.md` as it stood on 2026-12-07 (owner decisions of 2026-12-05, 2026-12-06 and 2026-12-07), with the support change of 2026-12-21. The proposal is the source. **Signed by the school** (owner, 2026-12-22), so its text is now fixed; what was agreed on top of it is in §8d.

- **School:** Nazhoen Pelri School.
- **Price:** one time, shown as a single figure. The amount is in the signed proposal and is not kept in this repository. It covers development of the website and the mobile app, setup and data import, staff training, and the first year of server, hosting and app store accounts. No GST is added.
- **Payment:** in three parts: on approval of the proposal, when the mobile app is available to install, and at handover when all six stages are delivered. The amounts are in the signed proposal.
- **Yearly running cost from the second year:** a fixed yearly amount (in the signed proposal) for server and hosting, daily backups and the app store accounts.
- **Support:** free for the first year, including visits to the school. There is no yearly maintenance contract (owner, 2026-12-21).
- **On call charges:** from the second year, each request for support (phone, online or a visit) is charged separately, the charge agreed beforehand. No rate is stated.
- **No SMS:** the proposal says sign-in codes and fee reminders go by email and the system sends no SMS (owner, 2026-12-07).
- **Not in the price:** the web address (YDF buys and renews it).
- **Scope:** the feature list in `docs/Features.pdf`. The Dzongkha interface is not included (owner, 2026-12-07). The proposal no longer mentions the two additional features the owner had earlier offered the school.
- **Dates:** the stage dates in §8.
- **New features:** "will be discussed and implemented accordingly". The proposal does not say they are priced separately.
- **Out of scope, but possible to build as separately priced work:** a payment gateway, and AI integration (§3).
- **Data:** the school owns its information, it is backed up every day, and the school can ask for a full copy at any time. Health and medical notes are seen only by the principal, the admin and the class facilitator; for everyone else the school can set what each person may see and do.
- **Wording still open (raised with the owner, 2026-12-06):** the proposal counts a stage as delivered when the school is using it for real work, which could hold the last payment until late 2027; and it describes the yearly running cost as charged at cost with nothing added, though the estimated cost is a little lower.

## 8d. Additions agreed with the pilot school, 2026-12-22

Not in the signed feature list (`docs/Features.pdf`). The owner decided they are **included in the agreed price**. The stage dates promised in §8 are for the signed list; these additions have no promised date of their own.

| Addition | Section | Stage |
|---|---|---|
| Announcements to the school or a class in the app | §6.3 | 3 |
| Upload a finished timetable, as well as generating one | §7.4 | 3 (upload first) |
| Topic taught in the diary; the principal reads all classes' entries | §7.9 | 3 |
| Staff scanner station, check-out, late and early times, short leave | §7.11 | 2, in an app update after the first release |
| Calling a facilitator within set hours | §6.3 | 2, in an app update after the first release |
| Marks import, EMIS remarks, Academic Committee check, e-signatures, report card PDF | §7.6 | 4 |
| Book import from Excel | §7.7 | 5 |
| Live places on the admissions page | §7.1 | 5 |
| Appraisal twice a year, with figures from the system | §7.11 | 5 |
| Salary advances, payslip PDF | §7.11 | 6 |
| School assets held by staff | §7.11 | 6 |

**Needed from the school:** the EMIS remark wording, who sits on the Academic Committee, the calling hours, the staff start and end times, the places per class, and their current timetable in Excel if they have one.

## 9. Later (not scheduled)

- Billing schools through the platform.
- Custom roles.
- Advanced timetable constraints.
- Fixed asset register with depreciation **[Call]**: may be needed earlier if the auditor wants it in the balance sheet.
- Direct online filing of tax and provident fund returns.
- Inventory and stores.

## 10. Success measures

- The pilot school runs a full month of attendance and fees with no parallel Excel sheet.
- Month-end attendance report and fee outstanding report each take under a minute to produce.
- Accounts verifies a claimed payment in under 30 seconds on average.
- A facilitator completes morning roll call for a class of 30 in under a minute.
- Most pilot parents (target 80%) install the app and sign in within the first month.
- The accountant closes a month (bank reconciled, trial balance agreed) within three working days of month-end, with no spreadsheet.
- Payroll matches the school's existing payroll to the ngultrum for two to three months in parallel before it replaces it.
- Staff leave balances are right without a separate register.
- Most parents (target 70%) sign the class diary on a typical school day.

## 11. Constraints

- Weak or intermittent internet in some schools and homes; mobile data costs matter.
- Many parents in rural areas may not use email.
- Most pilot students are young (ELC–Grade 7), so the parent experience is the critical path.
- SMS has a per-message cost.

## 12. Left to the builder

- Database and multi-tenancy implementation approach.
- SMS provider selection, subject to reliable delivery to Bhutan Telecom and TashiCell.
- Push notification service.
- Timetable generation algorithm.
- Barcode format.
- Exact report layouts, within the requirements above.
- Hosting provider for the first server.
- Ledger design (account types, posting rules), within the requirements above and subject to the accountant's review.
