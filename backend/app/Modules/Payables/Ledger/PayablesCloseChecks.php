<?php

declare(strict_types=1);

namespace App\Modules\Payables\Ledger;

use App\Modules\Ledger\Contracts\CloseCheckResult;
use App\Modules\Ledger\Contracts\CloseChecks;
use App\Modules\Payables\BillStatus;
use App\Modules\Payables\Models\Bill;
use Carbon\CarbonImmutable;

/**
 * Payables' item of a month's close checklist (tagged `ledger.close_checks`; design 3.12; plan E2b), named
 * `payables.bills_waiting`: no bill dated in the month is still a draft or waiting for the principal. A warning, not a
 * block: such a bill posts when it is approved, on today's date if its month is closed by then (ruling 5), so the
 * month's expenses may be short of its bills.
 */
final readonly class PayablesCloseChecks implements CloseChecks
{
    public const string NAME = 'payables.bills_waiting';

    public function forMonth(CarbonImmutable $month): array
    {
        $waiting = Bill::query()
            ->whereIn('status', [BillStatus::Draft, BillStatus::Submitted])
            ->whereBetween('bill_date', [$month->startOfMonth()->toDateString(), $month->endOfMonth()->toDateString()])
            ->count();

        return [new CloseCheckResult(self::NAME, $waiting === 0, false, $waiting === 0 ? null : trans_choice('payables.close.bills_waiting', $waiting, ['count' => $waiting]))];
    }
}
