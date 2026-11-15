<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Contracts;

/**
 * One tie-out of a module's own records to the books, such as "Fees receivable per student equals the sum of that
 * student's outstanding charges" (design 10.2). Run in the current school, read-only.
 */
interface SubledgerCheck
{
    /** A stable name for the check (`fees.receivable_per_student`). */
    public function name(): string;

    /**
     * Every disagreement found; none when the subledger ties out.
     *
     * @return list<Finding>
     */
    public function run(): array;
}
