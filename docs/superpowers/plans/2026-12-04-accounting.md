# Stage 1: Accounting (Ledger Screens, Payables, Banking, Reports and Close) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task by task. Steps use checkbox (`- [ ]`) syntax for tracking. Don't tick them; the controller does.

**Goal:** The pilot school's accountant keeps the whole set of books on the staff web: the chart of accounts, journals, supplier bills and payments, petty cash, bank statements and reconciliation, budgets, the month-end reports and the month close, all on the ledger that fees already post to.

**Architecture:** The same modular monolith. `Ledger` gains its screens, manual and opening journals, reports, budgets and the real month close. Two new switchable feature modules, `Payables` and `Banking`, depend only on Platform and `Ledger\Contracts`; they never import each other or Fees, and meet only in the ledger. Every money document is written and posted in one transaction by one Action through `Poster`. Where a screen has to cross a module line (a journal's link to its document, the approvals inbox, matching a bank line to a fee receipt), it goes through a Platform registry or a Ledger contract that each module fills in.

**Tech Stack:** As the fees plan. No new packages are expected; `openspout/openspout` reads statements and writes Excel, `dompdf/dompdf` renders PDF. Latest stable versions, unpinned.

**Spec:** `docs/superpowers/specs/2026-11-15-fees-and-accounting-design.md` (the design; this plan covers its §12 Phases L, E, F and G) and `docs/ARCHITECTURE.md` (binding). Section references like "§3.9" mean the design unless prefixed "ARCH". "D40" means the design's default D40 in its §13. "Fees plan" means `docs/superpowers/plans/2026-11-15-fees.md`, whose "as built" blocks say what exists.

**Starts after:** HEAD `ca56b0d` (fees, the two-school demo seed and the year-end screens committed; 2079 tests).

## Global Constraints

Everything in the fees plan's Global Constraints still holds (words, money, Actions only, tenancy, no delete, insert-only facts, posting, raw SQL, transactions, counter order, TDD, the four gates, `/simplify`, never push, never touch the dev database's data). `.superpowers/sdd/2026-11-08-stage-1-foundation/globals.md` stays the implementer's summary of what exists. In addition:

