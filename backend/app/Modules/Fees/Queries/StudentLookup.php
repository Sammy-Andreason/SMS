<?php

declare(strict_types=1);

namespace App\Modules\Fees\Queries;

use App\Modules\People\Models\Guardian;
use App\Modules\People\Models\GuardianStudent;
use App\Modules\People\Models\Student;
use App\Platform\Database\Like;
use App\Platform\Identity\Phone;
use Illuminate\Database\Eloquent\Builder;

/**
 * Who a payment is for (design 7.4): the payment form's search and its siblings. Read in the current school only
 * (row-level security and the school scope): a phone another school's guardian has finds nothing here.
 */
final class StudentLookup
{
    /** At most this many students are offered for a search. */
    public const int LIMIT = 8;

    /**
     * The students $typed finds, by name: a guardian's phone (typed any way Phone reads it: `17111222`, `+975 17 111
     * 222`); or an admission number or the name (Student::matching, the payments list's search too). In name order.
     *
     * @return list<Student>
     */
    public static function find(string $typed): array
    {
        $term = Like::term($typed);
        if ($term === '') {
            return [];
        }

        $phone = Phone::normalize($term);
        $query = Student::query()->where(function (Builder $students) use ($term, $phone): void {
            if ($phone !== null) {
                $students->orWhereIn('students.id', GuardianStudent::query()->current()->select('student_id')
                    ->whereIn('guardian_id', Guardian::query()->select('id')->where('phone', $phone)));
            }
            $students->orWhere(fn (Builder $found) => $found->matching($term));
        });

        return array_values($query->orderBy('first_name')->orderBy('last_name')->orderBy('id')->limit(self::LIMIT)->get()->all());
    }

    /**
     * The students who share a guardian with $studentId (D17: one payment may be split across them), not them, in
     * name order. Current links only, as in find(): a parent taken off a student links nobody through them.
     *
     * @return list<Student>
     */
    public static function siblings(string $studentId): array
    {
        $guardians = GuardianStudent::query()->current()->select('guardian_id')->where('student_id', $studentId);

        return array_values(Student::query()->whereKeyNot($studentId)
            ->whereIn('id', GuardianStudent::query()->current()->select('student_id')->whereIn('guardian_id', $guardians))
            ->orderBy('first_name')->orderBy('last_name')->orderBy('id')->get()->all());
    }
}
