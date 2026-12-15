<?php

declare(strict_types=1);

namespace App\Modules\Payables\Queries;

use App\Modules\Payables\PayablesPermission;
use App\Platform\Authorization\Contracts\RoleHolders;
use App\Platform\Authorization\SchoolRoles;

/**
 * Whether anyone in the current school could decide a bill above the principal's limit (pilot plan B1.2; spec 3.3,
 * R17): a role held by at least one staff member who is not archived grants payables.bill.approve_high. Read through
 * the Platform's RoleHolders (People's answer) and SchoolRoles, never People itself. BillLimitsGuard asks it before
 * the principal's limit is set.
 */
final readonly class HighApprovers
{
    public function __construct(private RoleHolders $holders, private SchoolRoles $roles) {}

    public function exist(): bool
    {
        $held = array_map(strval(...), array_keys($this->holders->activeCounts()));

        return in_array(PayablesPermission::BILL_APPROVE_HIGH, $this->roles->grantsOf($held)['permissions'], true);
    }
}
