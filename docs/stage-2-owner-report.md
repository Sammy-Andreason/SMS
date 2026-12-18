# Stage 2: decisions for Sam

Date: 17 December 2026. Answer by number, for example "1: C, 2: B, 9: keep, 24: change". A short "keep" means the system stays as it is now.

## 1. What Stage 2 delivered

Stage 2 gives the server everything the phone app needs. Parents, facilitators, staff and the principal can sign in, get notices (in the app, as a phone alert and by email) and see the school calendar. Facilitators take the morning roll call and period attendance in the app, offline too. Families are told when a child is absent. Parents ask for a child's leave, and staff write discipline notes. The office keeps each staff member's full record. Staff check in, ask for leave and have a leave balance. The office sees who is in each day. In the app, parents see each child's fees, payments and receipts, and send proof of an mBoB or MPay payment for accounts to confirm. Fee reminders can go by the app and email instead of SMS. The principal's app shows today's attendance, can remind facilitators who have not taken the roll call, and decides staff leave. All of it is on local `main` at commit 0aec12f2, plus a small fix after it to the app's API description (the file the app builder works from). Nothing is pushed. All 4,315 tests pass. The random money checks all passed, 500 of 500 including the 479 run last. The Flutter app itself is not built yet.

## 2. Decide first

These decisions change money, or what families are told.

**1. The amount left after a returning student's fees are put back** (the "re-issue")

- **The question.** This is a rare chain of events. Accounts cancels part of a fee by hand without naming months. The child leaves and is settled. The payment made then is voided or moved, and the child comes back. In the test example (a half-year of Nu. 84,000), putting the fees back leaves the family owing Nu. 35,000. That is what they owed before coming back. The "Away" list then offers to cancel a further Nu. 9,000 for the months away. Counted the re-issue's way, only Nu. 7,000 of those months is still owed.
- **What the system does now.** It offers Nu. 9,000 on the Away list. Accounts must press a button, and a principal approves the cancellation unless the charge was issued that same month. If the payment was moved to advance rather than voided, cancelling the Nu. 9,000 turns fees once paid into credit the family could ask to have back. That goes against the rule that paid fees are not refunded.
- **Options.**
  - A: keep it. The Away list offers Nu. 9,000, and the family ends owing Nu. 26,000.
  - B: the Away list counts it the re-issue's way and offers Nu. 7,000. The family ends owing Nu. 28,000. In the advance case this still leaves Nu. 7,000 of paid fees as credit.
  - C: the Away list offers nothing for months the re-issue already dealt with. The family owes Nu. 35,000, the same as if the child had not come back. Accounts can still cancel more by hand, with approval.
- While the child sits on the Away list, overdue reminders stop for them.
- **Recommendation: C.** It is the only option that never turns paid fees into refundable credit, and it keeps to what the principal approved.
- **Cost to change later:** low. Nothing is cancelled unless accounts presses the button. A test is named for this choice and changes with it.

**2. Fee reminders are on by default, by app and email**

- **The question.** Should schools start with overdue reminders on?
- **What the system does now.** Reminders are on and go by the app (inbox and phone alert) and email. On the first run after go-live, every family in arrears gets a notice and an email. Before this, a school with no SMS service sent nothing.
- **Options.**
  - A: keep them on.
  - B: start every school with reminders off, and accounts switches them on after checking the arrears list.
- **Recommendation: B for the pilot.** A wrong arrears figure sent to every family on day one is hard to take back.
- **Cost to change later:** a small change to the default. Notices already sent cannot be unsent.

**3. Which parent gets a fee reminder** (P25)

- **The question.** Should both parents be reminded?
- **What the system does now.** Only one guardian is reminded: the primary one, chosen as for SMS. The reminder is logged as "told" even when that guardian has no app login and no email, so nobody saw it, while the other parent may have the app. Payment proof decisions already go to every guardian.
- **Options.**
  - A: keep it.
  - B: remind every current guardian.
- **Recommendation: B.**
- **Cost to change later:** a small change. Medium cost if left as it is, because some families are never reminded.

**4. One transfer that paid for two children** (P106)

