<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Http\Api\V1\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The answer to a sync push (ApplySyncBatch), not wrapped in `data`: each session the phone sent with the id it is
 * stored under (null when it was not made: its events say why), each event's outcome with the mark as the push left
 * it, and the attendance counter's value after the push.
 *
 * @property array{sessions: list<array{client_id: string, id: string|null}>, events: list<array{id: string, outcome: string, code: string|null, mark: array{status: string, left_at_period: int|null}|null}>, cursor: string} $resource
 */
final class SyncPushResult extends JsonResource
{
    /** @var string|null */
    public static $wrap = null;

    /**
     * @return array{sessions: list<array{client_id: string, id: string|null}>, events: list<array{id: string, outcome: 'applied'|'superseded'|'held_for_review'|'rejected', code: 'unknown_session'|'not_your_section'|'period_attendance_off'|'enrolment_not_in_section'|'not_a_school_day'|'future_date'|'status_not_allowed'|'month_finalised'|null, mark: array{status: 'present'|'absent'|'leave'|'left_early', left_at_period: int|null}|null}>, cursor: string}
     */
    public function toArray(Request $request): array
    {
        /** @var array{sessions: list<array{client_id: string, id: string|null}>, events: list<array{id: string, outcome: 'applied'|'superseded'|'held_for_review'|'rejected', code: 'unknown_session'|'not_your_section'|'period_attendance_off'|'enrolment_not_in_section'|'not_a_school_day'|'future_date'|'status_not_allowed'|'month_finalised'|null, mark: array{status: 'present'|'absent'|'leave'|'left_early', left_at_period: int|null}|null}>, cursor: string} */
        return $this->resource;
    }
}
