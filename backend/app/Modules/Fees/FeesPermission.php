<?php

declare(strict_types=1);

namespace App\Modules\Fees;

/** The Fees permissions its own code checks (module.php registers them all, D33). */
final class FeesPermission
{
    /** Fees setup (design 7.1): the start page, heads, concession types, the schedule and (C3) the calendar. */
    public const string SETUP = 'fees.setup.manage';

    /** A student's plan, billing period and own heads (design 7.1, Fee setup by class). */
    public const string ENROLMENT = 'fees.enrolment.manage';

    /** Who paid, what is due and overdue; the student fees page. */
    public const string STATUS_VIEW = 'fees.status.view';

    /** Recording a payment (design 6.1, D33): the accountant's; never support's or a facilitator's (Review Focus 9). */
    public const string PAYMENT_RECORD = 'fees.payment.record';

    /** Voiding a payment after the school day it was recorded (D20): the principal's. On that day fees.payment.record does. */
    public const string PAYMENT_VOID = 'fees.payment.void';

    /** Adding a charge by hand (design 6.1, D24): the accountant's. */
    public const string CHARGE_ADJUST = 'fees.charge.adjust';

    /** Approving a charge's cancellation (design 6.3): the principal's. ReleaseAllocation also allows it (C10a). */
    public const string CANCELLATION_APPROVE = 'fees.cancellation.approve';

    /** Asking for a charge to be written off (design 6.1, D26): the accountant's. */
    public const string WRITEOFF_REQUEST = 'fees.writeoff.request';

    /** Approving a write-off (design 6.3, D26): the principal's, never the maker's. */
    public const string WRITEOFF_APPROVE = 'fees.writeoff.approve';

    /**
     * Asking for a refund of advance, marking an approved one paid, and voiding one (design 6.1, 7.1, D25; C10b): the
     * accountant's. The Refunds screen's permission.
     */
    public const string REFUND_REQUEST = 'fees.refund.request';

    /** Approving a refund (design 6.3, C10b): the principal's, never the maker's. */
    public const string REFUND_APPROVE = 'fees.refund.approve';

    /** Proposing a concession (design 6.1): the accountant's. */
    public const string CONCESSION_MANAGE = 'fees.concession.manage';

    /** Deciding a concession (design 6.3, D11): the principal's, never the maker's. */
    public const string CONCESSION_APPROVE = 'fees.concession.approve';

    /** Overdue SMS reminders (design 6.1, D30; C13): the Reminders screen and its settings. The accountant's. */
    public const string REMINDER_MANAGE = 'fees.reminder.manage';

    /**
     * The Reminders screen, where the schedule is set (E1 review I2): granted to exactly the roles holding
     * fees.reminder.manage or settings.money.manage, the settings' own permissions (design 6.1), as one route
     * permission (a route names one `can:`). ReminderScreenTest pins the two sets equal.
     */
    public const string REMINDER_SCHEDULE = 'fees.reminder.schedule';

    /** Recording a student's security deposit received (pilot plan B2.2a, spec 4.4): the accountant's. */
    public const string DEPOSIT_RECORD = 'fees.deposit.record';

    /** Approving a release of a security deposit (spec 4.1, 4.4): the principal's, never the maker's. */
    public const string DEPOSIT_APPROVE = 'fees.deposit.approve';

    /** The fee reports (design 8.1, D33; C14): on screen and exported. The accountant's, the principal's, the school admin's and support's. */
    public const string REPORT_VIEW = 'fees.report.view';

    /** A parent's view in the app of their own children's fees, payments and receipts (Stage 2 part 3). Never offered on a staff role. */
    public const string CHILD_VIEW = 'fees.child.view';

    /** A parent sending proof of a payment made in mBoB or MPay (Stage 2 part 3). Never offered on a staff role. */
    public const string CLAIM_CREATE = 'fees.claim.create';

    /** The payment proof queue: confirming (with PAYMENT_RECORD) or rejecting a parent's claim (Stage 2 part 3). The accountant's. */
    public const string CLAIM_VERIFY = 'fees.claim.verify';

    /**
     * Every Fees approve permission (design 6.3). The Fees approvals screens are routed under the concessions' one:
     * a guard rail (ScreenPermissionsTest) holds that every role granted one of them is granted them all, so a grants
     * change can never hide the screens from an approver.
     *
     * @var list<string>
     */
    public const array APPROVE = [self::CONCESSION_APPROVE, self::CANCELLATION_APPROVE, self::WRITEOFF_APPROVE, self::REFUND_APPROVE, self::DEPOSIT_APPROVE];
}
