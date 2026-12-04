<?php

declare(strict_types=1);

namespace App\Modules\Ledger;

/** The Ledger's permissions that its Actions, screens and model rules name (module.php registers them; D33 grants). */
final class LedgerPermission
{
    /** Manual journals: write, submit, post and reverse them (the accountant's). */
    public const string JOURNAL_POST = 'ledger.journal.post';

    /**
     * A manual journal on a control account: approve it (its approval is the override), and reverse it (the
     * principal's). Also decides every manual journal while the school wants approval (D42).
     */
    public const string CONTROL_OVERRIDE = 'ledger.control.override';
}
