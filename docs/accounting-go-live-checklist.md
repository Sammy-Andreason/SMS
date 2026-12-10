# Accounting go-live checklist

**For:** the owner and the school's accountant.
**When:** before the school keeps its books in the new system, and again after the first month is closed.
**Written:** 8 December 2026, when the accounting part of the system was finished.

The system can now keep the whole set of books: the list of accounts, journals, supplier bills and payments, petty cash, bank statements and reconciliation, budgets, the month-end reports and the month close. Before the school relies on it, the items below must be checked and ticked. Most are a conversation with the accountant and a few minutes in the system.

## 1. The starting rules (D35 to D52)

The system was built with a sensible answer to each question below. Each is easy to change unless the note says otherwise. For each one, the accountant says "yes, keep it" or tells us what to change.

| | Rule as built | Keep or change? |
|---|---|---|
| D35 | The financial year runs January to December. It is chosen once when the books are set up and is hard to change after the first entry. | |
| D36 | The school starts from the standard list of school accounts and can then add, rename or archive accounts. | |
| D37 | Fees count as income when they are charged. A supplier bill counts as an expense when it is approved. | |
| D38 | No tax line on fees. Supplier bills are recorded at the full amount, with no separate tax account. | |
| D39 | When paying a supplier, the accountant types any tax deducted at source. The system holds no rate and works nothing out. The amount waits in "Tax deducted at source payable" until it is paid to the government. | |
| D40 | A bill above Nu. 10,000 needs the principal's approval. At or below it, the accountant's submit is the approval. Every bill needs its photo. | |
| D41 | Petty cash float of Nu. 10,000. One voucher is at most Nu. 2,000; anything larger is a bill. | |
| D42 | The accountant posts journals by hand without approval. A journal that touches fees owed, fees paid in advance or suppliers owed needs the principal. | |
| D43 | The accountant closes each month. Only the principal reopens one, with a reason, and it is logged. Months close in order. A bank not reconciled is a warning the accountant can close over with a reason. | |
| D44 | Bank statements come in as CSV or Excel files, read with a column map saved once for each bank. | |
| D45 | A bank line with the same number and amount as an entry in the books is matched at once. The same amount within three days, with only one candidate, is suggested for the accountant to confirm. Everything else is matched by hand. | |
| D46 | The switch-over is on the first day of a month. The accountant enters every account's balance, each student's arrears or credit, and each unpaid supplier bill as of that day. | |
| D47 | No year-end closing entries. The reports work out the accumulated surplus. | |
| D48 | No fixed asset register. Equipment and buildings are asset accounts; depreciation, if any, is a journal entered by hand. | |
| D49 | One approved budget a year, an amount per account, spread evenly over the months unless entered month by month. The principal approves it. | |
| D50 | The cash flow statement uses the direct method (money received and paid, by kind). | |
| D51 | A cheque from a parent is recorded as received into the bank on the day it is handed in. A bounced cheque is a cancelled payment. | |
| D52 | A month-end pack in one PDF: trial balance, income and expenditure, balance sheet, cash flow, each bank's reconciliation and the fees outstanding. | |

The fees rules (D1 to D34 and D53) are on the fees list and the letter in `docs/questions-for-accountant.md`.

## 2. Before the first entry

- [ ] **The list of accounts checked.** The accountant reads the standard list (Books, Chart of accounts) and says which accounts to add, rename or archive. Done before the opening figures are typed.
- [ ] **A sample statement from each bank.** The accountant exports one month's statement from each bank the school uses (CSV or Excel; private details may be removed). For each bank, the column map is saved once (which column holds the date, the description, the reference, money in and money out) and the sample is imported to prove it reads.
- [ ] **The opening figures entered.** On the switch-over day, the accountant types the old books' closing trial balance, every account, then each student's arrears or credit and each unpaid supplier bill.
- [ ] **Opening balance equity (account 3900) at nothing.** The opening check on the Opening balances screen shows every line agreeing and 3900 at nothing. If it is not at nothing, a figure is missing or wrong; the first month cannot be closed until it is.
- [ ] **The worked examples signed off.** Sam prints the examples of how each kind of entry is recorded: P11 to P14 (a bill approved, an opening bill, a bill paid with tax deducted, a petty cash voucher) and P15 to P17 (a transfer between accounts, a bank charge, bank interest). The accountant reads them, corrects anything, and signs. The fees examples (P1 to P10) are signed off with the fees list.

## 3. After the first month

- [ ] **The first month closed** by the accountant on the Months and close screen, with every item on the checklist passed or closed over with a reason.
- [ ] **The trial balance compared with the accountant's own figures** for that month. Any difference is found and explained before the second month is closed. This is how Stage 1 is judged finished (design section 10.5).
- [ ] **The month-end pack printed** and read by the principal.

