<?php

declare(strict_types=1);

namespace App\Modules\Fees\Queries;

use App\Modules\Fees\FeeStatusLevel;

/**
 * Fee status at one level (FeeStatus::table()): a row per class, per section or per student, the level's total, and,
 * for the whole school with no status or plan filter, the reconciliation to the books under it (review I4).
 */
final readonly class FeeStatusTable
{
    /** @param  list<FeeStatusRow>  $rows */
    public function __construct(
        public FeeStatusLevel $level,
        public array $rows,
        public FeeStatusRow $total,
        public ?FeeStatusReconciliation $reconciliation = null,
    ) {}
}
