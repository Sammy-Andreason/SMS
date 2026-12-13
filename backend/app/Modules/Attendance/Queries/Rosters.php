<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Queries;

use App\Modules\People\EnrolmentStatus;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\EnrolmentPlacement;
use App\Modules\People\Models\Student;
use App\Modules\School\Models\Section;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * Who is on a section's roster on a day: the enrolments placed in it that day (Review Focus 3: a student who moved,
 * joined late or left is counted only on the days they were placed). A void enrolment (a mistake) is never on one; a
 * leaver stays on the rosters of the days before they left, since their placement ends then.
 */
final readonly class Rosters
{
    /**
     * The enrolments not void with a placement in $section in force on $date, with the student loaded, by roll
     * number (none last), then the student's name.
     *
     * @return Collection<int, Enrolment>
     */
    public function forSection(Section $section, CarbonImmutable $date): Collection
    {
        $name = fn (string $column): Builder => Student::query()->select($column)->whereColumn('students.id', 'enrolments.student_id');

        return Enrolment::query()
            ->where('status', '!=', EnrolmentStatus::Void)
            ->whereHas('placements', fn (Builder $placement): Builder => $placement->where('section_id', $section->id)->coveringDate($date))
            ->with('student')
            ->orderByRaw('roll_no asc nulls last')
            ->orderBy($name('first_name'))
            ->orderBy($name('last_name'))
            ->orderBy('id')
            ->get();
    }

    /** Whether $enrolmentId (not void) is placed in $sectionId on $date. */
    public function isPlaced(string $enrolmentId, string $sectionId, CarbonImmutable $date): bool
    {
        return EnrolmentPlacement::query()
            ->where('enrolment_id', $enrolmentId)
            ->where('section_id', $sectionId)
            ->coveringDate($date)
            ->whereHas('enrolment', fn (Builder $enrolment): Builder => $enrolment->where('status', '!=', EnrolmentStatus::Void))
            ->exists();
    }
}
