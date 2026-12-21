**Subject:** Questions for the new school system: accounts, fees, payroll and leave

Dear [Accountant's name],

Thank you for your time with the prototype. We are now building the real system, and it will keep the school's books: fees, expenses, bank reconciliation, payroll and staff leave. Before we build the money parts, we need to understand how you work today, so that the system matches your rules rather than the other way round.

Please answer what you can. Short answers, photos of registers or sample files are perfectly fine. Anything you're unsure about, we can go through together.

**Needed first (for fees and the books)**

1. **Chart of accounts.** Could you share the list of accounts you use today (income, expense, bank, cash and so on)? If you don't have a formal list, we can draft one for you to check.
2. **Financial year.** Does the school's year run January to December, July to June, or something else?
3. **Current books.** What do you keep the accounts in today (Tally, Excel, a register, something else)? We will need opening balances on the day we switch over.
4. **Fees:**
   - Does each plan (annual, half-yearly, monthly) have its own price, for example a discount for paying annually, or is the annual amount simply split?
   - Are there fees only some students pay (hostel, mess, transport, enrichment programs)?
   - Which scholarships, concessions or sibling discounts do you give, and how are they worked out?
   - How do you handle partial payments, students who join or leave mid-year, unpaid fees carried into the next year, and refunds?
   - For enrichment programs charged monthly: if a student joins or leaves mid-month, do they pay the full month, part of it, or nothing?
   - Do receipts need a particular numbering or format?
   - A student is enrolled for next year early, a fee is charged for next year, and then the student leaves. If they come back later, next year's enrolment has to be cancelled first, which means cancelling that fee. If the fee was written off, it cannot be cancelled, and today the student cannot be re-admitted from the screen at all. What should happen in that case? (For example: allow the write-off to stay and keep next year's enrolment, or reverse the write-off first.)

**Needed next (for expenses, bank and reports)**

5. **Banks.** Which banks and accounts does the school use? Please send a sample statement exported from each (CSV or Excel), with private details removed if you prefer.
6. **Approvals.** Who approves expenses and payments, and above what amount does the principal need to approve?
7. **Reports.** What do the board and the auditor ask for each month and at year-end? Copies of last year's reports would help a lot.
8. **Fixed assets.** Do you keep a fixed asset register and record depreciation, and does the auditor expect it in the balance sheet?

**Payroll and leave**

9. **Deductions.** Which deductions do you make from salaries (for example provident fund, group insurance, health contribution, income tax/TDS), and at what current rates, slabs and ceilings? How often do these change?
10. **A sample month.** Could you share one real month of payroll, with names removed if you prefer? We will use it to check that the system's calculations match yours to the ngultrum.
11. **Pay rules.** How are allowances, unpaid leave, and staff joining or leaving mid-month handled in pay?
12. **Leave.** Which leave types do staff get (casual, medical, maternity, paternity, earned, others), how many days a year each, and can unused days carry over?
13. **Filing.** Which returns do you file each month or year (tax, provident fund), and in what format?

**Added in December 2026, now that the accounts part is built**

The system now keeps the books, with a starting answer to each question above. The list of those answers, and the steps before the school uses it, are in the go-live checklist (`docs/accounting-go-live-checklist.md`). A few more questions came up while building:

14. **Cash on hand.** Do you count the cash on hand (not only petty cash) at each month end? The system asks for a short note saying who counted it before a month is closed.
15. **Switching over mid-year.** On the switch-over day, should the old books' figures be the balance sheet only, or also this year's income and expenses so far? If the second, the first month's income and expenditure report will include them.
16. **Deductions in reports.** Fee concessions and accumulated depreciation are shown as negative amounts inside their section. Is that how you want to read them, or should they be marked "less"?
17. **Tax deducted at source.** When you deduct tax from a supplier payment, do you pay it to the government monthly, and do you need a report of what was deducted per supplier?

**Answered on 21 December 2026**

The accountant answered a list of twenty questions on fees, deposits and approvals. Her answers, and what the system now does with each, are recorded in `docs/HANDOFF.md` under "The accountant's second answers (2026-12-21)". In short: no scholarships; 5% off the year's fee of Nu. 1,50,000 when it is paid in one sum by 31 March, and no discount later in the year; fees paid are not refunded, only the security deposit, against a no-due certificate; a student who leaves pays up to the month they leave in; discounts and scholarships under one heading; deposits listed apart from fees on the daily sheet; a bill above Nu. 50,000 needs the director and the principal; the principal approves small bills; four instalments (3 to 9 March, 1 to 7 April, 1 to 7 July, 1 to 7 October); a family on the yearly plan cannot change to instalments; nobody pays monthly; the fee is Nu. 12,500 a month; 216 students hold a deposit of Nu. 12,500 each.

**Also answered on 21 December 2026**

A leaving date can be recorded in advance: the student stays enrolled until that day and fees are charged up to that month. A family's plan and extra fees are chosen again each year. The security deposit covers damages and unpaid fees, and the balance goes back to the parents. The only discount for paying is the 5% for paying the whole year by 31 March, earned afresh each year. A bill dated in a month that is already closed is recorded in the current month, when the payment is made.

**Still to ask**

18. **Deposit used for fees.** If part of a deposit was used for unpaid fees and money is later owed back to the family, is it returned as a deposit refund or as a fee refund?
19. **A transfer on the last day.** A family transfers the fee on 31 March and the office sees it in the bank some days later. They still get the discount, by the bank's date. Is that right?
20. **Siblings.** Do the sibling discounts (5% for a second child, 10% for a third) still apply? If they do, does a sibling whose year is paid in full by 31 March get both the sibling discount and the 5%?
21. **A concession given late.** If a concession is approved after the fee was charged, does it also apply to months charged but not yet paid?
22. **Two signatures.** For a bill above Nu. 50,000, who signs first, the principal or the director, and may either reject it alone?
23. **Two weeks for the deposit.** Should the system hold a deposit refund for two weeks after the no-due check, or is that the office's own practice?
24. **The 216 deposits.** Could you send the list of the students who hold a deposit today, with each amount? We need it to load the deposits on the day we switch over.

Not asked, by the owner's decision of 21 December 2026: a fee corrected after it was paid; whether "up to that month" covers every fee (it does, the enrichment program's included); a returning student whose payment bounces (it does not matter).

Payroll will not replace your current method straight away. We plan to run both side by side for two to three months, and switch only once they agree every month.

Thank you very much. Please reply whenever convenient, or let us know a time to go through it together.

Kind regards,
Sam
