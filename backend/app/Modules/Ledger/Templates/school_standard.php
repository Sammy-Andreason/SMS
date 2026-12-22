<?php

declare(strict_types=1);

use App\Modules\Ledger\Contracts\AccountType;
use App\Modules\Ledger\Contracts\CashFlowActivity;
use App\Modules\Ledger\Contracts\MoneyKind;
use App\Modules\Ledger\Contracts\PartyKind;

/*
 * The standard school chart of accounts (design 3.11, D36): fixed reference data (ARCHITECTURE 3.7), copied into a
 * school's ledger_accounts and ledger_account_mappings once by ApplyChartTemplate; after that the school owns its
 * chart. Parents come before their children. Groups are not postable. Every income and expense account is operating
 * for cash flow unless noted; fixed assets are investing, loans and capital financing, and the other working-capital
 * accounts operating. Money accounts, and accounts no cash ever moves against, have no activity.
 *
 * Each account is [code, name, type, parent code, postable, party kind, system key, money kind, cash flow activity].
 * A party kind makes the account a control account. Plain rows, read by ApplyChartTemplate::template().
 */

return [
    'accounts' => [
        ['1000', 'Cash and bank', AccountType::Asset, null, false, null, 'ledger.bank_group', null, null],
        ['1010', 'Cash on hand', AccountType::Asset, '1000', true, null, null, MoneyKind::Cash, null],
        ['1020', 'Petty cash', AccountType::Asset, '1000', true, null, null, MoneyKind::PettyCash, null],
        // Renamed in Books setup; AddBankAccount adds more under the bank group (1000, ledger.bank_group) (D44).
        ['1100', 'Bank account 1', AccountType::Asset, '1000', true, null, null, MoneyKind::Bank, null],
        ['1200', 'Fees receivable', AccountType::Asset, null, true, PartyKind::Student, null, null, CashFlowActivity::Operating],
        ['1300', 'Advances and deposits paid', AccountType::Asset, null, true, null, null, null, CashFlowActivity::Operating],
        ['1400', 'Other receivables', AccountType::Asset, null, true, null, null, null, CashFlowActivity::Operating],
        ['1500', 'Fixed assets', AccountType::Asset, null, false, null, null, null, CashFlowActivity::Investing],
        ['1510', 'Furniture and equipment', AccountType::Asset, '1500', true, null, null, null, CashFlowActivity::Investing],
        ['1520', 'Computers', AccountType::Asset, '1500', true, null, null, null, CashFlowActivity::Investing],
        ['1530', 'Vehicles', AccountType::Asset, '1500', true, null, null, null, CashFlowActivity::Investing],
        ['1540', 'Buildings and improvements', AccountType::Asset, '1500', true, null, null, null, CashFlowActivity::Investing],
        // D48: no posting source, manual journals only.
        ['1590', 'Accumulated depreciation', AccountType::Asset, '1500', true, null, null, null, CashFlowActivity::Investing],

        ['2000', 'Accounts payable', AccountType::Liability, null, true, PartyKind::Supplier, null, null, CashFlowActivity::Operating],
        ['2100', 'Fees received in advance', AccountType::Liability, null, true, PartyKind::Student, null, null, CashFlowActivity::Operating],
        // D38, D39: no fee carries a tax line; held here until remitted.
        ['2200', 'Tax deducted at source payable', AccountType::Liability, null, true, null, null, null, CashFlowActivity::Operating],
        // Reserved for Stage 3 (payroll), as is 2310.
        ['2300', 'Salaries payable', AccountType::Liability, null, true, PartyKind::Staff, null, null, CashFlowActivity::Operating],
        ['2310', 'Statutory deductions payable', AccountType::Liability, null, false, null, null, null, CashFlowActivity::Operating],
        // The students' security deposits, held per student until refunded, kept for damages or used for fees (pilot
        // plan B2.1). Schools from before it are converted by the migration make_2400_the_students_security_deposits.
        ['2400', 'Security deposits held', AccountType::Liability, null, true, PartyKind::Student, null, null, CashFlowActivity::Operating],
        ['2500', 'Loans', AccountType::Liability, null, true, null, null, null, CashFlowActivity::Financing],

        ['3000', 'Owner\'s capital', AccountType::Equity, null, true, null, null, null, CashFlowActivity::Financing],
        // D47: no closing entries post here (the reports compute the year's surplus). Posted only by the opening
        // journal (kind opening), which carries the old books' surplus so 3900 can reach zero (design 3.11, 3.16).
        ['3100', 'Accumulated surplus', AccountType::Equity, null, true, null, 'ledger.accumulated_surplus', null, null],
        // Should be zero once opening balances are complete.
        ['3900', 'Opening balance equity', AccountType::Equity, null, true, null, null, null, null],

        ['4000', 'Fee income', AccountType::Income, null, false, null, null, null, CashFlowActivity::Operating],
        ['4010', 'Tuition fees', AccountType::Income, '4000', true, null, 'fees.income.tuition', null, CashFlowActivity::Operating],
        ['4020', 'Admission fees', AccountType::Income, '4000', true, null, 'fees.income.admission', null, CashFlowActivity::Operating],
        ['4030', 'Development fees', AccountType::Income, '4000', true, null, 'fees.income.development', null, CashFlowActivity::Operating],
        ['4040', 'Hostel fees', AccountType::Income, '4000', true, null, 'fees.income.hostel', null, CashFlowActivity::Operating],
        ['4050', 'Mess fees', AccountType::Income, '4000', true, null, 'fees.income.mess', null, CashFlowActivity::Operating],
        ['4060', 'Enrichment program fees', AccountType::Income, '4000', true, null, 'fees.income.enrichment', null, CashFlowActivity::Operating],
        ['4090', 'Miscellaneous fee income', AccountType::Income, '4000', true, null, 'fees.income.miscellaneous', null, CashFlowActivity::Operating],
        // A contra-income account: the concession account of every fee head by default.
        ['4100', 'Fee concessions and scholarships', AccountType::Income, null, true, null, 'fees.concessions', null, CashFlowActivity::Operating],
        ['4200', 'Other income', AccountType::Income, null, false, null, null, null, CashFlowActivity::Operating],
        ['4210', 'Bank interest', AccountType::Income, '4200', true, null, null, null, CashFlowActivity::Operating],
        ['4220', 'Donations and grants', AccountType::Income, '4200', true, null, null, null, CashFlowActivity::Operating],
        ['4290', 'Sundry income', AccountType::Income, '4200', true, null, null, null, CashFlowActivity::Operating],
        // The part of a security deposit kept for damages (fees.deposit_kept): an account of its own, so its mapping
        // can still move before the first release (pilot plan N6, R46).
        ['4295', 'Deposits kept for damages', AccountType::Income, '4200', true, null, null, null, CashFlowActivity::Operating],

        ['5000', 'Staff costs', AccountType::Expense, null, false, null, null, null, CashFlowActivity::Operating],
        ['5010', 'Salaries', AccountType::Expense, '5000', true, null, null, null, CashFlowActivity::Operating],
        ['5020', 'Allowances', AccountType::Expense, '5000', true, null, null, null, CashFlowActivity::Operating],
        ['5030', 'Employer contributions', AccountType::Expense, '5000', true, null, null, null, CashFlowActivity::Operating],
        ['5040', 'Staff training and welfare', AccountType::Expense, '5000', true, null, null, null, CashFlowActivity::Operating],
        ['5100', 'Teaching and learning', AccountType::Expense, null, false, null, null, null, CashFlowActivity::Operating],
        ['5110', 'Books and learning materials', AccountType::Expense, '5100', true, null, null, null, CashFlowActivity::Operating],
        ['5120', 'Stationery and printing', AccountType::Expense, '5100', true, null, null, null, CashFlowActivity::Operating],
        ['5130', 'Activities and events', AccountType::Expense, '5100', true, null, null, null, CashFlowActivity::Operating],
        ['5140', 'Enrichment program costs', AccountType::Expense, '5100', true, null, null, null, CashFlowActivity::Operating],
        ['5200', 'Premises', AccountType::Expense, null, false, null, null, null, CashFlowActivity::Operating],
        ['5210', 'Rent', AccountType::Expense, '5200', true, null, null, null, CashFlowActivity::Operating],
        ['5220', 'Electricity and water', AccountType::Expense, '5200', true, null, null, null, CashFlowActivity::Operating],
        ['5230', 'Repairs and maintenance', AccountType::Expense, '5200', true, null, null, null, CashFlowActivity::Operating],
        ['5240', 'Cleaning and security', AccountType::Expense, '5200', true, null, null, null, CashFlowActivity::Operating],
        ['5300', 'Hostel and mess', AccountType::Expense, null, false, null, null, null, CashFlowActivity::Operating],
        ['5310', 'Food and provisions', AccountType::Expense, '5300', true, null, null, null, CashFlowActivity::Operating],
        ['5320', 'Hostel running costs', AccountType::Expense, '5300', true, null, null, null, CashFlowActivity::Operating],
        ['5400', 'Administration', AccountType::Expense, null, false, null, null, null, CashFlowActivity::Operating],
        ['5410', 'Telephone and internet', AccountType::Expense, '5400', true, null, null, null, CashFlowActivity::Operating],
        ['5420', 'Software and subscriptions', AccountType::Expense, '5400', true, null, null, null, CashFlowActivity::Operating],
        ['5430', 'Travel and transport', AccountType::Expense, '5400', true, null, null, null, CashFlowActivity::Operating],
        ['5440', 'Professional and audit fees', AccountType::Expense, '5400', true, null, null, null, CashFlowActivity::Operating],
        ['5450', 'Licences and renewals', AccountType::Expense, '5400', true, null, null, null, CashFlowActivity::Operating],
        ['5460', 'Bank charges', AccountType::Expense, '5400', true, null, null, null, CashFlowActivity::Operating],
        ['5490', 'Sundry expenses', AccountType::Expense, '5400', true, null, null, null, CashFlowActivity::Operating],
        ['5500', 'Bad debts written off', AccountType::Expense, null, true, null, null, null, CashFlowActivity::Operating],
        ['5600', 'Depreciation', AccountType::Expense, null, true, null, null, null, CashFlowActivity::Operating],
    ],

    // mapping key => account code: Fees' (the two deposit keys are the security deposits', pilot plan B2.1), the
    // ledger's, then Payables' and Banking's. Fee income and concession accounts come from the fee head (by system
    // key), not from a mapping.
    'mappings' => [
        'fees.receivable' => '1200',
        'fees.advance' => '2100',
        'fees.bad_debts' => '5500',
        'fees.deposit' => '2400',
        'fees.deposit_kept' => '4295',
        'ledger.opening_equity' => '3900',
        'payables.payable' => '2000',
        'payables.tax_withheld' => '2200',
        'banking.charges' => '5460',
        'banking.interest' => '4210',
    ],
];
