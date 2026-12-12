# Stage 2: the mobile API, attendance, discipline, staff leave and payment proof (design)

**Date:** 2026-12-12. **Status:** builder check done; draft for the owner's approval.

## Intent

Stage 2 is the reason the product exists: the pilot school drops its paper attendance registers and its leave register, and parents, facilitators, students, staff and the principal use the mobile app every day. The owner is building the Flutter app separately, from the prototype at `prototype/mobile_app`. This stage builds everything the app needs from the server (the mobile API), plus the staff-web screens that go with it.

The prototype is the specification for behaviour: where this document is silent, the prototype's screens and rules decide. `docs/ROADMAP.md` Stage 2, `docs/PRD.md` §7.2, §7.3, §7.11 and §6.3, and `docs/ARCHITECTURE.md` §5.1, §6, §7 and §8.1 are binding where they speak.

## What the owner decided (2026-12-12)

- Go-live waits: Stage 2 (and more modules) are built before the pilot goes live.
- Discipline notes and parents asking leave for a child are part of Stage 2 (ROADMAP updated, 7aeac1d).
- **Every parent must have an email address.** It is mandatory: the app's only sign-in is a one-time code by email. No SMS, no second sign-in method.
- The defaults below (the "Rules" section) were played back and accepted ("looks good").
- Approach B: one design, built in three parts, each reviewed and usable on its own; parts 2 and 3 built side by side by two builders.

## Goals

- The owner's app can sign in, find the person's schools and roles, and show real data for every Stage 2 screen of the prototype.
- Roll call works offline on the facilitator's phone and syncs itself; the later save wins and every change is logged.
- Parents hear about an absence the same morning, in the app and by email.
- Staff ask for leave in the app; the principal decides; balances are always right.
- Parents send payment proof; accounts confirm it on the web in one step, which records the payment and receipt exactly as a payment typed on the web does today.
- A published, generated API description (OpenAPI) the owner's app is built against, extended by each part.

## Non-goals

- The Flutter app itself (the owner builds it).
- Timetable, substitutes, subject facilitator assignments (Stage 3). Period attendance is taken by picking the class and period by hand.
- SMS of any kind, and any sign-in without email.
- Payroll, unpaid-leave deductions (Stage 6); appraisal, recruitment (Stage 5).
- Paying fees inside the app (out of scope, PRD §3).
- Geolocation or lateness rules for staff check-in.

## Anti-goals (a failure even if it works)

- A parent sees anything about a child they are not linked to, or another school's data.
- An attendance mark is silently lost, or two phones overwrite each other without a trace.
- A parent gets an absence alert for a child who was present (stale offline marks, corrected marks), or several for one absence.
- A confirmed payment proof posts differently from a web-recorded payment, or a journal number is accepted twice.
- A leave balance that does not equal its ledger.
- A push notification that shows a child's name, an amount or a note on a locked screen.

## Constraints

- Laravel 13, Livewire 4 with the in-house UI kit for web screens, Postgres 17 with per-school RLS (every new school table school-scoped), PHPStan max, Pest, tests first. No Filament.
- API conventions from ARCHITECTURE §7: `/api/v1/me` and `/api/v1/schools/{school}/<module>/...`; Sanctum tokens, one per device; `X-App-Version` with 426; UUID ids with client-supplied ids on create (repeat = same resource); `Idempotency-Key` on state-changing POSTs that are not creates (409 on a different body); cursor pagination `{data, meta:{next_cursor}}`; `application/problem+json` errors with a stable `code`; every school route declares a permission and the route-walker test enforces it.
- Files from the app go through `App\Platform\Files` (private bucket, size cap, MIME sniffing, images re-encoded); downloads by signed URL. Real columns, no polymorphic attachments.
- Push carries only a type, school id and record id; the text lives in the inbox, fetched after sign-in.
- Copy rules: plain English, no em dashes, "facilitator" never "teacher". No real school name in tests.
- Dev DB additive only; never touch sms_demo or the :8001 server.

## Approaches

1. **One plan for all of Stage 2.** One review at the end; the owner's app connects only when everything is done (about 3.5 to 4.5 days). Rejected: real data reaches the app late.
2. **One design, three parts, each reviewed and usable (chosen by the owner).** Part 1 is the base everything else uses; parts 2 and 3 are independent and are built side by side, each by its own builder in its own git worktree with its own test database. About 3 to 4 days. The owner's app gets attendance data after about 2 days.
3. **The whole API description first, then build.** Rejected: the contract is frozen before building teaches anything, and changes then hit both sides.

## Parts and order

- **Part 1: app base, attendance, leave for a child, discipline.** Must finish first. Delivers: the school calendar (school weekdays, holidays and breaks); `/me` and the school list with roles; device tokens and push; the inbox; parent email made mandatory; student attendance (roll call, period attendance, offline sync, absence alerts, reports); parent leave requests for a child; discipline notes; the generated API description.
- **Part 2: staff.** Full staff profile on the web; staff check-in; leave types, policies, requests, approval, balances; staff on the school overview.
- **Part 3: fees and the principal.** Parent fees API; payment proof and the accounts verification queue; fee reminders as push and email; the principal's today overview and approvals API.

