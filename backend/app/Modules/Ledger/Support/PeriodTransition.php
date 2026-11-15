<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Support;

use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\Models\LedgerPeriodEvent;
use App\Modules\Ledger\PeriodAction;
use App\Modules\Ledger\PeriodStatus;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;

/**
 * A month closed or reopened, the one way (ClosePeriod, ReopenPeriod): in one transaction, the period re-read and
 * locked FOR UPDATE (a posting holds it FOR SHARE, B4, so it commits first or is refused after), decided on that
 * row, moved, and a ledger_period_events row written at the same instant. The model's audit event is named for the
 * move (`ledger.period.closed` / `.reopened`) and carries $reason. The period's only lock; it takes no number.
 */
final readonly class PeriodTransition
{
    public static function apply(FiscalPeriod $period, PeriodAction $action, string $userId, ?string $reason = null): FiscalPeriod
    {
        $closing = $action === PeriodAction::Closed;

        return Transactions::run(function () use ($period, $action, $closing, $userId, $reason): FiscalPeriod {
            $locked = FiscalPeriod::query()->lockForUpdate()->findOrFail($period->id);

            if (($locked->status === PeriodStatus::Closed) === $closing) {
                throw $closing ? new FieldError('period', 'ledger.period.already_closed') : new FieldError('period', 'ledger.period.not_closed');
            }

            $now = now();
            $locked->status = $closing ? PeriodStatus::Closed : PeriodStatus::Open;
            $locked->closed_at = $closing ? $now : null;
            $locked->closed_by_user_id = $closing ? $userId : null;
            $locked->withAuditReason($reason)->save();

            (new LedgerPeriodEvent(['fiscal_period_id' => $locked->id, 'action' => $action, 'reason' => $reason, 'by_user_id' => $userId, 'at' => $now]))->save();

            return $locked;
        });
    }
}
