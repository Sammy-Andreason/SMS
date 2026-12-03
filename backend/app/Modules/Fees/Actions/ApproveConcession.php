<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions;

use App\Modules\Fees\Actions\Concerns\DecidesConcession;
use App\Modules\Fees\ConcessionStatus;
use App\Modules\Fees\Models\FeeConcession;
use App\Platform\Approvals\ApprovalDecision;
use App\Platform\Approvals\ApprovalGuard;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Support\Facades\Auth;

/**
 * Approves a submitted concession (design 6.3, D11): by a holder of fees.concession.approve who is not its maker,
 * even one holding both roles (D34, ApprovalGuard: `decision`, `approvals.refused.*`). From then on each charge of its
 * head made for a month it is in force for carries it (dues generation, D13); a charge already issued is never
 * changed. Refused unless it is waiting (`decision`, `fees.concession.not_submitted`). In one transaction under its
 * locks (Concerns\DecidesConcession). Auditable writes `fees.concession.approved`.
 */
final readonly class ApproveConcession
{
    use DecidesConcession;

    public function __construct(private CurrentSchool $current, private ApprovalGuard $guard) {}

    public function handle(FeeConcession $concession): FeeConcession
    {
        $this->current->require();

        return Transactions::run(function () use ($concession): FeeConcession {
            $locked = self::lockConcession($concession, ConcessionStatus::Submitted, new FieldError('decision', 'fees.concession.not_submitted'));
            $this->guard->assertMayDecide($locked);

            $locked->forceFill([
                'decided_by_user_id' => Auth::id(),
                'decided_at' => now(),
                'decision' => ApprovalDecision::Approved,
                'status' => ConcessionStatus::Approved,
            ])->save();

            return $locked;
        });
    }
}
