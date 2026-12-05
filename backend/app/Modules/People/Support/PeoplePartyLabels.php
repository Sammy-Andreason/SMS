<?php

declare(strict_types=1);

namespace App\Modules\People\Support;

use App\Modules\People\Models\Staff;
use App\Modules\People\Models\Student;
use App\Platform\Database\Like;
use App\Platform\Ui\Contracts\PartyLabel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * The names of the students and staff a control account's lines carry (manifest `partyLabels`): a student as "Pema
 * Dorji (2026-014)", the name and the admission number; a staff member as "Karma Wangdi (ST-07)", the name and the
 * school's staff number when there is one (salaries payable, L3 re-review m1). One read for the list, in the current
 * school (a student or staff member of another school is none here, so never named). Found by what is typed for the
 * party picker (search(); phase L review I1).
 */
final class PeoplePartyLabels implements PartyLabel
{
    /** Ledger's PartyKind values for a student and a staff member. */
    public const string STUDENT = 'student';

    public const string STAFF = 'staff';

    public function labels(string $kind, array $ids): array
    {
        $ids = array_values(array_filter($ids, Str::isUuid(...)));
        if ($ids === []) {
            return [];
        }

        return match ($kind) {
            self::STUDENT => self::students(Student::query()->whereKey($ids)),
            self::STAFF => self::staff(Staff::query()->whereKey($ids)),
            default => [],
        };
    }

    /**
     * A student by any word of the name or the admission number from its start (Student::matching); a staff member
     * not archived, by every word in the name or the staff number. By name, at most $limit.
     */
    public function search(string $kind, string $term, int $limit): array
    {
        if (Like::term($term) === '' || $limit < 1) {
            return [];
        }

        return match ($kind) {
            self::STUDENT => self::students(Student::query()->matching($term)->orderBy('first_name')->orderBy('last_name')->orderBy('id')->limit($limit)),
            self::STAFF => self::staff(Staff::query()->active()->where(function (Builder $query) use ($term): void {
                foreach (Like::words($term) as $word) {
                    $query->where(fn (Builder $either) => $either->where('name', 'ilike', Like::containing($word))->orWhere('staff_no', 'ilike', Like::containing($word)));
                }
            })->orderBy('name')->orderBy('id')->limit($limit)),
            default => [],
        };
    }

    /**
     * The students $query finds, each as "Name (admission number)".
     *
     * @param  Builder<Student>  $query
     * @return array<string, string>
     */
    private static function students(Builder $query): array
    {
        $labels = [];
        foreach ($query->get(['id', 'first_name', 'last_name', 'admission_no']) as $student) {
            $labels[$student->id] = (string) __('people.student.party_label', ['name' => $student->fullName(), 'number' => $student->admission_no]);
        }

        return $labels;
    }

    /**
     * The staff $query finds, each by name and staff number when there is one.
     *
     * @param  Builder<Staff>  $query
     * @return array<string, string>
     */
    private static function staff(Builder $query): array
    {
        $labels = [];
        foreach ($query->get(['id', 'name', 'staff_no']) as $staff) {
            $labels[$staff->id] = $staff->staff_no === null ? $staff->name : (string) __('people.staff.party_label', ['name' => $staff->name, 'number' => $staff->staff_no]);
        }

        return $labels;
    }
}
