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
 * A month closed or reopened, the one way (ClosePeriod, ReopenPeriod), inside the caller's transaction: lock() re-reads
 * the period FOR UPDATE (a posting holds it FOR SHARE, B4, so it commits first or is refused after) and decides on that
 * row; the caller runs what must follow the lock (the close's checklist, the reopen's order rule), so nothing slips in
 * between; record() moves it and writes a ledger_period_events row at the same instant, with the warnings closed over.
 * The model's audit event is named for the move (`ledger.period.closed` / `.reopened`) and carries the reason given. It
 * takes no number. apply() is the two in one transaction with nothing between: tests that close a month only as setup
 * call it (Tests\Support\Periods), past the checklist.
 */
final readonly class PeriodTransition
{
    public static function apply(FiscalPeriod $period, PeriodAction $action, string $userId, ?string $reason = null): FiscalPeriod
    {
        return Transactions::run(fn (): FiscalPeriod => self::record(self::lock($period, $action), $action, $userId, $reason));
    }

    /**
     * $period re-read FOR UPDATE; refused when it is already where $action would move it
     * (`period|ledger.period.already_closed`, `period|ledger.period.not_closed`). Call inside a transaction.
     */
    public static function lock(FiscalPeriod $period, PeriodAction $action): FiscalPeriod
    {
        $closing = $action === PeriodAction::Closed;
        $locked = FiscalPeriod::query()->lockForUpdate()->findOrFail($period->id);
        if (($locked->status === PeriodStatus::Closed) === $closing) {
            throw $closing ? new FieldError('period', 'ledger.period.already_closed') : new FieldError('period', 'ledger.period.not_closed');
        }

        return $locked;
    }

    /**
     * $locked (from lock()) moved by $action, its event row written with $overrides (check name => reason), and its
     * audit event given $reason.
     *
     * @param  array<string, string>  $overrides
     */
    public static function record(FiscalPeriod $locked, PeriodAction $action, string $userId, ?string $reason, array $overrides = []): FiscalPeriod
    {
        $closing = $action === PeriodAction::Closed;
        $now = now();
        $locked->status = $closing ? PeriodStatus::Closed : PeriodStatus::Open;
        $locked->closed_at = $closing ? $now : null;
        $locked->closed_by_user_id = $closing ? $userId : null;
        $locked->withAuditReason($reason)->save();

        (new LedgerPeriodEvent([
            'fiscal_period_id' => $locked->id, 'action' => $action, 'reason' => $closing ? null : $reason, 'by_user_id' => $userId, 'at' => $now,
            'overrides' => $overrides === [] ? null : $overrides,
        ]))->save();

        return $locked;
    }
}
