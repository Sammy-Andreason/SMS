<?php

declare(strict_types=1);

use App\Modules\Ledger\Approvals\BudgetsQueue;
use App\Modules\Ledger\Approvals\JournalsQueue;
use App\Modules\Ledger\LedgerServiceProvider;
use App\Modules\Ledger\Reports\BalanceSheet;
use App\Modules\Ledger\Reports\BudgetAgainstActual;
use App\Modules\Ledger\Reports\CashFlowStatement;
use App\Modules\Ledger\Reports\GeneralLedger;
use App\Modules\Ledger\Reports\IncomeAndExpenditure;
use App\Modules\Ledger\Reports\JournalRegister;
use App\Modules\Ledger\Reports\MonthEndPackReport;
use App\Modules\Ledger\Reports\TrialBalance;
use App\Modules\Ledger\Support\BooksReady;
use App\Modules\Ledger\Support\LedgerSourceLink;
use App\Platform\Numbering\NumberFormat;

// The books (design 3.11, D33 for the grants). Depends on nothing but Platform; Fees reaches it through Contracts.
// The setup and the two view permissions are in use (L1, L2), posting and the override too (L3), the budget ones (G3),
// the close and the reopen (G4).
$view = ['ledger.journal.view', 'ledger.report.view'];

return [
    'key' => 'ledger',
    'tier' => 'feature',
    'dependsOn' => [],
    'permissions' => [
        'ledger.setup.manage' => 'permission.ledger.setup.manage',
        'ledger.journal.view' => 'permission.ledger.journal.view',
        'ledger.report.view' => 'permission.ledger.report.view',
        'ledger.journal.post' => 'permission.ledger.journal.post',
        'ledger.control.override' => 'permission.ledger.control.override',
        'ledger.period.close' => 'permission.ledger.period.close',
        'ledger.period.reopen' => 'permission.ledger.period.reopen',
        'ledger.budget.manage' => 'permission.ledger.budget.manage',
        'ledger.budget.approve' => 'permission.ledger.budget.approve',
    ],
    'roleGrants' => [
        'accountant' => ['ledger.setup.manage', ...$view, 'ledger.journal.post', 'ledger.period.close', 'ledger.budget.manage'],
        'principal' => [...$view, 'ledger.control.override', 'ledger.period.reopen', 'ledger.budget.approve'],
        'school_admin' => $view,
        'support' => $view,
    ],
    'nav' => [
        // The start route: shown while the ledger is off too (Navigation), since it is how the ledger is switched on.
        ['group' => 'books', 'route' => 'ledger.books.setup', 'labelKey' => 'ledger.nav.books_setup', 'icon' => 'books', 'permission' => 'ledger.setup.manage'],
        // The chart of accounts, current on its form and on the mappings too (design 7.2).
        ['group' => 'books', 'route' => 'ledger.accounts', 'labelKey' => 'ledger.nav.accounts', 'icon' => 'list', 'permission' => 'ledger.setup.manage', 'active' => ['ledger.accounts', 'ledger.accounts.*', 'ledger.mappings']],
        // The journals, current on a journal too; the general ledger and the trial balance (design 7.2).
        ['group' => 'books', 'route' => 'ledger.journals', 'labelKey' => 'ledger.nav.journals', 'icon' => 'list', 'permission' => 'ledger.journal.view', 'active' => ['ledger.journals', 'ledger.journals.*']],
        ['group' => 'books', 'route' => 'ledger.general', 'labelKey' => 'ledger.nav.general', 'icon' => 'list', 'permission' => 'ledger.report.view'],
        ['group' => 'books', 'route' => 'ledger.trial', 'labelKey' => 'ledger.nav.trial', 'icon' => 'list', 'permission' => 'ledger.report.view'],
        // The financial statements: income and expenditure and the balance sheet (design 8.1; plan G1).
        ['group' => 'books', 'route' => 'ledger.reports', 'labelKey' => 'ledger.nav.reports', 'icon' => 'list', 'permission' => 'ledger.report.view'],
        // The months and the month close (design 3.12, 7.2; plan G4): seen by whoever sees the books; Close and Reopen by
        // permission on the screen.
        ['group' => 'books', 'route' => 'ledger.periods', 'labelKey' => 'ledger.nav.periods', 'icon' => 'list', 'permission' => 'ledger.journal.view'],
        // Manual journals, current on a draft too; the principal's approvals of them, always, like the other approval
        // links (design 7.2, D42; live test M13).
        ['group' => 'books', 'route' => 'ledger.manual', 'labelKey' => 'ledger.nav.manual', 'icon' => 'list', 'permission' => 'ledger.journal.post', 'active' => ['ledger.manual', 'ledger.manual.*']],
        // The opening balances and their check (design 3.16, 7.2; D46).
        ['group' => 'books', 'route' => 'ledger.opening', 'labelKey' => 'ledger.nav.opening', 'icon' => 'list', 'permission' => 'ledger.journal.post'],
        ['group' => 'home', 'route' => 'ledger.approvals.journals', 'labelKey' => 'ledger.nav.journal_approvals', 'icon' => 'list', 'permission' => 'ledger.control.override'],
        // Budgets, current on a budget too; the principal's approvals of them (design 3.13, 7.2; D49; plan G3).
        ['group' => 'books', 'route' => 'ledger.budgets', 'labelKey' => 'ledger.nav.budgets', 'icon' => 'list', 'permission' => 'ledger.budget.manage', 'active' => ['ledger.budgets', 'ledger.budgets.*']],
        ['group' => 'home', 'route' => 'ledger.approvals.budgets', 'labelKey' => 'ledger.nav.budget_approvals', 'icon' => 'list', 'permission' => 'ledger.budget.approve'],
    ],
    'settings' => [
        // D28: the journal number pattern; only one NumberFormat can apply may be saved.
        'ledger.journal.format' => ['type' => 'string', 'default' => 'JV-{FY}-{000000}', 'rules' => ['required', NumberFormat::rule('FY')]],
        // D46: the first day the school's books are kept here; not set until Books setup, which saves it last, once
        // (write-once: only the platform owner's ledger:reset-books clears it).
        'ledger.switch_over_date' => ['type' => 'date', 'default' => null, 'nullable' => true, 'writeOnce' => true, 'permission' => 'ledger.setup.manage'],
        // D42: manual journals post without approval; switched on, each waits for the principal first (one with a line on
        // a control account always does). The principal's and the school admin's to change (settings.money.manage),
        // never the accountant's who makes them.
        'ledger.manual_journal.needs_approval' => ['type' => 'bool', 'default' => false, 'permission' => 'settings.money.manage'],
    ],
    'switch' => [
        'requires' => [],
        'setupPermission' => 'ledger.setup.manage',
        // Not switched on until Books setup is complete; Books setup switches it on (its startRoute).
        'readiness' => BooksReady::class,
        'startRoute' => 'ledger.books.setup',
    ],
    // Exportable reports (ReportRegistry, design 8.1).
    'reports' => [TrialBalance::class, GeneralLedger::class, JournalRegister::class, IncomeAndExpenditure::class, BalanceSheet::class, CashFlowStatement::class, BudgetAgainstActual::class, MonthEndPackReport::class],
    // The page of a manual journal's draft, and the opening balances, from their journals (plan M1).
    'sourceLinks' => [LedgerSourceLink::class],
    // The approvals inbox lists the manual journals and the budgets waiting for the principal (plan M5, G3).
    'approvals' => [JournalsQueue::class, BudgetsQueue::class],
    // The Roles screen's money controls (Authorization\RoleRules, plan P7), each [maker, approver]: a manual journal and
    // its approval, a budget and its approval, and a journal's maker against the money settings, which switch manual
    // journal approval off (accounting plan M9: the maker never holds the money settings).
    'roleRules' => [
        'moneyControls' => [
            ['ledger.journal.post', 'ledger.control.override'],
            ['ledger.budget.manage', 'ledger.budget.approve'],
            ['ledger.journal.post', 'settings.money.manage'],
        ],
    ],
    'provider' => LedgerServiceProvider::class,
];
