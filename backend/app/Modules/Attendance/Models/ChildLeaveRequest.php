<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Models;

use App\Modules\Attendance\Database\Factories\ChildLeaveRequestFactory;
use App\Modules\Attendance\LeaveReason;
use App\Modules\Attendance\LeaveStatus;
use App\Modules\People\Models\Guardian;
use App\Modules\People\Models\Staff;
use App\Modules\People\Models\Student;
use App\Modules\School\Models\Section;
use App\Platform\Audit\Auditable;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Tenancy\BelongsToSchool;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Leave a parent asks for a child (table `child_leave_requests`, S34): school days from a first to a last day, waiting
 * for the roll-call taker of the child's section on the first day, then accepted or declined, or cancelled by a
 * guardian while waiting. Its id may be the app's (a create with a client id), so it is fillable.
 *
 * @property string $id
 * @property string $school_id
 * @property string $student_id
 * @property string $section_id
 * @property string $asked_by_guardian_id
 * @property Carbon $first_day
 * @property Carbon $last_day
 * @property int $school_days
 * @property LeaveReason $reason
 * @property string|null $note
 * @property LeaveStatus $status
 * @property string|null $answered_by_staff_id
 * @property Carbon|null $answered_at
 * @property string|null $answer_note
 * @property Carbon $created_at
 * @property-read Student|null $student
 * @property-read Section|null $section
 * @property-read Guardian|null $askedBy
 * @property-read Staff|null $answeredBy
 */
#[Fillable(['id', 'student_id', 'section_id', 'asked_by_guardian_id', 'first_day', 'last_day', 'school_days', 'reason', 'note', 'status', 'answered_by_staff_id', 'answered_at', 'answer_note'])]
#[Classified(DataClass::Master)]
#[UseFactory(ChildLeaveRequestFactory::class)]
class ChildLeaveRequest extends Model
{
    /** @use HasFactory<ChildLeaveRequestFactory> */
    use Auditable, BelongsToSchool, HasFactory;

    protected $table = 'child_leave_requests';

    /** "Thu 7 May", or "Thu 7 May to Fri 8 May" (the prototype's fmtRange). */
    public function days(): string
    {
        $first = CarbonImmutable::instance($this->first_day)->format('D j M');
        $last = CarbonImmutable::instance($this->last_day)->format('D j M');

        return $first === $last ? $first : __('child_leave.days', ['first' => $first, 'last' => $last]);
    }

    /** "Sick", or "Sick: fever since last night" (the prototype's why). */
    public function why(): string
    {
        return $this->note === null ? $this->reason->label() : $this->reason->label().': '.$this->note;
    }

    /**
     * @return BelongsTo<Student, $this>
     */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    /**
     * @return BelongsTo<Section, $this>
     */
    public function section(): BelongsTo
    {
        return $this->belongsTo(Section::class);
    }

    /**
     * @return BelongsTo<Guardian, $this>
     */
    public function askedBy(): BelongsTo
    {
        return $this->belongsTo(Guardian::class, 'asked_by_guardian_id');
    }

    /**
     * @return BelongsTo<Staff, $this>
     */
    public function answeredBy(): BelongsTo
    {
        return $this->belongsTo(Staff::class, 'answered_by_staff_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'first_day' => 'date',
            'last_day' => 'date',
            'school_days' => 'integer',
            'reason' => LeaveReason::class,
            'status' => LeaveStatus::class,
            'answered_at' => 'datetime',
        ];
    }
}
