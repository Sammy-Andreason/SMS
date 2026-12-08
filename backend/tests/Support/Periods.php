<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Modules\Ledger\Actions\ClosePeriod;
use App\Modules\Ledger\Actions\ReopenPeriod;
use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\PeriodAction;
use App\Modules\Ledger\Support\PeriodTransition;
use App\Platform\Authorization\AccessContext;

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
        return PeriodTransition::apply($period, PeriodAction::Closed, AccessContext::require(ClosePeriod::PERMISSION)->userId);
    }

    public static function reopen(FiscalPeriod $period, string $reason = 'A late entry'): FiscalPeriod
    {
        return PeriodTransition::apply($period, PeriodAction::Reopened, AccessContext::require(ReopenPeriod::PERMISSION)->userId, $reason);
    }
}