Parts 2 and 3 share only registration files (module manifests, `lang/en.json`, navigation, the API route list). Those are merged with care at the end of the later part; each part's plan lists the shared files it touches.

## Rules

### School calendar (part 1, built first)

- The owner: classes run Monday to Friday; Saturday is off for students (and Sunday).
- A per-school calendar: the school's weekdays (setting, default Monday to Friday, used for students and staff alike; a separate staff working-days setting is the builder's call only if it costs nothing), plus dated closures entered by the office on the web: public holidays and school breaks (a name, a first and last day).
- A "school day" is a school weekday that is not a closure, within the current academic year. Everything that says "weekday", "school day" or "the last school day" in this document means this: roll call expected, report denominators, sections with no roll call, the 7-day review window (counted in school days), leave days counted, parent leave days.

### Sign-in and parents' email

- The app signs in only by a one-time code to email (as today). A guardian record must have an email: the guardian form and the Excel import refuse a guardian without one, on every save (controller's call: editing an existing guardian without an email requires adding one). Existing guardians without email are untouched until edited, cannot sign in to the app, and appear on the office's "Parents with no email" list, which is a to-do list.
- A guardian can use the app only while linked (not ended) to a current student. Students get their own login only when the school decides per student (existing rule).

### Who am I

- `GET /api/v1/me`: the user, and each school they may use with its name, logo and the roles they hold there (parent, student, facilitator, principal, staff, accountant, and so on, from the school roles feature). Support access is never listed. A guardian with no linked current child at a school does not get that school (carried from Task 22).
- Devices: list my devices and sign one out (revoke its token).

### Notifications

- New push channel through Firebase Cloud Messaging. `device_tokens` (user, token, platform, app version, last seen); a token is replaced or dropped when FCM says it is invalid.
- Every notification is a row in a per-user inbox (`notifications`: school, type, title, body, target record, read). The inbox is the truth; push is a hint carrying only type, school id and record id.
- Inbox API: list (cursor), mark read, mark all read, unread count.
- Email: types marked for email are also emailed (the absence alert, discipline notes, leave decisions, payment proof decisions, fee reminders).
- The existing `Notifier` is SMS-only; it is extended (or a sibling added) so a type may name push, inbox and email channels. SMS stays for other schools later, unused by the pilot.
- The owner creates a free Firebase project when the app is connected; until then push is sent through a fake transport in tests and a log transport in development.

### Student attendance

- **Roll call:** once a day per section by the class facilitator. Everyone starts present; the facilitator marks only absent or on leave, with an optional note. A day's roll call can be saved again; the latest save wins. Days present = the roll call only (PRD §7.3).
- **Period attendance:** a school setting, on by default. The facilitator picks class, section and period number by hand (no timetable yet). Everyone starts present; tap for absent, again for left early (with the period). Absent at roll call is pre-filled. Saving again replaces it. A student who left early still counts present for the day.
- **Who takes roll call:** the class facilitator; if the class facilitator is on approved leave that day, the principal (substitutes come with Stage 3). The same person answers that section's leave requests for children. Controller's call: part 1 builds one "who takes roll call" query (class facilitator, else the principal when none is set); part 2 adds the "on approved leave" rule to that one query, which is the only part 1 file part 2 edits.
- **Offline (attendance only):** as ARCHITECTURE §6: the phone keeps the roster and an outbox; sync pull by change cursor and push of a batch of events; per event answer applied, superseded, held_for_review or rejected. The later-recorded mark wins (clock skew corrected as §6 says); losers are kept as superseded. Marks for a date older than 7 days (a setting) or in a month the school has finalised are held for the office to review on the web.
- **Absence alert:** once per student per day, only when a student becomes absent for that day's roll call through an applied event recorded within the last few hours; to every linked guardian (and the student if they have a login): inbox, push and email. A correction from absent to present the same day sends a short "marked present after all" note only if the alert was already sent.
- **Reports (web and app):** days present, absent, on leave and left early per student; class percentage present (out of school days); today's absentee list; by day, month, academic year or a chosen date range (controller's call: terms do not exist yet; they come with results in Stage 4, and term reports are added then). The facilitator sees their sections, the principal the whole school, a parent their child, a student themselves. Web: an Attendance area with the reports, the held-for-review list, and the settings.
- **Finalising a month:** the principal (or a delegate by role permission) finalises a month's attendance on the web; after that, changes are held for review.

### Leave for a child (parent)

