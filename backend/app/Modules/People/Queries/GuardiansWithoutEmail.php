<?php

declare(strict_types=1);

namespace App\Modules\People\Queries;

use App\Modules\People\Models\Guardian;
use App\Modules\People\StudentStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * The parents the office still has to ask for an email (every parent has one: the app signs in with a code sent
 * to it). Guardians stored before the rule may have none; SaveGuardian refuses to save them again until one is
 * added. Only the current school's guardians (row-level security), with at least one current child.
 */
final class GuardiansWithoutEmail
{
    /**
     * The current school's guardians with no email and a current (not ended) link to a student still at the school
     * (status active: a student who left is the school's archive), ordered by name, then id; each with those
     * children loaded on `students`, by name.
     *
     * @return Builder<Guardian>
     */
    public static function query(): Builder
    {
        return Guardian::query()
            ->whereNull('email')
            ->whereHas('students', fn (Builder $student) => $student->where('status', StudentStatus::Active))
            ->with(['students' => fn (BelongsToMany $students) => $students->where('status', StudentStatus::Active)->orderBy('first_name')->orderBy('last_name')->orderBy('students.id')])
            ->orderBy('name')
            ->orderBy('id');
    }
}
