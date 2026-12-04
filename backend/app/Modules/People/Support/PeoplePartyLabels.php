<?php

declare(strict_types=1);

namespace App\Modules\People\Support;

use App\Modules\People\Models\Staff;
use App\Modules\People\Models\Student;
use App\Platform\Ui\Contracts\PartyLabel;
use Illuminate\Support\Str;

/**
 * The names of the students and staff a control account's lines carry (manifest `partyLabels`): a student as "Pema
 * Dorji (2026-014)", the name and the admission number; a staff member as "Karma Wangdi (ST-07)", the name and the
 * school's staff number when there is one (salaries payable, L3 re-review m1). One read for the list, in the current
 * school (a student or staff member of another school is none here, so never named).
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

        $labels = [];
        if ($kind === self::STUDENT) {
            foreach (Student::query()->whereKey($ids)->get(['id', 'first_name', 'last_name', 'admission_no']) as $student) {
                $labels[$student->id] = (string) __('people.student.party_label', ['name' => $student->fullName(), 'number' => $student->admission_no]);
            }
        } elseif ($kind === self::STAFF) {
            foreach (Staff::query()->whereKey($ids)->get(['id', 'name', 'staff_no']) as $staff) {
                $labels[$staff->id] = $staff->staff_no === null ? $staff->name : (string) __('people.staff.party_label', ['name' => $staff->name, 'number' => $staff->staff_no]);
            }
        }

        return $labels;
    }
}