- **The question.** Should accounts be able to split one payment proof across siblings?
- **What the system does now.** Each journal number can be used for one child only. A parent who paid for two children in one mBoB transfer cannot send proof for the second, and is told to call accounts. Accounts then enters it on the web payment form, which can split a payment.
- **Options.**
  - A: keep it.
  - B: build a split at confirm. That is a money task with its own review.
- **Recommendation: A for the pilot.** If it happens often, build B.
- **Cost to change later:** medium. B adds to what is there and undoes nothing.

**5. Proof for a payment the office had already recorded** (P105, P123 to P125)

- **What the system does now.** The parent is told "already recorded" and sees the receipt and the amount recorded for that child. Three points to confirm:
  - **5a.** The accounts screen on the web still shows that proof as "rejected". Recommendation: show "already recorded" there too. It is a small change to the screen and touches no money.
  - **5b.** If that recorded payment is later voided, the parent sees a plain "rejected", with the clerk's old reason and no receipt. Recommendation: keep it. This is rare, and accounts contacts the family when it voids a payment.
  - **5c.** The system decides whether proof counts as "already recorded" from the journal number and the child. The clerk does not choose it. Recommendation: keep it.
- **Cost to change later:** low for each point.

**6. Closing a month while payment proof for it is still waiting** (P108)

- **The question.** Should the month-close checklist warn about proof still waiting?
- **What the system does now.** No warning is shown. Proof dated in a month that is then closed is recorded in the next month.
- **Options.**
  - A: keep it.
  - B: add a warning, not a block, to the close checklist. That needs its own review, because it affects the close.
- **Recommendation: B, before the first real month close.**
- **Cost to change later:** low.

## 3. Confirm what was decided for you

Each line says how the system works now. Answer "keep" or "change". A line with no tag is decided for now, confirm: a ruling was made, with its cost if wrong in the plan's table. A line marked **Open** is a review question nobody has ruled on, and the system just works the way it was built. The rulings made in planning (S1 to S59, T1 to T55, P1 to P44) are in each plan's table and are not repeated here.

### Part 1: app, attendance and discipline

7. **Children who have left** (S150, S176, S261, with P60). A parent keeps the school in the app only while a linked child is still at the school. A leaver's attendance, leave and discipline are hidden from the parent. Their fees stay visible and payable. Between academic years, the children list is empty until the child is enrolled for the new year.
8. **One email per parent** (S151). A father and a mother cannot share one email address, so a family with one email records only one parent.
9. **Late roll calls** (S160, S260). A first roll call sent very late is accepted without review if its month is not finalised. If the month is finalised, the roll call is refused and the phone keeps it. The app will need a way to clear such rows.
10. **Old notices after a custody change** (S170). A guardian can still read earlier notices about a child for up to 90 days after their link to that child ends, if they still have another child at the school.
11. **Discipline notes** (S218). Any facilitator may write a note about any student. The system does not yet record who teaches whom.
12. **Accepted leave and roll calls** (S240, S262, S273). Accepting a child's leave turns that day's "absent" into "leave". A "present" tapped before the acceptance loses to the leave in a roll call taken later, but stands in one already saved.
13. **Late changes to attendance** (B7-m2). Only the principal and the school admin decide held attendance changes, not class facilitators.
14. **The class list on the phone** (S169, S266). The phone shows today's class list, even for an earlier day.
15. **Offline roll call when a class changes hands** (S268, T220, Phase D question 5). The class can pass to someone else before the phone syncs: a new class facilitator is named, or the facilitator is put on leave for that day. Then the offline roll call is refused, and the principal must take it again. A facilitator on approved leave who comes in anyway must check in first to get their class back.
16. **Whole-year reports** (S207, S269). A facilitator sees a student's attendance for the whole year, including months spent in another section.
17. **A second absence alert** (S188). After a "present after all" message, a later absence the same day sends a fresh alert.

Technical, no action unless you object: S203 (the principal and school admin also hold the "own sections" report permission), S230 (a parent asking about a child not theirs gets "not found") and S249 (a small shared helper on the core section record).

### Part 2: staff record, leave and staff days

