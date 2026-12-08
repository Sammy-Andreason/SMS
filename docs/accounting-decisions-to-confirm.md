# Accounting: decisions for you to confirm

The accounting plan is built: the ledger screens, payables, banking, reports, budgets and the month close. While building, Claude made the decisions below without stopping to ask, as you said to. Each one says what was decided, why, and what it would cost to change later if it is wrong.

Tick the ones you agree with. For any you do not agree with, say which and what you want instead, and it becomes a small follow-up change. Items marked **(accountant)** need the school's accountant to say how they work today.

The full working record is in `.superpowers/sdd/2026-12-04-accounting/progress.md`.

## Before go-live (not decisions, but owed)

- **You walk the new screens in a browser,** with a real bank statement sample. The building agents cannot sign in, so no one has clicked through the Payables, Banking, Budget, Reports and Month close screens yet. The tests cover the rules, not how the screens feel.
- **The technical checks** are listed in `docs/accounting-go-live-checklist.md` under "Technical checks before go-live". They include: give the live server its own keys (the development key is the same as one in an example file), a database tune-up after loading real data, hardening the bank statement upload with real files, and clearing 8 unsent notification jobs on the development computer.

## Journals and approvals

1. **Who counts as a "maker".** Anyone who wrote, edited or submitted a journal or a bill is a maker and may not approve it. One rule for every approval in the system. *If wrong:* a small rule change.
2. **Copying a journal.** A copy keeps the original's makers, unless the original was already approved or posted. This stops "reject, copy, resubmit" to dodge the second person, but still lets a one-principal school copy old posted journals. *If wrong:* someone could approve a copy of lines they once wrote that someone else approved.
3. **Journals touching a control account** (students owing, suppliers owed) always go for approval. The approver holds the override permission and is never the maker; the maker types the reason and the approver sees it. Only the principal can reverse such a journal. *If wrong:* the accountant cannot fix those without the principal.
4. **A control override that leaves a student or supplier account out of step** fails the nightly check until it is matched or reversed, and the screens warn. Books that do not agree should not close. *If wrong:* the override is of little practical use on those accounts.
5. **No journals dated in the future.** A manual journal dated after today is refused, to stop a mistyped year. *If wrong:* the accountant cannot post-date an entry.
6. **Discarding drafts.** Anyone who can post journals may discard another accountant's draft; the reason is shown. *If wrong:* tighten to the author only.

## Suppliers and bills (Payables)

7. **Suppliers may have a landline** phone number, not only a mobile. A mobile typed as 77 plus five digits without its leading 0 is refused.
8. **A supplier cannot be archived** while it has a draft or waiting bill, or is owed money. Voiding a payment to an archived supplier needs the supplier restored first. *If wrong:* one extra step.
9. **Voiding an approved bill** needs another approver, not its maker. A maker may withdraw their own submitted bill. *If wrong:* in a one-person office the principal must void.
10. **Opening bills** (owed at switch-over) above the approval limit must be confirmed by a second person before they can be paid. *If wrong:* one extra click for the principal at switch-over.
11. **An opening bill can still be voided after the first month is closed;** the reversal is dated today. Recording a new opening bill after that is refused.
12. **A school with an opening "accounts payable" figure** must switch Payables on.
13. **The bill page** can be seen by anyone with the payables report permission (no photos or bank details shown there).
14. **Payables reports:** "due this week" is today plus six days and includes overdue bills; ageing counts whole calendar days, the same as Fees.

## Cash and petty cash

15. **Petty cash can never go below nothing on any day.** A transfer out, or voiding a top-up, is refused if it would.
16. **Cash on hand is not guarded** that way in the books; the month-end cash count is the control.
17. **A petty cash account never used** does not need counting at month end (every school gets one from the chart of accounts).
18. **"Cash on hand counted"** passes at the close when a Payables count agrees; otherwise it is a warning that needs a reason, not a block.

## Banking

19. **Only the principal voids** transfers and bank charges after the day (permission name `banking.transfer.void`).
20. **Bank charges or interest found after a month is closed** can be posted on today's date, as transfers can.
21. **(accountant) Bounced cheques.** The accountant may match a statement line by hand to a cancelled receipt and its reversal. The automatic matcher never does this.
22. **(accountant) Old cheques.** A cheque with a reference is looked for up to 90 days back, since cheques clear late. A keyed pair more than 90 days apart must be matched by hand.
23. **Statement import:** the accountant confirms the statement's period; a new line inside a period already imported needs a tick; a statement line can be set aside with a reason; Excel cells with formulas but no saved value are refused everywhere; lines before the switch-over are outside the books.
24. **(accountant) The bank opening** takes the statement balance plus a list of outstanding items (cheques not yet cleared), each its own line, and the list must add up to the opening figure. Corrections are by void and re-record before the first month closes. Please ask how the old books list these.
25. **Reconciliation figures are "as of the day".** A statement stays "in doubt" if any line up to that day came in after the reconciliation was completed, until it is completed again.

## Reports and budgets

26. **(accountant) Mid-year switch-over.** The income and expenditure statement counts the opening figures in the switch-over month, so that month mixes old-book and new figures. Leaving them out would break the balance sheet. *If wrong:* a filter to add.
27. **Cash flow layout:** rows with the same label merge ("Fees received" includes advances), rows that come to nothing are left out, no account codes shown.
28. **Budgets** are frozen once submitted. The approved total is the lines added up; the principal sees income, expenditure and surplus. The budget list and form now use the same wording as the approvals page.

## Month close

29. **A month closes only after its last day has passed** in the school's time zone. Months before the switch-over cannot be closed. *If wrong:* closing on the 31st waits a day.
30. **The opening check must agree on every row,** not only the balancing account, because two errors can cancel.
31. **Fees blocks the close** for unsettled months away (second leaving of a student). The fuller fix, where re-issuing bills settles later gaps itself, is yours to ask for.
32. **A module switched off after it was used still has its close checks asked;** one never switched on adds nothing. This stops a school switching Fees off to get a month closed with dues still waiting. *Cost:* if a school switches Fees off for good while students are enrolled, no later month can close until Fees is switched back on. Rare, recoverable, and the safer mistake. A narrower rule (checks asked only up to the day it was switched off) is on the go-live checklist as a reviewed task.
33. **Bank close check** passes a bank never used, and all banks while Banking is off.

## How it was built

34. **The faster build loop** you approved on 2026-12-07 was used from then on, plus one addition: a task that decides what blocks the month close gets its own review even if it posts no money.
35. **Statement upload hardening** against crafted files waits for go-live, to be done with real bank samples (one known gap: a crafted Excel file can crash the import; only signed-in accounts staff can upload).
36. **The working folder** for this plan is kept, not deleted, so you can check these decisions against it.
