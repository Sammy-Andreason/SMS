<?php

declare(strict_types=1);

namespace App\Modules\Payables\Actions;

use App\Modules\Payables\Actions\Concerns\LocksBills;
use App\Modules\Payables\Models\Bill;
use App\Modules\Payables\PayablesPermission;
use App\Platform\Approvals\ApprovalRefused;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\CurrentSchool;

/**
 * Confirms an opening bill (phase E review I1, the ruling: build the control): one recorded above the school's
 * approval limit, or by the user who last changed it (RecordOpeningBill sets `confirmation_required`), is posted at
 * once but not paid until a holder of its tier's permission (payables.bill.approve, or payables.bill.approve_high for a
 * high one: pilot plan B1.1) who is none of its makers (Bill::makers(): its recorder) confirms that the school owed it. Confirming posts nothing and changes no figure: the opening check and the supplier
 * tie read the bill as they did. Auditable writes `payables.bill.updated` with who confirmed it.
 *
 * Refused: without either tier's permission (AuthorizationException); without the bill's own tier's, asked under its
 * lock (`decision|approvals.refused.permission`); by one of its makers
 * (`decision|approvals.refused.maker`, D34); a bill that is not an opening bill waiting to be confirmed (not one,
 * one that needs none, one confirmed already or voided: `form|payables.opening.not_awaiting_confirmation`).
 *
 * Locks (plan lock order, Concerns\LocksBills): the supplier FOR UPDATE (so no payment of theirs is recorded
 * meanwhile), then the bill FOR UPDATE.
 */
final readonly class ConfirmOpeningBill
{
    use LocksBills;

    public function __construct(private CurrentSchool $current) {}

    public function handle(Bill $bill): Bill
    {
        $access = AccessContext::requireAny(PayablesPermission::BILL_APPROVE, PayablesPermission::BILL_APPROVE_HIGH);
        $userId = $access->userId;
        $this->current->require();

        return Transactions::run(function () use ($bill, $access, $userId): Bill {
            $locked = self::lockBill($bill);
            if (! $locked->awaitsConfirmation()) {
                throw new FieldError('form', 'payables.opening.not_awaiting_confirmation');
            }
            if (! $access->can($locked->approval_tier->permission())) {
                throw new ApprovalRefused(ApprovalRefused::PERMISSION);
            }
            if (in_array($userId, $locked->makers(), true)) {
                throw new ApprovalRefused(ApprovalRefused::MAKER);
            }

            $locked->forceFill(['confirmed_by_user_id' => $userId, 'confirmed_at' => now()])->save();
            self::sync($bill, $locked);

            return $locked;
        });
    }
}
