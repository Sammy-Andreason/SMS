<?php

declare(strict_types=1);

namespace App\Modules\Leave\Actions;

use App\Modules\Leave\LeavePermission;
use App\Modules\Leave\Models\LeaveType;
use App\Platform\Authorization\AccessContext;
use App\Platform\Tenancy\CurrentSchool;

/** Brings an archived leave type back: offered for requests and grants again. Audited, with $reason. Needs leave.types.manage. */
final readonly class RestoreLeaveType
{
    public function __construct(private CurrentSchool $current) {}

    public function handle(LeaveType $type, ?string $reason = null): LeaveType
    {
        $this->current->require();
        AccessContext::require(LeavePermission::TYPES_MANAGE);

        $type->fill(['archived_at' => null])->withAuditReason($reason)->save();

        return $type;
    }
}
