<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Actions;

use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\Models\LedgerPeriodEvent;
use App\Modules\Ledger\PeriodAction;
use App\Modules\Ledger\PeriodStatus;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Closes a month (design 3.12), minimal (plan N10): no checklist, no order rule, no screen; G4 adds those. Needs
 * `ledger.period.close` on the request's own access (a job or the console is refused). In one transaction it
 * locks the period FOR UPDATE, so a posting holding it FOR SHARE (B4) commits first or is refused after; decides on
 * the locked row (an already closed month: `period`, `ledger.period.already_closed`); sets it closed with who and
 * when; writes a ledger_period_events row at the same instant; and Auditable writes `ledger.period.closed`.
 *
 * Lock order (design 5.5): the period is the only row it locks, and it takes no document number.
 */
final readonly class ClosePeriod
{
    public const string PERMISSION = 'ledger.period.close';

    public function handle(FiscalPeriod $period): void
    {
        $access = AccessContext::current();
        if ($access === null || ! AccessContext::currentCan(self::PERMISSION)) {
            throw new AuthorizationException;
        }

        Transactions::run(function () use ($period, $access): void {
            $locked = FiscalPeriod::query()->lockForUpdate()->findOrFail($period->id);

            if ($locked->status === PeriodStatus::Closed) {
                throw new FieldError('period', 'ledger.period.already_closed');
            }

            $now = now();
            $locked->status = PeriodStatus::Closed;
            $locked->closed_at = $now;
            $locked->closed_by_user_id = $access->userId;
            $locked->save();

            (new LedgerPeriodEvent(['fiscal_period_id' => $locked->id, 'action' => PeriodAction::Closed, 'by_user_id' => $access->userId, 'at' => $now]))->save();

            $period->setRawAttributes($locked->getAttributes(), sync: true);
        });
    }
}
