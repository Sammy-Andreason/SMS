<?php

declare(strict_types=1);

namespace App\Modules\Fees\Queries;

use App\Modules\Fees\Models\FeeEnrolment;
use App\Modules\Fees\Models\FeePlanInstalment;
use App\Modules\Fees\Models\FeeScheduleVersion;
use App\Modules\Fees\ScheduleStatus;
use App\Modules\People\EnrolmentStatus;
use App\Modules\People\Models\Enrolment;
use App\Modules\School\Models\AcademicYear;
use Illuminate\Database\Eloquent\Builder;

/**
 * The enrolments dues generation looks at (design 3.7, "when it runs"), shared by the nightly job and the close check:
 * not void, and billed to $cutoff or later (sixty days before the day of the run); with no fee enrolment yet, of a
 * year which has a published schedule (ruling C5b R-b: nothing can be priced before, so no fee enrolment is made for
 * it) and whose calendar covers $cutoff or later, or which has no calendar yet and ends on $cutoff or later (the job
 * counts those as `fees.calendar.missing`).
 */
final class DuesScope
{
    /** @return Builder<Enrolment> */
    public static function enrolments(string $cutoff): Builder
    {
        $feeEnrolment = fn () => FeeEnrolment::query()->whereColumn('fee_enrolments.enrolment_id', 'enrolments.id');

        return Enrolment::query()
            ->where('status', '!=', EnrolmentStatus::Void)
            ->where(fn (Builder $query) => $query
                ->whereExists($feeEnrolment()->where('billing_to', '>=', $cutoff))
                ->orWhere(fn (Builder $query) => $query
                    ->whereNotExists($feeEnrolment())
                    ->whereIn('academic_year_id', FeeScheduleVersion::query()->where('status', ScheduleStatus::Published)->select('academic_year_id'))
                    ->where(fn (Builder $query) => $query
                        ->whereIn('academic_year_id', FeePlanInstalment::query()->where('covers_to', '>=', $cutoff)->select('academic_year_id'))
                        // A year with no calendar yet, while it lasts: counted as such (re-review N4), never billed.
                        ->orWhere(fn (Builder $query) => $query
                            ->whereNotIn('academic_year_id', FeePlanInstalment::query()->select('academic_year_id'))
                            ->whereIn('academic_year_id', AcademicYear::query()->where('ends_on', '>=', $cutoff)->select('id'))))));
    }
}
