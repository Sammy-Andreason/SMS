<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Actions;

use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\PeriodAction;
use App\Modules\Ledger\Support\PeriodTransition;
use App\Platform\Authorization\AccessContext;

/**
 * Closes a month (design 3.12), minimal (plan N10: no checklist, order rule or screen until G4). Needs
 * `ledger.period.close` on the request's own access. Returns the period as closed.
 */
final readonly class ClosePeriod
{
    public const string PERMISSION = 'ledger.period.close';

    public function handle(FiscalPeriod $period): FiscalPeriod
    {
        return PeriodTransition::apply($period, PeriodAction::Closed, AccessContext::require(self::PERMISSION)->userId);
    }
}
