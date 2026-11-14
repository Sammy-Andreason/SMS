<?php

declare(strict_types=1);

namespace App\Modules\People\Models;

use App\Modules\People\Database\Factories\StudentQuestionnaireFactory;
use App\Platform\Audit\Auditable;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Tenancy\BelongsToSchool;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A student's answers to one questionnaire definition (Questionnaires\Definition::find), one row per student and
 * definition. Written by SaveQuestionnaire (ARCHITECTURE 3.15).
 *
 * Answers are nested section key => question key => value. `answers` holds the partnership and child-profile
 * sections; `health_answers` the health and support sections, encrypted, hidden from serialisation and redacted
 * in the audit log. Read the health part only through HealthAccess::read, which checks and audits.
 *
 * @property string $id
 * @property string $school_id
 * @property string $student_id
 * @property string $definition the definition's key
 * @property array<string, array<string, string|list<string>>> $answers
 * @property array<string, array<string, string|list<string>>>|null $health_answers decrypted
 * @property Carbon|null $completed_on
 * @property string|null $acknowledged_by who signed the privacy acknowledgement
 * @property Carbon|null $acknowledged_on
 * @property-read Student $student
 */
#[Fillable(['student_id', 'definition', 'answers', 'health_answers', 'completed_on', 'acknowledged_by', 'acknowledged_on'])]
#[Hidden(['health_answers'])]
#[Classified(DataClass::Master)]
#[UseFactory(StudentQuestionnaireFactory::class)]
class StudentQuestionnaire extends Model
{
    /** @use HasFactory<StudentQuestionnaireFactory> */
    use Auditable, BelongsToSchool, HasFactory;

    protected $table = 'student_questionnaires';

    /** @var array<string, mixed> */
    protected $attributes = ['answers' => '{}'];

    /**
     * @return BelongsTo<Student, $this>
     */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    /**
     * @return list<string>
     */
    protected function auditRedact(): array
    {
        return ['health_answers'];
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'answers' => 'array',
            'health_answers' => 'encrypted:array',
            'completed_on' => 'date',
            'acknowledged_on' => 'date',
        ];
    }
}
