# The accountant's answers, 15 December 2026

The school's accountant answered the questions in `docs/questions-for-accountant.md`. Sam passed the answers on 15 December 2026. This file keeps the accountant's words as given, sets each beside the question it answers and beside what the system does today, and lists what is still open.

No rule of the system has been changed from these answers yet. Only the test data has (see "What is in the test data" at the end).

## How the answers were matched to the questions

The answers came numbered 2 to 26. The letter in the repo has 17 questions, so the list the accountant saw was numbered differently. The count fits this order exactly:

- 1 to 3: chart of accounts, financial year, current books.
- 4 to 10: the seven fee questions, one number each.
- 11 to 14: banks, approvals, reports, fixed assets.
- 15 to 18: the four December questions (cash on hand, switch-over, deductions in reports, tax deducted).
- 19 to 21: **a guess.** Three banking questions that are not in the letter. They read like the three accountant items in `docs/accounting-decisions-to-confirm.md` (21 bounced cheques, 22 old cheques, 24 cheques outstanding at switch-over). Sam to confirm what was asked.
- 22 to 26: deductions, sample payroll month, pay rules, leave, filing.

Answer 1 (chart of accounts) came separately through Sam. No answer came for 23 (sample payroll month).

## The answers

"As built" means the system already works this way. "Differs" means a change is needed. "Unclear" means the answer can be read more than one way.

| No. | Question | The accountant's answer | Against the system today |
|---|---|---|---|
| 1 | Chart of accounts | Told to Sam separately, 15 December: income, expenses, liabilities, assets and equity. | As built for the five groups: the standard chart has exactly these (64 accounts). Later the same day she sent her expense headings and her capital items (see "Her expense headings" below). Her income, asset and liability lists have not come, so the standard list is still used for those until she sends her own from Tally. |
| 2 | Financial year | "1st Jan - December" | As built (D35). Settled. |
| 3 | Current books | "Tally and Execl" | Noted. The opening figures will come from Tally's closing trial balance. |
| 4 | Does each plan have its own price? | "Monthly" | Unclear. Probably means fees are paid monthly only. The system offers monthly, half-yearly and annual, with monthly as the default and no discount (D2, D5). |
| 5 | Fees only some students pay | "All the student paying School fee only" | As built: only Tuition has a price (D8). No hostel, mess or transport. Enrichment is separate (see 8). |
| 6 | Scholarships and discounts | "I will share to sir for the discount details" | Still owed. |
| 7 | Part payments, joiners, leavers, refunds | "For joining in the mid we calculate based on the number of months they joining and student which paid full leaving middle will not refund once paid no refund only security deposit." | Joiners by month: as built (D21). No refund on leaving: as built (D22). **Differs:** a refundable security deposit. The system has a liability account for deposits held (2400) but no way to take a deposit from a parent or pay it back. |
| 8 | Enrichment, part months | "For enrichment joining mid month are calculate based on remaining days and leave will not refund" | **Differs** from the recorded rule (D32: a joiner pays the full month). Enrichment is not built yet (Stage 5), so only the rule changes. Leaving: as recorded. |
| 9 | Receipt numbering or format | "Yes both number and format needed" | Unclear. The format itself was not given. Today: `RCT-2026-000001`, no gaps, restarting each year (D28). |
| 10 | Early enrolment, fee written off, student returns | "We only chagred the confirmation fee for advance and if students leave there is no refund because students occupied the for other students." | Does not answer the write-off case, but says it should not arise: the only fee charged ahead is a confirmation fee, paid up front and kept. **Differs:** the system has no confirmation fee. It could be a new fee head or the existing Admission head. |
| 11 | Banks and accounts | Two accounts, both with BNB: one for the school and one for the enrichment program. (Account numbers given; see the note below.) | Setup only: two bank accounts, and enrichment receipts go to the second. Sample statements still owed. Account numbers are kept out of this file. |
| 12 | Who approves, and above what amount | "Approved by Principal limit 50,000 and above this Finance Director, YDF and Executive director, YDF" | **Differs twice.** The limit today is Nu. 10,000 and is a setting, so 50,000 is a one-minute change. But today the principal is the top approver. Approvers above the principal, from YDF, do not exist in the system. |
| 13 | Reports for the board and auditor | "Profit and loss, traial Balance and balance sheet." | As built. The system calls profit and loss "income and expenditure". Last year's copies still owed. |
| 14 | Fixed assets and depreciation | "Yes we do Deprecation rate :15%" | **Differs** in part. The system has no asset register; depreciation is a journal typed by hand (D48). One journal a year at 15% works today. A register that works it out is on the later list. |
| 15 | Cash on hand counted at month end | "We generally not entertain cash only petty cash which generally online bases." | As built. The school holds no cash outside petty cash, so the cash on hand check will pass unused (decisions 16 to 18). |
| 16 | Switch-over: balance sheet only, or this year's income and expenses too | "This year income and expenses not the balance." | Unclear. Read as "bring this year's income and expenses", it matches what is built (decision 26). "Not the balance" cannot be meant literally: the books cannot start without the balances. If the switch-over is 1 January, the question falls away. |
| 17 | Negative amounts or "less" | "Negative not less" | As built. Settled. |
| 18 | Tax deducted at source paid monthly; report per supplier | "We do end of the year not monthly" | As built: the amount waits in its account until paid, whenever that is (D39). The report per supplier was not answered. |
| 19 | (guess) Bounced cheques | "We never encounter this case in the school bank so far" | If the guess is right, decision 21 can stay as it is. |
| 20 | (guess) How long payments take to clear | "For the other bank transfer eg: BNB to BOB it will take 2 day and same bank will credit on the same day" | If the guess is right: inside the three-day window the matcher already uses (D45). |
| 21 | (guess) Cheques outstanding at switch-over | "All cleared" | If the guess is right: the bank opening is just the statement balance, with no list of outstanding items (decision 24). |
| 22 | Salary deductions | "Provident fund 11% form employee and 11% form employer for the five core team and for the staff is 6% from employee and 6% from employer, health contribution 1% from each staff and TDS base on RRCO slab 2026" | For Stage 6 (payroll, not built). Note two provident fund rates, set per staff member. Not said: what the percentages are taken on, and whether there is group insurance. |
| 23 | A sample payroll month | (none) | Still owed. |
| 24 | Allowances, unpaid leave, part months in pay | "There is no unpaid leave in the school" | For Stage 6: no pay cut for leave. Allowances and staff joining or leaving mid-month were not answered. |
| 25 | Leave types and days | "10 days i will ahsre the leave from" | Unclear: 10 days of which leave? The leave form is still owed. Leave types are a setting the school edits, so this costs nothing in code. |
| 26 | Returns filed | "TDS in RRCO, PF in RICBL" | For Stage 6. The file formats were not answered. |

