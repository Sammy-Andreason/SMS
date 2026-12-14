<?php

declare(strict_types=1);

namespace App\Modules\People\Models;

use App\Modules\People\Database\Factories\GuardianStudentFactory;
use App\Modules\People\GuardianRole;
use App\Modules\People\StudentStatus;
use App\Platform\Audit\Auditable;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Tenancy\BelongsToSchool;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One guardian of one student, in at most one of the student's three slots (Father, Mother, Guardian). Written by
 * LinkGuardian and ended by UnlinkGuardian (a model, so each change is audited), never through the
 * Guardian::students / Student::guardians relations, which are for reading.
 *
 * An ended link (Task 22) stays as history: it keeps its row, with when it ended, who ended it and why, and never
 * changes again. Only current links count: each pair once, each slot once and one primary per student, among the
 * links that have not ended (the partial unique indexes). Every reader of links reads current() ones, unless it is
 * showing history (ended()); the relations do the same.
 *
 * @property string $id
 * @property string $school_id
 * @property string $guardian_id
 * @property string $student_id
 * @property bool $is_primary
 * @property GuardianRole|null $role the slot on the student's form; null for links made before slots existed
 * @property string|null $relationship how the person in the Guardian slot is related to the student
 * @property CarbonImmutable|null $ended_at when the link was ended (UnlinkGuardian); null while it is current
 * @property string|null $ended_by_user_id who ended it
 * @property string|null $end_reason why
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
     * The links that have not ended: what every reader shows, unless it is showing history.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function current(Builder $query): void
    {
        $query->whereNull('ended_at');
    }

    /**
     * The current links to a student still at the school: "the caller's child" for a parent (S150), the one rule of
     * every parent route (M3).
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function currentChild(Builder $query): void
    {
        $query->whereNull('ended_at')
            ->whereHas('student', fn (Builder $student) => $student->where('status', StudentStatus::Active));
    }

    /**
     * The ended links: history (a student's past parents).
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function ended(Builder $query): void
    {
        $query->whereNotNull('ended_at');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['is_primary' => 'boolean', 'role' => GuardianRole::class, 'ended_at' => 'immutable_datetime'];
    }
}
