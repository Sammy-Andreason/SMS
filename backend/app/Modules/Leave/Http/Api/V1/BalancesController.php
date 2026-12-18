<?php

declare(strict_types=1);

namespace App\Modules\Leave\Http\Api\V1;

use App\Modules\Leave\Http\Api\V1\Resources\BalanceResource;
use App\Modules\Leave\LeavePermission;
use App\Modules\Leave\Queries\LeaveBalances;
use App\Modules\Leave\Queries\LeavePolicies;
use App\Modules\Leave\Support\LeaveYear;
use App\Platform\Authorization\AccessContext;
use App\Platform\Http\Problem;
use App\Platform\Http\ProblemCodes;
use App\Platform\Tenancy\Models\School;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The signed-in staff member's own leave balances (plan L4). */
#[Group('Staff leave')]
final class BalancesController
{
    /**
     * My leave balances.
     *
     * Each leave type's days in leave year `year` (this leave year when left out), named by the calendar year it
     * starts in, with its first and last day. Every number is a multiple of 0.5: `balance` is what was granted, carried
     * in and adjusted, less what was carried out, taken and lapsed; `available` is the balance less the days of waiting
     * requests. `opened` is false until that year's days are granted.
     *
     * @param  School  $school  bound by the route (the tenant middleware has already made it current)
     *
     * @response array{data: array{year: int, from: string, to: string, types: list<array{type_id: string, type_name: string, is_paid: bool, counting: 'school_days'|'calendar_days', year: int, granted: float, carried_forward: float, carried_out: float, adjusted: float, taken: float, lapsed: float, balance: float, waiting: float, available: float, opened: bool}>}}
     *
     * @throws Problem 403 leave.not_staff
     * @throws Problem 422 validation.failed
     */
    #[QueryParameter('year', 'The leave year, by the calendar year it starts in (this leave year when left out).', type: 'int')]
    public function index(School $school, Request $request, LeaveBalances $balances, LeavePolicies $policies): JsonResponse
    {
        $staffId = AccessContext::require(LeavePermission::REQUEST_CREATE)->staffId ?? throw new Problem(403, ProblemCodes::LEAVE_NOT_STAFF);
        $request->validate(['year' => ['sometimes', 'integer', 'between:2000,2999']]);

        $year = $request->filled('year') ? $request->integer('year') : $policies->currentYear();
        $startMonth = $policies->startMonth();

        return new JsonResponse(['data' => [
            'year' => $year,
            'from' => LeaveYear::start($year, $startMonth)->toDateString(),
            'to' => LeaveYear::end($year, $startMonth)->toDateString(),
            'types' => BalanceResource::collection($balances->for($staffId, $year))->resolve($request),
        ]]);
    }
}