18. **Support staff and private details** (T91). Platform support no longer sees staff ID card (CID) numbers, bank details or documents. Only the school admin does.
19. **Adding a staff document** (T94). It needs both the private-details permission and the staff-list permission. **Open** part: should the Roles screen tick the second permission automatically when the first is ticked?
20. **Contract and probation reminders** (HANDOFF 3). These go only to principals, and only in the app inbox. Should the school admin be told too?
21. **Back-dating a position or bank account** (HANDOFF 4). Any past date is allowed, and a change on a date that already has an entry replaces that entry. Decide before payroll (Stage 6) reads this history. Recommendation: refuse dates before the latest entry.
22. **Changing a more senior person's record** (HANDOFF 5). Staff cannot change the bank account of someone whose role is above theirs. Should the same rule cover the CID, documents and position?
23. **Imports and test data** (T62). When nobody is signed in, saving a staff member skips the CID permission check.
24. **Maternity leave in the school break** (T167). Leave counted in calendar days is accepted even when it falls wholly in the break.
25. **Leave is outside the money controls** (T160), because leave days are not money.
26. **A half day of leave** (T184) shows as a whole day of leave on the staff board.
27. **Sick leave over the year end** (HANDOFF 10). **Open.** Days at the end of December cannot be recorded against the old year once it has closed. Should the office have a few weeks to record them?
28. **The school admin's own balance** (HANDOFF 11). **Open.** The school admin can adjust their own leave balance. Their name and note are kept on the change.
29. **When only one person can approve leave** (HANDOFF 12). **Open.** Nobody approves their own leave, so that person's request waits for ever. Recommendation: refuse the request with a clear message.
30. **Staff who leave and come back** (HANDOFF 13). **Open.** Someone who returns after a year or more gets their old leave carried forward, up to the limit, plus a full grant for the year they return. Should they start from zero instead?
31. **Working on an approved leave day** (HANDOFF 14). **Open.** The day shows as present, but the leave days stay used. The office adds them back by hand.
32. **A late decision costs carried-over days** (T19). **Open.** A request still waiting at the year end, then rejected or cancelled, loses its days. They do not carry over.
33. **Marks on an approved leave day** (T216, T217). The office cannot mark someone absent or on leave on a day of approved leave, half days included. It can only mark them present.
34. **Undoing a mark** (Phase D question 2). **Open.** There is no "Clear" button to put a day back to "not marked".
35. **Past days on the staff board** (Phase D question 3). **Open.** Archived staff disappear from every earlier day. The office can change any past day for current staff, however long ago.
36. **When the principal is also away** (Phase D question 4). **Open.** A class whose facilitator is on leave still goes to the principal, even if the principal is on leave too.
37. **A facilitator marked absent** (Phase D question 6). **Open.** They keep their class. Only leave hands the class over.
38. **Support and leave types** (Phase D question 7). **Open.** Support staff under a grant see the staff board, including the kind of leave, such as medical or maternity.
39. **Old decisions after someone leaves** (T224). A leave decision by someone later archived shows "The office" as the decider.
40. **A limit on leave actions** (T225). Check-in, asking for leave and cancelling allow 30 actions a minute per person.
41. **Records of who opened what** (T92, T93). Each download of a staff document is recorded, but viewing a full CID number is not. Contract reminders go out from 07:00 onwards.

### Part 3: fees in the app and the principal's app

42. **Reminders while proof waits** (P104). No overdue reminder is sent while proof for that child waits. False proof pauses reminders until it is rejected.
43. **A payment shared between children** (P107). A parent linked to only one of the children sees only their own child's part.
44. **Another guardian confirming proof** (P99). A clerk who is the child's other guardian may confirm proof their spouse sent.
45. **A journal number used for another account** (N1). **Open.** The web payment form only warns, while confirming proof refuses.
46. **Voided payments after confirmed proof** (P23). If a payment from confirmed proof is voided later, nobody is told automatically. Accounts tells the family.
47. **Download links** (P50). A file link that has been altered is now always refused as "not allowed".
48. **Staff in today's view** (P144). The principal's "today" view shows staff only to roles that can also see staff attendance.
49. **Days that are not school days** (P129). On such a day, "today" still lists staff check-ins and office marks.
50. **Opening one's own leave request** (P134). A person who decides leave can open their own request by its id in the app. They cannot decide it.
51. **Reminding a stand-in** (P146, Phase G M3). **Open.** A facilitator is reminded about the roll call and then goes on leave that day. Should the person standing in get a reminder too? Now they do not.
52. **Reason for rejecting leave** (P147). In the app and on the web it must not be blank, and it can be at most 500 characters.
53. **The approvals link** (P120). The principal's app gives the approvals link even to someone who cannot open the page. The page then refuses them.
54. **Technical, for the app builder** (P140, P141, P142). The leave approval addresses carry the request's id in the query or the body, not in the path. One limit was added to Part 2's shared code. Confirm before the app is built.

