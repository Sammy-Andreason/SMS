<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions;

use App\Modules\Fees\Actions\Concerns\DecidesConcession;
use App\Modules\Fees\Models\FeeConcession;
use App\Platform\Approvals\ApprovalDecision;
use App\Platform\Approvals\ApprovalGuard;
use App\Platform\Database\Transactions;
use App\Platform\Tenancy\CurrentSchool;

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

        return Transactions::run(fn (): FeeConcession => self::decide($this->guard, $concession, ApprovalDecision::Approved));
    }
}
