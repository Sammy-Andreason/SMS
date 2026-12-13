<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Http\Api\V1\Resources;

use App\Modules\Attendance\Models\ChildLeaveRequest;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A child's leave request, for the parent and the roll-call taker. Load `student`, `section.schoolClass`, `askedBy`
 * and `answeredBy` first (ChildLeaveResource::RELATIONS).
 *
 * @property ChildLeaveRequest $resource
 */
final class ChildLeaveResource extends JsonResource
{
    /** The relations the resource reads. */
    public const array RELATIONS = ['student', 'section.schoolClass', 'askedBy', 'answeredBy'];

    /**
     * @return array{id: string, student_id: string, student_name: string|null, section_id: string, section_label: string|null, first_day: string, last_day: string, school_days: int, reason: 'sick'|'family'|'other', note: string|null, status: 'waiting'|'accepted'|'declined'|'cancelled', asked_by: string|null, asked_at: string, answered_by: string|null, answered_at: string|null, answer_note: string|null}
     */
    public function toArray(Request $request): array
    {
        $leave = $this->resource->loadMissing(self::RELATIONS);

        return [
            'id' => $leave->id,
            'student_id' => $leave->student_id,
            /** @var string|null The child's full name. */
            'student_name' => $leave->student?->fullName(),
            /** @var string The section the child was in on the first day, whose roll-call taker answers. */
            'section_id' => $leave->section_id,
            'section_label' => $leave->section?->label(),
            /** @var string The first school day, Y-m-d (the days asked, trimmed to school days). */
            'first_day' => $leave->first_day->toDateString(),
            'last_day' => $leave->last_day->toDateString(),
            /** @var int The school days from the first to the last day, as the calendar stood when asked. */
            'school_days' => $leave->school_days,
            'reason' => $leave->reason->value,
            'note' => $leave->note,
            'status' => $leave->status->value,
            /** @var string|null The guardian who asked. */
            'asked_by' => $leave->askedBy?->name,
            'asked_at' => $leave->created_at->toIso8601ZuluString(),
            /** @var string|null The staff member who accepted or declined. */
            'answered_by' => $leave->answeredBy?->name,
            'answered_at' => $leave->answered_at?->toIso8601ZuluString(),
            'answer_note' => $leave->answer_note,
        ];
    }
}
