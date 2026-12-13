<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Http\Api\V1\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A student's attendance over a period (AttendanceReports::student): the school days they were placed, their days
 * present (left early among them), absent and on leave, the school days whose roll call was never taken, and the
 * percentage present out of the school days. `enrolment_id` is null, and every count 0, when the student had no
 * enrolment in the period's year.
 *
 * @property array{student_id: string, enrolment_id: string|null, name: string, period: array{kind: string, from: string, to: string}, school_days: int, present: int, absent: int, leave: int, left_early: int, no_roll_call: int, percent_present: float} $resource
 */
final class StudentReport extends JsonResource
{
    /**
     * @return array{student_id: string, enrolment_id: string|null, name: string, period: array{kind: 'day'|'month'|'year'|'range', from: string, to: string}, school_days: int, present: int, absent: int, leave: int, left_early: int, no_roll_call: int, percent_present: float}
     */
    public function toArray(Request $request): array
    {
        /** @var array{student_id: string, enrolment_id: string|null, name: string, period: array{kind: 'day'|'month'|'year'|'range', from: string, to: string}, school_days: int, present: int, absent: int, leave: int, left_early: int, no_roll_call: int, percent_present: float} */
        return $this->resource;
    }
}
