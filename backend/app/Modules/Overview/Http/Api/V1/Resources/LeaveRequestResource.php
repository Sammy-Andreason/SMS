<?php

declare(strict_types=1);

namespace App\Modules\Overview\Http\Api\V1\Resources;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A staff member's leave request as the one who decides it reads it in the app (G3), from LeaveRequestFeed's row.
 *
 * @property array{id: string, staff_id: string, staff_name: string, position: ?string, leave_type: string, first_day: CarbonImmutable, last_day: CarbonImmutable, half_day: bool, days: string, reason: string, asked_at: CarbonImmutable, status: string, decided_by: ?string, decided_at: ?CarbonImmutable, decision_note: ?string, balance: array{entitled: string, used: string, waiting: string, left_if_approved: string}, also_on_leave: list<string>} $resource
 */
final class LeaveRequestResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $row = $this->resource;

        return [
            'id' => $row['id'],
            'staff_id' => $row['staff_id'],
            'staff_name' => $row['staff_name'],
            /** Their current position, if any. */
            'position' => $row['position'],
            /** The leave type's name. */
            'leave_type' => $row['leave_type'],
            /** The first day, Y-m-d. */
            'first_day' => $row['first_day']->toDateString(),
            /** The last day, Y-m-d. */
            'last_day' => $row['last_day']->toDateString(),
            'half_day' => $row['half_day'],
            /** The days it takes, a decimal string such as "1.5" or "3". */
            'days' => $row['days'],
            'reason' => $row['reason'],
            /** When it was asked (UTC). */
            'asked_at' => $row['asked_at']->toIso8601String(),
            /** `waiting`, `approved`, `rejected` or `cancelled`. */
            'status' => $row['status'],
            /** The name on the staff record of the one who decided it, or "The office" when they have none here. */
            'decided_by' => $row['decided_by'],
            'decided_at' => $row['decided_at']?->toIso8601String(),
            /** The note with the decision. */
            'decision_note' => $row['decision_note'],
            /**
             * The leave type's balance in the request's leave year, decimal strings: entitled (granted, carried forward
             * and adjusted), used, waiting (this request's days included while it waits) and what is left if it is
             * approved (the balance itself once decided).
             */
            'balance' => $row['balance'],
            /** Everyone else with leave waiting or approved on any of its days, by name. */
            'also_on_leave' => $row['also_on_leave'],
        ];
    }
}
