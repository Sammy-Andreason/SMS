<?php

declare(strict_types=1);

namespace App\Modules\Fees\Approvals;

use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Models\FeeConcession;
use App\Modules\Fees\Queries\FeeApprovals;
use App\Platform\Approvals\ModuleQueue;

/**
 * The concessions waiting for the signed-in user's decision, in the approvals inbox (plan M5, E5): what the Fees
 * approvals tab lists (FeeApprovals::concessions, never their own).
 */
final class ConcessionsQueue extends ModuleQueue
{
    public const array MODELS = [FeeConcession::class];

    protected const string KEY = 'fees.concessions';

    protected const string PERMISSION = FeesPermission::CONCESSION_APPROVE;

    protected const string ROUTE = 'fees.approvals';

    public function count(): int
    {
        return FeeApprovals::concessions()->count();
    }
}
