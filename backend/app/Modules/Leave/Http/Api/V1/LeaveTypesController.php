<?php

declare(strict_types=1);

namespace App\Modules\Leave\Http\Api\V1;

use App\Modules\Leave\Http\Api\V1\Resources\LeaveTypeResource;
use App\Modules\Leave\LeavePermission;
use App\Modules\Leave\Models\LeaveType;
use App\Platform\Authorization\AccessContext;
use App\Platform\Http\Problem;
use App\Platform\Http\ProblemCodes;
use App\Platform\Tenancy\Models\School;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/** The leave types a staff member may ask for (plan L4). */
#[Group('Staff leave')]
final class LeaveTypesController
{
    /**
     * Leave types.
     *
     * Every leave type in use, in the school's order: an archived one is not offered.
     *
     * @param  School  $school  bound by the route (the tenant middleware has already made it current)
     *
     * @throws Problem 403 leave.not_staff
     */
    public function index(School $school): AnonymousResourceCollection
    {
        AccessContext::require(LeavePermission::REQUEST_CREATE)->staffId ?? throw new Problem(403, ProblemCodes::LEAVE_NOT_STAFF);

        return LeaveTypeResource::collection(LeaveType::query()->whereNull('archived_at')->orderBy('position')->orderBy('name')->get());
    }
}
