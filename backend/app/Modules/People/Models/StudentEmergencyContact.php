<?php

declare(strict_types=1);

namespace App\Modules\People\Models;

use App\Modules\People\Database\Factories\StudentEmergencyContactFactory;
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
 * Whom to call about a student in an emergency. Written only by SaveEmergencyContacts. The phone is never a
 * sign-in contact: no identity lookup reads this table (ARCHITECTURE 3.15).
 *
 * @property string $id
 * @property string $school_id
 * @property string $student_id
 * @property string $name
 * @property string|null $relationship
 * @property string $phone normalised: E.164
 * @property-read Student $student
 */
#[Fillable(['student_id', 'name', 'relationship', 'phone'])]
#[Classified(DataClass::Master)]
#[UseFactory(StudentEmergencyContactFactory::class)]
class StudentEmergencyContact extends Model
{
    /** @use HasFactory<StudentEmergencyContactFactory> */
    use Auditable, BelongsToSchool, HasFactory;

    protected $table = 'student_emergency_contacts';

    /**
     * @return BelongsTo<Student, $this>
     */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }
}