Note on 11: the accountant gave the two account numbers. Sam holds them. They are left out of this file because the docs folder is pushed to GitHub.

## What differs, and what each change costs

1. **Approvers above the principal (12).** A second approval level for bills above Nu. 50,000, held by the two YDF directors, who would need their own sign-in. This touches approvals in the money code, so it gets its own review. Medium. Raising the limit from 10,000 to 50,000 is a setting. Open: do the directors approve only bills, or also refunds, write-offs, budgets and journals?
2. **Security deposit (7).** Take a deposit from a parent, hold it as money owed back, and refund it when the student leaves. New money flow, own review. Medium. Open: the amount, when it is taken, and whether anything is deducted before it is returned.
3. **Confirmation fee (10).** A one-off fee paid ahead of the year and never refunded. Small if it is a fee head charged by hand; a little more if admissions should charge it automatically. Open: the amount, and whether it is the same as the admission fee or comes off the first month's fee.
4. **Enrichment by remaining days (8).** Change the recorded rule D32 now; built with Stage 5. No cost today. Open: days of the calendar month or school days, and how it is rounded.
5. **Depreciation at 15% (14).** Works today as a yearly journal by hand. A register that calculates it is a later module. Open: straight line or reducing balance, and one rate for all assets or not.
6. **Enrichment bank account (11).** Setup, no code.

## What the answers settle

