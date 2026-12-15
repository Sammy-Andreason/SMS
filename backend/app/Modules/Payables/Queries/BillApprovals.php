<?php

declare(strict_types=1);

namespace App\Modules\Payables\Queries;

use App\Modules\Payables\BillApprovalTier;
use App\Modules\Payables\BillStatus;
use App\Modules\Payables\Models\Bill;
use App\Platform\Authorization\AccessContext;
use Illuminate\Database\Eloquent\Builder;

/**
 * The bills waiting for the signed-in user's decision (design 6.3; plan E2a): submitted above the approval limit and
 * never one they made (Bill::awaitingDecisionBy, the one rule), and only of the tiers whose permission they hold
 * (payables.bill.approve for a standard bill, payables.bill.approve_high for a high one: pilot plan B1.1), so none at
 * all with neither. The approvals screens list them; the approvals inbox counts them.
 */
final class BillApprovals
{
    /**
     * Those of the tiers the signed-in user may decide, narrowed to $only when it is given.
     *
     * @return Builder<Bill>
     */
    public static function waiting(?BillApprovalTier $only = null): Builder
    {
        $access = AccessContext::current();
        if ($access === null) {
            return Bill::query()->whereKey([]);
        }
        $tiers = array_values(array_filter(BillApprovalTier::cases(), fn (BillApprovalTier $tier): bool => ($only === null || $tier === $only) && $access->can($tier->permission())));

        return Bill::query()->awaitingDecisionBy($access->userId, $tiers);
    }

    /**
     * The ids of the bills of $tiers waiting for $userId's decision, whatever they may decide, oldest bill date first.
     *
     * @param  list<BillApprovalTier>  $tiers
     * @return list<string>
     */
    public static function waitingFor(string $userId, array $tiers = [BillApprovalTier::Standard, BillApprovalTier::High]): array
    {
        return array_values(Bill::query()->awaitingDecisionBy($userId, $tiers)->orderBy('bill_date')->orderBy('id')->get(['id'])->map(fn (Bill $bill): string => $bill->id)->all());
    }

    /**
     * Whether any bill above the principal's limit waits for a decision in the current school: submitted, or an opening
     * bill waiting to be confirmed (as Bill::awaitingDecisionBy reads waiting), whoever made it. The bills list warns
     * on it while nobody live may decide such a bill (pilot plan B1.3).
     */
    public static function highWaiting(): bool
    {
        return Bill::query()->where('approval_tier', BillApprovalTier::High)
            ->where(fn (Builder $waiting) => $waiting->where('status', BillStatus::Submitted)
                ->orWhere(fn (Builder $opening) => $opening->where('status', BillStatus::Approved)->where('is_opening', true)
                    ->where('confirmation_required', true)->whereNull('confirmed_at')))
            ->exists();
    }
}
