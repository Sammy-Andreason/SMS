<?php

declare(strict_types=1);

use App\Modules\Fees\FeesServiceProvider;
use App\Modules\Fees\Reports\FeeStatusReport;
use App\Modules\Fees\Support\AttentionHomeCard;
use App\Modules\Fees\Support\FeesReady;
use App\Platform\Authorization\PermissionRegistry;
use App\Platform\Money\RoundingMode;
use App\Platform\Numbering\NumberFormat;

// Fees (design 3.2 to 3.8; permissions and grants design 6.1, D33). Reads School and People models directly and
// reaches the ledger only through Ledger\Contracts. Switched on by its start page (/fees/start) once Books setup is
// complete; nothing is charged until a schedule is published and a calendar made (R2).
$view = ['fees.status.view', 'fees.report.view'];
$numbered = ['required', NumberFormat::rule('FY')];

return [
    'key' => 'fees',
    'tier' => 'feature',
    'dependsOn' => ['school', 'people', 'ledger'],
    'permissions' => [
        'fees.setup.manage' => 'permission.fees.setup.manage',
        'fees.enrolment.manage' => 'permission.fees.enrolment.manage',
        'fees.status.view' => 'permission.fees.status.view',
        'fees.payment.record' => 'permission.fees.payment.record',
        'fees.payment.void' => 'permission.fees.payment.void',
        'fees.charge.adjust' => 'permission.fees.charge.adjust',
        'fees.concession.manage' => 'permission.fees.concession.manage',
        'fees.concession.approve' => 'permission.fees.concession.approve',
        'fees.refund.request' => 'permission.fees.refund.request',
        'fees.writeoff.request' => 'permission.fees.writeoff.request',
        'fees.refund.approve' => 'permission.fees.refund.approve',
        'fees.writeoff.approve' => 'permission.fees.writeoff.approve',
        'fees.cancellation.approve' => 'permission.fees.cancellation.approve',
        'fees.reminder.manage' => 'permission.fees.reminder.manage',
        'fees.report.view' => 'permission.fees.report.view',
    ],
    'roleGrants' => [
        'accountant' => [
            'fees.setup.manage', 'fees.enrolment.manage', 'fees.status.view', 'fees.payment.record', 'fees.charge.adjust',
            'fees.concession.manage', 'fees.refund.request', 'fees.writeoff.request', 'fees.reminder.manage', 'fees.report.view',
        ],
        'principal' => [
            'fees.status.view', 'fees.payment.void', 'fees.concession.approve', 'fees.refund.approve', 'fees.writeoff.approve',
            'fees.cancellation.approve', 'fees.report.view',
        ],
        'school_admin' => $view,
        'support' => $view,
        // Facilitator, librarian, parent and student: nothing (D33: a class facilitator does not see who has paid).
    ],
    'nav' => [
        // The Fees group: the start page (switch.startRoute, so it shows while fees are off too), current on every
        // setup page; the start page links the setup lists once fees are on.
        ['route' => 'fees.start', 'labelKey' => 'fees.nav.fees', 'icon' => 'fees', 'permission' => 'fees.setup.manage', 'active' => ['fees.start', 'fees.heads', 'fees.heads.*', 'fees.concession-types', 'fees.concession-types.*', 'fees.schedule', 'fees.calendar']],
        // Each student's plan, billing period and own heads, a section at a time (design 7.1).
        ['route' => 'fees.setup', 'labelKey' => 'fees.nav.setup', 'icon' => 'list', 'permission' => 'fees.enrolment.manage'],
        // Concessions proposed (the accountant's), and what waits for the principal's decision (plan N5).
        ['route' => 'fees.concessions', 'labelKey' => 'fees.nav.concessions', 'icon' => 'list', 'permission' => 'fees.concession.manage', 'active' => ['fees.concessions', 'fees.concessions.*']],
        // Recording a payment (design 7.4), and every payment with its receipt (design 7.1).
        ['route' => 'fees.payments.record', 'labelKey' => 'fees.nav.record_payment', 'icon' => 'list', 'permission' => 'fees.payment.record'],
        // Fee status, school to student (design 7.1, C12).
        ['route' => 'fees.status', 'labelKey' => 'fees.nav.status', 'icon' => 'list', 'permission' => 'fees.status.view'],
        ['route' => 'fees.payments', 'labelKey' => 'fees.nav.payments', 'icon' => 'list', 'permission' => 'fees.status.view', 'active' => ['fees.payments', 'fees.payments.receipt']],
        // Refunds of advance and write-off requests, with their status (design 7.1, C10b).
        ['route' => 'fees.refunds', 'labelKey' => 'fees.nav.refunds', 'icon' => 'list', 'permission' => 'fees.refund.request', 'active' => ['fees.refunds', 'fees.refunds.*']],
        // The Needs attention worklist (design 7.1, C11).
        ['route' => 'fees.attention', 'labelKey' => 'fees.nav.attention', 'icon' => 'list', 'permission' => 'fees.charge.adjust', 'active' => ['fees.attention', 'fees.attention.*']],
        ['route' => 'fees.approvals', 'labelKey' => 'fees.nav.approvals', 'icon' => 'list', 'permission' => 'fees.concession.approve', 'active' => ['fees.approvals', 'fees.approvals.*']],
    ],
    // People's student page links the student's fees (plan note: People cannot import Fees).
    'studentLinks' => [
        ['route' => 'fees.students.show', 'labelKey' => 'fees.student.tab', 'permission' => 'fees.status.view'],
    ],
    'settings' => [
        // D53: the first month the system bills; set by SwitchFeesOn (the switch-over month by default), and changed
        // again on the start page until the first fee enrolment exists (ruling C1).
        'fees.start_month' => ['type' => 'date', 'default' => null, 'nullable' => true, 'permission' => 'fees.setup.manage'],
        // D53: a charge created late is due this many days after it is created, never already overdue.
        'fees.late_issue_due_days' => ['type' => 'int', 'default' => 10, 'rules' => ['integer', 'between:0,90'], 'permission' => 'fees.setup.manage'],
        // D4: no grace days.
        'fees.grace_days' => ['type' => 'int', 'default' => 0, 'rules' => ['integer', 'between:0,90'], 'permission' => 'fees.setup.manage'],
        // D5: a new student's plan until the office sets another.
        'fees.default_plan' => ['type' => 'string', 'default' => 'monthly', 'rules' => ['in:monthly,half_yearly,annual'], 'permission' => 'fees.setup.manage'],
        // D3: the calendar month the instalments after it are issued in (12: January and February with December);
        // null, the default, bills each instalment in its own month (CreateFeeCalendar, C3). One value for the school.
        'fees.calendar.last_issue_month' => ['type' => 'int', 'default' => null, 'nullable' => true, 'rules' => ['integer', 'between:1,12'], 'permission' => 'fees.setup.manage'],
        // D2: calculated amounts round half-up to the ngultrum.
        'fees.rounding' => ['type' => 'string', 'default' => RoundingMode::HalfUpNgultrum->value, 'rules' => ['in:'.implode(',', array_column(RoundingMode::cases(), 'value'))], 'permission' => 'fees.setup.manage'],
        // D28: document numbers, gapless per financial year; the receipt and refund formats are the money settings'
        // (design 6.1, settings.money.manage), the opening balances' the accountant's (C15).
        'fees.receipt.format' => ['type' => 'string', 'default' => 'RCT-{FY}-{000000}', 'rules' => $numbered, 'permission' => PermissionRegistry::SETTINGS_MONEY],
        'fees.refund.format' => ['type' => 'string', 'default' => 'RF-{FY}-{000000}', 'rules' => $numbered, 'permission' => PermissionRegistry::SETTINGS_MONEY],
        'fees.opening.format' => ['type' => 'string', 'default' => 'OPN-{FY}-{000000}', 'rules' => $numbered, 'permission' => 'fees.setup.manage'],
        // D53: opening arrears get no SMS reminder unless the school asks (set on the start page).
        'fees.opening_arrears_reminders' => ['type' => 'bool', 'default' => false, 'permission' => 'fees.setup.manage'],
    ],
    'switch' => [
        'requires' => ['ledger'],
        // Switches fees on the first time only (R2); after the school admin switches them off, only they switch back.
        'setupPermission' => 'fees.setup.manage',
        'readiness' => FeesReady::class,
        'startRoute' => 'fees.start',
    ],
    // Exportable reports (ReportRegistry): fee status (C12).
    'reports' => [FeeStatusReport::class],
    // The accountant's home: the Needs attention counts (design 6.2, C12).
    'homeCards' => [AttentionHomeCard::class],
    'provider' => FeesServiceProvider::class,
];
