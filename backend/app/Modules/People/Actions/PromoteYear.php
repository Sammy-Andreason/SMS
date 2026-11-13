<?php

declare(strict_types=1);

namespace App\Modules\People\Actions;

use App\Modules\People\EnrolmentStatus;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\EnrolmentPlacement;
use App\Modules\People\Models\Student;
use App\Modules\People\StudentStatus;
use App\Modules\School\AcademicYearStatus;
use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\Section;
use App\Modules\School\SectionStatus;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Promotes a year's students section by section, in one transaction. $map takes each $from section id to a $to
 * section id; every key must be a section of $from and every value a section of $to (FieldError 'map' before any
 * write, the same for an unknown, malformed or other-year id; a voided target section is refused on 'map' too, and
 * checked again under a share lock inside the transaction, as the other placing Actions do). $to must start after
 * $from ends and must not be
 * closed (FieldError 'to'): with the two years swapped this would otherwise complete the new year and enrol
 * everyone in the old one, and nothing undoes a promotion.
 *
 * For each active $from enrolment (a voided one is never promoted) of an active student whose placement on $from's last day is in a mapped
 * section, and whose student is not in $exceptStudentIds (repeaters, which the caller handles; an id that is not
 * a uuid is ignored, like an unknown one), it:
 *  - completes the $from enrolment (left_on = $from's last day), ends that placement then, and ends any other
 *    placement still open (one that starts after the year's end, on its own first day);
 *  - enrols the student in $to, in the target section's class, from $to's first day, placed in that section.
 * A student who already has a $to enrolment that is not void is left alone, and so is a student who has left (leaving closes
 * the enrolment, so this is a second guard). Last year's rows otherwise stay as they were. Returns how many
 * students were promoted; running it again promotes nobody.
 *
 * Racing writes: an EnrolStudent into $to for a student being promoted makes the insert here fail on the
 * one-enrolment-per-year index, and the whole run rolls back with that database error; run it again. A student
 * marked as left at the same instant may still be promoted (their status is read without a lock, because locking
 * student rows here would deadlock against that save).
 */
final readonly class PromoteYear
{
    public function __construct(private CurrentSchool $current) {}

    /**
     * Typed loosely on purpose: the ids come from a screen, and each is checked before any query.
     *
     * @param  array<array-key, mixed>  $map  from-section id => to-section id
     * @param  array<mixed>  $exceptStudentIds  student ids
     */
    public function handle(AcademicYear $from, AcademicYear $to, array $map, array $exceptStudentIds = []): int
    {
        $this->current->require();

        $map = self::validMap($from, $to, $map);
        $targetClass = self::targetClasses($from, $to, $map);
        // An excepted id that is not a uuid cannot be a student; it is ignored, as an unknown one is.
        $exceptStudentIds = array_values(array_filter($exceptStudentIds, fn (mixed $id): bool => is_string($id) && Str::isUuid($id)));
        $endsOn = $from->ends_on->toDateString();
        $startsOn = $to->starts_on->toDateString();

        if ($startsOn <= $endsOn) {
            throw new FieldError('to', 'people.promotion.to_not_later');
        }

        if ($to->status === AcademicYearStatus::Closed) {
            throw new FieldError('to', 'people.promotion.to_closed');
        }

        return DB::transaction(function () use ($from, $to, $map, $exceptStudentIds, $targetClass, $endsOn, $startsOn): int {
            // Share locks: a section voided at the same moment is either seen here or waits for this run.
            if (Section::query()->whereIn('id', array_keys($targetClass))->sharedLock()->get()->contains(fn (Section $section): bool => $section->status !== SectionStatus::Active)) {
                throw new FieldError('map', 'people.promotion.section_void');
            }

            $enrolments = Enrolment::query()
                ->where('academic_year_id', $from->id)
                ->where('status', EnrolmentStatus::Active)
                ->whereNotIn('student_id', $exceptStudentIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $alreadyInTo = [];
            foreach (Enrolment::query()->where('academic_year_id', $to->id)->where('status', '!=', EnrolmentStatus::Void)->whereIn('student_id', $enrolments->pluck('student_id'))->get() as $existing) {
                $alreadyInTo[$existing->student_id] = true;
            }
            $notActive = [];
            foreach (Student::query()->whereIn('id', $enrolments->pluck('student_id'))->where('status', '!=', StudentStatus::Active)->get() as $student) {
                $notActive[$student->id] = true;
            }
            $promoted = 0;

            foreach ($enrolments as $enrolment) {
                if (isset($alreadyInTo[$enrolment->student_id]) || isset($notActive[$enrolment->student_id])) {
                    continue;
                }

                $placement = EnrolmentPlacement::query()
                    ->where('enrolment_id', $enrolment->id)
                    ->where('starts_on', '<=', $endsOn)
                    ->where(fn (Builder $q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', $endsOn))
                    ->first();

                if ($placement === null || ! isset($map[$placement->section_id])) {
                    continue;
                }

                $enrolment->fill(['status' => EnrolmentStatus::Completed, 'left_on' => $endsOn])->save();

                if ($placement->ends_on === null || $placement->ends_on->toDateString() !== $endsOn) {
                    $placement->fill(['ends_on' => $endsOn])->save();
                }

                // A completed enrolment keeps no open placement. One that is still open starts after the year's
                // last day (the one covering that day was just ended), so it ends on its own first day.
                foreach (EnrolmentPlacement::query()->where('enrolment_id', $enrolment->id)->whereNull('ends_on')->get() as $stray) {
                    $stray->fill(['ends_on' => max($endsOn, $stray->starts_on->toDateString())])->save();
                }

                $next = Enrolment::query()->create([
                    'student_id' => $enrolment->student_id,
                    'academic_year_id' => $to->id,
                    'class_id' => $targetClass[$map[$placement->section_id]],
                    'status' => EnrolmentStatus::Active,
                    'joined_on' => $startsOn,
                ]);

                EnrolmentPlacement::query()->create([
                    'enrolment_id' => $next->id,
                    'section_id' => $map[$placement->section_id],
                    'starts_on' => $startsOn,
                ]);

                $promoted++;
            }

            return $promoted;
        });
    }

    /**
     * The map with every key and value checked to be a uuid string, before any query, so a malformed id is refused
     * like an unknown one (no database error).
     *
     * @param  array<array-key, mixed>  $map
     * @return array<string, string>
     */
    private static function validMap(AcademicYear $from, AcademicYear $to, array $map): array
    {
        $invalid = new FieldError('map', 'people.promotion.map_invalid');

        if ($from->id === $to->id || $map === []) {
            throw $invalid;
        }

        $valid = [];
        foreach ($map as $key => $value) {
            if (! is_string($key) || ! Str::isUuid($key) || ! is_string($value) || ! Str::isUuid($value)) {
                throw $invalid;
            }

            $valid[$key] = $value;
        }

        return $valid;
    }

    /**
     * The class of each target section, after checking the map belongs to the two years.
     *
     * @param  array<string, string>  $map
     * @return array<string, string> to-section id => class id
     */
    private static function targetClasses(AcademicYear $from, AcademicYear $to, array $map): array
    {
        $invalid = new FieldError('map', 'people.promotion.map_invalid');
        $keys = array_keys($map);
        $values = array_values(array_unique($map));

        if (Section::query()->where('academic_year_id', $from->id)->whereIn('id', $keys)->count() !== count($keys)) {
            throw $invalid;
        }

        $classes = [];
        foreach (Section::query()->where('academic_year_id', $to->id)->whereIn('id', $values)->get() as $section) {
            if ($section->status !== SectionStatus::Active) {
                throw new FieldError('map', 'people.promotion.section_void');
            }

            $classes[$section->id] = $section->class_id;
        }

        return count($classes) === count($values) ? $classes : throw $invalid;
    }
}