- **Words.** "facilitator", never "teacher". No em dashes in any text a person reads (screens, PDFs, docs, translation files).
- **Module boundaries.** `Payables` and `Banking` declare `dependsOn: ['ledger']` and import only `Platform\` and `App\Modules\Ledger\Contracts\`. Only `Modules\Ledger` references `Journal` and `JournalLine`. `Poster` is called from `Actions` only.
- **New modules are switchable.** `payables` and `banking` each have a `switch` with `requires: ['ledger']`, a `setupPermission`, a `readiness` class and a `startRoute`. Every route carries `can:<permission>` then `module:<key>`, and every new screen joins the lists of `ScreenPermissionsTest` and `RouteAuthorisationTest`.
- **Voidable facts (A4).** `bills` (once approved), `bill_payments`, `petty_cash_vouchers`, `money_transfers`, `bank_adjustments` and `bank_matches` keep UPDATE behind `freezeRows(settableOnce: ['voided_at', 'voided_by_user_id', 'void_reason'])` with a `void_complete` CHECK. Their allocation tables are `insertOnly()`; `bill_lines` are the one exception, rewritten while the bill is a draft and frozen by `BillTriggers` after it (M8). A void always takes a reason and is audited. A void of a document that posted reverses its journal with `Poster::reverse($poster->posted(type, id, $event), $date, $reason, 'voided')`, where `$event` is the document's own posting event (`approved` for a bill, `recorded` for the others), dated the original's date while its month is open, else today (months locked in date order). A `bank_matches` row posts nothing, so its void reverses nothing.
- **Form-made ids (§5.3).** `bill_payments`, `petty_cash_vouchers`, `money_transfers` and `bank_adjustments` take their id from the form (`#[Locked] public string $formId`, `Platform\Database\FormId`) and store `payload_hash`; a resend with the same details returns the stored document, other details are refused.
- **Two dates (§5.4).** A money document has its fact date (`paid_on`, `spent_on`, `transferred_on`) and `entry_date`. A closed month refuses with `<field>|<module>.<doc>.period_closed`, and the form then offers "Post on today's date instead". A fact date in the future or before the switch-over date is refused.
- **Lock order.** Extends design §5.5; an Action takes only the steps it needs, always in this order: (1) the school's settings lock when it reads a limit it must not race (`SubmitBill`); (2) the **supplier** row `FOR UPDATE` (serialises all payables work for one supplier, as the fee enrolment does for a student); (3) the supplier's **bills** `FOR UPDATE` in id order; (4) the document's own row; (5) the **petty cash lock** (`Payables\Queries\PayablesLocks::pettyCash($accountId)`, a transaction advisory lock) or the **bank account** row `FOR UPDATE` (`bank_accounts`, for matching and reconciliation); (6) `Periods::lockOpen($entryDate)`; (7) the document's own counter; (8) `Poster::post` (journal counter, then each line's account `FOR SHARE`). A transaction that write-locks a `ledger_accounts` row never posts (design §5.5), so nothing in this plan locks one to guard a balance.
- **An account the user chose is checked first.** Before posting, an Action checks a money account with `MoneyAccounts::isMoneyAccount($id, $kind)` and an expense, income or other account with `ChartAccounts::lockPostable($id, $type)`, and refuses with its own `FieldError`; the lines trigger would otherwise surface as a raw `QueryException`.
- **The money harness.** Every Action that calls `Poster` adds its operation to `tests/Support/Money/Operations.php` in the same task, every `Posting/` class has a worked-example test (`PostingCoverageTest`), and `MutationScope::NAMESPACES` gains each new `Posting`, `Calculation` and `Verify` directory in the task that creates it. `ChecksBooksAfterEach` already runs over `tests/Modules`.
- **Subledgers and checks.** Payables ties Accounts payable per supplier to its bills through a tagged `SubledgerChecks` (E2b). Payables and Banking each tag a `CloseChecks` (E2b, E4, F4). Both tag an `AccountUsage` so an account a document uses is never archived.
- **Defaults are data.** D35 to D52 are the accountant's to confirm; each is built as a setting, a template row or a seed, never a literal in `Calculation` or `Posting`. Each task lists the defaults it builds.
- **Commit trailers.** End every commit message with the attribution lines from the session's system reminder.

## Review Focus

1. **A bill is never paid beyond what is owed**, also when two payments race or a payment is replayed. Pinned in E3 (Action test, trigger test as `sms_app`, race).
2. **A statement imported twice, or overlapping the last one, adds no line twice**, and two genuine identical lines on one day both survive. Pinned in F2.
3. **A match never survives a void unnoticed.** A bank line matched to a receipt that is later voided goes back to unmatched, and a completed reconciliation that leaned on it is shown as needing attention. Pinned in F3a and F4.
4. **Nothing slips into a month between the checklist and the close**, and months close and reopen in order only. Pinned in G4 (race on two connections).
5. **The accountant never approves their own bill above the limit, and cannot lower the bar by changing the limit themselves.** Pinned in E2a.
6. **A manual journal cannot touch receivable, advance or payable** without the principal's override and a reason. Pinned in L3.
7. **Every report's total equals the ledger's.** Trial balance balances; the balance sheet balances with computed surplus; net cash flow equals the change in money accounts; owed by supplier equals Accounts payable. Pinned in L2, E5, G1, G2, G5.
8. **Petty cash cannot be overdrawn by two vouchers saved at once.** Pinned in E4.
9. **A statement file that is not what the column map expects is refused in words, never half-imported** (wrong columns, text in an amount cell, a formula cell with no saved value, an empty file, balances that do not add up). Pinned in F2.
10. **Support and the school admin see the books but record nothing; a facilitator sees none of it.** Pinned by the screen tests of every task and the two route guard rails.

---

## Plan notes: where the design met the code as built

Each conflict found while writing this plan, and how the plan resolves it. Each is a ruling the owner can overturn; none changes a table the pilot already holds data in.

| # | Conflict | Resolution in this plan |
|---|----------|------------------------|
| M1 | L2's "a journal links to its source document" needs Ledger to open a Fees, Payables or Banking page, and Ledger imports none of them. | A Platform registry. Manifest field `sourceLinks: list<class-string<Platform\Ui\Contracts\SourceLink>>`; `SourceLink::url(string $sourceType, string $sourceId): ?string` and `label(string $sourceType): ?string`. `Platform\Ui\SourceLinks::for($type, $id)` asks each module that is on. L2 builds the registry and Fees' implementation; E and F add theirs. |
| M2 | F3 matches a bank line to a fee payment's `bank_ref_key` or a bill payment's reference, and lists uncleared journal lines, but Banking may not read `journal_lines`, Fees or Payables. | Two Ledger contracts, built in F3a. `Ledger\Contracts\MoneyLines` returns the journal lines on one money account as `MoneyLine` value objects (line id, journal no, entry date, source type, id and event, side, amount, description, whether its journal is reversed or is a reversal). `Ledger\Contracts\SourceReferences` (tag `ledger.source_references`): `referenceKeys(string $sourceType, list<string> $sourceIds): array<string, string>`, implemented by Fees (`fees.payment`: `bank_ref_key`), Payables (`payables.bill_payment`) and Banking (`banking.transfer`). The key is always `Platform\Support\ReferenceKey::of($text)`: trimmed, upper-cased, spaces and dashes removed, the rule Fees already uses (E3 creates it; F2 makes Fees' own normaliser delegate to it). |
| M3 | A voided document leaves two lines on the bank's ledger account (the original and its mirror) that no statement will ever show. | A journal line whose journal is reversed, and the reversal's line, clear each other: `MoneyLines` marks both and the matcher and the reconciliation leave them out. A match on such a line no longer clears the journal line, but it still counts against the statement line: the statement line is shown as "matched to a voided entry" and stays out of matching (the matcher skips it, a match by hand is refused) until the accountant voids that match. Fees' `VoidPayment` is not changed. |
| M4 | Reconcile's "create the missing entry from a statement line" would have Banking call `RecordPayment` or pay a bill. | Banking creates only its own documents (a transfer, a bank adjustment) in place. For the others it shows links from a manifest field `bankLineLinks: list<array{route, labelKey, permission, direction}>` (`direction` the string `'in'` or `'out'`) carrying the amount, date, reference and the bank's ledger account id as query parameters; Fees' Record payment and Payables' Pay bills read them as defaults. After saving there, the nightly and on-demand matcher pairs the line. |
| M5 | The approvals inbox (E5) covers Fees, Payables and Ledger documents; it cannot live in Payables. `ApprovalRegistry` was deleted in the fees plan's A5 follow-up for E5 to re-add. | Platform owns it. Manifest field `approvals: list<class-string<Platform\Approvals\Contracts\ApprovalQueue>>`; a queue has `key()`, `label()`, `permission()`, `count(): int` (waiting for this user, never their own) and `url()` (the module's own page, where the document and its photo are shown and decided). `/approvals` (`can:approvals.view`, a Platform permission granted to every role that holds a registered queue's permission) lists the queues the user may decide, with counts; the shell shows the total. Fees' three tabs stay where they are and register as queues. |
| M6 | §3.15 gives "the petty cash count was entered and agrees" to Banking, the count has no table, and the petty cash screen is Payables'. A top-up "is a transfer in Banking", which E4 cannot import and which is built later. | The count is Payables': `cash_counts` (E4) and Payables' close check. The top-up is a link (`Route::has('banking.transfers.create')` and the module on) that opens Banking's transfer form with the float account and the top-up amount filled; until F1 the screen says a top-up needs Banking. |
| M7 | "A voucher cannot overdraw the float" needs two vouchers serialised, and the float's `ledger_accounts` row must not be write-locked by a transaction that posts. | An advisory lock per float account (`PayablesLocks::pettyCash`), then the balance read through a new `AccountTotals::balance(string $accountId, ?CarbonImmutable $asOf = null): Money`. Only vouchers are guarded; a Banking transfer out of petty cash is the accountant's own act and is not refused. |
| M8 | `bills` and manual journal drafts are "Draft until approved, then Fact", but a model has one `Classified` class, and draft lines must be replaceable under "no delete". | As `fee_refunds` (fees plan N4): `bills` is Master, approvable, with `freezeRows(..., changeable: ['status'], when: "old.status in ('approved','rejected','void')", exitTo: ['status' => ['void']])`. `bill_lines` are deleted and rewritten by `SaveBill` only while the bill is `draft`; a trigger (`Payables\Queries\Schema\BillTriggers`) refuses any insert, update or delete of a line once the bill is submitted. Deleting a draft's lines is not a deletion of a record: the bill itself is never deleted. **A rejected document is final**: `approvable()`'s `{table}_decided` trigger freezes the approval columns and the decided columns once a decision is written, so a rejected row cannot be resubmitted. Each rejected bill, journal draft and budget offers "Copy to a new draft" (a new row with the same lines and, for a bill, the same photo file). `journal_drafts` and `budgets` follow the same shape. |
| M9 | A bill at or below the limit is "approved at once under the submitter's name", the first use of `ApprovalRule`'s threshold; the fees plan's Phase A review carried "the threshold setting must declare a permission, and a maker who moved the limit must not gain by it". | `SubmitBill` asks `ApprovalGuard::needsApproval()`. The setting `payables.bill.approval_limit` is editable only with `settings.money.manage` (principal and school admin; the accountant does not hold it, D33). As a second guard, a bill whose submitter is the user who last changed the limit always waits for approval (read from the setting's audit trail). **(check at build)** that the `decision_complete` CHECK accepts `decided_by_user_id = submitted_by_user_id`; the rule "maker never approves" is the guard's, for decisions, and an automatic approval is not a decision. |
| M10 | `PostingRequest.kind` is `normal` or `opening`; manual journals need `JournalKind::Manual` and must not be postable by another module. | `LedgerPoster` gains an internal `postManual(PostingRequest $request, bool $overrideControl): JournalRef` that is not on the `Poster` contract; only `Ledger\Actions\PostManualJournal` calls it. Other modules cannot reach it (they may use only `Ledger\Contracts`). |
| M11 | §3.16's opening journal is "entered on its own screen", and the opening check compares the system with "the figures the accountant typed". Two entry points for the same figures would disagree. | One entry point. The accountant types the old books' closing trial balance, every account, into `ledger_opening_figures` (L4). `PostOpeningJournal` posts the lines of every account that is not a control account, balancing to 3900. The control accounts (receivable, advance, payable) are compared with what Fees and Payables posted through their own opening documents. 3900 reads zero exactly when the typed figures balance and every control account agrees. |
| M12 | Banks made in Books setup have no `bank_accounts` row, yet matching locks that row. | `Banking\Actions\EnsureBankAccounts` makes a detail row (bank name from the account's name, no number, the generic parser) for every `money_kind = bank` ledger account that has none; it runs when Banking is switched on and when the Bank accounts screen opens. `AddBankAccount` stays the Ledger's. |
| M13 | `CloseChecks` has no runner, `ClosePeriod` has no checklist and no order rule, and the fees plan carried "a correction path for the financial year's start month". | G4 replaces the body of `ClosePeriod` (lock, then run every tagged check and the Ledger's own inside the transaction) and adds the order rules. Months reopen in reverse order only (the last closed month), or "months close in order" would not survive a reopen. The start month's correction path is the existing `ledger:reset-books` (before the first posting, platform owner, console); no new Action. |
| M14 | The `Report` interface returns flat rows, but income and expenditure, the balance sheet and the cash flow have sections, subtotals and comparison columns, and the month-end pack is several reports in one PDF, some from other modules. | Rows stay flat: each statement row carries `row_kind` (`heading`, `line`, `total`) which the kit table and the PDF view style; comparison figures are extra columns. The pack (G5) is a list of report keys and parameters rendered through `ReportRegistry` into one PDF, so Ledger names keys, not classes, and a module that is off is left out. The as-of fee outstanding it needs (fees plan C14 carry) is a new Fees report built in G5. |
| M15 | Design G6 "feeds foundation Task 21", but Task 21's demo seed is already committed. | G6 extends `DemoSeeder` with a year of books for both schools and adds the exit checklist. |
| M16 | §6.2's accountant home lists unmatched bank lines and approvals waiting; `HomeCard` exists and Fees uses it. | F4 adds Banking's card, E5 the approvals card. Nothing new in Platform. |

Smaller resolutions:
- Supplier and bank account numbers use Laravel's `encrypted` cast on a `text` column; `Auditable` already redacts encrypted attributes **(check at build)**. `account_no_last4` is stored beside it for display.
- `settings.money.manage` exists (`PermissionRegistry::SETTINGS_MONEY`) but no page uses it yet; E1 adds the Money settings page at `/settings/money`, listing every setting that declares it, and updates `NavigationTest`, which today pins that it gives no entry. L3's setting is saved through `SaveSetting` in its tests until that page exists.
- Vouchers are numbered per financial year with `Numbering::formatted()`: `payables.voucher.format` (`PV-{FY}-{000000}`), `payables.petty_cash.format` (`PC-{FY}-{000000}`) (D28).
- The nightly verify's result becomes a banner on the Journals screen in L2 (fees plan B5 carry), read from the audit log's `ledger.verify.failed` and `ledger.verify.passed`.
- Statement balances are stored as a non-negative amount with a sign column (`credit` or `overdrawn`), as money columns never go negative.

---

## File Structure

```
backend/
  app/Platform/
    Ui/              Contracts/SourceLink, SourceLinks (L2)
    Approvals/       Contracts/ApprovalQueue, ApprovalQueues, Livewire/Inbox, InboxHomeCard (E5)
    Support/         ReferenceKey (E3)
    Settings/        Livewire/MoneySettings (E1)
    Modules/         ModuleManifest gains sourceLinks, approvals, bankLineLinks
  app/Modules/
    Ledger/          Actions/{SaveAccount,SetMapping,SaveJournalDraft,PostManualJournal,ReverseJournal,
                     SubmitJournalDraft,ApproveJournalDraft,RejectJournalDraft,SaveOpeningFigures,PostOpeningJournal,
                     SaveBudget,SubmitBudget,ApproveBudget,RejectBudget,ClosePeriod (rewritten),ReopenPeriod},
                     Models/{JournalDraft,JournalDraftLine,OpeningFigure,OpeningEntry,Budget,BudgetLine},
                     Calculation/{RunningBalance,StatementRows,AccumulatedSurplus,CashFlow,BudgetSpread},
                     Queries/{JournalReads,BalanceReads}, Reports/*, Documents/MonthEndPack,
                     Contracts/{MoneyLines,MoneyLine,SourceReferences}, Support/{LedgerMoneyLines,CloseChecklist,LedgerCloseChecks},
                     Livewire/{Accounts,Mappings,Journals,JournalDrafts,OpeningBalances,GeneralLedger,TrialBalance,
                     Periods,Budgets,Reports,Approvals}
    Payables/        module.php, PayablesServiceProvider, PayablesPermission, enums, Models/*, Actions/*, Posting/*,
                     Calculation/BillOwed, Queries/*, Queries/Schema/BillTriggers, Ledger/{PayablesSubledgerChecks,
                     PayablesAccountUsage,PayablesCloseChecks,PayablesSourceReferences}, Documents/VoucherPdf,
                     Reports/*, Livewire/*, Routes/web.php, Database/{Migrations,Factories}
    Banking/         module.php, BankingServiceProvider, BankingPermission, enums, Models/*, Actions/*, Posting/*,
                     Calculation/{LineHash,StatementBalance,Matcher,ReconciliationFigures}, Parsers/{StatementParser,
                     MappedParser,ParsedStatement,ParsedLine}, Queries/*, Queries/Schema/MatchTriggers,
                     Ledger/{BankingAccountUsage,BankingCloseChecks,BankingSourceReferences}, Jobs/*, Reports/*,
                     Livewire/*, Routes/web.php, Database/{Migrations,Factories}
    Fees/            Support/FeesSourceLink, Ledger/FeesSourceReferences, Approvals/* (queues), Reports/OutstandingAsOf
  tests/
    Modules/Ledger/..., Modules/Payables/..., Modules/Banking/... (Calculation/ and Posting/ hold the pure tests)
    Support/Money/Operations.php (extended), Support/{Bills,BankStatements}.php
    Fixtures/statements/*.csv, *.xlsx
```

**Task order and rough size** (build days; one day is about one focused session):

| # | Task | Days |
|---|------|------|
| L1 | Chart of accounts and mappings screens | 1 |
| L2 | Journals, general ledger, trial balance, source links | 1.5 |
| L3 | Manual journals | 1.25 |
| L4 | Opening figures, the opening journal and the opening check | 1 |
| E1 | Payables module, suppliers, money settings | 1 |
| E2a | Bills: draft, lines, photo, submit, approve, reject; P11 | 1.5 |
| E2b | Bill void, opening bills (P12), the payables tie and close check | 1 |
| E3 | Bill payments, tax deducted, voucher, void; P13 | 1.5 |
| E4 | Petty cash vouchers, the cash count; P14 | 1.25 |
| E5 | Payables reports; the approvals inbox | 1.25 |
| F1 | Banking module, bank details, transfers, bank adjustments; P15 to P17 | 1.25 |
| F2 | Statement import | 1.5 |
| F3a | Money lines, references, the matcher, matches | 1.5 |
| F3b | The Reconcile screen | 1.25 |
| F4 | Reconciliation completion, statement and reports | 1 |
| G1 | Income and expenditure; balance sheet | 1.25 |
| G2 | Cash flow | 0.75 |
| G3 | Budgets with approval; budget against actual | 1.25 |
| G4 | Month close | 1.25 |
| G5 | Month-end pack, the full property generator, mutation scope | 1.5 |
| G6 | Demo books for two schools; the exit checklist; docs | 1.25 |
| | **Total** | **26** (21 tasks: the design's 19, with E2 and F3 split in two. About five weeks at five days a week. An estimate, not a measurement.) |

Build the tasks in this order. Each one's Interfaces block names what it consumes, and each is buildable on the code as the task before it leaves it. In every task, Step 1's test names are the minimum: add each refusal the Actions imply, and a screen test per screen (renders for the role, refused without the permission, a tampered locked id).

---

## Phase L: Ledger screens

### Task L1: chart of accounts and mappings screens

**Files:**
- Create in `app/Modules/Ledger/`: `Actions/{SaveAccount,SetMapping}.php`, `Livewire/Accounts/{Index,Form}.php`, `Livewire/Mappings.php` + views, `Queries/ChartReads.php`.
- Modify: `module.php` (nav: Chart of accounts), `Routes/web.php`, `Resources/lang`.
- Test: `tests/Modules/Ledger/{AccountsTest,AccountScreensTest}.php`.

**Interfaces:**
- Consumes: `LedgerAccount`, `AccountMapping`, `ArchiveAccount`, `RestoreAccount`, `NameMoneyAccount`, `AddBankAccount`, `AccountName::parse`, the triggers `ledger_accounts_posted` and `ledger_account_mappings_posted`.
- Produces:
  - `SaveAccount::handle(?LedgerAccount $account, string $code, string $name, AccountType $type, ?string $parentId, bool $isPostable, ?CashFlowActivity $activity): LedgerAccount` (`ledger.setup.manage`). A new account is never a control account, never has a `system_key`, `party_kind` or `money_kind` (banks come from `AddBankAccount`). The parent must be a group of the same type. On an account with lines only the name and the activity change (`type|ledger.account.in_use` otherwise, checked before the trigger). Code: 4 digits, unique (`code|ledger.account.code_taken`).
  - `SetMapping::handle(string $mappingKey, string $accountId): AccountMapping` (`ledger.setup.manage`): only a key the chart template declares; the account must be postable, live and of the template row's type and party kind; refused once the mapped account has lines (`account|ledger.mapping.in_use`).
  - Routes under `/books`, `can:ledger.setup.manage`, `module:ledger`: `/books/accounts` (`ledger.accounts`, a tree by code with type, postable, money kind, balance today, archived shown struck through; Archive and Restore as row actions with confirm), `/books/accounts/new`, `/books/accounts/{account}/edit`, `/books/mappings` (`ledger.mappings`: each key in words, its account, Change).
  - `ChartReads::tree(): list<array{account: LedgerAccount, depth: int, balance: Money}>` (balance by `NormalSide`).

**Tests:**
```php
it('adds, renames, archives and restores an account');
it('a group account cannot be posted to');                       // as sms_app, a line on it is refused
it('a new account cannot be made a control or money account');
it('an account with lines keeps its type and postability');
it('a mapping points only at an account of the right type, and not once it has lines');
it('only the accountant may change the chart');
```

- [ ] **Step 1: Write the failing tests** listed above.
- [ ] **Step 2: Run** `cd backend && composer test -- <this task's test paths>`. Expected: FAIL.
- [ ] **Step 3: Implement.** Run new migrations on the dev database with `php artisan migrate --database=pgsql_owner`.
- [ ] **Step 4: Run** the four gates: `cd backend && composer test && composer test -- --parallel && composer analyse && vendor/bin/pint --test`. Expected: PASS.
- [ ] **Step 5: Commit** `feat(ledger): chart of accounts and mappings screens`.

---

### Task L2: journals, general ledger, trial balance, source links

**Files:**
- Create in `app/Platform/Ui/`: `Contracts/SourceLink.php`, `SourceLinks.php`. Modify `Platform/Modules/ModuleManifest.php` (+ `sourceLinks`).
- Create in `app/Modules/Ledger/`: `Queries/{JournalReads,BalanceReads}.php`, `Calculation/RunningBalance.php`, `Reports/{TrialBalance,GeneralLedger,JournalRegister}.php` (+ abstract `LedgerReport`: permission `ledger.report.view`), `Livewire/Journals/{Index,Show}.php`, `Livewire/{GeneralLedger,TrialBalance}.php` + views, `Support/VerifyStatus.php`.
- Create: `app/Modules/Fees/Support/FeesSourceLink.php`; modify Fees `module.php` (+ `sourceLinks`), Ledger `module.php` (nav, `reports`).
- Test: `tests/Modules/Ledger/{TrialBalanceTest,GeneralLedgerTest,JournalScreensTest}.php`, `tests/Modules/Ledger/Calculation/RunningBalanceTest.php`, `tests/Platform/Ui/SourceLinksTest.php`.

**Interfaces:**
- Consumes: journals and lines, `NormalSide`, `Report`, `WithExport`, `VerifyLedgerJob::FAILED|PASSED`.
- Produces:
  - `interface SourceLink { public function url(string $sourceType, string $sourceId): ?string; public function label(string $sourceType): ?string; }` and `SourceLinks::for(string $sourceType, string $sourceId): ?array{url: string, label: string}` (first module that is on, whose answer is not null, and only where the viewer may open it). `FeesSourceLink`: `fees.payment` to the receipt page, `fees.charge`, `fees.adjustment`, `fees.allocation` and `fees.refund` to the student's fees page.
  - `BalanceReads::trialBalance(?CarbonImmutable $from, CarbonImmutable $to): list<array{account_id, code, name, type, debit: Money, credit: Money}>` (`$from` null: as of `$to`, every journal up to it; else the period's movement) and `::ledger(string $accountId, CarbonImmutable $from, CarbonImmutable $to, ?PartyRef $party = null): array{opening: Money, lines: iterable<array{journal_id, journal_no, entry_date, description, debit: Money, credit: Money, party_id}>}`; `::parties(string $accountId, CarbonImmutable $asOf): array<string, Money>` for a control account. One grouped query each.
  - `RunningBalance::over(AccountType $type, Money $opening, iterable $lines): iterable` adds a signed `balance` per line (a balance against the account's normal side is shown in brackets); `RunningBalance::closing()`.
  - Reports `ledger.trial_balance`, `ledger.general_ledger`, `ledger.journal_register` (every journal number in order, proving no gaps), each with Excel and PDF; the general ledger and register export as heavy (`exportIsHeavy(): true` over one month).
  - Routes, `module:ledger`: `/books/journals` (`ledger.journals`, `can:ledger.journal.view`: filters date range, kind, source type, account, number; the verify banner), `/books/journals/{journal}` (lines, source link, who and when, its reversal or what it reverses), `/books/ledger` (`ledger.general`, `can:ledger.report.view`: account, range, party for a control account; each line drills to its journal), `/books/trial-balance` (`ledger.trial`, as of a date or for a period; each row drills to the general ledger; totals row; "Balanced" or the difference).
  - `VerifyStatus::latest(): ?array{passed: bool, at: CarbonImmutable}` from the audit log; the banner shows a failure to holders of `ledger.journal.view`.

**Tests:**
```php
it('the trial balance balances');
it("the general ledger's closing balance equals the trial balance line");
it('a journal links to its source document');
it('a control account lists by party and the parties add up to the account');
it('a movement trial balance for a month leaves out earlier journals');
it('the journal register lists every number in order with no gap');
it('the banner shows when the nightly check failed');
it('exports the trial balance to Excel with numeric amounts');
// RunningBalanceTest
it('an expense of 500 then 300 then a credit of 200 reads 500, 800, 600');
it('a liability account runs on the credit side');
```

Mutation scope: `App\Modules\Ledger\Calculation` is already listed; the new class must reach 100%.

- [ ] **Step 1: Write the failing tests** listed above.
- [ ] **Step 2: Run** `cd backend && composer test -- <this task's test paths>`. Expected: FAIL.
- [ ] **Step 3: Implement.** Run new migrations on the dev database with `php artisan migrate --database=pgsql_owner`.
- [ ] **Step 4: Run** the four gates: `cd backend && composer test && composer test -- --parallel && composer analyse && vendor/bin/pint --test`. Expected: PASS.
- [ ] **Step 5: Commit** `feat(ledger): journals, general ledger and trial balance with links to source documents`.

---

### Task L3: manual journals

**Files:**
- Create in `app/Modules/Ledger/`: `Models/{JournalDraft,JournalDraftLine}.php` + factories, `JournalDraftStatus.php`, `Actions/{SaveJournalDraft,PostManualJournal,ReverseJournal,SubmitJournalDraft,ApproveJournalDraft,RejectJournalDraft}.php`, `Queries/Schema/DraftTriggers.php`, `Livewire/JournalDrafts/{Index,Form}.php`, `Livewire/Approvals/Journals.php` + views, migration.
- Modify: `Posting/LedgerPoster.php` (+ `postManual`), `module.php` (setting, nav), `Journals\Show` (Reverse), `tests/Support/Money/Operations.php`.
- Test: `tests/Modules/Ledger/{ManualJournalTest,ManualJournalScreensTest}.php`.

**Interfaces:**
- Consumes: L2; `ApprovalGuard`, `approvable()`; M8, M10.
- Produces:
  - `journal_drafts` (Master, Auditable, `Approvable`): `entry_date`, `description`, `total_amount` (money), `status` (`JournalDraftStatus`: draft|submitted|approved|rejected|posted), `override_reason null`, `posted_by_user_id null`, `posted_at null`, `$table->approvable(decides: ['entry_date', 'total_amount'])`, `freezeRows(when: "old.status in ('rejected','posted')")` (a rejected or posted draft is frozen whole; an approved draft still moves to posted). `journal_draft_lines` (Draft): `journal_draft_id`, `line_no`, `account_id` (tenantForeign), `debit_amount`, `credit_amount` (CHECK one side), `party_kind null`, `party_id null`, `memo null`; `DraftTriggers` refuses a line change unless the draft is `draft`. A rejected draft is final; `SaveJournalDraft` with `$copyOf` starts a new one from it.
  - Setting `ledger.manual_journal.needs_approval` (bool, default off, permission `settings.money.manage`) (D42).
  - `SaveJournalDraft::handle(?JournalDraft $draft, CarbonImmutable $entryDate, string $description, list<array{account_id, side: Side, amount: Money, party: ?PartyRef, memo: ?string}> $lines, ?string $overrideReason, ?JournalDraft $copyOf = null): JournalDraft` (`ledger.journal.post`): saves an unbalanced draft too (it is work in progress); at least one line.
  - `PostManualJournal::handle(JournalDraft $draft): JournalRef` (`ledger.journal.post`): locks the draft; refuses unless balanced with two lines or more (`form|ledger.manual.unbalanced`), unless every account is postable and live, and, when a line is on a control account (`is_control`), unless the user holds `ledger.control.override` and the draft has an override reason (`form|ledger.manual.control_account`); a control line needs its party. With the approval setting on, refuses a draft not approved. Posts `('ledger.manual', draft id, 'posted')` through `LedgerPoster::postManual` as `JournalKind::Manual`; audits `ledger.journal.posted`, and `ledger.control.overridden` with the reason when used. Money accounts are allowed (§3.11).
  - `ReverseJournal::handle(string $journalId, string $reason): JournalRef` (`ledger.journal.post`): only a `manual` journal here (L4 adds `opening`); another kind is refused in words (`journal|ledger.reverse.by_document`: "void the document it came from"). Dated the original's day while open, else today. Event `reversed`; audit `ledger.journal.reversed`. A reversal of a journal that overrode a control account needs `ledger.control.override` again.
  - `SubmitJournalDraft`, `ApproveJournalDraft`, `RejectJournalDraft` (rule: permission `ledger.control.override`, maker never), used only while the setting is on.
  - Routes `/books/manual-journals` (`ledger.manual`, list by status), `/books/manual-journals/new`, `/{draft}/edit` (`can:ledger.journal.post`): line grid with account picker, side, money field, memo; running debit and credit totals and the difference; Post disabled until they agree. `/books/approvals/journals` (`can:ledger.control.override`).
  - Harness operations: `post a manual journal` (between two non-control accounts, sometimes a money account), `reverse a manual journal`.

**Tests:**
```php
it('a draft that does not balance cannot be posted');
it('a manual journal on a control account needs the override and a reason');
it('reversing twice is refused');
it('posts as kind manual with the draft as its source');
it('a posted draft cannot be changed');                         // as sms_app
it('a journal that came from a document is not reversed here');
it('with approval switched on, the maker cannot approve and an unapproved draft does not post');
it('a manual journal dated in a closed month is refused');
```

Defaults built: D42.

- [ ] **Step 1: Write the failing tests** listed above.
- [ ] **Step 2: Run** `cd backend && composer test -- <this task's test paths>`. Expected: FAIL.
- [ ] **Step 3: Implement.** Run new migrations on the dev database with `php artisan migrate --database=pgsql_owner`.
- [ ] **Step 4: Run** the four gates: `cd backend && composer test && composer test -- --parallel && composer analyse && vendor/bin/pint --test`. Expected: PASS.
- [ ] **Step 5: Commit** `feat(ledger): manual journals with reversal, control override and optional approval`.

---

### Task L4: opening figures, the opening journal and the opening check

**Files:**
- Create in `app/Modules/Ledger/`: `Models/{OpeningFigure,OpeningEntry}.php` + factories, `Actions/{SaveOpeningFigures,PostOpeningJournal}.php`, `Calculation/OpeningCheck.php`, `Queries/OpeningReads.php`, `Livewire/OpeningBalances.php` + view, migration.
- Modify: `ReverseJournal` (opening journals), `module.php` (nav), `tests/Support/Money/Operations.php`.
- Test: `tests/Modules/Ledger/{OpeningJournalTest,OpeningScreenTest}.php`, `tests/Modules/Ledger/Calculation/OpeningCheckTest.php`.

**Interfaces:**
- Consumes: `BooksSetup::switchOverDate()`, `PostingKind::Opening`, mapping `ledger.opening_equity`, `BalanceReads`; M11. Fees plan C15 carry: 3900 is moved by Fees' P2 and P7 and by an opening charge's cancellation.
- Produces:
  - `ledger_opening_figures` (Config, Auditable): `account_id` (unique per school), `debit_amount`, `credit_amount` (one side, or both zero is not stored): the old books' closing trial balance, one row per account, control accounts included.
  - `ledger_opening_entries` (Fact, `insertOnly()`): `posted_by_user_id`, `posted_at`. Each posting of the opening journal makes one row, whose id is the journal's source id (`('ledger.opening', entry id, 'posted')`). The entry in force is the latest whose journal is not reversed.
  - `SaveOpeningFigures::handle(list<array{account_id, side: Side, amount: Money}> $figures): void` (`ledger.journal.post`): replaces the figures; any postable live account, control accounts too. Refused once the switch-over month is closed (`form|ledger.opening.month_closed`).
  - `PostOpeningJournal::handle(): JournalRef` (`ledger.journal.post`): refuses while an entry is in force (`form|ledger.opening.already_posted`: reverse it first), while the switch-over month is closed, and when no non-control figure exists. Posts, dated the switch-over date, `kind = opening`, one line per figure on an account that is **not** a control account (no party), and one balancing line on `ledger.opening_equity`. 3100 Accumulated surplus is allowed here and only here. Audits `ledger.journal.posted`.
  - `ReverseJournal` accepts the opening journal while the switch-over month is open (the correction path: reverse, fix the figures, post again).
  - `OpeningCheck::rows(array $typed, array $system): list<array{account_id, typed: Money, system: Money, difference: Money, is_control: bool}>` and `::left(Money $openingEquityBalance): Money`; `OpeningReads::system(): array<string, array{debit: Money, credit: Money}>` reads every `kind = opening` journal and the reversals of them, by account.
  - Route `/books/opening` (`ledger.opening`, `can:ledger.journal.post`, `module:ledger`): the figures grid (code, account, debit, credit, totals, "the old trial balance differs by Nu. X" when it does not balance); Post and Reverse; below it the check: typed against system per account, control accounts marked "from students' opening balances" or "from suppliers' opening bills" with a link, and "Left on Opening balance equity: Nu. X. It must be nothing before the first month is closed." Read-only once the switch-over month is closed.
  - Harness operations: `post the opening journal`, `reverse the opening journal`.

**Tests:**
```php
it('the opening journal excludes control accounts');
it('the opening journal balances to opening balance equity');
it('the check shows what is left on opening equity');
it('opening equity is nothing when the typed trial balance balances and the control accounts agree');
it('a second opening journal is refused until the first is reversed');
it('the opening surplus posts to accumulated surplus only in the opening journal');
it('the figures are locked once the switch-over month is closed');
// OpeningCheckTest
it('typed receivable 50,000 against students opening 42,000 shows 8,000 still to enter');
```

Defaults built: D46.

- [ ] **Step 1: Write the failing tests** listed above.
- [ ] **Step 2: Run** `cd backend && composer test -- <this task's test paths>`. Expected: FAIL.
- [ ] **Step 3: Implement.** Run new migrations on the dev database with `php artisan migrate --database=pgsql_owner`.
- [ ] **Step 4: Run** the four gates: `cd backend && composer test && composer test -- --parallel && composer analyse && vendor/bin/pint --test`. Expected: PASS.
- [ ] **Step 5: Commit** `feat(ledger): opening figures, the opening journal and the opening check`.

---

## Phase E: Payables

### Task E1: Payables module, suppliers, money settings

**Files:**
- Create `app/Modules/Payables/`: `module.php`, `PayablesServiceProvider.php`, `PayablesPermission.php`, `Models/Supplier.php` + factory, `Actions/{SaveSupplier,ArchiveSupplier,RestoreSupplier,SwitchPayablesOn}.php`, `Support/PayablesReady.php`, `Ledger/PayablesAccountUsage.php`, `Livewire/{Start,Suppliers/Index,Suppliers/Form}.php` + views, `Routes/web.php`, `Resources/lang`, migration `create_suppliers_table`.
- Create: `app/Platform/Settings/Livewire/MoneySettings.php` + view and route `/settings/money` (`can:settings.money.manage`).
- Modify: the module list (register `payables`), `tests/Pest.php` if module folders are listed, `ArchitectureRules` (Payables may use `Ledger\Contracts` only).
- Test: `tests/Modules/Payables/{SuppliersTest,PayablesSwitchTest}.php`, `tests/Platform/Settings/MoneySettingsTest.php`.

**Interfaces:**
- Consumes: `ModuleSwitch`, `SwitchModule::switchOnAtSetup`, `BooksSetup::isComplete()`, `ChartAccounts::idForMapping`, `SaveSetting`.
- Produces:
  - Manifest: key `payables`, tier feature, `dependsOn ['ledger']`. Permissions and grants (§6.1): `payables.supplier.manage`, `payables.bill.manage`, `payables.bill.pay`, `payables.pettycash.spend` (accountant); `payables.bill.approve` (principal); `payables.report.view` (accountant, principal, school admin, support). `PayablesPermission` holds the constants. Switch: `requires ['ledger']`, `setupPermission 'payables.supplier.manage'`, readiness `PayablesReady` (Books setup complete; mappings `payables.payable` and `payables.tax_withheld` resolve), `startRoute 'payables.start'`.
  - Settings, each `permission: settings.money.manage`: `payables.bill.approval_limit` (money, Nu. 10,000), `payables.bill.photo_required` (bool, on), `payables.petty_cash.float` (money, Nu. 10,000), `payables.petty_cash.voucher_limit` (money, Nu. 2,000); and `payables.voucher.format` (`PV-{FY}-{000000}`), `payables.petty_cash.format` (`PC-{FY}-{000000}`) with `NumberFormat::rule('FY')`.
  - `suppliers` (Master, Auditable): `name` (unique per school), `tax_no null`, `phone null`, `email null`, `bank_name null`, `bank_account_no text null` (cast `encrypted`), `default_expense_account_id null` (tenantForeign `ledger_accounts`), `payment_terms_days int default 0` (CHECK 0 to 365), `archived_at null`.
  - `SaveSupplier::handle(?Supplier $s, array $input): Supplier`, `ArchiveSupplier`, `RestoreSupplier` (`payables.supplier.manage`); the default expense account is checked with `ChartAccounts::isPostable($id, AccountType::Expense)`. `Supplier::scopeLive()`; `Payables\Queries\SupplierOptions::live(): array<string, string>`.
  - `PayablesAccountUsage implements AccountUsage`: an account is in use when a supplier's default, and (later tasks add) a bill line, a payment or a voucher names it.
  - Routes `/payables/start` (no `module:`; switches on, as Fees' start page), `/payables/suppliers`, `/payables/suppliers/new`, `/{supplier}/edit`. The list's "Owed" column arrives in E2a.
  - `MoneySettings`: every registered setting whose definition names `settings.money.manage`, grouped by module, saved through `SaveSetting::many`; only modules that are on.

**Tests:**
```php
it('supplier bank details are encrypted');                       // the stored column is not the typed text; the audit row redacts it
it('an archived supplier is not offered');
it('two suppliers cannot share a name');
it('payables cannot be switched on before books setup');
it('a route of payables is not found while it is off');
it('the accountant cannot change the approval limit; the principal can');
```

Defaults built: D40, D41 (as settings).

- [ ] **Step 1: Write the failing tests** listed above.
- [ ] **Step 2: Run** `cd backend && composer test -- <this task's test paths>`. Expected: FAIL.
- [ ] **Step 3: Implement.** Run new migrations on the dev database with `php artisan migrate --database=pgsql_owner`.
- [ ] **Step 4: Run** the four gates: `cd backend && composer test && composer test -- --parallel && composer analyse && vendor/bin/pint --test`. Expected: PASS.
- [ ] **Step 5: Commit** `feat(payables): the module, suppliers and the money settings page`.

---

### Task E2a: bills: draft, lines, photo, submit, approve, reject; P11

**Files:**
- Create in `app/Modules/Payables/`: `BillStatus.php`, `Models/{Bill,BillLine}.php` + factories, `Actions/{SaveBill,CopyBill,SubmitBill,ApproveBill,RejectBill}.php`, `Actions/Concerns/DecidesBills.php`, `Posting/BillApproved.php`, `Queries/Schema/BillTriggers.php`, `Queries/{BillReads,BillApprovals}.php`, `Calculation/BillOwed.php`, `Livewire/Bills/{Index,Form,Show}.php`, `Livewire/Approvals/Bills.php` + views, migrations.
- Modify: `PayablesAccountUsage`, `Suppliers\Index` (Owed), `tests/Support/Money/Operations.php`, `MutationScope` (+ `App\Modules\Payables\Posting`, `App\Modules\Payables\Calculation`).
- Create: `tests/Support/Bills.php` (helpers).
- Test: `tests/Modules/Payables/{BillsTest,BillInvariantsTest,BillScreensTest}.php`, `tests/Modules/Payables/Posting/BillApprovedTest.php`.

**Interfaces:**
- Consumes: E1; `FileStore::putUpload($file, 'payables')`, `x-ui::field.upload`; `approvable()`, `ApprovalGuard`, `ApprovalRule('payables.bill.approve', 'payables.bill.approval_limit')`; `linesSumTo`; M8, M9.
- Produces:
  - `bills` (Master, Auditable, `Approvable`): `supplier_id`, `supplier_bill_no null`, `bill_date`, `due_on`, `description`, `total_amount` (money, positive), `photo_file_id null` (tenantForeign `files`), `status` (`BillStatus`: draft|submitted|approved|rejected|void), `entry_date null`, `is_opening bool default false` (E2b), `$table->approvable(decides: ['supplier_id', 'total_amount'])`, the three void columns. `uniqueWhere('bills_supplier_bill_no_once', ['school_id', 'supplier_id', 'supplier_bill_no'], "status not in ('void','rejected') and supplier_bill_no is not null")`. CHECKs: `due_not_before_bill`, `entry_when_approved` (`entry_date` set exactly when approved or voided after approval), `void_complete`, `status_as_decided`. `freezeRows(settableOnce: [void columns], changeable: ['status'], when: "old.status in ('approved','rejected','void')", exitTo: ['status' => ['void']])`. Only an approved bill exits to void: `BillTriggers::rejectedFinal()` refuses any update of a bill whose old status is `rejected`, the void columns included.
  - `bill_lines`: `bill_id`, `line_no`, `expense_account_id` (tenantForeign `ledger_accounts`), `description`, `amount` (money, positive); `linesSumTo('bill_id', 'bills', 'total_amount', ['amount'])` deferred as `bill_lines_sum`; `BillTriggers::linesOfOpenBill()` refuses a line insert, update or delete unless the bill is `draft`.
  - `SaveBill::handle(?Bill $bill, string $supplierId, ?string $supplierBillNo, CarbonImmutable $billDate, ?CarbonImmutable $dueOn, string $description, list<array{expense_account_id, description, amount: Money}> $lines, ?UploadedFile $photo): Bill` (`payables.bill.manage`): a draft only; `CopyBill::handle(Bill $rejected): Bill` makes a new draft from a rejected one; `due_on` defaults to the bill date plus the supplier's terms; `total_amount` is the lines' sum; lines replaced; expense accounts checked `isPostable(…, Expense)` (an asset account is also allowed, for equipment: type asset, not money, not control); a duplicate supplier bill number answers `supplier_bill_no|payables.bill.duplicate_number` with the first bill.
  - `SubmitBill::handle(Bill $bill): Bill` (`payables.bill.manage`): takes the settings lock, the supplier, the bill; refuses without a photo while `payables.bill.photo_required` is on (`photo|payables.bill.photo_required`), an archived supplier, no lines, a bill date in the future. Then `needsApproval()` (and M9's second guard): above the limit, or the submitter last changed the limit, the bill becomes `submitted` (audit `payables.bill.submitted`); otherwise it is approved at once under the submitter's name, exactly as `ApproveBill` does.
  - `ApproveBill::handle(Bill $bill): Bill` and `RejectBill::handle(Bill $bill, string $reason): Bill` (`payables.bill.approve` through `ApprovalGuard`; maker never). Approval (shared `DecidesBills::approve`): `entry_date` = the bill date while its month is open, else today (a bill dated in a closed month posts today; the bill date is kept for ageing); `Periods::lockOpen`; `Poster::post(BillApproved::request(…))`; status `approved`; audit `payables.bill.approved`. A rejected bill is final (M8); the screen offers Copy to a new draft.
  - `Posting\BillApproved` (P11): `SOURCE_TYPE = 'payables.bill'`, `EVENT = 'approved'`, `PAYABLE = 'payables.payable'`. `request(string $billId, string $supplierId, list<array{account_id, amount: Money}> $lines, CarbonImmutable $entryDate, string $description): PostingRequest`: debit each line's account, credit `payables.payable` for the total with `PartyRef(PartyKind::Supplier, $supplierId)`. Lines on the same account are merged.
  - `BillOwed::of(Money $total, Money $allocated): Money`; `BillReads::owed(list<string> $billIds): array<string, Money>` (total less allocations of unvoided payments; nothing is allocated until E3), `::owedBySupplier(): array<string, Money>`.
  - Routes, `module:payables`: `/payables/bills` (`can:payables.bill.manage`: by status, supplier, due date; owed), `/payables/bills/new`, `/{bill}/edit`, `/{bill}` (the bill, its photo through a signed link, its journal link); `/payables/approvals` (`can:payables.bill.approve`: the bill with its photo, Approve, Reject with a reason).
  - `PayablesSourceLink` (manifest `sourceLinks`): `payables.bill` to the bill page.
  - Harness operations: `add a bill` (SaveBill then SubmitBill, at, below and above the limit), `approve a bill`, `reject a bill`.

**Tests:**
```php
it('a bill at the limit is approved on submit');
it('a bill above it waits for the principal');
it('an approved bill cannot be edited');                         // as sms_app: the row and its lines
it('a bill needs its photo to be submitted');
it('lines must add up to the total');                            // as sms_app, the deferred check
it('the maker cannot approve their own bill');
it('a submitter who changed the limit does not get an automatic approval');
it('the same supplier bill number twice is refused with the first bill');
it('a bill dated in a closed month posts on today and keeps its bill date');
it('a rejected bill cannot be changed, and copies to a new draft with its lines and photo');
it('a rejected bill cannot be voided or changed by the database');  // as sms_app
it('approving twice at once approves once');                     // two connections
// Posting/BillApprovedTest
it('P11: a bill of Nu. 12,500 for stationery 4,500 and repairs 8,000 debits both expenses and credits accounts payable for the supplier');
```

Defaults built: D37 (expense when the bill is approved), D38 (the full amount, no tax line), D40.

- [ ] **Step 1: Write the failing tests** listed above.
- [ ] **Step 2: Run** `cd backend && composer test -- <this task's test paths>`. Expected: FAIL.
- [ ] **Step 3: Implement.** Run new migrations on the dev database with `php artisan migrate --database=pgsql_owner`.
- [ ] **Step 4: Run** the four gates: `cd backend && composer test && composer test -- --parallel && composer analyse && vendor/bin/pint --test`. Expected: PASS.
- [ ] **Step 5: Commit** `feat(payables): supplier bills with photo, approval above the limit and posting on approval`.

---

### Task E2b: bill void, opening bills (P12), the payables tie and close check

**Files:**
- Create in `app/Modules/Payables/`: `Actions/{VoidBill,RecordOpeningBill}.php`, `Posting/OpeningBill.php`, `Ledger/{PayablesSubledgerChecks,PayablesCloseChecks}.php`, `Livewire/OpeningBills.php` + view.
- Modify: `PayablesServiceProvider` (tags), `Bills\Show` (Void), `Queries/Schema/BillTriggers.php` (the opening-equity line) with a migration that reinstalls the trigger, `tests/Support/Money/Operations.php`, `tests/Support/Money/LedgerChecker.php` (payables document checks).
- Test: `tests/Modules/Payables/{VoidBillTest,OpeningBillsTest,PayablesTieTest}.php`, `tests/Modules/Payables/Posting/OpeningBillTest.php`.

**Interfaces:**
- Consumes: E2a; `PartyBalances::balances('payables.payable', PartyKind::Supplier)`, `SubledgerChecks`, `CloseChecks`, `BooksSetup::switchOverDate()`, `SourceJournals::counts`.
- Produces:
  - `VoidBill::handle(Bill $bill, string $reason): Bill` (`payables.bill.approve` for an approved bill; `payables.bill.manage` withdraws its own `submitted` one, which posts nothing): reverses the `approved` journal under `voided`; audit `payables.bill.voided`. The refusal of a paid bill arrives with payments in E3.
  - `RecordOpeningBill::handle(string $supplierId, ?string $supplierBillNo, CarbonImmutable $billDate, CarbonImmutable $dueOn, Money $amount, string $description, ?string $id = null): Bill` (`payables.bill.manage`): a bill with `is_opening = true` and exactly one line, on the Opening balance equity account (`ChartAccounts::idForMapping('ledger.opening_equity')`), so `bill_lines_sum` holds unchanged; `BillTriggers` allows a line on that account only for an opening bill. No photo needed, approved at once, `entry_date` the switch-over date, bill date before it. Refused once the switch-over month is closed. Posts `Posting\OpeningBill` (P12): debit `ledger.opening_equity`, credit `payables.payable` (supplier), `PostingKind::Opening`, source `('payables.bill', id, 'approved')`.
  - `PayablesSubledgerChecks` (name `payables.owed_per_supplier`): for every supplier, the ledger balance on `payables.payable` equals the sum owed on its approved, unvoided bills; both directions. Skipped while Payables is off.
  - `PayablesCloseChecks` (name `payables.bills_waiting`, warning): no bill dated in the month is `draft` or `submitted`.
  - `LedgerChecker`: every approved bill has exactly one `approved` journal, a voided one its `voided` reversal, and every `payables.*` journal its document.
  - Route `/payables/opening-bills` (`payables.opening`, `can:payables.bill.manage`): the list and a form; linked from the Ledger's opening check; read-only once the switch-over month is closed.
  - Harness operations: `void a bill`, `add an opening bill`.

**Tests:**
```php
it('voiding a bill reverses its journal');
it('an opening bill posts to opening equity, not to an expense');
it('an opening bill is refused once the switch-over month is closed');
it('accounts payable per supplier equals what is owed on its bills');
it('verify reports a supplier whose ledger balance disagrees');
it('a bill still in draft warns at the month close');
// Posting/OpeningBillTest
it('P12: an unpaid bill of Nu. 30,000 at switch-over debits opening equity and credits accounts payable for the supplier');
```

Defaults built: D46 (supplier side).

- [ ] **Step 1: Write the failing tests** listed above.
- [ ] **Step 2: Run** `cd backend && composer test -- <this task's test paths>`. Expected: FAIL.
- [ ] **Step 3: Implement.** Run new migrations on the dev database with `php artisan migrate --database=pgsql_owner`.
- [ ] **Step 4: Run** the four gates: `cd backend && composer test && composer test -- --parallel && composer analyse && vendor/bin/pint --test`. Expected: PASS.
- [ ] **Step 5: Commit** `feat(payables): void a bill, opening bills, and accounts payable tied per supplier`.

---

### Task E3: bill payments, tax deducted, voucher, void; P13

**Files:**
- Create in `app/Modules/Payables/`: `PayMethod.php`, `Models/{BillPayment,BillPaymentAllocation}.php` + factories, `Actions/{PayBills,VoidBillPayment}.php`, `Posting/BillPaymentRecorded.php`, `Documents/VoucherPdf.php` + view, `Jobs/RenderVoucherJob.php`, `Livewire/Payments/{Pay,Index,Show}.php` + views, migrations; `BillTriggers::withinBill()`.
- Create: `app/Platform/Support/ReferenceKey.php`, `tests/Platform/Support/ReferenceKeyTest.php`.
- Modify: `BillReads` (allocations), `VoidBill` (a paid bill is refused), `PayablesSubledgerChecks`, `PayablesAccountUsage`, `PayablesSourceLink`, `tests/Support/Money/Operations.php`.
- Test: `tests/Modules/Payables/{PayBillsTest,PayBillsInvariantsTest,PayBillsRaceTest,PayScreensTest}.php`, `tests/Modules/Payables/Posting/BillPaymentRecordedTest.php`.

**Interfaces:**
- Consumes: E2; `FormId`, `Numbering::formatted('payables.voucher', 'payables.voucher.format', $fy)`, `MoneyAccounts`, `PdfRenderer`, `FileStore::putGenerated`; the lock order.
- Produces:
  - `Platform\Support\ReferenceKey::of(?string $text): ?string` (trim, upper-case, remove spaces and dashes; empty is null), the rule Fees' `BankRefKey::normalise` uses today. `bill_payments.reference_key` is `ReferenceKey::of($reference)`.
  - `VoidBill` refuses a bill while an unvoided payment is allocated to it (`bill|payables.bill.void.paid`).
  - `bill_payments` (Fact, voidable): id from the form, `supplier_id`, `voucher_no` (unique per school), `voucher_file_id null`, `paid_on`, `entry_date`, `method` (`PayMethod`: bank_transfer|cheque|cash; `accountKind()`: cash from Cash on hand, the others from a bank), `paid_from_account_id` (tenantForeign `ledger_accounts`), `reference null`, `reference_key null`, `amount` (money, positive), `withheld_amount` (money, default 0), `recorded_by_user_id`, `recorded_at`, `payload_hash`, void columns. CHECKs: `reference_by_method` (none for cash, one otherwise), `entry_not_before_paid`, `void_complete`. `freezeRows(settableOnce: [void columns, 'voucher_file_id'])`.
  - `bill_payment_allocations` (Fact, `insertOnly()`): `bill_payment_id`, `bill_id`, `amount` (money, positive), unique `(school_id, bill_payment_id, bill_id)`. Constraint trigger `bill_payment_allocations_within_bill` (`BillTriggers::withinBill`): locks the bill, refuses unless the bill is approved, of the payment's supplier, and allocations of unvoided payments are at most its total. Deferred `bill_payment_allocations_sum`: a payment's allocations add up to `amount + withheld_amount`.
  - `PayBills::handle(string $id, string $supplierId, array<string, Money> $billAmounts, PayMethod $method, string $paidFromAccountId, ?string $reference, CarbonImmutable $paidOn, Money $withheld, bool $postToday = false): BillPayment` (`payables.bill.pay`): FormId replay first; locks in order; each amount at most the bill's owed, re-read under the lock (`bills|payables.payment.over_owed`); the account by method; paid day not in the future, not before the latest approval entry date among the bills; closed month refused unless `$postToday`; voucher number, then `Poster::post`. `amount` = the amounts' sum less `$withheld`; `$withheld` below the sum. Audit `payables.bill_payment.recorded`. After commit renders the voucher (`VoucherPdf`: school, voucher number, supplier, bills paid, method and reference, tax deducted, amount in figures and words, who recorded) and stores it; on failure `RenderVoucherJob`.
  - `Posting\BillPaymentRecorded` (P13): `SOURCE_TYPE = 'payables.bill_payment'`, `EVENT = 'recorded'`, `TAX_WITHHELD = 'payables.tax_withheld'`. `request(string $paymentId, string $supplierId, Money $amount, Money $withheld, string $paidFromAccountId, CarbonImmutable $entryDate, string $description): PostingRequest`: debit `payables.payable` (supplier) for amount plus withheld; credit the money account for amount (one line, the line a statement matches); credit `payables.tax_withheld` for withheld when positive.
  - `VoidBillPayment::handle(BillPayment $p, string $reason): BillPayment` (`payables.bill.pay` on the school day it was recorded, `payables.bill.approve` after, as D20 rules for fee payments): reverses under `voided`; the allocations stop counting (their payment is voided), so the bills are owed again. Audit `payables.bill_payment.voided`.
  - Routes, `module:payables`, `can:payables.bill.pay`: `/payables/pay` (`payables.pay`: pick a supplier, its bills with owed and due dates and a tick and amount each, method, account, reference, tax deducted, date; Save and print), `/payables/payments`, `/payables/payments/{payment}` (the voucher; Void).
  - Harness operations: `pay bills` (one and several of a supplier, part payment, with tax deducted), `void a bill payment`, replay.

**Tests:**
```php
it('pays several bills of one supplier in one payment');
it('cannot pay more than is owed');
it('tax deducted goes to its payable account');
it('voiding a payment reopens the bills');
it('a bill with a payment cannot be voided until the payment is');
it('a double submit records one payment and one voucher');
it('two payments of the same bill at once never pay it twice');   // two connections
it('an allocation beyond the bill is refused by the database');   // as sms_app
it('voucher numbers are gapless per financial year');
it('a payment dated in a closed month is refused, then posts on today');
it('the accountant cannot void yesterday\'s payment');
it('a recorded payment cannot be changed');                       // as sms_app
// Posting/BillPaymentRecordedTest
it('P13: paying Nu. 12,500 with Nu. 250 deducted debits payable 12,500 and credits the bank 12,250 and tax payable 250');
it('P13: with nothing deducted there is no tax line');
// ReferenceKeyTest
it("reads 'fts-12 345' and 'FTS12345' as the same number");
```

Defaults built: D39 (an amount typed, no rate held), D28 (`PV-`).

- [ ] **Step 1: Write the failing tests** listed above.
- [ ] **Step 2: Run** `cd backend && composer test -- <this task's test paths>`. Expected: FAIL.
- [ ] **Step 3: Implement.** Run new migrations on the dev database with `php artisan migrate --database=pgsql_owner`.
- [ ] **Step 4: Run** the four gates: `cd backend && composer test && composer test -- --parallel && composer analyse && vendor/bin/pint --test`. Expected: PASS.
- [ ] **Step 5: Commit** `feat(payables): pay bills by transfer, cheque or cash, with tax deducted and a voucher`.

---

### Task E4: petty cash vouchers and the cash count; P14

**Files:**
- Create in `app/Modules/Payables/`: `Models/{PettyCashVoucher,CashCount}.php` + factories, `Actions/{RecordPettyCashVoucher,VoidPettyCashVoucher,RecordCashCount}.php`, `Posting/PettyCashSpent.php`, `Queries/{PayablesLocks,PettyCashReads}.php`, `Livewire/PettyCash/{Index,Voucher,Count}.php` + views, migrations.
- Modify: `Ledger/Contracts/AccountTotals.php` and `Support/LedgerAccountTotals.php` (+ `balance`), `PayablesCloseChecks`, `PayablesAccountUsage`, `PayablesSourceLink`, `tests/Support/Money/Operations.php`.
- Test: `tests/Modules/Payables/{PettyCashTest,PettyCashRaceTest,PettyCashScreensTest}.php`, `tests/Modules/Payables/Posting/PettyCashSpentTest.php`, `tests/Modules/Ledger/AccountTotalsTest.php`.

**Interfaces:**
- Consumes: E1; `MoneyAccounts::list(MoneyKind::PettyCash)`; M6, M7.
- Produces:
  - `AccountTotals::balance(string $accountId, ?CarbonImmutable $asOf = null): Money` (debits less credits for an asset; `NormalSide`), as of the end of that day, or everything posted.
  - `petty_cash_vouchers` (Fact, voidable): id from the form, `petty_cash_account_id`, `voucher_no` (unique), `spent_on`, `entry_date`, `payee`, `description`, `expense_account_id`, `amount` (money, positive), `receipt_file_id null`, `recorded_by_user_id`, `recorded_at`, `payload_hash`, void columns; `freezeRows(settableOnce: [void columns])`.
  - `cash_counts` (Fact, `insertOnly()`): `money_account_id` (a `petty_cash` or `cash` account), `counted_on`, `counted_amount`, `ledger_amount` (the balance as of that day, when entered), `note null`, `counted_by_user_id`; unique `(school_id, money_account_id, counted_on, created_at)`: a recount is a new row and the latest of the day stands.
  - `RecordPettyCashVoucher::handle(string $id, string $accountId, CarbonImmutable $spentOn, string $payee, string $description, string $expenseAccountId, Money $amount, ?UploadedFile $receipt, bool $postToday = false): PettyCashVoucher` (`payables.pettycash.spend`): above `payables.petty_cash.voucher_limit` refused (`amount|payables.petty_cash.over_limit`: "enter it as a bill"); takes `PayablesLocks::pettyCash($accountId)`, then refuses above the float's balance (`amount|payables.petty_cash.overdrawn`); number `PC-`; posts P14. Audit `payables.petty_cash.recorded`.
  - `Posting\PettyCashSpent` (P14): `SOURCE_TYPE = 'payables.petty_cash_voucher'`, `EVENT = 'recorded'`; debit the expense account, credit the petty cash account.
  - `VoidPettyCashVoucher::handle(PettyCashVoucher $v, string $reason)` (same day `payables.pettycash.spend`, later `payables.bill.approve`).
  - `RecordCashCount::handle(string $moneyAccountId, CarbonImmutable $countedOn, Money $counted, ?string $note): CashCount` (`payables.pettycash.spend`).
  - `PayablesCloseChecks` adds `payables.petty_cash_counted` (warning): each petty cash account has a count dated the month's last day whose `counted_amount` equals the float's ledger balance as of that day, worked out when the check runs (`ledger_amount` on the row is only what the screen showed at the count).
  - Routes, `module:payables`, `can:payables.pettycash.spend`: `/payables/petty-cash` (`payables.petty_cash`: the float's balance, the float level and what a top-up would be, the vouchers with a running balance, the last count; "Top up" link per M6), `/payables/petty-cash/voucher`, `/payables/petty-cash/count`.
  - Harness operations: `spend petty cash`, `void a petty cash voucher`.

**Tests:**
```php
it('a voucher over the limit is refused');
it('the running balance is the ledger balance');
it('a voucher cannot overdraw the float');
it('two vouchers at once cannot overdraw the float between them');   // two connections
it('a double submit records one voucher');
it('voiding a voucher puts the money back');
it('a count that differs from the ledger warns at the month close');
it('without banking the screen says a top-up needs banking and offers no link');
// Posting/PettyCashSpentTest
it('P14: Nu. 850 of stationery from petty cash debits stationery and credits petty cash');
```

Defaults built: D41, D28 (`PC-`).

- [ ] **Step 1: Write the failing tests** listed above.
- [ ] **Step 2: Run** `cd backend && composer test -- <this task's test paths>`. Expected: FAIL.
- [ ] **Step 3: Implement.** Run new migrations on the dev database with `php artisan migrate --database=pgsql_owner`.
- [ ] **Step 4: Run** the four gates: `cd backend && composer test && composer test -- --parallel && composer analyse && vendor/bin/pint --test`. Expected: PASS.
- [ ] **Step 5: Commit** `feat(payables): petty cash vouchers against the float, and the month-end cash count`.

---

### Task E5: payables reports; the approvals inbox

**Files:**
- Create in `app/Platform/Approvals/`: `Contracts/ApprovalQueue.php`, `ApprovalQueues.php`, `Livewire/Inbox.php` + view, `InboxHomeCard.php`; route `/approvals`. Modify `ModuleManifest` (+ `approvals`), the shell navigation (Approvals with a count).
- Create in `app/Modules/Payables/`: `Reports/{PayablesReport,OwedBySupplier,PayablesAgeing,DueThisWeek,ExpensesByAccount,ExpensesBySupplier,PettyCashBook}.php`, `Queries/PayablesReportReads.php`, `Calculation/Ageing.php`, `Approvals/BillsQueue.php`, `Livewire/Reports.php` + view.
- Create: `app/Modules/Fees/Approvals/{ConcessionsQueue,AdjustmentsQueue,RefundsQueue}.php`, `app/Modules/Ledger/Approvals/JournalsQueue.php`; modify the three manifests.
- Modify: the Platform permission registration and role grants for `approvals.view` (**check at build** how roles get permissions: `PermissionRegistry` and the role definitions).
- Test: `tests/Platform/Approvals/InboxTest.php`, `tests/Modules/Payables/{PayablesReportsTest,Calculation/AgeingTest}.php`, `tests/GuardRails/ApprovalQueuesTest.php`.

**Interfaces:**
- Consumes: `FeeApprovals`, `BillApprovals`, L3's approvals; `Report`, `WithExport`; M5.
- Produces:
  - `interface ApprovalQueue { key(): string; label(): string; permission(): string; count(): int; url(): string; }`. `count()` is what waits for the signed-in user: of a type they may approve, never their own. `ApprovalQueues::for(): list<ApprovalQueue>` (modules on, permission held), `::total(): int` (memoised per request).
  - Platform permission `approvals.view`, granted to every role that holds the permission of any registered queue.
  - `/approvals` (`approvals.inbox`, `can:approvals.view`; shows only the queues the user may decide, 404 when they have none): each queue with its count and a link to the module's own page. The shell shows "Approvals (n)" to a user with a queue. `InboxHomeCard` puts the same on the home.
  - Guard rail `ApprovalQueuesTest`: every `Approvable` model belongs to exactly one registered queue (a class constant `MODELS` on the queue), so a new approvable type cannot be left out of the inbox.
  - `Ageing::bucket(CarbonImmutable $dueOn, CarbonImmutable $asOf): string` (`not_due`, `1_30`, `31_60`, `61_90`, `over_90`; the bounds come from one list the Fees ageing report could share later, not copied literals in two places if a Platform helper already exists; **(check at build)** whether Fees' outstanding report has one to lift into `Platform\Support`).
  - Reports (`payables.report.view`): `payables.owed_by_supplier` (ends with "Accounts payable in the ledger" and "Difference (must be nothing)"), `payables.ageing`, `payables.due_this_week`, `payables.expenses_by_account`, `payables.expenses_by_supplier` (bills approved in the period, by entry date), `payables.petty_cash_book` (vouchers with running balance, voided struck through). Route `/payables/reports`.

**Tests:**
```php
it('owed by supplier equals accounts payable');
it('the inbox lists only what this user may approve');
it('the inbox never counts the user\'s own request');
it('a user with nothing to approve has no inbox');
it('approvals.view is held by every role that may decide a queue, and by no other');
it('a bill due 45 days ago falls in 31 to 60 days');
it('expenses by account equal the expense accounts\' debits from bills');
it('the petty cash book ends at the float\'s ledger balance');
it('every approvable model belongs to one inbox queue');
```

- [ ] **Step 1: Write the failing tests** listed above.
- [ ] **Step 2: Run** `cd backend && composer test -- <this task's test paths>`. Expected: FAIL.
- [ ] **Step 3: Implement.** Run new migrations on the dev database with `php artisan migrate --database=pgsql_owner`.
- [ ] **Step 4: Run** the four gates: `cd backend && composer test && composer test -- --parallel && composer analyse && vendor/bin/pint --test`. Expected: PASS.
- [ ] **Step 5: Commit** `feat(payables): payables reports, and one approvals inbox for every module`.

---

## Phase F: Banking

### Task F1: Banking module, bank details, transfers, bank adjustments; P15 to P17

**Files:**
- Create `app/Modules/Banking/`: `module.php`, `BankingServiceProvider.php`, `BankingPermission.php`, `AdjustmentDirection.php`, `Models/{BankAccount,MoneyTransfer,BankAdjustment}.php` + factories, `Actions/{SwitchBankingOn,EnsureBankAccounts,SaveBankAccount,RecordTransfer,VoidTransfer,RecordBankAdjustment,VoidBankAdjustment}.php`, `Posting/{TransferRecorded,BankAdjustmentRecorded}.php`, `Support/BankingReady.php`, `Ledger/{BankingAccountUsage,BankingSourceLink}.php`, `Livewire/{Start,Accounts/Index,Accounts/Form,Transfers/Index,Transfers/Form,Adjustments/Index,Adjustments/Form}.php` + views, `Routes/web.php`, migrations.
- Modify: module list, `ArchitectureRules`, `MutationScope` (+ `App\Modules\Banking\Posting`), `tests/Support/Money/Operations.php`.
- Test: `tests/Modules/Banking/{BankAccountsTest,TransfersTest,BankAdjustmentsTest,BankingScreensTest}.php`, `tests/Modules/Banking/Posting/{TransferRecordedTest,BankAdjustmentRecordedTest}.php`.

**Interfaces:**
- Consumes: `MoneyAccounts`, `ChartAccounts`, `AddBankAccount` (Ledger's; the Bank accounts screen links Books' "add a bank"), `FormId`, `ReferenceKey` (E3: `money_transfers.reference_key = ReferenceKey::of($reference)`); M12.
- Produces:
  - Manifest: key `banking`, `dependsOn ['ledger']`; permissions `banking.account.manage`, `banking.transfer.create`, `banking.statement.import`, `banking.reconcile` (accountant), `banking.report.view` (accountant, principal, school admin, support). Switch: `requires ['ledger']`, `setupPermission 'banking.account.manage'`, readiness `BankingReady` (Books setup complete; `banking.charges` and `banking.interest` resolve), `startRoute 'banking.start'`. Setting `banking.match.date_window_days` (int, 3, `settings.money.manage`).
  - `bank_accounts` (Master, Auditable): `ledger_account_id` (unique per school; tenantForeign), `bank_name`, `branch null`, `account_no text null` (cast `encrypted`), `account_no_last4 null`, `parser_key` (default `mapped`), `parser_options jsonb` (default `{}`), `archived_at null`. `EnsureBankAccounts::handle(): void` per M12. `SaveBankAccount::handle(BankAccount $a, array $input): BankAccount` (`banking.account.manage`).
  - `money_transfers` (Fact, voidable): id from the form, `from_account_id`, `to_account_id` (CHECK different), `transferred_on`, `entry_date`, `amount` (money, positive), `reference null`, `reference_key null`, `description`, `recorded_by_user_id`, `recorded_at`, `payload_hash`, void columns, `freezeRows`.
  - `bank_adjustments` (Fact, voidable): id from the form, `bank_ledger_account_id`, `entry_date`, `direction` (`AdjustmentDirection`: money_in|money_out), `counter_account_id`, `amount`, `description`, the same tail.
  - `RecordTransfer::handle(string $id, string $fromAccountId, string $toAccountId, CarbonImmutable $transferredOn, Money $amount, ?string $reference, string $description, bool $postToday = false): MoneyTransfer` (`banking.transfer.create`): both money accounts of any kind (bank to bank, cash banked, petty cash top-up), different (`to_account|banking.transfer.same_account`). `VoidTransfer::handle(MoneyTransfer $t, string $reason)`. Audits `banking.transfer.recorded|voided`.
  - `RecordBankAdjustment::handle(string $id, string $bankLedgerAccountId, CarbonImmutable $entryDate, AdjustmentDirection $direction, ?string $counterAccountId, Money $amount, string $description): BankAdjustment` (`banking.transfer.create`): the counter account defaults to `banking.charges` (money out) or `banking.interest` (money in); a chosen one must be postable, not money, not control. `VoidBankAdjustment`.
  - `Posting\TransferRecorded` (P15): `'banking.transfer'`, `'recorded'`; debit the receiving account, credit the paying account. `Posting\BankAdjustmentRecorded` (P16, P17): `'banking.adjustment'`, `'recorded'`; money out: debit the counter, credit the bank; money in: debit the bank, credit the counter.
  - Routes: `/banking/start` (`can:banking.account.manage`, no `module:`; switches on, as `/payables/start`). Under `module:banking`: `/banking/accounts`, `/{account}/edit` (`can:banking.account.manage`: details and, from F2, the statement format); `/banking/transfers`, `/banking/transfers/new` (`banking.transfers.create`; reads `from`, `to`, `amount`, `date`, `reference` query defaults), `/banking/adjustments` (the list, with Void) and `/banking/adjustments/new` (`can:banking.transfer.create`). `BankingSourceLink`: `banking.transfer` and `banking.adjustment` to their lists, filtered to the document.
  - Harness operations: `transfer money`, `void a transfer`, `record a bank adjustment` (both directions), `void a bank adjustment`.

**Tests:**
```php
it('a transfer moves money between two accounts');
it('a transfer to the same account is refused');
it('the account number is encrypted');
it('every bank made in books setup gets a details row once');
it('a bank charge defaults to the bank charges account and interest to bank interest');
it('a double submit records one transfer');
it('voiding a transfer reverses it');
it('a recorded transfer cannot be changed');                      // as sms_app
it('with banking on, petty cash offers Top up, which opens the transfer form with the float and the amount filled');
it('the start page opens while banking is off');
// Posting
it('P15: banking Nu. 40,000 of cash debits the bank and credits cash on hand');
it('P16: a bank charge of Nu. 150 debits bank charges and credits the bank');
it('P17: interest of Nu. 1,200 debits the bank and credits bank interest');
```

Defaults built: D44 (accounts).

- [ ] **Step 1: Write the failing tests** listed above.
- [ ] **Step 2: Run** `cd backend && composer test -- <this task's test paths>`. Expected: FAIL.
- [ ] **Step 3: Implement.** Run new migrations on the dev database with `php artisan migrate --database=pgsql_owner`.
- [ ] **Step 4: Run** the four gates: `cd backend && composer test && composer test -- --parallel && composer analyse && vendor/bin/pint --test`. Expected: PASS.
- [ ] **Step 5: Commit** `feat(banking): the module, bank details, transfers and bank adjustments`.

---

### Task F2: statement import

**Files:**
- Create in `app/Modules/Banking/`: `Parsers/{StatementParser,ParserRegistry,MappedParser,ParsedStatement,ParsedLine,StatementRefused}.php`, `Calculation/{LineHash,StatementBalance}.php`, `BalanceSign.php`, `Models/{BankStatement,BankStatementLine}.php` + factories, `Actions/{SaveStatementFormat,ImportStatement}.php`, `Jobs/ImportBankStatementJob.php`, `Livewire/Statements/{Index,Import,Show}.php`, `Livewire/Accounts/Format.php` + views, migrations.
- Create: `tests/Fixtures/statements/{plain.csv,plain.xlsx,overlap.csv,bad-balance.csv,wrong-columns.csv,formula.xlsx,empty.csv,same-day-twins.csv}`, `tests/Support/BankStatements.php`.
- Modify: `MutationScope` (+ `App\Modules\Banking\Calculation`), `app/Modules/Fees/Calculation/BankRefKey.php` (delegates to `ReferenceKey`).
- Test: `tests/Modules/Banking/{StatementImportTest,StatementScreensTest}.php`, `tests/Modules/Banking/Parsers/MappedParserTest.php`, `tests/Modules/Banking/Calculation/{LineHashTest,StatementBalanceTest}.php`.

**Interfaces:**
- Consumes: F1; `ReferenceKey` (E3); `FileStore::putUpload($file, 'banking')`, `FileStore::contents()`; the sheet reading of People's and Fees' imports (`XlsxCells`: a formula cell is read as its saved result, or refused with none).
- Produces:
  - Fees' own normaliser (`BankRefKey::normalise`) delegates to `ReferenceKey` (E3) and must give identical results on its existing tests. Each imported line stores `reference_key = ReferenceKey::of($reference)`.
  - `interface StatementParser { public function key(): string; public function parse(string $path, string $mime, array $options): ParsedStatement; }`; `ParsedStatement(CarbonImmutable $from, CarbonImmutable $to, Money $opening, BalanceSign $openingSign, Money $closing, BalanceSign $closingSign, list<ParsedLine> $lines)`; `ParsedLine(CarbonImmutable $date, string $description, ?string $reference, Money $in, Money $out, ?Money $balance)`. `ParserRegistry::get(string $key)`.
  - `MappedParser` (key `mapped`; CSV and xlsx): options `{header_row:int, date:col, date_format:string, description:col, reference:?col, money_in:?col, money_out:?col, amount:?col (signed, in place of the two), balance:?col, opening:?{row,col}, closing:?{row,col}}`. With no opening or closing cell the import form asks for the two balances. Refuses in words (`StatementRefused` with a row number): a missing column, a date it cannot read, text in an amount, both or neither amount on a row, an empty file, more than 5,000 lines.
  - `SaveStatementFormat::handle(BankAccount $a, string $parserKey, array $options): BankAccount` (`banking.account.manage`), with a "try it on a file" preview on `/banking/accounts/{account}/format`.
  - `StatementBalance::agrees(Money $opening, BalanceSign $os, list<ParsedLine> $lines, Money $closing, BalanceSign $cs): bool` (opening plus money in less money out equals closing, overdrawn as negative); `LineHash::of(ParsedLine $line, int $ordinal): string` (sha256 of date, amounts, reference key or reference, description, and the line's ordinal among identical lines that day).
  - `bank_statements` (Fact): `bank_account_id`, `period_from`, `period_to`, `opening_balance_amount`, `opening_sign`, `closing_balance_amount`, `closing_sign`, `file_id`, `file_sha256`, `imported_by_user_id`, `imported_at`, `line_count`, `new_line_count`; unique `(school_id, bank_account_id, file_sha256)`; frozen whole. `bank_statement_lines` (Fact, `insertOnly()`): `bank_statement_id`, `bank_account_id`, `line_no`, `txn_date`, `description`, `reference null`, `reference_key null`, `money_in_amount`, `money_out_amount`, `balance_amount null`, `line_hash`; CHECK exactly one amount positive; unique `(school_id, bank_account_id, line_hash)`.
  - `ImportStatement::preview(BankAccount $a, UploadedFile $file, ?array $balances): array{statement: ParsedStatement, agrees: bool, new: int, known: int}` (no write) and `::handle(BankAccount $a, UploadedFile $file, ?array $balances): BankStatement` (`banking.statement.import`): refuses the same file (`file|banking.statement.duplicate_file`), balances that do not add up (`file|banking.statement.balance_mismatch`), a period that leaves a gap after the account's last statement only as a warning on the preview; stores the file; inserts lines `ON CONFLICT DO NOTHING` on the hash, so an overlapping statement adds only the new ones; audit `banking.statement.imported` with the counts. A file over 500 lines is imported by `ImportBankStatementJob` on the `imports` queue; smaller ones in the request. The upload is stored first through `FileStore::putUpload`; the job receives the stored file's id (and the typed balances) and reads it back through `FileStore::contents`, never the `UploadedFile`. F3a hooks the matcher after the import.
  - Routes, `module:banking`, `can:banking.statement.import`: `/banking/statements`, `/banking/statements/import` (upload, preview of the parsed lines with the balance check and "n new, m already imported", Import), `/banking/statements/{statement}`.

**Tests:**
```php
it('imports a CSV and an Excel fixture');
it('the same file is refused');
it('an overlapping statement adds only new lines');
it('a statement whose balances do not add up is refused');
it('two identical genuine lines on one day both survive, and importing again adds neither');
it('a file with the wrong columns is refused with the row and the reason, and nothing is imported');
it('a formula cell is read as its saved result');
it('an empty file is refused');
it('a signed amount column is split into money in and money out');
it('an overdrawn opening balance is carried as overdrawn');
it('only the accountant may import');
it('a file over 500 lines is imported by the job from the stored file');
it("Fees' bank reference keys are unchanged now that they come from ReferenceKey");
```

Defaults built: D44 (the column map).

- [ ] **Step 1: Write the failing tests** listed above.
- [ ] **Step 2: Run** `cd backend && composer test -- <this task's test paths>`. Expected: FAIL.
- [ ] **Step 3: Implement.** Run new migrations on the dev database with `php artisan migrate --database=pgsql_owner`.
- [ ] **Step 4: Run** the four gates: `cd backend && composer test && composer test -- --parallel && composer analyse && vendor/bin/pint --test`. Expected: PASS.
- [ ] **Step 5: Commit** `feat(banking): bank statement import from CSV or Excel with a saved column map`.

---

### Task F3a: money lines, references, the matcher, matches

**Files:**
- Create in `app/Modules/Ledger/`: `Contracts/{MoneyLines,MoneyLine,SourceReferences,MoneyLineGuard}.php`, `Support/LedgerMoneyLines.php`, `Queries/MoneyLineReads.php`.
- Create in `app/Modules/Banking/`: `MatchMethod.php`, `MatchStatus.php`, `Models/BankMatch.php` + factory, `Calculation/Matcher.php` (+ `MatchProposal`, `Candidate`, `StatementLineView`), `Actions/{RunMatcher,ConfirmMatch,MatchByHand,VoidMatch}.php`, `Queries/{MatchReads,BankLocks}.php`, `Queries/Schema/MatchTriggers.php`, `Jobs/MatchBankLinesJob.php`, `Ledger/BankingSourceReferences.php`, migration.
- Create: `app/Modules/Fees/Ledger/FeesSourceReferences.php`; `app/Modules/Payables/Ledger/PayablesSourceReferences.php` (`payables.bill_payment` to its `reference_key`). Modify `FeesServiceProvider` and `PayablesServiceProvider` (tag `SourceReferences::TAG`), `ImportStatement` (the matcher hook), `routes/console.php` (nightly `MatchBankLinesJob` through `ForEachSchool`, `'banking'`).
- Test: `tests/Modules/Banking/Calculation/MatcherTest.php`, `tests/Modules/Banking/{MatchingTest,MatchInvariantsTest,MatchRaceTest}.php`, `tests/Modules/Ledger/MoneyLinesTest.php`.

**Interfaces:**
- Consumes: F2; M2, M3.
- Produces:
  - `MoneyLine(string $id, string $journalId, string $journalNo, CarbonImmutable $entryDate, string $sourceType, string $sourceId, string $sourceEvent, Side $side, Money $amount, string $description, bool $cancelled)` where `cancelled` is true for a line of a reversed journal and of its reversal. `MoneyLines::on(string $accountId, ?CarbonImmutable $from, CarbonImmutable $to): list<MoneyLine>`; `::byIds(list<string> $lineIds): array<string, MoneyLine>`.
  - `SourceReferences::TAG = 'ledger.source_references'`; `referenceKeys(string $sourceType, list<string> $sourceIds): array<string, string>`; implementations answer only their own source types and an empty array otherwise. Fees: `fees.payment` and `fees.refund`. Banking: `banking.transfer`.
  - `bank_matches` (Fact, voidable): `bank_statement_line_id`, `bank_account_id`, `ledger_account_id` (the bank account's ledger account), `side` (`Side`: debit for a money-in line, credit for a money-out line), `journal_line_id` (a plain uuid with no foreign key: the architecture rule lets only `Modules\Ledger` name `journal_lines`, in migrations too), `amount` (money, positive), `method` (`MatchMethod`: auto_reference|auto_amount|manual), `status` (`MatchStatus`: proposed|confirmed), `confirmed_by_user_id null`, `confirmed_at null`, void columns; `freezeRows(settableOnce: [void columns, 'confirmed_by_user_id', 'confirmed_at'], changeable: ['status'], when: 'true', exitTo: ['status' => ['confirmed']])` (frozen from insert; the status may only move from proposed to confirmed; **check at build** that the macro takes a constant `when`, else `"old.status in ('proposed','confirmed')"`). `uniqueWhere` one unvoided match per (statement line, journal line). Constraint trigger `bank_matches_within` (`MatchTriggers`, Banking's own tables only): unvoided matches of a statement line add up to at most its amount; money in or out as the line says. The journal side is the Ledger's: `Ledger\Contracts\MoneyLineGuard::install(string $table, string $lineColumn, string $accountColumn, string $sideColumn, string $amountColumn, string $voidedColumn)`, called from Banking's migration, installs a Ledger-owned constraint trigger on the table that refuses a row whose journal line does not exist on that account, is on the wrong side, or whose unvoided rows add up to more than the line's amount (this is why `bank_matches` carries `ledger_account_id` and `side`, copied from the bank account and the statement line). **(check at build)** that the boundary rule lets a migration call a static installer in `Ledger\Contracts`; if not, the installer moves to `Platform\Database` with the table names passed in by a Ledger-published constant.
  - `StatementLineView(string $id, CarbonImmutable $date, string $direction ('in'|'out'), Money $remaining, ?string $referenceKey)`: a statement line as the matcher sees it, `$remaining` its amount less its unvoided matches.
  - `Matcher::propose(list<StatementLineView> $lines, list<Candidate> $candidates, int $windowDays, list<array{string, string}> $declined = []): list<MatchProposal>` (pure; a `Candidate` is an uncleared, not cancelled `MoneyLine` with its remaining amount and reference key). Rules (D45), in order: (1) same reference key and same amount: `auto_reference`, confirmed; (2) same reference key, and several candidates share it and add up to the line (one deposit, several receipts): `auto_reference`, confirmed, one match each (today this can fire only for cheques, as `fee_payments_bank_ref_once` keeps other fee references unique per deposit account); (3) no reference match, same amount, entry date within the window, exactly one candidate for the line and the candidate fits exactly one line: `auto_amount`, proposed; (4) nothing else. A candidate is used once per run. A pair the accountant turned down (a voided proposal) is passed in as `$declined` and never proposed again; it can still be matched by hand.
  - `RunMatcher::handle(BankAccount $account): array{confirmed: int, proposed: int}` (system; `MatchBankLinesJob` and the screen's "Match now" under `banking.reconcile`): locks the bank account row (`BankLocks::account`), drops nothing, adds matches for lines still unmatched and skips a line with a stale match (M3); safe to run twice. `ConfirmMatch::handle(BankMatch $m)`, `MatchByHand::handle(BankStatementLine $line, array<string, Money> $journalLineAmounts): list<BankMatch>` (confirmed at once, method manual; totals within both sides; refused while the line has a stale match, `line|banking.match.stale_first`), `VoidMatch::handle(BankMatch $m, string $reason)` (`banking.reconcile`). Audits `banking.match.confirmed|voided` (automatic confirmations: one event per run with counts).
  - `MatchReads`: `matchedAmount(list<string> $statementLineIds)` (every unvoided match, stale ones included, as the trigger counts them), `clearedAmount(list<string> $journalLineIds)` (confirmed, unvoided, and not on a cancelled journal line: M3), `unmatchedLines(BankAccount)`, `unclearedLines(BankAccount, CarbonImmutable $asOf)`, `staleMatches(BankAccount)` (confirmed matches whose journal line is now cancelled).

**Tests:**
```php
// MatcherTest (pure)
it('a payment with the same bank reference and amount is matched and confirmed');
it('same amount within three days is proposed');
it('same amount within three days with two candidates is left for the accountant');
it('one deposit matches several receipts');
it('same number but a different amount is not matched');
it('a cancelled line is never a candidate');
// MatchingTest, MatchInvariantsTest, MatchRaceTest
it('a line cannot be over-matched');                              // as sms_app
it('a voided match frees both sides');
it('a match to a receipt that is later voided stops clearing it and is listed as stale');
it('a line matched to a voided entry is skipped by the matcher and refused by hand until that match is voided');
it('running the matcher twice adds nothing twice');
it('a proposal the accountant turned down is not proposed again');
it('two people matching the same line at once match it once');    // two connections
it('a fee payment and a bill payment are both found by their reference');
```

Defaults built: D45.

- [ ] **Step 1: Write the failing tests** listed above.
- [ ] **Step 2: Run** `cd backend && composer test -- <this task's test paths>`. Expected: FAIL.
- [ ] **Step 3: Implement.** Run new migrations on the dev database with `php artisan migrate --database=pgsql_owner`.
- [ ] **Step 4: Run** the four gates: `cd backend && composer test && composer test -- --parallel && composer analyse && vendor/bin/pint --test`. Expected: PASS.
- [ ] **Step 5: Commit** `feat(banking): match statement lines to the books by reference and amount`.

---

### Task F3b: the Reconcile screen

**Files:**
- Create in `app/Modules/Banking/`: `Livewire/Reconcile/{Index,Account}.php` + views, `Support/BankLineLinks.php`. Modify `ModuleManifest` (+ `bankLineLinks`), Fees `module.php` and `Payments\Record`, Payables `module.php` and `Payments\Pay` (each reads `amount`, `date`, `reference`, `account` query defaults; `account` is the bank's ledger account id), Banking `module.php`, `Livewire/Adjustments/Form.php` and `Livewire/Transfers/Form.php` (each reads `line` with the same defaults and, after its own Save, calls `MatchByHand` for that statement line).
- Test: `tests/Modules/Banking/ReconcileScreenTest.php`, `tests/Modules/Fees/RecordPaymentDefaultsTest.php`.

**Interfaces:**
- Consumes: F3a; `SourceLinks`; M4.
- Produces:
  - `/banking/reconcile` (`banking.reconcile.index`, `can:banking.report.view`, `module:banking`): each bank account with unmatched lines, proposals waiting, stale matches, and the last completed reconciliation.
  - `/banking/reconcile/{account}` (`banking.reconcile`, `can:banking.report.view`, `module:banking`; Match, Confirm, Not this, Void match, Match now and Create the missing entry are shown and allowed only with `banking.reconcile`, checked in the component and by each Action): two lists side by side for a date range. Left, statement lines: matched (collapsed, with what they match), proposed (Confirm, or Not this), unmatched. Right, uncleared ledger lines with their source link. Pick lines on both sides and Match (the picked totals and their difference shown; Match disabled unless they agree, or a part amount is typed). "Match now" runs the matcher. A stale match shows "matched to a voided entry" with Void match. Every void asks a reason.
  - On an unmatched statement line, "Create the missing entry": Bank charge or interest and Transfer open Banking's own forms filled from the line, which match the line after their Save; the other links come from `BankLineLinks::for(string $direction ('in'|'out'), array{amount, date, reference, account} $line): list<array{url, label}>` (`account` the bank's ledger account id) (modules on, permission held). Fees registers Record payment (money in), Payables Pay bills (money out).
  - `Payments\Record` and `Payments\Pay` take the query defaults only as starting values; nothing is saved without the clerk's own Save.

**Tests:**
```php
it('shows matched, proposed, unmatched and uncleared lines for the account');
it('confirms a proposal and rejects another');
it('matches one deposit to three receipts by hand');
it('match is refused when the picked totals differ');
it('a bank charge found on the statement is created and matched from the line');
it('offers record payment for money in and pay bills for money out, only to someone who may');
it('record payment opens with the amount, date and bank reference of the bank line');
it('support can see the screen but not match');
```

- [ ] **Step 1: Write the failing tests** listed above.
- [ ] **Step 2: Run** `cd backend && composer test -- <this task's test paths>`. Expected: FAIL.
- [ ] **Step 3: Implement.** Run new migrations on the dev database with `php artisan migrate --database=pgsql_owner`.
- [ ] **Step 4: Run** the four gates: `cd backend && composer test && composer test -- --parallel && composer analyse && vendor/bin/pint --test`. Expected: PASS.
- [ ] **Step 5: Commit** `feat(banking): the reconcile screen`.

---

### Task F4: reconciliation completion, statement and reports

**Files:**
- Create in `app/Modules/Banking/`: `Models/BankReconciliation.php` + factory, `Calculation/ReconciliationFigures.php`, `Actions/CompleteReconciliation.php`, `Ledger/BankingCloseChecks.php`, `Reports/{BankingReport,ReconciliationStatement,UnmatchedItems}.php`, `Support/BankingHomeCard.php`, `Livewire/Reports.php` + view, migration.
- Modify: `Reconcile\Account` (Complete), `Queries/MatchReads.php` (+ `inDoubt`), `BankingServiceProvider` (tag), `module.php` (`reports`, `homeCards`).
- Test: `tests/Modules/Banking/{ReconciliationTest,BankingReportsTest,BankingCloseCheckTest}.php`, `tests/Modules/Banking/Calculation/ReconciliationFiguresTest.php`.

**Interfaces:**
- Consumes: F3; `AccountTotals::balance` (E4); `CloseChecks`.
- Produces:
  - `ReconciliationFigures::of(Money $ledgerBalance, Money $unclearedIn, Money $unclearedOut, Money $statementBalance, BalanceSign $sign, Money $unmatchedStatementIn, Money $unmatchedStatementOut): array{adjusted_ledger: Money, adjusted_statement: Money, difference: Money, difference_sign}`: the ledger balance less receipts not yet on the statement plus payments not yet on it must equal the statement balance less statement lines not yet in the books.
  - `bank_reconciliations` (Fact, `insertOnly()`): `bank_account_id`, `as_of`, `statement_balance_amount`, `statement_sign`, `ledger_balance_amount`, `uncleared_in_amount`, `uncleared_out_amount`, `difference_amount` (CHECK = 0), `completed_by_user_id`, `completed_at`. No unique on the date: the latest row for an account and date stands.
  - `CompleteReconciliation::handle(BankAccount $a, CarbonImmutable $asOf): BankReconciliation` (`banking.reconcile`): locks the bank account row; needs a statement whose period ends on `$asOf` (the statement balance is its closing balance); refuses any unmatched statement line dated up to `$asOf` (`form|banking.reconcile.unmatched`), any proposal or stale match (`form|banking.reconcile.unsettled`), and a difference (`form|banking.reconcile.difference`). Audit `banking.reconciliation.completed`.
  - A completed reconciliation is "in doubt" when a match it counted is now stale or voided (`MatchReads::inDoubt(BankReconciliation)`), shown on the reconcile index and failing the close check. It clears when the accountant settles the lines and completes the same date again, which is allowed only while the standing one is in doubt (`form|banking.reconcile.already_completed` otherwise).
  - `BankingCloseChecks` (name `banking.reconciled`, warning, overridable with a reason in G4): every live bank account has a completed reconciliation as of the month's last day that is not in doubt.
  - Reports (`banking.report.view`): `banking.reconciliation_statement` (params: `account`, the bank's ledger account id, and `as_of`; ledger balance, add and less the uncleared items listed, statement balance, difference), `banking.unmatched_items`. `BankingHomeCard` (permission `banking.reconcile`): unmatched bank lines, proposals to confirm.

**Tests:**
```php
it('cannot complete with a difference');
it('ledger balance less uncleared items equals the statement balance');
it('cannot complete while a statement line is unmatched');
it('a date already reconciled is refused, unless the standing reconciliation is in doubt');
it('voiding a matched receipt puts a completed reconciliation in doubt');
it('an unreconciled bank account warns at the month close');
it('the reconciliation statement lists each uncleared item and ends at the statement balance');
// ReconciliationFiguresTest
it('ledger 250,000, a receipt of 14,000 not yet banked and a cheque of 6,000 not yet presented agree with a statement of 242,000');
```

Defaults built: D43 (the warning), D52 (the reconciliation in the pack).

- [ ] **Step 1: Write the failing tests** listed above.
- [ ] **Step 2: Run** `cd backend && composer test -- <this task's test paths>`. Expected: FAIL.
- [ ] **Step 3: Implement.** Run new migrations on the dev database with `php artisan migrate --database=pgsql_owner`.
- [ ] **Step 4: Run** the four gates: `cd backend && composer test && composer test -- --parallel && composer analyse && vendor/bin/pint --test`. Expected: PASS.
- [ ] **Step 5: Commit** `feat(banking): complete a reconciliation, with its statement and reports`.

---

## Phase G: Reports and close

### Task G1: income and expenditure; balance sheet

**Files:**
- Create in `app/Modules/Ledger/`: `Calculation/{StatementRows,AccumulatedSurplus}.php`, `Queries/StatementReads.php`, `Reports/{IncomeAndExpenditure,BalanceSheet}.php`, `Livewire/Reports.php` + view (the Ledger's Reports page, listing its reports with their parameters).
- Modify: `module.php` (`reports`, nav), the kit's table and the PDF report view (style `row_kind`).
- Test: `tests/Modules/Ledger/{IncomeAndExpenditureTest,BalanceSheetTest}.php`, `tests/Modules/Ledger/Calculation/{StatementRowsTest,AccumulatedSurplusTest}.php`.

**Interfaces:**
- Consumes: `BalanceReads` (L2), fiscal years, system key `ledger.accumulated_surplus`; M14; fees plan N11 (3100 is posted only by the opening journal).
- Produces:
  - `StatementReads::movement(CarbonImmutable $from, CarbonImmutable $to, list<AccountType> $types): array<string, Money>` (account id to net on its normal side) and `::balances(CarbonImmutable $asOf, list<AccountType> $types)`.
  - `StatementRows::grouped(list<LedgerAccount-like array{id, code, name, parent_id, type}> $accounts, array<string, Money> ...$columns): list<array{row_kind: 'heading'|'line'|'total', code: ?string, label: string, amounts: list<?Money>}>`: accounts under their groups, a total per group and per type; an account at nothing in every column is left out. A contra income account (4100 Fee concessions) reads as a deduction inside income.
  - `AccumulatedSurplus::asOf(Money $postedOn3100, Money $incomeBeforeYear, Money $expenseBeforeYear): Money` and `::forYear(Money $income, Money $expense): Money`. No closing entries exist (D47): the balance sheet computes "Accumulated surplus" = 3100's posted balance plus every earlier financial year's income less expenditure, and "Surplus for the year to date" = this year's.
  - `ledger.income_and_expenditure` (params: from, to, compare: none|previous_period|previous_year): columns this period, the comparison, and (from G3) the budget and variance; ends with "Surplus (deficit)". `ledger.balance_sheet` (param: as of): assets; liabilities; equity with the two computed lines; ends with "Assets less liabilities and equity (must be nothing)".
  - Route `/books/reports` (`ledger.reports`, `can:ledger.report.view`, `module:ledger`).

**Tests:**
```php
it('surplus equals income less expenditure');
it('the balance sheet balances with computed accumulated surplus');
it('prior-year surplus rolls into accumulated surplus');
it('the opening surplus on 3100 is part of accumulated surplus');
it('fee concessions reduce income and are not an expense');
it('the comparison column is the same months a year earlier');
it('income and expenditure for the year equals the income and expense lines of the trial balance');
// Calculation
it('groups 5110 and 5120 under teaching and learning with a subtotal');
it('income 900,000 and expenditure 650,000 before the year, with 100,000 posted on 3100, gives accumulated surplus 350,000');
```

Defaults built: D47, D37.

- [ ] **Step 1: Write the failing tests** listed above.
- [ ] **Step 2: Run** `cd backend && composer test -- <this task's test paths>`. Expected: FAIL.
- [ ] **Step 3: Implement.** Run new migrations on the dev database with `php artisan migrate --database=pgsql_owner`.
- [ ] **Step 4: Run** the four gates: `cd backend && composer test && composer test -- --parallel && composer analyse && vendor/bin/pint --test`. Expected: PASS.
- [ ] **Step 5: Commit** `feat(ledger): income and expenditure and the balance sheet`.

---

### Task G2: cash flow

**Files:**
- Create in `app/Modules/Ledger/`: `Calculation/CashFlow.php`, `Queries/CashFlowReads.php`, `Reports/CashFlowStatement.php`, `Resources/lang` (the label map).
- Modify: `module.php` (`reports`: `ledger.cash_flow`).
- Test: `tests/Modules/Ledger/CashFlowTest.php`, `tests/Modules/Ledger/Calculation/CashFlowTest.php`.

**Interfaces:**
- Consumes: G1's `StatementRows` style; `cash_flow_activity`, `money_kind`; §8.3 with the B1 amendment (opening journals left out).
- Produces:
  - `CashFlowReads::nonMoneyLines(CarbonImmutable $from, CarbonImmutable $to): list<array{account_id, mapping_keys: list<string>, name, activity: ?CashFlowActivity, debit: Money, credit: Money}>` (`mapping_keys`: the mapping keys that point at the account, from `ledger_account_mappings`): the lines not on a money account, of every journal in the range that has at least one line on a money account and is not `kind = opening` (nor the reversal of one). `::moneyChange($from, $to): Money` (the money accounts' net movement, the same journals).
  - `CashFlow::statement(list $lines): array{operating: list, investing: list, financing: list, net: Money}`: net per account as credits less debits, grouped by activity (null reads as operating), labelled from a map by mapping key (`fees.receivable` and `fees.advance`: "Fees received"; `payables.payable`: "Paid to suppliers"; `payables.tax_withheld`: "Tax deducted, held") falling back to the account name. Money in is positive.
  - `ledger.cash_flow` (params: from, to): the three sections, "Net change in cash and bank", "Cash and bank at the start", "at the end", and "Difference from the money accounts (must be nothing)". "At the start" is the money accounts' balance before `from` plus the money lines of any opening journal dated inside the range, so that start plus net change equals the end also in the switch-over month.

**Tests:**
```php
it('net cash flow equals the change in money accounts');
it('a transfer between money accounts does not appear');
it('an opening journal does not appear');
it('in the switch-over month the start plus the net change equals the end');
it('a fee receipt appears as fees received and a bill payment as paid to suppliers');
it('a voided payment and its reversal net to nothing in the period');
it('buying equipment from the bank is investing');
```

Defaults built: D50.

- [ ] **Step 1: Write the failing tests** listed above.
- [ ] **Step 2: Run** `cd backend && composer test -- <this task's test paths>`. Expected: FAIL.
- [ ] **Step 3: Implement.** Run new migrations on the dev database with `php artisan migrate --database=pgsql_owner`.
- [ ] **Step 4: Run** the four gates: `cd backend && composer test && composer test -- --parallel && composer analyse && vendor/bin/pint --test`. Expected: PASS.
- [ ] **Step 5: Commit** `feat(ledger): cash flow statement by the direct method`.

---

### Task G3: budgets with approval; budget against actual

**Files:**
- Create in `app/Modules/Ledger/`: `BudgetStatus.php`, `Models/{Budget,BudgetLine}.php` + factories, `Actions/{SaveBudget,SubmitBudget,ApproveBudget,RejectBudget}.php`, `Calculation/BudgetSpread.php`, `Queries/{BudgetReads,Schema/BudgetTriggers}.php`, `Reports/BudgetAgainstActual.php`, `Approvals/BudgetsQueue.php`, `Livewire/Budgets/{Index,Form}.php`, `Livewire/Approvals/Budgets.php` + views, migrations.
- Modify: `IncomeAndExpenditure` (budget and variance columns), `module.php`.
- Test: `tests/Modules/Ledger/{BudgetTest,BudgetScreensTest,BudgetAgainstActualTest}.php`, `tests/Modules/Ledger/Calculation/BudgetSpreadTest.php`.

**Interfaces:**
- Consumes: G1; `approvable()`, `ApprovalRule('ledger.budget.approve')`; E5's queues.
- Produces:
  - `budgets` (Master, Auditable, `Approvable`): `fiscal_year_id`, `name`, `status` (`BudgetStatus`: draft|submitted|approved|rejected), `total_amount` (money: the lines' sum, so the decision covers the money, as `ApprovalsTest` asks), `superseded_at null` (settable once, the only change an approved budget takes), `$table->approvable(decides: ['fiscal_year_id', 'total_amount'])`; `uniqueWhere('budgets_one_approved', ['school_id', 'fiscal_year_id'], "status = 'approved' and superseded_at is null")`; frozen once approved. `budget_lines`: `budget_id`, `account_id` (income or expense, postable), `fiscal_period_id null`, `amount`; unique `(school_id, budget_id, account_id, fiscal_period_id)` with a second partial unique for the null period; `BudgetTriggers` freezes the lines unless the budget is a draft; a rejected budget is final and copies to a new draft.
  - `SaveBudget::handle(?Budget $b, string $fiscalYearId, string $name, list<array{account_id, fiscal_period_id: ?string, amount: Money}> $lines): Budget` (`ledger.budget.manage`); an account takes either one yearly line or monthly lines, not both. `SubmitBudget`, `ApproveBudget` (`form|ledger.budget.already_approved` when the year has one and `$replace` is false; audit `ledger.budget.approved`), `RejectBudget` (reason). A change after approval is a new budget for the same year, which the principal approves in place of the old one: `ApproveBudget::handle(Budget $b, bool $replace = false)`. An approved budget is frozen, so with `$replace` the old one only gains `superseded_at`, which frees `budgets_one_approved` for the new one. Without `$replace` the approval is refused while the year has an approved budget.
  - `BudgetSpread::monthly(Money $yearly, int $months = 12): list<Money>` (even, the remainder in the last month, D49); `BudgetReads::byAccountAndMonth(FiscalYear $y): array<string, array<string, Money>>`.
  - `ledger.budget_against_actual` (params: financial year, month): per account, the month's budget, actual and variance, and the year to date the same; totals for income and expenditure. Actual is read from the ledger (`StatementReads::movement`).
  - Routes, `module:ledger`: `/books/budgets`, `/books/budgets/new`, `/{budget}/edit` (`can:ledger.budget.manage`: a grid of accounts by "year" or twelve months, row and column totals, Submit), `/books/approvals/budgets` (`can:ledger.budget.approve`).

**Tests:**
```php
it('one approved budget per year');
it('a yearly line spreads evenly with the remainder last');
it('actuals equal the ledger');
it('the maker cannot approve their own budget');
it('an approved budget cannot be changed');                       // as sms_app
it('a revised budget replaces the approved one only when the principal approves it');
it('an account cannot have a yearly line and monthly lines together');
// BudgetSpreadTest
it('Nu. 100,000 over twelve months is eleven of 8,333.33 and a last of 8,333.37');
```

Defaults built: D49.

- [ ] **Step 1: Write the failing tests** listed above.
- [ ] **Step 2: Run** `cd backend && composer test -- <this task's test paths>`. Expected: FAIL.
- [ ] **Step 3: Implement.** Run new migrations on the dev database with `php artisan migrate --database=pgsql_owner`.
- [ ] **Step 4: Run** the four gates: `cd backend && composer test && composer test -- --parallel && composer analyse && vendor/bin/pint --test`. Expected: PASS.
- [ ] **Step 5: Commit** `feat(ledger): budgets approved by the principal, and budget against actual`.

---

### Task G4: month close

**Files:**
- Create in `app/Modules/Ledger/`: `Support/{CloseChecklist,LedgerCloseChecks}.php`, `Livewire/Periods.php` + view, migration (`ledger_period_events` + `overrides jsonb null`).
- Create: `tests/Support/Periods.php`. Modify: `app/Modules/Fees/Ledger/FeesCloseChecks.php`, `Actions/{ClosePeriod,ReopenPeriod}.php`, `Support/PeriodTransition.php`, `Fees/Livewire/OpeningBalances` and the Ledger's and Payables' opening screens only if they do not already read "the switch-over month is closed" through `Periods::isOpen`, `tests/Support/Money/Operations.php` (close and reopen now go through the checklist).
- Test: `tests/Modules/Ledger/{MonthCloseTest,MonthCloseRaceTest,PeriodsScreenTest}.php`.

**Interfaces:**
- Consumes: `CloseChecks::TAG` (Fees, Payables, Banking), `LedgerVerifier::run($period)`, L3 (drafts), L4 (3900), `PeriodLock`; M13; fees plan C7b carry (months locked in date order).
- Produces:
  - `CloseChecklist::run(FiscalPeriod $period): list<CloseCheckResult>`: the Ledger's own (`LedgerCloseChecks`) then every tagged `CloseChecks::forMonth($period->starts_on)` of a module that is on. Ledger's own, all blocking: `ledger.verified` (`LedgerVerifier` passes for the period); `ledger.no_drafts` (no manual journal draft dated in the month whose status is `draft`, `submitted` or `approved`; a rejected draft is final and a posted one is done, so neither blocks); `ledger.earlier_closed` (every earlier month from the switch-over month on is closed; months before the switch-over month hold nothing and are not asked); `ledger.opening_settled` (for the switch-over month only: Opening balance equity is nothing, L4).
  - `ClosePeriod::handle(FiscalPeriod $period, array<string, string> $overrides = []): FiscalPeriod` (`ledger.period.close`): opens its transaction, locks the period `FOR UPDATE`, **then** runs the checklist. A failed blocking check refuses (`form|ledger.close.blocked` with the names). A failed warning needs an entry in `$overrides` (check name to a reason of at least ten characters), else refused (`form|ledger.close.needs_reason`). The overrides are stored on the period event and audited with `ledger.period.closed`. Closing a closed month is refused.
  - `ReopenPeriod::handle(FiscalPeriod $period, string $reason)` (`ledger.period.reopen`): only the latest closed month (`form|ledger.reopen.not_latest`), with a reason.
  - Route `/books/periods` (`ledger.periods`, `can:ledger.journal.view`, `module:ledger`; the buttons by permission): each financial year's twelve months with status and who closed them; the next month to close with its checklist, each line passed, blocking or a warning with a reason box; Close; Reopen on the latest closed month (principal, reason); the event log.
  - Harness: `close a month` and `reopen a month` call these Actions; a blocked close is a valid refusal.
  - **Tests that close a month only as setup** (about twenty files call `ClosePeriod` today: `tests/Modules/Fees/ClosedMonthPaymentTest.php`, `tests/Modules/Ledger/PosterTest.php` and the rest) move to a new helper `Tests\Support\Periods::close(FiscalPeriod $p)` and `::reopen()`, which call `PeriodTransition::apply` directly, so they keep testing what they test and do not meet the checklist. `PeriodCloseMinimalTest` is replaced by `MonthCloseTest`.
  - `FeesCloseChecks` gains the design's second Fees item (§3.15), `fees.approvals_waiting`, a warning: no concession, cancellation or write-off request, or refund, dated in the month is waiting for a decision.

**Tests:**
```php
it('cannot close with a failing check');
it('a rejected manual journal draft does not block the close');
it('cannot close out of order');
it('nothing posts into a closed month');
it('reopen needs the principal and a reason and is logged');
it('close racing a posting leaves no journal in a closed month');    // two connections: the posting commits before the close, or is refused after it
it('a warning is closed over only with a reason, which is kept');
it('the first month cannot be closed while opening balance equity is not nothing');
it('only the latest closed month can be reopened');
it('a check from a module that is switched off is not run');
it('a refund waiting for approval warns at the close');
it('months before the switch-over month do not block the first close');
it('the checklist runs after the lock, inside the close');           // a draft saved between an earlier look and the close blocks it
```

Defaults built: D43.

- [ ] **Step 1: Write the failing tests** listed above.
- [ ] **Step 2: Run** `cd backend && composer test -- <this task's test paths>`. Expected: FAIL.
- [ ] **Step 3: Implement.** Run new migrations on the dev database with `php artisan migrate --database=pgsql_owner`.
- [ ] **Step 4: Run** the four gates: `cd backend && composer test && composer test -- --parallel && composer analyse && vendor/bin/pint --test`. Expected: PASS.
- [ ] **Step 5: Commit** `feat(ledger): month close with the checklist, in order, and logged reopening`.

---

### Task G5: month-end pack, the full property generator, mutation scope

**Files:**
- Create in `app/Modules/Ledger/`: `Documents/MonthEndPack.php` + view, `Reports/MonthEndPackReport.php` (heavy; `RunReportJob`).
- Create: `app/Modules/Fees/Reports/OutstandingAsOf.php` + `Queries` read; `app/Modules/Payables/Console/PostingExamples.php`, `app/Modules/Banking/Console/PostingExamples.php` (P11 to P17 as PDFs for the accountant, as `fees:posting-examples`).
- Modify: `tests/Support/Money/{Operations,LedgerChecker,MoneyProperty}.php`, `tests/Modules/Ledger/MoneyPropertyTest.php`, `tests/Support/MutationScope.php`, `.github/workflows/ci.yml` only if a path list needs the new modules.
- Test: `tests/Modules/Ledger/MonthEndPackTest.php`, `tests/Modules/Fees/OutstandingAsOfTest.php`, the property and mutation runs.

**Interfaces:**
- Consumes: every report key above; `ReportRegistry`, `PdfRenderer`; M14; fees plan C14 carry (as-of outstanding).
- Produces:
  - `fees.outstanding_as_of` (param: as of): by class, what was owed on that day, read from the ledger's party balances as of the date (`PartyBalances::balances('fees.receivable', PartyKind::Student, $asOf)`) grouped by the student's class then; total equals Fees receivable as of the date.
  - `MonthEndPack::render(FiscalPeriod $month): string` (PDF): the list `[ledger.trial_balance, ledger.income_and_expenditure, ledger.balance_sheet, ledger.cash_flow, banking.reconciliation_statement (one per bank account, from `MoneyAccounts::list(MoneyKind::Bank)`, each with `account` and `as_of`), fees.outstanding_as_of]`, each through `ReportRegistry::get($key)` with the month's parameters, a contents page first; a report whose module is off, or whose permission the requester lacks, is left out and named on the contents page. Offered on `/books/periods` for a closed month and on `/books/reports`; runs as a `report_runs` job; audited `reports.exported`.
  - The property run now draws from every operation of design §10.2 and checks, after every step, the eight properties: adds accounts payable per supplier (through `PayablesSubledgerChecks`), every payables and banking document's journal both ways, voucher numbers without gaps, and no over-matched line. `MoneyPropertyTest`'s required counts gain: bills approved, bill payments voided, petty cash vouchers, transfers, bank adjustments, manual journals reversed, months closed through the checklist.
  - `MutationScope::NAMESPACES` holds `App\Modules\Payables\{Posting,Calculation}`, `App\Modules\Banking\{Posting,Calculation}` and the whole of `App\Modules\Ledger\Calculation`; `composer mutate` at 100% of covered mutants, an equivalent mutant marked with its reason.

**Tests:**
```php
it("the pack's figures equal the single reports");
it('the pack leaves out and names a report of a module that is off');
it('outstanding as of a closed month end equals fees receivable on that day');
it('property: all operations keep the books right');                 // fixed seeds; every operation done at least once
it('no mutant survives in the money namespaces');                    // composer mutate
```

Defaults built: D52.

- [ ] **Step 1: Write the failing tests** listed above.
- [ ] **Step 2: Run** `cd backend && composer test -- <this task's test paths>`. Expected: FAIL.
- [ ] **Step 3: Implement.** Run new migrations on the dev database with `php artisan migrate --database=pgsql_owner`.
- [ ] **Step 4: Run** the four gates: `cd backend && composer test && composer test -- --parallel && composer analyse && vendor/bin/pint --test`. Expected: PASS.
- [ ] **Step 5: Commit** `feat(ledger): the month-end pack; every money operation in the property run`.

---

### Task G6: demo books for two schools; the exit checklist; docs

**Files:**
- Modify: `database/seeders/DemoSeeder.php` (and helper classes under `database/seeders/Demo/` if it grows past one screen per concern), `docs/HANDOFF.md`, `docs/ROADMAP.md`, `docs/questions-for-accountant.md`, this plan (tick, "as built").
- Create: `docs/accounting-go-live-checklist.md`.
- Test: `tests/Feature/DemoBooksTest.php`.

**Interfaces:**
- Consumes: everything above; the committed demo seed (M15).
- Produces:
  - The seeder, through the real Actions only, gives each of the two demo schools: Payables and Banking switched on; suppliers; a year of monthly bills (some above the limit, approved by the principal user), payments with and without tax deducted, petty cash with top-ups and a month-end cash count that agrees for every closed month (through `RecordCashCount`), transfers, bank charges and interest; one imported statement per month built from the books (so most lines match by reference) with a few left unmatched in the latest month; reconciliations completed for the closed months; an approved budget; the opening figures and journal; every month closed except the latest two. Deterministic (fixed seed and dates relative to the seed day).
  - `docs/accounting-go-live-checklist.md`, plain words for the owner and the accountant: D35 to D52 confirmed or corrected; the chart of accounts checked; a sample statement from each bank and its column map saved; the opening trial balance entered and 3900 at nothing; the posting examples P11 to P17 signed off; the first month closed and the trial balance compared with the accountant's own figures (design §10.5, a Stage 1 exit criterion); the open accountant questions carried from the fees plan.

**Tests:**
```php
it('ledger:verify passes on the demo');
it('no report shows another school\'s figures');
it('the demo trial balance balances and the balance sheet balances');
it('the demo has a closed month with a completed reconciliation and a month-end pack that renders');
it('seeding twice gives the same books');
```

- [ ] **Step 1: Write the failing tests** listed above.
- [ ] **Step 2: Run** `cd backend && composer test -- <this task's test paths>`. Expected: FAIL.
- [ ] **Step 3: Implement.** Run new migrations on the dev database with `php artisan migrate --database=pgsql_owner`.
- [ ] **Step 4: Run** the four gates: `cd backend && composer test && composer test -- --parallel && composer analyse && vendor/bin/pint --test`. Expected: PASS.
- [ ] **Step 5: Commit** `feat(demo): a year of books for the two demo schools, and the accounting go-live checklist`.

---

## Defaults this plan builds, for the accountant to confirm

All are data and cheap to change unless noted. The plan builds each as written; none blocks the build.

| # | Default | Built in |
|---|---------|----------|
| D35 | Financial year January to December (chosen once in Books setup, already built) | fees plan B6 |
| D36 | The standard chart, which the school can then change | L1 |
| D37 | Income when charged, expense when the bill is approved | E2a |
| D38 | No tax line on fees; supplier bills at the full amount | E2a |
| D39 | Tax deducted at source typed by the accountant; no rate held | E3 |
| D40 | Bills above Nu. 10,000 need the principal; a bill needs its photo | E1, E2a |
| D41 | Petty cash float Nu. 10,000; a voucher at most Nu. 2,000 | E1, E4 |
| D42 | Manual journals without approval; never on receivable, advance or payable | L3 |
| D43 | The accountant closes; only the principal reopens; months in order; an unreconciled bank is a warning | G4, F4 |
| D44 | Statements from CSV or Excel with a saved column map | F2 |
| D45 | Same number and amount matched at once; same amount within three days proposed | F3a |
| D46 | Opening balances on the first day of a month | L4, E2b |
| D47 | No closing entries; accumulated surplus calculated | G1 |
| D48 | No asset register; depreciation by manual journal | L3 (nothing more) |
| D49 | One approved budget a year, spread evenly unless by month | G3 |
| D50 | Cash flow by the direct method | G2 |
| D52 | The month-end pack | G5 |

## Rulings made while writing this plan, for the owner

Each is in the Plan notes above; these are the ones that change what a person sees or may do.

1. **Months reopen in reverse order only** (M13). Cost if wrong: the principal must reopen later months first to reach an earlier one.
2. **The petty cash count belongs to the petty cash screen** and a top-up is a link to the transfer form (M6).
3. **The old books' trial balance is typed once**, and the system makes the opening journal from it (M11). Cost if wrong: the accountant wanted to type the journal directly; the figures grid is the same typing.
4. **Voiding a bill payment follows the fee payment rule**: the accountant on the day, the principal after (E3).
5. **A bill dated in a closed month posts on today's date** and keeps its bill date for ageing (E2a).
6. **A bill may be charged to an asset account** (equipment), not only an expense (E2a).
7. **An accountant who changed the approval limit gets no automatic approval** (M9). Today the accountant cannot change it at all; this guards a person holding two roles.
8. **A rejected bill, manual journal or budget is final.** It is corrected by "Copy to a new draft", which the principal then sees as a new request (M8). The database already freezes a decided document.
9. **Creating a missing fee receipt or bill payment from a bank line opens that module's own form, filled in** (M4), not a form inside the reconcile screen.

## Self-review notes

- Spec coverage: §3.9 (E1 to E4), §3.10 (F1 to F4), §3.11 screens (L1), §3.12 and §3.15 (G4), §3.13 (G3), §3.14 (each void Action), §3.16 (L4, E2b), §4.4 P11 to P19 (E2a, E2b, E3, E4, F1, L3, L4), §5.2 rows for payables and banking (E2a, E3, F2, F3a), §6.1 to §6.4 (manifests, E5, audits named per Action), §7.2 (every screen has a route above), §8.1 (L2, E5, F4, G1 to G5), §9.1 (`ImportBankStatementJob`, `MatchBankLinesJob`, voucher render), §10 (harness, mutation, guard rails per task), §12 L to G.
- Not built here, by design: a fixed asset register (D48); bank-specific statement readers (added when samples arrive, D44); the mobile API; payroll.
- Known soft spots for the reviewer: M9's "who last changed the limit" read; the `encrypted` cast with `Auditable`; G3's replacement of an approved budget (`superseded_at`); the size of F3a; F3a's `MoneyLineGuard` (the Ledger-owned check on Banking's match table).
