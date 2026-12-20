<?php

declare(strict_types=1);

use App\Modules\Fees\Approvals\AdjustmentsQueue;
use App\Modules\Fees\Approvals\ConcessionsQueue;
use App\Modules\Fees\Approvals\DepositReleasesQueue;
use App\Modules\Fees\Approvals\RefundsQueue;
use App\Modules\Fees\FeePlan;
use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\FeesServiceProvider;
use App\Modules\Fees\LeaverChargedThrough;
use App\Modules\Fees\Reports\CollectionsByPeriod;
use App\Modules\Fees\Reports\ConcessionsRefundsWriteOffs;
use App\Modules\Fees\Reports\DailyCollection;
use App\Modules\Fees\Reports\Defaulters;
use App\Modules\Fees\Reports\FeeIncomeTiedToLedger;
use App\Modules\Fees\Reports\FeeStatusReport;
use App\Modules\Fees\Reports\OutstandingAsOf;
use App\Modules\Fees\Reports\OutstandingByClass;
use App\Modules\Fees\Reports\PlanDiscountsGiven;
use App\Modules\Fees\Reports\ReceiptRegister;
use App\Modules\Fees\Reports\SecurityDepositsHeld;
use App\Modules\Fees\Reports\VoidedReceipts;
use App\Modules\Fees\Support\AttentionHomeCard;
use App\Modules\Fees\Support\ClaimsHomeCard;
use App\Modules\Fees\Support\DefaultPlanGuard;
use App\Modules\Fees\Support\DepositNumbers;
use App\Modules\Fees\Support\DepositReleasesNavShown;
use App\Modules\Fees\Support\FeesReady;
use App\Modules\Fees\Support\FeesSourceLink;
use App\Modules\Fees\Support\NumberFormatsGuard;
use App\Modules\Fees\Support\PlanDiscountLastDay;
use App\Modules\Fees\Support\ReminderSettings;
use App\Modules\Fees\Support\ReminderText;
use App\Platform\Authorization\PermissionRegistry;
use App\Platform\Money\RoundingMode;
use App\Platform\Numbering\NumberFormat;

