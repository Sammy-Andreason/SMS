<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Http\Api\V1\Resources;

use App\Modules\Attendance\Models\AttendanceSession;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A session of a sync pull: a section's morning roll call or one of its periods on a day.
 *
 * @property AttendanceSession $resource
 */
final class SessionResource extends JsonResource
{
    /**
     * @return array{id: string, section_id: string, date: string, kind: 'morning'|'period', period_no: int|null, subject_id: string|null}
     */
    public function toArray(Request $request): array
    {
        $session = $this->resource;

        return [
            'id' => $session->id,
            'section_id' => $session->section_id,
            'date' => $session->attendance_date->toDateString(),
            'kind' => $session->kind->value,
            'period_no' => $session->period_no,
            'subject_id' => $session->subject_id,
        ];
    }
}
