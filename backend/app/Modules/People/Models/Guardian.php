<?php

declare(strict_types=1);

namespace App\Modules\People\Models;

use App\Modules\People\Database\Factories\GuardianFactory;
use App\Platform\Audit\Auditable;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Identity\ReconcilesLogins;
use App\Platform\Identity\SubjectKind;
use App\Platform\Tenancy\BelongsToSchool;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * A parent or guardian known to one school; one record per phone and per email within the school, shared by
 * siblings. Saved by SaveGuardian, linked to students by LinkGuardian.
 *
 * @property string $id
 * @property string $school_id
 * @property string $name
 * @property string|null $email normalised: lowercase, trimmed
 * @property string|null $phone normalised: E.164
 * @property string|null $relation how they are related to their children (mother, uncle, ...)
 * @property-read Collection<int, Student> $students
 */
#[Fillable(['name', 'email', 'phone', 'relation'])]
#[Classified(DataClass::Master)]
#[UseFactory(GuardianFactory::class)]
class Guardian extends Model
{
    /** @use HasFactory<GuardianFactory> */
    use Auditable, BelongsToSchool, HasFactory, ReconcilesLogins;

    protected $table = 'guardians';

    public function loginSubjectKind(): SubjectKind
    {
        return SubjectKind::Guardian;
    }

    /**
     * @return BelongsToMany<Student, $this>
     */
    public function students(): BelongsToMany
    {
        return $this->belongsToMany(Student::class, 'guardian_students')->withPivot('is_primary');
    }
}