// Fees (design 3.2 to 3.8; permissions and grants design 6.1, D33). Reads School and People models directly and
// reaches the ledger only through Ledger\Contracts. Switched on by its start page (/fees/start) once Books setup is
// complete; nothing is charged until a schedule is published and a calendar made (R2).
$view = ['fees.status.view', 'fees.report.view'];
$numbered = ['required', NumberFormat::rule('FY')];
// The reminder schedule (D30): the accountant's, and the money settings' (design 6.1; C13 carry 5, any one of them).
$reminders = ['fees.reminder.manage', PermissionRegistry::SETTINGS_MONEY];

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
        'fees.reminder.schedule' => 'permission.fees.reminder.schedule',
        'fees.report.view' => 'permission.fees.report.view',
        'fees.deposit.record' => 'permission.fees.deposit.record',
        'fees.deposit.approve' => 'permission.fees.deposit.approve',
        // The parent app's fees and payment proof, and the accountant's queue of that proof (Stage 2 part 3).
        FeesPermission::CHILD_VIEW => 'permission.'.FeesPermission::CHILD_VIEW,
        FeesPermission::CLAIM_CREATE => 'permission.'.FeesPermission::CLAIM_CREATE,
        FeesPermission::CLAIM_VERIFY => 'permission.'.FeesPermission::CLAIM_VERIFY,
    ],
    'roleGrants' => [
        'accountant' => [
            'fees.setup.manage', 'fees.enrolment.manage', 'fees.status.view', 'fees.payment.record', 'fees.charge.adjust',
            'fees.concession.manage', 'fees.refund.request', 'fees.writeoff.request', 'fees.reminder.manage', 'fees.reminder.schedule', 'fees.report.view',
            'fees.deposit.record',
            FeesPermission::CLAIM_VERIFY,
        ],
        'principal' => [
            'fees.status.view', 'fees.payment.void', 'fees.concession.approve', 'fees.refund.approve', 'fees.writeoff.approve',
            'fees.cancellation.approve', 'fees.reminder.schedule', 'fees.report.view', 'fees.deposit.approve',
        ],
        // The reminder schedule is the money settings' too (design 6.1): fees.reminder.schedule opens its screen.
        'school_admin' => [...$view, 'fees.reminder.schedule'],
        'support' => $view,
        // A parent sees their own children's fees and sends payment proof in the app (Stage 2 part 3); both are kept
        // off the staff Roles screen (PermissionRegistry::NOT_OFFERED, P40).
        'parent' => [FeesPermission::CHILD_VIEW, FeesPermission::CLAIM_CREATE],
        // Facilitator, librarian and student: nothing (D33: a class facilitator does not see who has paid).
    ],
    'nav' => [
        // The Fees group: the start page (switch.startRoute, so it shows while fees are off too), current on every
        // setup page; the start page links the setup lists once fees are on.
        ['group' => 'fees', 'route' => 'fees.start', 'labelKey' => 'fees.nav.fees', 'icon' => 'fees', 'permission' => 'fees.setup.manage', 'active' => ['fees.start', 'fees.heads', 'fees.heads.*', 'fees.concession-types', 'fees.concession-types.*', 'fees.schedule', 'fees.calendar', 'fees.opening']],
        // Each student's plan, billing period and own heads, a section at a time (design 7.1).
        ['group' => 'fees', 'route' => 'fees.setup', 'labelKey' => 'fees.nav.setup', 'icon' => 'list', 'permission' => 'fees.enrolment.manage'],
        // Concessions proposed (the accountant's), and what waits for the principal's decision (plan N5).
        ['group' => 'fees', 'route' => 'fees.concessions', 'labelKey' => 'fees.nav.concessions', 'icon' => 'list', 'permission' => 'fees.concession.manage', 'active' => ['fees.concessions', 'fees.concessions.*']],
        // Recording a payment (design 7.4), and every payment with its receipt (design 7.1).
        ['group' => 'fees', 'route' => 'fees.payments.record', 'labelKey' => 'fees.nav.record_payment', 'icon' => 'list', 'permission' => 'fees.payment.record'],
        // Fee status, school to student (design 7.1, C12).
        ['group' => 'fees', 'route' => 'fees.status', 'labelKey' => 'fees.nav.status', 'icon' => 'list', 'permission' => 'fees.status.view'],
        ['group' => 'fees', 'route' => 'fees.payments', 'labelKey' => 'fees.nav.payments', 'icon' => 'list', 'permission' => 'fees.status.view', 'active' => ['fees.payments', 'fees.payments.receipt']],
        // Parents' payment proof from the app, to confirm or reject (Stage 2 part 3, F6).
        ['group' => 'fees', 'route' => 'fees.claims', 'labelKey' => 'fees.nav.claims', 'icon' => 'list', 'permission' => FeesPermission::CLAIM_VERIFY],
        // Refunds of advance and write-off requests, with their status (design 7.1, C10b).
        ['group' => 'fees', 'route' => 'fees.refunds', 'labelKey' => 'fees.nav.refunds', 'icon' => 'list', 'permission' => 'fees.refund.request', 'active' => ['fees.refunds', 'fees.refunds.*']],
        // Final review C, C6: a role that records deposits but holds no fees.refund.request has no Refunds tab to reach it by.
        ['group' => 'fees', 'route' => 'fees.refunds.deposits', 'labelKey' => 'fees.refunds.deposits', 'icon' => 'list', 'permission' => 'fees.deposit.record', 'shownWhen' => DepositReleasesNavShown::class, 'after' => 'fees.refunds'],
        // The Needs attention worklist (design 7.1, C11).
        ['group' => 'fees', 'route' => 'fees.attention', 'labelKey' => 'fees.nav.attention', 'icon' => 'list', 'permission' => 'fees.charge.adjust', 'active' => ['fees.attention', 'fees.attention.*']],
        // Overdue SMS reminders: on or off, the days, the text, today's preview and the log (design 7.1, C13).
        ['group' => 'fees', 'route' => 'fees.reminders', 'labelKey' => 'fees.nav.reminders', 'icon' => 'list', 'permission' => 'fees.reminder.manage', 'active' => ['fees.reminders', 'fees.reminders.*']],
        // The fee reports (design 7.3, 8.1; C14).
        ['group' => 'fees', 'route' => 'fees.reports', 'labelKey' => 'fees.nav.reports', 'icon' => 'list', 'permission' => 'fees.report.view'],
        ['group' => 'home', 'route' => 'fees.approvals', 'labelKey' => 'fees.nav.approvals', 'icon' => 'list', 'permission' => 'fees.concession.approve', 'active' => ['fees.approvals', 'fees.approvals.*']],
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
        'fees.default_plan' => ['type' => 'string', 'default' => 'monthly', 'rules' => ['in:'.implode(',', array_column(FeePlan::cases(), 'value'))], 'permission' => 'fees.setup.manage'],
        // D3: the calendar month the instalments after it are issued in (12: January and February with December);
        // null, the default, bills each instalment in its own month (CreateFeeCalendar, C3). One value for the school.
        'fees.calendar.last_issue_month' => ['type' => 'int', 'default' => null, 'nullable' => true, 'rules' => ['integer', 'between:1,12'], 'permission' => 'fees.setup.manage'],
        // Pilot plan F3.1 (spec 7, R34, R35): a leaver is charged through the month they leave (D22), or through the
        // half-year they leave in. Saved on the Calendar screen.
        LeaverChargedThrough::SETTING => ['type' => 'string', 'default' => LeaverChargedThrough::Month->value, 'rules' => ['required', 'in:'.implode(',', array_column(LeaverChargedThrough::cases(), 'value'))], 'permission' => 'fees.setup.manage'],
        // The pilot accountant's answers of 21 December 2026: one fixed last day, a day and a month (MM-DD), to earn a
        // discount by paying in time; blank, the default, leaves each offer its plan's days. Saved on the Calendar screen.
        PlanDiscountLastDay::SETTING => ['type' => 'string', 'default' => '', 'rules' => ['in:'.implode(',', PlanDiscountLastDay::values())], 'permission' => 'fees.setup.manage'],
        // D2: calculated amounts round half-up to the ngultrum.
        'fees.rounding' => ['type' => 'string', 'default' => RoundingMode::HalfUpNgultrum->value, 'rules' => ['in:'.implode(',', array_column(RoundingMode::cases(), 'value'))], 'permission' => 'fees.setup.manage'],
        // D28: document numbers, gapless per financial year; the receipt and refund formats are the money settings'
        // (design 6.1, settings.money.manage), the opening balances' the accountant's (C15).
        'fees.receipt.format' => ['type' => 'string', 'default' => 'RCT-{FY}-{000000}', 'rules' => $numbered, 'permission' => PermissionRegistry::SETTINGS_MONEY],
        'fees.refund.format' => ['type' => 'string', 'default' => 'RF-{FY}-{000000}', 'rules' => $numbered, 'permission' => PermissionRegistry::SETTINGS_MONEY],
        // The security deposit (pilot plan B2.2a, R39): the school's standard amount, which only pre-fills the form and
        // drives the "no deposit yet" list (never billed, R8; not set by default), and the DEP- receipts' own format.
        'fees.deposit.amount' => ['type' => 'money', 'default' => null, 'nullable' => true, 'permission' => PermissionRegistry::SETTINGS_MONEY],
        // The pilot accountant's answers 10 and 12 of 21 December 2026 (the deposit is refunded against a no-due
        // certificate): on, a release that pays any of the deposit back is refused while the student would still owe
        // fees after its own fees part. Off, the default: as before, the principal decides. Settings, Money.
        DepositNumbers::REFUND_NEEDS_NO_DUES_SETTING => ['type' => 'bool', 'default' => false, 'permission' => PermissionRegistry::SETTINGS_MONEY],
        'fees.deposit.format' => ['type' => 'string', 'default' => 'DEP-{FY}-{000000}', 'rules' => $numbered, 'permission' => PermissionRegistry::SETTINGS_MONEY],
        'fees.opening.format' => ['type' => 'string', 'default' => 'OPN-{FY}-{000000}', 'rules' => $numbered, 'permission' => 'fees.setup.manage'],
        // D53: opening arrears get no SMS reminder unless the school asks (set on the start page).
        'fees.opening_arrears_reminders' => ['type' => 'bool', 'default' => false, 'permission' => 'fees.setup.manage'],
        // D30: overdue reminders, off until accounts switch them on (owner decision D2: a wrong arrears figure sent to
        // every family on the first run is hard to take back); at 3, 10 and 20 days after the oldest overdue due day (a list setting
        // holds strings: Support\ReminderSettings reads them as days, SaveReminderSettings checks them), then every
        // 30 days; sent from 10:00 the school's time, with this text (design 9.2). Saved together by
        // SaveReminderSettings.
        'fees.reminders.enabled' => ['type' => 'bool', 'default' => false, 'permission' => $reminders],
        'fees.reminders.days' => ['type' => 'list', 'default' => ['3', '10', '20'], 'rules' => ['array', 'min:1', 'max:'.ReminderSettings::MAX_DAYS], 'permission' => $reminders],
        'fees.reminders.repeat_days' => ['type' => 'int', 'default' => 30, 'rules' => ['integer', 'between:1,'.ReminderSettings::MAX_REPEAT], 'permission' => $reminders],
        // A whole hour (review I1): the run is queued hourly.
        'fees.reminders.send_at' => ['type' => 'string', 'default' => '10:00', 'rules' => ['regex:'.ReminderSettings::SEND_AT_PATTERN], 'permission' => $reminders],
        'fees.reminders.template' => ['type' => 'string', 'default' => ReminderText::DEFAULT, 'rules' => ['required', 'max:'.ReminderSettings::MAX_TEMPLATE], 'permission' => $reminders],
        // How overdue reminders go (Stage 2 part 3, P24): `app` (inbox, push and email, the default) or `sms`.
        'fees.reminders.channel' => ['type' => 'string', 'default' => 'app', 'rules' => ['in:app,sms'], 'permission' => $reminders],
        // The bank accounts a parent's mBoB and MPay payment proof is posted to when confirmed, set by the accountant
        // on the claims queue (P21); null until set.
        'fees.claims.mbob_account' => ['type' => 'string', 'default' => null, 'nullable' => true, 'rules' => ['nullable', 'uuid'], 'permission' => FeesPermission::SETUP],
        'fees.claims.mpay_account' => ['type' => 'string', 'default' => null, 'nullable' => true, 'rules' => ['nullable', 'uuid'], 'permission' => FeesPermission::SETUP],
    ],
    // The default plan is never one a running year's calendar cannot bill (F1.2 review F1).
    'settingGuards' => [DefaultPlanGuard::class, NumberFormatsGuard::class],
    // The overdue reminder (design 9.2) by SMS, and (Stage 2 part 3, P24) by the app, as fees.reminders.channel says.
    // To the guardians: a parent's payment proof confirmed or not matched.
    'notifications' => [
        'fees.overdue_reminder' => ['channels' => ['sms']],
        'fees.overdue_reminder_app' => ['channels' => ['inbox', 'push', 'email']],
        'fees.claim_confirmed' => ['channels' => ['inbox', 'push', 'email']],
        'fees.claim_rejected' => ['channels' => ['inbox', 'push', 'email']],
    ],
    'switch' => [
        'requires' => ['ledger'],
        // Switches fees on the first time only (R2); after the school admin switches them off, only they switch back.
        'setupPermission' => 'fees.setup.manage',
        'readiness' => FeesReady::class,
        'startRoute' => 'fees.start',
    ],
    // Exportable reports (ReportRegistry): fee status (C12), and the fee reports of design 8.1 (C14, FeeReports::KEYS).
    'reports' => [
        FeeStatusReport::class, DailyCollection::class, CollectionsByPeriod::class, OutstandingByClass::class, Defaulters::class,
        ConcessionsRefundsWriteOffs::class, VoidedReceipts::class, ReceiptRegister::class, FeeIncomeTiedToLedger::class,
        OutstandingAsOf::class, SecurityDepositsHeld::class, PlanDiscountsGiven::class,
    ],
    // The money settings page links the reminder schedule, which has its own screen and checks (E1 review I2).
    'settingsLinks' => [
        ['route' => 'fees.reminders', 'labelKey' => 'fees.reminders.settings_link'],
    ],
    // The accountant's home: the Needs attention counts (design 6.2, C12), and the payment proof waiting (F6).
    'homeCards' => [AttentionHomeCard::class, ClaimsHomeCard::class],
    // The journals screen's link from a fee journal to its receipt or the student's fees (plan M1).
    'sourceLinks' => [FeesSourceLink::class],
    // Banking's Reconcile screen offers Record payment on a money-in bank line, filled from it (plan M4, F3b).
    'bankLineLinks' => [
        ['route' => 'fees.payments.record', 'labelKey' => 'fees.bank_line.record_payment', 'permission' => 'fees.payment.record', 'direction' => 'in'],
    ],
    // The approvals inbox lists each tab of the Fees approvals screen (plan M5).
    'approvals' => [ConcessionsQueue::class, AdjustmentsQueue::class, RefundsQueue::class, DepositReleasesQueue::class],
    // The Roles screen (Authorization\RoleRules, plan P4, P7). The five approve permissions share one approvals screen,
    // so they are one tick (its first speaks for the set, R16). The reminder schedule follows whoever manages reminders
    // or the money settings. Each money control is [maker, approver]: the Action that proposes, cancels or requests
    // and the approval rule that decides it, and the same-day void (SameDayRule) of a payment; and a security deposit
    // recorded, and a release of it asked, against its release's approval (pilot plan B2.2a, B2.4b).
    'roleRules' => [
        'together' => [
            ['permissions' => ['fees.concession.approve', 'fees.cancellation.approve', 'fees.writeoff.approve', 'fees.refund.approve', 'fees.deposit.approve'], 'labelKey' => 'permission.fees.approve_all'],
        ],
        'derived' => [
            'fees.reminder.schedule' => ['fees.reminder.manage', 'settings.money.manage'],
        ],
        'moneyControls' => [
            ['fees.concession.manage', 'fees.concession.approve'],
            ['fees.charge.adjust', 'fees.cancellation.approve'],
            ['fees.writeoff.request', 'fees.writeoff.approve'],
            ['fees.refund.request', 'fees.refund.approve'],
            ['fees.payment.record', 'fees.payment.void'],
            ['fees.deposit.record', 'fees.deposit.approve'],
        ],
    ],
    'provider' => FeesServiceProvider::class,
];
