<?php

declare(strict_types=1);

namespace App\Modules\Leave\Models;

use App\Modules\Leave\Database\Factories\StaffAttendanceDayFactory;
use App\Modules\Leave\StaffDaySource;
use App\Modules\Leave\StaffDayStatus;
use App\Modules\People\Models\Staff;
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

/**
 * A staff member's day (plan L3): present, on leave or absent, and who said so. Written by CheckIn (and, later, the
 * office's mark and a leave approval); read through StaffDayStatuses, the one place a day's status is decided (T32).
 *
 * @property string $id
 * @property string $school_id
 * @property string $staff_id
 * @property CarbonImmutable $date
 * @property StaffDayStatus $status
 * @property StaffDaySource $source
 * @property CarbonImmutable|null $checked_in_at
 * @property string|null $marked_by_user_id
 * @property-read Staff $staff
 */
#[Fillable(['staff_id', 'date', 'status', 'source', 'checked_in_at', 'marked_by_user_id'])]
#[Classified(DataClass::Master)]
#[UseFactory(StaffAttendanceDayFactory::class)]
class StaffAttendanceDay extends Model
{
    /** @use HasFactory<StaffAttendanceDayFactory> */
    use Auditable, BelongsToSchool, HasFactory;

    protected $table = 'staff_attendance_days';

    /** @return BelongsTo<Staff, $this> */
    public function staff(): BelongsTo
    {
        return $this->belongsTo(Staff::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'date' => 'immutable_date',
            'status' => StaffDayStatus::class,
            'source' => StaffDaySource::class,
            'checked_in_at' => 'immutable_datetime',
        ];
    }
}
