<?php

declare(strict_types=1);

namespace App\Modules\Leave\Queries;

use App\Modules\Leave\LeaveCounting;

/**
 * One staff member's days of one leave type in one leave year (LeaveBalances), each a multiple of 0.5. `balance` is the
 * sum of every ledger line of that year; the parts add up to it: granted + carriedForward - carriedOut + adjusted -
 * taken - lapsed. `taken`, `lapsed` and `carriedOut` are positive numbers. `waiting` is the days of the year's waiting
 * requests of the type, held back: `available` = balance - waiting. `opened`: whether the year was opened for this
 * person and type. `isPaid` and `counting` describe the type as it is now (for showing only).
 */
final readonly class LeaveBalance
{
    public function __construct(
        public string $typeId,
        public string $typeName,
        public bool $isPaid,
        public LeaveCounting $counting,
        public int $year,
        public float $granted,
        public float $carriedForward,
        public float $carriedOut,
        public float $adjusted,
        public float $taken,
        public float $lapsed,
        public float $balance,
        public float $waiting,
        public float $available,
        public bool $opened,
    ) {}
}
