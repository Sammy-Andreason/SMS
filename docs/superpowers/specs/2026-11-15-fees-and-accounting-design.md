# Fees, the Ledger and Accounting — Design

**Status:** Draft v1, 2026-11-15. **Not approved.** Written for the owner to review and confirm before any plan or code (owner decision O26; standing rule: docs before code).
**Stage:** Stage 1's second plan (`docs/ROADMAP.md` v3). It follows the foundation plan.
**Inputs:** `docs/PRD.md` §5, §7.2, §7.10, §8a, §8b, §11; `docs/ROADMAP.md` Stage 1; `docs/ARCHITECTURE.md` v1 (binding; where this design departs from it, §2.3 lists the change as a proposed amendment); the pilot school's 2027 admission undertaking (`docs/admission/`); the code as it stands after Task 14.

**How to read it.**
- Every rule the owner or the school's accountant has not decided is drafted with a default. Each is numbered **D1, D2, …** and listed once in §13 under the heading **DEFAULT — owner to confirm**. The body refers to them as "(D7)". Nothing marked this way is built until it is confirmed or corrected.
- Every default is **data** (a setting, a schedule row, a template row), so correcting one is a change of data, not of schema, unless §13 says otherwise.
- **(verify at build)** means a framework or library behaviour not yet checked against current documentation.
- No tax rate, deduction rate or statutory figure appears in this document or will appear in code (ARCHITECTURE, opening note). The only amounts written here are fee prices and limits the owner gave or is asked to confirm.

---

## 1. Scope

### 1.1 In scope

| Part | What it delivers | PRD |
|------|------------------|-----|
| Fees | Fee heads, a fee schedule per academic year, fee plans per enrolment, generated dues, concessions, payments recorded by accounts staff on the staff web (mBoB/MPay journal number with duplicate check, bank transfer, cheque, cash), receipts, refunds, write-offs, SMS overdue reminders, fee status and fee reports | §7.2 |
| Ledger core | Chart of accounts from a standard school template, financial year and monthly periods, balanced double-entry journals, manual journals, correction by reversing entry only, bank and cash accounts, opening balances, trial balance, general ledger | §7.10 |
| Payables | Suppliers, bills with a photo, payments out by transfer, cheque or cash, principal approval above a set amount, petty cash float, amounts owed | §7.10 |
| Banking | Bank account details, transfers between accounts, statement import, matching and reconciliation | §7.10 |
| Reports and close | Income and expenditure, balance sheet, cash flow, budget against actual, fee income tied to the ledger, month close and logged reopening, Excel and PDF export | §7.10 |
| Platform pieces arriving at first use | `school_settings`, `school_modules`, `Money`, `document_counters`, `files`, approvals, `Notifier` with SMS metering, `report_runs`, `ForEachSchool`, mutation testing | ARCHITECTURE §13 |

### 1.2 Not in scope

| Item | Where it goes | What this design leaves ready for it |
|------|---------------|--------------------------------------|
| Parent payment proof in the app, the verification queue, push reminders | Stage 2 | A confirmed claim calls the same `RecordPayment` Action (§3.6). The duplicate check is a database index, so it covers claims without change. |
| Payroll | Stage 3 | `Poster` accepts `party_kind = staff`. The chart template already holds the salary expense and payroll payable accounts and reserves their mapping keys (§3.11). Bank matching works on journal lines whatever their source, so payroll payments join it with no schema change. |
| Enrichment program fees | Stage 5 | The `ChargeCreator` contract (§4.2) and the rule for part months (D32). |
| Admissions fees on application | Stage 5 | `ChargeCreator`. |
| Fixed asset register and depreciation | Later (PRD §9) | Asset accounts exist in the template; depreciation is a manual journal (D48). |
| Automatic late fees | Not planned (D24) | A late fee can be added by hand as an ad hoc charge. |
| Direct mBoB/MPay integration, tax filing, multi-currency, consolidated reports across schools | PRD §3, ARCHITECTURE §15 | — |
| The mobile API for fees | Stage 2 | Actions are the only write path, so API controllers are thin additions. |

### 1.3 Order inside the plan

Fees are built first and used first. The ledger is built **before** fees but **without screens**, so the very first charge and the very first payment post a correct journal. The accounting screens (chart, journals, bills, bank, reports, close) come after fees are in use. §12 has the task order.

One small screen from the ledger is needed on day one of fees: **Books setup** (financial year, apply the chart template, name the bank and cash accounts). Without it there is no account to receive money into.

---

## 2. Modules and boundaries

### 2.1 Who owns what

ARCHITECTURE §1.2 already names the modules. "Accounting" is three modules, not one.

| Module | Tier | Depends on | Owns |
|--------|------|------------|------|
| `Platform` (additions) | kernel | — | `Money`, `Numbering`, `Settings` (`school_settings`, `school_modules`), `Files`, `Approvals` (the macro, rule and guard), `Notifications` (`Notifier`, deliveries, SMS metering), `Reporting` (`report_runs`, PDF and Excel writers), `ForEachSchool` |
| `Ledger` | feature | Platform | Accounts, mappings, the chart template, financial years and periods, journals and lines, manual journal drafts, budgets, period close, `ledger:verify`, the ledger reports |
| `Fees` | feature | Platform, School, People, `Ledger\Contracts` | Fee heads, schedule, calendar, the fee side of an enrolment, charges, adjustments, concessions, payments, allocations, receipts, refunds, reminders, fee reports |
| `Payables` | feature | Platform, `Ledger\Contracts` | Suppliers, bills, bill payments, petty cash vouchers, payables reports |
| `Banking` | feature | Platform, `Ledger\Contracts` | Bank account details, transfers, bank adjustments, statements, matches, reconciliations |

Rules:
- `Ledger` knows nothing about fees, suppliers or banks. It sees accounts, parties (a kind and an id) and source keys.
- `Fees`, `Payables` and `Banking` never import each other. They meet only in the ledger.
- **Money accounts are ledger accounts.** A bank account, the cash box and the petty cash float are each a row in `ledger_accounts` with `money_kind` set (§3.11). A fee payment and a bill payment point at that row. `Banking` adds the bank's details to it later. So Fees can receive money before any Banking screen exists.
- Module switches (`school_modules`): `ledger`, `fees`, `payables`, `banking`. `fees`, `payables` and `banking` each refuse to switch on unless `ledger` is on and Books setup is complete.

### 2.2 Contracts

| Contract | Owner | Used by | Purpose |
|----------|-------|---------|---------|
| `Ledger\Contracts\Poster` (`post`, `reverse`) | Ledger | Fees, Payables, Banking; Payroll later | The only way a journal is written (ARCHITECTURE §4.3). Must be called inside the caller's transaction. |
| `Ledger\Contracts\MoneyAccounts` | Ledger | Fees, Payables, Banking | Lists postable accounts with a `money_kind`, for pickers; checks an id is one. |
| `Ledger\Contracts\Periods` | Ledger | Fees, Payables, Banking | `isOpen(date)`, `earliestOpenDate()`. Lets a screen offer "post on today's date instead" before the database refuses. |
| `Ledger\Contracts\PartyBalances` | Ledger | Fees, Payables | Ledger balance for one party on a control account, for the tie-out shown on statements. |
| `Ledger\Contracts\CloseChecks` | Ledger | Fees, Payables, Banking | Each module registers a check that the close checklist runs (§3.15). |
| `Fees\Contracts\ChargeCreator` | Fees | Admissions, Enrichment, Library (later) | Add a charge to a student's dues (ARCHITECTURE §1.4). |
| `People\Contracts\EnrolmentChangeGate` | People (core) | implemented by Fees | Lets Fees refuse voiding an enrolment that has money on it (§4.3). People calls it; People does not import Fees. |

### 2.3 Proposed amendments to ARCHITECTURE

Each is small. They are listed so the owner approves them with this design; none is applied until then.

| # | Amendment | Why |
|---|-----------|-----|
| A1 | `ledger_accounts` gains `money_kind (bank\|cash\|petty_cash) null` and `cash_flow_activity (operating\|investing\|financing) null`. | Fees needs somewhere to receive money before Banking exists. The cash flow statement needs a classification (§8.3). |
| A2 | `bank_accounts` (Banking) is detail attached one-to-one to a money account, not the thing payments point at. | Same reason as A1. |
| A3 | `PostingRequest` gains `kind (normal\|opening)`. Manual and reversal kinds stay internal to Ledger. | Opening receivables and payables are posted by their own modules (§3.16). |
| A4 | Recorded fee payments, approved bills and bill payments are Fact tables that can be **voided**: every column is frozen by trigger once written, except the void columns, which can be set once. Journals stay strictly insert-only. | O12 (void, never delete). A voided payment must free its bank journal number for the real payment (§5.2). |
| A5 | `idempotency_keys` moves from this plan to Stage 2, with the first money endpoint in the API. | This plan has no API. Web forms are made idempotent by a client-made id (§5.3). |
| A6 | The `notifications` inbox table moves to Stage 2 with the app. `Notifier`, `notification_deliveries` and `sms_usage_monthly` arrive now. | Nobody can read an inbox before the app exists. |
| A7 | A core module may define a contract that a feature module implements (`EnrolmentChangeGate`). The dependency still points from feature to core. | People must not void an enrolment that has payments, and People cannot import Fees. |
| A8 | The monthly SMS cap lives on the global `schools` row (`sms_monthly_cap`), set by the platform owner. `owner_usage_counts` gains `sms_sent`. | The owner cannot write tenant settings without a support grant (§2.4 of ARCHITECTURE). |
| A9 | `bank_matches` gains `amount`, `status` and the void columns. | One deposit can cover several receipts; a wrong match must be undone without a delete (§3.14). |
| A10 | The fee payment's posting event is named `recorded`, not `confirmed`. | In Stage 1 nothing is "claimed". Stage 2's confirm step calls the same Action and posts the same event. |

---

## 3. Domain model

Conventions (ARCHITECTURE §3, not repeated per table): every table below is a tenant table made with `$table->tenant()` (`id` UUIDv7, `school_id`, `unique (school_id, id)`, RLS forced, timestamps). Every foreign key to a tenant table is composite `(school_id, x_id)` through `tenantForeign`, `ON DELETE RESTRICT`. Every index leads with `school_id`. Enums are PHP backed enums stored as `text` with a generated CHECK. Each table states its class (Fact, Master, Config, Draft; §3.4). Master and Config models use `Auditable`.

### 3.1 Money

**Decision: `bigint` in chhetrum** (1 Nu. = 100 chhetrum). This is ARCHITECTURE §3.2, cited here, not reopened. Columns end in `_amount`. `CHECK (x_amount >= 0)`; the sign is always carried by a kind or side column. PHP uses the `Money` value object with integer arithmetic; `float` is banned in `Money`, `Posting`, `Fees\Calculation` and `Ledger`. Screens and documents show `Nu. 14,000.00`.

Why not `numeric(14,2)`: PHP reads it as a string, and the first careless `+` makes it a float. An integer cannot be mishandled that way. The cost is that raw SQL shows 1400000 for Nu. 14,000; report queries divide in the presentation layer only.

Rates (a concession percentage, a plan discount) are `numeric(9,6)` and only ever multiply a `Money` through `Money::percentage(rate, RoundingMode)`. **Rounding:** every calculated fee amount is rounded half-up to the whole ngultrum (D2).

### 3.2 Fee heads and concession types (school lists)

```
fee_heads                                                        Master
  id, school_id, code, name, system_key null,
  basis (plan|once_per_year|once_on_admission|ad_hoc),
  applies_to (all|selected),
  income_account_id      -> ledger_accounts     -- one income account per head (ARCHITECTURE decision 9)
  concession_account_id  -> ledger_accounts
  position int, archived_at null
  unique (school_id, code); unique (school_id, system_key)

fee_concession_types                                             Master
  id, school_id, name, system_key null, archived_at null
  unique (school_id, name)
```

- `basis = plan`: priced **per month**; billed by the student's plan (tuition, hostel, mess).
- `once_per_year`: one amount per academic year, due with the first instalment (development fee).
- `once_on_admission`: once in a student's life at the school, on the first enrolment (admission fee).
- `ad_hoc`: never generated; added by hand or by another module through `ChargeCreator` (enrichment, fines, miscellaneous).
- `applies_to = selected`: charged only to enrolments the office assigns it to (§3.5). This is how hostel for boarders works (D9). No "boarder" flag is added to the student.
- A head with no price for a class in the schedule is simply not charged.
- Seeded from the school template (D8): Tuition, Admission, Development, Hostel, Mess, Enrichment program, Miscellaneous, and the system head `opening_balance`. Seeded concession types (D11): Scholarship, Staff child, Sibling, Hardship.

### 3.3 The fee schedule (prices) and the fee calendar (dates)

Prices are an effective-dated rule (ARCHITECTURE §3.8). Dates are per-year configuration. They are separate because a price can change mid-year and the instalment dates should not.

```
fee_schedule_versions                                            Config (published rows immutable by trigger)
  id, school_id, academic_year_id, effective_from date, status (draft|published),
  published_at null, published_by_user_id null
  unique (school_id, academic_year_id, effective_from) where status = 'published'

fee_schedule_lines                                               Config
  id, school_id, fee_schedule_version_id, fee_head_id, class_id null, amount bigint
  unique (school_id, fee_schedule_version_id, fee_head_id, class_id)      -- NULLS NOT DISTINCT
  -- class_id null = every class; a row for a class overrides it.
  -- For a plan head, amount is the price of ONE MONTH. For the once heads it is the whole amount.

fee_schedule_plan_terms                                          Config
  id, school_id, fee_schedule_version_id, plan (monthly|half_yearly|annual),
  discount_rate numeric(9,6) default 0
  unique (school_id, fee_schedule_version_id, plan)

fee_plan_instalments                                             Config (frozen by trigger once a charge points at it)
  id, school_id, academic_year_id, plan (monthly|half_yearly|annual), seq int,
  covers_from date, covers_to date,      -- whole months; first day and last day
  issue_on date, due_on date             -- issue_on: the day from which the row's charges are expected (amended at C5b)
  unique (school_id, academic_year_id, plan, seq)
  exclusion: no two rows of one (year, plan) overlap in [covers_from, covers_to]
  check: covers_from is a first of month, covers_to a last of month, issue_on <= due_on
```

**The owner's default, as data (D1, D2).** A school switched on for fees gets a draft schedule for its current year with one line: Tuition, every class, **Nu. 14,000** a month. The three plan terms have `discount_rate = 0`. The amount of an instalment is never stored in the schedule; it is calculated:

```
instalment amount for a plan head = monthly amount × months charged × (1 − plan discount), rounded to the ngultrum
```

| Plan | Instalments | Months each | Amount each | Year total |
|------|------------:|------------:|------------:|-----------:|
| Monthly | 12 | 1 | Nu. 14,000 | Nu. 168,000 |
| Half-yearly | 2 | 6 | Nu. 84,000 | Nu. 168,000 |
| Annual | 1 | 12 | Nu. 168,000 | Nu. 168,000 |

A row's `issue_on` is the day from which its charges are expected (never before the student's first billable month); a charge is dated the day it is made, which, made on time, is that day (§3.7, "The charge's dates"). The numbers 12, 2 and 1, and the six and twelve months, are the rows of `fee_plan_instalments`. They are not derived from the length of the academic year. A `CreateFeeCalendar` Action writes the default rows for a year (D3, D4) and the school can move a row's issue and due dates until a charge points at that row, and replace the whole calendar while the year has no charge (D3).

**Which price applies.** For a charge that covers months starting on date M, the price is taken from the published version of that year with the greatest `effective_from <= M`. A mid-year price change is a new published version; it applies to months not yet charged. Charges already issued keep the amount they were issued at.

