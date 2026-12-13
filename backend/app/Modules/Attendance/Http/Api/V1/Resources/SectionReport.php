<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Http\Api\V1\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A section's attendance over a period (AttendanceReports::section): a row per student placed in it on a day of the
 * period, counted only on the days placed there, and the class percentage present out of those school days.
 *
 * @property array{section_id: string, label: string, period: array{kind: string, from: string, to: string}, rows: list<array{enrolment_id: string, student_id: string, name: string, school_days: int, present: int, absent: int, leave: int, left_early: int, no_roll_call: int, percent_present: float}>, percent_present: float} $resource
 */
final class SectionReport extends JsonResource
{
    /**
     * @return array{section_id: string, label: string, period: array{kind: 'day'|'month'|'year'|'range', from: string, to: string}, rows: list<array{enrolment_id: string, student_id: string, name: string, school_days: int, present: int, absent: int, leave: int, left_early: int, no_roll_call: int, percent_present: float}>, percent_present: float}
     */
    public function toArray(Request $request): array
    {
        /** @var array{section_id: string, label: string, period: array{kind: 'day'|'month'|'year'|'range', from: string, to: string}, rows: list<array{enrolment_id: string, student_id: string, name: string, school_days: int, present: int, absent: int, leave: int, left_early: int, no_roll_call: int, percent_present: float}>, percent_present: float} */
        return $this->resource;
    }
}
