<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Contracts;

use Carbon\CarbonImmutable;

/**
 * A module's items for a month's close checklist (design 3.12), such as Fees' "this month's dues are generated".
 * Implementations are tagged `ledger.close_checks` (TAG) in their module's provider; the close (G4) asks every one.
 * Defined now so Fees can register its check in C5b.
 */
interface CloseChecks
{
    public const string TAG = 'ledger.close_checks';

    /**
     * The checks for the month that starts on $month (a month's first day, in the current school).
     *
     * @return list<CloseCheckResult>
     */
    public function forMonth(CarbonImmutable $month): array;
}
