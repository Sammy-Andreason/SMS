<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Actions;

use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\Models\LedgerPeriodEvent;
use App\Modules\Ledger\PeriodAction;
use App\Modules\Ledger\PeriodStatus;
use App\Platform\Audit\AuditReason;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Reopens a closed month (design 3.12), minimal (plan N10). Needs `ledger.period.reopen` (the principal, D33) on
 * the request's own access, and a reason (`reason`, `ledger.period.reason_required`). In one transaction it locks
 * the period FOR UPDATE and decides on the locked row (an open month: `period`, `ledger.period.not_closed`); sets
 * it open, clearing who closed it and when (the history stays in ledger_period_events); writes a
 * ledger_period_events row with the reason; and Auditable writes `ledger.period.reopened` with the reason.
 */
final readonly class ReopenPeriod
{
    public const string PERMISSION = 'ledger.period.reopen';

    public function handle(FiscalPeriod $period, string $reason): void
    {
        $access = AccessContext::current();
        if ($access === null || ! AccessContext::currentCan(self::PERMISSION)) {
            throw new AuthorizationException;
        }

        $reason = AuditReason::normalise($reason) ?? throw new FieldError('reason', 'ledger.period.reason_required');

        Transactions::run(function () use ($period, $access, $reason): void {
            $locked = FiscalPeriod::query()->lockForUpdate()->findOrFail($period->id);

            if ($locked->status !== PeriodStatus::Closed) {
                throw new FieldError('period', 'ledger.period.not_closed');
            }

            $locked->status = PeriodStatus::Open;
            $locked->closed_at = null;
            $locked->closed_by_user_id = null;
            $locked->withAuditReason($reason)->save();

            (new LedgerPeriodEvent(['fiscal_period_id' => $locked->id, 'action' => PeriodAction::Reopened, 'reason' => $reason, 'by_user_id' => $access->userId, 'at' => now()]))->save();

            $period->setRawAttributes($locked->getAttributes(), sync: true);
        });
    }
}