## 4. Still to be checked by hand in a browser

The automatic tests cover every screen, but nobody has yet opened these screens in a browser and used them as the accountant would. This must be done, on the demo school, before go-live:

- [ ] Payables: suppliers, bills and their photos, approvals, paying bills and the payment voucher, petty cash and the cash count, the reports.
- [ ] Banking: bank accounts, transfers, bank charges and interest, importing a statement, the Reconcile screen, completing a reconciliation, the reports.
- [ ] Reports and close: income and expenditure, balance sheet, cash flow, budgets and their approval, budget against actual, Months and close, the month-end pack.

## 5. Open questions for the accountant, carried from the fees work

Each is built one way today and can be changed.

1. Cancelling a fee that was written off keeps the write-off and gives back what was paid. Is that right?
2. When a payment is cancelled, its parts can be reversed on different days, so a student's advance can read below nothing on a day in between, though the final figure is right. Is that acceptable?
3. A student with no enrolment in a year does not appear in that year's fee status, even if they hold money in advance. Is that acceptable?
4. Outstanding fees and the defaulters list are shown as of today only. (An "as of a day" outstanding figure is now in the month-end pack.)
5. The fee income report, checked account by account against the books, shows a difference when a fee head's account is changed part way. Is that acceptable?
6. The day sheet is by the day the books record, not the day the entry was typed. Is that right?
7. After the switch-over month is closed, cancelling an opening fee or an opening credit moves Opening balance equity (3900) again. Should such a correction go to accumulated surplus (3100) instead?
8. Is 300 rows in one import file enough for the school's opening balances, or should it be larger?
9. A payment dated back can settle a fee charged later, so a student's balance can read below nothing on a day in between (open months only). Is that acceptable?
10. An opening fee is never counted as income: cancelling it reduces Opening balance equity, writing it off is a bad debt, and it takes no concession. Please confirm.
11. The fee rules the accountant owns: D19, D28, D40 to D42 and D51, and the questions in `docs/questions-for-accountant.md` (the financial year and list of accounts, when income counts and GST, receipt numbering and the payment date, cheques, bank matching, tax deducted, budgets and the month close).

## 6. Choices made while building, for the owner to confirm

Each is cheap to change unless marked.

1. Months reopen in reverse order only: to reach an earlier month, the principal reopens the later ones first.
2. The petty cash count is on the petty cash screen, and a top-up is a link to the transfer form.
3. The old books' trial balance is typed once, and the system makes the opening journal from it.
4. Cancelling a bill payment follows the fee payment rule: the accountant on the same day, the principal after.
5. A bill dated in a closed month is recorded on today's date and keeps its own date for ageing.
6. A bill may be charged to an asset account (equipment), not only an expense.
7. An accountant who changed the approval limit gets no automatic approval of their own bills.
8. A rejected bill, journal or budget is final. It is corrected with "Copy to a new draft", which the principal then sees as a new request.
9. A missing fee receipt or bill payment found on the bank statement is entered on that module's own form, filled in from the bank line.
10. Cash on hand is a warning on the month close: the accountant closes over it with a reason saying what was counted and by whom, even when the count is recorded on the petty cash screen.

## 7. Technical checks before go-live

These are the technical jobs found while the accounting part was being built and set aside for go-live. Sam or whoever runs the server does them; the accountant is needed only where a line says so. Each line says what to do and why it matters.

**Must be done before the school starts:**

