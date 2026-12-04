<?php

declare(strict_types=1);

use App\Modules\Ledger\LedgerServiceProvider;
use App\Modules\Ledger\Support\BooksReady;
use App\Platform\Numbering\NumberFormat;

// The books (design 3.11, D33 for the grants). Depends on nothing but Platform; Fees reaches it through Contracts.
// Phase B uses only ledger.setup.manage; the rest are registered now so the permission map is whole.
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
        ['route' => 'ledger.books.setup', 'labelKey' => 'ledger.nav.books_setup', 'icon' => 'books', 'permission' => 'ledger.setup.manage'],
        // The chart of accounts, current on its form and on the mappings too (design 7.2).
        ['route' => 'ledger.accounts', 'labelKey' => 'ledger.nav.accounts', 'icon' => 'list', 'permission' => 'ledger.setup.manage', 'active' => ['ledger.accounts', 'ledger.accounts.*', 'ledger.mappings']],
    ],
    'settings' => [
        // D28: the journal number pattern; only one NumberFormat can apply may be saved.
        'ledger.journal.format' => ['type' => 'string', 'default' => 'JV-{FY}-{000000}', 'rules' => ['required', NumberFormat::rule('FY')]],
        // D46: the first day the school's books are kept here; not set until Books setup, which saves it last, once
        // (write-once: only the platform owner's ledger:reset-books clears it).
        'ledger.switch_over_date' => ['type' => 'date', 'default' => null, 'nullable' => true, 'writeOnce' => true, 'permission' => 'ledger.setup.manage'],
    ],
    'switch' => [
        'requires' => [],
        'setupPermission' => 'ledger.setup.manage',
        // Not switched on until Books setup is complete; Books setup switches it on (its startRoute).
        'readiness' => BooksReady::class,
        'startRoute' => 'ledger.books.setup',
    ],
    'provider' => LedgerServiceProvider::class,
];
