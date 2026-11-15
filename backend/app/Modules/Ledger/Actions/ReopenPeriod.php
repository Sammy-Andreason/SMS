<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Actions;

use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\PeriodAction;
use App\Modules\Ledger\Support\PeriodTransition;
use App\Platform\Audit\AuditReason;
use App\Platform\Authorization\AccessContext;
use App\Platform\Http\FieldError;

/**
 * Reopens a closed month (design 3.12), minimal (plan N10). Needs `ledger.period.reopen` (the principal, D33) on
 * the request's own access, and a reason, kept on the event row and the audit event. Returns the period as open.
 */
final readonly class ReopenPeriod
{
    public const string PERMISSION = 'ledger.period.reopen';

    public function handle(FiscalPeriod $period, string $reason): FiscalPeriod
    {
        $access = AccessContext::require(self::PERMISSION);
        $reason = AuditReason::normalise($reason) ?? throw new FieldError('reason', 'ledger.period.reason_required');

        return PeriodTransition::apply($period, PeriodAction::Reopened, $access->userId, $reason);
    }
}
