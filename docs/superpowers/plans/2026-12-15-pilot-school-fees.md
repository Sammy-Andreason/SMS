# Fees and Approvals for the Pilot School Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking. Don't tick them; the controller does.

**Goal:** The pilot school's five money rules work in the system: a second bill approver above the principal, a refundable security deposit held per student, a quarterly fee plan, a lump-sum discount that must be earned by paying in time (adding up with sibling concessions on the full fee), and a leaver charged through the half-year they leave in.

**Architecture:** Every rule is a setting or a schedule term that is off until a school sets it, so a school that sets nothing keeps today's behaviour and today's tests keep their meaning. The second approver is a tier stored on the bill at submit, read by `Bill::approvalRule()`; `ApprovalGuard` is not changed. The deposit is a new pair of Fact and Master tables in Fees posting to account 2400, now a student control account, tied per student like receivable and advance; "used for fees" becomes a fee payment of a new method so the existing advance machinery carries it. The earned discount is an offer written on the charge when it is issued a pure rule, `Calculation\PlanDiscountRule`, that says whether the discount should be in force, and one Action, `SettlePlanDiscount`, that gives or takes it back wherever allocations enter or leave force.

**Tech Stack:** Laravel 13, Livewire 4 with the in-house UI kit, Postgres 17 with RLS, Pest, PHPStan max. No new package.

**Spec:** `docs/superpowers/specs/2026-12-15-pilot-school-fees-design.md`, Draft v2 after Fable's review (binding; "the spec"). Also binding where they speak: `docs/superpowers/specs/2026-11-15-fees-and-accounting-design.md` ("the fees design": D1 to D53, P1 to P19, lock order 5.5), `docs/ARCHITECTURE.md` 3.2 (money), 3.9 (gapless numbers), 3.13 (approvals), 4.2 to 4.4 (ledger invariants, the posting contract, how a module plugs in), 10.2 and 10.3 (guard rails, money integrity), and `backend/CLAUDE.md`. Where this plan departs from the spec, the row in "Plan notes" says why and the ruling carries the cost.

**Starts from:** branch `accountant-answers` in the worktree `/Users/sam/Desktop/Sam/dev/SMS-wt-answers`, after the test data round's commits. All paths below are under `backend/` unless they start with `docs/`.

## Global Constraints

- **Worktree, branch and databases.** Work only in `/Users/sam/Desktop/Sam/dev/SMS-wt-answers`, on branch `accountant-answers`. Never read or write `/Users/sam/Desktop/Sam/dev/SMS`, `SMS-wt-b` or `SMS-wt-fees`: other sessions work there.
- **Every test command is prefixed with `TEST_DB_NAME=sms_test_ans`**, for example `TEST_DB_NAME=sms_test_ans composer test -- --parallel`. **Without the prefix the run migrates `sms_test` from scratch and wipes another session's test database.** If `sms_test_ans` does not exist yet: `TEST_DB_NAME=sms_test_ans bin/setup-db.sh`.
- **The dev database is `sms_answers` only.** Before any `php artisan migrate --database=pgsql_owner` or seed, check that `backend/.env` says `DB_DATABASE=sms_answers`. Never run `migrate:fresh`, `db:wipe` or a rollback against `sms` or `sms_answers`.
- **Words.** No em dashes in any doc, comment shown to a user, or UI text. The arch test's banned word for a member of the teaching staff appears nowhere, in code, UI, keys or docs: say "facilitator". No real person's name, phone number, email or bank account number in code, seeds, tests or docs: invented ones only, in the style the seeders already use.
- **Tests first.** Each task writes its failing tests, sees them fail, then implements. The guard rails in `tests/GuardRails` are never loosened to get a change through; where this plan changes one, the task says exactly how and why it stays as strict.
- **Off by default.** Each new behaviour is reached only through a setting or schedule term whose default is "not set": `payables.bill.principal_limit` null, `fees.deposit.amount` null, `pay_by_days` null, `fees.leaver.charged_through` `month`. The one visible change for every school is that new fee calendars carry the quarterly rows.
- **House rules of the code** (`backend/CLAUDE.md`): `tenant()`, `tenantForeign()`, `enum_check()`, `money()`; models with `BelongsToSchool` and `#[Classified]`; Master and Config models `Auditable`; modules write through loaded models and use `DB` only for `transaction` and `afterCommit`; raw SQL only in `Platform` or a `Queries` directory (trigger builders in `Queries/Schema`); a module migration never calls `DB::statement`; every user-facing string through `__()` with its key in `lang/en.json`; business dates from `SchoolClock::today()`.
- **Lock order** is the fees design's 5.5 and is not changed: students `FOR KEY SHARE` in id order, every fee enrolment of the students `FOR UPDATE` in id order (the per-student lock of Fees), payments `FOR UPDATE` in id order, then the month (`Periods::lockOpen` and its kin), then document numbers, then journal numbers. Payables keeps its own: settings writes, supplier, bill, accounts, month.
- **An Action that calls the Poster carries, in the same task:** its operation in `tests/Support/Money/Operations.php`, a worked example under `tests/Modules/<Module>/Posting/`, its `SOURCE_TYPE` label `ledger.source_type.<type>` in `lang/en.json`, its entry in `tests/Support/Money/FeeDocumentChecks.php` (`expected()` and, for a numbered document, `numberProblems()`), its page in the module's `Documents/PostingExamplesPdf.php`, and any money control pair with the count bumps in `tests/GuardRails/MoneyControlsTest.php`. A model becomes `Approvable` only in the task that registers its queue and route.
- **Migrations.** Fees: `app/Modules/Fees/Database/Migrations/2026_12_10_0000NN_<sentence>.php`, continuing from the real last number (000031 when this plan was written; check again, the numbers below assume 000032 is free). Payables and Ledger: `2027_01_11_00000N_<sentence>.php` (after every existing file; `2027_01_12_*` and `2027_01_20_*` belong to other plans). New trigger bodies go in new builder methods; an old migration keeps calling the method it called.
- **Light gates, every task:** `TEST_DB_NAME=sms_test_ans composer test -- --parallel`, `composer analyse`, `vendor/bin/pint --test`, plus `npm run build` when a view or CSS changed. All green before the commit.
- **Review.** A task marked **review: yes** gets its own review after its commit and one fix round: Critical and Important findings only; minors go on the Minors list at the end of this file and are fixed together after the last task. A fix is re-reviewed only when it touched code that posts money.
- **The whole plan is one phase** for the root `CLAUDE.md` rules 2 and 4 and for the whole-phase Fable review (R47; the owner's instruction of 15 December 2026 to finish fast and simplify once at the end). So: light gates after every task, a review and one fix round after every money task, and at the plan's end the serial run, the seed sweeps, mutation testing, one whole-plan Fable review with one fix wave, then simplify. The "Phase" headings below only group the tasks.
- **Lock order tests.** Every new Action that posts or numbers gets its entry in the lock order checks (`tests/Support/LockOrder.php`, used as `VoidPaymentTest` and `RefundTest` use it), in the task that builds it.
- **Files that will conflict with main.** F2.3, F3.1 and F3.2 start with the main check (see F2.3 Step 0). Whatever it finds, the task adds the leaver files it touched to the list of that name in the Ledger at the end of this file.
- **Simplify runs once,** on the whole plan's diff after the last task (owner's instruction, 15 December 2026), not per task and not per phase. It runs once more after the browser fixes; that second pass is the controller's, outside this plan.
- **Full gates run once, at the end of the plan** (see "Plan-end gates").
- **One builder at a time; tasks run in the order of the task table.**
- **Commits** stay on `accountant-answers`: one per task with the message the task gives, plus fix commits. No `Co-Authored-By` or any other trailer. No push.
- **No questions during the build.** A judgment call is decided, written in "Rulings made during the build" with its cost if wrong, and reported at the end.
- **The demo seed files will have changed** by the time the build starts (another builder is working on `database/seeders/DemoSeeder.php`, `database/seeders/Demo/*` and `tests/Feature/Demo{Seed,Books}Test.php` now). Each seed step below says what the seed must end up holding; read the files fresh and fit the change to what is there.

## Review Focus

1. **A bill at a limit, and limits that move while bills wait.** A bill of exactly Nu. 50,000 is the principal's; one chhetrum more is a director's; a bill submitted before the limit moved keeps its tier; a maker who last moved either limit gets no automatic approval; and the principal's limit cannot be saved while nobody live can approve above it; and the principal cannot raise or remove the limit above himself. Pinned in B1.1 (`BillTierTest`) and B1.2 (`BillLimitsTest`).
2. **One bank transfer that pays the fees and the deposit together, and the same deposit typed twice.** Expected: the second entry of one journal number for the same student's deposit is refused; the same number on a fee receipt or on another student's deposit (siblings) is refused unless the accountant says it is the same transfer; a deposit never shows as fees owed or as income. Pinned in B2.2a (`RecordDepositTest`, `DepositRaceTest`).
3. **Giving back more than is held.** Two releases asked at the same moment, a deposit voided after a release took it, a release voided after its "used for fees" money settled a charge or was refunded. Expected: the held figure never goes below nothing, per student, in the books and in the subledger alike. Pinned in B2.4b (`DepositReleaseTest`, `DepositReleaseRaceTest`) and B2.5 (`VoidDepositReleaseTest`).
4. **Paying the year in full the awkward ways.** The parent pays Nu. 1,50,000 instead of Nu. 1,42,500; pays in two parts, one late; the Nu. 12,500 received in November is applied on 1 March, alone or in one pass with other held money; the cheque that earned the discount bounces, or the first of two cheques does; the student leaves after earning it. Expected: the charge is never settled beyond its amount, the discount is given exactly once and taken back exactly when the in-time money no longer covers the net price. Pinned in F2.2 (`PlanDiscountTest`) and F2.3 (`PlanDiscountLostTest`).
5. **A plan or a leaver rule that silently bills nothing, or too little.** A student put on quarterly in a year whose calendar was made before quarterly existed; a monthly payer who leaves in April under the half-year rule and must still be billed May to August. Pinned in F1.2 (`AddPlanToCalendarTest`) and F3.1 (`LeaverChargedThroughTest`).

---

## Plan notes: where the design met the code

These notes quote the spec's first draft (v1), where the conflicts were found. The spec's v2 takes every resolution below, so spec and plan now agree; the notes stay as the record of why.

| # | Conflict | Resolution | Cost if wrong |
|---|----------|-----------|---------------|
| N1 | Spec 3.2 adds `approval_tier` to the approvable trigger's `decides` columns. `compileApprovableDecided` is built with `replace: false` ("Not replaceable", `app/Platform/Database/BlueprintMacros.php:428`): a table's decides list cannot be declared again. | `bills` already has `freezeRows(when: "old.status in ('approved', 'rejected', 'void')")` (`2026_12_18_000001_confirm_opening_bills.php:35`), which freezes every column not listed, so a decided bill's tier cannot change. The new column is simply not added to `settableOnce` or `changeable`. A test updates the tier of an approved bill and expects the trigger's refusal (R13). | None: the protection is the same. |
| N2 | Spec 3.1 and 3.3 refuse a save of `principal_limit` (not above `approval_limit`; no live holder of the high permission). `SaveSetting` checks a value against its own rules only, has no hook, and is in Platform, which imports no module. The Money settings page lists every setting whose permission is exactly `settings.money.manage`, reads money with `Settings::money()` (throws on a nullable not set) and cannot clear one. The built-in principal holds `settings.money.manage` (`app/Platform/Authorization/PermissionRegistry.php:93`), so as the spec stood he could raise or clear the limit above himself and then approve (review C1). | A named Platform change: manifest key `settingGuards` (classes implementing `App\Platform\Settings\Contracts\SettingGuard`), called by `SaveSetting::many()` under the settings lock; and the Money settings page learns a nullable money field (blank is "not set"). Payables' guard holds the refusals, among them: raising or clearing the principal's limit needs `payables.bill.approve_high` (R14, R49). | Low: a Payables-only screen would leave `approval_limit` savable above `principal_limit` from the generic page. |
| N3 | `ApprovalQueuesTest` wants every Approvable model in exactly one queue. A custom role holding only the high permission gets `approvals.view` only if a registered queue carries that permission (`RoleRules` derives it from queue permissions). | A second queue, `HighBillsQueue`, with `MODELS = [Bill::class]`. The guard rail keeps "exactly one" for every other model and pins, by hand, the one model split by tier: `Bill` belongs to exactly `[BillsQueue, HighBillsQueue]` (R15). `InboxTest`'s "approvals.view is held by every role that may decide a queue, and by no other" stays untouched and green: no built-in role holds the high permission. | None. |
| N4 | `ApprovalsTest::assertApprovalRules` throws "nobody holds" when no built-in `Role` grants a rule's permission, and signs deciders in by `Role` only. | `BillFactory::approvalVariants()` gives a standard and a high bill (as `FeeAdjustmentRequestFactory` gives one per kind). For a permission no built-in role grants, the helper signs the decider in with an `AccessContext` whose `$granted` is exactly that permission (a custom role), and the "permission" step signs in every built-in role and expects the refusal. Every other step is unchanged (R16). | None. |
| N5 | Spec 4.1 moves "used for unpaid fees" to the student's advance, "which then settles what is owed through the existing `ApplyAdvance`". Advance is not a balance: it is what payment lines hold (`Outstanding::advancePerStudent`, `HeldAdvance`), and the advance tie reads those lines. A bare journal to 2100 would break the tie and `ApplyAdvance` would never see the money. | On approval the fees part becomes a `FeePayment` of a new method `deposit` ("From the security deposit"), into no money account, as an opening credit is a payment of method `opening`. P22 is keyed as that payment's record. `VoidPayment` refuses such a payment; `VoidDepositRelease` voids it (R19, R20). | Medium: a new payment method touches every place that tells real receipts from opening credits (its own task, B2.4a). |
| N6 | Spec R10 maps "kept for damages" to 4090 Miscellaneous fee income. 4090 is the Miscellaneous fee head's income account (`fees.income.miscellaneous`), and `FeeIncomeTiedToLedger` ties each head account to its charges (`app/Modules/Fees/Calculation/IncomeTie.php`): a credit that is no charge prints as a difference for ever. `SetMapping` also refuses to move a key once its account has lines, so "a mapping" understates the cost of changing it later. | `fees.deposit_kept` points at a new income account of its own, **4295 "Deposits kept for damages"** (under 4200), in the template and the data migration (R46, which replaces R10 and the earlier R21). An account of its own has no lines, so the mapping can still be moved before the first release; 4290 Sundry income usually has lines already, and a mapping whose account has lines is frozen (`app/Modules/Ledger/Queries/Schema/JournalTriggers.php:103`). | Low: an accountant who wants it elsewhere moves the mapping before the first release, or reclassifies by journal. |
| N7 | Spec 4.2: the bank reference is unique "across fee payments too". A family often pays the fees and the deposit in one transfer, which has one journal number. | The deposits' unique index carries the student, so one student cannot have one journal number on two standing deposits. The same number on a fee receipt, or on another student's deposit (siblings paid in one transfer), is refused unless the accountant ticks "the same transfer" (`same_transfer`); the fee payment form has the same tick against a deposit. Those cross checks are reads under the student's locks, not constraints (R22). Reconciling works: `Banking\Actions\MatchByHand::handle(BankStatementLine $line, array $journalLineAmounts)` takes several journal lines for one bank line; the auto-matcher will not propose it. | Medium either way: see R22. |
| N8 | Spec 5: `AddPlanToCalendar` adds "a schedule term for it to the published version (rate nothing)". The trigger `fee_schedule_plan_terms_published` refuses any insert into a published version (`app/Modules/Fees/Queries/Schema/ScheduleTriggers.php:24`). | No term row is added. `PriceVersion::rate()` already answers `'0'` for a plan with no term, and the next draft carries a term for every plan (`StartScheduleDraft` loops `FeePlan::cases()`) (R25). | None. |
| N9 | Task brief: "the CHECK change that lets `fee_charge_adjustments.kind = plan_discount` exist without a concession id". The CHECK is `(kind = 'concession') = (fee_concession_id is not null)` (`2026_12_10_000014`): it already allows any other kind without one. | Only the enum CHECK of `kind` is replaced (`replaceEnumCheck`), on `fee_charge_adjustments` and `fee_adjustment_requests`. | None. |
| N10 | Spec 6.1: a full payment of Nu. 1,50,000 in time would allocate 1,50,000, and the 7,500 discount would then break the trigger that keeps adjustments plus allocations within the charge. | In-time money is never allocated beyond the net price while the offer is open: the open amount of a charge depends on the day the money was received (`OpenCharge::openFor()`). The extra 7,500 is held in advance (R28). | Low. |
| N11 | Spec 6.1 reverses the discount with `ReverseAdjustment`, which checks `fees.charge.adjust` or `fees.cancellation.approve` itself; `VoidPayment` runs under `fees.payment.record` or `fees.payment.void`, and a custom role may hold only those. | `ReverseAdjustment::reverseWithin()` (no permission check, caller's transaction) is used by `SettlePlanDiscount`; the void's own permission is the check (R30). | None. |
| N12 | Spec 7 lists `LeaverSettlement`, `LeaverCharges`, `SettleLeaver`, `SettleAwayMonths` and `ReissueCancelledMonths`. Billing also stops at the leaving day in `ExpectedCharges.php:131` (fed by `Queries/DuesInputs.php:294`), and the leavers worklist bounds by the leaving month in raw SQL (`Queries/NeedsAttention.php:84`). Under `half_year` a monthly payer who leaves in April would never be issued May to August. | F3.1 feeds the charged-through day to `EnrolmentFacts::leftOn` in `DuesInputs`, and the worklist keeps its SQL (a superset) and filters by `LeaverCharges::toSettle()` (R34). | Medium: without it the rule works only for families who had already been billed ahead. |
| N13 | Spec 4.2 leaves the data migration's home open. It changes `ledger_accounts` and `ledger_account_mappings`, which are Ledger's tables; Fees may not write them. | The migration lives in the Ledger module, in the style of People's `2027_01_05_000004` (`EverySchool::each`, `$withinTransaction = false`, through the models so each change is audited). | None. |
| N14 | The spec numbers its recipes P18 to P23 and says P1 to P17 are the fees design's (spec line 5, table at lines 94 to 98). The fees design already has P18 (`ledger.manual`) and P19 (`ledger.opening`) (`docs/superpowers/specs/2026-11-15-fees-and-accounting-design.md:632`), and the code cites both (`app/Modules/Ledger/Actions/PostOpeningJournal.php:28`). | The spec's P20 to P23 keep their numbers. Its P18 (deposit received) is **P24** here and its P19 (opening deposit) is **P25** (R45). | None: numbers in comments and documents only. |

---

## File Structure

```
backend/
  app/Platform/Settings/Contracts/SettingGuard.php                    new seam (N2)                              (B1.2)
  app/Platform/Settings/Actions/SaveSetting.php, Livewire/MoneySettings.php, Platform/Modules/ModuleManifest.php   (B1.2)
  app/Modules/Payables/
    BillApprovalTier.php, PayablesPermission.php, module.php
    Models/Bill.php, Actions/{SubmitBill,ApproveBill,RejectBill,VoidBill,ConfirmOpeningBill,RecordOpeningBill}.php
    Support/BillLimitsGuard.php, Queries/{BillApprovals,HighApprovers}.php, Approvals/HighBillsQueue.php
    Livewire/{Approvals/Bills,Bills/Index,Bills/Show}.php + views, Routes/web.php
    Database/Migrations/2027_01_11_000001_add_approval_tier_to_bills.php
  app/Modules/Ledger/
    Templates/school_standard.php                                      2400 a student control account, 4295, two mappings (B2.1)
    Database/Migrations/2027_01_11_000002_make_2400_the_students_security_deposits.php
  app/Modules/Fees/
    module.php, FeesPermission.php, FeePlan.php, PaymentMethod.php, AdjustmentKind.php
    DepositKind.php, DepositReleaseStatus.php, LeaverChargedThrough.php
    Models/{FeeDeposit,FeeDepositRelease}.php + factories
    Actions/{RecordDeposit,VoidDeposit,RecordOpeningDeposit,RequestDepositRelease,ApproveDepositRelease,
             RejectDepositRelease,MarkDepositReleasePaid,VoidDepositRelease,AddPlanToCalendar,SettlePlanDiscount}.php
    Actions/Input/RecordDepositInput.php, Actions/Concerns/HandlesDeposits.php
    Posting/{DepositReceived,OpeningDeposit,DepositRefundPaid,DepositKept,DepositUsedForFees,PlanDiscountGiven}.php
    Queries/{DepositsHeld,PlanDiscountOffers}.php, Queries/Schema/DepositTriggers.php
    Support/DepositNumbers.php, Approvals/DepositReleasesQueue.php, Reports/SecurityDepositsHeld.php
    Documents/DepositReceiptPdf.php + resources view pdf/deposit-receipt
    Livewire/{StudentFees,OpeningBalances,Calendar,Schedule,FeeSetup}.php, Approvals/DepositReleases.php, Refunds/DepositReleases.php + views
    Calculation/{InstalmentAmount,ExpectedCharge,ExpectedCharges,PriceVersion,PriceBook,OpenCharge,Allocator,
                 CancellationPlan,LeaverSettlement,PlanDiscountRule}.php, Reports/PlanDiscountsGiven.php, Queries/{Outstanding,FeeIncome,DuesInputs,LeaverCharges,NeedsAttention}.php
    Database/Migrations/2026_12_10_000032 to 000037
  database/seeders/DemoSeeder.php, database/seeders/Demo/*            read fresh (Global Constraints)
  tests/GuardRails/{ApprovalsTest,ApprovalQueuesTest,MoneyControlsTest,ScreenPermissionsTest}.php   pinned lists, never loosened
  tests/Support/Money/{Operations,MoneyProperty,RunSubledger,FeeDocumentChecks}.php
  lang/en.json
docs/HANDOFF.md, docs/ARCHITECTURE.md, docs/superpowers/specs/2026-11-15-fees-and-accounting-design.md               (Z1)
```

## Data model

All tables are tenant tables. Fact tables use the house macros; `FactTablesTest` checks them. Every new model has a factory.

| Table (task) | Class | Columns (beyond `tenant()`) | Constraints |
|---|---|---|---|
| `bills` (B1.1, altered) | Master | + `approval_tier` enum `BillApprovalTier` (`standard`, `high`), not null, default `standard` | frozen with the row once decided, by the existing `freezeRows` (N1) |
| `fee_deposits` (B2.2a) | Fact, `freezeRows(settableOnce: ['voided_at','voided_by_user_id','void_reason'])` | id = the form's uuid; `student_id`; `kind` enum `DepositKind` (`received`, `opening`); `amount` money positive; `received_on`, `entry_date` date; `method` enum `PaymentMethod::forDeposits` (the received methods and `opening`); `deposit_account_id` to `ledger_accounts`, null; `bank_ref`, `bank_ref_key` text null; `same_transfer` bool default false; `receipt_no` text; `payer_name`, `note` text null; `recorded_by_user_id`; `recorded_at`; `payload_hash`; the three void columns | unique (school_id, receipt_no); `uniqueWhere('fee_deposits_bank_ref_once', ['school_id','deposit_account_id','bank_ref_key','student_id'], "voided_at is null and bank_ref_key is not null and method <> 'cheque'")` (the student is in it: siblings' deposits may share one transfer, R22); `uniqueWhere('fee_deposits_opening_once', ['school_id','student_id'], "kind = 'opening' and voided_at is null")`; CHECK `opening_by_method`: `(kind = 'opening') = (method = 'opening')`; CHECK `deposit_account_unless_opening`: `(kind = 'opening') = (deposit_account_id is null)`; CHECK `reference_by_method`, `reference_key_with_reference`, `entry_not_before_received`, `void_complete` worded as on `fee_payments`; index (school_id, student_id) |
| `fee_deposit_releases` (B2.4b, B2.5) | Master, `approvable(decides: ['student_id','refund_amount','damages_amount','fees_amount'])`, `freezeRows(settableOnce: the void columns and the six paid columns (`paid_on`, `paid_at`, `method`, `paid_from_account_id`, `reference`, `refund_no`), changeable: ['status'], when: "old.status in ('approved', 'paid')", exitTo: ['status' => ['paid', 'void']])`: from approval on nothing changes but the marking paid (once) and the void, so `entry_date` and `fee_payment_id` are frozen for a release that ends at `approved` too | id = the form's uuid; `student_id`; `refund_amount`, `damages_amount`, `fees_amount` money (zero allowed); `reason` text; `status` enum `DepositReleaseStatus` (`requested`, `approved`, `rejected`, `paid`, `void`); `requested_on` date; `entry_date` date null (the day P21 and P22 posted); `fee_payment_id` to `fee_payments`, null (the "from the deposit" payment); `paid_on` date null; `paid_at` timestamptz null (when it was marked paid: the same-day void rule reads it); `method` enum `RefundMethod` null; `paid_from_account_id` to `ledger_accounts`, null; `reference` text null; `refund_no` text null; the three void columns | CHECK `parts_add_up`: the three amounts sum above zero; CHECK `submitted_by_maker`; CHECK `status_as_decided` (as `fee_refunds`, with `requested` for `submitted`); CHECK `approved_has_entry`: `(entry_date is null) = (decision is distinct from 'approved')`; CHECK `fees_payment_with_fees_part`: `fee_payment_id is null or fees_amount > 0`; CHECK `paid_complete`, `paid_as_marked`, `reference_by_method`, `void_complete` as `fee_refunds`; CHECK `paid_only_with_refund`: `paid_on is null or refund_amount > 0`; unique (school_id, refund_no); index (school_id, status); trigger `fee_deposits_held` (below) |
| `fee_payments` (B2.4a, altered) | Fact | `method` gains `deposit` | `replaceEnumCheck('method', PaymentMethod::class)`; CHECK `deposit_account_unless_opening` replaced by `(method in ('opening', 'deposit')) = (deposit_account_id is null)` |
| `fee_schedule_plan_terms`, `fee_plan_instalments`, `fee_enrolment_plans` (F1.1, altered) | Config | `plan` gains `quarterly` | `replaceEnumCheck('plan', FeePlan::class)` on each |
| `fee_schedule_plan_terms` (F2.1, altered) | Config | + `pay_by_days` smallint null | CHECK `pay_by_days_range`: null or 0 to 366; CHECK `pay_by_needs_rate`: `pay_by_days is null or discount_rate > 0`; frozen once published by the existing `fee_schedule_plan_terms_published` trigger |
| `fee_charges` (F2.1, altered) | Fact, insert-only | + `plan_discount_amount` money positive null; `plan_discount_rate` numeric(9,6) null; `plan_discount_by` date null (the offer, set when the charge is issued) | CHECK `plan_discount_offer_complete`: all three null or none; CHECK `plan_discount_on_plan_charge`: `plan_discount_amount is null or (basis = 'plan' and plan_discount_amount < amount)` |
| `fee_charge_adjustments`, `fee_adjustment_requests` (F2.2, altered) | Fact, Master | `kind` gains `plan_discount` | `replaceEnumCheck('kind', AdjustmentKind::class)` on each (N9) |

