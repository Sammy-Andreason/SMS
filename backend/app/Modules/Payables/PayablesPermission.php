<?php

declare(strict_types=1);

namespace App\Modules\Payables;

/** The Payables permissions (module.php registers them, design 6.1, D33). */
final class PayablesPermission
{
    /** Suppliers (design 3.9): adding, editing, archiving; and the start page that switches Payables on. The accountant's. */
    public const string SUPPLIER = 'payables.supplier.manage';

    /** Entering and submitting bills (E2a): the accountant's. */
    public const string BILL_MANAGE = 'payables.bill.manage';

    /** Deciding a bill above the approval limit (D40, E2a): the principal's, never the maker's. */
    public const string BILL_APPROVE = 'payables.bill.approve';

    /**
     * Deciding a bill above the principal's limit (pilot plan B1.1; payables.bill.principal_limit): a director's,
     * never the maker's. No built-in role holds it: a school gives it through a role of its own (the Roles screen).
     */
    public const string BILL_APPROVE_HIGH = 'payables.bill.approve_high';

    /** Paying bills (E3): the accountant's. */
    public const string BILL_PAY = 'payables.bill.pay';

    /** Petty cash vouchers (E4): the accountant's. */
    public const string PETTY_CASH = 'payables.pettycash.spend';

    /** The payables reports (E5): the accountant's, the principal's, the school admin's and support's. */
    public const string REPORT_VIEW = 'payables.report.view';
}
