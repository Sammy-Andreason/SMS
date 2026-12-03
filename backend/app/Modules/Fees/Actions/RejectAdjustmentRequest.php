<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions;

use App\Modules\Fees\Actions\Concerns\AdjustsCharges;
use App\Modules\Fees\AdjustmentKind;
use App\Modules\Fees\Models\FeeAdjustmentRequest;
use App\Platform\Approvals\ApprovalDecision;
use App\Platform\Approvals\ApprovalGuard;
use App\Platform\Audit\AuditWriter;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Tenancy\CurrentSchool;

/**
 * Rejects a request waiting to cancel or write off a charge, with a reason (design 6.3): by a holder of its kind's
 * approve permission who is not its maker (D34, ApprovalGuard). Nothing touches the charge. Refused unless it still
 * waits (`decision`, `fees.adjustment.not_submitted`). Under the same locks as an approval (Concerns\AdjustsCharges).
 * Writes `fees.writeoff.rejected` for a write-off and `fees.cancellation.rejected` for a cancellation (design 6.4),
 * beside Auditable's `fees.adjustment_request.rejected`.
 */
final readonly class RejectAdjustmentRequest
{
    use AdjustsCharges;

    public const string WRITEOFF_AUDIT = 'fees.writeoff.rejected';

    public const string CANCELLATION_AUDIT = 'fees.cancellation.rejected';

    public function __construct(private CurrentSchool $current, private ApprovalGuard $guard, private AuditWriter $audit) {}

    public function handle(FeeAdjustmentRequest $request, ?string $reason): FeeAdjustmentRequest
    {
        $this->current->require();
        $reason = FieldInput::requiredText($reason, new FieldError('reason', 'fees.adjustment.decision_reason_required'));

        return Transactions::run(function () use ($request, $reason): FeeAdjustmentRequest {
            $locked = self::decide($this->guard, $request, ApprovalDecision::Rejected, $reason);
            $this->audit->record($locked->kind === AdjustmentKind::WriteOff ? self::WRITEOFF_AUDIT : self::CANCELLATION_AUDIT, $locked->charge, after: ['amount' => $locked->amount->chhetrum, 'request_id' => $locked->id], reason: $reason);

            return $locked;
        });
    }
}
