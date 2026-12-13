<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Http\Api\V1\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Today's absentees (AttendanceReports::absentOn): the students marked absent or on leave at this morning's roll
 * call, by section in the classes' order, then roll number and name.
 *
 * @property list<array{student_id: string, name: string, section: string, status: string}> $resource
 */
final class AbsentToday extends JsonResource
{
    /**
     * @return list<array{student_id: string, name: string, section: string, status: 'absent'|'leave'}>
     */
    public function toArray(Request $request): array
    {
        /** @var list<array{student_id: string, name: string, section: string, status: 'absent'|'leave'}> */
        return $this->resource;
    }
}
