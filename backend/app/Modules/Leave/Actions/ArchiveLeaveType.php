<?php

declare(strict_types=1);

namespace App\Modules\Leave\Actions;

use App\Modules\Leave\LeavePermission;
use App\Modules\Leave\Models\LeaveType;
use App\Platform\Authorization\AccessContext;
use App\Platform\Tenancy\CurrentSchool;

/**
 * Archives a leave type (never deletes it), keeping the first date it was archived: it takes no new request and
 * gets no new grant; its balances stay. Audited, with $reason. Needs leave.types.manage.
 */
final readonly class ArchiveLeaveType
{
    public function __construct(private CurrentSchool $current) {}

    public function handle(LeaveType $type, ?string $reason = null): LeaveType
    {
        $this->current->require();
        AccessContext::require(LeavePermission::TYPES_MANAGE);

        $type->fill(['archived_at' => $type->archived_at ?? now()])->withAuditReason($reason)->save();

        return $type;
    }
}
