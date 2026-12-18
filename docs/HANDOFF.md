# Handoff: finish Stage 1's foundation plan, then fees and accounting

**Written:** 2026-11-13 (evening). **Updated:** 2026-11-15 for owner decision O26 (the stages change; see `docs/ROADMAP.md`).
**Where things stand (2026-12-04):** foundation Tasks 1 to 16, 21, 22 and 23 are done, and Fees Phases A to C are done. Everything is committed on `main`; nothing is pushed.
**Accounting (2026-12-08):** the accounting plan (Phases L, E, F and G, `docs/superpowers/plans/2026-12-04-accounting.md`) is built: its last task, G6, gave both demo schools a year of books (`DemoSeeder` with `database/seeders/Demo/`) and wrote `docs/accounting-go-live-checklist.md`. Left: the code carries marked G6 in the ledger (`.superpowers/sdd/2026-12-04-accounting/`), Phase G's whole-phase review and fix wave, and the browser checks of the Payables, Banking and Phase G screens. The dev database's demo schools were seeded before the books and are left as they are; seed a fresh scratch database to see the books.
**School roles (2026-12-11):** the school roles plan (`docs/superpowers/plans/2026-12-10-school-roles.md`) is built and through its phase end (ledger `.superpowers/sdd/2026-12-10-school-roles/`). Each school's staff roles are now its own data (ARCHITECTURE §5.4): five built-in roles with today's permissions, renamable and editable, plus the school's own roles, on Settings > Roles. Left: Fable's whole-phase review and its fix wave, then the owner's end report (rulings R1 to R28 in the plan's ledger, and the PRD wording proposed there; `docs/PRD.md` is not edited by the build). Next plan: the school website (`docs/superpowers/plans/2026-12-10-school-website.md`), which uses a custom "Website editor" role.
**School website (2026-12-11):** Phase W1 of the school website plan (`docs/superpowers/plans/2026-12-10-school-website.md`, Tasks W1 to W8) is built and through its phase end (ledger `.superpowers/sdd/2026-12-10-school-website/`; rulings WR1 to WR46 and the minors list in the plan's Ledger). Built: the Website module and `website.manage`; each school's public site at its own domain or at `/site/{slug}` on a staff address, with the school set for RLS from the address; the safe text format for staff-typed articles; website photos, copied resized into a separate public area only while the item showing them is published; email notices (`Notifier::email`); News & Updates; events with photos and a calendar; the gallery. Fable's whole-phase review and its fix wave are done (2026-12-11; rulings WR47 to WR55 and the fix-wave table in the plan's Ledger). Phase W2 (Tasks W9 to W13) is built and through its phase end (2026-12-11; gate report `.superpowers/sdd/2026-12-10-school-website/phase-W2-end-report.md`): page text with drafts, preview and publish for the nine pages; Our People and the About, Academics and Admissions pages; the enquiry and contact forms (honeypot, per-IP limits, 16 KB body limit, CSRF) with the Messages list and an email notice to the site's contact email; the demo's content as each school's starting content; the sitemap, robots.txt and canonical links; the look checked against the demo in a browser (W13). Rulings WR56 to WR99 and the phase W2 minors table are in the plan's Ledger. Two owner decisions wait for the end report: WR85 (a Bhutan mobile typed with a digit missing is kept, not refused) and WR88 (the demo's dates in the starting content). Left: Fable's whole-phase W2 review and its fix wave, then the owner's end report. The owner's demo is frozen in `website-demo/`; its school's own text is the starting content in `app/Modules/Website/StartingContent` by design, and no test types its name.
**Stage 2 Part 1 (2026-12-13):** Phase A of the app and attendance plan (`docs/superpowers/plans/2026-12-12-stage-2-part-1-app-attendance.md`, Tasks A1 to A8; ledger `.superpowers/sdd/2026-12-12-stage-2-part-1-app-attendance/`) is built and through its phase end: the school calendar, a required parent email, `/me` and devices, `notify()` with the inbox, push and email, the inbox API and the device push token (ARCHITECTURE §7 and §8.3). Things to know:
- **API description.** `cd backend && php artisan api:openapi` writes `docs/api/openapi-v1.json` (Scramble, a dev package). Run it after any API change and commit the file; `OpenApiSpecTest` fails when they differ.
- **A second test database.** A builder in a second git worktree sets `TEST_DB_NAME=sms_test_b` (any `sms_test_<letters>`), so its `composer test` never drops the tables under the first one's run. `TEST_DB_NAME=sms_test_b bin/setup-db.sh` creates it; any other name is refused. Without it, tests use `sms_test` as before. To run one test file without migrating: `php bin/with-test-database.php vendor/bin/pest <file>`.
- **Push.** `PUSH_DRIVER` is `log` in development (the type and ids go to the log), `fake` in tests, `fcm` in production with `FCM_PROJECT_ID` and `FCM_CREDENTIALS` (the service account JSON or its path, never committed). Go-live: check FCM's UNREGISTERED answer against a real project.

**Stage 2 Part 1 built (2026-12-14):** all of Part 1 (Tasks A1 to C2) is on `main`, with 3,799 tests passing. In plain words, the server now has everything the phone app needs for:
- **Signing in and the app's home:** `/me` (my schools and roles), my devices, a parent's children, a facilitator's sections, a student's own record, the school calendar.
- **Notices:** every notice goes to the in-app inbox, a push to the phone (with no names or details in it) and an email where there is an address. Parents must now have an email address.
- **Attendance:** the morning roll call and period attendance taken in the app, offline included, with the "later-recorded mark wins" rule and a full change history; absence alerts to families; old or finalised-month changes held for the principal or school admin to accept or decline on the web; finalising a month; reports for a student, a section and today's absentees (web and app). The rules as built are in ARCHITECTURE §6, with each change from the first design and its ruling.
- **Leave for a child:** a parent asks in the app, the facilitator who takes that roll call accepts or declines, and accepted days show as "on leave" (an absent mark already saved for that day turns to leave).
- **Discipline notes:** staff write them, families are told and tick "I have read this", the principal sees all.
- **The API description** for the app builder: `docs/api/openapi-v1.json`, checked for gaps by `OpenApiCompletenessTest`.

Pending, in order: the full gates at the end of the part (serial run, seed sweeps, mutation testing) and Fable's review of Phases B and C, then one fix wave; then the owner checks `/usage` before Part 2. **For the owner to confirm** (each is in the plan's ledger with what it costs if wrong): S150 (a parent keeps a school only while a linked child is still at it), S151 (a father and a mother cannot share one email), S160 (a very late first roll call applies without review), S170 (old notices about a child stay readable after a custody change, up to 90 days), S218 (any facilitator may write a note about any student), S240 (accepting leave turns that day's absent mark to leave), B7-m2 (only the principal and school admin decide held changes, not class facilitators) and the planning rulings S1 to S59. **Go-live list from Part 1:** FCM retries and timeouts (S172), check FCM's UNREGISTERED answer with the real project, the notifications index (S173), pruning old device rows (S175), time zone offsets on sync times (S243), paging the sync pull (S245).

Parts 2 and 3 build only against the names in the plan's section "Interfaces for parts 2 and 3" (`docs/superpowers/plans/2026-12-12-stage-2-part-1-app-attendance.md`). Two builders side by side: the second works in its own git worktree with `TEST_DB_NAME=sms_test_b`, created once with `TEST_DB_NAME=sms_test_b bin/setup-db.sh` (see the Phase A note above).

**Stage 2 Part 2 built (2026-12-17):** staff profile, staff leave and staff days (plan `docs/superpowers/plans/2026-12-12-stage-2-part-2-staff.md`, Tasks P1 to D3). The working records (every ruling, the task reports, the reviews) are in `.superpowers/sdd/2026-12-12-stage-2-part-2-staff/` (the plan's Ledger names the folder without `-staff`; this is the real one).

- **Where it stands.** (Note at Part 3's G4: Part 2 has been on `main` since e2d0f875, 2026-12-17, with its Phase D end done; the rest of this bullet is as Part 2's D3 wrote it.) All thirteen tasks are built on the branch `stage2-wt-b`, in the worktree `/Users/sam/Desktop/Sam/dev/SMS-wt-b`, which tests against its own database `sms_test_b` (`export TEST_DB_NAME=sms_test_b` in every shell that runs tests). It is **not on `main` yet**. Still to do, in order: the Phase D end (the tidy-up pass on the phase's changes with its minors, the full gates, mutation testing, Fable's whole-phase review of the staff board, the roll call hand-over and all of Part 2's API, then one fix wave). Then Part 2 is rebased onto `main` (which has moved on since the branch began, with Part 1's last test and a fees fix, d610815c, 0831114a and e5cf8d34) and lands there, before Part 3.
- **Serial test run.** The owner dropped the one-at-a-time `composer test` for the rest of Part 2 (2026-12-16). Only the parallel suite runs. The serial run comes back once, before the final merge of Part 3 into `main`.
- **What it does, in plain words.** The office keeps each staff member's full record: CID, employment type, contract and probation end dates (the principal is reminded 30 days before), qualifications, position and bank account history, and documents such as a CID copy or a contract. The school sets its leave types and how many days each gives a year. Each staff member's leave is a ledger: days granted at the start of the leave year, carried forward up to a cap, taken, adjusted by the office, and lapsed. Staff check in and ask for leave through the app's API; until the Flutter app exists there is no screen for either (T39), so neither can be tried in a browser. The principal or school admin decides on the web, in the approvals inbox. The office sees who is present, on leave, absent or not marked on any day and can mark people, and the school home shows today's four counts. A class facilitator on leave hands the morning roll call to the principal. The design as built is in ARCHITECTURE §5.1 and §3.13.
- **The API description** (`docs/api/openapi-v1.json`) was read by hand at D3: all eight Part 2 routes (check-in, my days, leave types, my balances, my requests, asking for leave, one request, cancel) list the 403 for their permission, every problem code, the request body and the response, and no response carries another person's CID, bank account, phone or email.

**Merging Part 2 and Part 3.** (Done at Part 3's rebase onto e2d0f875; see the Part 3 block below.) Part 3 is not on `main` yet, so Part 2's D3 did not merge it. **Part 3's builder does the merge** (its matching step), after Part 2 is on `main`. Use the plan's table "Shared files with Part 3" and its merge rules (lists are unioned; `docs/api/openapi-v1.json` is never hand-merged: rebase, then `php artisan api:openapi`). In the three docs, Part 2 edited ARCHITECTURE §1.4, §3.8, §3.13, §5.1 and §6.1, HANDOFF (this block) and ROADMAP's Stage 2 progress block; keep both sides there. Part 2 also changed these shared files, which that table does not list or lists as unchanged:

- `backend/app/Platform/Http/Problem.php`: the optional `$replace` argument, written to match Part 3's F4 change exactly (ruling T61), so both sides should be the same.
- `backend/app/Platform/Ui/NavItem.php` and `Navigation.php`: an `after` key that places a menu entry after another one (ruling T173). The table says navigation is unchanged; it changed.
- `backend/app/Platform/Ui/Resources/views/form-page.blade.php` (a subtitle) and `form.blade.php` (errors first), both opt-in.
- Pinned permission lists in `RoleRulesTest`, `SaveSchoolRoleTest`, `SyncRolePermissionsTest` and `RolesScreenTest` gain the two permissions every staff role holds (`staff.attendance.check_in`, `leave.request.create`). Part 3's own pinned role lists need these two after the merge.
- Test support and guard rails: `RouteWalker` (a hook that gives the caller their own leave request, T151), `ScreenPermissions`, `RouteAuthorisationTest`, `MoneyControlsTest` (leave requests are outside the money pairs, T160), `MutationScopeTest`, `InboxTest`, `NavigationTest`, `AttendanceModuleTest`. New support files `tests/Support/LeaveAsks.php`, `LeaveLedgers.php` and `StaffBoard.php` cannot clash.

**Names Part 3 may use** (checked against the code at D3; all in `App\Modules\Leave\Contracts\`, since Leave is a feature module whose models other modules may not read):

| Need | Name |
|---|---|
| Staff today | `StaffToday::on(CarbonImmutable $date): StaffTodayView`; `StaffTodayView(list<StaffTodayRow> $present, $onLeave, $notMarked, $absent = [])` with `counts()` (`present`, `on_leave`, `absent`, `not_marked`); `StaffTodayRow(staffId, name, ?position, ?checkedInAt, markedByOffice, ?leaveTypeName, ?leaveUntil)` |
| Leave approvals | `LeaveApprovals`: `waiting()`, `decided(int $limit)`, `find(string $requestId)`, `decide(string $requestId, bool $approve, ?string $note)`, `queueKey()` (answers `'leave.requests'`); `LeaveRequestView` exactly as Part 3's plan lists it |
| Is a staff member away on a date | `StaffAway::isAwayOn(string $staffId, CarbonImmutable $date): bool` |
| Permissions | `staff.attendance.check_in`, `staff.attendance.view`, `staff.attendance.mark`, `leave.request.create`, `leave.request.decide`, `leave.types.manage`, `leave.balance.view_all`, `leave.balance.adjust`, `people.staff.private` |
| Approvals inbox | queue `leave.requests`, page `leave.approvals` |
| Notices | targets `leave.request` (the request) and `people.staff` (the staff member); types `leave.request_submitted`, `leave.request_decided`, `people.staff_contract_ending`, `people.staff_probation_ending` |
| Who takes roll call | Part 1's `Attendance\Contracts\RollCallTakers` (`takerOf`, `sectionIdsOf`), which now hands a section to the principal when its class facilitator is away |

**Part 2: waiting for the owner.** Besides the plan's rulings (T1 to T55, and T56 onward in the task reports and `progress.md`), each with its cost if wrong, these need the owner's answer:

1. **Support no longer sees private staff details** (T91). Only the school admin holds `people.staff.private` (CID in full, bank account, documents). Confirm.
2. **Adding a staff document** needs both the private-details permission and the staff list permission (T94). Should the Roles screen also tie the two ticks together?
3. **Contract and probation reminders** go only to principals, only in the app inbox. Should the school admin be told too, and should the web show these notices?
4. **Back-dating a position or bank account.** Any past date is allowed, and a change on a date that already has a row replaces that row. Or should dates before the latest row be refused? Decide before payroll (Stage 6) reads this history.
5. **The "nobody changes a record stronger than they are" rule** covers the bank account only. Should it also cover the CID, documents and position?
6. **Saving a staff member with no one signed in** (seeders, imports) skips the CID permission check (T62). The newer actions refuse instead. Keep it open, or close it?
7. **Maternity leave in the school break** (T167). Leave counted in calendar days is accepted even when it falls wholly in the break; the plan had said to refuse a request with no school day. Confirm.
8. **Leave is outside the money controls** (T160), because leave days are not money.
9. **A half day of leave today** still shows the whole day as leave on the staff board (T184).
10. **Sick leave at the end of a leave year.** Someone sick on 30 and 31 December who comes back on 3 January cannot record those days against the old year once it has closed, by request or by the office's adjustment. Is that acceptable, or should the office be able to record leave for the year just ended for a few weeks?
11. **The school admin can adjust their own balance.** The line keeps their name and note. Is that fine, or should someone else have to do it?
12. **When only one person can decide leave.** Nobody decides their own leave. If the principal is also the school admin, or is the only one with the permission, their request reaches nobody and waits for ever. Refuse such a request with a clear message, or let another role decide in that case?
13. **Someone who leaves and comes back.** A person archived for a year or more and then restored gets their old earned leave carried forward through the empty years (up to the cap) and a full grant for the year they return. Or should they start from zero?
14. **Coming to work on a day of approved leave.** The day shows as present, but the leave days stay used. Approved leave cannot be cancelled (T30), so the office adds the days back by hand. Is that fine?
15. **A late decision costs carried days.** If a request is still waiting when the year ends and is then rejected or cancelled in January, its days lapse instead of carrying forward (T19). Should they carry forward instead?

**Stage 2 Part 3 built (2026-12-17):** fees in the app, payment proof, fee reminders by the app, and the principal's app API (plan `docs/superpowers/plans/2026-12-12-stage-2-part-3-fees-principal.md`, Tasks F1 to G4). The working records (every ruling, the task reports, the reviews) are in `.superpowers/sdd/2026-12-12-stage-2-part-3-fees-principal/` (the plan's Ledger names the folder without `-fees-principal`; this is the real one).

- **Where it stands.** All eleven tasks are built on the branch `stage2-fees`, in the worktree `/Users/sam/Desktop/Sam/dev/SMS-wt-fees` (test database `sms_test_fees`: `export TEST_DB_NAME=sms_test_fees` in every shell that runs tests). The branch was rebased onto `main` after Part 2 landed (e2d0f875), which was the merge of the two parts (the shared lists unioned, the API description regenerated). Both phase ends are done: the tidy-up passes, the full gates (the one serial run the owner kept for this part was green at 71e67f7a, 4,307 tests), mutation testing (100% on the claim, parent-fees, reminder and Overview code), Fable's whole-phase reviews of Phases F and G and their fix waves. G4 read the API description by hand and recorded the part here, in ARCHITECTURE and in ROADMAP. **Next: the controller merges `stage2-fees` into local `main`**, then runs `php artisan migrate --database=pgsql_owner` on the dev database (Part 3's four migrations, `2027_01_20_000001` to `000004`), and the 479 random money seeds still owed from the re-issue fix run in a quiet window.
- **Payment proof, in plain words.** A parent sees each child's dues, payments and receipts in the app. When they have paid by mBoB or MPay, they send the journal number and a screenshot. A journal number is taken once in the whole school: if it is already on a payment or on proof still waiting, the parent is told only the day it was first used. Accounts see the waiting proof on a new web screen (Fees > Payment proof, with a count on the home page), open the screenshot, and confirm or reject it in one step. Confirming records the payment through the same path as the web payment form (`RecordPayment`), into the account set for mBoB or MPay, and makes the receipt; rejecting needs a reason. Either way the child's guardians are told by inbox, push and email. A clerk cannot check proof they sent themselves. While proof waits, that child gets no overdue reminder. Proof for a payment the office had already recorded is rejected as "already recorded", and the parent sees the receipt.
- **The reminder channel.** Each school chooses on the Reminders screen how overdue reminders go: by the app (inbox, push and email; the default) or by SMS as in Stage 1. By the app, no SMS gateway is needed and the SMS cap does not apply. ARCHITECTURE §8.3.
- **The principal's app API** (module Overview, always on): today (students by the morning roll calls, every section's roll call, staff present, on leave, not marked and absent, and how many approvals wait), a button to remind the roll-call takers who have not taken it yet, the approvals summary with each web queue's link, and staff leave requests decided in the app through Part 2's own approve and reject.
- **The signed file link.** The app opens a receipt through a 5-minute signed link that needs no token (ARCHITECTURE §2.4, §7 and §8.1).
- **The API description** (`docs/api/openapi-v1.json`) was read by hand at G4: every Part 3 route (the child's fees, payments, receipt, the claims list and send, today, remind, approvals, and the four leave request routes) lists its 401, its 403, every problem code, its body and its answer. No field names another family: the claims list has no sender, a payment line names no other child, and a shared payment's total is hidden from a parent of only one child. Money is a string with two decimals. The signed file route is left out on purpose (it answers a file, not JSON). The read found one gap, fixed: the leave request routes' school parameter carried a leftover code note and the single request's `id` had no description.

**Part 3: waiting for the owner.** Every ruling, P1 to P150, is in the plan's Ledger with its cost if wrong; the rows marked **Owner** need an answer. In short:

1. **One transfer for two children** (P106). Proof is one child per journal number, so a transfer that paid for two siblings is typed by accounts on the web form. Should accounts be able to split one proof across siblings? That is a money task with its own review.
2. **"Already recorded"** (P105, P123 to P125). The web queue still shows such proof as "rejected"; after the recorded payment is voided the parent sees a plain "rejected"; the status is worked out by the system, not chosen by the clerk. Confirm each.
3. **No reminders while proof waits** (P104). False proof pauses reminders until it is rejected.
4. **Closing a month with proof still waiting** (P108). Should the close checklist warn? It is not built, because it decides the close and needs its own review.
5. **A shared payment's total** is hidden from a parent of only one of its children (P107).
6. **Reminders are on by default, by the app and email.** From go-live every family in arrears gets a notice and an email. Confirm, or start schools with reminders off.
7. **The signed-link order** on the staff download route (P50) is now stricter. Confirm.
8. **The child's other guardian** may confirm proof as the clerk (P99).
9. **Fees of a child who has left** stay visible to the parent (P60).
10. **The web payment form** only warns of a journal number used into another account, while a proof confirm refuses (N1). And a reference with letters does not match a digits-only journal number (N2): check real mBoB and MPay formats before go-live.
11. **The leave approval URLs** in the app carry the request's id in the query or body, not the path (P140, P141). Confirm before the app is built.
12. **Who sees staff in today** (P144): only a role that can also see staff attendance.
13. **Today on a day that is not a school day** still lists check-ins and office marks (P129).
14. **A decider can open their own leave request** by id in the app (P134).
15. **Reminding a stand-in** facilitator after the first taker went on leave the same day (Phase G M3, P146).
16. **The reject reason** for staff leave is now one rule in the app and the web: not blank, at most 500 characters (P147).
17. **The approvals link** is given even to a caller who cannot open it (P120).
18. **Part 2's contract gained one constant** (`LeaveApprovals::NOTE_MAX`, P142).
19. **The re-issue amount** (from the fix on `main`): Nu. 7,000 or Nu. 9,000 left owed after a capped re-issue, and whether the Away list should offer months a re-issue already marked (`reissue-bug-report.md`).

**Go-live list from Part 3:** a throttle on the proof POST (P103); a cap on waiting proof per child (Phase F review minor 8); the orphan screenshot row on a same-id retry (P101); upload hardening for screenshots with real sample files (P15); `APP_URL` and trusted proxies right behind a proxy, or every signed link fails (P50); the per-row queries of the app's leave lists (Phase G M6); real mBoB and MPay reference formats (N2).

**The pilot school's fee and approval rules (2026-12-18):** the plan `docs/superpowers/plans/2026-12-15-pilot-school-fees.md` (design `docs/superpowers/specs/2026-12-15-pilot-school-fees-design.md`), built from the pilot school's fee document and its accountant's answers. The working records (every ruling, each task's report and review) are in `.superpowers/sdd/2026-12-15-pilot-school-fees/`.

- **Where it stands.** All twenty tasks (B1.1 to F3.2, and Z1, which wrote this block) are built on the branch `accountant-answers`, in the worktree `/Users/sam/Desktop/Sam/dev/SMS-wt-answers` (test database `sms_test_ans`: `export TEST_DB_NAME=sms_test_ans` in every shell that runs tests; dev database `sms_answers`). Main (Stage 2: payment proof, the parent app's API, the website, the principal's overview, the owner's decisions D1 to D6 and D51) was merged into the branch twice, at 89a97dcc (8529e11d) and at 1c5fd5e1 (25063246). It is **not on `main` yet**. Still to do, in order: the plan's minors (m1 to m56 in `progress.md`), the full gates (the serial run, the seed sweeps with `ledger:verify --all-schools`, mutation testing), Fable's whole-plan review and one fix wave, the simplify pass, then the browser checks each task report lists, and a merge into `main`.
- **What it does, in plain words.**
  - **A second approver for bills (B1).** Above a second limit, the principal's, a bill waits for a director. Either director may approve it alone. Only a director may raise or remove that limit, so the principal cannot lift it above himself. The pilot: the accountant alone up to Nu. 10,000, the principal up to Nu. 50,000, a director above it.
  - **The security deposit (B2).** A family's deposit is held for the student in the books (2400 "Security deposits held"), never billed and never income. It gets its own `DEP-` receipt; deposits from the old books come in as opening deposits. When a student leaves, the accountant asks to release it in up to three parts (refund to the family, kept for damages, used for unpaid fees) and the principal approves. The "Security deposits held" report ties to the books per student.
  - **The quarterly plan (F1).** A fourth plan, four instalments of three months. A plan can be added to a year already in use from the Calendar screen. A student is never left on a plan that would bill nothing. The pilot's own issue days: quarterly on 1 March, 1 April, 1 July and 1 October, the second half-year on 1 July, each due on the 10th.
  - **Discounts as the school gives them (F2).** A plan discount can be one the family must earn by paying in time: the instalment is issued at the full price with the offer on it ("Pay Nu. 1,42,500 by 31 March to get the 5% discount"), and the discount is given only when money received in time covers the rest. It is taken back if that money is voided. The offer shows on the fees tab, the statement, the defaulters and ageing views, the app and email reminder and the parent app's API (C-10). The report "Plan discounts given" lists each one with who entered the payment and when. Sibling and lump-sum discounts add up on the full fee: Nu. 1,50,000 less 5% less 5% is Nu. 1,35,000; less 10% less 5%, Nu. 1,27,500.
  - **A leaver pays the half-year (F3).** With the setting on, a student who leaves is charged through the half-year they leave in (March to August, or September to February), for every fee head; a student who comes back has months away only after that half-year.
- **What each school sets to turn a rule on.** Every rule is off, or as before, until the school sets it:
  - `payables.bill.principal_limit` (Settings, Money): only after the school has made its own role holding `payables.bill.approve_high` and `payables.report.view` (the demo calls it "Director") and given it to a staff member with an email. While no such person exists the limit cannot be set or moved.
  - `fees.deposit.amount` (Settings, Money): the standard deposit; it only pre-fills the form and lists who has not paid one. `fees.deposit.format` (default `DEP-{FY}-{000000}`).
  - Pay-by days on a plan's discount: on the schedule draft (Fees, Setup, Schedule) before it is published; a published term cannot change.
  - The quarterly plan: its rows are in every new calendar; for a year already in use, "Add the plan" on the Calendar screen. `fees.default_plan` may then be quarterly.
  - `fees.leaver.charged_through` (Fees, Setup, Calendar, "Students who leave"): `month` (the default) or `half_year`. It has no effective date (R199).
- **The command `php artisan ledger:security-deposits --school=<slug>`.** A school whose account 2400 already had entries before the plan's migration was left alone (the database refuses to turn an account with entries into a control account). Run this once for such a school when it starts taking deposits: it adds the first free code of 2410 to 2499 as its security deposits account and maps it. Moving the old 2400 figure is the accountant's journal (R24; go-live note m14).
- **Rulings waiting for the owner.** The spec's R1 to R12 and the planning rulings R13 to R50 are in the plan's Ledger with their costs. The build rulings R51 to R214 are in the task reports (`task-*-report.md`), and the controller's rulings C-1 to C-14 in `progress.md`. Some changed during the build; as they ended up:
  - **R31** (a cancellation or write-off ends a plan discount), as reworded by C-14, R182 and R198: a leaver whose charge was paid in time less its plan discount keeps the discount, and nothing is cancelled or refunded, under either leaver rule. The months kept are charged in full only where months are really cancelled (money still owed). This rests on the discount being smaller than one month's share, which holds at 5%; at about 8.3% or more on an annual plan the sums differ, and the leaver who left early can end up owing less than one who left late (m45).
  - **R180**: when a void moves surplus in-time money back to advance and gives a discount, both are dated no earlier than the newest allocation in force on the charge, never before the money that earned it was booked.
  - **R183**: a void and a release by hand both move surplus in-time money back to advance, so a holder of `fees.payment.void` alone now also moves other payments' money on the same charge (each move a P9 and P8 pair on the statement and in the audit).
  - **R199**, cost restated: the leaver setting has no effective date. Switching to `half_year` on 15 November newly bills a monthly payer who left in April for May to August, Nu. 50,000, with no prompt, while an annual April leaver already settled stays as settled. Switching back lists those charges for settlement.
  - **R213** (this task, the F3.2 review's I1): a leaving day already settled keeps the first month away it was settled under the other rule, whatever the setting says later (read from the settlement's first month asked, refused or waiting ones included, and only when that is exactly the other rule's first month); R208 now holds in both directions.
  - **C-10**: every owed figure shows a pay-by charge at the full price until the discount is earned, and the offer is written beside it on defaulters, ageing, the reminder notice and the parent API. **R190**: not in the SMS reminder template, which keeps one segment.
  - **The merge rulings R173 to R177**: parallel test workers get the serial run's 2G memory limit (R173); the payment form shows both the deposit warning and the waiting-claim warning (R174); a claim gets no "same transfer" tick (R175), and since the merge review a claim whose journal number is on a standing security deposit anywhere in the school is refused (`fees.claim.journal_on_deposit`): the clerk rejects it and records the payment on the web form with the tick; the money property's seeds (R176); a confirmed claim's discount goes by the paid date the parent typed, as the accountant confirms it (R177).
- **Questions still open** (for the owner and the accountant; each ruling's cost is in its report):
  1. R31, R198: should a family that earned the 5% and then leaves keep it (built), or pay the months kept in full? And at what discount rate should the rule change (see R31 above)?
  2. R33: should plan discounts post to an account of their own, apart from scholarships ("Fee concessions and scholarships" holds both)?
  3. R34: under the half-year rule, is the whole half-year charged for every head (built: tuition, and hostel, mess and transport where a school has them), or for tuition only?
  4. m30: a quarterly price that is not a whole ngultrum is rounded once per instalment, so a year on quarterly can differ from annual by up to Nu. 2. Acceptable?
  5. R120: deposit money used for fees can later leave the school as an ordinary fee refund (out of advance, P10) rather than as a deposit refund. Should such a refund be refused?
  6. R177: the discount on a confirmed payment proof goes by the paid date the parent typed. Should the clerk's own date be used instead?
  7. R190: should the SMS reminder carry the discount offer (a second SMS segment)?
  8. R199: should the leaver setting carry an effective date, so a change reaches only later leavers?
  9. R208, R209, R213: a re-issue and the months away follow the rule in force when the leaver was settled; a gap never settled follows today's rule. And a returner's close check holds from the month they left, not from the first month away. Confirm both.
  10. Merge carry C4: the parent app lists a payment made from a security deposit (with its receipt link). Show it, or leave it out?
  11. R18a: with no director left, the principal's limit can be neither lowered nor cleared, and bills above it wait. A school that loses its last director must add one first. Right?
  12. C-8: an approved release not yet paid can be voided by the accountant only on the day it was decided; after that only the principal (`fees.deposit.approve`). Right?
  13. m13 (R104 restated): saving an opening deposit a second time can mark as not billed a leaver whose arrears were saved as billed. Rare; confirm before the import is used in earnest.
  14. R147, R148: once a school sets a default plan that an older year lacks, a new enrolment there is refused and counted only by the nightly run; the month close does not see the gap. Should the close check it?
  15. R214: the demo's third child is not linked to the sibling pair's family. Data only.
  16. The accountant's questions of the design's section 10: do both directors sign above Nu. 50,000 (R1); does the accountant approve small bills alone (R3); is 1 April right for the second quarterly payment (R7); is the lump-sum discount lost on 1 April (R4); what is taken from a deposit and who decides (R9, R46); how many deposits the school holds today, per student; do parents pay monthly at all (R6).
- **Files that will conflict with main** (main had commits to the leaver code at the time): `backend/app/Modules/Fees/Actions/SettleLeaver.php`, `SettleAwayMonths.php`, `ReissueCancelledMonths.php` (a doc note), `Calculation/LeaverSettlement.php`, `Queries/LeaverCharges.php`, `Queries/NeedsAttention.php`, `Queries/DuesInputs.php`, `Queries/DuesContext.php`, `Livewire/NeedsAttention/Leavers.php`, and `backend/database/seeders/DemoSeeder.php`.
- **The money property's fixed seeds replay the same in any process** (Z1): `Outstanding::planDiscountFacts()` read its charges with no order, and "pay a pay-by charge in time" picked from that list by position, so after a demo seed's rolled-back writes seed 6 took another path. The read is in id order now, and the run freezes the clock and seeds Faker before it makes its school.

**Next, outside Stage 2:** the accounting go-live checklist with the accountant, then go-live (the owner decided on 2026-12-12 to build more of Stage 2 first). Open owner items: the amended ARCHITECTURE §3.12 (a parent has the role only while linked to a child), and the decisions report at `.superpowers/sdd/2026-11-15-fees/owner-decisions-draft.md`.

The mobile app (the plan's Tasks 17–20) is Stage 2 now, with attendance and staff leave. Ask the owner how far to go before starting.

## 0. Before anything else

1. **Work in `/Users/sam/Desktop/Sam/dev/SMS`.** The Laravel app is in `backend/`. Git is on `main`, local only. **Nothing has been pushed**, and the owner pushes when ready, so don't push.
   - Laravel Boost's MCP server runs through the root `artisan` shim; **restart Claude Code once** so the plugin connects.
2. **Check the tree is clean and green:**
   ```bash
   git status --short        # expect only ?? .playwright-mcp/ and ?? docs/admission/
   git log --oneline -3
   cd backend && composer test && composer test -- --parallel && composer analyse && vendor/bin/pint --test
   ```
   At the end of Task 14 there were **875 tests passing**, serial and parallel. PHPStan max: 0 errors. Pint: clean. The dev DB `sms` has every migration run.
3. **The CI install fix is done** (`9ecb5c0`). The job sets `APP_ENV: testing` and a test `CID_HMAC_KEY` before `composer install`. The env-file and migrate steps use `APP_ENV: local`, so the plain migrate really targets `sms`.
4. **CI has never run.** It needs one push and one green run on Postgres 17 *and* latest (18). Two guard-rail checks read text that Postgres prints, so watch the first run on `latest`.

## 1. Read these, in this order

| File | Why |
|------|-----|
| `docs/superpowers/plans/2026-11-08-stage-1-foundation.md` | **The plan.** Tasks 1–14 and 14a are ticked; Task 15 is in progress. Tasks 17–20 are marked as moved to Stage 2 (O26). |
| `docs/ARCHITECTURE.md` | Binding spec; ARCHITECTURE wins over the plan. Note §1.2 (modules may read core-module models), §3.6 (leaving, class correction), §11 (owner decisions O1–O26) and §13 (what arrives when). |
| `.superpowers/sdd/2026-11-08-stage-1-foundation/globals.md` | Short summary of what exists in code, and the binding constraints. Give it to every implementer. |
| `.superpowers/sdd/2026-11-08-stage-1-foundation/progress.md` | The ledger: every ruling, every deferred minor, and the carries. |
| `.superpowers/sdd/2026-11-08-stage-1-foundation/final-review-*-report.md`, `final-fix-*-report.md`, `final-rereview-*-report.md` | The batch reviews, their fixes, and what is left open. |
| `docs/PRD.md`, `docs/ROADMAP.md` | Product scope and stage dates. The roadmap's Stage 1 Progress block is current. |

`.superpowers/` is git-ignored scratch, so it isn't in commits. Don't delete it; it holds the ledger for the rest of the plan.

## 2. Decisions already made (don't re-ask)

- **Execution method:** subagent-driven (`superpowers:subagent-driven-development`):
  - one implementer per task, then a task review, fix rounds and a scoped re-review (changed on 2026-12-07 to a faster loop: see "Build workflow" in the root `CLAUDE.md`, which wins where the two differ);
  - opus for security-heavy work, sonnet for the rest;
  - rulings go in the dispatch and in the ledger.
- **Owner's extra rule:** after a batch of tasks, **Claude Fable** (`model: fable`) does a whole-branch review, then a fixer fixes all its findings.
- **Every task ends with all four commands green**, with PHPStan at max level and no baseline.
- **Commit trailers, exactly:**
  ```
  Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
  Claude-Session: <the session link from that session's system reminder>
  ```
  Fable subagents write their own model's line, even when told not to: the fix wave of 2026-11-13 did it again. Check each commit, and fix it with a message-only rewrite (`git filter-branch --msg-filter` over the unpushed range; check the tree is identical). Also update the `Claude-Session` line in `globals.md` at the start of each session.
- **Owner decisions, 2026-11-13** (ARCHITECTURE §11):
  - **O1–O6:** no code for contacts known only at inactive schools, including previously verified identifiers (fixed this session); the first sign-in emails the other contact; tokens never expire; send exhaustion accepted; AGENTS.md and CLAUDE.md are project rules. The "don't install Laravel Boost" half of O6 was reversed by the owner on 2026-11-13: Boost is installed as a dev package for its MCP tools, and AGENTS.md/CLAUDE.md stay the project's own rules and are never regenerated by Boost (don't run `boost:install` or `boost:update`).
  - **O7:** marking a student as left closes the current enrolment (status `left`, `left_on`) and ends the placement.
  - **O8:** one guardian per phone per school stays. The Task 14 screen must confirm before reusing a record (`SaveGuardian` exposes `wasRecentlyCreated`).
  - **O9:** class correction is allowed: the `ChangeClass` Action, same year, single placement only. A section's year and class, and an enrolment's student and year, are immutable, with DB triggers as the backstop.
  - **O10:** CID is free text: spaces stripped, at most 32 characters.
  - **O11–O16:** see §3 and ARCHITECTURE §11.
  - **O17–O19 (2026-11-14):** Restore for archived staff, classes and subjects; closed-year sections are editable or voidable only by a school admin (`school.section.edit_closed`); archiving yourself or dropping your own admin role shows a warning, then is allowed (the last-admin rule still refuses).
  - **O20–O25 (2026-11-14):** the student record follows the pilot's admission form; health information for the admin, principal and class facilitator only; up to three guardians in fixed roles; dzongkhag from a list; enrolling into an upcoming year; the allergy badge for every staff viewer (ARCHITECTURE §11).
  - **O26 (2026-11-15):** the mobile app (Tasks 17–20) moves to Stage 2; fees, the ledger core and full accounting move into Stage 1 in their own plan; payroll alone stays in Stage 3. In Stage 1 accounts staff record payments on the web; parent payment proof comes with the app (ROADMAP, ARCHITECTURE §11).
  - **Controller rulings (2026-11-15):** Stage 1 is the foundation plan (Tasks 1–16, 21) plus a fees and accounting plan. Go-live (Stage 1A) can follow the foundation plan. Task 21 keeps the shared guardian in the seed but drops its `/me` and `/children` checks; they move to Stage 2 with Task 17.
- **Locked from earlier:**
  - Postgres 17 locally;
  - "facilitator", never "teacher" (an arch test bans it);
  - no Filament;
  - latest packages, unpinned;
  - the dev DB `sms` is additive migrations only (`php artisan migrate --database=pgsql_owner`), never fresh or wipe.

## 3. Owner decisions of 2026-11-13 (evening): DONE

Built and reviewed this session (commits `9ecb5c0..27f0f9c`):
- the CI fix (N1);
- voiding sections and enrolments (O12);
- the leaver's coming-year enrolment, close or void (O13);
- re-admission, admin only, keeping history (O14); a closed coming-year enrolment is voided on re-admission;
- reopening a closed year, admin only, allowed even when the next year has enrolments (O11).

Report: `.superpowers/sdd/2026-11-08-stage-1-foundation/task-od-report.md`. Three minors are deferred in the ledger. Laravel Boost is installed for its MCP tools (`e5e2d91`); don't run `boost:install`/`boost:update`.

## 4. Carries into upcoming tasks

The Task 14 carries were taken up in Task 14; anything deferred is in the ledger.

- **Task 15 (owner area and support access):**
  - the first test pins the Support branch of `AccessContext::isStaff()`; without it, support gets 403 everywhere (final-rereview-3 N1);
  - final-review-3 M12;
  - schools reached only through a support grant must appear in the chooser and switcher (`StaffSchools`).
- **Task 17 (now Stage 2, O26):** the general API throttle (finding M14 of the first review).
- **Stage 1A:**
  - after-response work relies on PHP-FPM `fastcgi_finish_request`;
  - production php.ini sets `zend.exception_ignore_args=On` (also set at boot now);
  - `CID_HMAC_KEY` must be set in production (the app refuses to boot without it);
  - a deploy-time check that Postgres is 16 or newer (the kit's cursor guard uses `pg_input_is_valid`);
  - on any database seeded before Task 14.1, clean up students with more than one primary guardian before running `2026_11_21_000001_allow_one_primary_guardian_per_student` (its unique index fails on such rows; there is no data step; final-review-4 N6).
  - two queue workers (fees plan Phase A review G17): the main one on the `database` connection (`--queue=notifications,default,imports`) and a second on the `reports` connection (`queue:work reports --queue=reports`), so a heavy export never waits behind the other queues; without the second, heavy runs sit `queued` with no message. `php artisan dev` (composer dev) already starts both;
  - PHP extensions `ext-bcmath` (Money percentages: a missing one is a fatal on the first percentage), `ext-exif` (photo orientation), `ext-gd` (image re-encoding) and `ext-fileinfo` (upload type sniffing);
  - `memory_limit` of at least 256M (the image pixel limit is worked out from it, and dompdf holds a whole document).
  - the first real deploy that runs the school roles migrations (`2027_01_05_000003` to `000005`) runs with `php artisan down`: if old code wrote a `staff_roles` row between the backfill (000004) and `000005`, `000005` would fail and a plain rerun would not fill that row (school roles minor T3-m3).
  - the school website's photos (website plan W4; rulings WR16, minors W4-m11 and W4-m12):
    - the production photo bucket must accept a public-read ACL on each object (the copies are written with `visibility` public), and must not list its contents; a local or self-hosted web server must not list `public/website-media/` either (its folders are school and photo ids);
    - the queue worker's `memory_limit` must be at least the web workers' (and 256M or more): the worker decodes and resizes the photos, and the largest picture allowed is worked out from the memory limit, so a lower one in the worker fails photos the upload accepted;
    - copies are served with a one-year cache header, so a CDN or proxy in front of the bucket may keep showing a withdrawn photo: unpublishing removes it from our storage, not from caches, and a real takedown also needs a CDN purge;
    - `php artisan storage:link` on each deploy target that uses the local public disk (it links `public/website-media`);
    - the main queue worker must be running (it serves the `default` queue, which writes the copies): with it stopped, a newly published photo stays off the site, marked "Not on the website yet" in its album's or event's photo panel, where "Try again" queues it again once the worker runs (W1 review I2);
    - every school domain pointed at the server (DNS and TLS), set by the platform owner on the Schools screen; uptime checks use a staff host, since on a school's domain `/up` is the site's not-found page (WR3);
    - `php artisan route:cache` is safe: a guard-rail test checks the public host pattern with the routes compiled. But the cached routes fix the host pattern from `STAFF_HOSTS` when they are cached, while the staff-host check reads the cached config: after any change to `STAFF_HOSTS`, rebuild both (`php artisan optimize`), or a new staff address shows a site 404 and a removed one keeps the staff sign-in (W1 review M6). List staff addresses as bare host names; a scheme, port or path typed is dropped.
    - the starting content (website plan W12, N28): switching the website on loads the demo's pages, posts, events, albums and Our People, reading the photos from `website-demo/assets` beside `backend/`; a deploy that ships only `backend/` sets `WEBSITE_STARTING_PHOTOS` to a folder holding those photos before the school switches the website on, or the site starts without them (staff can add them later). A school whose website was switched on from Settings, Modules loads it from the Website start page while the website holds nothing. Only the school whose slug is `WEBSITE_STARTING_CONTENT_SCHOOL` is offered or loaded the starting content (it carries that school's name, contact email and people; WR100): set it to the pilot school's slug (in any letter case) before its website is switched on. Unset, no school gets it, and every other school's website switches on empty for its staff to fill in;
    - the public forms (website plan W11, N25): set `TRUSTED_PROXIES` to the real proxy or load balancer addresses before go-live. Left empty behind a proxy, every visitor shares the proxy's address and the forms allow 3 a minute and 20 a day for the whole platform; set to `*` on a server also reachable directly, a forged `X-Forwarded-For` beats both limits. The limit is per address across all schools, and mobile carriers put many parents behind one address (carrier NAT): if 429s for real parents show in the logs, raise the daily limit (W11 review m6). The canonical link, the sitemap, robots.txt's sitemap line and og:url are always written on the stored domain over https (WR102), but photo addresses (og:image, the page's photos) still follow the request's scheme, so behind a TLS-ending proxy with `TRUSTED_PROXIES` unset they are written `http://`;
    - the main queue worker also sends the enquiry and contact notices (the `notifications` queue): with it stopped, messages are still kept and shown on the Messages list, but no email goes out;
    - PHP's upload limits on the web server (plan N29): `upload_max_filesize 12M` (Livewire's temporary-upload limit is 12 MB; `FILES_MAX_UPLOAD_BYTES` is 10 MB by default), `post_max_size 256M` (one photo upload is up to 20 files in one request) and `max_file_uploads 20`. A form post over `post_max_size` gets the site's 413 page, as one over the forms' own 16 KB does;
    - before go-live, staff replace the starting content's demo events and vacancies, which carry the demo's 2026 dates, some already past (Sports Day 20 Nov, the PBL Showcase 27 Nov, examinations 1 Dec, vacancies to apply by 20 and 30 Nov; WR88), and check the sitemap's home address against the home page's canonical link on the real domain (WR97);
    - left from the W13 browser pass, not needed by anything: the scratch database `sms_w13` (owner `owner@w13.example`, domain `dev-school.localhost`), its public photo copies under `storage/app/website/schools/<its school id>` and `storage/app/w13-private`. Drop them when the owner no longer wants the W13 evidence;
    - search engines: `backend/public/robots.txt` is gone; a staff host answers `/robots.txt` with `Disallow: /` and its `/site/{slug}` pages carry noindex; the school's own domain answers `/robots.txt` and `/sitemap.xml` and its pages carry a canonical link. Nothing of the site is indexed until the domain is pointed.
- **School roles on any database (dev included):**
  - `php artisan migrate --database=pgsql_owner` brings the roles tables, seeds the five built-in roles in every school and links existing staff roles; after every migrate the sync (`SyncRolePermissions`) brings new permissions into every school's roles, keeping what each school left off when it saved a role;
  - `php artisan roles:sync` runs the same sync by hand and prints how many schools gained a permission (0 when nothing is new);
  - on every deploy, run the migrate (or `roles:sync`) before the new code serves requests: a role a school saves in between records the new permission as left off (ruling R29), so that release's new default does not reach that role (the tick is on the Roles screen to switch on);
  - a new module that adds permissions needs nothing more: its `roleGrants` reach the built-in roles on the next migrate, and its money pairs go in its manifest's `roleRules` (`MoneyControlsTest` fails a new approval without one).

## 5. Still open

- **Stage 1, on the critical path now (O26):** fee rules (PRD §8a), the accountant's answers (PRD §8b; letter in `docs/questions-for-accountant.md`), and who pays for SMS. The fees and accounting design drafts defaults for each, for the owner to confirm.
- **Stage 1A:** hosting provider, whether data must stay in Bhutan, the SMS provider, and when to upgrade local Postgres to 18.
- **Stage 2:** leave rules (PRD §8b). **Stage 6 (payroll; Stage 3 before the 2026-12-06 reorder):** payroll rates and one real month of payroll.
- Which school is the pilot (one is assumed; the docs don't name it).

## 6. Useful context

- The owner answers briefly, often mid-run, and may pause, resume or add scope. When they pause, tell the running subagent to stop at a clean point and write its state to its report file.
- Update the PRD, roadmap and ARCHITECTURE when scope changes; docs come before code.
- The money property test (fees B5) runs fixed seeds in `composer test`. `cd backend && composer test:nightly` runs it with random seeds (NIGHTLY=1, 10 seeds of 300 steps); a failure prints its seed, and `MoneyProperty::run(<seed>, <steps>)` repeats it exactly. `composer mutate` runs the mutation job locally (needs PCOV).
- Prototype for Task 12's look: `cd prototype && python3 -m http.server 8765 --bind 127.0.0.1`.