## 4. Before go-live

These are not decisions. They are jobs to do with the real servers, accounts and sample files. Say "drop" against any you do not want.

55. **Phone alerts (Google's Firebase service).** Retry when it is briefly down, and set a time limit on each call (S172). Check its "phone no longer registered" answer against the real project.
56. **Server address and proxy.** `APP_URL` and the trusted proxy addresses must be right, or every download link fails (P50).
57. **Limits on how fast the app can send.** Add a general limit for the app's requests (O26; only the leave actions have one, T225). Limit how fast proof can be sent (P103), and cap waiting proof at about five per child (Phase F review minor 8).
58. **mBoB and MPay references.** Check their real formats. A reference with letters (FT77290415) does not match a digits-only journal number (N2).
59. **Uploads.** Harden screenshot uploads using real sample files (P15). Delete the temporary copy of an uploaded CID scan after saving, and keep that temporary folder private (Phase P M8). Tidy the unused screenshot record left by a rare double send (P101).
60. **Speed at real size.**
    - The first attendance download is not split into pages: about 2 MB at a large school (S245).
    - Each leave list row runs several lookups (Phase G M6).
    - Each section runs extra lookups to find who takes its roll call (T211, T222).
    - An index on the notices table needs changing before real volume (S173).
61. **Housekeeping.** Remove phone records unused for about a year (S175). Handle time zones on attendance times sent by phones, and very old dates (S243).

## 5. Built after your "Go" (2026-12-18)

All 12 changes you agreed to are built, reviewed and on local `main`.

**Fees**
- D1, option C. Fees once paid never turn into refundable credit through the "student away" list, in any order of steps. Money moved to advance counts as paid while the school still holds it.
- D6. The month close warns about payment proof still waiting.
- D2. Reminders start off.
- D3. App reminders go to every current guardian.
- D5a. The web claims screen shows "Already recorded". Its tab now reads "Not matched or already recorded".
- D51. The roll-call stand-in is reminded too.

**Leave**
- D29. Leave nobody else can approve is refused. Only approvers who can sign in count.
- D27. There are 30 days to record days against the old leave year. During those days, the current year's page shows a hint.
- D30. Staff back after a year or more start with nothing carried. Restoring them shows a warning first.
- D38. Support sees "on leave" without the type. Support also no longer has the leave balance screens or "Grant now", which keeps leave types private.

**Worth knowing, with no change made**
- **Re-issue order.** Accounts must re-issue a returning student's fee before settling their months away. Until then, the month close stays held.
- **Months owed after a voided payment.** If a payment was voided, months away that the family truly owes are never offered again once the fee is re-issued. Accounts must cancel them by hand.
- **Overdue reminders resume.** For a student still partly owed after a re-issue, overdue reminders start again.
- **Refunds later undone.** If a paid refund is later voided, or an advance used on another charge is later cancelled, months already settled stay settled. The family keeps money the school had already agreed to give back.
- **"Told" may mean nobody saw it.** A child counts as "told" even when no guardian has the app or an email.
- **One-principal schools.** The stand-in reminder (D51) does nothing there: the stand-in is the principal, and the principal is the one pressing Remind.
- **Approvers need a login.** Staff cannot ask for leave until at least one other approver can sign in.
- **Late in the leave year.** Someone restored late in a leave year gets that year's full leave.
- **Late sick days.** These count as hand corrections, not leave taken. Fine until payroll reads leave.
- **Old reminder settings.** A school that already saved its reminder settings keeps reminders on.

## 6. Not yet done

- **Pushing to GitHub is yours.** Everything is on local `main` only.
- Check-in and asking for leave have no screen until the phone app exists (T39), so they cannot be tried in a browser yet.
- Part 2's plan still has an empty "rulings made during the build" table. Its rulings are in the working records and in HANDOFF.
