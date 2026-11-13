<?php

declare(strict_types=1);

namespace App\Modules\School\Actions;

use App\Modules\School\AcademicYearStatus;
use App\Modules\School\Models\AcademicYear;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Support\Facades\DB;

/**
 * Makes a year the school's current one and closes the previous current year, in one transaction. The school's
 * year rows are locked first, so two switches at once take turns (the partial unique index is the backstop).
 * A year that is already current is left alone; a closed year is refused (FieldError on status): reopening one is
 * ReopenYear, under its own permission (owner decision O11).
 */
final readonly class MakeYearCurrent
{
    public function __construct(private CurrentSchool $current) {}

    public function handle(AcademicYear $year): void
    {
        $this->current->require();

        DB::transaction(function () use ($year): void {
            $years = AcademicYear::query()->lockForUpdate()->get();

            // Decide on the locked, fresh state, not on what the caller loaded earlier.
            $target = $years->firstWhere('id', $year->id) ?? throw new FieldError('status', 'school.year.not_found');

            if ($target->status === AcademicYearStatus::Current) {
                return;
            }

            if ($target->status === AcademicYearStatus::Closed) {
                throw new FieldError('status', 'school.year.closed_cannot_reopen');
            }

            foreach ($years->where('status', AcademicYearStatus::Current) as $previous) {
                $previous->status = AcademicYearStatus::Closed;
                $previous->save();
            }

            $target->status = AcademicYearStatus::Current;
            $target->save();
            $year->setRawAttributes($target->getAttributes(), true);
        });
    }
}
