<?php

declare(strict_types=1);

use App\Modules\Payables\Approvals\BillsQueue;
use App\Modules\Payables\Approvals\HighBillsQueue;
use App\Modules\Payables\PayablesServiceProvider;
use App\Modules\Payables\Reports\DueThisWeek;
use App\Modules\Payables\Reports\ExpensesByAccount;
use App\Modules\Payables\Reports\ExpensesBySupplier;
use App\Modules\Payables\Reports\OwedBySupplier;
use App\Modules\Payables\Reports\PayablesAgeing;
use App\Modules\Payables\Reports\PettyCashBook;
use App\Modules\Payables\Support\BillLimitsGuard;
use App\Modules\Payables\Support\PayablesPartyLabels;
use App\Modules\Payables\Support\PayablesReady;
use App\Modules\Payables\Support\PayablesSourceLink;
use App\Platform\Authorization\PermissionRegistry;
use App\Platform\Numbering\NumberFormat;

// Payables (design 3.9; permissions and grants design 6.1, D33): suppliers, their bills and payments, and petty cash.
// Reaches the ledger only through Ledger\Contracts and imports no other module. Switched on by its start page
// (/payables/start) once Books setup is complete and the payable and tax deducted mappings resolve.
$numbered = ['required', NumberFormat::rule('FY')];

