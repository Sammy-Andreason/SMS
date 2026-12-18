<?php

declare(strict_types=1);

namespace App\Modules\Leave\Http\Api\V1\Resources;

use App\Modules\Leave\Models\StaffAttendanceDay;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A staff member's day as a check-in leaves it: the day (YYYY-MM-DD, the school's date), its status, who wrote it,
 * and the server time of the check-in (UTC).
 *
 * @property StaffAttendanceDay $resource
 */
final class StaffDayResource extends JsonResource
{
    /**
     * @return array{day: string, status: 'present'|'absent'|'leave', source: 'check_in'|'office'|'leave_approval', checked_in_at: string|null}
     */
    public function toArray(Request $request): array
    {
        $day = $this->resource;

        return [
            'day' => $day->date->toDateString(),
            'status' => $day->status->value,
            'source' => $day->source->value,
            'checked_in_at' => $day->checked_in_at?->toIso8601ZuluString(),
        ];
    }
}
