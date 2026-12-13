<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Models;

use App\Modules\Attendance\Database\Factories\AttendanceSessionFactory;
use App\Modules\Attendance\SessionKind;
use App\Platform\Audit\Auditable;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Tenancy\BelongsToSchool;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A section's morning roll call of a day, or one period's attendance (table `attendance_sessions`, ARCHITECTURE
 * 6.1). One per (section, day, kind, period). Its id may be the phone's, so it is fillable.
 *
 * @property string $id
 * @property string $school_id
 * @property string $academic_year_id
 * @property string $section_id
 * @property Carbon $attendance_date
 * @property SessionKind $kind
 * @property int|null $period_no
 * @property string|null $subject_id
 * @property string $taken_by_staff_id
 * @property int $roster_count
 * @property int $present_count
 * @property Carbon $completed_at
 */
#[Fillable(['id', 'academic_year_id', 'section_id', 'attendance_date', 'kind', 'period_no', 'subject_id', 'taken_by_staff_id', 'roster_count', 'present_count', 'completed_at'])]
#[Classified(DataClass::Master)]
#[UseFactory(AttendanceSessionFactory::class)]
class AttendanceSession extends Model
{
    /** @use HasFactory<AttendanceSessionFactory> */
    use Auditable, BelongsToSchool, HasFactory;

    protected $table = 'attendance_sessions';

    /**
     * @return HasMany<AttendanceMark, $this>
     */
    public function marks(): HasMany
    {
        return $this->hasMany(AttendanceMark::class, 'session_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'attendance_date' => 'date',
            'kind' => SessionKind::class,
            'period_no' => 'integer',
            'roster_count' => 'integer',
            'present_count' => 'integer',
            'completed_at' => 'datetime',
        ];
    }
}
