<?php

declare(strict_types=1);

namespace App\Modules\School\Actions;

use App\Modules\School\AcademicYearStatus;
use App\Modules\School\Contracts\ClosedYearGate;
use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\Section;
use App\Platform\Authorization\AccessContext;
use App\Platform\Http\FieldError;

/**
 * Owner decision O18: the sections of a closed academic year (last year's class facilitators and rosters) are
 * changed or voided by a school admin only: permission school.section.edit_closed, the school admin's alone, not
 * support's. Shared by SaveSection and VoidSection, inside their transaction, and by the screens that hide what
 * the Actions would refuse. Other modules ask it through ClosedYearGate.
 *
 * The Actions ask the request's own access (AccessContext, bound by the tenant middleware). Where none is bound (a
 * job, the console, an import), nobody is acting as a school admin, so a closed year's sections stay as they are.
 */
final class ClosedYearSections implements ClosedYearGate
{
    public const string PERMISSION = 'school.section.edit_closed';

    /** Whether the request's access in this school may change a closed year's sections. */
    public static function mayEdit(): bool
    {
        return AccessContext::current()?->can(self::PERMISSION) === true;
    }

    public function mayChange(AcademicYear $year): bool
    {
        return $year->status !== AcademicYearStatus::Closed || self::mayEdit();
    }

    public function lockChangeable(string $academicYearId, FieldError $refusal): AcademicYear
    {
        $year = AcademicYear::query()->whereKey($academicYearId)->sharedLock()->firstOrFail();

        return $this->mayChange($year) ? $year : throw $refusal;
    }

    /**
     * Throws FieldError('section_id', 'school.section.closed_year') if the stored section's year is closed and the
     * request's access may not change such a section. The year row is locked FOR SHARE, so a year being closed at
     * the same moment (MakeYearCurrent locks it for update) is waited for and then seen.
     */
    public static function assertEditable(Section $stored): void
    {
        $year = AcademicYear::query()->whereKey($stored->academic_year_id)->sharedLock()->first();

        if ($year?->status === AcademicYearStatus::Closed && ! self::mayEdit()) {
            throw new FieldError('section_id', 'school.section.closed_year');
        }
    }
}
