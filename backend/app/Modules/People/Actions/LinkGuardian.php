<?php

declare(strict_types=1);

namespace App\Modules\People\Actions;

use App\Modules\People\Models\Guardian;
use App\Modules\People\Models\GuardianStudent;
use App\Modules\People\Models\Student;
use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Makes $guardian a guardian of $student in the current school; linking the same pair again changes nothing but
 * is_primary (left as it is when null). Both must be of this school (the composite foreign keys refuse otherwise).
 */
final readonly class LinkGuardian
{
    public function __construct(private CurrentSchool $current) {}

    public function handle(Guardian $guardian, Student $student, ?bool $isPrimary = null): GuardianStudent
    {
        $this->current->require();

        try {
            return $this->link($guardian, $student, $isPrimary);
        } catch (UniqueConstraintViolationException) {
            // The same pair was linked at the same moment; it exists now.
            return $this->link($guardian, $student, $isPrimary);
        }
    }

    private function link(Guardian $guardian, Student $student, ?bool $isPrimary): GuardianStudent
    {
        return DB::transaction(function () use ($guardian, $student, $isPrimary): GuardianStudent {
            $link = GuardianStudent::query()->firstOrNew(['guardian_id' => $guardian->id, 'student_id' => $student->id]);

            if ($isPrimary !== null || ! $link->exists) {
                $link->is_primary = $isPrimary ?? false;
            }

            $link->save();

            return $link;
        });
    }
}
