<?php

declare(strict_types=1);

namespace App\Modules\People\Actions;

use App\Modules\People\EnrolmentStatus;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\EnrolmentPlacement;
use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\Section;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Promotes a year's students section by section, in one transaction. $map takes each $from section id to a $to
 * section id; every key must be a section of $from and every value a section of $to (FieldError 'map' before any
 * write, the same for an unknown, malformed or other-year id).
 *
 * For each active $from enrolment whose placement on $from's last day is in a mapped section, and whose student
 * is not in $exceptStudentIds (repeaters and leavers, which the caller handles; an id that is not a uuid is
 * ignored, like an unknown one), it:
 *  - completes the $from enrolment (left_on = $from's last day) and ends that placement then;
 *  - enrols the student in $to, in the target section's class, from $to's first day, placed in that section.
 * A student who already has a $to enrolment is left alone. Last year's rows otherwise stay as they were. Returns
 * how many students were promoted; running it again promotes nobody.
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

        return DB::transaction(function () use ($from, $to, $map, $exceptStudentIds, $targetClass, $endsOn, $startsOn): int {
            $enrolments = Enrolment::query()
                ->where('academic_year_id', $from->id)
                ->where('status', EnrolmentStatus::Active)
                ->whereNotIn('student_id', $exceptStudentIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $alreadyInTo = [];
            foreach (Enrolment::query()->where('academic_year_id', $to->id)->whereIn('student_id', $enrolments->pluck('student_id'))->get() as $existing) {
                $alreadyInTo[$existing->student_id] = true;
            }
            $promoted = 0;

            foreach ($enrolments as $enrolment) {
                $placement = EnrolmentPlacement::query()
                    ->where('enrolment_id', $enrolment->id)
                    ->where('starts_on', '<=', $endsOn)
                    ->where(fn (Builder $q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', $endsOn))
                    ->first();

                if ($placement === null || ! isset($map[$placement->section_id]) || isset($alreadyInTo[$enrolment->student_id])) {
                    continue;
                }

                $enrolment->fill(['status' => EnrolmentStatus::Completed, 'left_on' => $endsOn])->save();

                if ($placement->ends_on === null || $placement->ends_on->toDateString() !== $endsOn) {
                    $placement->fill(['ends_on' => $endsOn])->save();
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
            $classes[$section->id] = $section->class_id;
        }

        return count($classes) === count($values) ? $classes : throw $invalid;
    }
}
