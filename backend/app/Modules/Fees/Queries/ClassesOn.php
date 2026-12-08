<?php

declare(strict_types=1);

namespace App\Modules\Fees\Queries;

use App\Modules\People\EnrolmentStatus;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The class each student was in on a day (plan G5, fees outstanding as of a day): the class of their latest enrolment
 * (not void) joined on or before that day, so a student who has left keeps the class they left from; between two joined
 * on one day, the one made last (then the higher id). A student with no such enrolment is left out: the report names
 * them apart.
 */
final class ClassesOn
{
    /**
     * @param  list<string>  $studentIds
     * @return array<string, array{class_id: string, name: string, position: int}> student id => their class on $day
     */
    public static function of(array $studentIds, CarbonImmutable $day): array
    {
        if ($studentIds === []) {
            return [];
        }

        $rows = DB::table('enrolments as e')->join('classes as k', 'k.id', '=', 'e.class_id')
            ->whereIn('e.student_id', $studentIds)
            ->where('e.joined_on', '<=', $day->toDateString())
            ->where('e.status', '<>', EnrolmentStatus::Void->value)
            ->selectRaw('distinct on (e.student_id) e.student_id::text as student_id, k.id::text as class_id, k.name, k.position')
            // The latest joined; between two joined on one day, the one made last, then the higher id (a fixed order,
            // so two prints of one pack agree).
            ->orderBy('e.student_id')->orderByDesc('e.joined_on')->orderByDesc('e.created_at')->orderByDesc('e.id')
            ->get();

        $classes = [];
        foreach ($rows as $row) {
            /** @var object{student_id: string, class_id: string, name: string, position: int|string} $row */
            $classes[$row->student_id] = ['class_id' => $row->class_id, 'name' => $row->name, 'position' => (int) $row->position];
        }

        return $classes;
    }
}
