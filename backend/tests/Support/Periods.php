<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Modules\Ledger\Actions\ClosePeriod;
use App\Modules\Ledger\Actions\ReopenPeriod;
use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\PeriodAction;
use App\Modules\Ledger\Support\PeriodTransition;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;

/**
 * A month closed or reopened as a test's setup (plan G4): through PeriodTransition, the close's and the reopen's one
 * way of moving a month (its lock, its event row, its audit event), past the checklist and the order rules, so a test
 * about something else does not meet them. The signed-in user must hold the permission the Action would ask for.
 * MonthCloseTest tests the Actions themselves.
 */
final class Periods
{
    public static function close(FiscalPeriod $period): FiscalPeriod
    {
        return self::move($period, PeriodAction::Closed, AccessContext::require(ClosePeriod::PERMISSION)->userId, null);
    }

    public static function reopen(FiscalPeriod $period, string $reason = 'A late entry'): FiscalPeriod
    {
        return self::move($period, PeriodAction::Reopened, AccessContext::require(ReopenPeriod::PERMISSION)->userId, $reason);
    }

    /** PeriodTransition's lock and record in one transaction, with nothing between (no checklist, no order rule). */
    private static function move(FiscalPeriod $period, PeriodAction $action, string $userId, ?string $reason): FiscalPeriod
    {
        return Transactions::run(fn (): FiscalPeriod => PeriodTransition::record(PeriodTransition::lock($period, $action), $action, $userId, $reason));
    }
}
