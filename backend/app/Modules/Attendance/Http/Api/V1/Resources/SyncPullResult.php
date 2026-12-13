<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Http\Api\V1\Resources;

use App\Modules\Attendance\Models\AttendanceMark;
use App\Modules\Attendance\Models\AttendanceSession;
use App\Modules\Attendance\Sync\PulledSection;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The answer to a sync pull (SyncPull), not wrapped in `data`.
 *
 * @property array{cursor: string, today: string, period_attendance: bool, review_window_from: string, sections: list<PulledSection>, sessions: Collection<int, AttendanceSession>, marks: Collection<int, AttendanceMark>} $resource
 */
final class SyncPullResult extends JsonResource
{
    /** @var string|null */
    public static $wrap = null;

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $pull = $this->resource;

        return [
            /** The last change number this pull returned (or the one sent, when none): send it with the next pull. */
            'cursor' => $pull['cursor'],
            /** The school's date today (Y-m-d). */
            'today' => $pull['today'],
            /** @var bool Whether the school takes attendance each period as well. */
            'period_attendance' => $pull['period_attendance'],
            /** The first day (Y-m-d) whose session a push changes without review. */
            'review_window_from' => $pull['review_window_from'],
            'sections' => RosterSection::collection($pull['sections']),
            'sessions' => SessionResource::collection($pull['sessions']),
            'marks' => MarkResource::collection($pull['marks']),
        ];
    }
}
