<?php

declare(strict_types=1);

use App\Modules\Banking\BankingServiceProvider;
use App\Modules\Banking\Reports\ReconciliationStatement;
use App\Modules\Banking\Reports\UnmatchedItems;
use App\Modules\Banking\Support\BankingHomeCard;
use App\Modules\Banking\Support\BankingReady;
use App\Modules\Banking\Support\BankingSourceLink;
use App\Platform\Authorization\PermissionRegistry;

// Banking (design 3.10; permissions and grants design 6.1, D33): the bank accounts' details, transfers between the
// school's money accounts and bank adjustments (F1), bank statements imported with a saved column map (F2), their
// lines matched to the books after each import and nightly (F3a), the Reconcile screen (F3b), a reconciliation
// completed as of a statement's last day, its close check, reports and home card (F4). Reaches
// the ledger only through Ledger\Contracts and imports no other module. Switched on by its start page (/banking/start)
// once Books setup is complete and the bank charges and bank interest mappings resolve.
return [
    'key' => 'banking',
    'tier' => 'feature',
    'dependsOn' => ['ledger'],
    'permissions' => [
        'banking.account.manage' => 'permission.banking.account.manage',
        'banking.transfer.create' => 'permission.banking.transfer.create',
        'banking.transfer.void' => 'permission.banking.transfer.void',
        'banking.statement.import' => 'permission.banking.statement.import',
        'banking.reconcile' => 'permission.banking.reconcile',
        'banking.report.view' => 'permission.banking.report.view',
    ],
    'roleGrants' => [
        'accountant' => ['banking.account.manage', 'banking.transfer.create', 'banking.statement.import', 'banking.reconcile', 'banking.report.view'],
        // The principal voids a transfer or an adjustment after the day it was recorded (D20, as a fee payment).
        'principal' => ['banking.transfer.void', 'banking.report.view'],
        'school_admin' => ['banking.report.view'],
        'support' => ['banking.report.view'],
        // Facilitator, librarian, parent and student: nothing (D33).
    ],
    'nav' => [
        // The Banking group, as Payables': the start page (switch.startRoute, so it shows while Banking is off too),
        // current on the bank accounts' pages; the start page links the rest once Banking is on.
        ['group' => 'banking', 'route' => 'banking.start', 'labelKey' => 'banking.nav.banking', 'icon' => 'list', 'permission' => 'banking.account.manage', 'active' => ['banking.start', 'banking.accounts', 'banking.accounts.*']],
        // Bank statements (F2): the accountant's imports.
        ['group' => 'banking', 'route' => 'banking.statements', 'labelKey' => 'banking.nav.statements', 'icon' => 'list', 'permission' => 'banking.statement.import', 'active' => ['banking.statements', 'banking.statements.*']],
        // The transfers and adjustments lists: whoever sees the books (the principal voids there after the day).
        ['group' => 'banking', 'route' => 'banking.transfers', 'labelKey' => 'banking.nav.transfers', 'icon' => 'list', 'permission' => 'banking.report.view', 'active' => ['banking.transfers', 'banking.transfers.*', 'banking.adjustments', 'banking.adjustments.*']],
        // Reconcile (F3b): the banks, then one bank's statement lines beside the books.
        ['group' => 'banking', 'route' => 'banking.reconcile.index', 'labelKey' => 'banking.nav.reconcile', 'icon' => 'list', 'permission' => 'banking.report.view', 'active' => ['banking.reconcile', 'banking.reconcile.*']],
        // The banking reports (F4, design 8.1): whoever sees the books.
        ['group' => 'banking', 'route' => 'banking.reports', 'labelKey' => 'banking.nav.reports', 'icon' => 'list', 'permission' => 'banking.report.view'],
    ],
    'settings' => [
        // D45: a statement line and a ledger line of the same amount are proposed as a match within this many days (F3a).
        'banking.match.date_window_days' => ['type' => 'int', 'default' => 3, 'rules' => ['integer', 'between:0,31'], 'permission' => PermissionRegistry::SETTINGS_MONEY],
        // F3b: a reference match pairs a statement line with a ledger line at most this many days apart, either way (a
        // cheque clears weeks after its receipt); the date window above still holds a match by amount alone.
        'banking.match.reference_window_days' => ['type' => 'int', 'default' => 90, 'rules' => ['integer', 'between:0,366'], 'permission' => PermissionRegistry::SETTINGS_MONEY],
    ],
    'switch' => [
        'requires' => ['ledger'],
        // Switches Banking on the first time only (R2); after the school admin switches it off, only they switch back.
        'setupPermission' => 'banking.account.manage',
        'readiness' => BankingReady::class,
        'startRoute' => 'banking.start',
    ],
    // A transfer's and an adjustment's journal links to its list, filtered to it (Ui\SourceLinks).
    'sourceLinks' => [BankingSourceLink::class],
    // Exportable reports (ReportRegistry): the reconciliation statement and the items not yet matched (F4,
    // BankingReport::KEYS, in that order; D52, the month-end pack names them by key).
    'reports' => [ReconciliationStatement::class, UnmatchedItems::class],
    // The accountant's home card (F4, M16): bank lines not matched and matches to confirm.
    'homeCards' => [BankingHomeCard::class],
    // The Roles screen's money control (Authorization\RoleRules, plan P7): the same-day void of a transfer or a bank
    // adjustment (SameDayRule), [maker, approver].
    'roleRules' => [
        'moneyControls' => [
            ['banking.transfer.create', 'banking.transfer.void'],
        ],
    ],
    'provider' => BankingServiceProvider::class,
];
