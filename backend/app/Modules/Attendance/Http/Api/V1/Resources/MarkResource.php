<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Http\Api\V1\Resources;

use App\Modules\Attendance\Models\AttendanceMark;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A student's current mark in a session, as a sync pull sends it, with the change number it was last changed at.
 *
 * @property AttendanceMark $resource
 */
final class MarkResource extends JsonResource
{
    /**
     * @return array{session_id: string, enrolment_id: string, status: 'present'|'absent'|'leave'|'left_early', left_at_period: int|null, change_seq: int}
     */
    public function toArray(Request $request): array
    {
        $mark = $this->resource;

        return [
            'session_id' => $mark->session_id,
            'enrolment_id' => $mark->enrolment_id,
            'status' => $mark->status->value,
            'left_at_period' => $mark->left_at_period,
            'change_seq' => $mark->change_seq,
        ];
    }
}
