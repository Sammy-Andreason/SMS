<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions;

use App\Modules\Fees\Actions\Concerns\HandlesDepositReleases;
use App\Modules\Fees\Actions\Concerns\RecordsDecision;
use App\Modules\Fees\DepositReleaseStatus;
use App\Modules\Fees\Models\FeeDepositRelease;
use App\Platform\Approvals\ApprovalDecision;
use App\Platform\Approvals\ApprovalGuard;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Tenancy\CurrentSchool;

/**
 * Rejects a release of a security deposit still waiting, with a reason (pilot plan B2.4b): by a holder of
 * fees.deposit.approve who is not its maker (D34, ApprovalGuard, asked first). Refused unless it still waits
 * (`decision`, `fees.deposit.release.not_requested`), then without a reason (`reason`,
 * `fees.deposit.release.reject_reason_required`). Nothing posts; the parts it held are free again. Auditable writes
 * `fees.deposit_release.rejected` with the reason. Locks: Concerns\HandlesDepositReleases::waitingRelease().
 */
final readonly class RejectDepositRelease
{
    use HandlesDepositReleases;
    use RecordsDecision;

    public function __construct(private CurrentSchool $current, private ApprovalGuard $guard) {}

    public function handle(FeeDepositRelease $release, ?string $reason): FeeDepositRelease
    {
        $this->current->require();

        return Transactions::run(function () use ($release, $reason): FeeDepositRelease {
            $locked = self::waitingRelease($this->guard, $release);
            $reason = FieldInput::requiredText($reason, new FieldError('reason', 'fees.deposit.release.reject_reason_required'));
            self::recordDecision($this->guard, $locked, ApprovalDecision::Rejected, ['status' => DepositReleaseStatus::Rejected], $reason);
            $release->setRawAttributes($locked->getAttributes(), true);

            return $locked;
        });
    }
}
