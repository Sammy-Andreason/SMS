<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Actions;

use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\PeriodAction;
use App\Modules\Ledger\Queries\PeriodQueries;
use App\Modules\Ledger\Support\PeriodTransition;
use App\Platform\Audit\AuditReason;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;

/**
 * Reopens a closed month (design 3.12; plan G4, M13; D43). Needs `ledger.period.reopen` (the principal, D33) on the
 * request's own access, and a reason (`reason|ledger.period.reason_required`), kept on the event row and the audit
 * event. Months reopen in reverse order only: after the month is locked FOR UPDATE (PeriodTransition::lock()), a closed month
 * after it refuses (`form|ledger.reopen.not_latest`), read then, so a close of the next month either committed first
 * (and refuses this) or waits on this month's lock and then finds it open. An open month is refused
 * (`period|ledger.period.not_closed`). Returns the period as open.
 */
final readonly class ReopenPeriod
{
    public const string PERMISSION = 'ledger.period.reopen';

    public function handle(FiscalPeriod $period, string $reason): FiscalPeriod
    {
        $access = AccessContext::require(self::PERMISSION);
        $reason = AuditReason::normalise($reason) ?? throw new FieldError('reason', 'ledger.period.reason_required');

        return Transactions::run(function () use ($period, $access, $reason): FiscalPeriod {
            $locked = PeriodTransition::lock($period, PeriodAction::Reopened);
            if (PeriodQueries::laterClosed($locked)) {
                throw new FieldError('form', 'ledger.reopen.not_latest');
            }

            return PeriodTransition::record($locked, PeriodAction::Reopened, $access->userId, $reason);
        });
    }
}