**Trigger `fee_deposits_held`** (`App\Modules\Fees\Queries\Schema\DepositTriggers::createHeldCheck()`, on `fee_deposits` after update and on `fee_deposit_releases` after insert or update): it first locks the student's fee enrolments, as `SettlementTriggers::chargeCheck` locks before it sums, so a writer that skipped the Action's locks still queues; then, for the row's student, the deposits not voided less every part of the releases in `requested`, `approved` or `paid` is never below nothing; raised as `restrict_violation` with the name in the message, as `SettlementTriggers` does.

**Posting recipes.** Mapping keys: `fees.deposit` (2400, student control, `DepositReceived::HELD`), `fees.deposit_kept` (4295 "Deposits kept for damages", `DepositKept::INCOME`), `fees.advance` and `fees.receivable` (existing).

| | Class::method | Keyed as (source type, id, event) | Debit | Credit | Dated |
|---|---|---|---|---|---|
| P24 | `DepositReceived::request` | `fees.deposit`, the deposit, `recorded` | the money account | 2400 (student) | entry date |
| P25 | `OpeningDeposit::request` | `fees.deposit`, the deposit, `recorded`; `PostingKind::Opening` | Opening balance equity | 2400 (student) | switch-over date |
| P20 | `DepositRefundPaid::request` | `fees.deposit_release`, the release, `paid` | 2400 (student) | the money account | paid on |
| P21 | `DepositKept::request` | `fees.deposit_release`, the release, `kept` | 2400 (student) | `fees.deposit_kept` | approval day |
| P22 | `DepositUsedForFees::request` | `fees.payment`, the "from the deposit" payment, `recorded` (as P7 is keyed) | 2400 (student) | Fees received in advance (student) | approval day |
| P23 | `PlanDiscountGiven::request` | `fees.adjustment`, the adjustment, `applied` (through `AdjustmentJournal::request`) | the head's concession account | Fees receivable (student) | the entry date of the payment, or the day of the advance pass, that earned it |

Voids reverse through `Poster::reverseSource` (deposits, releases) or `Poster::reverse` (the payment's journals, an adjustment's). A journal is unique on (school, source type, source id, source event) (`app/Modules/Ledger/Database/Migrations/2026_12_02_000007_create_journals_table.php:40`), and P20 and P21 share a source type and id, so each reversal has its own event: a deposit's is `voided`, a release's refund is `refund_voided` and its damages `kept_voided`; an adjustment's is `reversed`. A reversal is never dated before its original (`LedgerPoster::reverse`, `ledger.reversal.before_original`).

---

## Phase B1: a second approver above the principal (Tasks B1.1 to B1.3)

### Task B1.1: the tier on the bill, and who may decide it

**Review: yes** (it decides who approves a bill).

**Files:**
- Create: `app/Modules/Payables/BillApprovalTier.php`, `app/Modules/Payables/Database/Migrations/2027_01_11_000001_add_approval_tier_to_bills.php`.
- Modify: `app/Modules/Payables/{module.php,PayablesPermission.php}`, `Models/Bill.php`, `Actions/{SubmitBill,ApproveBill,RejectBill,VoidBill,ConfirmOpeningBill,RecordOpeningBill}.php`, `Livewire/Bills/Show.php`, `Queries/BillApprovals.php`, `Database/Factories/BillFactory.php`, `lang/en.json`, `tests/GuardRails/{ApprovalsTest,MoneyControlsTest}.php`, `tests/Support/Money/{Operations,MoneyProperty}.php`.
- Test: `tests/Modules/Payables/BillTierTest.php`.

