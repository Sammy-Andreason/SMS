# Fees and approvals for the pilot school: design

**Status:** Draft v2, after Fable's review, 15 December 2026. For the owner. v2 folds in what the plan found when the design met the code (the plan's notes N1 to N14) and the findings of Fable's technical review (C1, I1 to I12); the plan `docs/superpowers/plans/2026-12-15-pilot-school-fees.md` holds the detail and the rulings R13 to R50.
**Sources:** the accountant's answers (`docs/accountant-answers-2026-12-15.md`), the school's "2026 School Fee Structure and Payment Information" (four pages, signed by the principal on 7 November 2025), and the owner's notes of 15 December.
**Builds on:** `docs/superpowers/specs/2026-11-15-fees-and-accounting-design.md` (called "the fees design" below). Rule numbers D1 to D53 and recipes P1 to P19 are from there (P18 and P19 are the ledger's manual and opening journals), so the recipes added here are P20 to P25.

## 1. Why

The pilot school's own rules differ from the system's starting rules in five places. Each is a rule about money, so none can be met with test data or settings alone.

| # | The school's rule | The system today |
|---|---|---|
| 1 | The principal approves bills up to Nu. 50,000. Above that, a director of the foundation approves. | One limit. Above it the principal approves; nobody is above the principal. |
| 2 | Each student pays a refundable security deposit of Nu. 12,500. It is returned at graduation, less damages or unpaid fees. | An account for deposits exists. Nothing takes, holds per student, or returns a deposit. |
| 3 | Parents may pay quarterly (four payments of Nu. 37,500). | Monthly, half-yearly and annual only. |
| 4 | 5% off the year if it is paid in full in March. 5% off for a second child, 10% for a third. The two add up: 10% and 15% of the full fee. | A plan discount applies whenever the parent pays. A second discount is taken off the already reduced fee, so a second child paying in full is charged Nu. 1,35,375, not Nu. 1,35,000. |
| 5 | A student who leaves pays for the whole term they leave in. | A leaver pays up to the month of leaving (D22). |

Every change is off by default. A school that sets nothing keeps exactly today's behaviour, and the existing tests keep their meaning.

## 2. Out of scope

- Enrichment fees by remaining days and the 70% payout to facilitators (Stage 5).
- Provident fund at two rates, health contribution, salary tax (Stage 6).
- A fixed asset register and automatic depreciation (later list).
- The parent app's fees screens (Stage 2 part 3, being built in another branch). This design adds no API.
- Automatic detection of siblings. The office grants a Sibling concession by hand, as today (D12), after seeing the family's proof.
- An admissions flow that takes the admission fee before a child is enrolled.

## 3. Feature B1: a second approver above the principal (Payables)

### 3.1 Rule

Two limits, both money settings (who may move the second is narrowed below):

- `payables.bill.approval_limit` (exists, default Nu. 10,000): at or below it, the accountant's submit is the approval.
- `payables.bill.principal_limit` (new, money, nullable, default not set): above `approval_limit` and at or below this, the principal's tier approves. Above it, only a holder of the new permission `payables.bill.approve_high` may approve or reject.

With `principal_limit` not set, there is one tier, as today.

`principal_limit` must be above `approval_limit` when both are set (refused on save).

**Who may move it.** The built-in principal may save money settings, so a plain setting would let him raise or remove the limit above himself and then approve. Therefore: raising or removing `principal_limit` needs `payables.bill.approve_high`; lowering it is free to whoever may save money settings; setting it for the first time (from not set) is too, provided a live holder of the high permission exists (3.3). (Ruling R49.)

`SaveSetting` checks a value against its own rules only, so these refusals need a small, named Platform change: a module may register a guard for its settings, called by every save under the settings lock; and the Money settings page learns a money setting that may be empty. (R14.)

### 3.2 Data

- `bills.approval_tier`: enum `standard` or `high`, set by `SubmitBill` under the same settings lock as today, default `standard`. It cannot change after a decision: the bills table already freezes every column of a decided bill (the approvable trigger's `decides` list cannot be declared a second time, so the column is not added there; R13). Existing rows are `standard`. A bill of the high tier always waits, whatever the approval limit holds.
- `Bill::approvalRule()` returns the high permission when the tier is `high` (the same pattern as `FeeAdjustmentRequest`, whose rule reads its own kind). `ApprovalGuard` is not changed.
- The "a maker who last changed the limit gets no automatic approval" rule applies to both settings.

### 3.3 Who holds the permission

`payables.bill.approve_high` is granted to **no built-in role**. A school that sets `principal_limit` creates a custom role (the roles screen already allows this), for example "Director", gives it this permission, and adds each director as a staff record with that role and an email. The role also needs `payables.report.view`, which opens the bill page. Directors sign in with an emailed code like everyone else. (R50.)

Saving `principal_limit` is refused while no live staff member holds `payables.bill.approve_high` (otherwise bills above it could never be approved).

**Either** holder may approve; one decision settles the bill. (Ruling R1.)

### 3.4 Where the tier shows

- `Bill::scopeAwaitingDecisionBy` and `BillApprovals::waiting` filter by the tier the user may decide. A second inbox queue, "Bills above the principal's limit", lists `high` bills for holders of the high permission. `Bill` is the one model that feeds two queues; the guard rails pin that exception by name, and sign in a custom-role decider for a permission no built-in role holds. (R15, R16.)
- A principal sees `high` bills in the bills list (status "waiting for a director") but has no approve or reject button.
- `VoidBill` of an approved bill and `ConfirmOpeningBill` ask for the permission of the bill's tier. An opening bill above `principal_limit` is confirmed by a high approver. Every door on the way takes either tier's permission and then asks the tier's own: the first check of `VoidBill` and of `ConfirmOpeningBill`, the bill page's photo, and the row actions of the approvals list.
- The bill page and the payment voucher name who approved, as today.

### 3.5 Pilot test data

The pilot's `approval_limit` returns to the default Nu. 10,000 and `principal_limit` is Nu. 50,000 (the test data round set `approval_limit` to 50,000 before this tier existed). A "Director" role (holding `payables.bill.approve_high` and `payables.report.view`, not `payables.bill.approve`) and one invented director are seeded; the demo's Nu. 64,800 book order is approved by the director, the repairs and audit bills by the principal.

## 4. Feature B2: the security deposit (Fees)

### 4.1 Rule

- A deposit is the family's money held by the school. It is a liability from the day it is received until it is returned or used. It is never income when received.
- `fees.deposit.amount` (new setting, money, nullable, default not set) is the school's standard deposit. It only pre-fills the form and drives the "no deposit yet" list. It is not billed: no charge, no reminder, nothing in fees owed.
- The accountant records a deposit received on the student's fees tab (amount, date, method, money account, bank journal number with the same duplicate check as fee payments). The parent gets a deposit receipt, numbered `DEP-<financial year>-000001` from its own gapless counter.
- Deposits already held on the switch-over day are entered per student as opening deposits (screen and the opening import), like opening arrears.
- When a student leaves or graduates, the accountant requests a release of the deposit, in up to three parts that add up to no more than what is held:
  - **refund** to the family (paid by transfer, cheque or cash);
  - **kept for damages** (becomes income);
  - **used for unpaid fees**: on approval this becomes a fee payment of a new method, "From the security deposit", into no money account, numbered from the `DEP-` counter, as an opening credit is a payment of method `opening`. Advance is not a balance but what payment lines hold, so only a payment can carry it; the existing `ApplyAdvance` then settles what is owed. That payment is left out of the collection reports and cannot be voided on its own. (R19, R20.) The fees part may not exceed what the student owes when the release is asked. (R27.)
- A release is approved by the principal (`fees.deposit.approve`), never by its maker. A refund part posts when it is marked paid, as fee refunds do. The other two parts post on approval. A release may be asked at any time, one waiting per student. (R36.)
- A release not yet paid is voided by the accountant. A paid one is voided as fee payments are (D20): the accountant on the day it was marked paid, only the principal after. (R37.) Changed in the build: an approved release is voided by the accountant only on the day it was decided (C-8), and a paid one only when it was both decided and marked paid that day (C-15); otherwise only the principal.
- A deposit received may be voided (the accountant on the day, the principal after, as fee payments, D20), unless a release has used it.

### 4.2 Data

- `fee_deposits` (Fact, insert-only with void columns): `student_id`, `kind` (`received`, `opening`), `amount`, `received_on`, `entry_date`, `method`, `deposit_account_id` (null only for `opening`), `bank_ref`, `bank_ref_key`, `receipt_no`, `recorded_by_user_id`, void columns. One journal number may not be on two standing deposits of the same student into one account (the unique index carries the student). The same number on a fee receipt, or on another student's deposit, is refused unless the accountant ticks "the same transfer": families pay the fees and the deposit, and siblings' deposits, in one transfer. The fee payment form has the same tick against a deposit. (R22.)
- `fee_deposit_releases` (Master, approvable, voidable): `student_id`, `refund_amount`, `damages_amount`, `fees_amount`, `reason`, `status` (`requested`, `approved`, `rejected`, `paid`, `void`), the approvable columns, and for the refund part `paid_on`, `method`, `paid_from_account_id`, `reference`, `refund_no` (the existing `RF-` counter), `paid_at`, and the fee payment made for the fees part. A trigger refuses a release that would take a student's deposit below nothing. From approval on, nothing of a release changes but its marking paid and its void.
- Ledger account 2400 becomes a **Student control account** named "Security deposits held", with mapping key `fees.deposit`. A second mapping `fees.deposit_kept` points at a new income account of its own, 4295 "Deposits kept for damages". (Not 4090: that is a fee head's income account, and the report that ties fee income to the books would show every kept deposit as a difference. Not 4290 Sundry income: a mapping whose account already has entries cannot be moved. R46.)
  - The standard chart template changes for new schools.
  - A data migration changes 2400 in each existing school where it has no journal lines (type, control flag and party kind can only change then) and adds the two mappings. A school whose 2400 already has lines is left alone and reported. Reversing those lines does not help (a reversal adds lines, and the database refuses the change while any exist), so such a school gets a separate deposits account, the first free code of 2410 to 2499, through the command `ledger:security-deposits --school=<slug>` when it starts taking deposits. (R24. The pilot's 2400 opens at nothing in the test data, so it is converted.) The migration lives in the Ledger module, whose tables these are.
- Posting recipes, each with a worked example and a generator operation:

| | Event | Debit | Credit |
|---|---|---|---|
| P20 | Deposit refund paid | Security deposits held (student) | Bank or cash |
| P21 | Deposit kept for damages | Security deposits held (student) | Deposits kept for damages |
| P22 | Deposit used for fees | Security deposits held (student) | Fees received in advance (student) |
| P24 | Deposit received | Bank or cash | Security deposits held (student) |
| P25 | Opening deposit | Opening balance equity | Security deposits held (student) |

(P23 is the plan discount, section 6.1.)

Voids reverse through the Poster. A paid release that kept damages has two journals under one source, so each is reversed under its own event (refund voided, damages voided). When a release is approved, the `DEP-` number is taken before any journal is posted, the same order as a deposit received; a release's void locks the months of all its reversals in one pass, in date order, before it takes a journal number.

### 4.3 Checks

- A third `PerStudentTie` in `FeesSubledgerChecks`: the deposits held per student (received and opening, less releases posted) equal 2400 per student. `ledger:verify` runs it nightly. The tie is added only in a school that has the `fees.deposit` mapping; in one without, the check reports a finding only if a deposit exists.
- Month close: a release dated in the month still waiting for approval is a warning, like refunds.
- The opening check counts opening deposits on 2400, as it counts opening arrears and credits.
- The money property test gains the operations: take a deposit, void it, request, approve, reject, pay and void a release.

### 4.4 Screens and reports

- Student fees tab: "Deposit held: Nu. ..." beside owed, overdue and advance; buttons "Record deposit" and "Release deposit" by permission; the deposit's history.
- Report "Security deposits held": per student, tied to the ledger; a filter "no deposit yet" when the school has a standard amount.
- Approvals inbox: a "Deposit releases" queue for the principal.
- Permissions: `fees.deposit.record` (accountant), `fees.deposit.approve` (principal), added to the maker and approver pairs.

## 5. Feature F1: the quarterly plan

- `FeePlan` gains `quarterly`: four instalments of three fee months. One migration replaces the plan check on the three tables that hold a plan.
- The standard template gets `quarterly => [4, 3]` with no discount. By default each instalment is issued on the 1st and due on the 10th of its first month, like the others.
- **A year already in use.** Today a fee calendar cannot gain rows once any row is used. A new Action, `AddPlanToCalendar`, adds the rows of a plan that has none to an existing calendar, It is offered on the Calendar screen. It adds no schedule term: a published version cannot gain rows, and a plan with no term already has a rate of nothing; the next schedule draft carries a term for every plan. (R25.)
- **No silent gap.** `SetFeePlan` and `SetPlanForMany` refuse a plan that has no instalment rows in the student's year, and a fee enrolment is refused when the school's default plan has none. Today such a student would simply never be billed. (R41.)
- The school's own dates are data: the pilot moves the quarterly issue days to 1 March, 1 April, 1 July and 1 October as printed, and the half-yearly second instalment to 1 July, with `SaveInstalment`. An instalment may be issued before the months it covers.
- Every screen, report and PDF that lists plans shows four. `fees.default_plan` accepts `quarterly`.

## 6. Feature F2: discounts as the school gives them

### 6.1 A plan discount that must be earned

A schedule's plan term gains `pay_by_days` (whole days, nullable).

- **Not set (today's behaviour, unchanged):** the discount is taken when the charge is issued and is part of its amount.
- **Set:** the instalment is issued at the **full** price. The discount is given later, as an adjustment of a new kind `plan_discount` (the kind check is replaced on the two tables that hold an adjustment kind; the check that ties a concession id to the kind `concession` already allows it), at the moment the charge becomes fully paid net of that discount, provided the money was received on or before the issue day plus `pay_by_days`.
  - "Fully paid net" means: allocations in force on the charge, from money received in time, are at least the charge less its concessions less the discount, and the discount still fits within the charge.
  - The offer (amount, rate and last day) is written on the charge when it is issued and never changes. (R29.) No offer is written when the charge less its concessions is at or below the offer, for example under a 95% to 100% scholarship: such a charge earns no discount. (R43.)
  - Money received in time is never placed on the charge beyond its net price while the offer is open; the rest is held in advance. Otherwise a parent who pays the full Nu. 1,50,000 in March would settle the charge in full and leave no room for the discount. (R28.) When several held amounts are applied in one pass, the in-time money already placed is carried from one to the next, and a charge whose in-time money has reached the net price is closed for the rest of the pass.
  - The four conditions live in one pure class under `Fees\Calculation`, so mutation testing covers them.
  - Money counts by the day it was received, not the day it was applied. So the November confirmation fee, held in advance and applied on 1 March, counts.
  - The check runs wherever allocations are written: `RecordPayment` and `ApplyAdvance`. The discount amount is the plan rate on the full instalment (rounded half-up to the ngultrum).
  - If a payment that earned the discount is voided, or its allocation released, and the charge is no longer fully paid net with in-time money, the discount adjustment is reversed and the charge is owed in full again. The reversal needs no permission of its own (the void's is the check, R30) and is never dated before the discount it reverses.
  - A cancellation or a write-off on the charge ends its offer: a discount already given is reversed first and is not given again on the part kept. This covers a leaver, months away, and a correction to a cheaper class. (R31.) Changed in the build: a write-off asked while money was owed and found stale because the family paid in time meanwhile is refused, and the discount stays (C-17, overturning R185); a leaver who paid in time keeps the discount (C-14, R182, R198).
  - The discount is given on the received-on date the clerk typed, with no approver. A report, "Plan discounts given", lists each discount with the payment's received-on day, the day it was entered and who entered it, and flags those entered after the last day. (R48.)
  - After the last day, nothing happens by itself: the charge stays at full price.
- Recipe **P23, plan discount given:** debit Fee concessions and scholarships (the head's concession account), credit Fees receivable (student). It reuses the adjustment journal that P3 to P5 share. In reports it counts with concessions; on the statement it is its own row. (R33.)
- The student's statement and the fees tab say, while it can still be earned: "Pay Nu. 1,42,500 by 31 March to get the 5% discount." The amount includes any older dues, which the allocator pays first.
- Pilot: annual plan 5% with `pay_by_days` 30 (through 31 March; ruling R4). Quarterly and half-yearly have no discount.

### 6.2 Sibling and lump-sum discounts add up

Because a pay-by charge is issued at full price, a percentage concession on it is already worked out on the full fee. A second child: Nu. 1,50,000 less 5% sibling (7,500) less 5% lump sum (7,500) is Nu. 1,35,000. A third child: less 10% (15,000) less 5% (7,500) is Nu. 1,27,500. Both match the school's document.

For a plan discount without `pay_by_days` (taken at issue), concessions keep today's base, the reduced amount, so nothing changes for existing schools.

The discount and the concessions together can never exceed the charge (the existing cap on adjustments in force holds).

## 7. Feature F3: a leaver pays the whole term

- New setting `fees.leaver.charged_through`: `month` (default, today's D22) or `half_year`.
- With `half_year`, a leaver is charged through the last month of the half-year instalment period they leave in. The school's "term" in money is half the annual fee: the half-yearly instalment rows of the year define the two periods. Months after that are cancelled as today. Billing also continues through that month, for every plan head of the enrolment (tuition, hostel, mess, transport): a monthly payer who leaves in April is still issued May to August. (R34.) A leaving day that no half-yearly row holds is charged by the month rule. (R35.)
- One small function, `LeaverSettlement::chargedThrough(leftOn, …)`, holds the lookup; `LeaverSettlement`, `LeaverCharges`, `SettleLeaver`, `SettleAwayMonths` and `ReissueCancelledMonths` use it in place of "the month of leaving", and so do dues generation (`DuesInputs`, which feeds `ExpectedCharges`) and the leavers worklist (`NeedsAttention`).
- Built last. The other session has uncommitted edits in `LeaverSettlement` and `CancelCharge` on main. Each task that touches those files (the discount's taking back, and both leaver tasks) first checks whether main has committed changes to them: if so, main is merged into the branch first; if not, the task goes on and lists the files it touched as ones that will conflict with main. Uncommitted work is never copied.

## 8. Order of building

1. B1, the second approver (Payables only).
2. B2, the security deposit (Fees; new tables and recipes).
3. F1, the quarterly plan.
4. F2, the discounts.
5. F3, the leaver rule.

One builder at a time: B1 and B2 both change `lang/en.json`, the money property operations and the count of approver pairs in `MoneyControlsTest`, so they may not be built side by side (CLAUDE.md rule 5). Every task that posts money or changes amounts or approvals gets its own review and one fix round. The whole plan counts as one phase: the serial run, the seed sweeps, mutation testing and one whole-plan Fable review with one fix wave run once, at the end, then simplify, and simplify once more after the browser fixes (owner, 15 December; R47).

## 9. Rulings made for the owner to confirm

| | Ruling | Why | Cost if wrong |
|---|---|---|---|
| R1 | Either director may approve a bill above the principal's limit; one decision settles it. | The approvals mechanism holds one decision per document. | **Not cheap.** The accountant wrote "Finance Director, YDF and Executive Director, YDF". If both must sign, approvals need a second decision per document: new columns, trigger changes and screens, with their own review. |
| R2 | The second tier covers supplier bills only. Refunds, write-offs, concessions, budgets and journals stay with the principal. | Her answer was to the question about expenses and payments. | Medium for each further document type; the bill work shows the pattern. |
| R3 | The accountant still approves alone at or below Nu. 10,000. | She did not say who approves small bills. | A setting. |
| R4 | The lump-sum discount is earned by paying through 31 March (`pay_by_days` 30). | The document says both "in 1st March" and "during March 2026". | Data: one number in the schedule. |
| R5 | "Term" for a leaver means the half-year (fee months 1 to 6, 7 to 12). | The school has two terms and two half-yearly payments; the system has no term dates. | Small: the lookup is in one function. |
| R6 | The monthly plan stays available. | She answered "Monthly"; the document lists annual, half-yearly and quarterly. | None; the school simply does not offer it. |
| R7 | Quarterly dates as printed, 1 April included. | It may be a typing mistake, but dates are data the school can move. | Data. |
| R8 | The deposit is not billed; the system lists who has not paid it. | It is not income and must not appear as fees owed. | Medium if the school wants reminders for it. |
| R9 | A deposit release is proposed by the accountant and approved by the principal. | Same as refunds. | A permission change. |
| R10 | Deposit kept for damages goes to an income account of its own, 4295 "Deposits kept for damages" (v2; was Miscellaneous fee income). | No account for it was named; a fee head's account would break the fee income check. | A mapping, until the first release posts; after that a reclassifying journal. |
| R11 | The confirmation fee is recorded as a fee payment in advance, not as a fee of its own. It is not refunded if the family withdraws (a refund needs the principal anyway). | The document calls it an advance against Spring tuition. | None in code. |
| R12 | Sibling discounts stay manual, with the principal's approval. | The school asks for proof of family. | Medium to automate. |

The rulings made in planning and after the review, R13 to R50, are in the plan's ledger with their costs. Those an owner or accountant is most likely to question: R22 (the "same transfer" tick), R31 (a cancellation or a class correction ends the discount), R32 (late money blocks the discount until released), R33 (lump-sum discounts in the scholarships account), R34 (every plan head billed through the half-year), R37 (who voids a paid release), R48 (no approver for a discount), R49 (who may raise the principal's limit).

## 10. Questions still with the accountant

1. Do both directors sign above Nu. 50,000, or is one enough? (R1)
2. Who approves bills below Nu. 50,000 that the accountant enters: every one by the principal, or small ones by the accountant alone? (R3)
3. Is 1 April for the second quarterly payment correct? (R7)
4. Is the lump-sum discount lost on 2 March or on 1 April? (R4)
5. What is taken from a deposit, and who decides? (R9, R10)
6. How many deposits does the school hold today, and can she list them per student? (opening deposits)
7. Do parents pay monthly at all? (R6)
8. When a student leaves mid-term, is the whole half-year charged for hostel, mess and transport too, or for tuition only? (R34)
9. Does a family that earned the 5% keep it on the months kept when the child leaves or moves class? (R31)
10. Should lump-sum discounts show apart from scholarships in the accounts? (R33)
