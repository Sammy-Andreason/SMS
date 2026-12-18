<?php

declare(strict_types=1);

namespace App\Modules\Leave\Http\Api\V1\Resources;

use App\Modules\Leave\Queries\LeaveBalance;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One leave type's days in one leave year, each a multiple of 0.5. `balance` = granted + carried_forward - carried_out
 * + adjusted - taken - lapsed; `available` = balance - waiting (the days of waiting requests, held back). `opened`:
 * whether the year's days were granted to this person yet.
 *
 * @property LeaveBalance $resource
 */
final class BalanceResource extends JsonResource
{
    /**
     * @return array{type_id: string, type_name: string, is_paid: bool, counting: 'school_days'|'calendar_days', year: int, granted: float, carried_forward: float, carried_out: float, adjusted: float, taken: float, lapsed: float, balance: float, waiting: float, available: float, opened: bool}
     */
    public function toArray(Request $request): array
    {
        $b = $this->resource;

        return [
            'type_id' => $b->typeId,
            'type_name' => $b->typeName,
            'is_paid' => $b->isPaid,
            'counting' => $b->counting->value,
            'year' => $b->year,
            'granted' => $b->granted,
            'carried_forward' => $b->carriedForward,
            'carried_out' => $b->carriedOut,
            'adjusted' => $b->adjusted,
            'taken' => $b->taken,
            'lapsed' => $b->lapsed,
            'balance' => $b->balance,
            'waiting' => $b->waiting,
            'available' => $b->available,
            'opened' => $b->opened,
        ];
    }
}
