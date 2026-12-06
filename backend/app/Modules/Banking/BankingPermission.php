<?php

declare(strict_types=1);

namespace App\Modules\Banking;

/** The Banking permissions (module.php registers them, design 6.1, D33). */
final class BankingPermission
{
    /** The bank accounts' details and the start page that switches Banking on: the accountant's. */
    public const string ACCOUNT = 'banking.account.manage';

    /** Recording transfers and bank adjustments: the accountant's. */
    public const string TRANSFER = 'banking.transfer.create';

    /**
     * Voiding a transfer or a bank adjustment after the school day it was recorded (D20, as a fee payment): the
     * principal's. On that day the recorder voids with TRANSFER.
     */
    public const string VOID = 'banking.transfer.void';

    /** Importing bank statements (F2): the accountant's. */
    public const string STATEMENT = 'banking.statement.import';

    /** Reconciling a bank account (F3): the accountant's. */
    public const string RECONCILE = 'banking.reconcile';

    /** The banking lists and reports: the accountant's, the principal's, the school admin's and support's. */
    public const string REPORT_VIEW = 'banking.report.view';
}
