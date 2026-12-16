<?php

declare(strict_types=1);

namespace App\Modules\Overview\Http\Api\V1;

use App\Modules\Overview\Actions\RemindRollCall;
use App\Modules\Overview\Http\Api\V1\Resources\RemindResultResource;
use App\Modules\Overview\Http\Api\V1\Resources\TodayResource;
use App\Modules\Overview\OverviewPermission;
use App\Modules\Overview\Queries\TodayBoard;
use App\Platform\Approvals\ApprovalQueues;
use App\Platform\Approvals\Livewire\Inbox;
use App\Platform\Authorization\AccessContext;
use App\Platform\Http\Problem;
use App\Platform\Tenancy\Models\School;
use App\Platform\Tenancy\SchoolClock;
use Dedoc\Scramble\Attributes\Group;

/**
 * The principal's today in the app (G1): today's students and roll calls, and "remind" for the roll calls not taken.
 * Its figures are TodayBoard's (P38); no fee figure is shown here.
 */
#[Group('Principal')]
final class TodayController
{
    /**
     * Today.
     *
     * Today's students by the morning roll calls taken, every section's roll call (its taker, whether, when and by whom
     * it was taken, and when its taker was reminded today), whether anyone is left to remind, how many documents wait
     * for the caller's decision, and the web pages of the attendance reports and the approvals inbox. On a day that is
     * not a school day `school_day` is false, `roll_call` is empty and `can_remind` false. `staff` is null for now.
     *
     * @response array{date: string, school_day: bool, students: array{present: int, absent: int, leave: int, sections_without_roll_call: int}, roll_call: list<array{section_id: string, label: string, taker_staff_id: string|null, taker_name: string|null, taken: bool, taken_at: string|null, taken_by_name: string|null, reminded_at: string|null}>, can_remind: bool, staff: null, approvals_waiting: int, links: array{attendance_reports: string, approvals: string}}
     */
    public function show(School $school, TodayBoard $board, SchoolClock $clock, ApprovalQueues $queues): TodayResource
    {
        $access = AccessContext::require(OverviewPermission::TODAY_VIEW);
        $today = $clock->today();
        $schoolDay = $board->isSchoolDay($today);

        return new TodayResource([
            'date' => $today,
            'school_day' => $schoolDay,
            'students' => $board->students($today),
            'roll_call' => $schoolDay ? $board->rollCall($today) : [],
            'can_remind' => $schoolDay && $access->can(OverviewPermission::ROLL_CALL_REMIND) && $board->toRemind($today, $access->staffId) !== [],
            'approvals_waiting' => $queues->total($access),
            'links' => [
                'attendance_reports' => route('attendance.reports', ['school' => $school]),
                'approvals' => route(Inbox::ROUTE, ['school' => $school]),
            ],
        ]);
    }

    /**
     * Remind the roll-call takers.
     *
     * Tells the taker of each section with no morning roll call yet, not reminded today, once, naming their sections;
     * never the caller. Answers the sections reminded and how many takers were told. Send an `Idempotency-Key`: a
     * retry with it answers the same; a second tap is told there is no one left to remind.
     *
     * @throws Problem 409 overview.not_a_school_day
     * @throws Problem 409 overview.nothing_to_remind
     */
    public function remind(School $school, RemindRollCall $remind): RemindResultResource
    {
        return new RemindResultResource($remind->handle());
    }
}
