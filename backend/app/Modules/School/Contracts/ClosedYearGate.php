<?php

declare(strict_types=1);

namespace App\Modules\School\Contracts;

use App\Modules\School\Models\AcademicYear;
use App\Platform\Http\FieldError;

/**
 * Owner decision O18 for a module that changes what a year's sections hold (People's section change): a closed
 * year's sections are the school admin's alone. School binds it to ClosedYearSections, so the rule is one.
 */
interface ClosedYearGate
{
    /** Whether the request's access may change $year's sections: it is not closed, or the access may. */
    public function mayChange(AcademicYear $year): bool;

    /**
     * The year, read again under a share lock (a year being closed at the same moment is waited for, then seen);
     * throws $refusal unless mayChange() allows it.
     */
    public function lockChangeable(string $academicYearId, FieldError $refusal): AcademicYear;
}
