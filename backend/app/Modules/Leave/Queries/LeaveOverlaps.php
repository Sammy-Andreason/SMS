<?php

declare(strict_types=1);

namespace App\Modules\Leave\Queries;

use App\Modules\Leave\LeaveRequestStatus;
use App\Modules\Leave\Models\LeaveRequest;
use Carbon\CarbonImmutable;

/**
 * Who else is away (T29): the waiting and approved requests of every staff member but one that share a day with a
 * span, for the one deciding a request (L5 shows it).
 */
final readonly class LeaveOverlaps
{
    /**
     * Every waiting or approved request of anyone but $exceptStaffId with a day from $first to $last, by first day,
     * then name.
     *
     * @return list<array{staff_id: string, name: string, type: string, from_date: string, to_date: string, half_day: bool, status: 'approved'|'waiting'}>
     */
    public function during(CarbonImmutable $first, CarbonImmutable $last, string $exceptStaffId): array
    {
        $requests = LeaveRequest::query()
            ->with(['staff', 'type'])
            ->where('staff_id', '!=', $exceptStaffId)
            ->whereIn('status', [LeaveRequestStatus::Waiting, LeaveRequestStatus::Approved])
            ->where('from_date', '<=', $last->toDateString())
            ->where('to_date', '>=', $first->toDateString())
            ->get()
            ->sortBy([
                fn (LeaveRequest $a, LeaveRequest $b): int => $a->from_date->toDateString() <=> $b->from_date->toDateString(),
                fn (LeaveRequest $a, LeaveRequest $b): int => $a->staff->name <=> $b->staff->name,
                fn (LeaveRequest $a, LeaveRequest $b): int => $a->id <=> $b->id,
            ]);

        $overlaps = [];
        foreach ($requests as $request) {
            $overlaps[] = [
                'staff_id' => $request->staff_id,
                'name' => $request->staff->name,
                'type' => $request->type->name,
                'from_date' => $request->from_date->toDateString(),
                'to_date' => $request->to_date->toDateString(),
                'half_day' => $request->half_day,
                'status' => $request->status === LeaveRequestStatus::Approved ? 'approved' : 'waiting',
            ];
        }

        return $overlaps;
    }
}
