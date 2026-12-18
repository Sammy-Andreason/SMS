<?php

declare(strict_types=1);

namespace App\Modules\Leave\Http\Api\V1\Resources;

use App\Modules\Leave\Models\LeaveRequest;
use App\Modules\Leave\Support\DeciderNames;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A staff member's leave request. Load `type` and `decider` first (LeaveRequestResource::RELATIONS).
 *
 * @property LeaveRequest $resource
 */
final class LeaveRequestResource extends JsonResource
{
    /** The relations the resource reads. */
    public const array RELATIONS = ['type', 'decider'];

    /**
     * @return array{id: string, type: array{id: string, name: string}, from_date: string, to_date: string, half_day: bool, days: float, reason: string, status: 'waiting'|'approved'|'rejected'|'cancelled', asked_at: string|null, decided_at: string|null, decided_by: string|null, decision_note: string|null}
     */
    public function toArray(Request $request): array
    {
        $leave = $this->resource->loadMissing(self::RELATIONS);

        return [
            'id' => $leave->id,
            'type' => ['id' => $leave->type->id, 'name' => $leave->type->name],
            /** @var string The first day, Y-m-d. */
            'from_date' => $leave->from_date->toDateString(),
            /** @var string The last day, Y-m-d. */
            'to_date' => $leave->to_date->toDateString(),
            'half_day' => $leave->half_day,
            /** @var float The days it takes, a multiple of 0.5, counted when asked. */
            'days' => $leave->days,
            'reason' => $leave->reason,
            'status' => $leave->status->value,
            /** @var string|null When it was asked (UTC). */
            'asked_at' => $leave->submitted_at?->toIso8601ZuluString(),
            'decided_at' => $leave->decided_at?->toIso8601ZuluString(),
            /** @var string|null The name on the staff record of the one who approved or rejected it, or "The office" when they have none here. */
            'decided_by' => app(DeciderNames::class)->of($leave->decider),
            /** @var string|null Their note with the decision. */
            'decision_note' => $leave->decision_reason,
        ];
    }
}