- The parent asks for one or more weekdays, from today up to 90 days ahead, reason Sick, Family or Other, with an optional note. Online only.
- The class facilitator (or whoever takes the section's roll call that day) accepts or declines, with an optional note; the parent is told. The parent may cancel while it is waiting.
- Accepted days show as "on leave" pre-filled at roll call; the facilitator can still change a mark.

### Discipline notes

- Any staff member who teaches or works with the student (the permission `discipline.note.create`, held by facilitators and the principal by default) adds a note: day (today or the last school day), category (the prototype's ten), what happened (text), action taken (the prototype's five), severity minor or serious.
- Saving tells the linked guardians (and the student if they have a login): inbox, push, email. A serious note also tells the principal.
- Parents see their child's notes, tick "I have read this" and may add one reply.
- Who sees what: the class facilitator and the principal see the student's full record; another staff member sees only the notes they wrote. The principal has a school-wide list with a "serious only" filter, and "not yet read by parents" is shown.
- A note cannot be edited after it is sent. Its author or the principal may withdraw it with a reason; the parent sees it withdrawn; it stays in the audit trail.

### Staff (part 2)

- **Profile (web):** adds to the staff record: CID (encrypted, as student CIDs), employment type (permanent, contract, part-time, visiting), position, qualifications, bank account, documents, contract and probation end dates. Reminders for contract and probation ends go to the principal's inbox 30 days before.
- **Check-in:** one "Check in" button in the app records today's time; no location, no lateness rule. The office can mark any staff member present, absent or on leave on the web; an office mark is shown as such. Approved leave covering today shows as on leave. Weekdays only.
- **Leave types:** set by the school with yearly days, paid or unpaid, carry-forward (yes/no, with a cap), and how days are counted: school days or calendar days. Starting types, editable: Casual 10, Medical 10, Earned 12 (carries forward), Paternity 10 (school days); Maternity 180 (calendar days). The accountant's answer replaces them.
- Controller's calls, marked for the accountant: a half day counts 0.5; a staff member who joins mid-year gets a share of the yearly days for the months left, rounded to the nearest half day.
- **Balances** come from an append-only leave ledger (grant, taken, carry forward, adjust, lapse); balance = the sum. The yearly grant and carry-forward run at the start of the leave year (a school setting, default January).
- **Requests:** type, first and last day, half day (single weekday only), reason (required). Weekdays only. Refused when the dates are reversed, fall only on weekends, overlap a waiting or approved request, or exceed the balance minus waiting requests. Online only. The staff member may cancel while waiting.
- **Approval:** the principal, or anyone whose role holds `leave.request.decide`. The decision screen shows who else is on leave those days. The staff member is told. Approving leave that covers today sets today's mark to on leave unless already checked in.
- **Overview:** staff present, on leave and not marked today on the web school overview and in the principal's app.

### Fees in the app and payment proof (part 3)

- **Parent fees API:** per child: owed, overdue, paid, the dues list, payments and receipts (receipt PDF by signed URL).
- **Payment proof:** child, amount, method (mBoB or MPay), journal number, paid date, screenshot (required), optional note. Online only. A journal number already used by a payment, or by a waiting or confirmed claim, is refused with the date it was first used; a rejected claim frees it.
- **Verification queue (web, accounts):** confirm or reject (with reason) each claim in one step. Confirming records the payment through the existing `RecordPayment` action (same receipt numbering, journal, duplicate check, advance handling), so a confirmed claim and a web payment are indistinguishable in the books. The claim links to the payment. The parent is told either way.
- Controller's calls: a school setting names the receiving account for mBoB and for MPay; the clerk may change it when confirming. The claim's amount is applied to the child's dues exactly as the web form applies a payment (oldest first, any rest held as advance), and the posting date follows the same rules as a web payment with that paid date (closed months included). On the parent side a journal number is refused school-wide (stricter than the web's per-account check); the web's own check is unchanged.
- **Fee reminders:** the existing overdue reminder sends by push, inbox and email instead of SMS for the pilot.

### Principal (part 3)

- Today: staff present, on leave, not marked; sections whose roll call is missing, with a "remind" that notifies the roll-call taker; staff on leave today.
- Approvals: waiting staff leave requests (approve or reject), and links to the web queues for other approvals.
- Attendance reports across the school (from part 1).

## Permissions (new, all in role grants)

`app.sections.view`, `attendance.roll_call.take`, `attendance.period.take`, `attendance.reports.view_own`, `attendance.reports.view_all`, `attendance.month.finalise`, `attendance.review.decide`, `child_leave.request` (parent), `child_leave.decide`, `discipline.note.create`, `discipline.note.view_all`, `staff.attendance.check_in`, `staff.attendance.mark`, `leave.request.create`, `leave.request.decide`, `leave.types.manage`, `fees.claim.create` (parent), `fees.claim.verify`. Exact names are the builder's; each route declares one.

## What is left to the builder

- Table and column names beyond those ARCHITECTURE §5.1 and §6 already give; the module split (suggested: `Attendance`, `Discipline`, `Leave` modules; notifications and sync in `Platform`).
- The OpenAPI generator (verify one that suits Laravel 13 at build time) and where the generated file is committed.
- How the second worktree gets its own test database (the guard in `bin/assert-test-database.php` and `phpunit.xml` pin `sms_test`).
- Rulings on anything not settled here, recorded with their cost if wrong.
