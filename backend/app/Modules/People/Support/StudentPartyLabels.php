<?php

declare(strict_types=1);

namespace App\Modules\People\Support;

use App\Modules\People\Models\Student;
use App\Platform\Ui\Contracts\PartyLabel;
use Illuminate\Support\Str;

/**
 * The names of the students a control account's lines carry (manifest `partyLabels`): "Pema Dorji (2026-014)", the
 * name and the admission number, for the ledger's screens and exports. One read for the list, in the current school
 * (a student of another school is no student here, so it is never named).
 */
final class StudentPartyLabels implements PartyLabel
{
    /** Ledger's PartyKind value for a student. */
    public const string KIND = 'student';

    public function labels(string $kind, array $ids): array
    {
        $ids = array_values(array_filter($ids, Str::isUuid(...)));
        if ($kind !== self::KIND || $ids === []) {
            return [];
        }

        $labels = [];
        foreach (Student::query()->whereKey($ids)->get(['id', 'first_name', 'last_name', 'admission_no']) as $student) {
            $labels[$student->id] = (string) __('people.student.party_label', ['name' => $student->fullName(), 'number' => $student->admission_no]);
        }

        return $labels;
    }
}
