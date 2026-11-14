<?php

declare(strict_types=1);

namespace App\Modules\People\Models;

use App\Modules\People\Database\Factories\GuardianStudentFactory;
use App\Modules\People\GuardianRole;
use App\Platform\Audit\Auditable;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Tenancy\BelongsToSchool;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One guardian of one student (each pair once), in at most one of the student's three slots (Father, Mother,
 * Guardian; each slot once per student). Written by LinkGuardian (a model, so each link is audited), never
 * through the Guardian::students / Student::guardians relations, which are for reading.
 *
 * @property string $id
 * @property string $school_id
 * @property string $guardian_id
 * @property string $student_id
 * @property bool $is_primary
 * @property GuardianRole|null $role the slot on the student's form; null for links made before slots existed
 * @property string|null $relationship how the person in the Guardian slot is related to the student
 */
#[Fillable(['guardian_id', 'student_id', 'is_primary', 'role', 'relationship'])]
#[Classified(DataClass::Master)]
#[UseFactory(GuardianStudentFactory::class)]
class GuardianStudent extends Model
{
    /** @use HasFactory<GuardianStudentFactory> */
    use Auditable, BelongsToSchool, HasFactory;

    protected $table = 'guardian_students';

    /**
     * @return BelongsTo<Guardian, $this>
     */
    public function guardian(): BelongsTo
    {
        return $this->belongsTo(Guardian::class);
    }

    /**
     * @return BelongsTo<Student, $this>
     */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['is_primary' => 'boolean', 'role' => GuardianRole::class];
    }
}
