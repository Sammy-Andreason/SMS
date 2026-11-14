<?php

declare(strict_types=1);

namespace App\Modules\People\Actions;

use App\Modules\People\EnrolmentStatus;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\EnrolmentPlacement;
use App\Modules\People\Support\PlacementTarget;
use App\Modules\School\AcademicYearStatus;
use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\Section;
use App\Platform\Authorization\AccessContext;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\CurrentSchool;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Moves an active enrolment to another section of its own year and class from $on: the open placement ends the
 * day before and a new one opens on $on. The enrolment row is not touched (fees, attendance and results keep
 * pointing at it). Refused with a FieldError before any write:
 *  - section_id: $to is of another year or class, is void, is the section the student is already in, or the
 *    enrolment is not active or has no open placement; or the enrolment's year is closed and the request's access
 *    may not change a closed year's sections (owner decision O18: school.section.edit_closed, the school admin's
 *    alone; with no access bound, a job or the console, nobody may);
 *  - on: $on is on or before the open placement's start (it would leave an empty or inverted placement), or
 *    outside the enrolment's academic year.
 * The enrolment row is locked and read again first, so the decision is made on its state now (not on what the
 * caller loaded), and the locks are taken in PromoteYear's order: enrolment, then placement. The database (one
 * open placement, no overlap, matching year and class) is the backstop.
 */
final readonly class ChangeSection
{
    /** School's ClosedYearSections::PERMISSION (O18), named here: People reads only School's models and enums. */
    public const string CLOSED_YEAR_PERMISSION = 'school.section.edit_closed';

    public function __construct(private CurrentSchool $current) {}

    /** Whether the request's access may change $enrolment's section as far as its year goes (O18): not closed, or the permission. */
    public static function mayChangeIn(Enrolment $enrolment): bool
    {
        return $enrolment->academicYear->status !== AcademicYearStatus::Closed || self::mayChangeClosedYear();
    }

    private static function mayChangeClosedYear(): bool
    {
        return AccessContext::current()?->can(self::CLOSED_YEAR_PERMISSION) === true;
    }

    public function handle(Enrolment $enrolment, Section $to, CarbonImmutable $on): EnrolmentPlacement
    {
        $this->current->require();

        return DB::transaction(function () use ($enrolment, $to, $on): EnrolmentPlacement {
            $enrolment = Enrolment::query()->whereKey($enrolment->id)->lockForUpdate()->first();

            if ($enrolment === null || $enrolment->status !== EnrolmentStatus::Active) {
                throw new FieldError('section_id', 'people.enrolment.not_placed');
            }

            // A share lock: a year being closed at the same moment (MakeYearCurrent locks it for update) is waited for.
            $year = AcademicYear::query()->whereKey($enrolment->academic_year_id)->sharedLock()->firstOrFail();
            if ($year->status === AcademicYearStatus::Closed && ! self::mayChangeClosedYear()) {
                throw new FieldError('section_id', 'people.change_section.closed_year');
            }

            if ($to->academic_year_id !== $enrolment->academic_year_id || $to->class_id !== $enrolment->class_id) {
                throw new FieldError('section_id', 'people.enrolment.section_mismatch');
            }

            $to = PlacementTarget::lock($to);

            $open = EnrolmentPlacement::query()->where('enrolment_id', $enrolment->id)->whereNull('ends_on')->lockForUpdate()->first();

            if ($open === null) {
                throw new FieldError('section_id', 'people.enrolment.not_placed');
            }

            if ($on->toDateString() <= $open->starts_on->toDateString()) {
                throw new FieldError('on', 'people.enrolment.change_date_invalid');
            }

            if ($on->toDateString() < $year->starts_on->toDateString() || $on->toDateString() > $year->ends_on->toDateString()) {
                throw new FieldError('on', 'people.enrolment.change_date_outside_year');
            }

            if ($open->section_id === $to->id) {
                throw new FieldError('section_id', 'people.enrolment.same_section');
            }

            // Close first: the database allows only one open placement per enrolment.
            $open->fill(['ends_on' => $on->subDay()->toDateString()])->save();

            return EnrolmentPlacement::query()->create([
                'enrolment_id' => $enrolment->id,
                'section_id' => $to->id,
                'starts_on' => $on->toDateString(),
            ]);
        });
    }
}