return [
    'key' => 'payables',
    'tier' => 'feature',
    'dependsOn' => ['ledger'],
    'permissions' => [
        'payables.supplier.manage' => 'permission.payables.supplier.manage',
        'payables.bill.manage' => 'permission.payables.bill.manage',
        'payables.bill.approve' => 'permission.payables.bill.approve',
        // A director's (pilot plan B1.1): in no built-in role's grants, given through a role of the school's own.
        'payables.bill.approve_high' => 'permission.payables.bill.approve_high',
        'payables.bill.pay' => 'permission.payables.bill.pay',
        'payables.pettycash.spend' => 'permission.payables.pettycash.spend',
        'payables.report.view' => 'permission.payables.report.view',
    ],
    'roleGrants' => [
        'accountant' => ['payables.supplier.manage', 'payables.bill.manage', 'payables.bill.pay', 'payables.pettycash.spend', 'payables.report.view'],
        'principal' => ['payables.bill.approve', 'payables.report.view'],
        'school_admin' => ['payables.report.view'],
        'support' => ['payables.report.view'],
        // Facilitator, librarian, parent and student: nothing (D33).
    ],
    'nav' => [
        // The Payables group, as Fees': the start page (switch.startRoute, so it shows while Payables is off too),
        // current on the supplier pages too; the start page links the suppliers once Payables is on.
        ['group' => 'payables', 'route' => 'payables.start', 'labelKey' => 'payables.nav.payables', 'icon' => 'list', 'permission' => 'payables.supplier.manage', 'active' => ['payables.start', 'payables.suppliers', 'payables.suppliers.*', 'payables.bills', 'payables.bills.*', 'payables.opening', 'payables.pay', 'payables.payments', 'payables.payments.*', 'payables.petty_cash', 'payables.petty_cash.*']],
        // The principal's: the bills above the approval limit waiting for them (D40). E5's approvals inbox lists it too.
        ['group' => 'home', 'route' => 'payables.approvals', 'labelKey' => 'payables.nav.approvals', 'icon' => 'list', 'permission' => 'payables.bill.approve'],
        // A director's (pilot plan B1.3): the bills above the principal's limit waiting for them.
        ['group' => 'home', 'route' => 'payables.approvals.high', 'labelKey' => 'payables.nav.approvals_high', 'icon' => 'list', 'permission' => 'payables.bill.approve_high'],
        // The payables reports (design 8.1; E5): whoever sees the payables books (payables.report.view).
        ['group' => 'payables', 'route' => 'payables.reports', 'labelKey' => 'payables.nav.reports', 'icon' => 'list', 'permission' => 'payables.report.view'],
    ],
    'settings' => [
        // D40: a bill above this waits for the principal (SubmitBill, E2a); a bill needs its photo.
        'payables.bill.approval_limit' => ['type' => 'money', 'default' => 10_000_00, 'permission' => PermissionRegistry::SETTINGS_MONEY],
        // Pilot plan B1.1: a bill above this waits for a holder of payables.bill.approve_high instead of the principal
        // (BillApprovalTier, set on the bill at submit). Not set (the default): one tier, as before.
        'payables.bill.principal_limit' => ['type' => 'money', 'default' => null, 'nullable' => true, 'permission' => PermissionRegistry::SETTINGS_MONEY],
        'payables.bill.photo_required' => ['type' => 'bool', 'default' => true, 'permission' => PermissionRegistry::SETTINGS_MONEY],
        // D41: the petty cash float, and the most one voucher may spend (E4).
        'payables.petty_cash.float' => ['type' => 'money', 'default' => 10_000_00, 'permission' => PermissionRegistry::SETTINGS_MONEY],
        'payables.petty_cash.voucher_limit' => ['type' => 'money', 'default' => 2_000_00, 'permission' => PermissionRegistry::SETTINGS_MONEY],
        // D28: payment and petty cash voucher numbers, gapless per financial year.
        'payables.voucher.format' => ['type' => 'string', 'default' => 'PV-{FY}-{000000}', 'rules' => $numbered, 'permission' => PermissionRegistry::SETTINGS_MONEY],
        'payables.petty_cash.format' => ['type' => 'string', 'default' => 'PC-{FY}-{000000}', 'rules' => $numbered, 'permission' => PermissionRegistry::SETTINGS_MONEY],
    ],
    // The two bill limits checked together on every save (pilot plan B1.2): the principal's above the approval limit,
    // only set while someone live may approve above it, and raised or cleared only by such a person (R49).
    'settingGuards' => [BillLimitsGuard::class],
    'switch' => [
        'requires' => ['ledger'],
        // Switches Payables on the first time only (R2); after the school admin switches it off, only they switch back.
        'setupPermission' => 'payables.supplier.manage',
        'readiness' => PayablesReady::class,
        'startRoute' => 'payables.start',
    ],
    // Exportable reports (ReportRegistry): the payables reports of design 8.1 (E5, PayablesReport::KEYS, in that order).
    'reports' => [OwedBySupplier::class, PayablesAgeing::class, DueThisWeek::class, ExpensesByAccount::class, ExpensesBySupplier::class, PettyCashBook::class],
    // The ledger's screens name the suppliers on accounts payable (Ui\PartyLabels).
    'partyLabels' => [PayablesPartyLabels::class],
    // A bill's, a payment's and a petty cash voucher's journal links to its page (Ui\SourceLinks).
    'sourceLinks' => [PayablesSourceLink::class],
    // The approvals inbox lists the bills waiting for the principal (plan M5), and those above the principal's limit
    // waiting for a director (pilot plan B1.3): one bill is in exactly one of them, by its tier.
    'approvals' => [BillsQueue::class, HighBillsQueue::class],
    // Banking's Reconcile screen offers Pay bills on a money-out bank line, filled from it (plan M4, F3b).
    'bankLineLinks' => [
        ['route' => 'payables.pay', 'labelKey' => 'payables.bank_line.pay_bills', 'permission' => 'payables.bill.pay', 'direction' => 'out'],
    ],
    // The Roles screen's money controls (Authorization\RoleRules, plan P7), each [maker, approver]: a bill and its
    // approval, the same-day voids of a bill payment and a petty cash voucher (SameDayRule), and a bill's maker against
    // the money settings, which set the bill approval limit (ApprovalGuard stops only the person who last moved it, not
    // a colleague in the same role), and petty cash spending against the money settings, which set the voucher limit
    // and float (a voucher has no approval: the limit is all that sends a large spend to a bill).
    'roleRules' => [
        'moneyControls' => [
            ['payables.bill.manage', 'payables.bill.approve'],
            // A bill above the principal's limit and its director's approval (pilot plan B1.1).
            ['payables.bill.manage', 'payables.bill.approve_high'],
            // The principal's tier against the only one who may lift the principal's limit (pilot plan B1.2, R49).
            ['payables.bill.approve', 'payables.bill.approve_high'],
            ['payables.bill.pay', 'payables.bill.approve'],
            ['payables.pettycash.spend', 'payables.bill.approve'],
            ['payables.bill.manage', 'settings.money.manage'],
            ['payables.pettycash.spend', 'settings.money.manage'],
        ],
    ],
    'provider' => PayablesServiceProvider::class,
];