**Interfaces:**
- Consumes: `ApprovalRule`, `ApprovalGuard::needsApproval()` and `assertMayDecide()` (unchanged), `Settings::moneyOrNull()`, `Settings::lastChangedBy()`, `Settings::lockWrites()`, `DecidesBills::lockDecidable()`.
- Produces:
  - `enum BillApprovalTier: string { Standard = 'standard'; High = 'high'; }` with `permission(): string` (`payables.bill.approve` or `payables.bill.approve_high`) and `static for(Money $amount, ?Money $principalLimit): self` (High exactly when the limit is set and the amount is above it).
  - `PayablesPermission::BILL_APPROVE_HIGH = 'payables.bill.approve_high'`, label key `permission.payables.bill.approve_high` ("Approve bills above the principal's limit"), in the manifest's `permissions`, in **no** `roleGrants`.
  - Setting `payables.bill.principal_limit`: `['type' => 'money', 'default' => null, 'nullable' => true, 'permission' => PermissionRegistry::SETTINGS_MONEY]`; `Bill::PRINCIPAL_LIMIT_SETTING`.
  - `bills.approval_tier` (data table); `Bill::$approval_tier` cast to the enum, default attribute `standard`, not fillable.
  - `Bill::approvalRule()`: `new ApprovalRule($this->approval_tier->permission(), self::APPROVAL_LIMIT_SETTING)`.
  - `Bill::scopeAwaitingDecisionBy(Builder $query, string $userId, array $tiers)` (`$tiers`: `list<BillApprovalTier>`, an empty list matches nothing); `BillApprovals::waiting(?BillApprovalTier $only = null): Builder` (the tiers the signed-in user may decide, narrowed to `$only`); `BillApprovals::waitingFor(string $userId, array $tiers = [BillApprovalTier::Standard, BillApprovalTier::High]): array`.
  - Money control pairs in the manifest: `['payables.bill.manage', 'payables.bill.approve_high']`.
  - Every door a decider walks through takes either tier (review I8; the tier's own permission is then asked under the bill's lock): `VoidBill::handle` (`app/Modules/Payables/Actions/VoidBill.php:75`) asks `requireAny(BILL_MANAGE, BILL_APPROVE, BILL_APPROVE_HIGH)`; `ConfirmOpeningBill::handle` (`ConfirmOpeningBill.php:38`) asks `requireAny(BILL_APPROVE, BILL_APPROVE_HIGH)` and takes the user id from it; the bill page's photo abort (`Livewire/Bills/Show.php:59`) lets `BILL_APPROVE_HIGH` through. The page's route stays on `can:payables.report.view` (`Routes/web.php:43`): a director's role must hold that too (B1.2's refusal text says so, B1.3 seeds it).
  - No new error key: a holder of the wrong tier's permission is refused as today's non-holder is (`AuthorizationException` at the Action's first check, or `ApprovalRefused::PERMISSION`, shown as `approvals.refused.permission`).

- [ ] **Step 1: Write the failing tests** (limits in the tests: `approval_limit` Nu. 10,000, `principal_limit` Nu. 50,000, set straight on `SchoolSetting`; the director is a user whose access is built with `$granted = ['payables.bill.approve_high']`).

```php
// BillTierTest
it('keeps one tier while payables.bill.principal_limit is not set: a bill of Nu. 64,800 waits for the principal as today');
it('approves a bill of Nu. 10,000 on submit, tier standard');
it('sends a bill of exactly Nu. 50,000 to the principal and one of Nu. 50,000.01 to a holder of payables.bill.approve_high');   // Review Focus 1
it('refuses the principal approving or rejecting a high bill, and lets a director approve it: P11 posts under the director\'s name');
it('refuses a director who holds only approve_high deciding a standard bill');
it('lets either of two directors decide, and refuses the second decision with payables.bill.not_submitted');                     // R1
it('never lets a maker decide a high bill, even holding approve_high');
it('keeps the tier of a bill already waiting when the principal\'s limit is raised, lowered or cleared');                       // Review Focus 1
it('makes a bill of Nu. 500 wait when one of its makers last changed payables.bill.principal_limit');                          // spec 3.2, R18
it('refuses a change of approval_tier on an approved, a rejected and a void bill at the database');                            // N1
it('voids an approved high bill only for a holder of approve_high who is none of its makers, signed in with a role holding only approve_high and payables.report.view');   // I8: the door of VoidBill::handle
it('refuses a holder of approve_high alone voiding an approved standard bill, and the principal voiding an approved high one');
it('makes a bill above the principal\'s limit wait as high even when approval_limit was written at or above principal_limit straight in the table');
it('marks an opening bill of Nu. 64,800 high and confirmation_required, and only a high approver confirms it, through the door of ConfirmOpeningBill::handle');   // I8
it('lists a waiting bill only to those who may decide its tier');                                                              // BillApprovals::waiting, waitingFor
it('gives every bill written before the migration the tier standard');
it('grants payables.bill.approve_high to no built-in role, and offers it as a tick on the Roles screen');
```

- [ ] **Step 2: Change the guard rails so they stay strict (they fail until Step 4).**
  - `ApprovalsTest`: `BillFactory::approvalVariants()` returns the plain factory and one with `approval_tier` high; the test's pinned expectation gains `$rules[Bill::class]` toBe `['payables.bill.approve', 'payables.bill.approve_high']`. In `assertApprovalRules`, when no built-in `Role` grants the rule's permission: the "permission" step signs in a user holding every `Role` and expects `ApprovalRefused::PERMISSION`; the "may decide" step signs in a user whose `AccessContext` has `$granted = [$rule->permission]` and `$staff = true` (N4). The `LogicException` "nobody holds" stays for a permission that is also not offered on a role (`RoleRules`).
  - `MoneyControlsTest`: `Bill` is listed per tier as `FeeAdjustmentRequest` is per kind (`Bill::class.':standard'`, `':high'`); approvers count 7 becomes 8 and the list gains `payables.bill.approve_high`; `toContain` gains `['payables.bill.manage', 'payables.bill.approve_high']`; pairs count 14 becomes 15; `$limits` gains `'payables.bill.principal_limit' => 'payables.bill.manage'`.
- [ ] **Step 3: Run** `TEST_DB_NAME=sms_test_ans composer test -- tests/Modules/Payables/BillTierTest.php tests/GuardRails/ApprovalsTest.php tests/GuardRails/MoneyControlsTest.php`. Expected: FAIL.
- [ ] **Step 4: Implement.**
  - Migration: `enum_check('approval_tier', BillApprovalTier::class)->default('standard')`, not null. The column joins neither list of the existing `freezeRows` (N1). `down()` drops it.
  - `SubmitBill`: under `lockWrites()` and the bill lock, the tier is `BillApprovalTier::for($locked->total_amount, $this->settings->moneyOrNull(Bill::PRINCIPAL_LIMIT_SETTING))`, written in the same save that sets `submitted`. The bill waits when `needsApproval($locked, $locked->makers())` says so, **or** any maker is `lastChangedBy(Bill::PRINCIPAL_LIMIT_SETTING)`, **or** the tier is high (a high bill always waits, whatever the approval limit holds: a seed or a direct write may have left the two limits out of order). The tier is by amount only: who moved a limit changes whether it waits, never which tier decides.
  - `RecordOpeningBill`: the same tier rule before the insert, and `confirmation_required` true on the same two conditions.
  - `ApproveBill`, `RejectBill`, `ConfirmOpeningBill`, `VoidBill::decide()` (the `Approved` case): wherever `PayablesPermission::BILL_APPROVE` is asked for a given bill, ask `$bill->approval_tier->permission()` instead; and the three doors named under Interfaces. Grep `BILL_APPROVE` across `app/Modules/Payables` and class every hit in the task report: asks for a given bill (tier's permission), a door (either), or a screen of the standard tier (unchanged). `DecidesBills::lockDecidable()` needs no change (the guard reads the rule).
  - `Operations.php` and `MoneyProperty`: the property school (R44) sets `principal_limit` to three times the approval limit and has a `director` (a staff user with a custom role holding only `payables.bill.approve_high`; `signInDirector()`); `approveBill`, `rejectBill`, `voidBill` and `confirmOpeningBill` sign in the decider of the bill's tier (`signInDeciderOf(Bill $bill)`); a new count `bills sent to a director` joins the counts the run must reach. Update the run's pinned summary or fingerprint if it pins one.
  - Run `php artisan migrate --database=pgsql_owner` on `sms_answers` (the roles sync registers the new permission).
- [ ] **Step 5: Light gates**, then commit `feat(payables): a bill above the principal's limit waits for a holder of payables.bill.approve_high`.
- [ ] **Step 6: Review:** the tier at submit under the settings lock, every place that asked `payables.bill.approve` for a bill (the report's list of hits, doors included), the scope's tier filter, the two guard rail edits (as strict as before), the property run reaching a director's approval. One fix round.

---

### Task B1.2: saving the two limits

**Review: yes** (it decides which approvals exist at all).

**Files:**
- Create: `app/Platform/Settings/Contracts/SettingGuard.php`, `app/Modules/Payables/Support/BillLimitsGuard.php`, `app/Modules/Payables/Queries/HighApprovers.php`.
- Modify: `app/Platform/Modules/ModuleManifest.php` (key `settingGuards`), `app/Platform/Settings/Actions/SaveSetting.php`, `app/Platform/Settings/Livewire/MoneySettings.php` and its view, `app/Modules/Payables/module.php`, `lang/en.json`, `tests/Platform/Settings/MoneySettingsTest.php`.
- Test: `tests/Platform/Settings/SettingGuardTest.php`, `tests/Modules/Payables/BillLimitsTest.php`.

**Interfaces:**
- Consumes: `AccessContext::currentCan()` (as `SaveSetting` reads the saver; a job or the console is refused there already), `App\Platform\Authorization\Contracts\RoleHolders::activeCounts()` (school role id to the number of staff not archived), `SchoolRoles::grantsOf(array $roleIds)`, `Settings::lockWrites()`, the settings' fresh readers.
- Produces:
  - `interface SettingGuard { public function check(array $values, Settings $settings): void; }`: `$values` is the changed keys of the guard's module with their new values (`array<string, mixed>`); it throws `FieldError` named by a setting key. Manifest key `settingGuards`: a list of class names, each implementing it (refused when the manifest is read otherwise).
  - `SaveSetting::many()`: inside its transaction, after `lockWrites()` and the write-once check and before any write, for each module owning a changed key (the key's prefix), each of its guards is resolved from the container and called with that module's changed values. Also here: `null` for a key with no stored row is **no change** (today `SaveSetting.php:61` counts it as one, writes a row and sets `lastChangedBy`, which would make the Money settings page, saved with the principal's limit left blank, mark its saver as the limit's last changer).
  - Money settings page: a nullable money setting loads as blank when not set (`moneyOrNull`), saves blank as `null`, and shows the placeholder `settings.money.not_set` ("Not set").
  - `HighApprovers::exist(): bool`: whether any role in `RoleHolders::activeCounts()` grants `payables.bill.approve_high`.
  - `BillLimitsGuard` (registered in Payables' manifest), each refusal a `FieldError` on the setting's key:

| When | Field (setting key) | Error key | Text |
|---|---|---|---|
| `principal_limit` is being set and is not above the approval limit as it will be | `payables.bill.principal_limit` | `payables.bill.principal_limit.not_above_approval_limit` | "The principal's limit must be above the approval limit." |
| `approval_limit` alone is being changed to at or above a set principal's limit | `payables.bill.approval_limit` | `payables.bill.approval_limit.not_below_principal_limit` | "The approval limit must be below the principal's limit." |
| `principal_limit` is being set to a value (not cleared) and `HighApprovers::exist()` is false | `payables.bill.principal_limit` | `payables.bill.principal_limit.no_high_approver` | "Nobody can approve bills above this limit yet. First make a role, for example Director, that holds \"Approve bills above the principal's limit\" and may see bills (the payables reports permission), and add a staff member with that role." |
| `principal_limit` is set now and is being **raised or cleared**, and the saver does not hold `payables.bill.approve_high` (R49) | `payables.bill.principal_limit` | `payables.bill.principal_limit.raise_needs_high_approver` | "Only someone who may approve bills above the principal's limit can raise or remove it." |

Lowering the limit is free to whoever may save money settings. Setting it for the first time (from not set) is too, provided the third row passes. So the principal cannot lift the tier above himself and then approve (review C1).

- [ ] **Step 1: Write the failing tests.**

```php
// SettingGuardTest (a fixture guard on a fixture setting)
it('calls a module\'s guard with only that module\'s changed values, under the settings lock, before anything is written');
it('saves nothing of a batch when a guard refuses one key');
it('refuses a manifest whose settingGuards names a class that is no SettingGuard');
// MoneySettingsTest (added)
it('shows a nullable money setting blank while it is not set, saves a figure, and clears it again when emptied');
// BillLimitsTest
it('refuses a principal\'s limit of Nu. 10,000 against an approval limit of Nu. 10,000, and takes Nu. 10,000.01');
it('refuses raising the approval limit to Nu. 50,000 while the principal\'s limit is Nu. 50,000');
it('takes both limits changed together when the new pair is in order, and refuses the pair when it is not');
it('refuses setting the principal\'s limit while no staff member who is not archived holds payables.bill.approve_high');   // Review Focus 1
it('takes Nu. 50,000 once a Director role holds the permission and one live staff member holds the role');
it('does not count an archived director, nor a role that holds the permission but nobody holds');   // R17
it('refuses the principal raising the principal\'s limit from Nu. 50,000 to Nu. 1,00,000, and clearing it');                          // Review Focus 1, C1, R49
it('lets a director who holds approve_high and settings.money.manage raise it and clear it, and then bills above Nu. 10,000 go to the principal again');
it('lets the principal lower it from Nu. 50,000 to Nu. 30,000, and set it for the first time while a live director exists');
it('still refuses the principal after he lowers it and tries to raise it back');
it('does not record a last changer, nor write a row, when the page is saved with the principal\'s limit left blank and never set');
it('refuses every one of these to a user without settings.money.manage');
```

- [ ] **Step 2: Run** the three files. Expected: FAIL.
- [ ] **Step 2a: Change the guard rail so it stays strict.** `MoneyControlsTest`: the manifest gains the pair `['payables.bill.approve', 'payables.bill.approve_high']` (the party the limit limits, and the only one who may lift it), `toContain` gains it, and the pairs count 15 becomes 16. Beside `$limits` the test pins a second hand-written list, `$lifted = ['payables.bill.principal_limit' => ['payables.bill.approve', 'payables.bill.approve_high']]`: for each, the pair must be declared and a save that raises the setting by a user without the second permission must be refused. First read `RoleRules::moneyPairs()` and its callers and confirm what a pair does to a role that holds both; the seeded Director role holds `approve_high` and not `approve`, so it is on the right side either way. If a pair turns out to refuse a built-in role, record it as a build ruling and keep the pinned `$lifted` list without the manifest pair.
- [ ] **Step 3: Implement.** The guard reads the value it was not handed with the settings' fresh reader, so it compares what will be stored. `HighApprovers` lives in `Queries` and names only Platform classes.
- [ ] **Step 4: Light gates** (`npm run build`), then commit `feat(settings): a module may guard its settings; Payables keeps the principal's limit above the approval limit and decidable`.
- [ ] **Step 5: Review:** the guard runs under the lock for every caller of `SaveSetting` (the page, a seeder, a test), raise and clear against the saver's own permissions, the nullable money field and the null-is-no-change rule, the holder count. One fix round.

---

### Task B1.3: where the tier shows, the director's inbox, and the pilot's director

**Review: yes** (the approval queues and who sees an approve button).

**Files:**
- Create: `app/Modules/Payables/Approvals/HighBillsQueue.php`.
- Modify: `app/Modules/Payables/{module.php,Routes/web.php}`, `Approvals/BillsQueue.php`, `Livewire/Approvals/Bills.php`, `Livewire/Bills/{Index,Show}.php` and their views, `lang/en.json`, `tests/GuardRails/ApprovalQueuesTest.php`, `tests/GuardRails/ScreenPermissionsTest.php` (only if its floor of list screens counts routes), `database/seeders/DemoSeeder.php` and `database/seeders/Demo/*`, `tests/Feature/Demo{Seed,Books}Test.php`.
- Test: `tests/Modules/Payables/HighBillsScreenTest.php`.

**Interfaces:**
- Consumes: B1.1's `BillApprovals::waiting(?BillApprovalTier)`, B1.2's `HighApprovers::exist()`, `ModuleQueue`, `SaveSchoolRole::handle(array $data, ?SchoolRole $role)`, `SaveStaff::handle(array $data, ?Staff $staff)`.
- Produces:
  - `HighBillsQueue extends ModuleQueue`: `MODELS = [Bill::class]`, `KEY = 'payables.bills_high'`, `PERMISSION = PayablesPermission::BILL_APPROVE_HIGH`, `ROUTE = 'payables.approvals.high'`; `count()` is `BillApprovals::waiting(BillApprovalTier::High)->count()`. `BillsQueue::count()` becomes `waiting(BillApprovalTier::Standard)->count()`. Manifest `approvals => [BillsQueue::class, HighBillsQueue::class]`.
  - Route `payables.approvals.high` (`/payables/approvals/high`, `can:payables.bill.approve_high`, `module:payables`): the same `Approvals\Bills` component, told its tier by a route default; `payables.approvals` lists standard bills only. The component's four row actions (`Livewire/Approvals/Bills.php:70` to `82`: photo, approve, reject, confirm) are fixed to `BILL_APPROVE` today; each takes the component's tier's permission instead (review I8). A nav entry in group `home` with `permission => 'payables.bill.approve_high'`.
  - Lang: `approvals.queue.payables.bills_high` and `payables.nav.approvals_high` "Bills above the principal's limit"; `payables.bill.status.waiting_high` "Waiting for a director"; `payables.bills.no_high_approver` "A bill is waiting above the principal's limit, but nobody can approve it now. Add a staff member with a role that may approve such bills."
  - Bills list: a submitted high bill shows `payables.bill.status.waiting_high`; the banner `payables.bills.no_high_approver` shows to `payables.bill.manage` holders while a high bill waits and `HighApprovers::exist()` is false. Bill page: Approve, Reject and Confirm buttons show only to a holder of `$bill->approval_tier->permission()` who is none of its makers. Who approved is named as today (page and `VoucherPdf`).

- [ ] **Step 1: Write the failing tests.**

```php
// HighBillsScreenTest
it('gives a custom Director role holding only payables.bill.approve_high the approvals inbox, with the one queue "Bills above the principal\'s limit"');   // N3
it('counts a high bill in the director\'s queue and never in the principal\'s, and a standard bill the other way round');
it('shows the principal a high bill as "Waiting for a director", with no approve or reject button');
it('opens /payables/approvals/high only with payables.bill.approve_high, and lists no standard bill there');
it('names the director who approved on the bill page and on the payment voucher');
it('lets a director whose role holds approve_high and payables.report.view open the bill page and its photo, and approve, reject and confirm from the high queue\'s row actions');   // I8
it('shows a director whose role lacks payables.report.view the queue but refuses the bill page');
it('warns on the bills list when a high bill waits and nobody live can approve it');
// DemoSeedTest (added; read the file fresh)
it('seeds a Director role holding payables.bill.approve_high and payables.report.view, without payables.bill.approve, and one invented director with an email who reaches the inbox');   // R50
it('leaves payables.bill.approval_limit at its default Nu. 10,000 and sets payables.bill.principal_limit to Nu. 50,000');
it('has the Nu. 64,800 book order approved by the director, and the repairs and audit bills by the principal');
```

- [ ] **Step 2: Change the guard rail so it stays strict.** `ApprovalQueuesTest` "every approvable model belongs to one inbox queue": every model still has exactly one owner, except the models named in a list pinned in the test, `[Bill::class => [BillsQueue::class, HighBillsQueue::class]]`, whose owners must equal that list exactly (N3, R15). `InboxTest` is not edited: its query count of 6 for the principal and its `approvals.view` test must pass as they are.
- [ ] **Step 3: Run** the files. Expected: FAIL.
- [ ] **Step 4: Implement,** then the seed: the Director role (`payables.bill.approve_high`, `payables.report.view`, and whatever the inbox and a file link need that `RoleRules` does not already give every staff role: read `PermissionRegistry::EVERY_STAFF_ROLE` fresh) and the director are made before the limit is saved (B1.2's guard needs a live holder; the limit is set for the first time, so the seeding principal or admin may save it); the seed's override of `approval_limit` to Nu. 50,000 is removed; the book order is approved signed in as the director, the other two as the principal. Seed `sms_answers` again as the seeder's own instructions say.
- [ ] **Step 5: Light gates** (`npm run build`), then commit `feat(payables): the director's approvals queue, the tier on the bill screens, and the pilot's director`.
- [ ] **Step 6: Review:** nobody sees a button they would be refused on and nobody is refused on a button they see (the director's whole path: inbox, queue, row actions, bill page, photo, void), the two queues never count one bill twice, the guard rail edit, the seed's order. One fix round.

**B1 end:** nothing runs here but the task gates (simplify and the full gates are at the end of the plan; the plan is one phase, R47).

---

## Phase B2: the security deposit (Tasks B2.1 to B2.6; B2.2 and B2.4 are in two parts)

### Task B2.1: account 2400 becomes the students' security deposits

**Review: yes** (it changes a ledger account's kind and adds mappings in every school).

**Files:**
- Create: `app/Modules/Ledger/Support/SecurityDepositsAccount.php`, `app/Modules/Ledger/Console/SecurityDepositsCommand.php` (`ledger:security-deposits --school=<slug>`, a `SchoolCommand` as `ledger:verify` is), `app/Modules/Ledger/Database/Migrations/2027_01_11_000002_make_2400_the_students_security_deposits.php`.
- Modify: `app/Modules/Ledger/Templates/school_standard.php`, `lang/en.json` (mapping labels), every existing test that pins the standard chart (the number of control accounts, the mappings list, a manual journal that picks 2400), `tests/Feature/DemoSeedTest.php` where it pins the standard school's name of 2400 (line 344 when this plan was written; read fresh). The pilot's chart already names 2400 "Security deposits held" and opens it at nothing (`database/seeders/Demo/PilotChart.php:79`, `DemoBooks.php:76`), so the seed itself needs no change here.
- Test: `tests/Modules/Ledger/SecurityDepositsAccountTest.php`.

**Interfaces:**
- Consumes: `ApplyChartTemplate::template()`, `SetMapping::keys()` and `fits()`, `EverySchool::each()`, the models `LedgerAccount` and `AccountMapping` (Auditable), the account trigger that refuses a change of type, control flag or party kind once the account has lines (`Queries/Schema/JournalTriggers.php:88`).
- Produces:
  - Template rows `['2400', 'Security deposits held', AccountType::Liability, null, true, PartyKind::Student, null, null, CashFlowActivity::Operating]` and, new, `['4295', 'Deposits kept for damages', AccountType::Income, '4200', true, null, null, null, CashFlowActivity::Operating]`; mappings `'fees.deposit' => '2400'` and `'fees.deposit_kept' => '4295'` (N6, R46).
  - `SecurityDepositsAccount::convert(): ?string` for the current school: `null` when done or already done; otherwise the reason it left the school alone, one of `no_chart`, `no_2400`, `not_a_plain_liability` (archived, a group, another type, or carrying a party or system key already), `has_lines`. When it converts: `is_control` true and `party_kind` student on 2400; the name becomes "Security deposits held" only while it is still "Refundable deposits held"; the mapping `fees.deposit` is created; and `ensureKeptAccount()` runs: where the school has no `fees.deposit_kept` mapping, an income account "Deposits kept for damages" is added under the school's 4200 group at the first free code of 4295 to 4299 and mapped (a school with no 4200 group, or none of those codes free, gets no kept account: `convert()` still succeeds, the log line says so, and a release with a damages part is refused there until the accountant maps the key on the Mappings screen). Everything through the models, in one transaction, the account held `FOR UPDATE`. A school whose 2400 has lines is left exactly as it is.
  - The migration runs `convert()` in `EverySchool::each` (`$withinTransaction = false`) and writes one `Log::warning('ledger.security_deposits.left_alone', [...])` per school left alone, with its reason. `down()` does nothing.
  - The spec's remedy for a 2400 with lines ("its accountant must reverse those lines first") cannot work: a reversal adds lines, and the trigger refuses the change while any line exists (R24). So `SecurityDepositsAccount::addSeparate(): LedgerAccount` gives such a school its own account instead: coded the first free of 2410 to 2499, named "Security deposits held", a postable liability, student control, with `fees.deposit` pointed at it, and `ensureKeptAccount()` as above; 2400 and its old figure are not touched. The command `ledger:security-deposits --school=<slug>` runs `convert()` and, when it answers `has_lines`, `addSeparate()`; it prints what it did. The migration never calls `addSeparate()`: a school that takes no deposits gets no new account.

- [ ] **Step 1: Write the failing tests.**

```php
it('gives a new school 2400 "Security deposits held" as a student control account, fees.deposit on it, and fees.deposit_kept on a new income account 4295 "Deposits kept for damages"');
it('converts an existing school whose 2400 has no journal lines, and audits the account change, the new account and the two mappings');
it('keeps the name of a 2400 the school renamed');
it('leaves alone, and reports has_lines for, a school whose 2400 carries an opening figure posted or any other line');
it('leaves alone a school with no chart, with no account coded 2400, or whose 2400 is archived, a group or not a liability');
it('adds 4295 to an existing school and maps fees.deposit_kept to it; takes 4296 where 4295 is used; adds none, and says so, where the school has no 4200 group');
it('lets the accountant move fees.deposit_kept on the Mappings screen while its account has no lines');   // R46
it('changes nothing when run a second time');
it('gives a school whose 2400 has lines its own account 2410 through ledger:security-deposits, maps fees.deposit to it, and leaves 2400 as it was');
it('still answers has_lines after the lines on 2400 are reversed: a reversal adds lines');                                          // R24
it('offers both keys on the Mappings screen, each only with accounts of its kind');
it('never lets a manual journal post to 2400 without a student once it is a control account');
```

- [ ] **Step 2: Run** the file. Expected: FAIL.
- [ ] **Step 3: Implement.** Record in the build's rulings what `sms_answers` answered for the demo schools.
- [ ] **Step 4: Light gates**, then run the migration on `sms_answers`. Commit `feat(ledger): account 2400 is the students' security deposits, with its two mappings`.
- [ ] **Step 5: Review:** nothing changes in a school with lines on 2400, the template and `SetMapping::keys()` agree, the new account's place in the income statement and the pinned chart tests (account counts go up by one). One fix round.

---

### Task B2.2a: a deposit received, and its tie to the books

**Review: yes** (posts P24, numbers a document).

**Files:**
- Create in `app/Modules/Fees/`: `DepositKind.php`, `Models/FeeDeposit.php` and its factory, `Actions/RecordDeposit.php`, `Actions/Input/RecordDepositInput.php`, `Actions/Concerns/HandlesDeposits.php`, `Posting/DepositReceived.php`, `Queries/DepositsHeld.php`, `Support/DepositNumbers.php`, migration `2026_12_10_000032_create_fee_deposits_table.php`.
- Modify: `module.php`, `FeesPermission.php`, `PaymentMethod.php` (`forDeposits()`), `Actions/RecordPayment.php`, `Actions/Input/{RecordPaymentInput,CheckedPayment}.php`, `Queries/DuplicateReference.php`, `DuplicateWarningKind.php`, `Livewire/Payments/Record.php` and its view (the tick), `Ledger/{FeesSubledgerChecks,FeesAccountUsage,FeesSourceReferences}.php`, `Support/FeesSourceLink.php`, `Documents/PostingExamplesPdf.php`, `FeesServiceProvider.php` (morph alias `fees.deposit`), `lang/en.json`, `tests/GuardRails/{MoneyControlsTest,ScreenPermissionsTest}.php`, `tests/Support/Money/{Operations,MoneyProperty,RunSubledger,FeeDocumentChecks}.php`.
- Test: `tests/Modules/Fees/RecordDepositTest.php`, `tests/Modules/Fees/DepositRaceTest.php`, `tests/Modules/Fees/Posting/DepositReceivedTest.php`.

**Interfaces:**
- Consumes: `FeeEnrolmentLocks::students()` and `feeEnrolmentsOf()`, `EnsureFeeEnrolment` (as `RecordPayment::ensureFeeEnrolments()` uses it), `DepositAccounts::assertTakes()`, `Periods::lockOpenOrToday()`, `Numbering::formatted()`, `FormId::replayOrRun()`, `Calculation\BankRefKey::normalise()`, `Poster::post()`, `ChartAccounts::idForMapping()` (answers null when the key is not mapped), `PerStudentTie`.
- Produces:
  - Permissions `fees.deposit.record` (`FeesPermission::DEPOSIT_RECORD`; accountant) and `fees.deposit.approve` (`FeesPermission::DEPOSIT_APPROVE`; principal). `DEPOSIT_APPROVE` joins `FeesPermission::APPROVE` and the manifest's `together` set `permission.fees.approve_all` (the Fees approvals screens are one set of ticks); the pinned list in `ScreenPermissionsTest` "grants the Fees approve permissions to exactly the same roles" gains it. Money control pair `['fees.deposit.record', 'fees.deposit.approve']`.
  - Settings: `fees.deposit.amount` (`money`, `nullable`, default null, `settings.money.manage`: it shows on the Money settings page, B1.2); `fees.deposit.format` (`string`, default `DEP-{FY}-{000000}`, rules `$numbered`, `settings.money.manage`) (R39). `DepositNumbers::COUNTER = 'deposit'`, `DepositNumbers::FORMAT = 'fees.deposit.format'`.
  - `RecordDepositInput` (readonly): `id`, `studentId`, `Money amount`, `CarbonImmutable receivedOn`, `PaymentMethod method`, `depositAccountId`, `?string bankRef`, `bool sameTransfer`, `bool postOnToday`, `?string payerName`, `?string note`.
  - `RecordDeposit::handle(RecordDepositInput $in): FeeDeposit` (`fees.deposit.record`; `AUDIT = 'fees.deposit.recorded'`; `REFERENCE_INDEX = 'fee_deposits_bank_ref_once'`). Locks, in the house order: the student `FOR KEY SHARE`, the fee enrolment made where there is none, the student's fee enrolments `FOR UPDATE`, then the month (`lockOpenOrToday`), then the `deposit` number, then the journal's. It writes the row and posts P24. It bills nothing and writes no charge.
  - Refusals of `RecordDeposit` (field | key): `form|fees.deposit.not_set_up` (no `fees.deposit` mapping); `amount|fees.deposit.amount_positive`; `method|fees.deposit.method_invalid` (not a received method); `received_on|fees.deposit.date_in_future`; `received_on|fees.deposit.before_switch_over`; `received_on|fees.deposit.period_closed` and `fees.deposit.period_missing`; `deposit_account_id|fees.deposit.deposit_account_invalid` and `fees.deposit.deposit_account_kind`; `bank_ref|fees.deposit.reference_required`; `bank_ref|fees.deposit.reference_used` (a standing deposit **of the same student**, not a cheque, into the same account with the same key; the message names its receipt; also the answer after the index refused a racing insert; the tick never lets this through); `bank_ref|fees.deposit.reference_on_deposit` (a standing deposit of **another** student with the key, unless `sameTransfer`: siblings paid in one transfer; the message names the receipt and the student); `bank_ref|fees.deposit.reference_on_receipt` (a standing fee payment found by `DuplicateReference::standing()`, unless `sameTransfer`; the message names the receipt and says to tick "the same transfer"); `student_id|fees.deposit.student_not_enrolled`, `fees.deposit.no_fee_calendar`, `fees.deposit.fees_not_started`; `form|fees.deposit.changed`, `fees.deposit.id_invalid`, `fees.deposit.id_voided`.
  - `RecordPayment`: `RecordPaymentInput` gains `bool $sameTransfer = false` (in the payload hash only when true, so forms in flight replay as before). `checkFacts()` refuses `bank_ref|fees.payment.reference_on_deposit` when a standing deposit, not a cheque, into the same account has the key, unless `sameTransfer`. `DuplicateReference::lookup()` reports such a deposit as a warning of the new kind `DuplicateWarningKind::Deposit`, and the payment form then shows the tick.
  - `DepositReceived::SOURCE_TYPE = 'fees.deposit'`, `EVENT = 'recorded'`, `HELD = 'fees.deposit'`; `DepositReceived::request(string $depositId, string $studentId, string $moneyAccountId, Money $amount, CarbonImmutable $entryDate, string $description): PostingRequest`.
  - `DepositsHeld::perStudent(): array<string, Money>` (what the books should hold: deposits not voided, less the parts of releases that have posted; B2.4b and B2.5 add the releases) and `DepositsHeld::available(string $studentId): Money` (deposits not voided, less every part of releases that hold).
  - `FeesSubledgerChecks::DEPOSIT = 'fees.deposit_per_student'`: a third tie, `new PerStudentTie(self::DEPOSIT, DepositReceived::HELD, 'fees.verify.deposit_differs', 'held', fn (): bool => FeeDeposit::query()->exists(), DepositsHeld::perStudent(...), $this->balances, $this->books)`, **added to the list only when `ChartAccounts::idForMapping('fees.deposit')` answers an account**. `PartyBalances::balances()` throws a `LogicException` for a key the school has not mapped (`app/Modules/Ledger/Support/LedgerPartyBalances.php:54`), and B2.1 leaves some schools without the mapping on purpose, so an unconditional tie would crash `ledger:verify` there every night (review I5). In a school without the mapping the check instead reports one finding, `fees.verify.deposit_not_set_up`, exactly when a `FeeDeposit` exists (it cannot through the Action; it is the backstop).
  - `Concerns\HandlesDeposits` (a trait for the deposit Actions): `lockStudent(string $studentId): void` (the student `FOR KEY SHARE`, then the student's fee enrolments `FOR UPDATE`, through `FeeEnrolmentLocks`), `heldAccountId(): string` (the `fees.deposit` mapping, or the refusal `form|fees.deposit.not_set_up`), and `nextNumber(CarbonImmutable $on): string` (the `deposit` counter).
  - `FeeDocumentChecks::numberProblems()` counts the `deposit` counter over `fee_deposits.receipt_no` of kind `received`.
  - `FeesAccountUsage` counts a money account any deposit was paid into; `FeesSourceReferences` gives a deposit's `bank_ref_key`; `FeesSourceLink` leads `fees.deposit` to the student's fees page.

- [ ] **Step 1: Write the failing tests.**

```php
// RecordDepositTest
it('records a deposit of Nu. 12,500 by bank transfer: receipt DEP-2026-000001, the bank debited and Security deposits held credited for the student');
it('never shows the deposit as fees owed, as advance, on the fee statement or in the collection reports');                          // R8
it('numbers deposits from their own gapless counter per financial year, apart from RCT receipts');
it('refuses an amount of nothing, a date in the future or before the switch-over, cash into a bank account, and a transfer with no journal number');
it('refuses the same journal number on a second standing deposit of the same student into the same account, naming the first receipt, tick or no tick; a cheque number never refuses');   // Review Focus 2
it('refuses a sibling\'s deposit carrying a journal number already on a brother\'s deposit, then records it once "the same transfer" is ticked');   // Review Focus 2, I6, R22
it('refuses a journal number that is on a standing fee receipt, then records it once "the same transfer" is ticked');              // Review Focus 2, R22
it('refuses a fee payment whose journal number is on a standing deposit until the payment form ticks the same transfer');
it('posts on today\'s date for a closed month when asked, and refuses with fees.deposit.period_closed otherwise');
it('returns the deposit already recorded when the form is sent twice, and refuses another payload under its id');
it('refuses a student with no enrolment, and makes the fee enrolment of one who has none');
it('refuses with fees.deposit.not_set_up while the school has no fees.deposit mapping');
it('needs fees.deposit.record: the principal, a facilitator and support are refused');
it('ties deposits held per student to account 2400 in both directions, and finds a deposit whose journal is missing');
it('runs ledger:verify clean in a school with no fees.deposit mapping and no deposit, and reports fees.verify.deposit_not_set_up, without throwing, when a deposit row exists there');   // I5
it('takes its locks in the house order: student, fee enrolments, month, deposit number, journal number');                          // LockOrder
// DepositRaceTest (RaceConnection, as PaymentConcurrencyTest)
it('lets one of two clerks saving one journal number as one student\'s deposit at the same moment win, and tells the other the first receipt');
it('serialises a fee payment and a deposit of one student carrying one journal number: the second is refused without the tick');
// Posting/DepositReceivedTest
it('P24: a deposit of Nu. 12,500 received by transfer debits the bank and credits Security deposits held for the student');
```

- [ ] **Step 2: Change the guard rails so they stay strict.** `MoneyControlsTest`: `toContain` gains `['fees.deposit.record', 'fees.deposit.approve']`, pairs count 16 becomes 17. `ScreenPermissionsTest`: the pinned `FeesPermission::APPROVE` list gains `fees.deposit.approve`.
- [ ] **Step 3: Run** the files. Expected: FAIL.
- [ ] **Step 4: Implement.** Property operation `take a deposit` (`RecordDeposit`, weight 2), `MoneyProperty::$deposits`, the third tie in `RunSubledger`, `FeeDocumentChecks` (a journal per deposit; the `deposit` counter gapless). Migrate `sms_answers`.
- [ ] **Step 5: Light gates** (`npm run build`), then commit `feat(fees): a security deposit received, numbered and tied per student to the books`.
- [ ] **Step 6: Review:** the lock order, the three reference checks and what the tick lets through, the tie in both directions and in a school without the mapping, nothing of a deposit in fees owed. One fix round.

---

### Task B2.2b: voiding a deposit, and its receipt

**Review: yes** (reverses P24; the same-day void rule).

**Files:**
- Create in `app/Modules/Fees/`: `Actions/VoidDeposit.php`, `Documents/DepositReceiptPdf.php` and the view `pdf/deposit-receipt.blade.php`.
- Modify: `lang/en.json`, `tests/GuardRails/MoneyControlsTest.php`, `tests/Support/Money/{Operations,MoneyProperty,FeeDocumentChecks}.php`.
- Test: `tests/Modules/Fees/VoidDepositTest.php`, `tests/Modules/Fees/DepositReceiptTest.php`.

**Interfaces:**
- Consumes: B2.2a's `FeeDeposit`, `HandlesDeposits`, `DepositReceived`; `SameDayRule::permission()`, `Poster::reverseSource()`, `Periods::lockReversalDay()` (as `VoidPayment` picks the reversal's day), the receipt's frame (`Documents/ReceiptPdf.php`, `printHtml()`).
- Produces:
  - `VoidDeposit::handle(FeeDeposit $deposit, string $reason): void` and `allows(FeeDeposit $deposit): bool`: `$this->sameDay->permission($deposit->recorded_at, FeesPermission::DEPOSIT_RECORD, FeesPermission::DEPOSIT_APPROVE)`; `EVENT = 'voided'`; `AUDIT = 'fees.deposit.voided'`. Refusals: `reason|fees.deposit.void.reason_required`, `deposit|fees.deposit.void.already_voided`, `deposit|fees.deposit.void.released` (B2.4b gives it meaning: what the student would hold after the void is less than their releases in `requested`, `approved` or `paid`). Reverses with `Poster::reverseSource(DepositReceived::SOURCE_TYPE, $id, DepositReceived::EVENT, $reason, self::EVENT)`; the receipt number is kept, the journal number is free again.
  - `DepositReceiptPdf::render(FeeDeposit $deposit): string` and `printHtml()`: A5, on the receipt's frame; the school, "Security deposit receipt", the number and date, the student with class and admission number, the amount in figures and words, the method and journal number, "Refundable when the student leaves, less damages and unpaid fees.", who received it; a voided one is marked VOID. It is rendered when asked and never stored (R23).

- [ ] **Step 1: Write the failing tests.**

```php
// VoidDepositTest
it('voids a deposit with a reason: the accountant on the day it was recorded, the principal after; P24 is reversed and the number kept');
it('refuses a blank reason, a second void, the accountant on the day after, and a facilitator at any time');
it('lands the reversal on the deposit\'s entry date while that month is open, and on today when it is closed');
it('frees the journal number for a new deposit of the same student');
it('keeps the deposits tie at nothing after the void');
it('takes its locks in the house order');                                                                                           // LockOrder
// DepositReceiptTest
it('prints a deposit receipt with the amount in words and the refund sentence, and marks a voided one VOID');
```

- [ ] **Step 2: Change the guard rail so it stays strict.** `MoneyControlsTest`: the same-day list `toContain` gains `['fees.deposit.record', 'fees.deposit.approve']`; same-day void calls 5 becomes 6 and distinct pairs 4 becomes 5.
- [ ] **Step 3: Run** the files. Expected: FAIL.
- [ ] **Step 4: Implement.** Property operation `void a deposit` (`VoidDeposit`, weight 1); `FeeDocumentChecks` expects the void's journal.
- [ ] **Step 5: Light gates** (`npm run build`), then commit `feat(fees): a deposit can be voided, and its receipt printed`.
- [ ] **Step 6: Review:** the same-day rule, the reversal's day, the number kept. One fix round.

---

### Task B2.3: opening deposits, on the screen and in the import

**Review: yes** (posts P25 against opening balance equity).

**Files:**
- Create: `app/Modules/Fees/Actions/RecordOpeningDeposit.php`, `app/Modules/Fees/Posting/OpeningDeposit.php`.
- Modify: `app/Modules/Fees/Import/{OpeningRow,OpeningRowValidator,OpeningSheetReader}.php`, the job that commits the import, `Livewire/OpeningBalances.php` and its view, `Queries/OpeningBalances.php` (`entries()` lists deposits too), `Documents/PostingExamplesPdf.php`, `lang/en.json`, `tests/Support/Money/{Operations,FeeDocumentChecks}.php`.
- Test: `tests/Modules/Fees/OpeningDepositTest.php`, additions to `tests/Modules/Fees/OpeningImportTest.php`, `tests/Modules/Fees/Posting/OpeningDepositTest.php`.

**Interfaces:**
- Consumes: `Concerns\RecordsOpeningBalance` (its locks and `lockEnrolment()`; not its "one opening entry a student" check, which is for arrears and credits), `OpeningBalancesLock`, `RecordOpeningCredit::COUNTER` and `FORMAT` (the `OPN-` counter), `Ledger\Queries\OpeningReads::system()` (checked: it sums the lines of every journal of kind `opening`, and of the reversal of one, per account, so P25 and its void are counted with no change there).
- Produces:
  - `RecordOpeningDeposit::handle(string $studentId, Money $amount, ?string $enrolmentId = null): FeeDeposit` (`fees.setup.manage`; `AUDIT = 'fees.opening.deposit'`; R38): a `fee_deposits` row of kind and method `opening`, no money account, no reference, received and entered on the switch-over date, numbered from the `OPN-` counter (opening documents share it; `DEP-` numbers stay for deposits received and, from B2.4b, the "from the deposit" payments), posted P25. `FeeDocumentChecks::numberProblems()` counts the `OPN-` counter over opening charges, opening credits and `fee_deposits.receipt_no` of kind `opening` together. Refusals: `form|fees.deposit.not_set_up`; `amount|fees.opening.amount_positive` (the existing key); `student_id|fees.opening.no_enrolment`; `student_id|fees.deposit.opening.already_entered` (the index `fee_deposits_opening_once` is the backstop); the opening lock's own refusal once the switch-over month is closed.
  - `OpeningDeposit::request(string $depositId, string $studentId, Money $amount, CarbonImmutable $switchOver, string $description): PostingRequest`, `PostingKind::Opening`, keyed as P24 is.
  - Import: a third amount column `deposit` (optional). A row needs at least one of owed, credit and deposit; owed and credit still never together; a deposit is an amount above nothing with at most two decimals; a student whose opening deposit is entered already is refused on the row. `OpeningRow` gains `public ?Money $deposit`. The commit records each row's arrears or credit as today, then its deposit.
  - Opening balances screen: a "Deposit held" field beside owed and credit, and the entries list shows opening deposits with a Void action (`VoidDeposit`, B2.2b).

- [ ] **Step 1: Write the failing tests.**

```php
// OpeningDepositTest
it('enters an opening deposit of Nu. 12,500: an OPN number, Opening balance equity debited and Security deposits held credited for the student, dated the switch-over date');
it('lets a student have opening arrears and an opening deposit, and refuses a second opening deposit');
it('counts opening deposits in the opening check: 20 students at Nu. 12,500 make Nu. 2,50,000 on 2400, and the difference against a typed Nu. 2,50,000 is nothing');   // spec 4.3
it('refuses once the switch-over month is closed, and without fees.setup.manage');
it('voids an opening deposit, reversing P25, and then takes a new one');
// OpeningImportTest (added)
it('imports a row with only a deposit, a row with arrears and a deposit, and refuses a row with owed and credit together as before');
it('refuses a row whose student already has an opening deposit, naming the column');
// Posting/OpeningDepositTest
it('P25: an opening deposit of Nu. 12,500 debits Opening balance equity and credits Security deposits held for the student');
```

- [ ] **Step 2: Run** the files. Expected: FAIL.
- [ ] **Step 3: Implement.** Property operation `record an opening deposit` (`RecordOpeningDeposit`, weight 1).
- [ ] **Step 4: Light gates** (`npm run build`), then commit `feat(fees): opening deposits per student, typed or imported`.
- [ ] **Step 5: Review:** the opening journal kind and date, the opening check's figures, the import's row rules. One fix round.

---

### Task B2.4a: a fee payment may come from the deposit (the payment method)

**Review: yes** (a new payment method changes what counts as money received).

**Files:**
- Create: migration `2026_12_10_000033_let_a_fee_payment_come_from_the_deposit.php` (the `fee_payments` row of the data table).
- Modify in `app/Modules/Fees/`: `PaymentMethod.php` (case `Deposit`), `Models/FeePayment.php` and its factory (state `fromDeposit()`), `Actions/VoidPayment.php`, `lang/en.json`, `tests/Support/Money/FeeDocumentChecks.php`, and each place found in Step 3's sweep.
- Test: `tests/Modules/Fees/DepositPaymentMethodTest.php`.

**Interfaces:**
- Consumes: every reader of `PaymentMethod::Opening`, `isReceived()`, `needsReference()` and `depositKind()`.
- Produces:
  - `PaymentMethod::Deposit = 'deposit'` (label `fees.payment.method.deposit` "From the security deposit"): `needsReference()` false, `depositKind()` null, `isReceived()` false. No form offers it; only B2.4b's approval writes one.
  - `VoidPayment`: a payment of method `deposit` is refused (`payment|fees.payment.void.from_deposit`, "This payment came from the security deposit. Void the deposit release instead."), and `allows()` answers false for it (R20).
  - `FeeDocumentChecks::numberProblems()` leaves payments of method `deposit` out of the `RCT-` count and counts their `receipt_no` with the `deposit` counter, together with `fee_deposits.receipt_no` of kind `received`.

- [ ] **Step 1: Write the failing tests** (the payment is made by the factory state; nothing posts in this task).

```php
// DepositPaymentMethodTest
it('lets fee_payments hold method deposit with no money account and no reference, and still refuses one with a money account');
it('offers "From the security deposit" on no payment form, and refuses RecordPayment given it');
it('keeps a payment of method deposit out of the receipt register, the daily collection, collections by period and the bank line links');
it('counts its line\'s unallocated money as the student\'s advance: Outstanding, ApplyAdvance, the statement and the advance tie read it as they read an opening credit');
it('refuses VoidPayment on it, and shows no Void button');                                                                          // R20
it('labels it "From the security deposit" on the statement and the payments list');
```

- [ ] **Step 2: Run** the file. Expected: FAIL.
- [ ] **Step 3: Implement.** The sweep: find every use of `PaymentMethod::Opening`, `isReceived()`, `needsReference()` and `depositKind()`. Where an opening credit is left out because it is not money received (collections, daily collection, the receipt register, the record payment form's methods, bank line links, `FeesSourceReferences`), a `deposit` payment is left out too. Where an opening credit is treated as a payment whose line holds advance (`Outstanding`, `ApplyAdvance`, refunds, the statement, the advance tie), a `deposit` payment is treated the same. List each place and its side in the task report. Migrate `sms_answers`.
- [ ] **Step 4: Light gates** (`npm run build`), then commit `feat(fees): a fee payment may come from the security deposit`.
- [ ] **Step 5: Review:** the sweep's list, side by side with the opening credit's; nothing received is double counted. One fix round.

---

### Task B2.4b: asking for a release and deciding it

**Review: yes** (an approval; posts P21 and P22).

**Files:**
- Create in `app/Modules/Fees/`: `DepositReleaseStatus.php`, `Models/FeeDepositRelease.php` and its factory, `Actions/{RequestDepositRelease,ApproveDepositRelease,RejectDepositRelease}.php`, `Posting/{DepositKept,DepositUsedForFees}.php`, `Approvals/DepositReleasesQueue.php`, `Livewire/Approvals/DepositReleases.php` and its view, `Queries/Schema/DepositTriggers.php`, migration `2026_12_10_000034_create_fee_deposit_releases_table.php` (the table and `DepositTriggers::createHeldCheck()`).
- Modify: `Actions/Concerns/HandlesDeposits.php`, `Queries/{DepositsHeld,FeeApprovals}.php`, `Ledger/FeesCloseChecks.php`, `Livewire/Approvals/Index.php` (a third tab), `module.php` (`approvals`), `Routes/web.php`, `FeesServiceProvider.php` (morph alias `fees.deposit_release`), `Support/FeesSourceLink.php`, `Documents/PostingExamplesPdf.php`, `lang/en.json`, `tests/GuardRails/MoneyControlsTest.php`, `tests/Platform/Approvals/InboxTest.php`, `tests/Support/Money/{Operations,MoneyProperty,FeeDocumentChecks}.php`.
- Test: `tests/Modules/Fees/DepositReleaseTest.php`, `tests/Modules/Fees/DepositReleaseRaceTest.php`, `tests/Modules/Fees/Posting/{DepositKeptTest,DepositUsedForFeesTest}.php`.

**Interfaces:**
- Consumes: B2.2a's locks (`HandlesDeposits`) and `DepositsHeld::available()`, B2.4a's `PaymentMethod::Deposit`, `ApprovalGuard::assertMayDecide()`, `ApplyAdvance::lockHeld(string $studentId, CarbonImmutable $on): array` and `applyLocked(string $studentId, CarbonImmutable $on, array $held): int`, `HeldAdvance` (`lineId`, `paymentId`, `receivedOn`, `held`), `Outstanding::openCharges()`, `Periods::lockOpen()`, `DepositNumbers`, `FormId`.
- Produces:
  - `enum DepositReleaseStatus` with `holding(): list<self>` (`requested`, `approved`, `paid`) and `holdingValues()`, as `RefundStatus` has.
  - `FeeDepositRelease implements Approvable`: rule `new ApprovalRule(FeesPermission::DEPOSIT_APPROVE)`, maker `submitted_by_user_id`, no approval amount. Auditable writes `fees.deposit_release.requested`, `.approved`, `.rejected`, `.paid`, `.voided`.
  - `RequestDepositRelease::handle(string $studentId, Money $refund, Money $damages, Money $fees, string $reason, ?string $id = null): FeeDepositRelease` (`fees.deposit.record`). Posts nothing; from now on its parts are held. It may be asked at any time, not only for a leaver (R36). Refusals: `form|fees.deposit.release.nothing` (all three nothing); `form|fees.deposit.release.more_than_held` (the parts exceed `DepositsHeld::available()`); `form|fees.deposit.release.open_request` (one of the student's still waits); `fees_amount|fees.deposit.release.more_than_owed` (above what the student owes now); `damages_amount|fees.deposit.release.kept_account_missing` (a damages part and no `fees.deposit_kept` mapping); `reason|fees.deposit.release.reason_required`; `form|fees.deposit.release.changed` and `fees.deposit.release.id_invalid`.
  - `ApproveDepositRelease::handle(FeeDepositRelease $release): FeeDepositRelease` and `RejectDepositRelease::handle(FeeDepositRelease $release, string $reason): FeeDepositRelease`: the guard first (never the maker); refused unless it still waits (`decision|fees.deposit.release.not_requested`); a rejection needs its reason (`reason|fees.deposit.release.reject_reason_required`) and frees the parts.
  - Approving, in one transaction, dated the school's today, in this order and no other (review I7: `RecordDeposit` takes the `deposit` number before the journal's, and both are counter rows held to commit, `app/Platform/Numbering/Numbering.php:18`; the other order here would deadlock against it):
    1. locks: the student, the fee enrolments, the release `FOR UPDATE`, `ApplyAdvance::lockHeld()` when there is a fees part, `Periods::lockOpen(today)` (closed: `entry_date|ledger.period_closed`);
    2. the `deposit` number, when there is a fees part, **before anything is posted**;
    3. the release becomes `approved` with its `entry_date`; with a fees part, one `FeePayment` is written (method `deposit`, no money account, no reference, received and entered today, recorded by the approver, that number, one line for the student, nothing allocated at receipt) and named in `fee_payment_id`;
    4. the journals: P21 for a damages part, then P22 for a fees part;
    5. `applyLocked()` with what `lockHeld()` returned plus the new line as a `HeldAdvance`, so the money settles the oldest open charges at once. Whatever the charges do not take stays the student's advance (R27). The refund part posts nothing yet.
  - `DepositKept::request(string $releaseId, string $studentId, Money $amount, CarbonImmutable $on, string $description)` with `SOURCE_TYPE = 'fees.deposit_release'`, `EVENT = 'kept'`, `INCOME = 'fees.deposit_kept'`; `DepositUsedForFees::request(string $paymentId, string $studentId, Money $amount, CarbonImmutable $on, string $description)` keyed `PaymentRecorded::SOURCE_TYPE`, the payment's id, `PaymentRecorded::EVENT`.
  - `DepositsHeld::perStudent()` now subtracts the damages and fees parts of releases in `approved` or `paid` (B2.5 adds the refund part of `paid`).
  - `DepositReleasesQueue`: `MODELS = [FeeDepositRelease::class]`, `KEY = 'fees.deposit_releases'`, `PERMISSION = FeesPermission::DEPOSIT_APPROVE`, `ROUTE = 'fees.approvals.deposits'`; label `approvals.queue.fees.deposit_releases` "Deposit releases"; `FeeApprovals::depositReleases(): Builder` (waiting, never the viewer's own). Route `fees.approvals.deposits` (`/approvals/deposits`, `can:fees.deposit.approve`): the release with the student, what they hold, the three parts, what they owe now, the reason; Approve and Reject (reason required), each confirmed.
  - `FeesCloseChecks::approvalsWaiting()` counts a release asked in the month and still `requested`, with the other three.

- [ ] **Step 1: Write the failing tests** (a student holding Nu. 12,500 and owing Nu. 12,500 of tuition).

```php
// DepositReleaseTest
it('asks to release Nu. 12,500 as Nu. 8,000 refund, Nu. 2,500 kept for damages and Nu. 2,000 used for fees: nothing posts, and nothing of the deposit is free for another release');
it('refuses parts that add up to more than is held, counting a release that still holds, and a release of nothing');
it('refuses a fees part above what the student owes now, and a second request while one waits');
it('approves: P21 credits Deposits kept for damages Nu. 2,500; P22 moves Nu. 2,000 to the student\'s advance as a payment "From the security deposit" numbered DEP; the oldest charge is Nu. 2,000 less owed the same day');
it('still holds Nu. 8,000 for the student in the books after approval, until the refund is marked paid');
it('never lets the maker approve or reject their own release, even as principal, and refuses a second decision');
it('rejects with a required reason and frees the whole deposit again');
it('refuses approval on a day whose month is closed');
it('refuses voiding a deposit when a release that holds would be left with less than it took');                                   // Review Focus 3
it('refuses at the database a release that would take the student\'s deposit below nothing');                                     // the trigger
it('refuses at the database a change of entry_date or fee_payment_id on a release that ended at approved');                       // the freeze
it('counts a waiting release in the principal\'s inbox as "Deposit releases", never the maker\'s own');
it('warns the month close while a release asked in that month still waits');
it('keeps the three ties, receivable, advance and deposits, at nothing after every step');
it('takes the deposit number before any journal number when it approves, the same order as RecordDeposit');                      // I7, LockOrder
// DepositReleaseRaceTest
it('refuses the second of two releases asked at the same moment that together exceed Nu. 12,500');                                // Review Focus 3
it('serialises an approval and a void of the deposit it draws on: one wins, and the books agree with the held figure');
it('lets an approval with a fees part and a new deposit of another student run at the same moment without a deadlock');           // I7
// Posting
it('P21: Nu. 2,500 kept for damages debits Security deposits held for the student and credits Deposits kept for damages');
it('P22: Nu. 2,000 used for fees debits Security deposits held and credits Fees received in advance, both for the student');
```

- [ ] **Step 2: Change the guard rails so they stay strict.** `MoneyControlsTest`: approvers count 8 becomes 9, the list gains `fees.deposit.approve`, and the makers' `toContain` gains `['fees.deposit.record', 'fees.deposit.approve']`. `InboxTest`: the principal now decides one queue more, so every pinned figure goes up by one: the 6 at lines 150, 185, 193 to 195, 250 and 395 becomes 7, and the 5 at lines 328 to 334 (the principal without supplier bills) becomes 6 (line numbers as when this plan was written; read the file fresh and change each pinned count, not only the query count).
- [ ] **Step 3: Run** the files. Expected: FAIL.
- [ ] **Step 4: Implement.** Property operations: `ask to release a deposit`, `approve a deposit release` (`ApproveDepositRelease`, weight 2), `reject a deposit release`. Migrate `sms_answers`.
- [ ] **Step 5: Light gates** (`npm run build`), then commit `feat(fees): a deposit release is asked by the accountant and decided by the principal; damages and fees post on approval`.
- [ ] **Step 6: Review:** the order of approval's five steps, the held arithmetic in the Action, the trigger and the tie (three statements of one rule), the freeze from approval on, the maker rule. One fix round; re-review if it touched an Action that posts.

---

### Task B2.5: paying the refund part, and voiding a release

**Review: yes** (posts P20, numbers a voucher, reverses journals).

**Files:**
- Create: `app/Modules/Fees/Actions/{MarkDepositReleasePaid,VoidDepositRelease}.php`, `app/Modules/Fees/Posting/DepositRefundPaid.php`.
- Modify: `Actions/VoidPayment.php` (`voidWithin()`), `Queries/DepositsHeld.php`, `Ledger/{FeesAccountUsage,FeesSourceReferences}.php`, `Documents/PostingExamplesPdf.php`, `lang/en.json`, `tests/Support/Money/{Operations,FeeDocumentChecks}.php`.
- Test: `tests/Modules/Fees/DepositRefundPaidTest.php`, `tests/Modules/Fees/VoidDepositReleaseTest.php`, `tests/Modules/Fees/Posting/DepositRefundPaidTest.php`.

**Interfaces:**
- Consumes: `MarkRefundPaid::COUNTER` and `FORMAT` (the one `RF-` counter), `RefundMethod`, `DepositAccounts::assertTakes()`, `Periods::isOpen()` and `lockOpen()`, `Poster::reverseSource()`, `SameDayRule::permission()`.
- Produces:
  - `MarkDepositReleasePaid::handle(FeeDepositRelease $release, RefundMethod $method, string $paidFromAccountId, ?string $reference, CarbonImmutable $paidOn): void` (`fees.deposit.record`): takes the next `RF-` number into `refund_no` (before the journal's), sets `paid` and `paid_at`, posts P20 on `$paidOn`. Refusals, mirroring `MarkRefundPaid`: `release|fees.deposit.release.not_approved`; `release|fees.deposit.release.nothing_to_pay` (no refund part: such a release ends at `approved`); `paid_on|fees.deposit.release.paid_on_future`; `paid_on|fees.deposit.release.paid_before_approval`; `paid_on|fees.deposit.release.period_closed`; `paid_from_account_id|fees.deposit.release.account_invalid` and `fees.deposit.release.account_kind`; `reference|fees.deposit.release.reference_required`; a resent save with other details `form|fees.deposit.release.paid_changed`.
  - `DepositRefundPaid::request(string $releaseId, string $studentId, string $moneyAccountId, Money $amount, CarbonImmutable $paidOn, string $description)`, `EVENT = 'paid'`.
  - `VoidPayment::voidWithin(FeePayment $payment, string $reason, string $userId, array $alsoReverse = []): void`: the body of today's transaction (locks, the refund-held refusal, releases, reversals, the void columns, the audit event), with no permission check and no transaction of its own. `$alsoReverse` is a list of other journals to reverse in the same pass, each `array{sourceType: string, sourceId: string, event: string, reversalEvent: string}`: their reversal days join the payment's own in **one** sorted pass that locks every month in date order and only then takes journal numbers (review I7: two passes, each "months then numbers", are not "months in date order, then numbers"). `handle()` calls it after its own check with none; `VoidDepositRelease` hands it P20 and P21.
  - `VoidDepositRelease::handle(FeeDepositRelease $release, string $reason): void` and `allows(FeeDepositRelease $release): bool`. Who (R37): a release not yet paid (waiting, or approved) is voided with `fees.deposit.record`; a **paid** one as a fee payment is (D20): `$this->sameDay->permission($release->paid_at, FeesPermission::DEPOSIT_RECORD, FeesPermission::DEPOSIT_APPROVE)`, the accountant on the day it was marked paid, only the principal after. A waiting one is withdrawn. An approved or paid one: P20 is reversed when it was paid, under the event `REFUND_VOIDED = 'refund_voided'`; P21 when it kept damages, under `KEPT_VOIDED = 'kept_voided'` (two events: one would break the journals' unique key, review I1); and its "from the deposit" payment is voided through `voidWithin()`, which takes those two with it (its allocations released, P22 and each P8 reversed). A release with no fees part reverses its own journals the same way: months locked in date order, then numbers. Then `void` and the void columns in one update; the `RF-` number is kept. Refusals: `reason|fees.deposit.release.void.reason_required`; `release|fees.deposit.release.void.already_voided`; `release|fees.deposit.release.void.rejected`; `release|fees.deposit.release.void.refund_held` (a fee refund holds part of its payment: void that refund first). Locks: the student, the fee enrolments, the release, the payment, then the months of every reversal in date order (one pass), then numbers.
  - `DepositsHeld::perStudent()` subtracts the refund part of releases in `paid`. `FeesAccountUsage` counts the account a release was paid from; `FeesSourceReferences` gives a release's `reference`.

- [ ] **Step 1: Write the failing tests.**

```php
// DepositRefundPaidTest
it('marks the Nu. 8,000 refund paid by transfer: voucher RF-2026-000001, Security deposits held debited for the student and the bank credited; the student now holds nothing');
it('numbers fee refunds and deposit refunds in one gapless RF sequence');
it('refuses a release not approved, one with no refund part, a day in the future, before its approval or in a closed month, cash from a bank account, and a transfer with no reference');
it('does nothing when the same details are sent twice, and refuses other details for a release already paid');
// VoidDepositReleaseTest
it('withdraws a waiting release: nothing had posted and the deposit is whole again');
it('voids a paid release that kept damages: P20 is reversed as refund_voided and P21 as kept_voided, two journals, P22 is reversed, the "From the security deposit" payment is void and its allocation released, the charge is owed again, and the student holds Nu. 12,500');   // Review Focus 3, I1
it('lets the accountant void a paid release on the day it was marked paid, and only the principal on a later day');                 // R37
it('lets the accountant void a release that is approved and not yet paid');
it('locks the months of all its reversals in date order before it takes any journal number, across two financial years');        // I7, LockOrder
it('refuses the void while a fee refund holds part of the "From the security deposit" payment');                                 // Review Focus 3
it('lands each reversal on its original day while that month is open, and on today when it is closed');
it('refuses a second void, a rejected release and a blank reason, and a facilitator at any time');
it('keeps the three ties at nothing after the void');
// Posting
it('P20: a deposit refund of Nu. 8,000 paid by transfer debits Security deposits held for the student and credits the bank');
```

- [ ] **Step 2: Run** the files. Expected: FAIL.
- [ ] **Step 2a: Change the guard rail so it stays strict.** `MoneyControlsTest`: same-day void calls 6 becomes 7; the distinct pairs stay 5 (the pair is B2.2b's).
- [ ] **Step 3: Implement.** Property operations `pay a deposit release` (`MarkDepositReleasePaid`, weight 2) and `void a deposit release` (`VoidDepositRelease`, weight 1). `FeeDocumentChecks::numberProblems()` counts the `refund` counter over `fee_refunds.voucher_no` and `fee_deposit_releases.refund_no` together.
- [ ] **Step 4: Light gates**, then commit `feat(fees): a deposit refund is paid under an RF number, and a release can be voided`.
- [ ] **Step 5: Review:** `voidWithin()` changes nothing for `VoidPayment`'s own callers, the one sorted pass, the two void events, who may void a paid release, the shared counter. One fix round; re-review if it touched `VoidPayment`.

---

### Task B2.6: the deposit on the screens, its report, and the pilot's deposits

**Review: no** (screens, a list and a report over Actions already reviewed; covered by the plan-end review).

**Files:**
- Create in `app/Modules/Fees/`: `Livewire/Refunds/DepositReleases.php` and its view, `Reports/SecurityDepositsHeld.php`, a print controller beside `PrintReceipt` for the deposit receipt.
- Modify: `Livewire/StudentFees.php` and its view, `Queries/StudentFeeSummary.php`, `Reports/FeeReports.php`, `module.php` (`reports`, nav `active` lists), `Routes/web.php`, `Documents/StatementPdf.php` and its view, `lang/en.json`, `database/seeders/DemoSeeder.php` and `database/seeders/Demo/*`, `tests/Feature/Demo{Seed,Books}Test.php`.
- Test: `tests/Modules/Fees/DepositScreensTest.php`, additions to `tests/Modules/Fees/ReportsTest.php` and `StatementTest.php`.

**Interfaces:**
- Consumes: every Action of B2.2a to B2.5, `DepositsHeld`, `PartyBalances::balances()`, `Settings::moneyOrNull('fees.deposit.amount')`.
- Produces:
  - Student fees tab: a figure "Deposit held: Nu. ..." beside owed, overdue and advance (hidden while the school has no `fees.deposit` mapping and the student no deposit); "Record deposit" (pre-filled with `fees.deposit.amount`) and "Release deposit" (three amounts and a reason; shows what is held and what is owed) for `fees.deposit.record`; the deposit's history (each deposit and release with its status, number and a link to print the receipt); Void on a deposit by `VoidDeposit::allows()`.
  - `fees.refunds.deposits` (`/refunds/deposits`, `can:fees.deposit.record`): every release with its status; row actions "Mark paid" (method, account, reference, day) on an approved one with a refund part, and "Void" (reason) where `VoidDepositRelease::allows()` says so. The route lets `fees.deposit.approve` in as well, so the principal can void a release paid on an earlier day.
  - `fees.deposits.print` (`/deposits/{deposit}/receipt/print`, `can:fees.status.view`): `DepositReceiptPdf::printHtml()`.
  - Report `SecurityDepositsHeld` (`KEY = 'fees.deposits_held'`, in the manifest's `reports`): a row per student holding or ever having held a deposit (student, admission number, class, received, released, held), the total, the balance of the `fees.deposit` account in the books and the difference, which must be nothing. Parameter `show`: `held` (default) or `none`, the active students with no deposit yet, each with the standard amount expected; `none` is offered only while `fees.deposit.amount` is set.
  - Fee statement PDF: one line under the totals, "Security deposit held: Nu. ...", outside the balance, only when the student holds one (R26).

- [ ] **Step 1: Write the failing tests.**

```php
// DepositScreensTest
it('shows "Deposit held: Nu. 12,500" beside owed, overdue and advance, with the deposit\'s history');
it('offers Record deposit and Release deposit only with fees.deposit.record, the amount pre-filled with the school\'s Nu. 12,500');
it('records, releases, marks paid and voids from the screens, and refuses each to a role that may only view');
it('prints the deposit receipt from the history');
// ReportsTest (added)
it('lists every student\'s deposit in "Security deposits held", with the total tied to the books and a difference of nothing');
it('lists the students with no deposit yet while the school has a standard amount, and offers no such choice otherwise');
// StatementTest (added)
it('prints "Security deposit held: Nu. 12,500" under the totals of the fee statement, outside the balance');
// DemoSeedTest and DemoBooksTest (added; read the files fresh)
it('seeds the standard deposit of Nu. 12,500, deposits for some students each with a DEP number, and one release of a leaver approved and paid');
it('ties receivable, advance and deposits per student to the books at nothing in the seeded pilot');
```

- [ ] **Step 2: Run** the files. Expected: FAIL.
- [ ] **Step 3: Implement,** then the seed: `fees.deposit.amount` Nu. 12,500; deposits through `RecordDeposit` for some students and `RecordOpeningDeposit` for the ones held before the switch-over, if the seed has a switch-over; one leaver's release (for example Nu. 10,000 refunded and Nu. 2,500 kept for damages) asked by the accountant, approved by the principal and marked paid; "Deposits kept for damages" then shows Nu. 2,500 in the pilot's income. The pilot's 2400 opens at nothing, so B2.1's migration converted it; if a later seed change has put a line there, the seeder runs `SecurityDepositsAccount::addSeparate()` for the pilot and the build records it as a ruling.
- [ ] **Step 4: Light gates** (`npm run build`), then commit `feat(fees): the deposit on the student's fees tab, the "Security deposits held" report, and the pilot's deposits`.

**B2 end:** nothing runs here but the task gates.

---

## Phase F1: the quarterly plan (Tasks F1.1 and F1.2)

### Task F1.1: a fourth plan

**Review: yes** (it changes what a student is charged and when).

**Files:**
- Create: `app/Modules/Fees/Database/Migrations/2026_12_10_000035_let_a_plan_be_quarterly.php`.
- Modify: `app/Modules/Fees/FeePlan.php`, `Templates/school_standard.php`, `module.php` (`fees.default_plan` rule), `Support/DefaultCalendar.php` (the comment's "fifteen rows"), any screen or report that names the three plans by hand rather than through `FeePlan::cases()` (`Livewire/{Schedule,Calendar,FeeSetup,FeeStatus}.php`, `Queries/FeeStatusFilter.php`, the statement and receipt views), `lang/en.json`, and the tests that pin the row count: `tests/Modules/Fees/CalendarTest.php` (four places), `CalendarScreenTest.php` (two), `Calculation/InstalmentAmountTest.php`, `tests/Support/Money/Operations.php` where it lists plans.
- Test: `tests/Modules/Fees/QuarterlyPlanTest.php`.

**Interfaces:**
- Produces:
  - `FeePlan::Quarterly = 'quarterly'`, placed between `Monthly` and `HalfYearly` (lists read shortest instalment first; R40); lang `fees.plan.quarterly` "Quarterly".
  - Template: `'plans' => ['monthly' => [12, 1], 'quarterly' => [4, 3], 'half_yearly' => [2, 6], 'annual' => [1, 12]]`, `'plan_terms'` gains `'quarterly' => '0'`.
  - `fees.default_plan` rule: `'in:'.implode(',', array_column(FeePlan::cases(), 'value'))`.
  - The migration: `replaceEnumCheck('plan', FeePlan::class)` on `fee_schedule_plan_terms`, `fee_plan_instalments` and `fee_enrolment_plans`; `down()` the same call (the macro rebuilds from the enum as it is).
  - A year's calendar made from now on has 19 rows. A calendar made before keeps its 15 until F1.2's Action or a recreate of an unused year adds the four.

- [ ] **Step 1: Write the failing tests,** and change the pinned counts in the same step (15 becomes 19 in each place listed above; `fees.instalment.created` events 15 becomes 19).

```php
// QuarterlyPlanTest
it('has four plans, monthly, quarterly, half-yearly and annual, each with its label');
it('writes 19 calendar rows for a new year: 12 monthly, 4 quarterly of three months, 2 half-yearly, 1 annual, each quarterly row issued on the 1st and due on the 10th of its first month');
it('charges a quarterly payer Nu. 37,500 four times, Nu. 1,50,000 for the year at Nu. 12,500 a month');
it('gives quarterly no discount in the standard template, and none in a version published before it existed');
it('accepts quarterly for fees.default_plan and refuses an unknown plan');
it('lets the three plan tables hold quarterly and still refuses "weekly" at the database');
it('adds the four quarterly rows when an unused 15-row calendar is recreated');
it('shows four plans on the schedule, the calendar, fee setup and the fee status filter');
```

- [ ] **Step 2: Run** the files. Expected: FAIL.
- [ ] **Step 3: Implement.** Migrate `sms_answers`.
- [ ] **Step 4: Light gates** (`npm run build`), then commit `feat(fees): a quarterly plan of four instalments`.
- [ ] **Step 5: Review:** the quarterly amounts and dates, every hand-written list of plans found and fixed, the pinned counts changed for the right reason. One fix round.

---

### Task F1.2: adding a plan to a year in use, no silent gap, and the pilot's dates

**Review: yes** (it decides whether a student is billed at all).

**Files:**
- Create: `app/Modules/Fees/Actions/AddPlanToCalendar.php`.
- Modify: `Support/DefaultCalendar.php`, `Actions/Concerns/WritesFeeCalendar.php`, `Actions/{SetFeePlan,SetPlanForMany,EnsureFeeEnrolment}.php`, `Livewire/Calendar.php` and its view, `lang/en.json`, `tests/GuardRails/ScreenPermissionsTest.php` (if the new button is a form action it lists), `database/seeders/DemoSeeder.php` and `database/seeders/Demo/*`, `tests/Feature/Demo{Seed,Books}Test.php`.
- Test: `tests/Modules/Fees/AddPlanToCalendarTest.php`.

**Interfaces:**
- Consumes: `DefaultCalendar::rows()`, `DefaultCalendar::LAST_ISSUE_MONTH`, `SetFeePlan::planCovers()`, `SaveInstalment::handle(FeePlanInstalment $row, CarbonImmutable $issueOn, CarbonImmutable $dueOn): void` (checked: it refuses a used row, a due day before the issue day, and an issue day after the row's last month; an issue day before the months it covers is taken).
- Produces:
  - `DefaultCalendar::rows(AcademicYear $year, ?int $lastIssueMonth, ?FeePlan $only = null): array`.
  - `AddPlanToCalendar::handle(AcademicYear $year, FeePlan $plan): void` (`fees.setup.manage`): with the year's row held `FOR UPDATE`, writes the default rows of `$plan` for the year, using the stored `fees.calendar.last_issue_month` and saving no setting. It works whether or not other rows of the year are used. Refusals: `form|fees.calendar.missing` (the year has no calendar: `CreateFeeCalendar` makes it), `form|fees.calendar.plan_exists` (the plan already has rows there). Auditable writes each row's `fees.instalment.created`. It adds no schedule term (N8, R25).
  - `SetFeePlan` refuses `plan|fees.enrolment.plan_not_in_calendar` ("The :year fee calendar has no :plan instalments. Add the plan on the Calendar screen first.") when the plan has no row in the enrolment's academic year; `SetPlanForMany` refuses the whole batch with `plan|fees.setup.plan_not_in_calendar_for`, naming the first such student. `EnsureFeeEnrolment` refuses with `fees.enrolment.plan_not_in_calendar` when the school's default plan has no row in the enrolment's year (R41).
  - Calendar screen: for each plan with no rows in the year shown, a button "Add the :plan plan to this year" (`fees.setup.manage`, confirmed).

- [ ] **Step 1: Write the failing tests.**

```php
// AddPlanToCalendarTest
it('adds the four quarterly rows to a year made before quarterly existed, though charges already use other rows of the year');
it('writes them as the default calendar would, the last issue month applied, and audits four fees.instalment.created');
it('refuses a plan that already has rows in the year, and a year with no calendar');
it('writes four rows, not eight, when two adds run at the same moment');
it('refuses SetFeePlan to quarterly in a year with no quarterly rows, naming the plan and the year, and takes it once the rows are added');   // Review Focus 5
it('refuses SetPlanForMany for the whole batch, naming the first student whose year has no rows, and changes nobody');
it('refuses making a fee enrolment on a default plan the year has no rows for');
it('offers "Add the quarterly plan to this year" on the Calendar screen only for a plan with no rows, and only with fees.setup.manage');
it('lets the second quarter, June to August, be issued on 1 April: an instalment may be issued before the months it covers');
// DemoSeedTest (added; read the file fresh)
it('issues the pilot\'s quarterly instalments on 1 March, 1 April, 1 July and 1 October 2026, each due on the 10th, and the second half-yearly instalment on 1 July');   // R7, R42
it('seeds one quarterly payer charged Nu. 37,500 for each instalment issued so far');
```

- [ ] **Step 2: Run** the files. Expected: FAIL.
- [ ] **Step 3: Implement,** then the seed: the dates are moved with `SaveInstalment` before any dues are generated for the year (a used row is frozen); one student is put on quarterly from the first fee month.
- [ ] **Step 4: Light gates** (`npm run build`), then commit `feat(fees): a plan can be added to a year in use, and no student is put on a plan the year cannot bill`.
- [ ] **Step 5: Review:** the three refusals close every way onto a plan with no rows (set plan, set for many, the default at enrolment), the race, the seed's order. One fix round.

**F1 end:** nothing runs here but the task gates.

---

## Phase F2: discounts as the school gives them (Tasks F2.1 to F2.4)

The worked figures used throughout: tuition Nu. 12,500 a month, Nu. 1,50,000 a year; annual plan 5% with `pay_by_days` 30; the annual charge issued on 1 March 2026, so the offer is Nu. 7,500 if paid by 31 March 2026; a sibling concession of 5% (second child) or 10% (third child).

### Task F2.1: a plan term may ask for payment within some days, and the charge carries the offer

**Review: yes** (it changes the amount a charge is issued at).

**Files:**
- Create: migration `2026_12_10_000036_let_a_plan_discount_be_earned_by_paying_in_time.php` (the two altered tables of the data table).
- Modify in `app/Modules/Fees/`: `Models/{FeeSchedulePlanTerm,FeeScheduleVersion,FeeCharge}.php`, `Actions/{StartScheduleDraft,SaveScheduleDraft,PublishSchedule,GenerateDues}.php`, `Support/{SchedulePrices,FeesChargeCreator}.php`, `Calculation/{InstalmentAmount,PriceVersion,PriceBook,ExpectedCharge,ExpectedCharges,ChargeDates}.php`, `Livewire/Schedule.php` and its view, the factories of the two models, `lang/en.json`.
- Test: `tests/Modules/Fees/PayByTermTest.php`, additions to `tests/Modules/Fees/Calculation/{InstalmentAmountTest,ExpectedChargesTest,ConcessionAmountTest,PriceBookTest}.php` and `tests/Modules/Fees/ScheduleTest.php`.

**Interfaces:**
- Consumes: `InstalmentAmount::of()` and `alike()`, `MonthRange::runs()`, `ConcessionAmount::for()` (not changed: a percent concession is a share of the charge's amount, which is now the full price for a pay-by charge), the `fee_schedule_plan_terms_published` trigger.
- Produces:
  - `FeeSchedulePlanTerm::$pay_by_days` (`?int`). `SaveScheduleDraft` takes, beside the rates, a map of plan value to pay-by days or null; refusals `plan_pay_by.{plan}|fees.schedule.pay_by_invalid` (not a whole number from 0 to 366) and `plan_pay_by.{plan}|fees.schedule.pay_by_needs_rate` (days on a plan with no discount). `StartScheduleDraft` copies the days into the new draft with the rate. Once published the term is frozen, days included.
  - `PriceVersion` gains `array $payBy` (plan value to `?int`) and `payByDays(FeePlan $plan): ?int`; `PriceBook::payByDays(FeePlan $plan, CarbonImmutable $month): ?int`.
  - `InstalmentAmount::discount(Money $monthly, int $months, string $discountRate, RoundingMode $mode): Money`: the full instalment less `InstalmentAmount::of()` at that rate, so the net is exactly what a discount at issue would have charged.
  - `ExpectedCharges::planCharges()`: when the rate is above nothing and `payByDays` is set, the charge's amount is the full price (`of()` at rate `'0'`) and it carries the offer; otherwise as today. A run also ends where the pay-by days in force change. `ExpectedCharge` gains `?Money $planDiscount`, `?string $planDiscountRate`, `?int $payByDays`.
  - The writer of the charge row (`GenerateDues`, through the creator it uses) sets `plan_discount_amount`, `plan_discount_rate` and `plan_discount_by` = the charge's own `issued_on` plus the days (R29). **No offer is written when the charge less the concessions written with it is at or below the offer** (R43, review I4): a 95% to 100% scholarship would otherwise leave a net price of nothing, in-time money would find nothing open and sit in advance while the charge showed owed. Such a charge is owed at its amount less its concessions, with no discount to earn. An offer is never cut down: it is whole or absent. Concessions are written only with a charge, so the net price never moves after issue.
  - `DuesInputs::pricedAfresh()` and `pricedAfreshWithin()` (read by `CorrectClassPrice`) go through the same `ExpectedCharges`, so under pay-by they price a charge at the full price and compare full with full; the correction's difference is right with no change there. The extra charge a dearer class brings is an ad hoc charge and carries no offer.
  - Schedule screen: beside each plan's discount, "if paid within [ ] days" (blank: taken when the charge is issued); the year's totals show the full price and "less Nu. ... if paid in time".

- [ ] **Step 1: Write the failing tests.**

```php
// InstalmentAmountTest (added)
it('gives the discount of a pay-by instalment as the full price less the discounted one: Nu. 1,50,000 at 5% is Nu. 7,500');
// ExpectedChargesTest (added)
it('issues an annual charge at the full Nu. 1,50,000 with an offer of Nu. 7,500 when the plan term has pay_by_days');
it('issues it at Nu. 1,42,500 with no offer when pay_by_days is not set, as today');
it('ends a run where the pay-by days in force change');
// ConcessionAmountTest (added)
it('takes a 5% sibling concession on the full Nu. 1,50,000 of a pay-by charge: Nu. 7,500');
it('still takes it on the reduced Nu. 1,42,500 when the discount is at issue: Nu. 7,125, so Nu. 1,35,375 is charged');             // unchanged for existing schools
// PayByTermTest
it('saves 30 days on the annual term of a draft, copies it into the next draft, and refuses any change once published');
it('refuses pay-by days without a discount, below 0 or above 366');
it('writes the offer on the charge: Nu. 7,500, rate 0.05, by 31 March 2026 for a charge issued on 1 March with 30 days');
it('gives a late joiner whose charge is issued on 10 June until 10 July');
it('writes no offer on a charge a 100% scholarship covers, nor on one a 96% scholarship leaves Nu. 6,000 of (at or below the Nu. 7,500 offer); money received in March then settles that charge in full');   // I4, R43
it('writes the whole offer of Nu. 7,500 on a charge a 50% scholarship leaves Nu. 75,000 of: Nu. 67,500 in March settles it');
it('prices a pay-by charge afresh at the full price for a class correction: the difference is full price against full price');
it('writes no offer on a once charge, an ad hoc charge or an opening charge');
it('shows "5%, if paid within 30 days" on the schedule screen, with the full price in the totals');
```

- [ ] **Step 2: Run** the files. Expected: FAIL.
- [ ] **Step 3: Implement.** Migrate `sms_answers`.
- [ ] **Step 4: Light gates** (`npm run build`), then commit `feat(fees): a plan discount may have to be earned: the charge is issued in full and carries the offer`.
- [ ] **Step 5: Review:** nothing changes where `pay_by_days` is null (every existing amount test untouched), the offer's three columns, when no offer is written, the concession base. One fix round.

---

### Task F2.2: the discount is given when in-time money covers the net price

**Review: yes** (posts P23; changes how money is allocated).

**Files:**
- Create: `app/Modules/Fees/Calculation/PlanDiscountRule.php`, `app/Modules/Fees/Actions/SettlePlanDiscount.php`, `app/Modules/Fees/Posting/PlanDiscountGiven.php`, migration `2026_12_10_000037_let_an_adjustment_be_a_plan_discount.php`.
- Modify in `app/Modules/Fees/`: `AdjustmentKind.php`, `Calculation/{OpenCharge,Allocator,ChargeStatus}.php`, `Queries/{Outstanding,FeeIncome,StatementEntry,ChargeFactsReader}.php`, `Actions/{RecordPayment,ApplyAdvance}.php`, `Livewire/Payments/Record.php` (the open amounts it shows), `Documents/PostingExamplesPdf.php`, `lang/en.json`, `tests/Support/Money/{Operations,MoneyProperty,FeeDocumentChecks}.php`.
- Test: `tests/Modules/Fees/PlanDiscountTest.php`, `tests/Modules/Fees/Calculation/PlanDiscountRuleTest.php`, `tests/Modules/Fees/Posting/PlanDiscountGivenTest.php`, additions to `tests/Modules/Fees/Calculation/AllocatorTest.php`.

**Interfaces:**
- Consumes: `FeeChargeAdjustment::record()`, `AdjustmentJournal::request()`, `Outstanding::openCharges()` and `allocationsInForce()`, `Allocator::allocate()` and `applyAdvance()`, `HeldAdvance::$receivedOn`, `FeePayment::$received_on`.
- Produces:
  - `AdjustmentKind::PlanDiscount = 'plan_discount'`: not `requestable()`; `approvePermission()` throws a `LogicException` for it (nobody approves one). The migration replaces the enum CHECK of `kind` on `fee_charge_adjustments` and `fee_adjustment_requests` (N9). Lang `fees.adjustment.kind.plan_discount` "Discount for paying in time".
  - `OpenCharge` gains `?Money $discountOffer`, `?CarbonImmutable $discountBy` and `Money $inTimePaid`, filled by `Outstanding::openCharges()` only while the offer is live (the charge has an offer, no plan discount in force, no cancellation or write-off in force), and `openFor(CarbonImmutable $receivedOn): Money`: the outstanding amount, or, for money received on or before `$discountBy` on a live offer, no more than the net price less the in-time money already on the charge (never below nothing) (R28).
  - `Allocator::allocate(Money $amount, array $open, CarbonImmutable $receivedOn, ?array $manual = null, string $field = 'allocation')` and `Allocator::applyAdvance()` use `openFor()` with the payment's (or the held line's) received day in place of `outstanding`. What in-time money cannot place on the charge is held in advance.
  - `Allocator::applyAdvance()` rebuilds each `OpenCharge` between held lines with only `outstanding` reduced today (`app/Modules/Fees/Calculation/Allocator.php:57`). It must carry the offer too (review I3): after a line, a charge's `inTimePaid` grows by what that line placed when the line was received in time; and once in-time money has reached the net price of a live offer, the charge is **closed for the rest of the pass** (nothing more is open on it for any later line, in time or late), because the discount that fills the rest is only written after the pass. Without the first, two in-time lines (Nu. 12,500 of November and Nu. 1,37,500 of February) would put Nu. 1,50,000 on the charge and leave no room for the discount; without the second, a late line later in the same pass would fill the last Nu. 7,500.
  - `Calculation\PlanDiscountRule` (pure, final, in the mutation scope, which lists `App\Modules\Fees\Calculation` and not the Actions; review I12): `netPrice(Money $amount, Money $concessions, Money $offer): Money`; `inTimeRoom(Money $amount, Money $concessions, Money $offer, Money $inTimePaid): Money` (what `openFor()` caps in-time money at, never below nothing); and `shouldBeInForce(Money $amount, Money $concessions, ?Money $offer, bool $ended, Money $inTimePaid, Money $allocated, Money $otherAdjustments): bool`, the four conditions and nothing else: an offer exists; `$ended` is false (no cancellation or write-off in force); `$inTimePaid` is at least the net price; `$allocated` plus `$otherAdjustments` plus the offer is within `$amount`. `OpenCharge::openFor()` and `SettlePlanDiscount` both call it; neither restates a condition.
  - `SettlePlanDiscount::handle(array $chargeIds, CarbonImmutable $on, ?string $userId = null): int` (how many discounts it gave or took back; no permission check; inside the caller's transaction and locks, the month of `$on` held open by the caller). It reads the charge's facts under the caller's locks and asks `PlanDiscountRule::shouldBeInForce()`: a charge's discount **should be in force** exactly when it has an offer, has no cancellation or write-off in force, the allocations in force from payments received on or before `plan_discount_by` add up to at least its amount less its concessions in force less the offer, and its allocations and adjustments in force plus the offer do not exceed its amount (R32). "Received" is the payment's `received_on` as the clerk typed it; nobody approves a discount (R48; F2.4's report lists each one). Should be and is not: one `plan_discount` adjustment of the offer's amount, effective `$on`, by `$userId` or, with nobody signed in, the recorder of the newest payment allocated to it; P23 posted on `$on`; audit `fees.discount.given`. This task builds the giving; F2.3 builds the taking back.
  - `PlanDiscountGiven::request(string $adjustmentId, string $studentId, string $concessionAccountId, Money $amount, CarbonImmutable $on, string $description): PostingRequest`, through `AdjustmentJournal::request()` as `ConcessionApplied` does.
  - Call sites: `RecordPayment::record()`, straight after the payment's journal is posted and before its audit event, for the charges it allocated to, `$on` the entry date; `ApplyAdvance::applyLocked()`, after its P8 journals, for the charges it allocated to, `$on` its own day.
  - `Outstanding::takenOff()` filters `kind != concession` today (`app/Modules/Fees/Queries/Outstanding.php:106`), so it would count a plan discount as taken off like a cancellation: it leaves out `plan_discount` as well.
  - A plan discount counts with concessions wherever amounts are summed by kind: `Outstanding::chargeFigures()`, `FeeIncome` (so the income tie still comes to nothing: P23 debits the head's concession account), `ChargeStatus`, the fee status and its reports (R33). `StatementEntry` gives it its own row, after concessions and before cancellations.

- [ ] **Step 1: Write the failing tests.**

```php
// PlanDiscountTest
it('gives Nu. 7,500 when Nu. 1,42,500 is received on 31 March: Fee concessions and scholarships debited, Fees receivable credited for the student, and the charge is settled');
it('holds the extra in advance when the parent pays the full Nu. 1,50,000 in March: Nu. 1,42,500 on the charge, Nu. 7,500 in advance, the discount given');   // Review Focus 4, N10
it('gives nothing for Nu. 1,42,500 received on 1 April: Nu. 7,500 stays owed, and nothing happens by itself afterwards');                                  // Review Focus 4
it('counts the Nu. 12,500 received in November and applied on 1 March: Nu. 1,30,000 more by 31 March earns the discount');                               // Review Focus 4
it('applies two held in-time lines in one pass, Nu. 12,500 of November and Nu. 1,37,500 of February: Nu. 1,42,500 lands on the charge, Nu. 7,500 stays in advance, and the discount is given');   // Review Focus 4, I3
it('closes the charge for the rest of the pass once in-time money reaches the net price: a late held line in the same pass places nothing on it, and the discount is given');   // I3
it('gives nothing when Nu. 1,00,000 comes in March and Nu. 42,500 in April, and gives it when both parts come in March');
it('charges a second child Nu. 1,35,000: Nu. 1,50,000 less the 5% sibling concession Nu. 7,500 less Nu. 7,500 for paying in March');
it('charges a third child Nu. 1,27,500: less 10%, Nu. 15,000, less Nu. 7,500');
it('never gives the discount twice, on a form sent twice or a second payment');
it('refuses a clerk\'s split that puts more than the net price on the charge from in-time money');
it('gives the discount in the dues job through ApplyAdvance, with nobody signed in, under the name of the clerk who recorded the payment');
it('counts the discount with concessions in "Fee income tied to the ledger", with a difference of nothing');
it('shows the charge settled, and the discount as its own row on the statement');
it('never settles a charge beyond its amount: allocations and adjustments in force stay within Nu. 1,50,000 in every case above');
// AllocatorTest (added)
it('places no more than the net price from money received in time, the full outstanding from money received late, and treats a charge with no offer as today');
it('carries the in-time money from one held line to the next in applyAdvance, and closes a charge whose in-time money has reached its net price');   // I3
// PlanDiscountRuleTest (pure; each condition alone turns the answer)
it('says the discount should be in force exactly when there is an offer, nothing ended it, in-time money covers the net price, and it fits within the charge');
it('answers false for in-time money one chhetrum short of the net price, and true at exactly the net price');
it('answers false when late money has left less room than the offer, and true again once that money is gone');
it('gives the in-time room as the net price less the in-time money, never below nothing');
// Posting/PlanDiscountGivenTest
it('P23: a plan discount of Nu. 7,500 debits Fee concessions and scholarships and credits Fees receivable for the student');
```

- [ ] **Step 2: Run** the files. Expected: FAIL.
- [ ] **Step 3: Implement.** The property school's published schedule draws pay-by days on some runs; a new operation `pay a pay-by charge in time` (`SettlePlanDiscount`, weight 2) and the count `plan discounts given`. `FeeDocumentChecks` expects one journal per plan discount adjustment, as for the other kinds. Migrate `sms_answers`.
- [ ] **Step 4: Light gates** (`npm run build`), then commit `feat(fees): a plan discount is given when money received in time covers the net price (P23)`.
- [ ] **Step 5: Review:** the rule's four conditions against each test (in the pure class, called from both places), the cap in both Allocator methods and what `applyAdvance` carries between lines, the two call sites and their place in the lock and number order, every sum by kind. One fix round; re-review if it touched `RecordPayment`, `ApplyAdvance` or `SettlePlanDiscount`.

---

### Task F2.3: the discount is taken back when the money that earned it goes

**Review: yes** (reverses P23; changes voids, releases, cancellations and write-offs).

**Files:**
- Modify in `app/Modules/Fees/`: `Actions/{SettlePlanDiscount,ReverseAdjustment,VoidPayment,ReleaseAllocation,CancelCharge,WriteOffCharge,ApproveAdjustmentRequest,CorrectClassPrice}.php`, `CancellationStepKind.php`, `Calculation/{CancellationPlan,LeaverSettlement}.php`, `lang/en.json`, `tests/Support/Money/{Operations,MoneyProperty}.php`.
- Test: `tests/Modules/Fees/PlanDiscountLostTest.php`, additions to `tests/Modules/Fees/Calculation/CancellationPlanTest.php`.

**Interfaces:**
- Consumes: F2.2's rule; `ReverseAdjustment::handle()`; `VoidPayment::voidWithin()` (B2.5); `ReleaseAllocation`; `CancellationPlan`.
- Produces:
  - `ReverseAdjustment::reverseWithin(FeeChargeAdjustment $adjustment, CarbonImmutable $on, string $reason, string $userId): FeeChargeAdjustment`: the reversing row and the mirrored journal, with no permission check; `handle()` checks and calls it (N11, R30).
  - `SettlePlanDiscount`: the other half of the rule. Is in force and should not be: `reverseWithin()` dated `$on`; audit `fees.discount.taken_back`. So one call makes a charge right in either direction.
  - Call sites added, and only these two: `VoidPayment::voidWithin()`, after its reversals are posted and before the void columns are set, for the charges whose allocations it released; and `ReleaseAllocation::handle()`, after P9, dated today. **Never the inner `ReleaseAllocation::release()`**: `CancelCharge` calls that (`app/Modules/Fees/Actions/CancelCharge.php:246`) and reverses the discount itself as a planned step, so a call there would reverse it twice and break the unique key on `reverses_adjustment_id` (review I10). A release of late money can therefore also give a discount that in-time money already covers.
  - The day of a taking back in a void (review I2): **the later of the day of that charge's latest release in this void and the discount adjustment's own `effective_on`**, and its month is locked with the void's other months in the one sorted pass (B2.5's `voidWithin`). `LedgerPoster::reverse` refuses a reversal dated before its original (`app/Modules/Ledger/Posting/LedgerPoster.php:84`): paid on 5 March and 20 March, the discount is dated 20 March; voiding the 5 March cheque releases on 5 March, and the taking back must be dated 20 March.
  - Before a `cancellation` or `write_off` adjustment is written on a charge (`CancelCharge`'s cancelling path for itself and for an approval, `WriteOffCharge`, and a price correction's cancellation), a plan discount in force on it is reversed that day and is **not** written again for the part kept; from then on the charge has no live offer. `CancellationPlan` plans that reversal as a step of its own kind (`CancellationStepKind::ReverseDiscount`), performed by `CancelCharge::perform()` right after the releases and before the cancellation, through `reverseWithin()`; `LeaverSettlement::reissue()` writes concessions again and never a plan discount (R31). This fires wherever a charge is cancelled in part: a leaver's settlement, months away, and `CorrectClassPrice` moving a child to a cheaper class, where the whole discount of that charge is lost.

- [ ] **Step 0: Check main first** (review I9; this task edits `CancelCharge.php` and `Calculation/LeaverSettlement.php`, which another session had uncommitted edits to on main when this plan was written). Run `git log --oneline d610815c..main -- backend/app/Modules/Fees/Calculation/LeaverSettlement.php backend/app/Modules/Fees/Actions/CancelCharge.php backend/app/Modules/Fees/Actions/ReissueCancelledMonths.php backend/tests/Modules/Fees`. If it lists commits: merge `main` into `accountant-answers` first (a merge commit, light gates green before going on), then read those files fresh. If it lists none: go on; the merge will be settled later. Either way, add every one of those files this task touches to "Files that will conflict with main" in the Ledger. Never copy uncommitted work from another worktree, and never read the other worktrees.
- [ ] **Step 0a: Read before writing the tests.** `CorrectClassPrice` (its cheaper path through `CancelCharge`) and `CancelCharge::perform()`: confirm the order releases, reversals, cancellation, concessions written again, and that a planned step is the only place a cancellation reverses anything. If the order differs, fit the new step to it and record a build ruling.
- [ ] **Step 1: Write the failing tests.**

```php
// PlanDiscountLostTest
it('takes the discount back when the cheque that earned it is voided: P23 is reversed and the charge owes Nu. 1,50,000 again');     // Review Focus 4
it('voids the first of two in-time payments, 5 March and 20 March: the taking back is dated 20 March, not 5 March, and is not refused');   // Review Focus 4, I2
it('reverses the discount once, not twice, when a cancellation releases the allocation that earned it');                          // I10
it('takes the whole discount back when a class correction to a cheaper class cancels part of the charge');                        // R31
it('gives it again when the voided payment is replaced by one received by 31 March, and not when the replacement is received on 1 April');
it('takes it back when an allocation of in-time money is released to advance');
it('gives it when a late allocation is released and the in-time money already covers Nu. 1,42,500');
it('lets a principal whose custom role holds fees.payment.void but neither fees.charge.adjust nor fees.cancellation.approve void the payment, the discount reversed with it');   // N11
it('reverses the discount before a leaver\'s later months are cancelled and does not write it again: the months kept are charged in full');   // Review Focus 4, R31
it('reverses it before a write-off, and a charge with a cancellation or write-off in force earns nothing afterwards');
it('dates the reversal of a release by hand today, in an open month');
it('serialises a void and a new payment of one student: the discount ends given or not given, and the charge within its amount');
it('keeps the receivable and advance ties at nothing after every step');
// CancellationPlanTest (added)
it('plans the reversal of a plan discount in force with the concessions, and writes only the concessions again');
```

- [ ] **Step 2: Run** the files. Expected: FAIL.
- [ ] **Step 3: Implement.** Property count `plan discounts taken back`, reached by `void a payment`, `release an allocation` and `cancel a charge` on a charge that earned one.
- [ ] **Step 4: Light gates**, then commit `feat(fees): a plan discount is taken back when a void, a release, a cancellation or a write-off undoes what earned it`.
- [ ] **Step 5: Review:** every path that takes an allocation out of force or reduces a charge, the two call sites and no third, the order inside a cancellation (release, reverse, then cancel), `reverseWithin()`'s callers, each reversal dated on or after its original. One fix round; re-review if it touched `VoidPayment`, `CancelCharge` or `SettlePlanDiscount`.

---

### Task F2.4: the hint, the "Plan discounts given" report, and the pilot's discounts

**Review: no** (text and a report over figures already reviewed, and seed data; covered by the plan-end review).

**Files:**
- Create: `app/Modules/Fees/Queries/PlanDiscountOffers.php`, `app/Modules/Fees/Reports/PlanDiscountsGiven.php`.
- Modify: `module.php` (`reports`), `Reports/FeeReports.php`, `Livewire/StudentFees.php` and its view, `Documents/StatementPdf.php` and its view, `lang/en.json`, `database/seeders/DemoSeeder.php` and `database/seeders/Demo/*`, `tests/Feature/Demo{Seed,Books}Test.php`.
- Test: `tests/Modules/Fees/PlanDiscountHintTest.php`, additions to `tests/Modules/Fees/ReportsTest.php`.

**Interfaces:**
- Produces:
  - `PlanDiscountOffers::forStudent(string $studentId, CarbonImmutable $today): array` (`list<array{pay: Money, by: CarbonImmutable, percent: string}>`): the student's live offers whose last day is today or later, grouped by last day and rate; `pay` is what the family must actually hand over for the discount: each such charge's `openFor()` for money received today, **plus every other open charge of the student that the allocator pays before it** (older dues: the allocator settles by due day first, so money meant for the annual fee goes to arrears first).
  - Report `PlanDiscountsGiven` (`KEY = 'fees.plan_discounts_given'`, in the manifest's `reports`, `fees.report.view` as the other fee reports; R48): one row per plan discount in force in the period chosen: student, class, charge, the discount, the offer's last day, and for the payment that completed it the receipt, its `received_on`, the day it was entered (`recorded_at`) and who entered it. A row whose payment was **entered after the offer's last day** is flagged "entered late": a received-on date typed afterwards is what gave the discount. Filter: all, or only the flagged. Totals of both.
  - Lang `fees.discount.hint`: "Pay :amount by :date to get the :percent% discount." It shows on the student's fees tab above the charges and on the fee statement PDF under the totals, once per group.

- [ ] **Step 1: Write the failing tests.**

```php
it('says "Pay Nu. 1,42,500 by 31 March to get the 5% discount." on the fees tab and the statement while it can still be earned');
it('says Nu. 1,35,000 for a second child, and Nu. 1,30,000 once the November Nu. 12,500 is applied');
it('adds older dues: with Nu. 5,000 of last month\'s transport still owed it says "Pay Nu. 1,47,500 by 31 March"');
// ReportsTest (added)
it('lists each plan discount given with the payment\'s received-on day, the day it was entered and who entered it');
it('flags a discount whose payment was entered on 5 April with a received-on date of 30 March, and not one entered on 30 March');   // R48
it('says nothing on 1 April, once the discount is given, after a cancellation, and in a school whose discount is taken at issue');
// DemoSeedTest and DemoBooksTest (added; read the files fresh)
it('publishes the pilot\'s annual plan at 5% with 30 days to pay, and quarterly and half-yearly with no discount');
it('seeds a lump-sum payer who paid Nu. 1,42,500 in March and holds the discount of Nu. 7,500');
it('seeds a second child with a 5% Sibling concession who paid in March and was charged exactly Nu. 1,35,000 net');
it('seeds an annual payer who paid on 1 April and still owes the Nu. 7,500');
```

- [ ] **Step 2: Run** the files. Expected: FAIL.
- [ ] **Step 3: Implement,** then the seed: the pay-by days go on the draft before it is published (a published term is frozen); the Sibling concession is proposed by the accountant and approved by the principal before dues are generated, so it is written with the charge.
- [ ] **Step 4: Light gates** (`npm run build`), then commit `feat(fees): the statement and the fees tab say what to pay by when for the discount; the "Plan discounts given" report; the pilot's lump-sum and sibling payers`.

**F2 end:** nothing runs here but the task gates.

---

## Phase F3: a leaver pays the whole half-year (Tasks F3.1 and F3.2)

The worked year: the pilot's fee year, 1 March 2026 to 28 February 2027; its half-yearly rows cover March to August and September to February.

### Task F3.1: charged through the half-year: the setting, the lookup, billing and settling

**Review: yes** (it changes what a leaver is charged and what is cancelled).

**Files:**
- Create: `app/Modules/Fees/LeaverChargedThrough.php`.
- Modify in `app/Modules/Fees/`: `module.php`, `Calculation/LeaverSettlement.php`, `Queries/{LeaverCharges,DuesInputs,NeedsAttention}.php`, `Actions/SettleLeaver.php`, `Livewire/Calendar.php` and its view (the setting), `Livewire/NeedsAttention/Leavers.php` (a "charged through" column), `lang/en.json`.
- Test: `tests/Modules/Fees/LeaverChargedThroughTest.php`, additions to `tests/Modules/Fees/Calculation/LeaverSettlementTest.php`.

**Interfaces:**
- Consumes: `FeePlanInstalment` rows of plan `half_yearly` for an academic year (`covers_from`, `covers_to`), `LeaverSettlement::forCharge(string $id, ChargeFacts $charge, CarbonImmutable $leftOn)`, `CancelCharge::settleEach()`, `EnrolmentFacts::$leftOn`, `ExpectedCharges` (not changed: it bounds a leaver's billing by the day it is handed).
- Produces:
  - Setting `fees.leaver.charged_through`: `['type' => 'string', 'default' => 'month', 'rules' => ['in:month,half_year'], 'permission' => 'fees.setup.manage']`; `enum LeaverChargedThrough: string { Month = 'month'; HalfYear = 'half_year'; }`. Edited on the Calendar screen ("A student who leaves is charged through: the month they leave / the half-year they leave in"), saved with `SaveSetting`.
  - `LeaverSettlement::chargedThrough(CarbonImmutable $leftOn, LeaverChargedThrough $rule, array $halfYears): CarbonImmutable`, pure; `$halfYears` is `list<array{from: CarbonImmutable, to: CarbonImmutable}>`. `Month`: `$leftOn` itself. `HalfYear`: the `to` of the period that holds `$leftOn`; `$leftOn` itself when none does (R35).
  - `LeaverCharges::halfYears(string $academicYearId): array` (the year's half-yearly rows as periods) and `LeaverCharges::chargedThrough(Enrolment $enrolment): ?CarbonImmutable` (null while the enrolment has no leaving day; reads the setting and the periods once).
  - Used in place of the leaving day wherever "the month of leaving" bounds money: `SettleLeaver` hands it to `LeaverSettlement::forCharge()`; `LeaverCharges::plan()` hands it to `LeaverSettlement::for()` in place of the raw `left_on` (it is what the screen shows before settling, and must agree with what `SettleLeaver` then cancels); `LeaverCharges::toSettle()` starts from the month after it; `DuesInputs` hands it to `EnrolmentFacts` as `leftOn`, so generation keeps issuing a leaver's instalments through that month (N12, R34). Checked: the only reader of `EnrolmentFacts::leftOn` is `ExpectedCharges.php:131`, and it bounds **every plan head** of the enrolment, so hostel, mess and transport are billed through the half-year too, not tuition alone; the leavers worklist in `NeedsAttention` keeps its SQL bound (the leaving month, a superset) and then keeps only enrolments for which `toSettle()` finds a charge.
  - The settlement's mark and request keep the real leaving day in `left_on`, as today; only the months change.

- [ ] **Step 0: Check main first,** exactly as F2.3's Step 0 (the same command; merge `main` first if it has commits to those files; go on if it has none; add the leaver files this task touches to "Files that will conflict with main"; never copy uncommitted work, never read the other worktrees).
- [ ] **Step 1: Write the failing tests.**

```php
// LeaverSettlementTest (added)
it('answers the leaving day itself under the month rule');
it('answers 31 August 2026 for a leaver of 14 April 2026 and 28 February 2027 for a leaver of 10 October 2026 under the half-year rule');
it('answers the leaving day when no half-year period holds it');
// LeaverChargedThroughTest
it('changes nothing while fees.leaver.charged_through is month');                                                              // the existing leaver tests stay untouched and green
it('settles an annual payer who left on 14 April having paid nothing, the annual charge at the full Nu. 1,50,000 (no plan discount in this school): September to February, Nu. 75,000, is cancelled and Nu. 75,000 stays owed');
it('cancels nothing for an annual payer who left on 10 October');
it('still issues May, June, July and August to a monthly payer who left on 14 April, Nu. 12,500 each, and nothing from September');   // Review Focus 5
it('bills a leaver\'s hostel and transport heads through August as well: the rule bounds every plan head, not tuition alone');   // R34
it('issues the June to August quarter to a quarterly payer who left in April, and neither of the later two');
it('never issues the second half-yearly instalment to a leaver of April, and cancels it whole if it was already issued and unpaid');
it('moves nothing that was paid: an annual payer who paid in full and left in April gets no cancellation');
it('lists a leaver for settlement only when a charge covers a month after the half-year they left in');
it('shows on the leavers worklist the same cancellation SettleLeaver then makes: LeaverCharges::plan() uses the charged-through day');
it('keeps the real leaving day on the settlement\'s mark and on a request waiting for the principal');
it('accepts month and half_year for the setting, refuses anything else, and needs fees.setup.manage');
```

- [ ] **Step 2: Run** the files. Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Light gates** (`npm run build`), then commit `feat(fees): a leaver may be charged through the half-year they leave in`.
- [ ] **Step 5: Review:** every read of a leaving day in Fees found and classed (bounds money: uses the lookup; names the day: keeps it), generation for a leaver, the worklist. One fix round; re-review if it touched `CancelCharge` or `LeaverSettlement`.

---

### Task F3.2: coming back, and the pilot's rule

**Review: yes** (it changes which months of a returned student are cancelled or charged again).

**Files:**
- Modify in `app/Modules/Fees/`: `Queries/LeaverCharges.php` (`gaps()`, `aways()`, `returnMonth()`, `reissuable()`, `awayCharges()`), `Actions/{SettleAwayMonths,ReissueCancelledMonths}.php`, `Livewire/NeedsAttention/{Readmitted,Away}.php` if they word the months, `lang/en.json`, `database/seeders/DemoSeeder.php` and `database/seeders/Demo/*`, `tests/Feature/Demo{Seed,Books}Test.php`.
- Test: `tests/Modules/Fees/LeaverReturnsTest.php`.

**Interfaces:**
- Consumes: F3.1's `LeaverSettlement::chargedThrough()` and `LeaverCharges::halfYears()`; `LeaverSettlement::away()` and `reissue()` (their own arithmetic is not changed).
- Produces: the months away of a returned student start the month after the charged-through month of the day they left (today: the month after the leaving month) and end the month before the return, for each gap between placements; a return inside the half-year they left in has no month away. `ReissueCancelledMonths` hands `reissue()` an `$awayFrom` worked out the same way.

- [ ] **Step 0: Check main first,** exactly as F2.3's Step 0.
- [ ] **Step 0a: Read before writing the tests.** `LeaverCharges::aways()` takes the first month away as the month after the leaving month (`$left->startOfMonth()->addMonth()`); `LeaverSettlement::away()` and `reissue()` count a month as away when it is on or after `$awayFrom` and before `$back`, so an `$awayFrom` at or after the return month yields no month away with no change to their arithmetic (checked when this plan was written). Read `ReissueCancelledMonths` and `SettleAwayMonths` and confirm where each gets its `$awayFrom`: both must take it from the one place this task changes. If either works it out itself, change it there too and say so in the report.
- [ ] **Step 1: Write the failing tests.**

```php
// LeaverReturnsTest
it('finds no month away for a student who left on 14 April and came back in June under the half-year rule');
it('cancels September only for one who left on 14 April, was never settled, and came back in October');
it('re-issues from November for a settled leaver of April who comes back in November: September and October stay cancelled');
it('keeps today\'s months away and re-issue while the setting is month');
// DemoSeedTest (added; read the file fresh)
it('sets the pilot\'s fees.leaver.charged_through to half_year, and its seeded leaver is charged through the half-year they left in');
```

- [ ] **Step 2: Run** the files. Expected: FAIL.
- [ ] **Step 3: Implement,** then the seed: the setting, and the seeded leaver's figures in `DemoBooksTest` as they now come out.
- [ ] **Step 4: Light gates**, then commit `feat(fees): a returned student's months away follow the half-year rule; the pilot charges leavers by half-year`.
- [ ] **Step 5: Review:** the months away for each gap, a second leaving, the seed's figures. One fix round.

**F3 end:** nothing runs here but the task gates.

---

## Phase Z: the records (Task Z1)

### Task Z1: the documents, and the pilot's data checked whole

**Review: no.**

**Files:**
- Modify: `docs/HANDOFF.md`, `docs/ARCHITECTURE.md`, `docs/superpowers/specs/2026-11-15-fees-and-accounting-design.md`, `tests/Feature/Demo{Seed,Books}Test.php` (only if a figure of an earlier phase moved when a later one landed).

- [ ] **Step 1:** `docs/superpowers/specs/2026-11-15-fees-and-accounting-design.md`: in the decision table of section 13, add D54 (the security deposit: held as a liability per student, never billed, released in three parts on the principal's approval), D55 (the quarterly plan, and a plan added to a year in use), D56 (a plan discount may have to be earned by paying in time, on the received-on date typed, listed in "Plan discounts given"; sibling and lump-sum discounts add up on the full fee), D57 (a leaver may be charged through the half-year), and amend D40 (two bill limits, a second approver above the principal's) and D22 (the leaver rule is a setting); the line "53 defaults: D1 to D53" becomes 57 and D57; the chart of section 3.11 names 2400 "Security deposits held" as a student control account and gains 4295 "Deposits kept for damages". Add P20 to P25 to the recipes of section 4.4 (P18 and P19 there are the ledger's own, N14), the three new settings to the settings table of section 3, the new permissions to section 6.1, and the third per-student tie to section 5. Owner column: "Owner, to confirm" for each, pointing at this plan's rulings.
- [ ] **Step 2:** `docs/ARCHITECTURE.md`: 3.13 (a document's rule may depend on its own data: the bill's tier; one model may feed two queues when it is split by tier), 3.8 (`settingGuards`), 4.4 (Fees posts deposits to a third student control account; the chart's 2400 and the two mappings), 10.2 (the guard rail edits of B1.1 and B1.3). Add a line to the decision log of section 14.
- [ ] **Step 3:** `docs/HANDOFF.md`: what was built, the settings each school must set to turn a rule on, the command `ledger:security-deposits`, the rulings waiting for the owner (the two ledgers below), and the questions still with the accountant (the spec's section 10).
- [ ] **Step 4:** Seed `sms_answers` from scratch as the seeder's instructions say and run `TEST_DB_NAME=sms_test_ans composer test -- tests/Feature`. The pilot must hold, together: the director and the two limits (B1.3), the deposits and one release (B2.6), the quarterly payer and the moved dates (F1.2), the lump-sum, sibling and late payers (F2.4), the half-year leaver rule (F3.2).
- [ ] **Step 5: Light gates**, then commit `docs: the pilot school's fee and approval rules in the handoff, the architecture and the fees design`. No em dashes and the banned word nowhere in the lines this task added (search the three files for the long dash, U+2014, and compare with the count before the task).

---

## Task summary

| Task | Title | Depends on | Review |
|------|-------|-----------|--------|
| B1.1 | The tier on the bill, and who may decide it (every door) | the branch | **yes** |
| B1.2 | Saving the two limits (the settings guard; who may raise the limit) | B1.1 | **yes** |
| B1.3 | The director's queue, the bill screens, the pilot's director | B1.2 | **yes** |
| B2.1 | Account 2400 becomes the students' security deposits; 4295 for damages kept | B1.3 | **yes** |
| B2.2a | A deposit received, and its tie to the books (P24) | B2.1, B1.2 (nullable money field) | **yes** |
| B2.2b | Voiding a deposit, and its receipt | B2.2a | **yes** |
| B2.3 | Opening deposits, typed or imported (P25) | B2.2b | **yes** |
| B2.4a | A fee payment may come from the deposit (the payment method) | B2.3 | **yes** |
| B2.4b | Asking for a release and deciding it (P21, P22) | B2.4a, B2.2b | **yes** |
| B2.5 | Paying the refund part (P20), voiding a release | B2.4b | **yes** |
| B2.6 | The deposit on the screens, its report, the pilot's deposits | B2.3, B2.5 | no |
| F1.1 | A fourth plan, quarterly | B2.6 | **yes** |
| F1.2 | A plan added to a year in use; no silent gap; the pilot's dates | F1.1 | **yes** |
| F2.1 | Pay-by days on a plan term; the charge carries the offer | F1.2 | **yes** |
| F2.2 | The discount given when in-time money covers the net price (P23) | F2.1 | **yes** |
| F2.3 | The discount taken back | F2.2, B2.5 (`voidWithin`), main checked | **yes** |
| F2.4 | The hint, the "Plan discounts given" report, the pilot's discounts | F2.3 | no |
| F3.1 | Charged through the half-year: setting, lookup, billing, settling | F2.4, main checked | **yes** |
| F3.2 | Coming back; the pilot's rule | F3.1, main checked | **yes** |
| Z1 | The documents; the pilot's data checked whole | all | no |

One builder works through the tasks in this order (the spec's section 8: B1 and B2 share `lang/en.json`, the property operations and the counts in `MoneyControlsTest`, and every later phase builds on the one before).

## Plan-end gates

The whole plan is one phase (R47), so these run once, after Z1's commit, in this order:

1. **Minors.** Fix the Minors list together; commit `fix: the minors of the pilot school's fee rules`.
2. **Full gates:** `TEST_DB_NAME=sms_test_ans composer test` (the serial run); the seed sweeps (`DemoSeeder` on a fresh `sms_answers`, then `php artisan ledger:verify --all-schools`: every finding list empty); `TEST_DB_NAME=sms_test_ans composer mutate`, with `App\Modules\Fees\Posting`, `App\Modules\Fees\Calculation`, `App\Modules\Payables\Posting` and `App\Modules\Payables\Calculation` at 100. `MutationScope::NAMESPACES` (`tests/Support/MutationScope.php:28`) is a written list of namespaces; every new Posting and Calculation class of this plan, `Calculation\PlanDiscountRule` and `OpenCharge::openFor()` among them, lands in a namespace already listed, and Actions are not in scope, which is why the discount's conditions live in the pure class. Add no excuse: kill each mutant with a test or remove the code no input can tell apart.
3. **One whole-plan review by Fable** (the money paths end to end: a bill through both tiers and the limit that cannot be lifted from below; a deposit from receipt to release and void; a pay-by charge through payment, advance pass, void and cancellation; a leaver under both rules; tenancy of every new route) and **one fix wave**.
4. **Simplify, once,** on the diff from the plan's first commit to `HEAD`; light gates; commit `refactor: simplify the pilot school's fee rules`.
5. The controller then runs the browser test, its fixes and the second simplify pass the spec's section 8 names (outside this plan), and reports the rulings ledgers and "Files that will conflict with main" to the owner.

---

## Ledger

The working records are in `.superpowers/sdd/2026-12-15-pilot-school-fees/` (progress.md, ledger.md and each task's report).

### Rulings made in the spec, for the owner (R1 to R12, carried over)

| # | Ruling | Cost if wrong |
|---|--------|---------------|
| R1 | Either director may approve a bill above the principal's limit; one decision settles it. | Not cheap: two signatures need a second decision per document (columns, triggers, screens, their own review). |
| R2 | The second tier covers supplier bills only. Refunds, write-offs, concessions, budgets and journals stay with the principal. | Medium for each further document type; the bill work shows the pattern. |
| R3 | The accountant still approves alone at or below Nu. 10,000. | A setting. |
| R4 | The lump-sum discount is earned by paying through 31 March (`pay_by_days` 30). | Data: one number in the schedule. |
| R5 | "Term" for a leaver means the half-year (fee months 1 to 6 and 7 to 12). | Small: the lookup is one function. |
| R6 | The monthly plan stays available. | None. |
| R7 | Quarterly dates as printed, 1 April included. | Data. |
| R8 | The deposit is not billed; the system lists who has not paid it. | Medium if the school wants reminders for it. |
| R9 | A deposit release is proposed by the accountant and approved by the principal. | A permission change. |
| R10 | Deposit kept for damages is Miscellaneous fee income. **Replaced by R46.** | See R46. |
| R11 | The confirmation fee is a fee payment in advance, not a fee of its own; it is not refunded if the family withdraws. | None in code. |
| R12 | Sibling discounts stay manual, with the principal's approval. | Medium to automate. |

### Rulings made in planning, for the owner

| # | Ruling | Cost if wrong |
|---|--------|---------------|
| R13 | The bill's tier is kept after a decision by the freeze the bills table already has, not by the approval trigger's list, which cannot be declared again (N1). | None. |
| R14 | A module may guard its settings (`settingGuards`, called by every save under the settings lock), and the Money settings page takes a money setting that may be empty. Payables' guard keeps the principal's limit above the approval limit, refuses it while nobody can approve above it, and lets only a high approver raise or remove it (R49). Saving an empty value for a setting never set is no change. | Low: a small Platform change every later module can use. |
| R15 | Bills feed two approval queues, one per tier; the guard rail pins that one exception by name (N3). | None. |
| R16 | The approvals guard rail signs in a custom-role decider for a permission no built-in role holds (N4). | None. |
| R17 | "Somebody live holds the high permission" means a staff record that is not archived holds a role with it. Whether they have an email to sign in with, and whether the role also holds what the bill page needs (`payables.report.view`), is not checked: the refusal's text says what a director's role needs, and the seeded Director role holds it. | Low: a director added without an email, or on a role without the reports permission, cannot act until that is put right; the bills list warns only when nobody holds the permission at all. |
| R18 | The tier is by amount alone and is fixed when the bill is submitted; a high bill always waits, whatever the approval limit holds. A maker who last moved either limit gets no automatic approval, but their bill's tier is still by amount. If the last director is later archived, the limit stays; bills above it wait, the bills list says so, and their maker may withdraw them. The limit can then be lowered by anyone who saves money settings but removed or raised only by a high approver (R49), so the school must add a director to get out. | Low to medium: a bill already waiting for a director cannot be handed to the principal; and a school with no director left cannot clear the limit itself (support can, by a custom role). |
| R19 | "Used for unpaid fees" becomes a fee payment of the new method "From the security deposit", numbered from the deposits' `DEP-` counter, into no money account. It is left out of the receipt register and the collection reports, as an opening credit is (N5). | Medium: every list that tells real receipts from other payments was swept once; a missed one shows deposit money as collected. |
| R20 | That payment cannot be voided on its own; voiding the release voids it (and the release is refused while a fee refund holds part of it). | Low. |
| R21 | (Replaced by R46.) Deposit kept for damages went to 4290 Sundry income. | See R46. |
| R22 | One bank journal number may not be on two standing deposits of the same student into one account (the index). The same number on a fee receipt, or on another student's deposit, is refused unless the accountant ticks "the same transfer", because families pay fees and deposits, and siblings' deposits, in one transfer (N7). The cross-checks are reads under the student's locks: two clerks entering one number for two different families at the same instant are not stopped here and show at bank reconciliation, where one bank line can be matched by hand to several entries when their totals agree (the Reconcile screen, `Banking/Livewire/Reconcile/Account.php:218`, through `MatchByHand`); the auto-matcher will not propose such a match. | Medium: without the tick a combined transfer could not be entered at all; with it, a careless tick lets one transfer be counted twice until the bank is reconciled. |
| R23 | A deposit receipt is rendered when asked and not stored: it states only facts that never change. | None. |
| R24 | A school whose 2400 already has entries cannot have it changed (a reversal adds entries; the database refuses while any exist). Such a school gets a separate account, the first free of 2410 to 2499, through `ledger:security-deposits --school=<slug>`, run by support when the school starts taking deposits; the old figure on 2400 is the accountant's to move by journal. | Low. |
| R25 | Adding a plan to a year adds calendar rows only. A schedule published before the plan existed gives it no discount; the next schedule draft carries a term for it (N8). | None. |
| R26 | The deposit shows on the fee statement PDF as one line under the totals, outside the balance, and never on the statement's rows or in fees owed. | Low. |
| R27 | The fees part of a release may not exceed what the student owes when it is asked. It is not checked again at approval: what the charges no longer need stays the student's advance, refundable like any advance. | Low. |
| R28 | Money received in time is never placed on a pay-by charge beyond its net price; the rest is held in advance (N10). | Low: a parent who pays the full fee in March has Nu. 7,500 in advance for next year or a refund. |
| R29 | The offer (amount, rate, last day) is written on the charge when it is issued and never changes. The last day is the charge's own issue day plus the days, so a late joiner gets the same number of days. | Low: if the school means a fixed date for everyone, the rule is one line. |
| R30 | Taking a discount back needs no permission of its own: the void or release that causes it is the check (N11). | None. |
| R31 | A cancellation or a write-off on a charge ends its offer: a discount already given is reversed first and is not given again on the part kept. This fires on every part cancellation: a leaver who earned 5% and then leaves pays the months kept in full; so does a returned student's months away; and a child moved to a cheaper class by a price correction loses the whole 5% of that charge, though the family paid in time. | Medium, and an owner or accountant may well disagree for the class correction: keeping the discount on the part kept means the cancellation writes it again by share, as it does a concession. |
| R32 | The discount is given exactly when in-time money covers the net price and the charge has room. Late money already on the charge uses that room, so it blocks the discount until the accountant releases it by hand; nothing prompts them to. Nothing is given or taken by the passing of a date. | Low to medium: a family that paid part late and the rest in time, within the last day, gets no discount unless the accountant notices. |
| R33 | In reports a plan discount given counts with concessions, and it posts to the fee head's concession account: lump-sum discounts and scholarships sit in one account, "Fee concessions and scholarships", with no account of their own. The statement shows the discount as its own row, and "Plan discounts given" lists them. | Low to medium: an auditor who wants prompt-payment discounts apart from scholarships needs a new account and mapping per head, and a reclassifying journal for what was posted. |
| R34 | Under the half-year rule, billing continues for a leaver through the half-year, for **every plan head** of the enrolment, not tuition alone: a monthly or quarterly payer is still issued tuition, hostel, mess and transport up to its end (N12). | Medium: the spec did not say this in words, and the school's document speaks of the term's fee, which may mean tuition only; limiting it to some heads needs a flag on the head. Without the rule in billing at all it would only bite families billed ahead. |
| R35 | The half-year periods are the year's half-yearly calendar rows; a leaving day no such row holds is charged by the month rule. The setting is on the Calendar screen. The settlement keeps the real leaving day on record. | Small. |
| R36 | A release may be asked at any time, not only for a leaver (damage mid-year), and a student has at most one waiting release. | Low. |
| R37 | A release not yet paid is voided by the accountant. A release that has been paid is voided as fee payments are (D20): the accountant on the day it was marked paid, only the principal after. (Changed in the build by C-8 and C-15: an approved release by the accountant only on the day it was decided; a paid one only when it was both decided and marked paid that day.) A new release needs the principal again. `fees.deposit.approve` is ticked with the other Fees approvals as one set. A deposit's own void follows the same same-day rule. | A permission change. |
| R38 | An opening deposit takes an `OPN-` number, one per student, and the opening import gains a `deposit` column beside owed and credit. | Low. |
| R39 | The standard deposit amount and the `DEP-` number format are money settings (`settings.money.manage`), on the Money settings page. | Low. |
| R40 | The plans are listed monthly, quarterly, half-yearly, annual, and every calendar made from now on carries the four quarterly rows, whether or not the school offers the plan. | None: an unused row bills nobody. |
| R41 | A fee enrolment is refused when the school's default plan has no rows in that year, not made on a plan that would never bill. | Low. |
| R42 | The pilot's moved instalments are due on the 10th of the month they are issued in. | Data. |
| R43 | No offer is written on a charge whose amount less its concessions is at or below the offer (a 95% to 100% scholarship): it earns no discount and is owed at what the concessions leave. An offer is whole or absent, never cut down. | Low: a family on a 96% scholarship pays the remaining 4% with no 5% off. |
| R44 | The money property test's school has a director and a principal's limit of three times the approval limit, so every run decides bills on both tiers. | None. |
| R45 | The spec's first draft numbered the deposit received P18 and the opening deposit P19; they are P24 and P25, because P18 and P19 are the ledger's manual and opening journals already (N14). The spec's v2 agrees. | None. |
| R46 | Deposit kept for damages goes to an income account of its own, 4295 "Deposits kept for damages", with its own mapping key `fees.deposit_kept`; every existing school gets the account. Replaces R10 and R21. | Low: a mapping, movable until the first release posts; after that a reclassifying journal. One more line in every school's chart. |
| R47 | The whole plan counts as one phase for the root `CLAUDE.md` rules 2 and 4 and for the whole-phase Fable review (the owner's instruction of 15 December 2026 to finish fast and simplify once at the end): light gates after every task, a review and one fix round after every money task, and at the plan's end the serial run, seed sweeps, mutation testing, one whole-plan Fable review with one fix wave, then simplify. | Medium: a fault that only the serial run, a seed sweep or mutation testing finds is found after twenty tasks, not after five, and costs more to trace. |
| R48 | A plan discount is given on the received-on date the clerk typed, with no approver: a payment entered in April with a March date earns Nu. 7,500. The control is after the fact: the report "Plan discounts given" lists every discount with the day its payment was entered and by whom, and flags those entered after the last day. | Medium: if the school wants a check before the fact, a discount on a payment entered after the last day would wait for the principal, a new approval with its own queue. |
| R49 | Raising or removing `payables.bill.principal_limit` needs `payables.bill.approve_high`; lowering it is free to whoever may save money settings; setting it for the first time is too, provided a live high approver exists (review C1: otherwise the principal could lift the tier above himself and approve). Money control pair `[payables.bill.approve, payables.bill.approve_high]`. | Low: a director must be signed in, with the money settings permission, to raise the limit; a school admin alone cannot. |
| R50 | A Director role needs `payables.bill.approve_high` and `payables.report.view` (the bill page's route); the seeded one holds both and not `payables.bill.approve`. The doors of `VoidBill` and `ConfirmOpeningBill` and the bill's photo take either tier's permission. | None. |

### Rulings made during the build, for the owner

| # | Ruling | Cost if wrong |
|---|--------|---------------|
| R51 to R214 | In the task reports (`.superpowers/sdd/2026-12-15-pilot-school-fees/task-*-report.md`), with their costs. | |
| C-15 | (Controller, final review A, I1; extends C-8.) A paid release approved on an earlier school day needs `fees.deposit.approve` to void, even when it was marked paid today. | The principal must act to undo a release the accountant marked paid today but he approved earlier. |
| C-16 | (Controller, final review A, I2.) The parent API leaves out a payment made from a security deposit, and its receipt link answers "not found", until the owner answers merge carry C4. | Parents do not see fees settled from the deposit in the app; the statement still shows them. |
| C-17 | (Controller, final review B, I1; overturns R185.) A write-off found stale because the family paid in time meanwhile is refused; the discount stays. | The clerk asks the write-off again for what is really owed. |
| R215 to R226 | The fix wave's own rulings, in `.superpowers/sdd/2026-12-15-pilot-school-fees/fix-wave-report.md`, with their costs. | |

### Review findings, and where each was settled (Fable's review of 15 December 2026)

| Finding | Settled in |
|---|---|
| C1 the principal could lift the tier above himself | B1.2 (guard, tests, pair), R49 |
| I1 one void event for two journals | B2.5, the recipes note |
| I2 a taking back dated before the discount | F2.3 |
| I3 `applyAdvance` loses the offer between lines | F2.2 |
| I4 a scholarship that leaves no more than the offer | F2.1, R43 |
| I5 the third tie crashes `ledger:verify` without the mapping | B2.2a |
| I6 siblings' deposits in one transfer | data model, B2.2a, R22 |
| I7 counter order; one sorted pass for a release's reversals | B2.4b, B2.5 |
| I8 the doors a director walks through | B1.1, B1.2, B1.3, R50 |
| I9 the main check | F2.3, F3.1, F3.2 Step 0 |
| I10 where the release call site goes | F2.3 |
| I11 the kept-for-damages account | B2.1, N6, R46 |
| I12 task size; the rule in the mutation scope; gates | B2.2a/b, B2.4a/b, `PlanDiscountRule` (F2.2), R47 |
| Minor: `Outstanding::takenOff()` | F2.2 |
| Minor: a high bill waits whatever the limits hold | B1.1 |
| Minor: `SaveSetting::many` and null on a missing row | B1.2 |
| Minor: `InboxTest`'s other pinned counts | B2.4b Step 2 |
| Minor: `fee_deposits_held` locks the fee enrolments | data model (the trigger) |
| Minor: a release that ends at `approved` is frozen | data model, B2.4b |
| Minor: the hint and older dues | F2.4 |
| Minor: lock order tests for the deposit Actions | Global Constraints, B2.2a, B2.2b, B2.4b, B2.5 |

Every minor was applied, so none is carried to the list below.

### Files that will conflict with main (filled by F2.3, F3.1 and F3.2)

| Task | File | Main had commits to it at Step 0? |
|---|---|---|
| | | |

### Minors list (filled during the build)

| Task | Minor | Fixed in |
|---|---|---|
| | | |
