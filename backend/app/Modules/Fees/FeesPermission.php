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

    /** Proposing a concession (design 6.1): the accountant's. */
    public const string CONCESSION_MANAGE = 'fees.concession.manage';

    /** Deciding a concession (design 6.3, D11): the principal's, never the maker's. */
    public const string CONCESSION_APPROVE = 'fees.concession.approve';
}
