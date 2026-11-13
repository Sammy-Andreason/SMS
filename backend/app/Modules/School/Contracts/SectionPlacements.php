<?php

declare(strict_types=1);

namespace App\Modules\School\Contracts;

/**
 * What School needs to know about the students placed in its sections, answered by the module that places them
 * (People binds it). School does not read enrolments itself: it depends on no module.
 */
interface SectionPlacements
{
    /** Whether any enrolment that is not void has, or had, a placement in the section. */
    public function inUse(string $sectionId): bool;
}
