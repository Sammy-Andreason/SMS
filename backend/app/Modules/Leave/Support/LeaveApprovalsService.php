<?php

declare(strict_types=1);

namespace App\Modules\Leave\Support;

use App\Modules\Leave\Actions\ApproveLeave;
use App\Modules\Leave\Actions\RejectLeave;
use App\Modules\Leave\Contracts\LeaveApprovals;
use App\Modules\Leave\Contracts\LeaveRequestView;
use App\Modules\Leave\LeavePermission;
use App\Modules\Leave\LeaveRequestStatus;
use App\Modules\Leave\Models\LeaveRequest;
use App\Modules\Leave\Queries\LeaveApprovalsQuery;
use App\Modules\Leave\Queries\LeaveBalances;
use App\Modules\Leave\Queries\LeaveOverlaps;
use App\Platform\Authorization\AccessContext;
use App\Platform\Http\Problem;
use App\Platform\Http\ProblemCodes;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * Leave's LeaveApprovals (plan L5, N12): the lists from LeaveApprovalsQuery, the decision through ApproveLeave and
 * RejectLeave, and view(), the one place a request becomes a LeaveRequestView (the web page shows the same figures).
 */
final readonly class LeaveApprovalsService implements LeaveApprovals
{
    /** What view() reads of a request, loaded with it. */
    private const array RELATIONS = ['staff', 'type', 'decider'];

    public function __construct(
        private LeaveBalances $balances,
        private LeaveOverlaps $overlaps,
        private ApproveLeave $approve,
        private RejectLeave $reject,
    ) {}

    public function waiting(): array
    {
        $access = AccessContext::current();

        return $access === null ? [] : $this->views(LeaveApprovalsQuery::waiting($access));
    }

    public function decided(int $limit): array
    {
        $access = AccessContext::current();

        // A limit of 0 reads no rows either way, so `< 0` says the same (mutant ignored); a negative limit would read all.
        $none = $access === null || $limit < 1; // @pest-mutate-ignore: DecrementInteger

        return $none ? [] : $this->views(LeaveApprovalsQuery::decided($access)->limit($limit));
    }

    /** Null without leave.request.decide, as the lists are empty then (L5 review m3). */
    public function find(string $requestId): ?LeaveRequestView
    {
        if (! AccessContext::currentCan(LeavePermission::REQUEST_DECIDE)) {
            return null;
        }

        $request = self::request($requestId);

        return $request === null ? null : $this->view($request);
    }

    public function decide(string $requestId, bool $approve, ?string $note): LeaveRequestView
    {
        $request = self::request($requestId) ?? throw new Problem(404, ProblemCodes::RESOURCE_NOT_FOUND);

        if ($approve) {
            $this->approve->handle($request, $note);
        } else {
            $this->reject->handle($request, $note ?? '');
        }

        return $this->view($request->refresh());
    }

    public function queueKey(): string
    {
        return 'leave.requests';
    }

    /** $request as its decider reads it, with its type's balance in its leave year and who else is away then. */
    public function view(LeaveRequest $request): LeaveRequestView
    {
        $request->loadMissing(self::RELATIONS);
        $balance = $this->balances->one($request->staff_id, $request->leave_type_id, $request->leave_year);
        $waits = $request->status === LeaveRequestStatus::Waiting;
        $others = array_values(array_unique(array_column($this->overlaps->during($request->from_date, $request->to_date, $request->staff_id), 'name')));

        return new LeaveRequestView(
            id: $request->id,
            staffId: $request->staff_id,
            staffName: $request->staff->name,
            position: $request->staff->currentPosition()?->title,
            leaveTypeName: $request->type->name,
            firstDay: $request->from_date,
            lastDay: $request->to_date,
            halfDay: $request->half_day,
            days: LeaveDays::number($request->days),
            reason: $request->reason,
            askedAt: $request->submitted_at ?? CarbonImmutable::instance($request->created_at ?? throw new \LogicException('A stored request has a created_at.')),
            status: $request->status->value,
            decidedByName: app(DeciderNames::class)->of($request->decider),
            decidedAt: $request->decided_at,
            decisionNote: $request->decision_reason,
            entitled: LeaveDays::number($balance->granted + $balance->carriedForward + $balance->adjusted),
            used: LeaveDays::number($balance->taken),
            waiting: LeaveDays::number($balance->waiting),
            leftIfApproved: LeaveDays::number($waits ? $balance->balance - $request->days : $balance->balance),
            alsoOnLeave: $others,
        );
    }

    /**
     * @param  Builder<LeaveRequest>  $query
     * @return list<LeaveRequestView>
     */
    private function views(Builder $query): array
    {
        $views = [];
        foreach ($query->with(self::RELATIONS)->get() as $request) {
            $views[] = $this->view($request);
        }

        return $views;
    }

    /** The request $requestId of this school (row-level security), or null; a text that is no uuid finds none. */
    private static function request(string $requestId): ?LeaveRequest
    {
        // The uuid column reads either case.
        return Str::isUuid($requestId) ? LeaveRequest::query()->find($requestId) : null;
    }
}
