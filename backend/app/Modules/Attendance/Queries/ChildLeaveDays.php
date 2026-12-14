<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Queries;

use App\Modules\Attendance\LeaveStatus;
use App\Modules\Attendance\Models\ChildLeaveRequest;
use App\Modules\People\EnrolmentStatus;
use App\Modules\People\Models\Enrolment;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Which students are on an accepted child leave on a day (S20, S34): the `leave` default mark of a morning roll call
 * made that day (ApplySyncBatch) and the pull's `prefill` (SyncPull). A leave covers every day from its first to its
 * last; a day off school in between holds no roll call, so it never matters.
 */
final readonly class ChildLeaveDays
{
    /**
     * The students placed in $sectionId on $date (a not void enrolment, Rosters' rule) with an accepted leave
     * covering $date, by id. Matched by the placement that day, not the section stored at asking, so a child who
     * moved section is on leave in the section they are in (S191).
     *
     * @return list<string>
     */
    public function acceptedOn(string $sectionId, CarbonImmutable $date): array
    {
        return self::ids($this->placedIn($sectionId, $date));
    }

    /**
     * acceptedOn()'s leaves themselves, by student id: when each was accepted and by whom is the time a new roll call
     * weighs a phone's mark against (M2). Accepted leaves of one child never overlap, so one per student.
     *
     * @return array<string, ChildLeaveRequest>
     */
    public function acceptedRequestsOn(string $sectionId, CarbonImmutable $date): array
    {
        $leaves = [];
        foreach ($this->placedIn($sectionId, $date)->orderBy('student_id')->get() as $leave) {
            $leaves[$leave->student_id] = $leave;
        }

        return $leaves;
    }

    /** @return Builder<ChildLeaveRequest> */
    private function placedIn(string $sectionId, CarbonImmutable $date): Builder
    {
        $placed = Enrolment::query()
            ->select('student_id')
            ->where('status', '!=', EnrolmentStatus::Void)
            ->whereHas('placements', fn (Builder $placement): Builder => $placement->where('section_id', $sectionId)->coveringDate($date));

        return $this->covering($date)->whereIn('student_id', $placed);
    }

    /**
     * Every student of the school with an accepted leave covering $date, by id.
     *
     * @return list<string>
     */
    public function anyOn(CarbonImmutable $date): array
    {
        return self::ids($this->covering($date));
    }

    /** @return Builder<ChildLeaveRequest> */
    private function covering(CarbonImmutable $date): Builder
    {
        return ChildLeaveRequest::query()
            ->where('status', LeaveStatus::Accepted)
            ->where('first_day', '<=', $date->toDateString())
            ->where('last_day', '>=', $date->toDateString());
    }

    /**
     * @param  Builder<ChildLeaveRequest>  $query
     * @return list<string>
     */
    private static function ids(Builder $query): array
    {
        return array_values(array_filter($query->distinct()->orderBy('student_id')->pluck('student_id')->all(), is_string(...)));
    }
}
