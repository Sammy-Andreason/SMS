<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions;

use App\Modules\Fees\Actions\Concerns\DecidesConcession;
use App\Modules\Fees\Models\FeeConcession;
use App\Platform\Approvals\ApprovalDecision;
use App\Platform\Approvals\ApprovalGuard;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Tenancy\CurrentSchool;

/**
 * Rejects a submitted concession, with a reason (design 6.3): as ApproveConcession, by a holder of
 * fees.concession.approve who is not its maker (ApprovalGuard). It never applies; a fresh proposal is a new
 * concession. Refused: a blank reason (`reason`, `fees.concession.decision_reason_required`); one not waiting
 * (`decision`, `fees.concession.not_submitted`). Auditable writes `fees.concession.rejected`, with the reason.
 */
final readonly class RejectConcession
{
    use DecidesConcession;

    public function __construct(private CurrentSchool $current, private ApprovalGuard $guard) {}

    public function handle(FeeConcession $concession, ?string $reason): FeeConcession
    {
        $this->current->require();
        $reason = FieldInput::requiredText($reason, new FieldError('reason', 'fees.concession.decision_reason_required'));

        return Transactions::run(fn (): FeeConcession => self::decide($this->guard, $concession, ApprovalDecision::Rejected, $reason));
    }
}
