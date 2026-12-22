<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions;

use App\Modules\Fees\Actions\Concerns\AdjustsCharges;
use App\Modules\Fees\AdjustmentKind;
use App\Modules\Fees\Calculation\CancellationPlan;
use App\Modules\Fees\Calculation\CancellationStep;
use App\Modules\Fees\CancellationStepKind;
use App\Modules\Fees\Models\FeeAdjustmentRequest;
use App\Modules\Fees\Queries\ChargeFactsReader;
use App\Modules\Fees\Queries\LeaverCharges;
use App\Modules\People\Models\Enrolment;
use App\Platform\Approvals\ApprovalDecision;
use App\Platform\Approvals\ApprovalGuard;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;

/**
 * Approves a request waiting to cancel or write off a charge (design 6.3, D26): by a holder of its kind's approve
 * permission (fees.cancellation.approve or fees.writeoff.approve) who is not its maker, even one holding both roles
 * (D34, ApprovalGuard, Concerns\AdjustsCharges::decide()). Refused unless it still waits (`decision`,
 * `fees.adjustment.not_submitted`): a second approval applies nothing.
 *
 * The request's amount is what was decided, and exactly that is applied; the steps around it are worked out again
 * from the charge as it is now, since a payment may have arrived after the request:
 * - a cancellation by CancellationPlan::forRequest() and CancelCharge::apply() (releases, the concessions reversed
 *   and written again, P4, the money put back), refused as stale (`decision`, `fees.adjustment.stale`) when it no
 *   longer fits the charge (its gross no longer open, or the charge part cancelled since a by-month request), or when a
 *   leaver's settlement would now release money paid since it was asked for (D22; C11 fix round 1); the settlement's
 *   mark (`leaving_from`, and `leaving_to` for a returned student's months away, C11 M6) goes onto the adjustment; `fees.charge.cancelled`;
 * - a write-off by WriteOffCharge (stale when more than is owed now); `fees.writeoff.approved`.
 *
 * Lock order (design 5.5): the student FOR KEY SHARE, the student's fee enrolments FOR UPDATE, the request FOR UPDATE,
 * then the payments released and today's month (CancelCharge::apply), or today's month (WriteOffCharge).
 */
final readonly class ApproveAdjustmentRequest
{
    use AdjustsCharges;

    public function __construct(private CurrentSchool $current, private ApprovalGuard $guard, private CancelCharge $cancel, private WriteOffCharge $writeOff) {}

    public function handle(FeeAdjustmentRequest $request): FeeAdjustmentRequest
    {
        $this->current->require();

        return Transactions::run(function () use ($request): FeeAdjustmentRequest {
            $locked = self::decide($this->guard, $request, ApprovalDecision::Approved);
            $userId = (string) Auth::id();
            if ($locked->kind === AdjustmentKind::WriteOff) {
                $this->writeOff->apply($locked, $userId);

                return $locked;
            }

            // A leaver's settlement by amount writes its concessions again by share, as it was worked out (C11 fix round 1).
            $settlement = $locked->leaving_from;
            // Asked for a leaving day the student neither left on nor is leaving on (one recorded in advance, then
            // changed or cancelled): stale, as the months would be cancelled for a leaving that did not happen.
            if ($settlement !== null && $locked->leaving_to === null && $locked->left_on !== null
                && ! LeaverCharges::leftOrLeavingOn(Enrolment::query()->findOrFail($locked->charge->enrolment_id), $locked->left_on)) {
                throw new FieldError('decision', 'fees.adjustment.stale');
            }
            try {
                $steps = CancellationPlan::forRequest(ChargeFactsReader::facts($locked->charge), $locked->amount, $locked->months_from, byShare: $settlement !== null && $locked->months_from === null);
            } catch (InvalidArgumentException) {
                throw new FieldError('decision', 'fees.adjustment.stale');
            }
            // A leaver's months paid are not refunded (D22): a settlement that would now release money paid since it was
            // asked for is stale; the principal rejects it and the leaver is settled again (review I2, its second step).
            if ($settlement !== null && array_filter($steps, fn (CancellationStep $step): bool => $step->kind === CancellationStepKind::Release) !== []) {
                throw new FieldError('decision', 'fees.adjustment.stale');
            }
            $this->cancel->apply($locked->charge, $steps, $locked->reason, $userId, null, $locked, $locked->months_from, match (true) {
                $settlement === null => null,
                $locked->leaving_to === null => [$settlement],
                default => [$settlement, $locked->leaving_to],
            }, $locked->left_on);

            return $locked;
        });
    }
}
