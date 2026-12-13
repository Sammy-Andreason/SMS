<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Models;

use App\Modules\Attendance\Database\Factories\AttendanceMarkEventFactory;
use App\Modules\Attendance\EventOutcome;
use App\Modules\Attendance\MarkStatus;
use App\Modules\Attendance\ReviewDecision;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Tenancy\BelongsToSchool;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One mark a phone sent (table `attendance_mark_events`, the change log of ARCHITECTURE 6.2). The id is the phone's.
 * Fact, kept as received; only the three review columns are set, once (S21).
 *
 * @property string $id
 * @property string $school_id
 * @property string $session_id
 * @property string $enrolment_id
 * @property MarkStatus $status
 * @property int|null $left_at_period
 * @property string $recorded_by_staff_id
 * @property string $device_id
 * @property Carbon $recorded_at_device
 * @property Carbon $device_sent_at
 * @property Carbon $received_at
 * @property Carbon $effective_recorded_at
 * @property EventOutcome $outcome
 * @property string|null $superseded_by_event_id a loser's: the event that beat it
 * @property string|null $replaced_event_id a winner's: the event whose mark it replaced
 * @property ReviewDecision|null $review_decision
 * @property string|null $reviewed_by_user_id
 * @property Carbon|null $reviewed_at
 * @property-read AttendanceSession $session
 */
#[Fillable([
    'id', 'session_id', 'enrolment_id', 'status', 'left_at_period', 'recorded_by_staff_id', 'device_id',
    'recorded_at_device', 'device_sent_at', 'received_at', 'effective_recorded_at', 'outcome',
    'superseded_by_event_id', 'replaced_event_id', 'review_decision', 'reviewed_by_user_id', 'reviewed_at',
])]
#[Classified(DataClass::Fact)]
#[UseFactory(AttendanceMarkEventFactory::class)]
class AttendanceMarkEvent extends Model
{
    /** @use HasFactory<AttendanceMarkEventFactory> */
    use BelongsToSchool, HasFactory;

    protected $table = 'attendance_mark_events';

    /** Every time to the microsecond: the conflict rule compares them so (ARCH 6.2). */
    protected $dateFormat = 'Y-m-d H:i:s.uP';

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
        return [
            'status' => MarkStatus::class,
            'left_at_period' => 'integer',
            'recorded_at_device' => 'datetime',
            'device_sent_at' => 'datetime',
            'received_at' => 'datetime',
            'effective_recorded_at' => 'datetime',
            'outcome' => EventOutcome::class,
            'review_decision' => ReviewDecision::class,
            'reviewed_at' => 'datetime',
        ];
    }
}