- Checklist D35 (financial year), D8 (fee heads), D21 and D22 (joiners and leavers), D39 (tax deducted is held until paid), D52 in part (the three statements asked for are all in the month-end pack).
- Decisions to confirm, items 16 to 18 (cash on hand) and the "negative, not less" question.
- Decisions 21, 22 and 24 only once Sam confirms what questions 19 to 21 were.
- Decision 26 only once answer 16 is cleared up.

## Still to get from the accountant

**Not yet sent**

- The list of accounts inside each group, exported from Tally (1). Her expense headings and capital items have come; the income, asset and liability lists are still owed. The trial balance shows the whole list and is needed for the opening figures anyway.
- The discount and scholarship details (6).
- A sample receipt, to copy its numbering and layout (9).
- One month's statement exported from each of the two BNB accounts (11).
- Last year's profit and loss, trial balance and balance sheet (13).
- One real month of payroll (23).
- The leave form (25).

**To ask again**

1. Fees: is monthly the only way parents pay, or do some pay half-yearly or for the year? (4)
2. Security deposit: how much, when is it taken, and is anything taken off before it is returned? (7)
3. Confirmation fee: how much, and is it separate from the admission fee? (10)
4. Approvals: can the accountant pay small bills alone, or does the principal approve every one up to 50,000? Above 50,000, must both directors approve or is one enough? Is it the same for refunds and write-offs? (12)
5. Depreciation: 15% on the original cost each year, or on the reduced value? The same rate for every kind of asset? (14)
6. Switch-over: will the books start on 1 January 2027? If so only the closing balances from Tally are needed. (16)
7. Tax deducted from suppliers: do you need a list per supplier at year end? (18)
8. Provident fund and health contribution: a percentage of basic pay or of gross pay? Is there group insurance? (22)
9. Pay: which allowances are paid, and what does someone who joins or leaves mid-month get? (24)
10. Leave: 10 days of which leave? Which other kinds are there, and do unused days carry over? (25)
11. Co-curricular activities: should each of the 11 events have its own account, or is one account for all of them enough? (1)
12. What is "Contingent (S.D)" on the capital list? (1)
13. The loan being repaid: is it from a bank or from YDF, and does it carry interest? (1)
14. Does the school pay rent, internet or security? They are not on the sheet. Where do those costs go today? (1)

## What is in the test data

Sam asked on 15 December for the answers to go into the test data, with the standard chart of accounts for now. The demo's pilot school ("Demo Pilot School", `DemoSeeder`) now follows the school's rules where the system can already hold them. The second demo school keeps the system's defaults, so the two can be compared.

**In the pilot's test data**

- Two bank accounts with one bank: "BNB School Account" and "BNB Enrichment Program" (11). Names only, no real account number.
- The principal approves bills above Nu. 50,000 (12). Of the demo's bills, only the book order of Nu. 64,800 now goes to the principal; the repairs and audit bills are approved when the accountant submits them.
- No hostel and no mess (5, and Sam on 15 December): the Hostel and Mess fee heads are archived, and so are their expense accounts (5300, 5310, 5320). The two income accounts, Hostel fees (4040) and Mess fees (4050), are still there: the system refuses to archive an account that a fee head points at, even an archived head. They hold nothing and can be ignored. If the school wants them gone from the list, that is a small change to the rule.
- School fees go into the school's account. Only the enrichment fee goes into the enrichment account (11).
- One student joins the enrichment program on the day the data is made and is charged for the days left in the month (8). The monthly fee of Nu. 3,000 is invented.
- The accountant's own expense headings (1). Her sections A to D and F are expense accounts. Her section E, capital expenditure, is fixed asset accounts, because buying equipment is not an expense of the year. The full list is under "Her expense headings" below.
- Already there and matching: January to December year (2), tuition only (5), joiners charged by month (7), tax deducted held until paid (18). For income, assets other than her capital items, liabilities and equity, the standard chart of accounts is still used (1).

**Not in the test data, because the system cannot hold it yet**

- The two YDF directors approving above the principal (12).
- The security deposit (7) and the confirmation fee (10). Their amounts are also not known.
- Depreciation at 15% (14): the method is not known, and the year-end journal cannot be dated before the year ends.
- Provident fund, health contribution and salary tax (22, 26): payroll is Stage 6.
- Leave days (25): the leave screens are being built in another branch, and "10 days" is unclear.

**Left as it was, on purpose**

