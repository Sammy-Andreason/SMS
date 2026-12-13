<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Http\Api\V1;

use App\Modules\Attendance\AttendancePermission;
use App\Modules\Attendance\Http\Api\V1\Resources\AbsentToday;
use App\Modules\Attendance\Http\Api\V1\Resources\SectionReport;
use App\Modules\Attendance\Http\Api\V1\Resources\StudentReport;
use App\Modules\Attendance\Queries\AttendanceReports;
use App\Modules\Attendance\Queries\ReportAccess;
use App\Modules\Attendance\Queries\ReportPeriod;
use App\Modules\People\Models\Student;
use App\Modules\School\Models\Section;
use App\Platform\Authorization\AccessContext;
use App\Platform\Http\Problem;
use App\Platform\Http\ProblemCodes;
use App\Platform\Tenancy\Models\School;
use App\Platform\Tenancy\SchoolClock;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Http\Request;

/**
 * Attendance reports for the app (B6). The principal and the school admin see every section and student; a
 * facilitator the sections they are class facilitator of or take today's roll call of, and the students placed in
 * them; a parent their own children; a student themselves. Anything else answers 404, as if it did not exist. A day
 * counts only when it is a school day and the student was placed in the section; a period never runs past today.
 */
#[Group('Attendance reports')]
final class ReportsController
{
    /**
     * A student's attendance.
     *
     * Over `period`: `day` (with `date`), `month` (with `month`, YYYY-MM; the default, this month), `year` (with
     * `academic_year_id`; the current year when left out) or `range` (with `from` and `to`, at most 400 days). The
     * student's enrolment of the year holding the period's first day is counted, in whichever sections they were
     * placed; with none, `enrolment_id` is null and every count 0.
     *
     * @param  School  $school  bound by the route (the tenant middleware has already made it current)
     *
     * @throws Problem 404 resource.not_found
     * @throws Problem 422 validation.failed
     */
    #[QueryParameter('period', '`day`, `month` (the default), `year` or `range`.', type: 'string')]
    #[QueryParameter('date', 'For `day`: the day, YYYY-MM-DD (today when left out).', type: 'string')]
    #[QueryParameter('month', 'For `month`: YYYY-MM (this month when left out).', type: 'string')]
    #[QueryParameter('academic_year_id', 'For `year`: the academic year (the current one when left out).', type: 'string')]
    #[QueryParameter('from', 'For `range`: the first day, YYYY-MM-DD.', type: 'string')]
    #[QueryParameter('to', 'For `range`: the last day, YYYY-MM-DD, at most 400 days on.', type: 'string')]
    public function student(School $school, Student $student, Request $request, ReportAccess $access, AttendanceReports $reports, SchoolClock $clock): StudentReport
    {
        // Who may see the student first: a period refused would otherwise tell that the student exists.
        if (! $access->maySeeStudent(AccessContext::require(AttendancePermission::REPORTS_VIEW), $student)) {
            throw new Problem(404, ProblemCodes::RESOURCE_NOT_FOUND);
        }

        $period = self::period($request, $clock);
        $enrolment = $access->enrolmentFor($student, $period);
        $counts = $enrolment === null
            ? ['school_days' => 0, 'present' => 0, 'absent' => 0, 'leave' => 0, 'left_early' => 0, 'no_roll_call' => 0, 'percent_present' => 0.0]
            : $reports->student($enrolment, $period);

        return new StudentReport([
            'student_id' => $student->id,
            'enrolment_id' => $enrolment?->id,
            'name' => $student->fullName(),
            'period' => $period->toArray(),
            ...$counts,
        ]);
    }

    /**
     * A section's attendance.
     *
     * Each student placed in the section on a day of the period, counted only on the days placed there, and the class
     * percentage present out of those school days. The same `period` as a student's report.
     *
     * @param  School  $school  bound by the route (the tenant middleware has already made it current)
     *
     * @throws Problem 404 resource.not_found
     * @throws Problem 422 validation.failed
     */
    #[QueryParameter('period', '`day`, `month` (the default), `year` or `range`.', type: 'string')]
    #[QueryParameter('date', 'For `day`: the day, YYYY-MM-DD (today when left out).', type: 'string')]
    #[QueryParameter('month', 'For `month`: YYYY-MM (this month when left out).', type: 'string')]
    #[QueryParameter('academic_year_id', 'For `year`: the academic year (the current one when left out).', type: 'string')]
    #[QueryParameter('from', 'For `range`: the first day, YYYY-MM-DD.', type: 'string')]
    #[QueryParameter('to', 'For `range`: the last day, YYYY-MM-DD, at most 400 days on.', type: 'string')]
    public function section(School $school, Section $section, Request $request, ReportAccess $access, AttendanceReports $reports, SchoolClock $clock): SectionReport
    {
        if (! $access->maySeeSection(AccessContext::require(AttendancePermission::REPORTS_VIEW_OWN), $section)) {
            throw new Problem(404, ProblemCodes::RESOURCE_NOT_FOUND);
        }

        $period = self::period($request, $clock);

        return new SectionReport([
            'section_id' => $section->id,
            'label' => $section->label(),
            'period' => $period->toArray(),
            ...$reports->section($section, $period),
        ]);
    }

    /**
     * Today's absentees.
     *
     * The students marked absent or on leave at this morning's roll call: of every section for the principal, of my
     * own sections for a facilitator, my own children for a parent, myself for a student. None on a day that is not
     * a school day.
     */
    public function absentToday(ReportAccess $access, AttendanceReports $reports): AbsentToday
    {
        return new AbsentToday($access->absentToday(AccessContext::require(AttendancePermission::REPORTS_VIEW), $reports));
    }

    /** The period asked for, checked. */
    private static function period(Request $request, SchoolClock $clock): ReportPeriod
    {
        $request->validate([
            'period' => ['sometimes', 'string', 'in:day,month,year,range'],
            'date' => ['sometimes', 'date_format:Y-m-d'],
            'month' => ['sometimes', 'date_format:Y-m'],
            'academic_year_id' => ['sometimes', 'uuid'],
            'from' => ['required_if:period,range', 'date_format:Y-m-d'],
            'to' => ['required_if:period,range', 'date_format:Y-m-d'],
        ]);

        /** @var array<string, mixed> $query */
        $query = $request->query();

        return ReportPeriod::parse($query, $clock->today());
    }
}