### 3.4 Why "months charged" and not "instalment number"

Dues generation thinks in **coverage months**, not in instalment numbers. Each generated charge records the months it covers. The database refuses two generated charges of the same head for the same enrolment whose months overlap. That one rule gives:

- **Idempotency.** Running generation twice, or two jobs at once, cannot charge a month twice.
- **Mid-year joiners.** A student whose billing starts in the fifth month, on the half-yearly plan, is charged two months in the first instalment (months 5 and 6) and six in the second.
- **Plan changes.** A student who paid four monthly instalments and moves to the annual plan is charged the remaining eight months, not twelve.
- **Term-only enrolments** (the pilot's undertaking offers full year, first term or second term): the billing period limits the months.
- **Leavers.** Generation stops at the leaving month.

### 3.5 The fee side of an enrolment

Fees hang on the per-year enrolment (PRD §6.1a). People's `enrolments` table is not changed.

```
fee_enrolments                                                   Master
  id, school_id, enrolment_id (unique), billing_from date, billing_to date,
  period_kind (full_year|first_term|second_term|custom|not_billed), confirmed_by_user_id null, note null
  -- not_billed: the row is kept for locking and opening arrears; nothing is generated (a leaver carried for arrears, §3.16)
  check: billing_from <= billing_to, both month-aligned

fee_enrolment_plans                                              Config
  id, school_id, fee_enrolment_id, plan (monthly|half_yearly|annual), effective_from date (first of a month)
  unique (school_id, fee_enrolment_id, effective_from)
  -- the plan in force for month M is the row with the greatest effective_from <= M

fee_enrolment_heads                                              Config
  id, school_id, fee_enrolment_id, fee_head_id, from_month date, to_month date null
  exclusion: no overlap per (fee_enrolment, fee_head)
  -- only for heads with applies_to = selected

fee_concessions                                                  Master, approvable (§6.3)
  id, school_id, fee_enrolment_id, fee_concession_type_id, fee_head_id,
  method (percent|fixed_per_month), rate numeric(9,6) null, amount bigint null,
  from_month date, to_month date null, reason text,
  status (draft|submitted|approved|rejected|ended), + approvable columns
  check: exactly one of rate, amount by method; rate between 0 and 1
```

- A `fee_enrolment` is made **lazily**: the first time generation meets an active enrolment without one, it creates it with the defaults (billing period = the fee calendar's twelve months, starting no earlier than the month of `joined_on` and no earlier than the fees start month, D53; plan = monthly, D5). People does not call Fees. The fee setup screen lists enrolments still on defaults so the office can set each one's plan.
- The undertaking's enrolment period (ARCHITECTURE §3.15 says it arrives with Fees) is `period_kind` with `billing_from` and `billing_to` (D7).
- A concession applies from `from_month`. It never changes a charge already issued (D13).

### 3.6 Charges, adjustments, payments, allocations, refunds

```
fee_charges                                                      Fact (insert-only: no UPDATE or DELETE grant)
  id, school_id, student_id, enrolment_id, fee_head_id,
  source (schedule|ad_hoc|opening|module),
  basis (plan|once_per_year|once_on_admission|ad_hoc),
  covers_from date null, covers_to date null, months int null,
  fee_plan_instalment_id null, fee_schedule_line_id null,      -- what it was priced from (snapshot by reference)
  unit_amount bigint null, amount bigint > 0,
  issued_on date, due_on date, description,
  origin_type text null, origin_id uuid null                    -- for source = module (value reference, like journals.source_*)
  -- enrolment_id is required for every source, opening included (ruling 2026-11-15, §3.16)
  exclusion: where source = 'schedule' and basis in (plan, once_per_year):
             no two rows of one (enrolment_id, fee_head_id) overlap in [covers_from, covers_to]
  unique (school_id, student_id, fee_head_id) where source = 'schedule' and basis = 'once_on_admission'
  unique (school_id, origin_type, origin_id) where source = 'module'
  matching parents: (student_id) equals the enrolment's student

fee_charge_adjustments                                           Fact (insert-only)
  id, school_id, fee_charge_id, kind (concession|cancellation|write_off),
  amount bigint > 0, effective_on date, reason text, fee_concession_id null,
  fee_adjustment_request_id null, reverses_adjustment_id null, by_user_id
  unique (school_id, reverses_adjustment_id)                    -- reversed at most once, whole
  unique (school_id, fee_adjustment_request_id) where reverses_adjustment_id is null   -- a request is applied once
  -- no approval columns: an insert-only row cannot move from submitted to approved (ruling 2026-11-15)

fee_adjustment_requests                                          Master, approvable (frozen once decided)
  id, school_id, fee_charge_id, kind (cancellation|write_off), amount bigint > 0, months_from date null,
  reason text, status (submitted|approved|rejected), + approvable columns
  unique (school_id, fee_charge_id) where status = 'submitted'  -- one open request per charge
  -- approval inserts the adjustment and posts; a pending or rejected request never touches the fact table

fee_payments                                                     Fact, voidable (A4)
  id (made by the form, §5.3), school_id, receipt_no, receipt_file_id null,
  received_on date, entry_date date, method (mbob|mpay|bank_transfer|cheque|cash|opening),
  deposit_account_id -> ledger_accounts (a money account; null only for method = opening),
  bank_ref text null, bank_ref_key text null,                   -- as typed; and normalised (trimmed, upper case, no spaces)
  amount bigint > 0, payer_name null, note null,
  recorded_by_user_id, recorded_at, payload_hash,
  voided_at null, voided_by_user_id null, void_reason null
  unique (school_id, deposit_account_id, bank_ref_key) where voided_at is null and bank_ref_key is not null
                                                                and method <> 'cheque'   -- a cheque number only warns (T6)
  unique (school_id, receipt_no)
  check: bank_ref required for mbob, mpay, bank_transfer, cheque; null for cash

fee_payment_lines                                                Fact (insert-only)
  id, school_id, fee_payment_id, student_id, amount bigint > 0   -- how much of the payment is for this student
  unique (school_id, fee_payment_id, student_id)

fee_allocations                                                  Fact (insert-only)
  id, school_id, fee_payment_line_id, fee_charge_id, amount bigint > 0,
  allocated_on date, at_receipt bool, releases_allocation_id null, by_user_id
  unique (school_id, releases_allocation_id)                    -- released at most once, whole
  matching parents: the line's student equals the charge's student

fee_refunds                                                      Fact, approvable, voidable
  id, school_id, student_id, fee_payment_line_id, amount bigint > 0,
  method (bank_transfer|cheque|cash), paid_from_account_id -> ledger_accounts null, reference null,
  voucher_no null, paid_on date null, reason text,
  status (submitted|approved|rejected|paid|void), + approvable columns
```

How the pieces relate:

- **Outstanding on a charge** = `amount` − adjustments in force − allocations in force. "In force" means not reversed or released. Nothing is stored; it is always computed (ARCHITECTURE decision 12).
- **A payment** is one amount of money received, with one bank journal number and one receipt. Its **lines** split it by student, so one transfer can pay for siblings (D17). Its **allocations** say which charges each line's money settled.
- **Advance** = a payment line's amount − its allocations in force − its refunds paid. Money a parent paid beyond what was due sits there (D16). When a later charge is issued, generation allocates the advance to it (`at_receipt = false`) and posts "advance applied".
- **A concession** is an adjustment written with the charge it reduces. The charge keeps its gross amount, so reports show gross fees, concessions and net.
- **A cancellation** is an adjustment (a credit note in effect). There is no "cancelled" status: the charge row and its months stay, so generation never issues those months again.
- **A write-off** is an adjustment, always approved by the principal (D26).
- **Releasing an allocation** returns its money to advance. It is used when a paid charge is cancelled and when a payment is voided.
- **A refund** pays advance back to the family. Fees are not refundable by default (D25, from the pilot's undertaking), so a refund normally returns an overpayment or a duplicate.
- **Receipts are the face of a payment**, not a separate table: `receipt_no` is taken from the gapless counter in the payment's transaction; the PDF is stored as a file once, so a reprint is byte-identical (ARCHITECTURE §8.1). A voided payment keeps its number; its receipt reprints with VOID across it.
- **Status words** on screens are derived per charge: *not yet due* (`due_on` in the future), *due* (`due_on` is today or within the grace days), *overdue* (past them, outstanding > 0), *part paid*, *paid*, *cancelled*, *written off*.

`fee_reminders` is in §9.2.

### 3.7 Dues generation

**One pure function**, `Fees\Calculation\ExpectedCharges`: (enrolment facts, fee enrolment, plan history, assigned heads, approved concessions, published schedule versions, fee calendar, charges that already exist, as-of date) → the list of charges and concession adjustments that should exist and do not. No database access inside. It is the main target of mutation testing in Fees.

**One Action**, `GenerateDues(feeEnrolmentId, asOf)`, in one transaction:
1. Lock the enrolment row `FOR SHARE` and the `fee_enrolment` row `FOR UPDATE` (§5.5).
2. Decide the billable months from the enrolment's status:
   - `void`: none.
   - `left`: from `billing_from` to the month of `left_on` (D22).
   - `active` **and `completed`**: the whole billing period, to `billing_to`. Promotion marks the old year's enrolment `completed`, and under D3 its last fee months can fall after that. They are still charged: a monthly payer pays the same twelve months as an annual payer.
   - Never a month before the school's **fees start month** (`fees.start_month`, D53). What was owed before it comes in as an opening balance (§3.16), not as generated charges.
3. Read inputs, run `ExpectedCharges` for every instalment whose charges are expected by `asOf` (`issue_on`, but never before the enrolment's first billable month, `<= asOf`).
4. Insert the charges and their concession adjustments. For each charge, post one journal (§4.4).
5. If the student holds advance, allocate it to the new charges, oldest first, and post "advance applied".

**When it runs:**
- Daily, by `GenerateDuesJob` (§9.1), for every enrolment that is not void and whose billing period has not ended more than sixty days ago, whatever its year's status.
- At once, from the Fees screens, when the office saves a plan, a head assignment or a billing period.
- On demand, "Generate now" on the fee setup screen, after a schedule is published.

**The charge's dates.** (Amended at C5b, controller rulings R-a, R-c and I2.) A charge, and its journal's `entry_date`, are dated **the day it is made** (`asOf`): made on time, that is the instalment's own `issue_on`; made later (a joiner, a plan set late, a missed night, the first run after switch-on), it is that later day, and it is never backdated into an earlier month, open or not. A row's charges are not expected before `max(issue_on, the enrolment's first billable month)`, so nothing is posted ahead of its day, and a row billed ahead (D3: January and February with December) is charged with December's. If the day it is made is in no open month, nothing is written for the enrolment and the run says so; it is made on a later day. `due_on` is the instalment's due date, or, when the charge is made after the instalment's own issue day, the later of that date and the day the charge is made plus `fees.late_issue_due_days` (D53: due ten days after it is created). Days are compared as calendar days. So a charge is never overdue on the day it is created, and the first reminder run after go-live does not text every parent.

**Once heads at switch-on.** `once_per_year` and `once_on_admission` charges are generated only for enrolments whose `joined_on` is on or after the fees start month. For students already at the school on that day, those fees were dealt with in the old books.

**Idempotent by construction.** The pure function subtracts what exists. The exclusion constraint and the two partial unique indexes on `fee_charges` are the backstop. The journal's source key `('fees.charge', charge id, 'issued')` is a second backstop.

### 3.8 Allocation

`Fees\Calculation\Allocator` is pure: (amount for a student, that student's open charges, an optional manual split) → allocations and a remainder. Default order (D15): oldest `due_on` first, across all the student's years; ties by the fee head's `position` (Tuition first), then by charge id. The clerk may type a different split on the payment form; the allocator then only checks it. The remainder becomes advance.

### 3.9 Suppliers, bills, payments out, petty cash (Payables)

```
suppliers                                                        Master
  id, school_id, name, tax_no null, phone null, email null,
  bank_name null, bank_account_no (encrypted) null,
  default_expense_account_id null, payment_terms_days int default 0, archived_at null
  unique (school_id, name)

bills                                                            Draft until approved; then Fact, voidable (A4)
  id, school_id, supplier_id, supplier_bill_no null, bill_date date, due_on date,
  description, total_amount bigint, photo_file_id -> files null,
  status (draft|submitted|approved|rejected|void), entry_date date null, + approvable columns,
  voided_at null, voided_by_user_id null, void_reason null
  unique (school_id, supplier_id, supplier_bill_no) where status <> 'void' and supplier_bill_no is not null

bill_lines                                                       as its bill; CASCADE from a draft header only
  id, school_id, bill_id, line_no, expense_account_id -> ledger_accounts, description, amount bigint > 0

bill_payments                                                    Fact, voidable
  id (made by the form), school_id, supplier_id, voucher_no, paid_on date, entry_date date,
  method (bank_transfer|cheque|cash), paid_from_account_id -> ledger_accounts (a money account),
  reference null (cheque number or bank journal number), amount bigint > 0,
  withheld_amount bigint default 0,                              -- tax deducted at source, typed by the accountant (D39)
  recorded_by_user_id, voided_at null, voided_by_user_id null, void_reason null
  unique (school_id, voucher_no)

bill_payment_allocations                                         Fact (insert-only)
  id, school_id, bill_payment_id, bill_id, amount bigint > 0

petty_cash_vouchers                                              Fact, voidable
  id (made by the form), school_id, petty_cash_account_id -> ledger_accounts (money_kind = petty_cash),
  voucher_no, spent_on date, entry_date date, payee text, description,
  expense_account_id -> ledger_accounts, amount bigint > 0, receipt_file_id -> files null,
  recorded_by_user_id, voided_at null, voided_by_user_id null, void_reason null
```

- A bill is freely editable while `draft` or `rejected`. **Submit** sends it for approval. At or below the school's approval limit, submit approves it at once under the submitter's name; above the limit it waits for the principal (D40). **Approve** posts the journal and freezes the bill and its lines (trigger).
- `sum(bill_lines.amount) = total_amount` is checked by a deferred constraint trigger that the Action forces immediately.
- What is owed on a bill = `total_amount` − allocations of unvoided payments. A bill payment settles `amount + withheld_amount` of payables.
- A bill needs its photo before it can be submitted (setting, on by default) (D40).
- Petty cash spending is a voucher against the float account. A voucher above the petty cash limit is refused: it must be a bill (D41). The running balance is the ledger balance of the float account; nothing is stored. A top-up is a transfer in Banking.

### 3.10 Bank accounts, transfers, statements, matching (Banking)

```
bank_accounts                                                    Master
  id, school_id, ledger_account_id (unique; money_kind = bank), bank_name, branch null,
  account_no (encrypted), account_no_last4, parser_key, parser_options jsonb, archived_at null

money_transfers                                                  Fact, voidable
  id (made by the form), school_id, from_account_id, to_account_id -> ledger_accounts (money accounts, different),
  transferred_on date, entry_date date, amount bigint > 0, reference null, description,
  recorded_by_user_id, + void columns

bank_adjustments                                                 Fact, voidable       -- bank charges, interest, other lines found on a statement
  id (made by the form), school_id, bank_ledger_account_id, entry_date date,
  direction (money_in|money_out), counter_account_id -> ledger_accounts, amount bigint > 0, description,
  recorded_by_user_id, + void columns

bank_statements                                                  Fact
  id, school_id, bank_account_id, period_from date, period_to date,
  opening_balance_amount bigint, closing_balance_amount bigint,   -- with opening_sign / closing_sign (credit|overdrawn)
  file_id -> files, file_sha256, imported_by_user_id, imported_at
  unique (school_id, bank_account_id, file_sha256)

bank_statement_lines                                             Fact (insert-only)
  id, school_id, bank_statement_id, bank_account_id, line_no, txn_date date,
  description text, reference text null, reference_key text null,
  money_in_amount bigint >= 0, money_out_amount bigint >= 0, balance_amount bigint null, line_hash
  check: exactly one of money_in_amount, money_out_amount is > 0
  unique (school_id, bank_account_id, line_hash)                 -- an overlapping re-import adds nothing twice

bank_matches                                                     Fact, voidable
  id, school_id, bank_statement_line_id, journal_line_id -> journal_lines, amount bigint > 0,
  method (auto_reference|auto_amount|manual), status (proposed|confirmed),
  confirmed_by_user_id null, confirmed_at null, + void columns

bank_reconciliations                                             Fact
  id, school_id, bank_account_id, as_of date, statement_balance_amount, ledger_balance_amount,
  uncleared_in_amount, uncleared_out_amount, difference_amount (must be 0 to complete),
  completed_by_user_id, completed_at
  unique (school_id, bank_account_id, as_of)
```

- `line_hash` = hash of (date, amounts, reference, description, and the line's ordinal among identical lines that day). Two identical genuine lines on one day both survive; the same file imported twice does not double.
- **A match** pairs a statement line with a journal line on that bank's ledger account. Reconciliation never touches a journal (ARCHITECTURE §4.7). A statement line is *matched* when its unvoided confirmed matches add up to its amount; a journal line is *cleared* the same way. One deposit can match several receipts, each with its own `amount`.
- **Automatic matching** (D45): same `reference_key` as a fee payment's `bank_ref_key` (or a bill payment's reference) and the same amount → `confirmed`, method `auto_reference`. Same amount and a date within three days, with exactly one candidate → `proposed`. Everything else stays unmatched for the accountant.
- **An unmatched statement line** is resolved by creating the missing document through its own Action (a fee payment, a bill payment, a transfer, a bank adjustment), then matching. An **uncleared journal line** older than the statement is listed until it clears or its document is voided.
- **Parsers.** One class per bank format behind `StatementParser`. The first one built is a generic CSV/Excel parser driven by a saved column map (`parser_options`), so the school is not blocked until samples arrive (D44).

### 3.11 The ledger

The schema is ARCHITECTURE §4.1 as written, with A1 and A3. Restated in short, with what this design adds in **bold**.

```
ledger_accounts        code, name, type (asset|liability|equity|income|expense), parent_id null,
                       is_postable, is_control, party_kind (student|supplier|staff) null, system_key null,
                       **money_kind (bank|cash|petty_cash) null**, **cash_flow_activity (operating|investing|financing) null**,
                       archived_at null                                                   Master
fiscal_years           name, starts_on, ends_on; no overlap per school                  Config
fiscal_periods         fiscal_year_id, starts_on, ends_on, status (open|closed), closed_at, closed_by_user_id
                       one per month; no overlap                                          Config
journals               journal_no, entry_date, fiscal_year_id, fiscal_period_id,
                       kind (normal|manual|opening|reversal), description,
                       source_type, source_id, source_event, reverses_journal_id null,
                       total_amount, posted_at, posted_by_user_id, payload_hash           Fact (INSERT and SELECT only)
journal_lines          journal_id, line_no, account_id, debit_amount, credit_amount,
                       party_kind null, party_id null, memo null                          Fact (INSERT and SELECT only)
journal_drafts, journal_draft_lines     manual journals being prepared; approvable       Draft
ledger_account_mappings  mapping_key, account_id; unique (school_id, mapping_key)        Config
ledger_period_events   fiscal_period_id, action (closed|reopened), reason, by_user_id, at Fact (insert-only)
budgets                fiscal_year_id, name, status (draft|approved), + approvable       Draft until approved
budget_lines           budget_id, account_id, fiscal_period_id null, amount
                       unique (school_id, budget_id, account_id, fiscal_period_id)
```

- `money_kind` is allowed only on postable asset accounts. A money account is a control account for manual journals in one sense only: a manual journal may post to it (a correction, an owner's deposit), but the reconciliation will show the line until it is matched.
- A financial year is created with its twelve monthly periods. `EnsureNextFiscalYear` (§9.1) creates the next year sixty days before the current one ends, so a posting never fails for want of a period.
- **Mapping keys** used by this plan: `fees.receivable`, `fees.advance`, `fees.bad_debts`, `ledger.opening_equity`, `payables.payable`, `payables.tax_withheld`, `banking.charges`, `banking.interest`, and from the pilot plan (2026-12-15) `fees.deposit` (2400) and `fees.deposit_kept` (4295). Fee income and concession accounts come from the fee head, not from a mapping. Reserved for Stage 3: `payroll.net_pay_payable` and the deduction payables.

**The standard school chart template (D36).** It is fixed reference data in code (ARCHITECTURE §3.7, third kind): `Ledger/Templates/school_standard.php`. `ApplyChartTemplate` copies it into the school's `ledger_accounts` and mappings once; after that the school owns its chart and may add, rename or archive accounts. Accounts with a `system_key` cannot be archived while a mapping or a fee head uses them.

| Code | Account | Type | Notes |
|------|---------|------|-------|
| 1000 | Cash and bank | asset | group; `ledger.bank_group` (where AddBankAccount adds banks) |
| 1010 | Cash on hand | asset | money: cash |
| 1020 | Petty cash | asset | money: petty cash |
| 1100 | Bank account 1 | asset | money: bank; renamed in Books setup; more can be added |
| 1200 | Fees receivable | asset | control, party: student; `fees.receivable` |
| 1300 | Advances and deposits paid | asset | |
| 1400 | Other receivables | asset | |
| 1500 | Fixed assets | asset | group: 1510 Furniture and equipment, 1520 Computers, 1530 Vehicles, 1540 Buildings and improvements; investing |
| 1590 | Accumulated depreciation | asset | manual journals only (D48) |
| 2000 | Accounts payable | liability | control, party: supplier; `payables.payable` |
| 2100 | Fees received in advance | liability | control, party: student; `fees.advance` |
| 2200 | Tax deducted at source payable | liability | `payables.tax_withheld` |
| 2300 | Salaries payable | liability | control, party: staff; reserved for Stage 3 |
| 2310 | Statutory deductions payable | liability | group; reserved for Stage 3 |
| 2400 | Security deposits held | liability | control, party: student; `fees.deposit`. **Amended (pilot plan B2.1):** was "Refundable deposits held", a plain liability. A school whose 2400 already had entries keeps it and gets the first free code of 2410 to 2499 instead (`ledger:security-deposits`, R24). |
| 2500 | Loans | liability | financing |
| 3000 | Owner's capital | equity | financing |
| 3100 | Accumulated surplus | equity | `ledger.accumulated_surplus`; no closing entries (D47). **Amended (B1 review): 3100 is posted only by the opening journal (`kind = opening`); G1 adds its posted balance to the computed accumulated surplus.** |
| 3900 | Opening balance equity | equity | `ledger.opening_equity`; should be zero once opening balances are complete |
| 4000 | Fee income | income | group |
| 4010 | Tuition fees | income | head: Tuition |
| 4020 | Admission fees | income | head: Admission |
| 4030 | Development fees | income | head: Development |
| 4040 | Hostel fees | income | head: Hostel |
| 4050 | Mess fees | income | head: Mess |
| 4060 | Enrichment program fees | income | head: Enrichment program |
| 4090 | Miscellaneous fee income | income | head: Miscellaneous |
| 4100 | Fee concessions and scholarships | income (contra) | concession account of every head by default |
| 4200 | Other income | income | group: 4210 Bank interest (`banking.interest`), 4220 Donations and grants, 4290 Sundry income, 4295 Deposits kept for damages (`fees.deposit_kept`; pilot plan B2.1, R46) |
| 5000 | Staff costs | expense | group: 5010 Salaries, 5020 Allowances, 5030 Employer contributions, 5040 Staff training and welfare |
| 5100 | Teaching and learning | expense | group: 5110 Books and learning materials, 5120 Stationery and printing, 5130 Activities and events, 5140 Enrichment program costs |
| 5200 | Premises | expense | group: 5210 Rent, 5220 Electricity and water, 5230 Repairs and maintenance, 5240 Cleaning and security |
| 5300 | Hostel and mess | expense | group: 5310 Food and provisions, 5320 Hostel running costs |
| 5400 | Administration | expense | group: 5410 Telephone and internet, 5420 Software and subscriptions, 5430 Travel and transport, 5440 Professional and audit fees, 5450 Licences and renewals, 5460 Bank charges (`banking.charges`), 5490 Sundry expenses |
| 5500 | Bad debts written off | expense | `fees.bad_debts` |
| 5600 | Depreciation | expense | |

Groups are not postable. Every income and expense account is `operating` for cash flow unless noted.

### 3.12 Periods and month close

`fiscal_periods.status` is the only stored state. Closing and reopening each write a `ledger_period_events` row and an audit event. The checklist is in §3.15. Charges generated after a month's end (a late run, a missed night, a catch-up) are dated in the month they are made (§3.7, D27), which is why Fees' item blocks the close while anything is still to be generated. Year end posts nothing (ARCHITECTURE §4.5): reports compute accumulated surplus from earlier years' income and expense (D47).

### 3.13 Budgets

One approved budget per financial year (partial unique index). A line is an amount for an account for the year (`fiscal_period_id` null) or for one month. A yearly line is spread evenly over the twelve months for monthly comparison, with the remainder in the last month (D49). Budget against actual reads `journal_lines`; nothing is stored.

### 3.14 Voiding, in one place

| Document | How a mistake is corrected | Ledger effect |
|----------|---------------------------|---------------|
| Charge | A cancellation adjustment for the amount (whole or part) | Reverse of the issue, for that amount |
| Adjustment (concession, cancellation, write-off) | A reversing adjustment (`reverses_adjustment_id`) | `Poster::reverse` of its journal |
| Payment | Void: release every allocation, set the void columns | `Poster::reverse` of the payment's journal and of each later "advance applied" journal |
| Refund | Void (only before or after `paid`; a paid refund's journal is reversed) | `Poster::reverse` |
| Bill | Void, refused while unvoided payments are allocated to it | `Poster::reverse` |
| Bill payment, petty cash voucher, transfer, bank adjustment | Void | `Poster::reverse` |
| Bank match | Void the match | none |
| Manual journal | Reverse | `Poster::reverse` |

A reversal is dated the original's date when that period is open, otherwise today (ARCHITECTURE §4.3). A void always needs a reason and is audited.

### 3.15 The close checklist

Ledger runs every registered `CloseChecks` for the month. Blocking unless marked as a warning.

| Check | From | Kind |
|-------|------|------|
| `ledger:verify` passes for the period | Ledger | blocks |
| No manual journal draft is dated in the month | Ledger | blocks |
| Every earlier month of the year is closed | Ledger | blocks |
| Nothing is waiting to be generated as of the month's last day (amended at C5b: a charge generated after the close is dated the day it is made, in a later month, D27, so the month's income would be short) | Fees | blocks |
| No refund, write-off or concession dated in the month is waiting for approval | Fees | warning |
| No bill dated in the month is still `draft` or `submitted` | Payables | warning |
| Every bank account has a completed reconciliation as of the month end | Banking | warning, overridable with a reason |
| The petty cash count was entered and agrees with the ledger | Banking | warning |

### 3.16 Opening balances

The school switches over on the first day of a month (D46). On that day:

- **General ledger.** One `opening` journal, entered on its own screen, for every account except the three control accounts. It balances against Opening balance equity (3900).
- **Students who owe.** One `fee_charges` row per student, `source = opening`, under the system head `opening_balance`, with its original due date. The charge sits on an enrolment like any other. A leaver who still owes and has no enrolment in the system is given one first, in People, and marked left; its fee enrolment is `not_billed` (ruling 2026-11-15). Posted by Fees with `kind = opening`: debit Fees receivable (student), credit Opening balance equity. Typed in or imported from Excel.
- **Students in credit.** One `fee_payments` row, `method = opening`, with no deposit account: debit Opening balance equity, credit Fees received in advance (student).
- **Suppliers owed.** One approved bill per unpaid supplier bill, flagged opening: debit Opening balance equity, credit Accounts payable (supplier).

The **opening trial balance check** screen shows the system's trial balance at the switch-over date beside the figures the accountant typed from the old books, and the balance left on 3900. It must be zero before the first month can be closed. Because receivables and payables enter through their own documents, `ledger:verify` agrees from day one.

### 3.17 Platform tables arriving with this plan

```
school_settings          key, value jsonb; unique (school_id, key)                        Config, audited
school_modules           module_key, enabled_at; unique (school_id, module_key)           Config, audited
document_counters        counter_key, scope, next_value; unique (school_id, counter_key, scope)   Config (not audited: every use is on a document)
files                    disk, path, mime, size_bytes, sha256, original_name, uploaded_by_user_id, retention  Fact
notification_deliveries  type, channel (sms|email), recipient_kind, recipient_id, to_value, status,
                         segments, provider_ref, cost_amount, error, sent_at             Fact (log table: no FK points at it)
sms_usage_monthly        month date, count, cost_amount; unique (school_id, month)        derived, rebuildable from deliveries
report_runs              report_key, params jsonb, format (xlsx|pdf), status, file_id null,
                         requested_by_user_id, finished_at, error                        Fact
schools (global)         + sms_monthly_cap int null                                       (A8)
```

Settings keys registered by this plan (each typed, validated and audited; the defaults are the D items in §13):

| Key | Default | D |
|-----|---------|---|
| `fees.start_month` | the switch-over month, set at switch-on | D53 |
| `fees.late_issue_due_days` | 10 | D53 |
| `fees.grace_days` | 0 | D4 |
| `fees.default_plan` | monthly | D5 |
| `fees.rounding` | half-up to the ngultrum | D2 |
| `fees.receipt.format`, `ledger.journal.format`, `payables.voucher.format` | `RCT-{FY}-{000000}` and the like | D28 |
| `fees.reminders.enabled`, `.days`, `.repeat_days`, `.send_at`, `.template` | on; 3, 10, 20; 30; 10:00; the text in §9.2 | D30 |
| `payables.bill.approval_limit` | Nu. 10,000 | D40 |
| `payables.bill.photo_required` | on | D40 |
| `payables.petty_cash.float`, `.voucher_limit` | Nu. 10,000; Nu. 2,000 | D41 |
| `ledger.manual_journal.needs_approval` | off | D42 |
| `banking.match.date_window_days` | 3 | D45 |
| `ledger.switch_over_date` | set in Books setup | D46 |
| `payables.bill.principal_limit` | not set (one tier) | D40 as amended (pilot plan B1.2) |
| `fees.deposit.amount` | not set (pre-fills the deposit form and drives the "no deposit yet" list only) | D54 |
| `fees.deposit.format` | `DEP-{FY}-{000000}` | D54 |
| `fees.leaver.charged_through` | `month` (or `half_year`) | D22 as amended, D57 |

The financial year's start month is not a setting: it is the first `fiscal_years` row.

---

## 4. How the modules talk

### 4.1 Fees to Ledger

Every fee event is written and posted in **one transaction** by one Action (ARCHITECTURE §1.4, §4.3). The Action builds a `PostingRequest` with a pure recipe class in `Fees/Posting/` and calls `Poster::post()`. If posting throws (period closed, unbalanced, mapping missing), the fee event does not exist. Posting is never queued.

### 4.2 Other modules to Fees

`ChargeCreator::add(studentId, enrolmentId, feeHeadKey, amount, dueOn, description, originType, originId)` writes an `ad_hoc`/`module` charge and posts it, inside the caller's transaction. It is idempotent on the origin. No caller exists in this plan; the contract is built and tested so Stage 5 only calls it.

### 4.3 People and School to Fees

People is a core module and cannot import Fees. Three mechanisms, by need:

| Change in People or School | What Fees needs | Mechanism |
|----------------------------|-----------------|-----------|
| A student is enrolled | A fee enrolment and dues | Nothing is called. Generation creates the fee enrolment lazily (§3.5); the daily job and the Fees screens run it. |
| An enrolment is **voided** (O12) | Must not happen while money hangs on it | `People\Contracts\EnrolmentChangeGate::refusalToVoid(Enrolment): ?FieldError`, called by `VoidEnrolment` after it locks the enrolment. People binds a default that allows. Fees binds one that locks the enrolment's `fee_enrolments` row and refuses while the enrolment has any charge with an amount in force or any allocation in force. The accountant cancels the charges and voids or moves the payments first. |
| A student **leaves** (O7, O13) | Stop charging; settle what is open | Generation reads `status` and `left_on` and stops by itself. The **Needs attention** worklist (§7.1) lists leavers with charges covering months after the leaving month; the accountant runs `SettleLeaver`, which cancels the unpaid part (D22). A money decision is never a side effect of the admin's click. |
| A student is **re-admitted** (O14) | Charge again from the return month | Generation sees the enrolment `active` again. Months cancelled at leaving are not re-issued automatically; the worklist offers "re-issue from <month>" (a reversing adjustment). |
| **Class corrected** (`ChangeClass`, O9) | Price may differ by class | Worklist: charges priced for a class other than the enrolment's. The accountant cancels and regenerates, or accepts. |
| A closed year is reopened (O11), promotion | Nothing | Charges belong to the enrolment and stay. Arrears follow the student, not the year (D23). |

The worklist is a query over People's tables and Fees' tables. No events are needed, and nothing is missed if a listener fails.

### 4.4 Posting rules

One journal per document event. Party is given where the account is a control account.

| # | Source (`source_type`, `source_event`) | Debit | Credit |
|---|----------------------------------------|-------|--------|
| P1 | `fees.charge`, `issued` | Fees receivable (student) | Income account of the fee head |
| P2 | `fees.charge`, `issued`, opening | Fees receivable (student) | Opening balance equity (`kind = opening`) |
| P3 | `fees.adjustment`, `applied` — concession | Concession account of the head | Fees receivable (student) |
| P4 | `fees.adjustment`, `applied` — cancellation | Income account of the head | Fees receivable (student) |
| P5 | `fees.adjustment`, `applied` — write-off | Bad debts written off | Fees receivable (student) |
| P6 | `fees.payment`, `recorded` | Deposit account (bank or cash), the whole amount | Fees receivable (student), per line, for what is allocated at receipt; Fees received in advance (student) for the rest |
| P7 | `fees.payment`, `recorded`, opening credit | Opening balance equity | Fees received in advance (student) |
| P8 | `fees.allocation`, `applied` (advance used later) | Fees received in advance (student) | Fees receivable (student) |
| P9 | `fees.allocation`, `released` (keyed by the releasing row's id) | Fees receivable (student) | Fees received in advance (student) |
| P10 | `fees.refund`, `paid` | Fees received in advance (student) | Bank or cash |
| P11 | `payables.bill`, `approved` | Expense account of each line | Accounts payable (supplier) |
| P12 | `payables.bill`, `approved`, opening | Opening balance equity | Accounts payable (supplier) |
| P13 | `payables.bill_payment`, `recorded` | Accounts payable (supplier), amount + withheld | Bank or cash, amount; Tax deducted at source payable, withheld |
| P14 | `payables.petty_cash_voucher`, `recorded` | Expense account | Petty cash |
| P15 | `banking.transfer`, `recorded` (includes petty cash top-up, cash banked) | Receiving money account | Paying money account |
| P16 | `banking.adjustment`, `recorded` — money out (bank charge) | Counter account (default Bank charges) | Bank |
| P17 | `banking.adjustment`, `recorded` — money in (interest) | Bank | Counter account (default Bank interest) |
| P18 | `ledger.manual`, `posted` | as entered | as entered |
| P19 | `ledger.opening`, `posted` | as entered | as entered, balancing to Opening balance equity |
| P20 | `fees.deposit_release`, `paid`: the refund paid | Security deposits held (student) | Bank or cash |
| P21 | `fees.deposit_release`, `kept`: kept for damages (on approval) | Security deposits held (student) | Deposits kept for damages |
| P22 | `fees.payment`, `recorded`, from the security deposit (on approval of a release's fees part) | Security deposits held (student) | Fees received in advance (student); the advance then settles what is owed (P8) |
| P23 | `fees.adjustment`, `applied`: plan discount given for paying in time | Concession account of the head (Fee concessions and scholarships) | Fees receivable (student) |
| P24 | `fees.deposit`, `recorded`: a deposit received | Bank or cash | Security deposits held (student) |
| P25 | `fees.deposit`, `recorded`: a deposit brought from the old books (dated the switch-over day) | Opening balance equity | Security deposits held (student) |
| any | void or reversal | `Poster::reverse`: the mirror journal, same parties | |

Notes:
- P20 to P25 come from the pilot plan (2026-12-15; its design `docs/superpowers/specs/2026-12-15-pilot-school-fees-design.md` sections 4.2 and 6.1). P18 and P19 are the ledger's own, so the deposit received and the opening deposit are P24 and P25 (R45). A paid release that kept damages has two journals under one source; a void reverses each under its own event (`refund_voided`, `kept_voided`), and a voided deposit is reversed under `voided`. A plan discount taken back is P23 reversed through the Poster, dated no earlier than the discount, and a void's surplus move and discount are dated no earlier than the newest allocation in force (R180).
- P6 puts every line of one payment in **one** journal, so the bank side is one line of the full amount. That line is what a statement line matches.
- **Cancelling a charge that has a concession**, in one transaction. Whole charge: first reverse the concession adjustment (the reverse of P3), then cancel the **gross** amount (P4). Worked example: charge 100, concession 20. After P1 and P3: income 100, concessions 20, receivable 80. Reverse P3: concessions 0, receivable 100. P4 for 100: income 0, receivable 0. Part of a charge (a leaver's later months): reverse the concession, cancel the gross of the months dropped, then write a new concession for the months kept. The over-settlement trigger (§5.2) is satisfied at each step because the reversal comes first.
- **Releases made by voiding a payment post nothing of their own.** Reversing the payment's journal already moves the receivable back. P9 is posted only when an allocation is released while its payment stands (a paid charge is cancelled). Later "advance applied" journals (P8) of a voided payment are each reversed.
- **Income is recognised when the charge is issued (D27).** An annual plan therefore puts a year of tuition into the month of issue. If the accountant wants it spread, the change is: P1 credits a deferred income account, and a monthly scheduled source releases one month. That is a mapping and one more recipe, no schema change (ARCHITECTURE §4.4, provisional).
- The amount received is never recognised as income by itself. A payment only moves receivable or advance.

---

## 5. Invariants and how they are enforced

### 5.1 The ledger

All of ARCHITECTURE §4.2 applies as written. In summary, with the test that proves each:

| Invariant | Enforced by | Test (attempted as `sms_app`) |
|-----------|-------------|-------------------------------|
| A journal balances and has at least two lines | Deferred constraint trigger on `journal_lines`; `Poster` forces it immediate | `rejects an unbalanced journal inside the posting call` |
| A line has exactly one side, not negative | CHECK | `rejects a line with both sides or neither` |
| Posted journals and lines are never changed or removed | No UPDATE or DELETE grant; trigger raising for any role | `cannot update or delete a journal or a line` |
| Correction is by reversal only, at most once | `Poster::reverse`; `unique (school_id, reverses_journal_id)` | `reverses a journal once and refuses a second reversal` |
| Nothing posts into a closed period; the date is inside its period | BEFORE INSERT trigger on `journals`, taking a share lock on the period | `rejects a journal dated in a closed period` |
| Lines post only to postable, unarchived accounts of the same school | Composite FK and trigger | `rejects a line on a group, archived or other-school account` |
| A party is present exactly where the account needs one | Trigger | `rejects a receivable line with no student` |
| One journal per source event | Unique index; `Poster` returns the existing journal on the same payload, throws on a different one | `posting the same source twice is a no-op` |
| Journal numbers have no gaps per school per financial year | `Numbering::next()` in the posting transaction | `a rolled-back posting consumes no number` |
| Manual journals cannot touch receivable, payable or advance | The manual entry point refuses control accounts without `ledger.control.override` and a reason | `refuses a manual journal on fees receivable` |
| Subledgers equal their control accounts, per party | `ledger:verify` | run after every money test (§10.2) |

### 5.2 Fees, payables, banking

| Invariant | Enforced by |
|-----------|-------------|
| A month is charged once per enrolment and head | Exclusion constraint on `fee_charges` (§3.6) |
| An admission fee is charged once per student | Partial unique index |
| A charge is never settled beyond its amount | Constraint trigger on `fee_charge_adjustments` and `fee_allocations`: it locks the charge's `fee_enrolments` row and checks adjustments in force + allocations in force <= `amount`. The Action checks first for a clean message. |
| A payment line is never used beyond its amount | Constraint trigger on `fee_allocations` and `fee_refunds`: allocations in force + refunds not rejected or void <= line amount |
| A payment's lines add up to the payment | Deferred constraint trigger on `fee_payment_lines`, forced immediate by the Action |
| **A bank journal number is used once** per receiving account | `unique (school_id, deposit_account_id, bank_ref_key) where voided_at is null`. A voided payment frees the number. |
| A recorded payment, an approved bill, a payment out never change | Trigger freezing every column except the void columns, which can be set once from null (A4). `fee_charges`, adjustments, lines and allocations have no UPDATE grant at all. |
| Receipt and voucher numbers have no gaps | `document_counters` in the same transaction as the document |
| Every money document has its journal and every such journal its document | Same transaction; `ledger:verify` cross-checks both ways |
| A bill is not paid beyond what is owed | Constraint trigger on `bill_payment_allocations` |
| A statement file, and a statement line, is imported once | `unique (bank_account, file_sha256)`; `unique (bank_account, line_hash)` |
| A statement line and a journal line are not over-matched | Constraint trigger on `bank_matches`, serialised by locking the bank account row |
| An approval is not by its maker, and has the permission and the threshold | The shared approval guard (ARCHITECTURE §3.13); discovered test over every approvable model |
| Deposits held per student equal Security deposits held per student (the third per-student tie, beside the receivable and the advance; pilot plan B2.2a) | `PerStudentTie` in `FeesSubledgerChecks`, run by `ledger:verify`; only in a school with the `fees.deposit` mapping, and a finding there without it only if a deposit exists. A trigger refuses a release that would take a student's deposit below nothing. |

**The duplicate journal number check, in full.**
- The clerk types the number as it appears in mBoB or MPay. `bank_ref_key` is that text trimmed, upper-cased, with spaces and dashes removed.
- On leaving the field, the form looks the key up and shows the existing receipt (number, date, student, amount, who recorded it) if there is one. It also warns, without blocking, if the key exists on **another** deposit account or on a **voided** payment.
- The unique index is the real check. Two clerks saving the same number at the same moment: one insert wins, the other's Action catches the violation and returns `FieldError('bank_ref', 'fees.payment.duplicate_reference')` with the same details.
- The index is per receiving account on the assumption that a journal number is unique within the receiving bank's system. That assumption is to be checked against real receipts and statements. See §14, T6. A cheque number is outside the index and only warns: it comes from the payer's cheque book, so two parents' cheques can carry the same number.

### 5.3 Idempotent recording on the web

Livewire sends no `Idempotency-Key` header, so the key is the document's id.

- The payment form makes a UUIDv7 when it mounts and holds it in a `#[Locked]` property. `RecordPayment` inserts the payment with that id.
- A double click, a retried request or a browser resend arrives with the same id. The Action finds the row: if `payload_hash` matches, it returns the stored payment and receipt (no second posting; the journal's source key would refuse it anyway); if it differs, it throws.
- After a successful save the form makes a fresh id for the next payment.
- The same pattern is used for bill payments, petty cash vouchers, transfers and bank adjustments ("id made by the form" in §3).
- State changes (void, approve, close a month) are idempotent by nature: the Action locks the row and a second attempt finds the status already changed and refuses with a field error.
- The API's `idempotency_keys` table is not needed until Stage 2 (A5).

### 5.4 Dates and closed periods

A money document has two dates when they can differ: the **fact date** (`received_on`, `paid_on`, `spent_on`: what the bank or the cash book says) and the **`entry_date`** (the journal's date).

- If the fact date's month is open, `entry_date` = the fact date.
- If it is closed, the Action refuses with `…period_closed`. The form then offers **"Post on today's date instead"**: the fact date is kept for bank matching and the receipt, and `entry_date` is today. The other way is for the principal to reopen the month.
- A fact date in the future is refused. A fact date before the school's switch-over date is refused.

### 5.5 Concurrency and lock order

Every Action takes its locks in this order. Because the order is one, two Actions cannot deadlock.

```
0. student            (FOR KEY SHARE, by a charge or payment writer only: GenerateDues, the ad hoc charge, ChargeCreator, opening arrears,
                       RecordPayment and the opening credit (amended at C7a), ApplyAdvance (C7b); the charge's or payment line's
                       foreign key takes it at the insert anyway, so it is taken first, in People's student-then-enrolment order; amended at C5b)
1. enrolment          (FOR SHARE by GenerateDues; People's own Actions take it FOR UPDATE, with their year and placement locks, before they call the gate)
2. (Fees takes no other lock on student, academic year or placement rows, so its order cannot cross People's)
3. (EnrolmentChangeGate, called by People after its own locks, takes step 4 and then reads)
4. fee_enrolment      (FOR UPDATE)      every fee_enrolment of each student in the Action, in id order; serialises all fee work for a student
5. (no row locks on fee_charges or other insert-only tables: the app role has no UPDATE grant on them, so it cannot lock them; step 4 covers them)
6. fee_payment       (FOR UPDATE)      a new payment's own row, and, for an Action that adds allocations to payments that already exist
                                        (advance applied, a release), those payment rows in id order, before step 7: the line-usage trigger
                                        locks the line's payment at each allocation (amended at C7a); bills, bank account row
6a. bank reference    (transaction advisory lock on the school, the money account and the journal number's key; RecordPayment and
                       RecordDeposit, for a number that is not a cheque's, before they read where the number stands: a payment and a
                       deposit, or two deposits, of different students share no fee_enrolment, so this is what serialises them;
                       amended at the pilot plan's B2.2a review, F1)
7. fiscal_period      (FOR SHARE; taken explicitly by Poster before numbering, and again by the journals trigger)
8. document_counters  (FOR UPDATE)      held shortest
9. ledger_account     (FOR SHARE; taken by the journal_lines trigger on each line's account, after the counter)
```

A plan discount earned by paying in time (P23, `SettlePlanDiscount`, pilot plan F2.2) is given inside RecordPayment or ApplyAdvance (and so inside GenerateDues, the ad hoc charge and a deposit release's approval), after their own journals and under their step 4 locks. It takes no lock of its own: its posting takes steps 7 to 9 again, in the month its caller already holds (the same entry date), the next number of the same counter, and the head's concession account FOR SHARE. The pinned lock lists of a payment and an advance pass that earn it are those of one that does not.

Two rules keep step 9 out of any cycle:
- A transaction that write-locks a `ledger_accounts` row (`FOR UPDATE`, or an UPDATE: archive, restore, rename) takes no lock of steps 1–8 after it. It may read; it never posts.
- Such a transaction write-locks at most one account row. Two archives that each held one account and wanted the other's would otherwise deadlock.

| Race | What happens |
|------|--------------|
| Two clerks record the same transfer | Different form ids, same number: the unique index lets one in; the other gets the duplicate message with the first receipt (§5.2). |
| A payment and a deposit, or two deposits, of different students carry one journal number | Each takes the number's lock (step 6a) before it reads; the second waits, then sees the first and is refused unless "the same transfer" is ticked (pilot plan B2.2a review F1). |
| One clerk double-submits | Same form id: the stored payment is returned (§5.3). |
| Two payments allocate to the same charge | Both lock the student's fee enrolments (step 4) in id order; the second waits, re-reads outstanding and allocates what is left, the rest to advance. The over-settlement trigger is the backstop. |
| Dues generation races `ChangeClass`, `VoidEnrolment`, leaving or re-admission | People's Action holds the enrolment `FOR UPDATE`; generation asks `FOR SHARE` and waits, then reads the new state. In the other order, People waits and then `EnrolmentChangeGate` sees the new charges. |
| Two generation runs for one enrolment (job and screen) | Step 4 serialises them; the second finds nothing to add. The exclusion constraint is the backstop. |
| A refund races an allocation of the same advance | Both hold the student's fee enrolment locks (step 4); the trigger on the line's total is the backstop. |
| An archive races a posting to the same account | The lines trigger holds the account `FOR SHARE` (step 9) until the posting commits; `ArchiveAccount` holds it `FOR UPDATE` before it looks for lines. Whichever is first, the other waits, then sees it: the line is refused on the archived account, or the archive is refused as the account is in use. A posted account keeps its type, postability and party kind, and is never archived (trigger on `ledger_accounts`). |
| Month close races a posting | Close takes the period `FOR UPDATE`; a posting holds it `FOR SHARE` (ARCHITECTURE §4.2). The posting either commits before the close or is refused after it. The close checklist runs **inside** the close transaction, after the lock, so nothing slips in between check and close. |
| Many receipts at once | The receipt counter row serialises them per school for a few milliseconds each. Acceptable at one accounts office per school. |
| The same statement imported twice at once | The file hash index refuses the second. |
| Two people match the same line | Both lock the bank account row; the trigger checks totals. |
| A bill approved twice, or approved while being edited | The Action locks the bill; the second finds it approved. |

Journals cannot be row-locked by the app role (it has no UPDATE grant on them, and Postgres needs one for `FOR UPDATE` and `FOR SHARE`). Nothing here needs to: matching locks the bank account row instead. Verified at build (B3): the journals trigger's share lock on `fiscal_periods` works under `sms_app`'s grants, and a posting that waits behind a close is refused once the close commits.

---

## 6. Permissions, roles and audit

### 6.1 Permissions

Code checks permissions; each module's manifest maps roles to them (ARCHITECTURE §11). The mapping below is the default (D33). ✓ = granted.

| Permission | Accountant | Principal | School admin | Support |
|------------|:----------:|:---------:|:------------:|:-------:|
| `fees.setup.manage` (heads, schedule, calendar, concession types) | ✓ | | | |
| `fees.enrolment.manage` (plan, billing period, heads per student) | ✓ | | | |
| `fees.status.view` (who paid, due, overdue; statements) | ✓ | ✓ | ✓ | ✓ |
| `fees.payment.record` | ✓ | | | |
| `fees.payment.void` (after the day of recording) | | ✓ | | |
| `fees.charge.adjust` (ad hoc charge, cancellation request, settle leaver) | ✓ | | | |
| `fees.concession.manage` (propose) | ✓ | | | |
| `fees.concession.approve` | | ✓ | | |
| `fees.refund.request` / `fees.writeoff.request` | ✓ | | | |
| `fees.refund.approve` / `fees.writeoff.approve` / `fees.cancellation.approve` | | ✓ | | |
| `fees.reminder.manage` | ✓ | | | |
| `fees.report.view` | ✓ | ✓ | ✓ | ✓ |
| `ledger.setup.manage` (Books setup, financial year, chart, mappings) | ✓ | | | |
| `ledger.journal.view`, `ledger.report.view` | ✓ | ✓ | ✓ | ✓ |
| `ledger.journal.post` (manual journals, reversal, opening) | ✓ | | | |
| `ledger.control.override` | | ✓ | | |
| `ledger.period.close` | ✓ | | | |
| `ledger.period.reopen` | | ✓ | | |
| `ledger.budget.manage` | ✓ | | | |
| `ledger.budget.approve` | | ✓ | | |
| `payables.supplier.manage`, `payables.bill.manage`, `payables.bill.pay`, `payables.pettycash.spend` | ✓ | | | |
| `payables.bill.approve` (above the limit) | | ✓ | | |
| `payables.bill.approve_high` (above the principal's limit; pilot plan B1.1) | | | | |
| `fees.deposit.record` (record a deposit, ask for its release, void; pilot plan B2.2a) | ✓ | | | |
| `fees.deposit.approve` (approve or reject a release; pilot plan B2.4b) | | ✓ | | |
| `payables.report.view` | ✓ | ✓ | ✓ | ✓ |
| `banking.account.manage`, `banking.transfer.create`, `banking.statement.import`, `banking.reconcile` | ✓ | | | |
| `banking.report.view` | ✓ | ✓ | ✓ | ✓ |
| `settings.money.manage` (approval limit, petty cash limits, reminder schedule, receipt format) | | ✓ | ✓ | |

- **Accountant** does the work. **Principal** approves and sees everything, and holds the few powers that undo something (void later, reopen, override). **School admin** switches the modules on and off (the accountant's setup permission also switches its own module on, the first time only, at the end of setup; ruling 2026-11-15), sets the limits and sees reports, but records no money. **Support** sees, never writes money: a support session must not be able to record or void a payment.
- **Facilitator, librarian, parent, student:** nothing in this plan. A class facilitator does not see who has paid (D33).
- The accountant may void a payment **on the school day it was recorded** under `fees.payment.record` (a typing mistake noticed at once). After that day only `fees.payment.void` can (D20). The Action enforces this, not the screen.
- `payables.bill.approve_high` is held by no built-in role: a school that sets `payables.bill.principal_limit` makes its own role (the seeded pilot calls it "Director") holding it and `payables.report.view` (R50). Raising or removing the principal's limit needs it; lowering it, or setting it the first time while a live holder exists, needs only `settings.money.manage` (R49). `fees.deposit.record` and `fees.deposit.approve` are a maker and approver pair; so are `payables.bill.approve` and `payables.bill.approve_high`.
- Navigation shows a module's items only if `school_modules` has it and the user holds a permission in it.

### 6.2 What each role sees

| Role | Sees |
|------|------|
| Accountant | Every screen in §7. Home shows: today's collections, overdue total, the Needs attention count, unmatched bank lines, approvals waiting on the principal. |
| Principal | All reports and statements; the approvals inbox (concessions, refunds, write-offs, cancellations, bills above the limit, budgets); month close status; the void and reopen actions. No recording forms. |
| School admin | Fee status and all reports, read-only; module switches; money settings. |
| Support (under a grant) | What the school admin sees, read-only for money. Every request audited (`via = support`). |

### 6.3 Approvals

One mechanism (ARCHITECTURE §3.13): `$table->approvable()`, an `ApprovalRule` per document type, one guard.

| Document | Needs approval | Permission | Maker may approve own |
|----------|----------------|------------|-----------------------|
| Concession | always | `fees.concession.approve` | no |
| Charge cancellation | when the charge is part paid or more, or older than its issue month | `fees.cancellation.approve` | no |
| Write-off | always | `fees.writeoff.approve` | no |
| Refund | always | `fees.refund.approve` | no |
| Bill | above `payables.bill.approval_limit` | `payables.bill.approve` | no |
| Budget | always | `ledger.budget.approve` | no |
| Manual journal | off by default (`ledger.manual_journal.needs_approval`) (D42) | `ledger.control.override` | no |

"Maker may not approve own" holds even for a person who is both accountant and principal: a second approver must exist (D34). The principal's inbox is a read-only query over these types.

### 6.4 Audit events

Master and Config models write their diffs through `Auditable` (fee heads, schedule versions, calendar, fee enrolments and plans, concessions, suppliers, accounts, mappings, bank accounts, settings, module switches). Actions write these named events:

`fees.schedule.published`, `fees.dues.generated` (one per run, with counts), `fees.charge.added`, `fees.charge.cancelled`, `fees.cancellation.rejected` (C10a: a cancellation request rejected), `fees.concession.approved|rejected|ended`, `fees.payment.recorded`, `fees.payment.voided` (reason), `fees.receipt.reprinted`, `fees.statement.printed` (C12: a student's statement printed, with its period), `fees.refund.approved|rejected|paid|voided`, `fees.writeoff.approved|rejected`, `fees.leaver.settled`, `fees.leaver.away_settled` (C12: a student re-admitted before being settled has the months away cancelled), `fees.leaver.reissued` (C11: a re-admitted student's cancelled months charged again), `fees.charge.price_accepted` (C11: a charge priced for another class accepted as charged), `fees.discount.given` (pilot plan F2.2: a plan discount earned by paying in time, given with nobody approving it), `fees.reminder.run` (counts, not one per SMS), `ledger.template.applied`, `ledger.journal.posted` (manual and opening only; automatic postings are audited by their document), `ledger.journal.reversed` (reason), `ledger.control.overridden` (reason), `ledger.period.closed`, `ledger.period.reopened` (reason), `ledger.budget.approved`, `payables.bill.submitted|approved|rejected|voided`, `payables.bill_payment.recorded|voided`, `payables.petty_cash.recorded|voided`, `banking.transfer.recorded|voided`, `banking.statement.imported`, `banking.match.confirmed|voided`, `banking.reconciliation.completed`, `reports.exported` (which report, which period; so an export of the whole ledger is on record).

Every journal also carries `posted_by_user_id` and `posted_at`, and its source, so the audit trail of the books does not depend on `audit_events` alone.

---

## 7. Screens (staff web)

All screens are hand-written Livewire on the existing kit (`app/Platform/Ui`: data table with filters and cursor paging, form layout and fields, confirm-and-reason dialog, tabs, page header, empty state). Each calls Actions only. Every route sits under `/s/{school:slug}`, declares a permission and the `module:<key>` middleware. Model ids are `#[Locked]`. There is no delete button anywhere (O12).

The kit gains three pieces in this plan, each built with its first screen: a **money field** (typed in ngultrum, held as chhetrum), a **file upload field** (photo or PDF, with preview), and an **Export** button (Excel, PDF) on the table.

### 7.1 Fees

| Screen | Permission | What it needs |
|--------|------------|---------------|
| **Books setup** (Ledger; first run) | `ledger.setup.manage` | Three steps: financial year start month; apply the chart template; name the bank account(s) and confirm Cash on hand and Petty cash. Ends by switching `ledger` on and linking to the page that switches `fees` on. |
| Fee heads | `fees.setup.manage` | Kit table; form: name, basis, applies to, income account. Archive and restore. |
| Fee schedule | `fees.setup.manage` | Per academic year: a grid of heads by class with the monthly or one-off amount; plan discounts; the three plan totals shown as calculated (12 × and 6 ×). Draft, then Publish with an effective month. Earlier versions read-only. |
| Fee calendar | `fees.setup.manage` | Per year and plan: the instalment rows (months covered, issue date, due date). "Create default calendar". Read-only once used. |
| Fee setup by class | `fees.enrolment.manage` | A table of a section's students: plan, billing period, extra heads, concessions. Bulk "set plan for selected". Shows students still on defaults. "Generate now". |
| **Student fees** (a tab on the student) | `fees.status.view` | Balance at the top (owed, overdue, advance). Charges with status. Payments. Buttons by permission: Record payment, Add charge, Propose concession, Request refund, Request write-off. Statement as PDF. |
| **Record payment** | `fees.payment.record` | Built for the 30-second target (§7.4). |
| Receipt | `fees.status.view` | The stored PDF; Print; Reprint is audited. Void by permission and day. |
| **Fee status** | `fees.status.view` | School → class → section → student drill-down. Columns: charged, concessions, paid, outstanding, overdue, advance. Filters: year, class, section, status (paid, due, overdue), plan. Export. |
| Payments list | `fees.status.view` | All payments; filters by date, method, deposit account, clerk; search by receipt number, journal number, student. Voided ones shown struck through. |
| **Needs attention** | `fees.charge.adjust` | The worklist (§4.3): leavers to settle; re-admitted students; class corrections; enrolments with no plan chosen; advance that could be applied; reminders stopped by the SMS cap. Each row has its one action. |
| Concessions | `fees.concession.manage` | List with status; propose form. |
| Refunds and write-offs | `fees.refund.request` | Requests with status; "Mark paid" for an approved refund (method, account, reference). |
| Reminders | `fees.reminder.manage` | On or off, the schedule, the message text with placeholders, a preview of who would get one today, the log, and this month's SMS count against the cap. |
| Opening balances (students) | `fees.setup.manage` | Enter or import by Excel what each student owed or had in credit on the switch-over date. Locked once the first month is closed. |

### 7.2 Ledger, Payables, Banking

| Screen | Permission | What it needs |
|--------|------------|---------------|
| Chart of accounts | `ledger.setup.manage` | Tree; add, rename, archive, restore; the mapping keys and which account each uses. |
| Journals | `ledger.journal.view` | List with filters (date, kind, source, account, number); a journal view with its lines, source link, who and when, and its reversal if any. |
| Manual journal | `ledger.journal.post` | Draft with lines; running debit and credit totals; Post is disabled until they agree; Reverse (with reason) on a posted one. |
| Opening balances (ledger) and opening check | `ledger.journal.post` | §3.16. |
| General ledger | `ledger.report.view` | One account, a date range, opening balance, lines, running balance; drill to the journal. For control accounts, by party. |
| Trial balance | `ledger.report.view` | As of a date or for a period; drill to the general ledger. |
| Financial year and periods; **Month close** | `ledger.period.close` | The twelve months with status; the checklist (§3.15) with each result; Close; Reopen (principal, reason); the event log. |
| Budget | `ledger.budget.manage` | Grid: accounts by months or year; submit for approval. |
| Suppliers | `payables.supplier.manage` | Kit table and form; what is owed to each. |
| Bills | `payables.bill.manage` | List by status; form with photo, lines by expense account; Submit. |
| Pay bills | `payables.bill.pay` | Pick a supplier, tick bills, method, account, reference, tax deducted; payment voucher PDF. |
| Petty cash | `payables.pettycash.spend` | The float's running balance; voucher form with receipt photo; top-up (a transfer); cash count at month end. |
| **Approvals inbox** | any `*.approve` | Everything waiting for this user, with the document and its photo; Approve or Reject with reason. |
| Bank accounts | `banking.account.manage` | Bank details per money account; the statement format (parser and column map). |
| Transfers and bank adjustments | `banking.transfer.create` | Forms; list. |
| Import statement | `banking.statement.import` | Upload; preview of parsed lines with the opening and closing balance check; Import. |
| **Reconcile** | `banking.reconcile` | Two lists side by side: statement lines and uncleared ledger lines. Auto-matched pairs shown as matched; proposed pairs to confirm; pick-and-match by hand; "create the missing entry" from a statement line; Complete (difference must be zero). |

### 7.3 Reports (all exportable)

See §8. They appear under Reports in each module's navigation.

### 7.4 The payment form in detail

The exit criterion is an mBoB or MPay payment recorded, with the duplicate check and the receipt, in under 30 seconds on average.

1. Search box focused on open: student name, admission number, or a guardian's phone. Arrow keys and Enter.
2. The student's open charges appear, with siblings (students who share a guardian) offered below, unticked.
3. Fields, in tab order: amount (pre-filled with the overdue-plus-due total), method (remembers the clerk's last choice), journal number, date (today), deposit account (remembers the last for that method).
4. The duplicate check runs as the journal number field is left (§5.2).
5. The allocation is shown as the default order would do it (§3.8) and can be edited.
6. **Save and print** records the payment, opens the receipt, and returns a clean form with the search box focused.

No step needs the mouse. The whole form is one Livewire component; the receipt opens in a print view.

---

## 8. Reports and export

### 8.1 The reports

| Report | Module | Reads | Notes |
|--------|--------|-------|-------|
| Daily collection | Fees | payments | By method and deposit account, with the receipts; the cashier's day sheet. |
| Collections by period | Fees | payments, allocations | By day, month, head, class, method. |
| Outstanding by class | Fees | charges, adjustments, allocations | The under-a-minute report. With ageing columns (not due, 1–30, 31–60, 61–90, over 90 days). |
| Defaulters list | Fees | same | Overdue only, with guardian phone and last reminder. |
| Student statement | Fees | all of a student's fee rows | Running balance; ends with the tie-out to the ledger. |
| Concessions, refunds, write-offs, voided receipts | Fees | adjustments, refunds, payments | For the principal and the auditor. |
| Receipt register | Fees | payments | Every receipt number in order, including voided ones; proves no gaps. |
| **Fee income by head and class, tied to the ledger** | Fees + Ledger | charges and adjustments; ledger income accounts | By head it must equal the ledger account; by class it is the subledger. The difference is printed and must be zero (ARCHITECTURE §4.5). |
| Trial balance, general ledger, journal register | Ledger | journal lines | |
| Income and expenditure | Ledger | journal lines | By month or range, with the previous period and the budget beside it. |
| Balance sheet | Ledger | journal lines | As of a date; accumulated surplus computed (D47). |
| Cash flow | Ledger | journal lines | §8.3. |
| Budget against actual | Ledger | budget lines, journal lines | By account, month and year to date, with variance. |
| Payables: owed by supplier, ageing, due this week | Payables | bills, allocations | Ties to Accounts payable. |
| Expenses by account and by supplier; petty cash book | Payables | bills, vouchers | |
| Bank reconciliation statement; unmatched items | Banking | statements, matches, journal lines | |
| Month-end pack | Ledger | several | One PDF: trial balance, income and expenditure, balance sheet, cash flow, bank reconciliations, fee outstanding summary (D52). |

No stored balances and no summary tables (ARCHITECTURE §4.5, decision 10 and 12). Indexes: `journal_lines (school_id, account_id)` joined to `journals (school_id, entry_date)`; `journal_lines (school_id, party_kind, party_id, account_id)`; `fee_charges (school_id, student_id)`, `(school_id, enrolment_id, due_on)`; `fee_allocations (school_id, fee_charge_id)`. A school of 1,500 students makes about 110,000 journal lines a year; the outstanding report is one grouped query.

### 8.2 Export approach

- **On screen:** every report is a live query rendered as a kit table.
- **Excel:** `openspout/openspout`, already installed for the student import. Streaming writer, so a year's general ledger does not need the memory for it. Amounts are written as numbers in ngultrum with two decimals, not as text.
- **PDF:** HTML templates through one renderer for the whole system (ARCHITECTURE §8.5). Proposed library: **`dompdf/dompdf`** **(verify at build)**: pure PHP, so nothing else to install on the one server. To check before relying on it: page breaks inside long tables with a repeated header row, right-aligned figures, a school logo, and a Dzongkha school name in the header (needs an embedded font). If it fails those, the fallback is headless Chromium through `spatie/browsershot`, at the cost of a Chromium install in the container.
- **Small documents** (a receipt, a payment voucher) are rendered right after the transaction commits, in the same request, and stored in `files`. If rendering fails, the payment still stands and a `SchoolJob` retries; the screen shows the print view from the stored data meanwhile.
- **Heavy output** (a year's ledger, bulk statements, the month-end pack) is a `report_runs` row and a queued `SchoolJob` on the `reports` queue that writes a file and tells the requester on screen. Never inside a web request.
- Every export is audited (`reports.exported`).
- Every PDF carries the school name, the report title, the period, the time printed and who printed it. Layout options per school are data (logo, address lines), not templates in code.

### 8.3 How the cash flow statement is derived

Direct method (D50), with no extra bookkeeping:

- Take every journal in the period that has at least one line on a money account.
- Because a journal balances, the net movement of money in it equals the sum of its **non-money** lines (credits minus debits).
- Group those non-money lines by their account's `cash_flow_activity` (operating, investing, financing), and within each by account.
- Transfers between money accounts have no non-money lines and drop out.
- Opening journals (`kind = opening`) are left out: an opening balance is not a cash movement of the period, so the check compares with the change in the money accounts after their opening balances (amended, B1 review).

The total always equals the change in the money accounts' balances, which the report prints as its own check. Receivable lines appear as "Fees received", payable lines as "Paid to suppliers"; labels come from a small map by `system_key`, falling back to the account name.

---

## 9. Jobs and schedules

### 9.1 Jobs

Every job extends `SchoolJob`. Scheduled work is a `ForEachSchool` fan-out (built in this plan) that queues one job per active school with the module on. No scheduled closure touches tenant data. Every job is idempotent and safe to run twice.

| Job | Schedule (school's local time) | What it does | Idempotent because |
|-----|-------------------------------|--------------|--------------------|
| `GenerateDuesJob` | daily, 02:00 | Runs `GenerateDues` for each enrolment that is not void and whose billing period ended no more than sixty days ago (so a completed enrolment's last fee months are charged), in chunks; one transaction per enrolment; writes one `fees.dues.generated` audit event with counts. | §3.7 |
| `SendFeeRemindersJob` | daily, 10:00 | §9.2 | `fee_reminders` unique key |
| `EnsureNextFiscalYear` | daily | Creates the next financial year and its periods sixty days before the current one ends. | Checks before creating; the no-overlap constraint |
| `VerifyLedgerJob` | nightly | Runs `ledger:verify`; on failure raises an alert and shows a banner to the accountant. | Read-only |
| `ImportBankStatementJob` | on upload | Parses the stored file, inserts the lines, runs the matcher. | File hash and line hash |
| `MatchBankLinesJob` | after an import; after a payment is recorded with a reference | Proposes and confirms matches (§3.10). | Trigger on match totals |
| `RenderDocumentJob` | on failure of the in-request render | Renders a receipt or voucher PDF and stores it. | Skips if `receipt_file_id` is set |
| `RunReportJob` | on request | Heavy exports (§8.2). | Keyed by `report_runs.id` |
| `RebuildSmsUsageJob` | nightly | Rebuilds `sms_usage_monthly` from `notification_deliveries` and compares; a test asserts rebuild equals incremental. | Derived data |

Queues: `default` for dues and matching, `notifications` for SMS, `reports` for exports, `imports` for statements (ARCHITECTURE §8.2). Statement import is by upload only; there is no scheduled pull from a bank.

### 9.2 Overdue reminders by SMS

```
fee_reminders                                                    Fact (insert-only)
  id, school_id, student_id, guardian_id, reminder_date date, step int,
  overdue_amount bigint, oldest_due_on date, outcome (sent|skipped_cap|skipped_no_phone|failed),
  delivery_id uuid null                                           -- plain uuid, no FK (log table)
  unique (school_id, student_id, reminder_date)
```

Rule (D30):
- A student is **in arrears** when any charge is overdue (outstanding > 0 and `due_on` + grace days < today). Charges under an approval request (write-off, cancellation) are left out.
- Reminder steps are days after the oldest overdue `due_on`: default **3, 10, 20**, then every 30 days. A step is taken once.
- One SMS per student per run, to the student's **primary guardian**; if none is marked, Father, then Mother, then Guardian; the first with a phone.
- Text, from a per-school template: "Dear parent, fees of Nu. {amount} for {first name} are overdue since {date}. Please pay and share the journal number with the accounts office. {school short name}". Kept under one SMS segment where the names allow.
- Sent through `Notifier::send('fees.overdue_reminder', …)`. Fees never calls `SmsSender` directly. Nothing about the student beyond first name and amount goes in the text.
- **Cap (D31).** Before each send the job checks `sms_usage_monthly` against the school's cap: `schools.sms_monthly_cap` when the owner has set a number, else 3 × the school's active students, worked out at that moment (ruling 2026-11-15). At the cap it records `skipped_cap`, stops, and the Needs attention screen says so. Login codes are metered to the platform and never count against a school.
- Opening-balance charges take part only if the school ticks "remind for opening arrears" at switch-on (off by default), so go-live does not start with a wave of texts.
- A payment recorded the same morning is seen: the job reads balances when it runs, not from a list made earlier.
- From Stage 2 the same notification type also goes by push, and a parent with the app may then be sent push first; that is a change of the type's channels, not of this job.

---

## 10. Testing

### 10.1 Layers

| Layer | What | Where |
|-------|------|-------|
| Pure unit tests, no database | `Money`; `ExpectedCharges`; `Allocator`; every posting recipe (given this document, expect these lines), written as worked examples the accountant can read; the cash flow grouping; statement parsers against fixture files; the matcher | `tests/Unit`, `tests/Modules/*/Calculation`, `…/Posting` |
| Database invariants, as `sms_app` | Every row of §5.1 and §5.2: the attempt must fail with a database error | `tests/Modules/Ledger/InvariantsTest.php`, `tests/Modules/Fees/InvariantsTest.php`, … |
| Action tests | Each Action's happy path, each refusal as a `FieldError`, each permission | `tests/Modules/<Module>/` |
| Concurrency tests | Each race of §5.5 on two real connections (not transaction-wrapped), using a second process or `pg_advisory` hand-offs **(verify at build)** | `tests/Modules/*/ConcurrencyTest.php` |
| Screen tests | Livewire: renders for the role, refuses without the permission, tampered locked id, the payment form's double submit | `tests/Modules/*/…ScreensTest.php` |
| Guard rails | Inherited: schema conventions, model isolation, route isolation, route authorisation, screen permissions, audit coverage, Livewire tenancy, job context | `tests/GuardRails` |

### 10.2 Property test for balance

`tests/Modules/Ledger/MoneyPropertyTest.php`. A seeded generator builds a random sequence of operations over a small school and applies them through the real Actions:

*publish a schedule, set plans, generate dues on a moving date, add a concession, record a payment (single student, siblings, overpaid), void a payment, cancel a charge, write off, refund, add a bill, approve, pay, void, petty cash, transfer, bank adjustment, manual journal, reverse, close a month, reopen, replay the previous operation unchanged.*

After **every** step the same checker as `ledger:verify` asserts:
1. Total debits equal total credits, and every journal balances.
2. Fees receivable per student equals the sum of that student's outstanding charges.
3. Fees received in advance per student equals that student's unallocated payment money.
4. Accounts payable per supplier equals what is owed on that supplier's bills.
5. Every money document has exactly one journal per event and every non-manual journal has its document.
6. Journal numbers and receipt numbers have no gaps.
7. No journal is dated in a period that was closed when it was posted.
8. Replaying an operation changed nothing.

A refused operation (a closed period, an over-allocation) is a valid outcome; a broken invariant is not. CI runs a fixed set of seeds; a nightly run uses random seeds and prints the seed on failure. Each new money Action adds its operation to the generator (ARCHITECTURE §1.5, step 6); a guard-rail test fails if an Action that calls `Poster` is not registered with the generator.

A helper runs the checker after every test in the money test folders, so an ordinary Action test also fails if it leaves the books wrong.

### 10.3 Mutation testing

Introduced by this plan (ARCHITECTURE §10.3). Proposed tool: **Pest's own mutation testing** (`pest --mutate`, with `covers()` / `mutates()` on the tests) **(verify at build)**; it needs a coverage driver (PCOV or Xdebug) in CI. Scope, where a surviving mutant fails CI:

- `App\Platform\Money`
- `App\Modules\Fees\Calculation` (`ExpectedCharges`, `Allocator`, the leaver settlement and concession arithmetic) and `App\Modules\Fees\Posting`
- `App\Modules\Ledger` posting, reversal, verify and the report arithmetic
- `App\Modules\Payables\Posting`, `App\Modules\Banking\Posting` and the matcher

Screens, queries for lists, and migrations are out of scope. The minimum score is 100% of covered mutants in these namespaces; a mutant that is truly equivalent is ignored by an annotation with a written reason.

### 10.4 Guard rails to extend

| Guard rail | Addition |
|------------|----------|
| Schema conventions | Runs over the new tables unchanged. New check: every table classed Fact has either no UPDATE and DELETE grant for `sms_app`, or the freeze-except-void trigger; the list is discovered from the `Classified` attribute, not typed. |
| Architecture | Only `Ledger\` references the `Journal` and `JournalLine` models. `Poster` is not used from `Livewire\` or `Http\`. `float` banned in `Money`, `*\Posting`, `*\Calculation`, `Ledger`. `Fees`, `Payables`, `Banking` do not import each other. `SmsSender` is used only by `Platform\Notifications` and `Platform\Identity`. No numeric literal other than 0, 1 and 100 in `*\Calculation` and `*\Posting` (prices and rates are data). |
| Enum checks | The CHECK-equals-enum test covers the new enums unchanged. |
| Approvals | The discovered dataset runs every approvable model through "maker cannot approve own", "threshold" and "permission". |
| Posting coverage | Every class in a `Posting/` folder has a worked-example test and an operation in the property generator. |
| Module switches | A route walker: every route of a switchable module carries `module:<key>`; with the module off it answers 404. |
| Definer functions | The allow-list test accepts the changed `owner_usage_counts` signature (adds `sms_sent`) and still asserts five functions. |
| Audit coverage | Runs unchanged over the new Master and Config models. |
| Reports tie-out | A test per report with a control total: the report's total equals the ledger's for the same period on the demo seed. |

### 10.5 The accountant's check

Before fees go live at the pilot: the worked examples of the posting recipes (§4.4) are printed as a short document for the school's accountant to read and sign off. Before the first month is closed: the system's trial balance is compared with the accountant's own figures for that month (a Stage 1 exit criterion).

---

## 11. What later stages add

| Stage | Adds | Changes to what is built here |
|-------|------|-------------------------------|
| 2 | `fee_payment_claims` (child, amount, journal number, screenshot file); the verification queue; fee status and receipts in the app; push for reminders; `idempotency_keys` | Confirming a claim calls `RecordPayment` with the claim's id as `origin`. A claim whose journal number is already on a recorded payment is flagged by the same index. No change to charges, allocations or posting. |
| 3 | Payroll runs posting through `Poster` with `party_kind = staff`; salaries paid; statutory remittances | Mapping keys already reserved; payroll payments appear in bank matching; a `CloseChecks` entry for "payroll locked". |
| 5 | Enrichment and admissions fees; library fines | They call `ChargeCreator`. The part-month rule for enrichment is D32. |

---

## 12. Proposed task breakdown

For the plan that follows this design. Each task is sized for one implementer and ends with the suite green, PHPStan at max and Pint clean, then a review and a `/simplify` pass (the owner's standing rule). Test names are the minimum; the plan will add the refusals.

**Fees first.** Phases A to C deliver fees in real use: the platform pieces, a ledger with no screens but every invariant, then fees end to end. Phases L, E, F and G are the accounting screens. The pilot can start recording fees at the end of Phase C.

### Phase A — Platform pieces (arrive at first use)

| # | Task | Tests (names) |
|---|------|---------------|
| A1 | `school_settings` (typed keys registered in manifests; unregistered key throws) and `school_modules` with the `module:` middleware; navigation hides a module that is off | `reading an unregistered setting throws`; `a setting change is audited`; `a route of a switched-off module is not found`; `navigation omits a switched-off module` |
| A2 | `Money` value object, cast, `money()` migration macro, `Money::percentage` with rounding modes, formatting (`Nu. 14,000.00`) and amount in words; the kit's money field | `adds and subtracts without floats`; `rounds a percentage half-up to the ngultrum`; `formats and parses ngultrum`; `the money field stores chhetrum` |
| A3 | `Numbering` and `document_counters` | `numbers are gapless and per school`; `a rolled-back transaction consumes no number`; `next() outside a transaction throws`; `two concurrent callers get consecutive numbers` |
| A4 | `Files`: the table, private storage under the school prefix, signed download, image re-encoding, the kit's upload field | `a file of another school is not found`; `a download link expires`; `an upload over the size limit is refused` |
| A5 | Approvals: `approvable()` macro, `ApprovalRule`, the guard, the discovered dataset | `the maker cannot approve their own`; `approval needs the permission`; `the threshold decides who may approve` |
| A6 | `Notifier` with the SMS channel, `notification_deliveries`, `sms_usage_monthly`, `schools.sms_monthly_cap`, `ForEachSchool`, `owner_usage_counts` gains `sms_sent` | `an SMS is logged and metered to its school`; `a send at the cap is skipped`; `ForEachSchool queues one job per active school with the module on`; `rebuilt usage equals incremental`; `the owner panel shows SMS sent` |
| A7 | `Reporting`: `report_runs`, the Excel writer, the PDF renderer (library check), the kit's Export button | `exports a table to Excel with numeric amounts`; `renders a PDF with a repeated table header`; `a heavy report runs as a job and stores a file`; `an export is audited` |
| A8 | Mutation testing in CI, starting with `Money` | CI job; `no mutant survives in Money` |

### Phase B — Ledger core, no screens except Books setup

| # | Task | Tests (names) |
|---|------|---------------|
| B1 | `Ledger` module; `ledger_accounts`, mappings; the chart template and `ApplyChartTemplate` | `applies the template once`; `a mapped account cannot be archived`; `money kind only on postable asset accounts` |
| B2 | `fiscal_years`, `fiscal_periods`, `CreateFiscalYear`, `EnsureNextFiscalYear` | `creates twelve monthly periods`; `years cannot overlap`; `creates next year sixty days ahead, once` |
| B3 | `journals`, `journal_lines`, grants and triggers | the eight database tests of §5.1 |
| B4 | `Poster`: `post`, `reverse`, source idempotency, numbering, mapping resolution; `Periods`, `MoneyAccounts`, `PartyBalances` contracts | `post outside a transaction throws`; `posting the same source twice returns the same journal`; `same key with a different payload throws`; `reverse mirrors the lines and parties`; `reverse dates into the open period when the original's is closed` |
| B5 | `ledger:verify` and the property-test harness with ledger-only operations | `verify passes on an empty school`; `verify reports a control account that disagrees`; `property: random postings and reversals keep the books balanced` |
| B6 | Books setup screen; switching `ledger` on | `completes setup in three steps`; `fees cannot be switched on before setup`; `only the accountant may run setup` |

### Phase C — Fees

| # | Task | Tests (names) |
|---|------|---------------|
| C1 | `Fees` module; fee heads and concession types with seeds and screens | `seeds the default heads on switch-on`; `a head in use cannot be archived without restore`; `screens need fees.setup.manage` |
| C2 | Fee schedule versions, lines, plan terms; publish; the schedule screen with the Nu. 14,000 default | `the default schedule gives 14,000, 84,000 and 168,000`; `a published version cannot be changed`; `a class price overrides the all-classes price`; `the price for a month comes from the latest version on or before it` |
| C3 | Fee calendar and `CreateFeeCalendar` | `creates 12, 2 and 1 instalments covering the same twelve months`; `instalments of a plan cannot overlap`; `a used instalment cannot be edited` |
| C4 | `fee_enrolments`, plans, per-student heads; fee setup by class; the student Fees tab (read side) | `a fee enrolment is created with defaults`; `a plan change applies from its month`; `a selected head is charged only when assigned` |
| C5 | `ExpectedCharges` (pure), `GenerateDues`, recipe P1, `GenerateDuesJob` | `charges twelve monthly instalments as they fall due`; `a joiner in month five on half-yearly is charged two then six months`; `a move from monthly to annual charges only the uncovered months`; `running twice adds nothing`; `two runs at once add nothing twice`; `a voided enrolment is not charged`; `a leaver is not charged after the leaving month`; `a completed enrolment is still charged its last fee months, so monthly totals 168,000`; `no month before the fees start month is charged`; `a late-issued charge is not overdue on the day it is made`; `the charge posts receivable against the head's income` |
| C6 | Concessions with approval; recipe P3 | `a percent concession reduces each new charge`; `a concession does not change issued charges`; `an unapproved concession does nothing`; `the maker cannot approve` |
| C7 | `Allocator` (pure), `RecordPayment`, recipes P6 and P8, the duplicate index, form-id idempotency, advance and its later application | `allocates oldest due first then by head order`; `splits one payment across siblings`; `an overpayment becomes advance`; `the same journal number on the same account is refused with the first receipt`; `the same number on a voided payment is allowed`; `a double submit returns the same receipt`; `two clerks, one wins`; `a payment dated in a closed month is refused, then posts on today's date`; `advance is applied to the next charge` |
| C8 | Receipt numbering, the receipt PDF, the Record payment screen (§7.4), the payments list | `receipt numbers are gapless per financial year`; `a reprint is the stored file`; `records a payment by keyboard only`; `the form clears and refocuses after saving` |
| C9 | `VoidPayment` (same-day rule), release of allocations (P9), ad hoc charges and `ChargeCreator` | `voiding reverses the journal and frees the journal number`; `the accountant cannot void yesterday's payment`; `a void needs a reason`; `ChargeCreator is idempotent on its origin` |
| C10 | Charge cancellation, write-off, refund, each with approval; recipes P4, P5, P10 | `cancelling a paid charge releases the money to advance`; `a write-off needs the principal`; `a refund cannot exceed the advance`; `a refund posts when marked paid, not when approved` |
| C11 | `EnrolmentChangeGate` in People (default allows), Fees' binding, `SettleLeaver`, the Needs attention screen | `voiding an enrolment with a payment is refused`; `voiding one with no money is allowed`; `settling a leaver cancels only the unpaid later months`; `a class correction appears on the worklist` |
| C12 | Fee status (school, class, section, student) and the student statement | `status totals equal the ledger`; `overdue respects the grace days`; `the statement's closing balance equals the party balance`; `a facilitator cannot open fee status` |
| C13 | Reminders: settings, `SendFeeRemindersJob`, the Reminders screen | `sends at steps 3, 10 and 20 days once each`; `one SMS per student to the primary guardian`; `stops at the cap and says so`; `a student who paid this morning gets none`; `running the job twice sends nothing twice` |
| C14 | Fee reports and exports, including fee income tied to the ledger | `outstanding by class equals fees receivable`; `collections by method equal the deposit accounts' debits`; `fee income by head equals each income account`; `the receipt register has no gaps` |
| C15 | Student opening balances (P2, P7) with Excel import | `opening arrears post to opening equity`; `opening credit becomes advance`; `the import validates before it commits` |
| C16 | Fees in the property generator; mutation scope widened to Fees; a pilot dry run on a copy of real data | `property: random fee operations keep the books right`; `no mutant survives in Fees Calculation and Posting` |

**Fees can go live here.**

### Phase L — Ledger screens

| # | Task | Tests (names) |
|---|------|---------------|
| L1 | Chart of accounts and mappings screens | `adds, renames, archives and restores an account`; `a group account cannot be posted to` |
| L2 | Journals list and view, general ledger, trial balance, with export | `the trial balance balances`; `the general ledger's closing balance equals the trial balance line`; `a journal links to its source document` |
| L3 | Manual journals: drafts, post, reverse, control override, optional approval | `a draft that does not balance cannot be posted`; `a manual journal on a control account needs the override and a reason`; `reversing twice is refused` |
| L4 | Opening balances journal and the opening check screen | `the opening journal excludes control accounts`; `the check shows what is left on opening equity` |

### Phase E — Payables

| # | Task | Tests (names) |
|---|------|---------------|
| E1 | `Payables` module; suppliers | `supplier bank details are encrypted`; `an archived supplier is not offered` |
| E2 | Bills: draft, photo, lines, submit, approve or reject, P11, void | `a bill at the limit is approved on submit`; `a bill above it waits for the principal`; `an approved bill cannot be edited`; `a bill needs its photo to be submitted`; `lines must add up to the total` |
| E3 | Bill payments by transfer, cheque or cash; tax deducted; voucher PDF; void; P13 | `pays several bills of one supplier in one payment`; `cannot pay more than is owed`; `tax deducted goes to its payable account`; `voiding a payment reopens the bills` |
| E4 | Petty cash vouchers and the petty cash screen; P14 | `a voucher over the limit is refused`; `the running balance is the ledger balance`; `a voucher cannot overdraw the float` |
| E5 | Payables reports; the approvals inbox for every approvable type | `owed by supplier equals accounts payable`; `the inbox lists only what this user may approve` |

### Phase F — Banking

| # | Task | Tests (names) |
|---|------|---------------|
| F1 | `Banking` module; bank account details; transfers; bank adjustments; P15–P17 | `a transfer moves money between two accounts`; `a transfer to the same account is refused`; `the account number is encrypted` |
| F2 | Statement import: `StatementParser`, the generic mapped parser, preview, de-duplication | `imports a CSV and an Excel fixture`; `the same file is refused`; `an overlapping statement adds only new lines`; `a statement whose balances do not add up is refused` |
| F3 | The matcher and the Reconcile screen | `a payment with the same journal number and amount is matched and confirmed`; `same amount within three days is proposed`; `one deposit matches several receipts`; `a line cannot be over-matched`; `a voided match frees both sides` |
| F4 | Reconciliation statement and completion | `cannot complete with a difference`; `ledger balance less uncleared items equals the statement balance` |

### Phase G — Reports and close

| # | Task | Tests (names) |
|---|------|---------------|
| G1 | Income and expenditure; balance sheet. Accumulated surplus = computed prior-year surplus + 3100's posted (opening) balance | `surplus equals income less expenditure`; `the balance sheet balances with computed accumulated surplus`; `prior-year surplus rolls into accumulated surplus`; `the opening surplus on 3100 is part of accumulated surplus` |
| G2 | Cash flow (opening journals excluded) | `net cash flow equals the change in money accounts`; `a transfer between money accounts does not appear`; `an opening journal does not appear` |
| G3 | Budgets with approval; budget against actual | `one approved budget per year`; `a yearly line spreads evenly with the remainder last`; `actuals equal the ledger` |
| G4 | Month close: checklist, close, reopen, events | `cannot close with a failing check`; `cannot close out of order`; `nothing posts into a closed month`; `reopen needs the principal and a reason and is logged`; `close racing a posting leaves no journal in a closed month` |
| G5 | Month-end pack; the full property generator (every module); mutation scope complete | `the pack's figures equal the single reports`; `property: all operations`; `no mutant survives in the money namespaces` |
| G6 | Demo data for two schools with a year of fees and books (feeds foundation Task 21); the exit checklist | `ledger:verify passes on the demo`; `no report shows another school's figures` |

Estimated size: **49 tasks** (A 8, B 6, C 16, L 4, E 5, F 4, G 6). Phases A–C about 30 build days, the rest about 19: roughly **nine to ten weeks** of building. That is more than the roadmap's 6–8 weeks for this plan; the roadmap should be updated when this design is confirmed, or the later phases trimmed. Fees alone (A–C) is about six weeks. An estimate, not a measurement.

---

## 13. DEFAULT — owner to confirm

Each row is a drafted rule. Please mark each **confirm** or write the correction. "Accountant" in the last column means the school's accountant should answer (PRD §8b, `docs/questions-for-accountant.md`). All are data unless the row says otherwise.

### Fee prices and plans

| # | Rule | Default | Ask |
|---|------|---------|-----|
| D1 | Tuition price | **Nu. 14,000 a month**, the same for every class from ELC to Grade 7. The schedule can hold a different price per class. | Owner |
| D2 | Plans | Monthly Nu. 14,000 × 12; half-yearly **Nu. 84,000** × 2 (6 × 14,000); annual **Nu. 168,000** × 1 (12 × 14,000). **No plan discount** (controller ruling, 2026-11-15). Calculated amounts round half-up to the ngultrum. | Owner |
| D3 | The fee year | **Twelve fee months**, starting from the first month of the academic year. Note: the pilot's undertaking gives the session as March to December (ten months), while the annual fee is twelve times the monthly. So under this default the last two monthly instalments fall in January and February. **Ruling 2026-11-15, still a default for the owner to confirm:** this is kept because it is the safest to change. Those two instalments are the last to be issued, and each can be moved until its own issue day. The school changes it as data: the setting `fees.calendar.last_issue_month` (12 bills January and February with December), recreating the calendar while the year has no charge, or a row's own dates. Twelve fee months on the calendar year is not offered: a month before the joining month is never billed, so a March joiner would pay for ten. **To confirm before the first calendar row is used:** are the eleventh and twelfth monthly fees billed in January and February, or with December's? | Owner |
| D4 | Issue and due dates | A charge is issued on the 1st of the instalment's first month and is due on the **10th**. Half-yearly: the 10th of months 1 and 7. Annual: the 10th of month 1. No grace days. | Owner |
| D5 | Plan for a new student | **Monthly**, until the office sets another. | Owner |
| D6 | Changing plan mid-year | Allowed. The new plan applies to months not yet charged; months already charged stay as they are. | Owner |
| D7 | Enrolment period (undertaking: full year, first term, second term) | Stored as the billing period. A term-only student is charged only for that term's months, at the monthly price. | Owner |
| D8 | Fee heads seeded | Tuition, Admission, Development, Hostel, Mess, Enrichment program, Miscellaneous. **Only Tuition has a price.** A head with no price is not charged. | Owner |
| D9 | Fees for some students only | Hostel and Mess are assigned per student by the office, with a from-month and optional to-month, and billed with the student's plan. No "boarder" flag on the student. | Owner |
| D10 | Admission fee | Charged once, on a student's first enrolment at the school; not charged again on promotion or re-admission. No amount set. | Owner |
| D53 | Starting fees part-way through a year | The system bills from the **month the school switches over**. Earlier months are not billed again; what a student still owed comes in as an opening balance (D46). A charge created late (a joiner, or the first run after switch-over) is due **10 days** after it is created, never already overdue. Opening arrears get no SMS reminder unless the school asks. | Owner |

### Concessions

| # | Rule | Default | Ask |
|---|------|---------|-----|
| D11 | Concessions and scholarships | Types: Scholarship, Staff child, Sibling, Hardship. Each is a percentage or a fixed amount per month, on Tuition unless another head is chosen. Proposed by the accountant, **approved by the principal**. Shown as its own line on statements and in the books. | Owner |
| D12 | Sibling discount | **None applied automatically.** The school may grant a Sibling concession to a student by hand. | Owner |
| D13 | When a concession starts | From its start month. It does not reduce charges already issued. | Owner |

### Payments

| # | Rule | Default | Ask |
|---|------|---------|-----|
| D14 | Partial payments | Accepted, for any amount. | Owner |
| D15 | What a payment settles first | The oldest due charge first, across years; on the same due date, Tuition before other heads. The clerk can change the split on the form. | Owner |
| D16 | Paying too much | The extra is held as an advance for that student and used automatically for the next charge. | Owner |
| D17 | One transfer for several children | One payment, one receipt, split across siblings (students who share a parent record). | Owner |
| D18 | Payment methods | mBoB, MPay, other bank transfer, cheque, cash. A journal number (or cheque number) is required for all but cash. The same number cannot be used twice on the same receiving bank account; a repeated cheque number only warns (T6). | Owner |
| D19 | Payment date | The bank's date; not in the future. If that month is closed, the payment is entered into the books on today's date and keeps the bank's date on the receipt. | Accountant |
| D20 | Voiding a payment | The accountant may void on the day it was recorded. After that day only the principal may. Always with a reason; the receipt number is kept and marked VOID. | Owner |
| D51 | Cheques from parents | Recorded as received into the bank account on the day they are handed in. A bounced cheque is a voided payment. | Accountant |

### Joiners, leavers, arrears, refunds, write-offs

| # | Rule | Default | Ask |
|---|------|---------|-----|
| D21 | Joining mid-year | Charged from the month of joining. **A part month is a full month.** Once-a-year heads are charged in full. | Owner |
| D22 | Leaving mid-year | Charged up to and including the month of leaving. Unpaid charges for later months are cancelled by the accountant from a worklist. **Fees already paid are not refunded** (the pilot's undertaking says so). **Amended (pilot plan F3.1):** the rule is a setting, `fees.leaver.charged_through`: `month`, this row, is the default; `half_year` is D57. | Owner; the setting: Owner, to confirm (pilot plan R199, R209) |
| D23 | Arrears into the next year | They stay on the student's account and remain due. Nothing is copied or re-billed. Promotion is not blocked by arrears. | Owner |
| D24 | Late fee | **None.** A late fee can be added by hand as a one-off charge. | Owner |
| D25 | Refunds | Only of money held in advance (an overpayment or a duplicate payment). Always approved by the principal. Paid by transfer, cheque or cash. | Owner |
| D26 | Write-offs | Always approved by the principal, with a reason. Posted to Bad debts written off. | Owner |
| D27 | When fee income counts | When the charge is issued. An annual payment is therefore all income in the month it is charged, not spread over twelve months. | Accountant |
| D32 | Enrichment fees, part months (built in Stage 5; rule recorded now) | Joining mid-month: the full month. Leaving mid-month: that month is charged, later months are not. | Owner |

### Receipts and numbering

| # | Rule | Default | Ask |
|---|------|---------|-----|
| D28 | Numbering | Receipts `RCT-<financial year>-000001`, in sequence with no gaps, per school, restarting each financial year. Same pattern for journals (`JV-`), payment vouchers (`PV-`), petty cash vouchers (`PC-`) and refunds (`RF-`). | Accountant |
| D29 | What a receipt shows | School name, logo and address; receipt number and date; student, class and admission number; amount in figures and words; method and journal number; what it paid for, by head; the balance still owed; who received it. A5, PDF. One receipt per payment. | Owner |

### Reminders and SMS

| # | Rule | Default | Ask |
|---|------|---------|-----|
| D30 | Reminder schedule | 3, 10 and 20 days after the due date, then every 30 days while overdue. Sent at 10:00. One SMS per student, to the primary guardian (else Father, Mother, Guardian). The text names the child by first name and gives the amount. The school can change the days and the text, or switch reminders off. | Owner |
| D31 | Who pays for SMS, and the cap | Included in the platform's price up to a monthly cap of **3 messages per active student**, counted per school and set by the platform owner. At the cap, reminders stop for the month and the accountant is told. Login codes do not count. Until the owner sets a fixed number for a school, its cap follows its roll: 3 × its active students. Counted in messages: a long or non-Latin text is still one message against the cap, though the gateway bills its segments (metered for cost only; Phase A ruling, amended at C13). | Owner |

### Who may do what

| # | Rule | Default | Ask |
|---|------|---------|-----|
| D33 | Roles | Accountant records and prepares. Principal approves and sees all reports. School admin sees reports and sets limits. **Class facilitators do not see fee status.** Support access is read-only for money. Full table in §6.1. | Owner |
| D34 | Approving your own request | Never allowed, even for someone who is both accountant and principal. A school needs a second approver. | Owner |
| D40 | Bills: approval | The principal approves any bill **above Nu. 10,000**. At or below it, the accountant's submit is the approval. An approved bill may be paid without a second approval. A bill needs its photo. **Amended (pilot plan B1):** two limits. A second money setting, `payables.bill.principal_limit` (not set by default: one tier, as before), must be above the approval limit; a bill above it waits for a holder of `payables.bill.approve_high` (a director), either of whom may decide it alone (R1). Its tier is fixed by amount when it is submitted (R18). Only a director may raise or remove that limit (R49). The pilot: Nu. 10,000 and Nu. 50,000. | Accountant; the second tier: Owner, to confirm (pilot plan R1, R2, R3, R18, R49) |
| D41 | Petty cash | A float of **Nu. 10,000**. A single voucher is at most **Nu. 2,000**; anything larger is a bill. Top-ups bring the float back to its level. | Accountant |
| D42 | Manual journals | The accountant posts them without approval. They cannot touch fees receivable, advances or payables. The principal sees them in the journal register. | Accountant |
| D43 | Month close | The accountant closes. **Only the principal reopens**, with a reason, and it is logged. Months close in order. An unreconciled bank account is a warning the accountant can override with a reason. | Accountant |

### The books

| # | Rule | Default | Ask |
|---|------|---------|-----|
| D35 | Financial year | **January to December.** Bhutan's government year is July to June; we understand a private school's income year is the calendar year, and the accountant must confirm. It is a setting chosen in Books setup; it is hard to change after the first posting. | Accountant |
| D36 | Chart of accounts | The standard school template in §3.11, which the school can then change. | Accountant |
| D37 | Basis of accounting | Accrual for fees and supplier bills: income when charged, expense when the bill is approved. | Accountant |
| D38 | GST | **No tax line on fee charges** (school fees treated as outside or exempt from GST). Supplier bills are recorded at the full amount paid, with no separate tax account. If fees or any head turn out to be taxable, a tax line per head is added as data plus one more posting line. | Accountant |
| D39 | Tax deducted at source, and business income tax | When paying a supplier, the accountant may type an amount deducted; it is held in "Tax deducted at source payable" until remitted. The system holds no rate and calculates nothing. Business income tax is not calculated; the reports give the figures for filing. | Accountant |
| D44 | Banks and statements | Books setup creates one bank account, Cash on hand and Petty cash; more can be added. Statements are imported from CSV or Excel using a column map the accountant saves once per bank. Bank-specific readers are added when sample statements arrive. | Accountant |
| D45 | Automatic matching | Same journal number and same amount: matched without asking. Same amount within three days, one candidate only: proposed for the accountant to confirm. Everything else by hand. | Accountant |
| D46 | Opening balances | The school switches over on the first day of a month. The accountant enters each account's balance, each student's arrears or credit, and each unpaid supplier bill as of that day. | Accountant |
| D47 | Year end | No closing entries. Accumulated surplus is calculated by the reports. | Accountant |
| D48 | Fixed assets and depreciation | Asset accounts only. No asset register; depreciation, if any, is a manual journal. | Accountant |
| D49 | Budget | One approved budget per financial year, an amount per account, spread evenly over the months unless entered by month. Approved by the principal. | Accountant |
| D50 | Cash flow statement | Direct method (receipts and payments by kind). | Accountant |
| D52 | Reports for the board and the auditor | A month-end pack: trial balance, income and expenditure, balance sheet, cash flow, bank reconciliations, fee outstanding summary. Year end: the same for the year, plus the general ledger and the receipt register. | Accountant |

### The pilot school (pilot plan 2026-12-15)

The pilot plan `docs/superpowers/plans/2026-12-15-pilot-school-fees.md`, with its design `docs/superpowers/specs/2026-12-15-pilot-school-fees-design.md`. Every rule below is off, or unchanged, for a school that does not set it. The rulings named are in that plan's Ledger and in its build reports.

| # | Rule | Default | Ask |
|---|------|---------|-----|
| D54 | The security deposit | A family's deposit is **held as a liability per student** (2400 "Security deposits held", a student control account) from the day it is received; it is **never billed** and never income when received (R8). The accountant records it, with its own `DEP-` receipt; deposits held at switch-over come in as opening deposits (R38). On leaving (or at any time, one waiting per student, R36) the accountant asks for a **release in up to three parts**: refund to the family, kept for damages (income, 4295, R46) and used for unpaid fees (a fee payment "From the security deposit", R19, R20, no more than what is owed when asked, R27); the **principal approves** it (R9). A release is voided by the accountant on its day, after that only by the principal (R37, C-8). | Owner, to confirm (R8, R9, R19, R20, R27, R36, R37, R46; R120: deposit money used for fees can later leave as a fee refund) |
| D55 | The quarterly plan, and a plan added to a year in use | A fourth plan, **quarterly**: four instalments of three fee months, no discount by default (R40). A plan with no rows in a year that is already in use can have its rows added from the Calendar screen (R25). A plan, or a default plan, with no rows in the student's year is refused, never left to bill nobody (R41). The pilot's own dates: quarterly issued 1 March, 1 April, 1 July and 1 October, the half-year's second on 1 July, each due on the 10th (R7, R42). Each quarterly instalment is rounded once, so a year can differ from annual by up to Nu. 2 (m30). | Owner, to confirm (R7, R25, R40, R41, R42) |
| D56 | A plan discount earned by paying in time | A plan term may carry **pay-by days**. Then the instalment is issued at the full price with the offer written on it (R29), and the discount is given (P23) **only when money received in time covers the net price**, on the received-on date the clerk typed (R48); it is listed in the report **"Plan discounts given"**, which flags those entered after the last day. Money received in time is never placed on the charge beyond its net price (R28). A void or release that leaves it unearned takes it back (R30). A cancellation or write-off ends the offer (R31, as reworded by C-14, R182, R198 and C-17: see the HANDOFF). A write-off found stale because the family paid in time meanwhile is refused and the discount stays (C-17, overturning R185). **Sibling and lump-sum discounts add up on the full fee:** Nu. 1,50,000 less 5% less 5% is Nu. 1,35,000; less 10% less 5%, Nu. 1,27,500. In reports a plan discount counts with concessions, in the same account (R33). The pilot: annual 5% within 30 days (R4). | Owner, to confirm (R4, R28, R29, R31, R33, R43, R48, R177) |
| D57 | A leaver charged through the half-year | With `fees.leaver.charged_through` set to `half_year`, a leaver is charged **through the last month of the half-year they leave in**, for every plan head (R34); the half-years are the year's half-yearly calendar rows (R35), and a leaving day no such row holds is charged by the month rule (R210). Billing continues to that month. A student who comes back has months away only from the month after that half-year; a leaving day already settled keeps the first month away it was settled from when the setting changes later, but only when that first month is exactly the other rule's first month, and only for a student who came back (R208, R213; a refused or waiting request alone does not count, final review C, A1). The pilot uses it. | Owner, to confirm (R34, R35, R198, R199, R208, R209, R213) |

**57 defaults: D1 to D57.**

---

## 14. Technical decisions and their trade-offs

| # | Decision | Trade-off |
|---|----------|-----------|
| T1 | **Dues are generated by coverage months**, with a database exclusion constraint, not by instalment number. | Handles joiners, leavers, term-only enrolments and plan changes with one rule and makes double charging impossible. Cost: a cancelled month can never be re-issued automatically; it needs a reversing adjustment. Fee months must be whole calendar months. |
| T2 | **A charge is never edited or given a cancelled status**; it is reduced by insert-only adjustments. | The charge table needs no UPDATE grant and history is complete. Cost: every "what is owed" is a sum over three tables. Fine at these volumes; no stored balance to drift. |
| T3 | **A payment has lines per student and allocations per charge**; advance is whatever is unallocated. | One transfer for siblings and overpayments both fit, and the receivable and advance control accounts tie per student. Cost: more tables than "payment → student"; later use of advance posts its own small journal. |
| T4 | **Money accounts are ledger accounts** (`money_kind`); Banking only decorates them. | Fees and Payables work with no Banking module and do not depend on it. Cost: an amendment to ARCHITECTURE §4.1 (A1, A2). |
| T5 | **Payments and bills are voidable facts** (frozen columns, void set once), not strictly insert-only. | Meets O12 and frees a mistyped journal number through a partial unique index. Cost: these tables keep an UPDATE grant guarded by a trigger rather than by the absence of the grant. Journals stay strictly insert-only. |
| T6 | **The duplicate journal number check is per receiving bank account**, with a soft warning across accounts. | Assumes the journal number is issued by the bank that receives the money and is unique there; **to check against real mBoB and MPay receipts and sample statements**. Never blocks a genuine payment because another bank issued the same number. Cost: a clerk who picks the wrong account gets only the warning, not the hard stop. The alternative, one index across all accounts, is stricter but could block a real payment with no way through. **Ruling 2026-11-15:** kept for mBoB, MPay and bank transfers; cheque numbers only warn. The plan's dry run (C16) records who issues the number and whether numbers repeat, and names the index each finding gives, before go-live. |
| T7 | **Web idempotency by a form-made document id**, not an `Idempotency-Key` table. | Works with Livewire as it is; the database key does the work. Cost: `idempotency_keys` still has to be built in Stage 2 for the API (A5). |
| T8 | **People asks Fees through a core-defined gate before voiding**; leaving and class changes go to a worklist, not automatic adjustments. | People never imports Fees; no money moves as a side effect of an admin's click. Cost: the accountant has a worklist to keep clear, and one People Action gains a call (A7). |
| T9 | **Fee enrolments are created lazily by generation**, not when the student is enrolled. | No coupling from People to Fees, and it works for students enrolled before Fees was switched on. Cost: a new student has no fee record until the nightly job or the first visit to a fee screen. |
| T10 | **Income recognised on issue; no deferred income.** | Simple and matches how a small school reads its books. Cost: annual payers distort monthly income. Reversible by a mapping and one scheduled source (D27). |
| T11 | **Cash flow derived from the non-money lines of money journals**, using a per-account activity. | No extra tagging at posting time and it always ties to the bank and cash balances. Cost: a journal that mixes activities is split by account only, which is right for this chart but coarse for unusual manual journals. |
| T12 | **The fee calendar is per-year configuration, separate from the effective-dated price schedule.** | A price change mid-year cannot disturb the dates. Cost: two things to set up each year; "Create default calendar" covers the usual case. |
| T13 | **A generic column-mapped statement parser first**, bank-specific parsers later. | Reconciliation is usable before any sample arrives. Cost: reference extraction from a free-text description is weaker than a bank-specific parser, so fewer automatic matches at first. |
| T14 | **`dompdf` for PDF and Pest's mutation testing**, both to verify at build. | Nothing extra to run on the one server. Cost: dompdf's layout limits (long tables, Dzongkha font); the fallback needs Chromium. |
| T15 | **The SMS cap is on the global `schools` row.** | The owner sets it without a support grant. Cost: one more column on a global table, and the school cannot raise its own cap. |

**Least certain, in order:** T1 with D3 (twelve fee months against a ten-month session decides the calendar's shape); T6 (per-account duplicate check); T10 with D27 (income on issue); T5 (voidable facts under an UPDATE grant); T8 and T9 (the worklist and lazy fee enrolments depend on the accountant keeping up).