- [ ] **Walk through the new screens in a browser, with a real bank statement.** Sign in on the test copy, seed a demo school with its books, and use every screen in section 4 once, importing one real statement from the school's bank. *Why:* the automatic tests check what each screen does, but not that a person can see and press every button. No person has used the supplier, bank, budget or month close screens yet.
- [ ] **Make the bank statement import safe against damaged files, using the real bank files.** Finish the import hardening left over from the bank statement work (the brief is ready, `task-F2-fix4.md`): a spreadsheet that lies about its own size must be refused in words before the system tries to read it. *Why:* such a file can stop the background worker that reads imports. Nothing is lost when it happens, but the import fails without a clear message. It is best done with the school's real bank files in hand.
- [ ] **Show uploaded PDFs in a sealed box.** When the browser shows an uploaded PDF (a bill photo saved as a PDF) inside a tab, send it with a header that tells the browser to treat it as a sealed box (`Content-Security-Policy: sandbox`, in `DownloadFile.php`). *Why:* a PDF made on purpose to carry hidden code could otherwise run that code as if it were part of the school's site. The links are signed, limited to the school and to safe file types, so this is a second lock, not the only one. Test it with real bill PDFs, since some PDF viewers behave differently in a sealed box.
- [ ] **Clear bill photos that no bill points to.** When a new bill is submitted and refused, the bill is not saved, but its photo has already been stored. Add a cleaning job that removes stored photos no record points to, after a day or so. *Why:* nothing wrong shows on any screen, but each refused submit leaves a file behind, and over time they take up space and hold copies of suppliers' bills that no one can see or delete.
- [ ] **Run `ANALYZE` on the database after any restore, and again after the opening balances and first imports are loaded.** *Why:* the database plans its searches from statistics it gathers about the tables. Right after a restore or a large load it has none, and a cash flow statement or a month close that normally takes a moment was measured taking six minutes.
- [ ] **Check that the scheduler and a worker for each queue are running** (default, imports, reports and notifications). *Why:* the nightly check of the books, the monthly fee generation, the opening of the next financial year, bank statement matching and the emailed notices all run in the background. If nothing runs them, they quietly stop happening.
- [ ] **Clear the waiting jobs on the development copy.** Eight notice jobs from the blocked browser checks sit unsent in the development queue. Clear them, or let a worker send them on purpose. *Why:* otherwise they go out the next time a worker starts there.
- [ ] **Confirm the choices made during the build.** Read and confirm the rulings that change what the accountant sees every day: a month closes only after its last day; cash on hand passes the close on a matching count, otherwise it is a warning; an opening bill above the limit needs a second person; a transfer out of petty cash, or the cancelling of a top-up, is refused if the float would go below nothing; only the principal cancels a transfer or a bank charge after its day; how cheques and deposits still outstanding at switch-over are recorded and corrected; a bank line is matched by its reference only within 90 days; any accountant may discard another's draft journal; a manual journal dated after today is refused. *Why:* each was decided on the owner's behalf so the work could go on. The full list, about twenty, is in the build notes.
- [ ] **Answer the two open questions.** Should the principal get a weekly list of the bills approved under the limit without them? How should cheques still outstanding at switch-over be shown, and for how long may they be corrected? *Why:* both change how the accountant works in the first months.

**In the first three months:**

- [ ] **Time the slow screens on the school's real data.** Open the Reconcile screen, the Months and close screen and the cash flow statement once each after the first month, and again after three months, and note how long each takes. Re-check the search that finds the other side of a bank or cash entry. *Why:* these read the whole history of an account. They were fast on test data; real data is the only true test.
- [ ] **Make the Reconcile screen read less as the books grow.** Plan one task, with its own review, before the books are a year old: stop re-reading matches from cancelled lines, start from the last sound reconciliation, and read later entries by number only. *Why:* the screen is correct today, but each tick reads the bank's whole history, so it slows down a little more every month.
- [ ] **Small fixes and notes kept for the pilot's first weeks.** None gives a wrong figure:
  - The command that resets the books setup stops with a database error, instead of a plain message, when opening figures, a draft journal or a draft budget exist. Nothing is changed when it fails.
  - A cheque outstanding at switch-over that is never presented cannot be cleared once the switch-over month is closed. Ask the accountant how often old cheques go stale before choosing a fix.
  - A manual journal on the petty cash account is not stopped from taking the float below nothing. Either add the same check the vouchers have, or record that this is the accountant's own risk.
  - A set-up journal cancelled in a later month leaves no line on the cash flow statement saying why that month's start differs from the month before's end. The arithmetic is right.
  - A bank account archived later disappears from an earlier month's pack.
  - Income and expenditure, and budget against actual, over a range that touches a year with no approved budget show only part of a budget. A note on the statement is enough.
  - Income and expenditure, and budget against actual, need a note for the switch-over month, since the months before it were kept in the old books.
  - A refund paid out of the bank cannot yet be matched from the bank line itself; it is matched when the refund is recorded in Fees with its reference.
- [ ] **Database backstops.** Add database rules so that a journal draft that needs approval can only post once approved, and a supplier bill can only become approved through a decision. *Why:* today the system's own actions enforce both, and they are the only way in. The database rule would stop a mistake in a future change. Each needs its own review.
- [ ] **A module switched off for good.** Ask a module's month close checks only up to the day it was switched off, and say on the close screen when a check is about a module that is off. *Why:* today, if a school switches Fees off for good while students are still enrolled, every later month is held by "charges still to be generated" with no screen to clear it (switching Fees back on is the way out). Payables switched off after use adds warnings the same way. This changes what blocks the close, so it needs its own review.

**Done in the final fix wave (8 December 2026), listed so nothing is lost:** a module switched off still has its blocking month close checks asked; archiving and restoring a supplier checks the user's permission itself; the budget screens label the added-up figure as the approvals screen does; three small test gaps closed.