- Half-yearly and annual plans stay in the test data, although answer 4 says "Monthly". The answer is unclear, and these students are the only test of those plans.
- Cash on hand and one cash fee payment stay, although the school holds little cash (15), for the same reason.

## Her expense headings

On 15 December the accountant also sent the school's current expense headings, in six sections. This covers row 1 (chart of accounts) for expenses and capital items only. Her income, asset and liability lists are still missing.

The pilot's test data now carries them. The four-digit codes are ours, chosen from the free numbers in the standard list. They will be replaced when her Tally list arrives.

**Already in the standard list (nothing added)**

| Her heading | Account used |
|---|---|
| Salaries | 5010 Salaries |
| Allowance (Travel and DSA) | 5020, renamed "Allowances (travel and DSA)" |
| Text books | 5110, renamed "Text books" (was "Books and learning materials") |
| Software subscriptions | 5420 Software and subscriptions |
| Utilities | 5220, renamed "Utilities" (was "Electricity and water") |
| Repair and maintenance | 5230 Repairs and maintenance |
| Office stationery and learning resources | 5120 Stationery and printing |
| Furniture, equipment | 1510 Furniture and equipment |
| Loan repayment | 2500 Loans. Paying back a loan makes the loan smaller; it is not an expense. |

**Accounts added for the pilot (29: 27 accounts and 2 new groups)**

| Her section | Code | Account | Sits under |
|---|---|---|---|
| A. Personnel cost | 5050 | Retreat and planning | 5000 Staff costs |
| B. Academic expenses | 5150 | Subscription and professional fees | 5100 Teaching and learning |
| | 5160 | Visa fees and work permit renewal | 5100 Teaching and learning |
| | 5170 | Outdoor education including transport | 5100 Teaching and learning |
| | 5180 | Library collections | 5100 Teaching and learning |
| | 5190 | Trophies and prizes | 5100 Teaching and learning |
| C. Administrative expenses | 5435 | Transport fuel | 5400 Administration |
| | 5470 | Public relations and advertising | 5400 Administration |
| | 5480 | Tea and refreshment | 5400 Administration |
| D. Co-curricular activities | 5700 | Co-curricular activities (a new group) | |
| | 5701 | Annual concert (Ling Gesar) | 5700 Co-curricular activities |
| | 5702 | Music recital and extravaganza | 5700 Co-curricular activities |
| | 5703 | Facilitators' Day and Children's Day | 5700 Co-curricular activities |
| | 5704 | Sports day | 5700 Co-curricular activities |
| | 5705 | Sports tournament | 5700 Co-curricular activities |
| | 5706 | Science exhibitions and STEAM day | 5700 Co-curricular activities |
| | 5707 | Clubs and theme-based learning | 5700 Co-curricular activities |
| | 5708 | Scout | 5700 Co-curricular activities |
| | 5709 | Health and safety | 5700 Co-curricular activities |
| | 5710 | Dzongkha inter-school quiz competition | 5700 Co-curricular activities |
| | 5711 | Rimdro | 5700 Co-curricular activities |
| F. Other expenses | 5800 | Other expenses (a new group) | |
| | 5810 | Insurance | 5800 Other expenses |
| | 5820 | Strategy planning | 5800 Other expenses |
| E. Capital expenditure | 1550 | Sports equipment (the portable volleyball court goes here) | 1500 Fixed assets |
| | 1560 | Musical instruments | 1500 Fixed assets |
| | 1570 | Science lab equipment | 1500 Fixed assets |
| | 1580 | Safe drinking water station | 1500 Fixed assets |
| | 1585 | Disaster management equipment | 1500 Fixed assets |

**Notes**

- Account 5703: her sheet names this day with the older word for the school's teaching staff. This project always says "facilitator", so the account is "Facilitators' Day and Children's Day".
- "Contingent (S.D)" on her capital list was not added, because it is not clear what it is. It is on the list to ask again.
- The standard accounts she did not mention (for example rent, telephone and internet, cleaning and security, bank charges) are still in the pilot's list. Nothing was removed except hostel and mess.
- No amounts were put on the new accounts. The test data's bills, payments and budget are unchanged.
- The second demo school has none of these accounts and keeps the standard names.
