<?php

declare(strict_types=1);

namespace App\Modules\Fees\Support;

use App\Modules\Fees\FeesPermission;
use App\Platform\Authorization\AccessContext;
use App\Platform\Ui\Contracts\NavCondition;

/**
 * When "Deposit releases" shows in the menu (final review C, C6): for one who records deposits but may not open
 * Refunds and write-offs, whose Deposit releases tab is the way there for everyone else.
 */
final readonly class DepositReleasesNavShown implements NavCondition
{
    public function shows(): bool
    {
        return ! AccessContext::currentCan(FeesPermission::REFUND_REQUEST);
    }
}
