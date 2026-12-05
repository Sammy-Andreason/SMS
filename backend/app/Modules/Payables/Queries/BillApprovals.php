<?php

declare(strict_types=1);

namespace App\Modules\Payables\Queries;

use App\Modules\Payables\Models\Bill;
use App\Modules\Payables\PayablesPermission;
use App\Platform\Authorization\AccessContext;
use Illuminate\Database\Eloquent\Builder;

/**
 * The bills waiting for the signed-in user's decision (design 6.3; plan E2a): submitted above the approval limit and
 * never one they submitted (Bill::awaitingDecisionBy, the one rule), and none at all without payables.bill.approve. The
 * approvals screen lists them; E5's approvals inbox counts them.
 */
final class BillApprovals
{
    /** @return Builder<Bill> */
    public static function waiting(): Builder
    {
        $access = AccessContext::current();
        if ($access === null || ! AccessContext::currentCan(PayablesPermission::BILL_APPROVE)) {
            return Bill::query()->whereKey([]);
        }

        return Bill::query()->awaitingDecisionBy($access->userId);
    }

    /**
     * The ids of the bills waiting for $userId's decision, whatever they may decide, oldest bill date first.
     *
     * @return list<string>
     */
    public static function waitingFor(string $userId): array
    {
        return array_values(Bill::query()->awaitingDecisionBy($userId)->orderBy('bill_date')->orderBy('id')->get(['id'])->map(fn (Bill $bill): string => $bill->id)->all());
    }
}
