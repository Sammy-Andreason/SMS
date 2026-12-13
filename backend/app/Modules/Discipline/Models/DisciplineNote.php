<?php

declare(strict_types=1);

namespace App\Modules\Discipline\Models;

use App\Modules\Discipline\ActionTaken;
use App\Modules\Discipline\Category;
use App\Modules\Discipline\Database\Factories\DisciplineNoteFactory;
use App\Modules\Discipline\Severity;
use App\Platform\Audit\Auditable;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Tenancy\BelongsToSchool;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A discipline note about a student (table `discipline_notes`, plan task C1). Written by AddNote and never edited
 * (S35); AcknowledgeNote adds the family's acknowledgement and WithdrawNote the withdrawal. Its id may be the phone's.
 *
 * @property string $id
 * @property string $school_id
 * @property string $student_id
 * @property string $author_staff_id
 * @property Carbon $day
 * @property Category $category
 * @property string $what_happened
 * @property ActionTaken $action_taken
 * @property Severity $severity
 * @property Carbon|null $acknowledged_at
 * @property string|null $acknowledged_by_guardian_id
 * @property string|null $parent_reply
 * @property Carbon|null $withdrawn_at
 * @property string|null $withdrawn_by_staff_id
 * @property string|null $withdraw_reason
 * @property Carbon $created_at
 */
#[Fillable(['id', 'student_id', 'author_staff_id', 'day', 'category', 'what_happened', 'action_taken', 'severity'])]
#[Classified(DataClass::Master)]
#[UseFactory(DisciplineNoteFactory::class)]
class DisciplineNote extends Model
{
    /** @use HasFactory<DisciplineNoteFactory> */
    use Auditable, BelongsToSchool, HasFactory;

    /** The stable key the app routes a notice on, and the morph alias. */
    public const string TARGET_KIND = 'discipline.note';

    protected $table = 'discipline_notes';

    public function isWithdrawn(): bool
    {
        return $this->withdrawn_at !== null;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'day' => 'date',
            'category' => Category::class,
            'action_taken' => ActionTaken::class,
            'severity' => Severity::class,
            'acknowledged_at' => 'datetime',
            'withdrawn_at' => 'datetime',
        ];
    }
}
