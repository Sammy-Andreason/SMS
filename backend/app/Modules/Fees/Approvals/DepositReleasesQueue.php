<?php

declare(strict_types=1);

namespace App\Modules\Fees\Approvals;

use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Models\FeeDepositRelease;
use App\Modules\Fees\Queries\FeeApprovals;
use App\Platform\Approvals\ModuleQueue;

/**
 * The releases of security deposits waiting for the signed-in user's decision, in the approvals inbox (pilot plan
 * B2.4b): what the Fees approvals tab lists (FeeApprovals::depositReleases, never their own).
 */
final class DepositReleasesQueue extends ModuleQueue
{
    public const array MODELS = [FeeDepositRelease::class];

    protected const string KEY = 'fees.deposit_releases';

    protected const string PERMISSION = FeesPermission::DEPOSIT_APPROVE;

    protected const string ROUTE = 'fees.approvals.deposits';

    public function count(): int
    {
        return FeeApprovals::depositReleases()->count();
    }
}
