<?php

declare(strict_types=1);

namespace App\Modules\School\Contracts;

use App\Modules\School\Models\AcademicYear;

/**
 * Copying a year's sections into another, for a module that prepares a new year (People's promotion page). School
 * binds it to its own Action, CopySectionsForward, so the copy has one rule.
 */
interface SectionsForward
{
    /** Creates in $to each section of $from it does not have yet; returns how many were created. */
    public function handle(AcademicYear $from, AcademicYear $to): int;
}
