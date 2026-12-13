<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Models;

use App\Modules\Attendance\Database\Factories\AttendanceMarkFactory;
use App\Modules\Attendance\MarkStatus;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Tenancy\BelongsToSchool;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The current mark of one student (enrolment) in one session (table `attendance_marks`). Fact, frozen but for its
 * state columns, which only Sync\ApplyMark moves (S22, S52); not audited, since the events are the log.
 *
 * @property string $id
 * @property string $school_id
 * @property string $session_id
 * @property string $enrolment_id
 * @property MarkStatus $status
 * @property int|null $left_at_period
 * @property string|null $winning_event_id null for a session's default mark (S20)
 * @property int $change_seq
 * @property-read AttendanceSession $session
 */
#[Fillable(['session_id', 'enrolment_id', 'status', 'left_at_period', 'winning_event_id', 'change_seq'])]
#[Classified(DataClass::Fact)]
#[UseFactory(AttendanceMarkFactory::class)]
class AttendanceMark extends Model
{
    /** @use HasFactory<AttendanceMarkFactory> */
    use BelongsToSchool, HasFactory;

    protected $table = 'attendance_marks';

    /**
     * @return BelongsTo<AttendanceSession, $this>
     */
    public function session(): BelongsTo
    {
        return $this->belongsTo(AttendanceSession::class, 'session_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['status' => MarkStatus::class, 'left_at_period' => 'integer', 'change_seq' => 'integer'];
    }
}
